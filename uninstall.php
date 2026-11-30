<?php
/**
 * حذف داده‌ها هنگام حذف افزونه از پیشخوان وردپرس.
 * M2 FIX: حذف دسته‌ای پیوست‌ها به جای بارگذاری همه در حافظه.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// جدول‌ها.
foreach ( array( 'balepay_transactions', 'balepay_receipts', 'balepay_cards' ) as $t ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$t}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

// گزینه‌ها.
delete_option( 'balepay_db_version' );
delete_option( 'balepay_payment_timeout_minutes' );
delete_option( 'balepay_bot_token' );
delete_option( 'balepay_provider_token' );
delete_option( 'balepay_webhook_secret' );
delete_option( 'balepay_sandbox_mode' );
delete_option( 'woocommerce_balepay_wallet_settings' );
delete_option( 'woocommerce_balepay_c2c_settings' );

// پاک کردن رویدادهای زمان‌بندی‌شده.
wp_clear_scheduled_hook( 'balepay_check_pending_receipts' );

// M2 FIX: حذف دسته‌ای پیوست‌های رسید (حداکثر ۱۰۰ تا در هر دور).
$batch = 100;
while ( true ) {
	$ids = get_posts( array(
		'post_type'      => 'attachment',
		'posts_per_page' => $batch,
		'meta_key'       => '_balepay_order_id',
		'fields'         => 'ids',
	) );
	if ( empty( $ids ) ) {
		break;
	}
	foreach ( $ids as $aid ) {
		wp_delete_attachment( $aid, true );
	}
	usleep( 200000 ); // ۲۰۰ms مکث برای جلوگیری از timeout.
}

// پاک‌سازی دایرکتوری لاگ.
$uploads = wp_upload_dir();
$log_dir = trailingslashit( $uploads['basedir'] ) . 'balepay-logs';
if ( is_dir( $log_dir ) ) {
	$files = glob( $log_dir . '/*' );
	if ( $files ) {
		foreach ( $files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
	}
	rmdir( $log_dir );
}