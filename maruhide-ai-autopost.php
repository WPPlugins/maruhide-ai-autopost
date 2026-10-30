<?php
/**
 * Plugin Name:       Maruhide Postkeeper - AI Auto-Post & Recovery
 * Description:       AIで記事を生成し、予約投稿・失敗自動リトライ・投稿漏れ自動publishまで「運用」を自動化するプラグイン（BYOK / Bring Your Own Key）。すべての機能を無料で利用できます。
 * Version:           0.6.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            マルヒデ開発部
 * Author URI:        https://x.com/ore_chusotsu
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       maruhide-ai-autopost
 *
 * @package Maruhide_AI_AutoPost
 *
 * ── 開発メモ ──────────────────────────────────────────────
 * BYOK：利用者自身の Claude / OpenAI APIキーを利用者WP内に保存し、マルヒデはキーを預からない。
 * 規約遵守（2026-07-02 一次確認）：AI開示ラベリング＝既定ON／下書きレビューモード＝既定ON。
 * M2：毎日自動生成・自動リトライ（最大3回）・投稿漏れ自動publishスイーパー・重複KWローテ・予約投稿。
 * 0.6.0：出力上限での途中終了を失敗扱いに／思考ブロック対応／WordPress AI Client（7.0+）対応／スイーパー対象範囲。
 * すべての機能は無料で動作する（ライセンスによる機能制限なし）。アイキャッチ自動生成を同梱。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // 直接アクセス禁止
}

/* 定数 */
define( 'MRHD_VERSION', '0.6.0' );
define( 'MRHD_PLUGIN_FILE', __FILE__ );
define( 'MRHD_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MRHD_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'MRHD_OPTION_KEY', 'mrhd_settings' );

require_once MRHD_PLUGIN_DIR . 'includes/class-mrhd-settings.php';
require_once MRHD_PLUGIN_DIR . 'includes/class-mrhd-stats.php';
require_once MRHD_PLUGIN_DIR . 'includes/class-mrhd-logger.php';
require_once MRHD_PLUGIN_DIR . 'includes/class-mrhd-image.php';
require_once MRHD_PLUGIN_DIR . 'includes/class-mrhd-api-client.php';
require_once MRHD_PLUGIN_DIR . 'includes/class-mrhd-generator.php';
require_once MRHD_PLUGIN_DIR . 'includes/class-mrhd-scheduler.php';

/**
 * デフォルト設定（規約準拠の安全側を既定に）。
 *
 * @return array
 */
function mrhd_default_settings() {
	return array(
		'provider'         => 'anthropic', // anthropic | openai | wp_ai（WordPress 7.0+ の AI Client）
		'api_key'          => '',          // BYOK：利用者のキー（マルヒデは受け取らない）
		'model'            => 'claude-sonnet-5-5',
		'keywords'         => '',
		'post_time'        => '20:00',
		'cta'              => '',
		'eyecatch_enabled' => 1, // アイキャッチ自動生成
		'ai_disclosure'    => 1, // AI生成の開示ラベリング（既定ON・規約要件）
		'review_mode'      => 1, // 下書き/レビュー投稿モード（既定ON・human-in-the-loop）
		'auto_enabled'     => 0, // 毎日自動生成（既定OFF）
		'schedule_publish' => 0, // 予約公開（レビューモードOFF時）
		'sweep_scope'      => 'all', // 投稿漏れスイーパーの対象：all（サイト内の全投稿・従来どおり）| own（本プラグイン作成分のみ）
	);
}

/**
 * 保存済み設定をデフォルトとマージして取得。
 *
 * @return array
 */
function mrhd_get_settings() {
	$saved = get_option( MRHD_OPTION_KEY, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return wp_parse_args( $saved, mrhd_default_settings() );
}

/**
 * 記事検証（bot.py validate_article をWP向けに調整）。
 *
 * WordPress では投稿タイトルがH1として描画されるため、bot.py と異なり本文中の <h1> は要求しない。
 * 代わりに最低文字数と構造見出し(<h2>)の存在をチェックする。
 *
 * @param string $content 本文HTML。
 * @return true|WP_Error
 */
function mrhd_validate_article( $content ) {
	$text = trim( wp_strip_all_tags( (string) $content ) );
	$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );

	if ( $len < 800 ) {
		/* translators: %d: character count */
		return new WP_Error( 'mrhd_too_short', sprintf( __( '本文が短すぎます（%d文字）。', 'maruhide-ai-autopost' ), $len ) );
	}
	if ( false === stripos( (string) $content, '<h2' ) ) {
		return new WP_Error( 'mrhd_no_heading', __( '見出し（<h2>）が見つかりません。', 'maruhide-ai-autopost' ) );
	}
	return true;
}

/* 有効化：初期設定を投入＋スケジュール登録 */
register_activation_hook( __FILE__, 'mrhd_activate' );
/**
 * 有効化フック。
 *
 * @return void
 */
function mrhd_activate() {
	if ( false === get_option( MRHD_OPTION_KEY, false ) ) {
		add_option( MRHD_OPTION_KEY, mrhd_default_settings() );
	}
	MRHD_Stats::install(); // 計測用テーブル作成（＋旧option掃除）。
	$scheduler = new MRHD_Scheduler();
	$scheduler->reschedule();
}

/* 無効化：スケジュール全解除 */
register_deactivation_hook( __FILE__, 'mrhd_deactivate' );
/**
 * 無効化フック。
 *
 * @return void
 */
function mrhd_deactivate() {
	$scheduler = new MRHD_Scheduler();
	$scheduler->clear();
}

/* 初期化 */
add_action( 'plugins_loaded', 'mrhd_init' );
/**
 * プラグイン初期化。
 *
 * @return void
 */
function mrhd_init() {
	// WordPress.org 配布時は翻訳が自動読込されるため、手動のテキストドメイン読込は不要（WP 4.6+）。

	MRHD_Stats::maybe_install(); // テーブル未作成/旧バージョンなら作成（再有効化しない導入経路の安全網）。

	$generator = new MRHD_Generator();
	$generator->hooks();

	$scheduler = new MRHD_Scheduler();
	$scheduler->hooks();

	// 実測サマリーのCSV出力・計測リセット（admin-post・nonce/権限付き）。
	add_action( 'admin_post_mrhd_export_csv', array( 'MRHD_Stats', 'export_csv' ) );
	add_action( 'admin_post_mrhd_reset_stats', array( 'MRHD_Stats', 'handle_reset' ) );

	if ( is_admin() ) {
		$settings = new MRHD_Settings();
		$settings->hooks();
	}
}
