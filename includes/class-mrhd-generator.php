<?php
/**
 * 生成オーケストレーション（M2）。
 *
 * フロー：キーワード（ローテーション）→ プロンプト → 非同期ジョブ → API生成
 *   → 一時的な失敗なら間隔を空けて自動リトライ（最大3回）→ 検証 → 本文組立 → wp_insert_post（draft/publish/future）→ ログ。
 * 非同期は Action Scheduler があれば優先、無ければ WP-Cron 単発にフォールバック。
 *
 * @package Maruhide_AI_AutoPost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 生成ジェネレーター。
 */
class MRHD_Generator {

	/** 非同期ワーカーのフック名。 */
	const HOOK = 'mrhd_generate_event';

	/** 生成の最大試行回数（初回＋リトライ）。 */
	const MAX_ATTEMPTS = 3;

	/** 本プラグインが作成した投稿の目印（post meta）。 */
	const META_GENERATED = '_mrhd_generated';

	/**
	 * フック登録（管理・cron両コンテキストで必要）。
	 *
	 * @return void
	 */
	public function hooks() {
		add_action( self::HOOK, array( $this, 'run_job' ), 10, 1 );
		add_action( 'admin_post_mrhd_generate_now', array( $this, 'handle_generate_now' ) );
	}

	/**
	 * 生成ジョブを1件エンキュー（キーワード未指定ならローテーションで選ぶ）。
	 * 手動ボタン・毎日自動の両方から呼ぶ公開API。
	 *
	 * @param string $keyword キーワード（空ならchoose_keyword）。
	 * @param bool   $auto    毎日自動からの呼び出しか。
	 * @return bool エンキュー成功可否。
	 */
	public function enqueue_generation( $keyword = '', $auto = false ) {
		$keyword = trim( (string) $keyword );
		if ( '' === $keyword ) {
			$keyword = $this->choose_keyword();
		}
		if ( '' === $keyword ) {
			MRHD_Logger::add( 'error', '', __( 'キーワードが設定されていません。', 'maruhide-ai-autopost' ) );
			return false;
		}
		$this->enqueue_async(
			array(
				'keyword' => $keyword,
				'attempt' => 1,
				'author'  => get_current_user_id(),
				'auto'    => $auto ? 1 : 0,
			),
			0
		);
		MRHD_Logger::add(
			'queued',
			$keyword,
			$auto ? __( '自動生成ジョブをキューに追加しました。', 'maruhide-ai-autopost' ) : __( '生成ジョブをキューに追加しました。', 'maruhide-ai-autopost' )
		);
		return true;
	}

	/**
	 * 「今すぐ生成」ボタン処理。
	 *
	 * @return void
	 */
	public function handle_generate_now() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '権限がありません。', 'maruhide-ai-autopost' ) );
		}
		check_admin_referer( 'mrhd_generate_now' );

		$keyword = isset( $_POST['mrhd_keyword'] ) ? sanitize_text_field( wp_unslash( $_POST['mrhd_keyword'] ) ) : '';
		$ok      = $this->enqueue_generation( $keyword, false );
		$this->redirect_back( $ok ? 'queued' : 'nokeyword' );
	}

	/**
	 * 非同期エンキュー（AS優先・無ければWP-Cron単発）。delayでリトライのバックオフに使う。
	 *
	 * @param array $args  ジョブ引数。
	 * @param int   $delay 遅延秒。
	 * @return void
	 */
	private function enqueue_async( $args, $delay = 0 ) {
		$delay = max( 0, (int) $delay );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + max( 1, $delay ), self::HOOK, array( $args ), 'maruhide-ai-autopost' );
		} elseif ( function_exists( 'as_enqueue_async_action' ) && 0 === $delay ) {
			as_enqueue_async_action( self::HOOK, array( $args ), 'maruhide-ai-autopost' );
		} else {
			wp_schedule_single_event( time() + max( 1, $delay ), self::HOOK, array( $args ) );
			if ( 0 === $delay && function_exists( 'spawn_cron' ) ) {
				spawn_cron(); // 低トラフィックでも即時トリガー（本番はAS＋実cron推奨）
			}
		}
	}

	/**
	 * 非同期ワーカー本体（1〜2分かかる処理。一時的な失敗は間隔を空けて自動リトライ）。
	 *
	 * @param array $args {keyword, attempt, author, auto}。
	 * @return void
	 */
	public function run_job( $args ) {
		$keyword = ( is_array( $args ) && isset( $args['keyword'] ) ) ? (string) $args['keyword'] : '';
		$attempt = ( is_array( $args ) && isset( $args['attempt'] ) ) ? max( 1, (int) $args['attempt'] ) : 1;
		if ( '' === $keyword ) {
			MRHD_Logger::add( 'error', '', __( 'キーワードが空です。', 'maruhide-ai-autopost' ) );
			return;
		}

		$s = mrhd_get_settings();
		if ( '' === $s['api_key'] ) {
			MRHD_Logger::add( 'error', $keyword, __( 'APIキーが未設定です。', 'maruhide-ai-autopost' ) );
			return;
		}

		$client = new MRHD_API_Client();
		$result = $client->generate( $s['provider'], $s['api_key'], $s['model'], $this->build_prompt( $keyword ) );

		// ── 失敗時：60秒→120秒の間隔で自動リトライ（3層防御の第2層） ──
		// 認証・モデル名・出力上限など、再試行しても結果が変わらない失敗はリトライしない。
		if ( is_wp_error( $result ) ) {
			$data      = $result->get_error_data();
			$retryable = ! ( is_array( $data ) && isset( $data['retry'] ) && false === $data['retry'] );
			if ( $retryable && $attempt < self::MAX_ATTEMPTS ) {
				$delay      = 60 * $attempt; // 60秒 → 120秒
				$next       = is_array( $args ) ? $args : array();
				$next['attempt'] = $attempt + 1;
				$this->enqueue_async( $next, $delay );
				MRHD_Logger::add(
					'retry',
					$keyword,
					/* translators: 1: attempt no, 2: delay sec, 3: error */
					sprintf( __( '生成失敗（%1$d回目）。%2$d秒後に自動リトライします：%3$s', 'maruhide-ai-autopost' ), $attempt, $delay, $result->get_error_message() )
				);
			} else {
				MRHD_Logger::add(
					'error',
					$keyword,
					/* translators: 1: attempt no, 2: error */
					sprintf( __( '生成失敗（%1$d回目・最終）：%2$s', 'maruhide-ai-autopost' ), $attempt, $result->get_error_message() )
				);
			}
			return;
		}

		// 検証（WPはタイトルがH1描画のため本文<h1>は要求しない）。
		$valid = mrhd_validate_article( $result['content'] );
		$note  = '';
		if ( is_wp_error( $valid ) ) {
			$note = ' / ' . $valid->get_error_message();
			// レビューモード思想：検証NGでも破棄せず下書きに残す。
		}

		$content = $this->compose_content( $result['content'], $s );
		$title   = '' !== $result['title'] ? $result['title'] : $keyword;

		$postarr = array(
			'post_title'   => $title,
			'post_content' => $content,
			'post_author'  => $this->author_id( $args ),
			'meta_input'   => array( self::META_GENERATED => 1 ),
		);

		// 公開ステータスの決定：レビュー(既定draft) / 予約(future) / 即時(publish)。
		if ( ! empty( $s['review_mode'] ) ) {
			$postarr['post_status'] = 'draft';
			$status_label           = 'draft';
		} elseif ( ! empty( $s['schedule_publish'] ) ) {
			$dt                       = $this->get_publish_datetime_safe();
			$postarr['post_status']   = 'future';
			$postarr['post_date']     = $dt['local'];
			$postarr['post_date_gmt'] = $dt['gmt'];
			$status_label             = 'future(' . $dt['local'] . ')';
		} else {
			$postarr['post_status'] = 'publish';
			$status_label           = 'publish';
		}

		$post_id = wp_insert_post( $postarr, true );

		if ( is_wp_error( $post_id ) ) {
			MRHD_Logger::add( 'error', $keyword, 'wp_insert_post: ' . $post_id->get_error_message() );
			return;
		}

		// アイキャッチ自動生成（GDが使える場合）。
		if ( ! empty( $s['eyecatch_enabled'] ) && class_exists( 'MRHD_Image' ) && MRHD_Image::available() ) {
			MRHD_Image::generate_and_attach( (int) $post_id, $title );
		}

		MRHD_Logger::add(
			'success',
			$keyword,
			/* translators: 1: post ID, 2: status */
			sprintf( __( '投稿ID %1$d を「%2$s」で作成しました。', 'maruhide-ai-autopost' ), (int) $post_id, $status_label ) . $note
		);
	}

	/**
	 * キーワードをローテーション選択（choose_keyword 相当・重複回避）。
	 *
	 * @return string
	 */
	private function choose_keyword() {
		$s     = mrhd_get_settings();
		$lines = array_values(
			array_filter(
				array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) $s['keywords'] ) ),
				static function ( $l ) {
					return '' !== $l;
				}
			)
		);
		if ( empty( $lines ) ) {
			return '';
		}
		$count = count( $lines );
		$idx   = (int) get_option( 'mrhd_kw_index', 0 );
		if ( $idx < 0 || $idx >= $count ) {
			$idx = 0;
		}
		$keyword = $lines[ $idx ];
		update_option( 'mrhd_kw_index', ( $idx + 1 ) % $count, false );
		return $keyword;
	}

	/**
	 * プロンプト生成（品質重視・誇張禁止・H1不使用）。
	 *
	 * @param string $keyword キーワード。
	 * @return string
	 */
	private function build_prompt( $keyword ) {
		return sprintf(
			"あなたはプロのSEOライターです。次のキーワードについて、日本語で正確かつ有用なSEO記事を書いてください。\n" .
			"キーワード: %s\n\n" .
			"品質要件（厳守）:\n" .
			"- 専門用語・制度名・固有名詞は正確に使う。造語や曖昧な言い換えをしない（例：税の「控除」を「免除」「還付」「権利」などと不正確に言い換えない）。\n" .
			"- 事実・数値・制度の要件・手順は正確に書く。不確実な点は断定せず、一般的な範囲の説明にとどめる。\n" .
			"- 読者がそのまま実行できる、具体的で誤りのない記述にする。\n" .
			"- 冗長な言い換えや意味の重複を避け、自然で読みやすい日本語にする。\n" .
			"- 誇張・虚偽・根拠のない断定をしない。タイトル・本文とも「完全」「絶対」「100%%」「必ず」「最強」などの誇張表現を使わない。\n\n" .
			"出力形式（厳守）:\n" .
			"- 1行目: 記事タイトルのみ（「タイトル:」等の接頭辞や記号を付けない）。\n" .
			"- 2行目以降: HTML本文。見出しは <h2> / <h3>、段落は <p> を使う。<h1> は使わない（タイトルが見出しになるため）。\n" .
			"- 本文は2000文字以上。",
			$keyword
		);
	}

	/**
	 * 本文組立（CTA＋AI開示ラベリング）。
	 *
	 * @param string $body 生成本文。
	 * @param array  $s    設定。
	 * @return string
	 */
	private function compose_content( $body, $s ) {
		$out = $body;
		if ( ! empty( $s['cta'] ) ) {
			$out .= "\n\n" . $s['cta'];
		}
		if ( ! empty( $s['ai_disclosure'] ) ) {
			$out .= "\n\n" . '<p class="mrhd-ai-disclosure"><em>' . esc_html__( 'この記事はAIを用いて作成されました。', 'maruhide-ai-autopost' ) . '</em></p>';
		}
		return $out;
	}

	/**
	 * 予約公開の日時を安全に算出（get_publish_datetime_safe 相当・タイムゾーン対応・重複回避）。
	 *
	 * @return array {local, gmt}（'Y-m-d H:i:s'）。
	 */
	private function get_publish_datetime_safe() {
		$s      = mrhd_get_settings();
		$tz     = wp_timezone();
		$now    = new DateTime( 'now', $tz );
		$target = DateTime::createFromFormat( 'Y-m-d H:i', $now->format( 'Y-m-d' ) . ' ' . $s['post_time'], $tz );
		if ( false === $target ) {
			$target = clone $now;
			$target->setTime( 20, 0, 0 );
		}
		if ( $target <= $now ) {
			$target->modify( '+1 day' );
		}
		// 既存の予約投稿と同時刻なら1日ずらして重複回避。
		$guard = 0;
		while ( $guard++ < 30 && $this->slot_taken( $target ) ) {
			$target->modify( '+1 day' );
		}
		$gmt = clone $target;
		$gmt->setTimezone( new DateTimeZone( 'UTC' ) );
		return array(
			'local' => $target->format( 'Y-m-d H:i:s' ),
			'gmt'   => $gmt->format( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * 指定日時に既存のfuture投稿があるか。
	 *
	 * @param DateTime $dt サイトTZの日時。
	 * @return bool
	 */
	private function slot_taken( $dt ) {
		$target = $dt->format( 'Y-m-d H:i:s' );
		$ids    = get_posts(
			array(
				'post_status'      => 'future',
				'numberposts'      => 50,
				'fields'           => 'ids',
			)
		);
		foreach ( (array) $ids as $id ) {
			if ( get_post_field( 'post_date', $id ) === $target ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 投稿者ID決定（起動ユーザー→管理者→1）。
	 *
	 * @param array $args ジョブ引数。
	 * @return int
	 */
	private function author_id( $args ) {
		$author = ( is_array( $args ) && isset( $args['author'] ) ) ? absint( $args['author'] ) : 0;
		if ( $author && get_userdata( $author ) ) {
			return $author;
		}
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		);
		return ! empty( $admins ) ? (int) $admins[0] : 1;
	}

	/**
	 * 設定ページへリダイレクト。
	 *
	 * @param string $notice 通知キー。
	 * @return void
	 */
	private function redirect_back( $notice = '' ) {
		$url = add_query_arg( array( 'page' => MRHD_Settings::PAGE ), admin_url( 'options-general.php' ) );
		if ( '' !== $notice ) {
			$url = add_query_arg( 'mrhd_notice', $notice, $url );
		}
		wp_safe_redirect( $url );
		exit;
	}
}
