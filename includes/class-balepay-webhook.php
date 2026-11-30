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
 * تمامی پردازش‌ها به صورت ماژولار و متمرکز به BalePay_Event_Processor ارجاع داده می‌شوند
 * تا از تکرار کد با حالت Long-Polling پیشگیری گردد.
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
		if ( $update_id && BalePay_Event_Processor::already_processed( $update_id ) ) {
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
}
BalePay_Webhook::init();
