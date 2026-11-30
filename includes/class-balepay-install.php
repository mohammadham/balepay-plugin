<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ساخت/ارتقای جدول‌ها و تنظیمات اولیه هنگام فعال‌سازی.
 */
class BalePay_Install {

	const OPTION_DB_VERSION = 'balepay_db_version';

	public static function activate() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			deactivate_plugins( plugin_basename( BALEPAY_FILE ) );
			return;
		}

		self::create_tables();
		self::schedule_events();

		update_option( self::OPTION_DB_VERSION, BALEPAY_DB_VERSION );
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'balepay_check_pending_receipts' );
	}

	public static function maybe_upgrade() {
		$installed = get_option( self::OPTION_DB_VERSION, '0' );
		if ( version_compare( $installed, BALEPAY_DB_VERSION, '<' ) ) {
			self::create_tables();
			self::schedule_events();
			update_option( self::OPTION_DB_VERSION, BALEPAY_DB_VERSION );
		}
	}

	private static function schedule_events() {
		if ( ! wp_next_scheduled( 'balepay_check_pending_receipts' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'balepay_check_pending_receipts' );
		}
	}

	/**
	 * جدول‌های افزونه:
	 *  - تراکنش‌ها (هر پرداخت یک رکورد)
	 *  - رسیدهای کارت‌به‌کارت (فایل آپلودی + متادیتا)
	 *  - کارت‌های مقصد (چند شماره کارت فروشگاه)
	 */
	private static function create_tables() {
		global $wpdb;

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$charset_collate = $wpdb->get_charset_collate();

		$t_txn   = $wpdb->prefix . 'balepay_transactions';
		$t_rcpt  = $wpdb->prefix . 'balepay_receipts';
		$t_cards = $wpdb->prefix . 'balepay_cards';

		dbDelta(
			"CREATE TABLE {$t_txn} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				order_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				method_id VARCHAR(40) NOT NULL DEFAULT '',
				amount DECIMAL(19,4) NOT NULL DEFAULT 0,
				currency CHAR(5) NOT NULL DEFAULT '',
				status VARCHAR(30) NOT NULL DEFAULT 'pending',
				reference VARCHAR(100) NOT NULL DEFAULT '',
				destination_card VARCHAR(30) NOT NULL DEFAULT '',
				trace_code VARCHAR(40) NOT NULL DEFAULT '',
				version INT UNSIGNED NOT NULL DEFAULT 1,
				idempotency_key VARCHAR(64) NOT NULL DEFAULT '',
				raw_payload LONGTEXT NULL,
				admin_note TEXT NULL,
				verified_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY order_method (order_id, method_id),
				KEY status (status),
				KEY reference (reference),
				KEY idempotency_key (idempotency_key),
				KEY created_at (created_at),
				KEY destination_card (destination_card)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$t_rcpt} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				transaction_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				attachment_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				status VARCHAR(30) NOT NULL DEFAULT 'pending',
				admin_note TEXT NULL,
				verified_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				verified_at DATETIME NULL,
				uploaded_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY transaction_id (transaction_id),
				KEY attachment_id (attachment_id),
				KEY status (status)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$t_cards} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				label VARCHAR(120) NOT NULL DEFAULT '',
				bank VARCHAR(80) NOT NULL DEFAULT '',
				card_number VARCHAR(30) NOT NULL DEFAULT '',
				sheba VARCHAR(40) NOT NULL DEFAULT '',
				holder VARCHAR(120) NOT NULL DEFAULT '',
				is_default TINYINT(1) NOT NULL DEFAULT 0,
				sort_order INT NOT NULL DEFAULT 0,
				enabled TINYINT(1) NOT NULL DEFAULT 1,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY enabled (enabled),
				KEY card_number (card_number)
			) {$charset_collate};"
		);
	}
}