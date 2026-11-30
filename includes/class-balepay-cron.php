<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * وظایف زمان‌بندی‌شده:
 * - انقضای خودکار پرداخت‌های معوق
 * - اعتبارسنجی مجدد تراکنش‌های در انتظار
 * - پاک‌سازی رسیدهای یتیم
 */
class BalePay_Cron {

	public static function init() {
		add_action( 'balepay_check_pending_receipts', array( __CLASS__, 'expire_and_validate' ) );
		add_action( 'balepay_weekly_maintenance', array( __CLASS__, 'cleanup_old_logs' ) );
		if ( ! wp_next_scheduled( 'balepay_weekly_maintenance' ) && ! wp_installing() ) {
			wp_schedule_event( time() + 86400, 'weekly', 'balepay_weekly_maintenance' );
		}
	}

	/**
	 * فاز ۴: نگهداری و پاک‌سازی لاگ‌ها و ردیف‌های آزمایشی قدیمی‌تر از ۳۰ روز
	 */
	public static function cleanup_old_logs() {
		global $wpdb;
		$table = BalePay_Transactions::table_tx();
		// آرشیو و حذف تراکنش‌های منقضی‌شده بسیار قدیمی (بیش از ۹۰ روز)
		$wpdb->query( "DELETE FROM {$table} WHERE status = 'expired' AND created_at < DATE_SUB(NOW(), INTERVAL 90 DAY)" );
		BalePay_Log::info( 'BalePay weekly cleanup executed.' );
	}

	public static function expire_and_validate() {
		global $wpdb;
		$table   = BalePay_Transactions::table_tx();
		$timeout = (int) get_option( 'balepay_payment_timeout_minutes', 60 );
		$now     = current_time( 'mysql' );

		// C2 FIX: استفاده از get_results به جای get_col برای دریافت دو ستون.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, order_id FROM {$table} WHERE status = %s AND created_at < DATE_SUB(%s, INTERVAL %d MINUTE)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'pending',
				$now,
				$timeout
			)
		);

		foreach ( $rows as $row ) {
			BalePay_Transactions::set_status( $row->id, 'expired', 'انقضای خودکار بر اساس مهلت تعیین‌شده.' );
			$order = wc_get_order( (int) $row->order_id );
			if ( $order && $order->has_status( 'on-hold' ) ) {
				$order->update_status( 'cancelled', __( '[بله‌پی] مهلت پرداخت به پایان رسید.', 'balepay' ) );
				BalePay_Notifier::send_email( 'order_cancelled_timeout', $order );
			}
			BalePay_Log::info( "Tx #{$row->id} auto-expired." );
		}

		// بازبینی مجدد موارد در انتظار.
		$pending = BalePay_Transactions::get_pending( 50 );
		foreach ( $pending as $tx ) {
			$res = BalePay_Transactions::revalidate( $tx->id );
			if ( is_wp_error( $res ) ) {
				BalePay_Log::warning( "Tx #{$tx->id} revalidation failed: " . $res->get_error_message() );
			}
		}

		// پاک‌سازی رسیدهای یتیم.
		$rc_table = BalePay_Transactions::table_rc();
		$orphans = $wpdb->get_results(
			"SELECT r.id FROM {$rc_table} r LEFT JOIN {$wpdb->posts} p ON p.ID = r.attachment_id WHERE r.attachment_id > 0 AND p.ID IS NULL LIMIT 100" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		foreach ( $orphans as $o ) {
			$wpdb->delete( $rc_table, array( 'id' => absint( $o->id ) ) );
			BalePay_Log::info( "Orphan receipt #{$o->id} cleaned." );
		}
	}
}
BalePay_Cron::init();