<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Long-polling fallback برای سایت‌هایی که HTTPS/وبهوک ندارند.
 * با WP-Cron هر ۳۰ ثانیه getUpdates را صدا می‌زند و رویدادها را پردازش می‌کند.
 */
class BalePay_LongPoller {

	const CRON_HOOK = 'balepay_long_poll';
	const OFFSET_OPTION = 'balepay_last_update_offset';

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_cron_interval' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'poll' ) );
		add_action( 'init', array( __CLASS__, 'maybe_schedule' ) );
	}

	public static function add_cron_interval( $schedules ) {
		if ( ! isset( $schedules['balepay_30sec'] ) ) {
			$schedules['balepay_30sec'] = array(
				'interval' => 30,
				'display'  => __( 'هر ۳۰ ثانیه (بله‌پی)', 'balepay' ),
			);
		}
		return $schedules;
	}

	/** ثبت رویداد CRON اگر بله API کانفیگ است و وبهوک فعال نیست. */
	public static function maybe_schedule() {
		if ( ! BalePay_Bale_Client::is_configured() ) {
			return;
		}
		if ( 'yes' === get_option( 'balepay_use_webhook', 'no' ) ) {
			self::deactivate(); // S-MED FIX: اگر وبهوک روشن شد، polling خاموش شود (جلوگیری double-processing).
			return;
		}
		// S-MED FIX: حتی اگر option خاموش است، اگر سرور بله واقعاً webhook دارد، poll نکن.
		$info = BalePay_Bale_Client::get_webhook_info();
		if ( ! is_wp_error( $info ) && ! empty( $info['url'] ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 10, 'balepay_30sec', self::CRON_HOOK );
		}
	}

	/** یک دور poll: دریافت آپدیت‌ها و ارسال به processor مشترک. */
	public static function poll() {
		if ( ! BalePay_Bale_Client::is_configured() ) {
			return;
		}

		$offset = absint( get_option( self::OFFSET_OPTION, 0 ) );
		$updates = BalePay_Bale_Client::get_updates( $offset, 20, 50 );

		if ( is_wp_error( $updates ) ) {
			BalePay_Log::warning( 'Long-poll failed: ' . $updates->get_error_message() );
			return;
		}

		foreach ( $updates as $update ) {
			$uid = isset( $update['update_id'] ) ? absint( $update['update_id'] ) : 0;
			if ( $uid > $offset ) {
				$offset = $uid;
			}

			// همان منطق پردازش وبهوک — بدون نیاز به secret token چون از طرف خود ربات می‌آید.
			BalePay_Event_Processor::dispatch( $update );
		}

		update_option( self::OFFSET_OPTION, $offset + 1, false );
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}
}
BalePay_LongPoller::init();