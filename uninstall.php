<?php
/**
 * アンインストール時のクリーンアップ。
 *
 * @package Maruhide_AI_AutoPost
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// スケジュール解除。
wp_clear_scheduled_hook( 'mrhd_daily_event' );
wp_clear_scheduled_hook( 'mrhd_sweep_event' );

// 計測テーブル削除。
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'mrhd_runs' );

// オプション削除。
delete_option( 'mrhd_settings' );
delete_option( 'mrhd_log' );        // 旧・表示ログ。
delete_option( 'mrhd_kw_index' );
delete_option( 'mrhd_stats' );      // 旧・集計。
delete_option( 'mrhd_runlog' );     // 旧・明細。
delete_option( 'mrhd_db_version' ); // 計測テーブルのスキーマ版。
