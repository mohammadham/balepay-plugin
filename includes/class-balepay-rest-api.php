<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST API endpoints داخلی برای بله‌پی.
 * C1 FIX: محدودسازی endpoint عمومی + rate limiting + فیلدهای حداقلی.
 */
class BalePay_REST_API {

	const NS = 'balepay/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		// GET: وضعیت تراکنش بر اساس شناسه پیگیری — فقط اطلاعات غیرحساس.
		register_rest_route( self::NS, '/transaction/(?P<reference>[a-zA-Z0-9\-]+)', array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => array( __CLASS__, 'get_transaction_status' ),
			'permission_callback' => '__return_true',
			'args'                => array(
				'reference' => array(
					'required'          => true,
					'validate_callback' => function( $param ) {
						return is_string( $param ) && preg_match( '/^[a-zA-Z0-9\-]{5,40}$/', $param );
					},
				),
			),
		) );

		// POST: دریافت وبهوک از سرویس بله (با امضای HMAC).
		register_rest_route( self::NS, '/webhook/bale', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( __CLASS__, 'handle_bale_webhook' ),
			'permission_callback' => '__return_true', // احراز هویت از طریق امضا در callback.
		) );

		// GET: آمار کلی (فقط برای مدیران).
		register_rest_route( self::NS, '/stats', array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => array( __CLASS__, 'get_stats' ),
			'permission_callback' => array( __CLASS__, 'can_manage_payments' ),
		) );

		// POST: تأیید/رد رسید (فقط برای مدیران).
		register_rest_route( self::NS, '/receipt/(?P<id>\d+)/review', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( __CLASS__, 'review_receipt' ),
			'permission_callback' => array( __CLASS__, 'can_manage_payments' ),
			'args'                => array(
				'id'      => array( 'required' => true, 'type' => 'integer' ),
				'approve' => array( 'required' => true, 'type' => 'boolean' ),
				'note'    => array( 'required' => false, 'type' => 'string' ),
			),
		) );

		// GET: لیست کارت‌های فعال (فقط برای مدیران).
		register_rest_route( self::NS, '/cards', array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => array( __CLASS__, 'list_cards' ),
			'permission_callback' => array( __CLASS__, 'can_manage_payments' ),
		) );
	}

	public static function can_manage_payments() {
		return current_user_can( 'manage_woocommerce' );
	}

	/** C1 FIX: Rate limit + حذف order_id از پاسخ عمومی. */
	public static function get_transaction_status( WP_REST_Request $request ) {
		$ref = $request->get_param( 'reference' );

		// Rate limiting ساده با transient.
		$key = 'bp_rl_' . md5( $ref . '|' . $_SERVER['REMOTE_ADDR'] );
		if ( get_transient( $key ) ) {
			return new WP_REST_Response( array( 'error' => 'too_many_requests' ), 429 );
		}
		set_transient( $key, 1, 60 ); // ۱ دقیقه خنک شدن.

		global $wpdb;
		$tx = $wpdb->get_row(
			$wpdb->prepare( 'SELECT status, amount, currency FROM ' . BalePay_Transactions::table_tx() . ' WHERE reference = %s LIMIT 1', $ref )
		);

		if ( ! $tx ) {
			return new WP_REST_Response( array( 'found' => false ), 404 );
		}

		return new WP_REST_Response( array(
			'found'   => true,
			'status'  => $tx->status,
			'amount'  => (float) $tx->amount,
			'currency'=> $tx->currency,
		), 200 );
	}

	/** وبهوک از سرویس بله با احراز امضای HMAC-SHA256. */
	public static function handle_bale_webhook( WP_REST_Request $request ) {
		$body_raw         = $request->get_body();
		$signature_header = $request->get_header( 'x_bale_signature' );
		$secret_raw       = get_option( 'balepay_webhook_secret', '' );
		$secret           = BalePay_Bale_Client::decrypt_sensitive( $secret_raw );
		if ( ! is_string( $secret ) || empty( $secret ) ) {
			$secret = $secret_raw;
		}

		if ( ! $secret || ! $signature_header ) {
			BalePay_Log::warning( 'Webhook rejected: missing secret or signature.' );
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'unauthorized' ), 401 );
		}

		$expected_sig = hash_hmac( 'sha256', $body_raw, $secret );
		if ( ! hash_equals( $expected_sig, $signature_header ) ) {
			BalePay_Log::warning( 'Webhook rejected: invalid HMAC signature.' );
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'invalid_signature' ), 401 );
		}

		$data = json_decode( $body_raw, true );
		if ( ! $data || empty( $data['reference'] ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'bad_payload' ), 400 );
		}

		$ref        = sanitize_text_field( $data['reference'] );
		$new_status = in_array( $data['status'] ?? '', array( 'verified', 'rejected' ), true ) ? $data['status'] : '';
		if ( ! $new_status ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'unknown_status' ), 400 );
		}

		global $wpdb;
		$tx = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, order_id, status FROM ' . BalePay_Transactions::table_tx() . ' WHERE reference = %s LIMIT 1', $ref )
		);
		if ( ! $tx ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'not_found' ), 404 );
		}

		// Idempotency: اگر قبلاً پردازش شده، دوباره انجام نده.
		if ( $tx->status === $new_status ) {
			return new WP_REST_Response( array( 'ok' => true, 'deduplicated' => true ), 200 );
		}

		BalePay_Transactions::set_status( $tx->id, $new_status, 'وبهوک بله' );
		$order = wc_get_order( (int) $tx->order_id );
		if ( $order ) {
			if ( $new_status === 'verified' ) {
				$order->payment_complete( 'bp-webhook-' . $tx->id );
			} else {
				$order->update_status( 'failed', '[بله‌پی] پرداخت از طریق وبهوک رد شد.' );
			}
		}

		BalePay_Log::info( "Webhook processed: ref={$ref} status={$new_status}" );
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	public static function get_stats() {
		$stats = BalePay_Transactions::count_by_status();
		return new WP_REST_Response( array( 'statuses' => $stats ), 200 );
	}

	public static function review_receipt( WP_REST_Request $request ) {
		$id      = absint( $request->get_param( 'id' ) );
		$approve = (bool) $request->get_param( 'approve' );
		$note    = sanitize_textarea_field( $request->get_param( 'note' ) ?? '' );

		$tx_id = BalePay_Transactions::verify_receipt( $id, $approve, get_current_user_id(), $note );
		if ( ! $tx_id ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'not_found' ), 404 );
		}

		$tx = BalePay_Transactions::get( $tx_id );
		if ( $tx ) {
			$order = wc_get_order( $tx->order_id );
			if ( $order ) {
				if ( $approve ) {
					$order->payment_complete( 'bp-rest-' . $tx_id );
					BalePay_Notifier::send_email( 'receipt_verified', $order, array( 'note' => $note ) );
				} else {
					$order->update_status( 'failed', '[بله‌پی] رسید رد شد از طریق API.' );
					BalePay_Notifier::send_email( 'receipt_rejected', $order, array( 'note' => $note ) );
				}
			}
		}

		return new WP_REST_Response( array( 'ok' => true, 'tx_id' => $tx_id ), 200 );
	}

	public static function list_cards() {
		$cards = BalePay_Cards::all();
		return new WP_REST_Response( array_map( function( $c ) {
			return array(
				'id'          => (int) $c->id,
				'label'       => $c->label,
				'bank'        => $c->bank,
				'card_number' => BalePay_Cards::mask_card( $c->card_number ),
				'sheba'       => $c->sheba ? 'IR' . $c->sheba : '',
				'holder'      => $c->holder,
				'is_default'  => (bool) $c->is_default,
				'enabled'     => (bool) $c->enabled,
			);
		}, $cards ), 200 );
	}
}
BalePay_REST_API::init();