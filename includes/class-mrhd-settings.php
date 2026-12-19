<?php
/**
 * 設定画面（Settings API）。M0 scaffold。
 *
 * @package Maruhide_AI_AutoPost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 管理画面の設定ページを提供するクラス。
 */
class MRHD_Settings {

	const GROUP = 'mrhd_settings_group';
	const PAGE  = 'mrhd-ai-autopost';

	/**
	 * フック登録。
	 *
	 * @return void
	 */
	public function hooks() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register' ) );
	}

	/**
	 * 設定メニュー追加（設定 > AI自動投稿）。
	 *
	 * @return void
	 */
	public function add_menu() {
		add_options_page(
			__( 'Maruhide Postkeeper - AI Auto-Post & Recovery', 'maruhide-ai-autopost' ),
			__( 'AI自動投稿', 'maruhide-ai-autopost' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	/**
	 * 設定・セクション・フィールド登録。
	 *
	 * @return void
	 */
	public function register() {
		register_setting(
			self::GROUP,
			MRHD_OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => mrhd_default_settings(),
			)
		);

		// API（BYOK）
		add_settings_section( 'mrhd_section_api', __( 'API設定（BYOK）', 'maruhide-ai-autopost' ), array( $this, 'section_api' ), self::PAGE );
		add_settings_field( 'provider', __( 'プロバイダ', 'maruhide-ai-autopost' ), array( $this, 'field_provider' ), self::PAGE, 'mrhd_section_api' );
		add_settings_field( 'api_key', __( 'APIキー', 'maruhide-ai-autopost' ), array( $this, 'field_api_key' ), self::PAGE, 'mrhd_section_api' );
		add_settings_field( 'model', __( 'モデル', 'maruhide-ai-autopost' ), array( $this, 'field_model' ), self::PAGE, 'mrhd_section_api' );

		// コンテンツ
		add_settings_section( 'mrhd_section_content', __( 'コンテンツ設定', 'maruhide-ai-autopost' ), '__return_false', self::PAGE );
		add_settings_field( 'keywords', __( 'キーワード（1行1件）', 'maruhide-ai-autopost' ), array( $this, 'field_keywords' ), self::PAGE, 'mrhd_section_content' );
		add_settings_field( 'post_time', __( '投稿時刻', 'maruhide-ai-autopost' ), array( $this, 'field_post_time' ), self::PAGE, 'mrhd_section_content' );
		add_settings_field( 'cta', __( 'CTA（本文末尾に挿入）', 'maruhide-ai-autopost' ), array( $this, 'field_cta' ), self::PAGE, 'mrhd_section_content' );
		add_settings_field( 'eyecatch_enabled', __( 'アイキャッチ自動生成', 'maruhide-ai-autopost' ), array( $this, 'field_eyecatch' ), self::PAGE, 'mrhd_section_content' );

		// コンプライアンス
		add_settings_section( 'mrhd_section_compliance', __( 'コンプライアンス', 'maruhide-ai-autopost' ), array( $this, 'section_compliance' ), self::PAGE );
		add_settings_field( 'ai_disclosure', __( 'AI生成の開示表示', 'maruhide-ai-autopost' ), array( $this, 'field_ai_disclosure' ), self::PAGE, 'mrhd_section_compliance' );
		add_settings_field( 'review_mode', __( '下書き/レビュー投稿モード', 'maruhide-ai-autopost' ), array( $this, 'field_review_mode' ), self::PAGE, 'mrhd_section_compliance' );

		// 自動化
		add_settings_section( 'mrhd_section_auto', __( '自動化', 'maruhide-ai-autopost' ), array( $this, 'section_auto' ), self::PAGE );
		add_settings_field( 'auto_enabled', __( '毎日自動生成', 'maruhide-ai-autopost' ), array( $this, 'field_auto_enabled' ), self::PAGE, 'mrhd_section_auto' );
		add_settings_field( 'schedule_publish', __( '予約公開', 'maruhide-ai-autopost' ), array( $this, 'field_schedule_publish' ), self::PAGE, 'mrhd_section_auto' );
		add_settings_field( 'sweep_scope', __( '投稿漏れの自動公開', 'maruhide-ai-autopost' ), array( $this, 'field_sweep_scope' ), self::PAGE, 'mrhd_section_auto' );
	}

	/**
	 * 入力のサニタイズ。
	 *
	 * @param array $input 送信値。
	 * @return array
	 */
	public function sanitize( $input ) {
		$current = mrhd_get_settings();
		$out     = mrhd_default_settings();

		$out['provider'] = ( isset( $input['provider'] ) && in_array( $input['provider'], array( 'anthropic', 'openai', 'wp_ai' ), true ) )
			? $input['provider']
			: $current['provider'];

		// APIキー：空送信でクリアしない（マスク表示のため）。明示クリアはチェックボックスで。
		if ( ! empty( $input['clear_api_key'] ) ) {
			$out['api_key'] = '';
		} elseif ( isset( $input['api_key'] ) && '' !== trim( (string) $input['api_key'] ) ) {
			$out['api_key'] = sanitize_text_field( $input['api_key'] );
		} else {
			$out['api_key'] = $current['api_key'];
		}

		$out['model']     = isset( $input['model'] ) ? sanitize_text_field( $input['model'] ) : $current['model'];
		$out['keywords']  = isset( $input['keywords'] ) ? sanitize_textarea_field( $input['keywords'] ) : '';
		$out['post_time'] = ( isset( $input['post_time'] ) && preg_match( '/^\d{2}:\d{2}$/', $input['post_time'] ) )
			? $input['post_time']
			: $current['post_time'];
		$out['cta']           = isset( $input['cta'] ) ? wp_kses_post( $input['cta'] ) : '';
		$out['ai_disclosure']    = empty( $input['ai_disclosure'] ) ? 0 : 1;
		$out['review_mode']      = empty( $input['review_mode'] ) ? 0 : 1;
		$out['auto_enabled']     = empty( $input['auto_enabled'] ) ? 0 : 1;
		$out['schedule_publish'] = empty( $input['schedule_publish'] ) ? 0 : 1;
		$out['eyecatch_enabled'] = empty( $input['eyecatch_enabled'] ) ? 0 : 1;
		$out['sweep_scope']      = ( isset( $input['sweep_scope'] ) && 'own' === $input['sweep_scope'] ) ? 'own' : 'all';

		return $out;
	}

	/* ---- セクション説明 ---- */

	/**
	 * APIセクション説明。
	 *
	 * @return void
	 */
	public function section_api() {
		echo '<p>' . esc_html__( 'BYOK：ご自身のAPIキーを設定してください。生成の対価は各社へ直接お支払いになります。キーはこのサイト内にのみ保存され、外部（開発元）へ送信されません。', 'maruhide-ai-autopost' ) . '</p>';
		echo '<p>' . wp_kses(
			__( '各社の利用規約に従ってご利用ください：<a href="https://www.anthropic.com/legal/aup" target="_blank" rel="noopener noreferrer">Anthropic Usage Policy</a> / <a href="https://openai.com/policies/usage-policies/" target="_blank" rel="noopener noreferrer">OpenAI Usage Policies</a>', 'maruhide-ai-autopost' ),
			array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) )
		) . '</p>';
	}

	/**
	 * コンプライアンスセクション説明。
	 *
	 * @return void
	 */
	public function section_compliance() {
		echo '<p>' . esc_html__( '規約準拠のため、既定では「AI生成の開示表示」と「下書き/レビュー投稿モード」を有効にしています。自動生成コンテンツを外部公開する際は、人による確認（レビュー）とAI利用の開示が求められます。', 'maruhide-ai-autopost' ) . '</p>';
	}

	/* ---- フィールド描画 ---- */

	/**
	 * プロバイダ選択。
	 *
	 * @return void
	 */
	public function field_provider() {
		$s = mrhd_get_settings();
		?>
		<select name="<?php echo esc_attr( MRHD_OPTION_KEY ); ?>[provider]">
			<option value="anthropic" <?php selected( $s['provider'], 'anthropic' ); ?>>Anthropic (Claude)</option>
			<option value="openai" <?php selected( $s['provider'], 'openai' ); ?>>OpenAI</option>
			<?php if ( MRHD_API_Client::wp_ai_available() || 'wp_ai' === $s['provider'] ) : ?>
				<option value="wp_ai" <?php selected( $s['provider'], 'wp_ai' ); ?>><?php esc_html_e( 'WordPress AI（設定 > コネクタ のプロバイダを使用）', 'maruhide-ai-autopost' ); ?></option>
			<?php endif; ?>
		</select>
		<?php if ( MRHD_API_Client::wp_ai_available() ) : ?>
			<p class="description"><?php esc_html_e( 'WordPress AI を選ぶと、WordPress 本体の「設定 > コネクタ」に登録したAIプロバイダで生成します（このページのAPIキー・モデルは使いません）。', 'maruhide-ai-autopost' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * APIキー入力（設定済みはマスク＋明示クリア）。
	 *
	 * @return void
	 */
	public function field_api_key() {
		$s      = mrhd_get_settings();
		$is_set = ( '' !== $s['api_key'] );
		?>
		<input type="password" autocomplete="off"
			name="<?php echo esc_attr( MRHD_OPTION_KEY ); ?>[api_key]"
			value=""
			placeholder="<?php echo $is_set ? esc_attr__( '設定済み（変更する場合のみ入力）', 'maruhide-ai-autopost' ) : esc_attr__( 'sk-... / 各社のAPIキー', 'maruhide-ai-autopost' ); ?>"
			class="regular-text" />
		<?php if ( $is_set ) : ?>
			<label style="margin-left:8px;">
				<input type="checkbox" name="<?php echo esc_attr( MRHD_OPTION_KEY ); ?>[clear_api_key]" value="1" />
				<?php esc_html_e( 'キーを削除する', 'maruhide-ai-autopost' ); ?>
			</label>
		<?php endif; ?>
		<p class="description"><?php esc_html_e( 'キーはこのサイトのデータベースに保存されます（開発元へは送信されません）。', 'maruhide-ai-autopost' ); ?></p>
		<?php
	}

	/**
	 * モデル名入力。
	 *
	 * @return void
	 */
	public function field_model() {
		$s = mrhd_get_settings();
		printf(
			'<input type="text" name="%s[model]" value="%s" class="regular-text" />',
			esc_attr( MRHD_OPTION_KEY ),
			esc_attr( $s['model'] )
		);
		echo '<p class="description">' . esc_html__( '例：Anthropic なら claude-sonnet-5-5 / claude-opus-5-5、OpenAI なら各社の現行モデル名。モデルは各社の都合で提供終了することがあるため、生成ログに「モデル名が見つかりません」と出たら現行モデルに変更してください。', 'maruhide-ai-autopost' ) . '</p>';
	}

	/**
	 * キーワード（textarea）。
	 *
	 * @return void
	 */
	public function field_keywords() {
		$s = mrhd_get_settings();
		printf(
			'<textarea name="%s[keywords]" rows="6" class="large-text code" placeholder="%s">%s</textarea>',
			esc_attr( MRHD_OPTION_KEY ),
			esc_attr__( '1行に1キーワード', 'maruhide-ai-autopost' ),
			esc_textarea( $s['keywords'] )
		);
	}

	/**
	 * 投稿時刻。
	 *
	 * @return void
	 */
	public function field_post_time() {
		$s = mrhd_get_settings();
		printf(
			'<input type="time" name="%s[post_time]" value="%s" />',
			esc_attr( MRHD_OPTION_KEY ),
			esc_attr( $s['post_time'] )
		);
	}

	/**
	 * CTA（wp_kses_post 許容）。
	 *
	 * @return void
	 */
	public function field_cta() {
		$s = mrhd_get_settings();
		printf(
			'<textarea name="%s[cta]" rows="4" class="large-text">%s</textarea>',
			esc_attr( MRHD_OPTION_KEY ),
			esc_textarea( $s['cta'] )
		);
	}

	/**
	 * AI開示トグル。
	 *
	 * @return void
	 */
	public function field_ai_disclosure() {
		$s = mrhd_get_settings();
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( MRHD_OPTION_KEY ); ?>[ai_disclosure]" value="1" <?php checked( $s['ai_disclosure'], 1 ); ?> />
			<?php esc_html_e( '記事にAI生成である旨を表示する（推奨）', 'maruhide-ai-autopost' ); ?>
		</label>
		<?php
	}

	/**
	 * レビューモードトグル。
	 *
	 * @return void
	 */
	public function field_review_mode() {
		$s = mrhd_get_settings();
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( MRHD_OPTION_KEY ); ?>[review_mode]" value="1" <?php checked( $s['review_mode'], 1 ); ?> />
			<?php esc_html_e( '公開前に下書きとして保存し、人が確認してから公開する（推奨）', 'maruhide-ai-autopost' ); ?>
		</label>
		<?php
	}

	/**
	 * 自動化セクション説明。
	 *
	 * @return void
	 */
	public function section_auto() {
		echo '<p>' . esc_html__( '毎日自動生成をONにすると、投稿時刻に1件ずつAI記事を生成します。レビューモードがONの間は下書きとして貯まり、人が確認して公開します（規約準拠の推奨設定）。', 'maruhide-ai-autopost' ) . '</p>';
	}

	/**
	 * アイキャッチ自動生成トグル（無料機能）。
	 *
	 * @return void
	 */
	public function field_eyecatch() {
		$s = mrhd_get_settings();
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( MRHD_OPTION_KEY ); ?>[eyecatch_enabled]" value="1" <?php checked( $s['eyecatch_enabled'], 1 ); ?> />
			<?php esc_html_e( '記事にアイキャッチ画像を自動生成する（サーバにGDが必要）', 'maruhide-ai-autopost' ); ?>
		</label>
		<p class="description"><?php esc_html_e( '日本語フォント（BIZ UDゴシック）を同梱しているため、日本語タイトルをそのまま画像に描画します。', 'maruhide-ai-autopost' ); ?></p>
		<?php
	}

	/**
	 * 毎日自動生成トグル。
	 *
	 * @return void
	 */
	public function field_auto_enabled() {
		$s = mrhd_get_settings();
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( MRHD_OPTION_KEY ); ?>[auto_enabled]" value="1" <?php checked( $s['auto_enabled'], 1 ); ?> />
			<?php esc_html_e( '毎日、投稿時刻に1件を自動生成する', 'maruhide-ai-autopost' ); ?>
		</label>
		<?php
	}

	/**
	 * 予約公開トグル。
	 *
	 * @return void
	 */
	public function field_schedule_publish() {
		$s = mrhd_get_settings();
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( MRHD_OPTION_KEY ); ?>[schedule_publish]" value="1" <?php checked( $s['schedule_publish'], 1 ); ?> />
			<?php esc_html_e( '（レビューモードOFF時）即時公開せず、投稿時刻に予約公開する', 'maruhide-ai-autopost' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'レビューモードがONの場合は常に下書き保存が優先されます。', 'maruhide-ai-autopost' ); ?></p>
		<?php
	}

	/**
	 * 投稿漏れスイーパーの対象範囲。
	 *
	 * @return void
	 */
	public function field_sweep_scope() {
		$s = mrhd_get_settings();
		?>
		<select name="<?php echo esc_attr( MRHD_OPTION_KEY ); ?>[sweep_scope]">
			<option value="all" <?php selected( $s['sweep_scope'], 'all' ); ?>><?php esc_html_e( 'サイト内のすべての投稿（予約時刻を過ぎても公開されていないもの）', 'maruhide-ai-autopost' ); ?></option>
			<option value="own" <?php selected( $s['sweep_scope'], 'own' ); ?>><?php esc_html_e( 'このプラグインが作成した投稿だけ', 'maruhide-ai-autopost' ); ?></option>
		</select>
		<p class="description"><?php esc_html_e( '1時間ごとに、予約時刻を過ぎても「予約済み」のまま残った投稿を公開します。他の予約投稿プラグインと併用する場合は「このプラグインが作成した投稿だけ」を選んでください（0.6.0 より前に作成した投稿は対象外になります）。', 'maruhide-ai-autopost' ); ?></p>
		<?php
	}

	/* ---- ページ描画 ---- */

	/**
	 * 設定ページ本体。
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Maruhide Postkeeper - AI Auto-Post & Recovery', 'maruhide-ai-autopost' ); ?>
				<span style="font-size:12px;color:#888;">v<?php echo esc_html( MRHD_VERSION ); ?></span>
			</h1>
			<form action="options.php" method="post">
				<?php
				settings_fields( self::GROUP );
				do_settings_sections( self::PAGE );
				submit_button();
				?>
			</form>

			<?php if ( ! defined( 'MPP_VERSION' ) ) : ?>
				<p class="description" style="margin-top:12px;">
					<?php esc_html_e( '曜日ごとの投稿枠と、関連記事への内部リンクの自動挿入は、別売りの有料アドオン「Maruhide Postkeeper Pro」でできます。この無料版の機能は、すべてそのまま無料で使えます。', 'maruhide-ai-autopost' ); ?>
					<a href="https://maruhide.online/postkeeper-pro/?utm_source=wp-plugin&amp;utm_medium=settings&amp;utm_campaign=postkeeper-free" target="_blank" rel="noopener noreferrer"><?php esc_html_e( '有料アドオンの詳細', 'maruhide-ai-autopost' ); ?></a>
				</p>
			<?php endif; ?>

			<hr />
			<h2><?php esc_html_e( '手動生成（テスト）', 'maruhide-ai-autopost' ); ?></h2>
			<?php
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 表示用の通知フラグのみ。
			$notice = isset( $_GET['mrhd_notice'] ) ? sanitize_key( wp_unslash( $_GET['mrhd_notice'] ) ) : '';
			if ( 'queued' === $notice ) {
				echo '<div class="notice notice-success inline"><p>' . esc_html__( '生成ジョブをキューに追加しました。数分後にログと下書きをご確認ください。', 'maruhide-ai-autopost' ) . '</p></div>';
			} elseif ( 'nokeyword' === $notice ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html__( 'キーワードが設定されていません。', 'maruhide-ai-autopost' ) . '</p></div>';
			} elseif ( 'reset' === $notice ) {
				echo '<div class="notice notice-success inline"><p>' . esc_html__( '計測をリセットしました。ここから新しいベースラインで記録します。', 'maruhide-ai-autopost' ) . '</p></div>';
			}
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'mrhd_generate_now' ); ?>
				<input type="hidden" name="action" value="mrhd_generate_now" />
				<input type="text" name="mrhd_keyword" class="regular-text" placeholder="<?php esc_attr_e( 'キーワード（空欄なら設定の先頭を使用）', 'maruhide-ai-autopost' ); ?>" />
				<?php submit_button( __( '今すぐ生成', 'maruhide-ai-autopost' ), 'secondary', 'submit', false ); ?>
			</form>

			<h2 style="margin-top:24px;"><?php esc_html_e( '実測サマリー（ドッグフーディング）', 'maruhide-ai-autopost' ); ?></h2>
			<p class="description"><?php esc_html_e( '毎日自動生成の実績をここで積み上げます。営業資料兼QAの数字として使えるよう、集計は上限なしで永続保存し、明細は最新500件までCSVで出力できます。クリーンな計測を取り直す場合は「計測をリセット」してから回してください。', 'maruhide-ai-autopost' ); ?></p>
			<?php MRHD_Stats::render_summary(); ?>
			<p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
					<?php wp_nonce_field( 'mrhd_export_csv' ); ?>
					<input type="hidden" name="action" value="mrhd_export_csv" />
					<?php submit_button( __( '明細をCSVで出力', 'maruhide-ai-autopost' ), 'secondary', 'submit', false ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline; margin-left:8px;"
					onsubmit="return confirm('<?php echo esc_js( __( '計測（集計・明細・表示ログ）をすべて消去します。よろしいですか？', 'maruhide-ai-autopost' ) ); ?>');">
					<?php wp_nonce_field( 'mrhd_reset_stats' ); ?>
					<input type="hidden" name="action" value="mrhd_reset_stats" />
					<?php submit_button( __( '計測をリセット', 'maruhide-ai-autopost' ), 'delete', 'submit', false ); ?>
				</form>
			</p>

			<h2 style="margin-top:24px;"><?php esc_html_e( '生成ログ（最新50件）', 'maruhide-ai-autopost' ); ?></h2>
			<?php MRHD_Logger::render(); ?>
		</div>
		<?php
	}
}
