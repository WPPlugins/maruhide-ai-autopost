<?php
/**
 * 実測サマリー（ドッグフーディング用の永続計測）— 専用テーブル版。
 *
 * v0.4.4：optionのread-modify-write（同時書き込みで更新がロストする）を廃し、
 * 1イベント＝1行の atomic INSERT（専用テーブル `{prefix}mrhd_runs`）に移行。
 *   - 高速連打・並行ワーカーでもイベントを取りこぼさない（成功＞投入の不整合が起きない）。
 *   - 旧50件/500件の上限を撤廃（集計は全件を COUNT で正確に算出）。
 *
 * 単一集約点 MRHD_Logger::add() から record() が呼ばれる（generator/scheduler は無改変）。
 *
 * @package Maruhide_AI_AutoPost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 永続計測（専用テーブル：集計＋明細＋CSV）。
 */
class MRHD_Stats {

	/** テーブルスキーマのバージョン。 */
	const DB_VERSION = '1';

	/** スキーマバージョンを記録する option キー。 */
	const DB_VERSION_KEY = 'mrhd_db_version';

	/** 集計対象の状態。 */
	const STATUSES = array( 'queued', 'retry', 'error', 'success', 'published' );

	/** maybe_install の1リクエスト1回ガード。 */
	private static $install_checked = false;

	/**
	 * テーブル名（プレフィックス付き）。
	 *
	 * @return string
	 */
	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'mrhd_runs';
	}

	/**
	 * テーブル作成（有効化フック・dbDelta）。旧option計測データも掃除する。
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			run_time datetime NOT NULL,
			status varchar(20) NOT NULL DEFAULT '',
			keyword varchar(191) NOT NULL DEFAULT '',
			message text NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY run_time (run_time)
		) $charset;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( self::DB_VERSION_KEY, self::DB_VERSION, false );
		self::cleanup_legacy_options();
		self::$install_checked = true;
	}

	/**
	 * テーブル未作成/旧バージョンなら作成（init から安全網として1回だけ）。
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( self::$install_checked ) {
			return;
		}
		self::$install_checked = true;
		if ( (string) get_option( self::DB_VERSION_KEY, '' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * 旧option計測データを削除（テーブル移行後は不要）。
	 *
	 * @return void
	 */
	private static function cleanup_legacy_options() {
		delete_option( 'mrhd_stats' );   // 旧集計。
		delete_option( 'mrhd_runlog' );  // 旧明細。
		delete_option( 'mrhd_log' );     // 旧表示ログ。
	}

	/**
	 * 1イベントを記録（atomic INSERT・取りこぼし無し）。
	 * MRHD_Logger::add() から毎回呼ばれる。
	 *
	 * @param string $status  queued|retry|error|success|published|other。
	 * @param string $keyword キーワード。
	 * @param string $message メッセージ。
	 * @return void
	 */
	public static function record( $status, $keyword, $message ) {
		global $wpdb;
		self::maybe_install();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			self::table(),
			array(
				'run_time' => current_time( 'mysql' ),
				'status'   => (string) $status,
				'keyword'  => function_exists( 'mb_substr' ) ? mb_substr( (string) $keyword, 0, 191 ) : substr( (string) $keyword, 0, 191 ),
				'message'  => (string) $message,
			),
			array( '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * 集計の初期構造。
	 *
	 * @return array
	 */
	private static function default_aggregate() {
		return array(
			'counts'     => array(
				'queued'    => 0,
				'retry'     => 0,
				'error'     => 0,
				'success'   => 0,
				'published' => 0,
				'other'     => 0,
			),
			'first_time' => '',
			'last_time'  => '',
			'total'      => 0,
		);
	}

	/**
	 * 集計をテーブルから算出（状態別 COUNT・全件・正確）。
	 *
	 * @return array
	 */
	public static function get_aggregate() {
		global $wpdb;
		$table = self::table();
		$agg   = self::default_aggregate();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS c FROM %i GROUP BY status', $table ), ARRAY_A );
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$st = in_array( $r['status'], self::STATUSES, true ) ? $r['status'] : 'other';
				$agg['counts'][ $st ] += (int) $r['c'];
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$meta = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS total, MIN(run_time) AS first_time, MAX(run_time) AS last_time FROM %i', $table ), ARRAY_A );
		if ( $meta ) {
			$agg['total']      = (int) $meta['total'];
			$agg['first_time'] = $meta['first_time'] ? (string) $meta['first_time'] : '';
			$agg['last_time']  = $meta['last_time'] ? (string) $meta['last_time'] : '';
		}
		return $agg;
	}

	/**
	 * CSV用の明細を取得（全件・新しい順）。
	 *
	 * @return array 各要素 {time, status, keyword, message}。
	 */
	public static function get_detail() {
		return self::rows( 0 );
	}

	/**
	 * 直近N件を取得（表示用）。
	 *
	 * @param int $limit 件数（0で全件）。
	 * @return array
	 */
	private static function rows( $limit = 50 ) {
		global $wpdb;
		$table = self::table();
		if ( $limit > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$res = $wpdb->get_results( $wpdb->prepare( 'SELECT run_time, status, keyword, message FROM %i ORDER BY id DESC LIMIT %d', $table, (int) $limit ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$res = $wpdb->get_results( $wpdb->prepare( 'SELECT run_time, status, keyword, message FROM %i ORDER BY id DESC', $table ), ARRAY_A );
		}
		$out = array();
		if ( is_array( $res ) ) {
			foreach ( $res as $r ) {
				$out[] = array(
					'time'    => $r['run_time'],
					'status'  => $r['status'],
					'keyword' => $r['keyword'],
					'message' => $r['message'],
				);
			}
		}
		return $out;
	}

	/**
	 * 集計から派生指標を算出（母数・成功率など・すべて実数）。
	 *
	 * @return array
	 */
	public static function derived() {
		$agg     = self::get_aggregate();
		$c       = $agg['counts'];
		$queued  = (int) $c['queued'];
		$success = (int) $c['success'];
		$error   = (int) $c['error'];
		$done    = $success + $error;                 // 完了＝終端に達したジョブ数。
		$pending = max( 0, $queued - $done );         // 未完了＝投入−完了（滞留/欠落の検知）。
		$rate    = ( $done > 0 ) ? round( $success / $done * 100, 1 ) : null; // 成功率＝成功/完了。

		return array(
			'queued'    => $queued,
			'success'   => $success,
			'error'     => $error,
			'retry'     => (int) $c['retry'],
			'published' => (int) $c['published'],
			'done'      => $done,
			'pending'   => $pending,
			'rate'      => $rate, // null=まだ完了ジョブ無し。
			'first'     => $agg['first_time'],
			'last'      => $agg['last_time'],
		);
	}

	/**
	 * 実測サマリーを管理画面に描画。
	 *
	 * @return void
	 */
	public static function render_summary() {
		$d        = self::derived();
		$rate_txt = ( null === $d['rate'] ) ? '—' : $d['rate'] . '%';

		echo '<table class="widefat striped" style="max-width:640px;">';
		echo '<tbody>';
		self::row( __( '生成ジョブ投入（queued）', 'maruhide-ai-autopost' ), (string) $d['queued'] );
		self::row( __( '完了（成功＋最終失敗）', 'maruhide-ai-autopost' ), (string) $d['done'] );
		self::row( __( '記事作成成功（success）', 'maruhide-ai-autopost' ), (string) $d['success'] );
		self::row( __( '最終失敗（error）', 'maruhide-ai-autopost' ), (string) $d['error'] );
		self::row(
			'<strong>' . esc_html__( '成功率（成功÷完了）', 'maruhide-ai-autopost' ) . '</strong>',
			'<strong>' . esc_html( $rate_txt ) . '</strong>',
			true
		);
		self::row( __( '自動リトライ発生（retry）', 'maruhide-ai-autopost' ), (string) $d['retry'] );
		self::row( __( '投稿漏れ自動復旧（published）', 'maruhide-ai-autopost' ), (string) $d['published'] );
		self::row(
			__( '未完了＝投入−完了（滞留/欠落の目安）', 'maruhide-ai-autopost' ),
			(string) $d['pending']
		);
		self::row( __( '計測開始', 'maruhide-ai-autopost' ), '' !== $d['first'] ? $d['first'] : '—' );
		self::row( __( '最終記録', 'maruhide-ai-autopost' ), '' !== $d['last'] ? $d['last'] : '—' );
		echo '</tbody></table>';

		echo '<p class="description">' . esc_html__(
			'成功率＝success÷（success＋error）。未完了が積み上がる場合は、非同期ワーカーがwp-cron発火不足やmax_execution_timeで滞留している可能性（本番はAction Scheduler＋実cronで対処）。数字はこの環境の実測です。',
			'maruhide-ai-autopost'
		) . '</p>';
	}

	/**
	 * 生成ログ（直近N件）を管理画面に描画。
	 *
	 * @param int $limit 件数。
	 * @return void
	 */
	public static function render_log( $limit = 50 ) {
		$log = self::rows( max( 1, (int) $limit ) );
		if ( empty( $log ) ) {
			echo '<p>' . esc_html__( 'ログはまだありません。', 'maruhide-ai-autopost' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( '日時', 'maruhide-ai-autopost' ) . '</th>';
		echo '<th>' . esc_html__( '状態', 'maruhide-ai-autopost' ) . '</th>';
		echo '<th>' . esc_html__( 'キーワード', 'maruhide-ai-autopost' ) . '</th>';
		echo '<th>' . esc_html__( 'メッセージ', 'maruhide-ai-autopost' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $log as $r ) {
			echo '<tr>';
			echo '<td>' . esc_html( isset( $r['time'] ) ? $r['time'] : '' ) . '</td>';
			echo '<td>' . esc_html( isset( $r['status'] ) ? $r['status'] : '' ) . '</td>';
			echo '<td>' . esc_html( isset( $r['keyword'] ) ? $r['keyword'] : '' ) . '</td>';
			echo '<td>' . esc_html( isset( $r['message'] ) ? $r['message'] : '' ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * サマリー表の1行を描画。
	 *
	 * @param string $label     指標名（HTML可）。
	 * @param string $value     値。
	 * @param bool   $value_raw true なら $value を素通し（呼び出し側でエスケープ済み）。
	 * @return void
	 */
	private static function row( $label, $value, $value_raw = false ) {
		echo '<tr><td>' . wp_kses_post( $label ) . '</td><td>';
		echo $value_raw ? wp_kses_post( $value ) : esc_html( $value );
		echo '</td></tr>';
	}

	/**
	 * 明細ログをCSVでダウンロード（admin-post: mrhd_export_csv）。
	 *
	 * @return void
	 */
	public static function export_csv() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '権限がありません。', 'maruhide-ai-autopost' ) );
		}
		check_admin_referer( 'mrhd_export_csv' );

		$rows     = self::get_detail();
		$filename = 'mrhd-runlog-' . gmdate( 'Ymd-His' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		// phpcs:disable WordPress.WP.AlternativeFunctions -- CSVをブラウザへストリーム配信するため php://output を使用（WP_Filesystem は該当しない）。
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // Excel(日本語)向けBOM。
		fputcsv( $out, array( 'time', 'status', 'keyword', 'message' ) );
		foreach ( $rows as $r ) {
			fputcsv(
				$out,
				array(
					isset( $r['time'] ) ? $r['time'] : '',
					isset( $r['status'] ) ? $r['status'] : '',
					isset( $r['keyword'] ) ? $r['keyword'] : '',
					isset( $r['message'] ) ? $r['message'] : '',
				)
			);
		}
		fclose( $out );
		// phpcs:enable WordPress.WP.AlternativeFunctions
		exit;
	}

	/**
	 * 計測をリセット（テーブルを空にし、旧optionも掃除）。
	 *
	 * @return void
	 */
	public static function reset() {
		global $wpdb;
		self::maybe_install();
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
		self::cleanup_legacy_options();
	}

	/**
	 * 計測リセット処理（admin-post: mrhd_reset_stats）。
	 *
	 * @return void
	 */
	public static function handle_reset() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '権限がありません。', 'maruhide-ai-autopost' ) );
		}
		check_admin_referer( 'mrhd_reset_stats' );

		self::reset();

		$url = add_query_arg(
			array(
				'page'        => MRHD_Settings::PAGE,
				'mrhd_notice' => 'reset',
			),
			admin_url( 'options-general.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * アンインストール時：テーブル削除＋旧option削除。
	 *
	 * @return void
	 */
	public static function drop() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		delete_option( self::DB_VERSION_KEY );
		self::cleanup_legacy_options();
	}
}
