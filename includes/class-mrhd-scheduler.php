<?php
/**
 * スケジューラ（M2）：毎日自動生成イベント＋投稿漏れ自動publishスイーパー。
 *
 * - mrhd_daily_event（daily・投稿時刻起点）：1件生成をエンキュー。
 * - mrhd_sweep_event（hourly）：公開時刻を過ぎても future のまま滞留した投稿を自動 publish（fix_missed_posts 相当・3層防御の第3層）。
 * - 設定保存時に自動で再スケジュール。
 *
 * @package Maruhide_AI_AutoPost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * cronスケジュール管理。
 */
class MRHD_Scheduler {

	const DAILY_HOOK = 'mrhd_daily_event';
	const SWEEP_HOOK = 'mrhd_sweep_event';

	/**
	 * フック登録。
	 *
	 * @return void
	 */
	public function hooks() {
		add_action( self::DAILY_HOOK, array( $this, 'run_daily' ) );
		add_action( self::SWEEP_HOOK, array( $this, 'run_sweep' ) );
		// 設定保存で再スケジュール。
		add_action( 'update_option_' . MRHD_OPTION_KEY, array( $this, 'reschedule' ) );
		add_action( 'add_option_' . MRHD_OPTION_KEY, array( $this, 'reschedule' ) );
	}

	/**
	 * 再スケジュール（設定保存・有効化から呼ぶ）。
	 *
	 * @return void
	 */
	public function reschedule() {
		// 投稿漏れスイーパ（1時間毎）。
		wp_clear_scheduled_hook( self::SWEEP_HOOK );
		wp_schedule_event( time() + 300, 'hourly', self::SWEEP_HOOK );

		// 毎日自動生成（設定ON時のみ）。
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		$s = mrhd_get_settings();
		if ( ! empty( $s['auto_enabled'] ) ) {
			wp_schedule_event( $this->next_post_time_ts(), 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * 全スケジュール解除（無効化・アンインストールから）。
	 *
	 * @return void
	 */
	public function clear() {
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		wp_clear_scheduled_hook( self::SWEEP_HOOK );
	}

	/**
	 * 毎日自動生成：1件エンキュー。
	 *
	 * @return void
	 */
	public function run_daily() {
		$generator = new MRHD_Generator();
		$generator->enqueue_generation( '', true );
	}

	/**
	 * 投稿漏れスイーパ：公開時刻を過ぎた future 投稿を publish する。
	 *
	 * @return void
	 */
	public function run_sweep() {
		$now_gmt = current_time( 'mysql', true ); // GMT。
		$ids     = get_posts(
			array(
				'post_status'      => 'future',
				'numberposts'      => 50,
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		$count = 0;
		foreach ( (array) $ids as $id ) {
			$gmt = get_post_field( 'post_date_gmt', $id );
			if ( $gmt && '0000-00-00 00:00:00' !== $gmt && $gmt <= $now_gmt ) {
				wp_publish_post( $id );
				++$count;
			}
		}
		if ( $count > 0 ) {
			MRHD_Logger::add(
				'published',
				'',
				/* translators: %d: number of posts */
				sprintf( __( '投稿漏れ %d 件を自動公開しました。', 'maruhide-ai-autopost' ), $count )
			);
		}
	}

	/**
	 * 次回の投稿時刻のタイムスタンプ（サイトTZ対応）。
	 *
	 * @return int
	 */
	private function next_post_time_ts() {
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
		return $target->getTimestamp();
	}
}
