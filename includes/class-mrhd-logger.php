<?php
/**
 * 生成ジョブの履歴ログ（薄いファサード）。
 *
 * v0.4.4：実体を MRHD_Stats（専用テーブル）へ委譲。
 * 旧・option `mrhd_log`（最新50件・read-modify-write）は廃止（同時書き込みで取りこぼしていたため）。
 * generator/scheduler は従来どおり MRHD_Logger::add() を呼ぶ（呼び出し元は無改変）。
 *
 * @package Maruhide_AI_AutoPost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ログ記録・表示（MRHD_Stats へ委譲）。
 */
class MRHD_Logger {

	/**
	 * ログ追加（＝計測へ1イベント記録）。
	 *
	 * @param string $status  queued|retry|error|success|published。
	 * @param string $keyword キーワード。
	 * @param string $message メッセージ。
	 * @return void
	 */
	public static function add( $status, $keyword, $message ) {
		if ( class_exists( 'MRHD_Stats' ) ) {
			MRHD_Stats::record( $status, $keyword, $message );
		}
	}

	/**
	 * 表示ログをクリア（＝計測リセット）。
	 *
	 * @return void
	 */
	public static function clear() {
		if ( class_exists( 'MRHD_Stats' ) ) {
			MRHD_Stats::reset();
		}
	}

	/**
	 * 管理画面用テーブル描画（直近50件）。
	 *
	 * @return void
	 */
	public static function render() {
		if ( class_exists( 'MRHD_Stats' ) ) {
			MRHD_Stats::render_log( 50 );
		}
	}
}
