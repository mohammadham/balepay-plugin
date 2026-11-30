<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * گیرنده وبهوک بله — مطابق مستندات رسمی Bale Bot API.
 *
 * مسیر: POST /wp-json/balepay/v1/webhook
 * احراز هویت: مقایسه هدر X-Bale-Secret-Token با secret_token ثبت‌شده در setWebhook.
 *
 * رویدادهای پشتیبانی‌شده:
 * - pre_checkout_query → پاسخ با answerPreCheckoutQuery (اعتبارسنجی مبلغ/سفارش قبل از نهایی‌سازی)
 * - successful_payment  → تکمیل خودکار سفارش ووکامرس
 * - message (receipt)   → دریافت رسید ارسالی کاربر به ربات
 */
class BalePay_Webhook {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
	}

	public static function register_route() {
		register_rest_route(
			'balepay/v1',
			'/webhook',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true', // احراز هویت داخل callback با secret token.
			)
		);
	}

	public static function handle( WP_REST_Request $request ) {
		// بررسی امضای امنیتی (secret_token) با پشتیبانی از هر دو حالت خام و رمزنگاری‌شده در دیتابیس.
		$provided_secret = $request->get_header( 'X-Bale-Secret-Token' );
		$configured_raw  = get_option( 'balepay_webhook_secret', '' );
		$configured      = BalePay_Bale_Client::decrypt_sensitive( $configured_raw );
		if ( ! is_string( $configured ) || empty( $configured ) ) {
			$configured = $configured_raw;
		}

		if ( empty( $configured ) || empty( $provided_secret ) || ! hash_equals( $configured, $provided_secret ) ) {
			BalePay_Log::warning( 'Webhook rejected: invalid or missing secret token.' );
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'invalid_signature' ), 403 );
		}

		$body = $request->get_json_params();
		if ( empty( $body ) || ! is_array( $body ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'malformed_body' ), 400 );
		}

		$update_id = isset( $body['update_id'] ) ? absint( $body['update_id'] ) : 0;

		// جلوگیری از پردازش تکراری update_id (idempotency).
		if ( $update_id && self::already_processed( $update_id ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'skipped' => 'duplicate' ), 200 );
		}

		try {
			BalePay_Event_Processor::dispatch( $body );
		} catch ( Exception $e ) {
			BalePay_Log::error( 'Webhook exception: ' . $e->getMessage() );
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'internal' ), 500 );
		}

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * پاسخ به pre_checkout_query ظرف ۱۰ ثانیه — وگرنه تراکنش لغو می‌شود.
	 * اعتبارسنجی: مبلغ، وجود سفارش، وضعیت پرداخت‌نشده بودن، ریسک‌سنجی.
	 */
	private static function process_pre_checkout_query( $query ) {
		$query_id = isset( $query['id'] ) ? sanitize_text_field( $query['id'] ) : '';
		$payload  = isset( $query['invoice_payload'] ) ? sanitize_text_field( $query['invoice_payload'] ) : '';
		$amount   = isset( $query['total_amount'] ) ? (int) $query['total_amount'] : 0;

		if ( ! $query_id ) {
			return;
		}

		$order = self::resolve_order_from_payload( $payload );
		$risk  = BalePay_Risk_Engine::score( $order, $amount, $query );

		if ( ! $order || $risk['reject'] ) {
			BalePay_Bale_Client::answer_pre_checkout_query(
				$query_id,
				false,
				isset( $risk['reason'] ) ? $risk['reason'] : __( 'سفارش نامعتبر است.', 'balepay' )
			);
			BalePay_Log::warning( "pre_checkout_query {$query_id} rejected: " . ( $risk['reason'] ?? 'unknown' ) );
			return;
		}

		BalePay_Bale_Client::answer_pre_checkout_query( $query_id, true );
		BalePay_Log::info( "pre_checkout_query {$query_id} approved for order #{$order->get_id()} (risk score: {$risk['score']})" );
	}

	/**
	 * تکمیل موفق پرداخت: تغییر وضعیت سفارش + ارسال نوتیفیکیشن.
	 */
	private static function process_successful_payment( $payment ) {
		$payload        = isset( $payment['invoice_payload'] ) ? sanitize_text_field( $payment['invoice_payload'] ) : '';
		$telegram_id    = isset( $payment['telegram_payment_charge_id'] ) ? sanitize_text_field( $payment['telegram_payment_charge_id'] ) : '';
		$provider_id    = isset( $payment['provider_payment_charge_id'] ) ? sanitize_text_field( $payment['provider_payment_charge_id'] ) : '';
		$total          = isset( $payment['total_amount'] ) ? (int) $payment['total_amount'] : 0;

		$order = self::resolve_order_from_payload( $payload );
		if ( ! $order ) {
			BalePay_Log::error( "successful_payment with unknown payload: {$payload}" );
			return;
		}

		// جلوگیری از تکمیل دوباره.
		if ( $order->is_paid() ) {
			return;
		}

		$tx_id = BalePay_Transactions::record_transaction( $order, 'balepay_wallet', array(
			'reference'       => 'bale-' . $telegram_id,
			'telegram_charge' => $telegram_id,
			'provider_charge' => $provider_id,
			'paid_amount'     => $total,
		) );

		if ( $tx_id ) {
			BalePay_Transactions::set_status( $tx_id, BalePay_Transactions::STATUS_VERIFIED, 'پرداخت موفق از طریق کیف پول بله.' );
		}

		$order->payment_complete( 'bale-' . $telegram_id );
		$order->add_order_note( sprintf(
			/* translators: 1: charge id, 2: amount */
			__( '[بله‌پی] پرداخت موفق از کیف پول بله. شناسه تراکنش: %1$s — مبلغ: %2$s ریال', 'balepay' ),
			$telegram_id ?: '—',
			balepay_format_amount( $total )
		) );

		// اطلاع‌رسانی به مشتری از طریق ربات بله.
		$user_id = $order->get_customer_id();
		$bale_uid = get_user_meta( $user_id, '_balepay_bale_user_id', true );
		if ( $bale_uid ) {
			BalePay_Notifier::send_to_bale_user( $bale_uid, 'payment_success', $order );
		}

		BalePay_Log::info( "successful_payment processed for order #{$order->get_id()}" );
	}

	/**
	 * دریافت پیام حاوی رسید یا عکس فیش از کاربر.
	 */
	private static function process_message( $message ) {
		if ( empty( $message['photo'] ) && empty( $message['document'] ) ) {
			return;
		}

		$from_chat_id = isset( $message['chat']['id'] ) ? absint( $message['chat']['id'] ) : 0;
		$file_id      = '';
		if ( ! empty( $message['photo'] ) ) {
			$largest = end( $message['photo'] );
			$file_id = isset( $largest['file_id'] ) ? sanitize_text_field( $largest['file_id'] ) : '';
		} elseif ( ! empty( $message['document']['file_id'] ) ) {
			$file_id = sanitize_text_field( $message['document']['file_id'] );
		}

		if ( ! $file_id || ! $from_chat_id ) {
			return;
		}

		// یافتن تراکنش مرتبط با این کاربر.
		$tx = BalePay_Transactions::find_pending_by_bale_chat( $from_chat_id );
		if ( ! $tx ) {
			return;
		}

		$order = wc_get_order( $tx->order_id );
		if ( ! $order ) {
			return;
		}

		// دانلود فایل از سرور بله و تبدیل به attachment محلی.
		$downloaded = BalePay_Bale_Client::get_file_and_download( $file_id );
		if ( is_wp_error( $downloaded ) ) {
			BalePay_Log::warning( "Failed to download Bale file {$file_id}: " . $downloaded->get_error_message() );
			return;
		}

		$att_id = BalePay_Upload_Handler::store_downloaded_receipt( $downloaded, $order );
		if ( ! is_wp_error( $att_id ) ) {
			$rc_id = BalePay_Transactions::add_receipt( $tx->id, $att_id, 0 );
			$order->add_order_note( __( '[بله‌پی] رسید از طریق ربات بله دریافت شد.', 'balepay' ) );
			BalePay_Notifier::notify_admin_new_receipt( $tx->id, $order, $rc_id );
		}

		if ( ! empty( $downloaded['path'] ) && file_exists( $downloaded['path'] ) ) {
			@unlink( $downloaded['path'] );
		}
	}

	/* ---------- Payload → Order resolver ---------- */
	// S-MED FIX: نسخه مرده قدیمی حذف شد؛ dispatch مستقیم به Event_Processor می‌رود
	// که resolve_order_from_payload مشترک و سازگار با فرمت جدید را دارد.

	/* ---------- Idempotency (processed update_ids) ---------- */

	private static function already_processed( $update_id ) {
		return (bool) get_transient( 'balepay_upd_' . $update_id );
	}

	private static function mark_processed( $update_id ) {
		set_transient( 'balepay_upd_' . $update_id, 1, HOUR_IN_SECONDS );
	}
}
BalePay_Webhook::init();