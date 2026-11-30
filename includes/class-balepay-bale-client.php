<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاینت API ربات بله — مطابق مستندات رسمی docs.bale.ai
 * Base URL: https://tapi.bale.ai/bot{token}/{method}
 *
 * امکانات پیاده‌سازی‌شده:
 * - sendInvoice / createInvoiceLink: ارسال و ساخت لینک پرداخت
 * - answerPreCheckoutQuery: تأیید/رد پرداخت قبل از نهایی‌سازی
 * - sendMessage / sendPhoto: ارسال پیام متنی/عکس
 * - getFile + download: دانلود فایل از سرور بله
 * - inquireTransaction: بررسی وضعیت تراکنش
 * - setWebhook / deleteWebhook / getWebhookInfo
 * - getUpdates: long-polling fallback
 * - getMe: تست اعتبار توکن
 *
 * احراز هویت: Bot Token از @botfather + provider_token از همان‌جا.
 */
class BalePay_Bale_Client {

	const BASE_URL = 'https://tapi.bale.ai/bot%s/%s';
	const FILE_URL = 'https://tapi.bale.ai/file/bot%s/%s';

	/** دریافت bot token از تنظیمات (با رمزگشایی در صورت نیاز). */
	private static function get_bot_token() {
		$raw = trim( (string) get_option( 'balepay_bot_token', '' ) );
		if ( empty( $raw ) ) {
			return '';
		}
		$decrypted = self::decrypt_sensitive( $raw );
		return is_string( $decrypted ) ? $decrypted : $raw;
	}

	/** دریافت provider_token (توکن کیف پول) از تنظیمات (با رمزگشایی در صورت نیاز). */
	private static function get_provider_token() {
		$raw = trim( (string) get_option( 'balepay_provider_token', '' ) );
		if ( empty( $raw ) ) {
			return '';
		}
		$decrypted = self::decrypt_sensitive( $raw );
		return is_string( $decrypted ) ? $decrypted : $raw;
	}

	/** آیا API بله کانفیگ شده است؟ */
	public static function is_configured() {
		$token = self::get_bot_token();
		return ! empty( $token ) && strlen( $token ) > 20;
	}

	/**
	 * فراخوانی عمومی API بله.
	 * @param string $method نام متد API
	 * @param array  $params پارامترها
	 * @return mixed|WP_Error نتیجه API یا خطا
	 */
	public static function api_call( $method, array $params = array() ) {
		$token = self::get_bot_token();
		if ( ! $token ) {
			return new WP_Error( 'bale_not_configured', __( 'Bot Token بله تنظیم نشده است.', 'balepay' ) );
		}

		$url = sprintf( self::BASE_URL, rawurlencode( $token ), rawurlencode( $method ) );

		$args = array(
			'timeout'   => 15,
			'headers'   => array( 'Content-Type' => 'application/json' ),
			'body'      => wp_json_encode( $params ),
			'sslverify' => true,
		);

		$response = wp_remote_post( $url, $args );

		if ( is_wp_error( $response ) ) {
			BalePay_Log::error( "Bale API call failed: {$method} — " . $response->get_error_message() );
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code >= 400 || ! ( $body['ok'] ?? false ) ) {
			$error_msg = $body['description'] ?? 'Unknown error (' . $code . ')';
			BalePay_Log::error( "Bale API error: {$method} — {$error_msg}" );
			return new WP_Error( 'bale_api_error', $error_msg, array( 'status' => $code ) );
		}

		return $body['result'] ?? null;
	}

	/* ============================================================
	 * PAYMENT METHODS
	 * ============================================================ */

	/**
	 * ارسال فاکتور پرداخت به کاربر از طریق چت بله.
	 * sendInvoice: عنوان، توضیحات، payload، قیمت، ارز، provider_token.
	 *
	 * @param int|string $chat_id شناسه چت بله کاربر
	 * @param WC_Order   $order سفارش ووکامرس
	 * @param int        $tx_id شناسه تراکنش
	 * @return array|WP_Error نتیجه API یا خطا
	 */
	public static function send_invoice( $chat_id, WC_Order $order, $tx_id ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'bale_not_configured', __( 'API بله کانفیگ نیست.', 'balepay' ) );
		}

		$provider_token = self::get_provider_token();
		if ( ! $provider_token ) {
			return new WP_Error( 'bale_no_provider', __( 'Provider Token تنظیم نشده.', 'balepay' ) );
		}

		$raw_total = (float) $order->get_total();
		$currency  = strtoupper( $order->get_currency() );
		// اگر ارز فروشگاه تومان (IRT / TOMAN) باشد به ریال (×۱۰) تبدیل شود؛ در غیر اینصورت ریال فرض می‌شود.
		if ( in_array( $currency, array( 'IRT', 'TOMAN', 'TMN' ), true ) ) {
			$amount_rials = (int) round( $raw_total * 10 );
		} else {
			$amount_rials = (int) round( $raw_total );
		}

		$params = array(
			'chat_id'           => $chat_id,
			'title'             => sprintf( __( 'سفارش #%d', 'balepay' ), $order->get_id() ),
			'description'       => sprintf(
				__( 'خرید از فروشگاه %s — مبلغ: %s ریال', 'balepay' ),
				get_bloginfo( 'name' ),
				balepay_format_amount( $amount_rials )
			),
			'payload'           => self::make_payload( $order->get_id(), $tx_id ), // ≤128 bytes.
			'provider_token'    => $provider_token,
			'currency'          => 'IRR', // S3 FIX: مطابق SDKها و پلاگین مرجع بله (نه IRT).
			'total_amount'      => $amount_rials,
			'prices'            => array( // S3 FIX: آرایه خام؛ api_call آن را یک‌بار serialize می‌کند.
				array(
					'label'  => __( 'جمع سفارش', 'balepay' ),
					'amount' => $amount_rials,
				),
			),
			'start_parameter'   => 'bp_' . $tx_id,
			'need_name'         => false,
			'need_phone_number' => false,
			'need_email'        => false,
			'is_flexible'       => false,
		);

		$result = self::api_call( 'sendInvoice', $params );

		if ( is_wp_error( $result ) ) {
			BalePay_Log::error( "Failed to send invoice for tx #{$tx_id}: " . $result->get_error_message() );
			return $result;
		}

		BalePay_Log::info( "Invoice sent to chat {$chat_id} for tx #{$tx_id}" );
		return $result;
	}

	/**
	 * ساخت لینک پرداخت (بدون ارسال پیام).
	 * createInvoiceLink: مشابه sendInvoice ولی لینک برمی‌گرداند.
	 *
	 * @param WC_Order $order
	 * @param int      $tx_id
	 * @return string|WP_Error URL پرداخت یا خطا
	 */
	public static function create_invoice_link( WC_Order $order, $tx_id ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'bale_not_configured', __( 'API بله کانفیگ نیست.', 'balepay' ) );
		}

		$provider_token = self::get_provider_token();
		if ( ! $provider_token ) {
			return new WP_Error( 'bale_no_provider', __( 'Provider Token تنظیم نشده.', 'balepay' ) );
		}

		$raw_total = (float) $order->get_total();
		$currency  = strtoupper( $order->get_currency() );
		// اگر ارز فروشگاه تومان (IRT / TOMAN) باشد به ریال (×۱۰) تبدیل شود؛ در غیر اینصورت ریال فرض می‌شود.
		if ( in_array( $currency, array( 'IRT', 'TOMAN', 'TMN' ), true ) ) {
			$amount_rials = (int) round( $raw_total * 10 );
		} else {
			$amount_rials = (int) round( $raw_total );
		}

		$params = array(
			'title'          => sprintf( __( 'سفارش #%d', 'balepay' ), $order->get_id() ),
			'description'    => sprintf(
				__( 'خرید از فروشگاه %s — مبلغ: %s ریال', 'balepay' ),
				get_bloginfo( 'name' ),
				balepay_format_amount( $amount_rials )
			),
			'payload'        => self::make_payload( $order->get_id(), $tx_id ),
			'provider_token' => $provider_token,
			'currency'       => 'IRR', // S3 FIX.
			'total_amount'   => $amount_rials,
			'prices'         => array( // S3 FIX: آرایه خام.
				array(
					'label'  => __( 'جمع سفارش', 'balepay' ),
					'amount' => $amount_rials,
				),
			),
		);

		$result = self::api_call( 'createInvoiceLink', $params );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// result یک string URL است طبق مستندات.
		return is_string( $result ) ? $result : ( isset( $result['url'] ) ? $result['url'] : '' );
	}

	/**
	 * پاسخ به pre_checkout_query (باید ظرف ۱۰ ثانیه جواب داد).
	 *
	 * @param string $query_id شناسه pre_checkout_query
	 * @param bool   $ok تأیید یا رد
	 * @param string $error_message پیام خطا در صورت رد
	 * @return bool|WP_Error
	 */
	public static function answer_pre_checkout_query( $query_id, $ok, $error_message = '' ) {
		$params = array(
			'pre_checkout_query_id' => $query_id,
			'ok'                    => (bool) $ok,
		);
		if ( ! $ok && $error_message ) {
			$params['error_message'] = mb_substr( $error_message, 0, 200 );
		}
		$result = self::api_call( 'answerPreCheckoutQuery', $params );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * بررسی وضعیت تراکنش پرداخت (async polling).
	 *
	 * @param string $transaction_id شناسه تراکنش بله
	 * @return array|WP_Error { status, amount, ... }
	 */
	public static function inquire_transaction( $transaction_id ) {
		return self::api_call( 'inquireTransaction', array(
			'transaction_id' => sanitize_text_field( $transaction_id ),
		) );
	}

	/* ============================================================
	 * MESSAGE METHODS
	 * ============================================================ */

	/**
	 * ارسال پیام متنی به کاربر.
	 */
	public static function send_message( $chat_id, $text, $parse_mode = 'HTML' ) {
		return self::api_call( 'sendMessage', array(
			'chat_id'    => $chat_id,
			'text'       => $text,
			'parse_mode' => $parse_mode,
		) );
	}

	/**
	 * ارسال عکس/فایل به کاربر.
	 */
	public static function send_photo( $chat_id, $file_id_or_url, $caption = '' ) {
		return self::api_call( 'sendPhoto', array(
			'chat_id' => $chat_id,
			'photo'   => $file_id_or_url,
			'caption' => $caption,
		) );
	}

	/* ============================================================
	 * FILE DOWNLOAD
	 * ============================================================ */

	/**
	 * دانلود فایل از سرور بله با استفاده از file_id.
	 * مرحله ۱: getFile → file_path
	 * مرحله ۲: دانلود از https://tapi.bale.ai/file/bot{token}/{file_path}
	 *
	 * @param string $file_id
	 * @return array|WP_Error { path:string, mime:string } یا خطا
	 */
	public static function get_file_and_download( $file_id ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'bale_not_configured', __( 'API بله کانفیگ نیست.', 'balepay' ) );
		}

		$file_info = self::api_call( 'getFile', array( 'file_id' => $file_id ) );
		if ( is_wp_error( $file_info ) || empty( $file_info['file_path'] ) ) {
			return new WP_Error( 'bale_get_file_failed', __( 'دریافت مسیر فایل از بله ناموفق بود.', 'balepay' ) );
		}

		$token = self::get_bot_token();
		$url   = sprintf( self::FILE_URL, rawurlencode( $token ), rawurlencode( $file_info['file_path'] ) );

		// دانلود با timeout مناسب.
		$response = wp_remote_get( $url, array(
			'timeout'   => 30,
			'sslverify' => true,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code !== 200 ) {
			return new WP_Error( 'bale_download_http', sprintf( 'HTTP %d during file download.', $code ) );
		}

		$body = wp_remote_retrieve_body( $response );
		if ( empty( $body ) ) {
			return new WP_Error( 'bale_empty_body', __( 'پاسخ خالی هنگام دانلود فایل.', 'balepay' ) );
		}

		// ذخیره موقت در tmp.
		$tmp_dir = get_temp_dir();
		$ext     = pathinfo( $file_info['file_path'], PATHINFO_EXTENSION ) ?: 'bin';
		$tmp_path = $tmp_dir . 'balepay_' . uniqid() . '.' . $ext;

		$written = file_put_contents( $tmp_path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === $written ) {
			return new WP_Error( 'bale_write_tmp', __( 'ذخیره موقت فایل شکست خورد.', 'balepay' ) );
		}

		$finfo     = finfo_open( FILEINFO_MIME_TYPE );
		$real_mime = finfo_file( $finfo, $tmp_path );
		finfo_close( $finfo );

		return array(
			'path' => $tmp_path,
			'mime' => $real_mime,
			'name' => basename( $file_info['file_path'] ),
		);
	}

	/* ============================================================
	 * WEBHOOK MANAGEMENT
	 * ============================================================ */

	/**
	 * ثبت وبهوک برای دریافت رویدادهای پرداخت.
	 * فقط پورت‌های 443 و 88 پشتیبانی می‌شوند.
	 *
	 * @param string $url آدرس HTTPS وبهوک
	 * @param string $secret_token راز امنیتی 256 بیتی
	 * @return bool|WP_Error
	 */
	public static function set_webhook( $url, $secret_token = '' ) {
		$params = array(
			'url'                   => esc_url_raw( $url ),
			'drop_pending_updates'  => true,
		);
		if ( $secret_token ) {
			$params['secret_token'] = $secret_token;
		}
		$result = self::api_call( 'setWebhook', $params );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		BalePay_Log::info( "Webhook registered: {$url}" );
		return true;
	}

	/** حذف وبهوک فعال. */
	public static function delete_webhook() {
		$result = self::api_call( 'deleteWebhook', array( 'drop_pending_updates' => false ) );
		return is_wp_error( $result ) ? $result : true;
	}

	/** اطلاعات وبهوک فعلی. */
	public static function get_webhook_info() {
		return self::api_call( 'getWebhookInfo', array() );
	}

	/* ============================================================
	 * LONG-POLLING FALLBACK (getUpdates)
	 * ============================================================ */

	/**
	 * دریافت آپدیت‌ها با long-polling (برای سایت‌هایی که HTTPS/وبهوک ندارند).
	 * حداکثر ۲۰۰۰ پیام برای ۲۴ ساعت نگهداری می‌شود.
	 *
	 * @param int $offset آخر update_id پردازش‌شده + 1
	 * @param int $timeout_seconds زمان انتظار (حداکثر ۵۰)
	 * @param int $limit تعداد آپدیت (حداکثر ۱۰۰)
	 * @return array|WP_Error لیست آپدیت‌ها
	 */
	public static function get_updates( $offset = 0, $timeout_seconds = 25, $limit = 50 ) {
		$params = array(
			'timeout' => min( 50, max( 0, absint( $timeout_seconds ) ) ),
			'limit'   => min( 100, max( 1, absint( $limit ) ) ),
		);
		if ( $offset > 0 ) {
			$params['offset'] = absint( $offset );
		}
		$result = self::api_call( 'getUpdates', $params );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return is_array( $result ) ? $result : array();
	}

	/* ============================================================
	 * TOKEN VALIDATION
	 * ============================================================ */

	/**
	 * تست اعتبار توکن ربات.
	 * @return array|WP_Error { id, username, first_name, ... }
	 */
	public static function get_me() {
		return self::api_call( 'getMe', array() );
	}

	/**
	 * بررسی اینکه provider_token معتبر است (با ارسال یک invoice آزمایشی کوچک).
	 * ⚠️ فقط در حالت sandbox استفاده شود.
	 */
	public static function validate_provider_token() {
		$pt = self::get_provider_token();
		if ( empty( $pt ) ) {
			return new WP_Error( 'bale_no_provider', __( 'Provider Token خالی است.', 'balepay' ) );
		}
		// پشتیبانی از توکن شبیه‌ساز رسمی بله مطابق docs.bale.ai
		if ( $pt === 'WALLET-TEST-1111111111111111' ) {
			return array( 'valid' => true, 'sandbox' => true );
		}
		if ( ! self::is_configured() ) {
			return new WP_Error( 'bale_not_configured', __( 'Bot Token تنظیم نشده.', 'balepay' ) );
		}
		// تست ساده: تلاش برای ساخت لینک با مبلغ ۱ ریال.
		$mock_order = new stdClass();
		$mock_order->id    = 0;
		$mock_order->total = 1;

			$params = array(
				'title'          => 'Token Validation Test',
				'description'    => 'Sandbox test',
				'payload'        => 'validate-token-test',
				'provider_token' => $pt,
				'currency'       => 'IRR', // S3 FIX.
				'total_amount'   => 1,
				'prices'         => array( array( 'label' => 'test', 'amount' => 1 ) ),
			);

		$result = self::api_call( 'createInvoiceLink', $params );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return true; // لینک ساخته شد → provider_token معتبر است.
	}

	/* ============================================================
	 * SAFIR OTP GATEWAY (for card-to-card auto-verification via SMS)
	 * ============================================================ */

	/**
	 * دریافت توکن دسترسی Safir API (client-credentials flow).
	 * Endpoint: POST https://safir.bale.ai/api/v2/auth/token
	 *
	 * @param string $client_id
	 * @param string $client_secret
	 * @return array|WP_Error { access_token, expires_in, ... }
	 */
	public static function safir_auth_token( $client_id, $client_secret ) {
		$url = 'https://safir.bale.ai/api/v2/auth/token';

		$response = wp_remote_post( $url, array(
			'timeout'   => 15,
			'headers'   => array(
				'Content-Type'  => 'application/x-www-form-urlencoded',
				'Authorization' => 'Basic ' . base64_encode( $client_id . ':' . $client_secret ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			),
			'body'      => array( 'grant_type' => 'client_credentials' ),
			'sslverify' => true,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code !== 200 || empty( $body['access_token'] ) ) {
			$msg = $body['error_description'] ?? $body['error'] ?? "HTTP {$code}";
			BalePay_Log::error( "Safir auth failed: {$msg}" );
			return new WP_Error( 'safir_auth_failed', $msg );
		}

		// کش کردن توکن برای ۵ دقیقه قبل از انقضا.
		set_transient( 'balepay_safir_token', $body['access_token'], max( 60, (int) $body['expires_in'] - 300 ) );

		return $body;
	}

	/**
	 * دریافت access_token cached یا تازه‌سازی آن.
	 */
	private static function safir_get_access_token() {
		$cached = get_transient( 'balepay_safir_token' );
		if ( $cached ) {
			return $cached;
		}

		$client_id     = get_option( 'balepay_safir_client_id', '' );
		$client_secret = get_option( 'balepay_safir_client_secret', '' );

		if ( empty( $client_id ) || empty( $client_secret ) ) {
			return new WP_Error( 'safir_not_configured', __( 'Safir API کانفیگ نشده (Client ID/Secret).', 'balepay' ) );
		}

		$result = self::safir_auth_token( $client_id, $client_secret );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $result['access_token'];
	}

	/**
	 * ارسال OTP برای تأیید تراکنش کارت‌به‌کارت.
	 * Endpoint: POST https://safir.bale.ai/api/v2/send_otp
	 *
	 * شماره تلفن فرمت: 989123456789 (بدون صفر ابتدایی، با کد کشور)
	 * کد OTP: عددی ۳ تا ۸ رقم
	 *
	 * @param string $phone_irani شماره ایرانی (09xxxxxxxxx)
	 * @param int    $otp_length طول کد (3-8)
	 * @return array|WP_Error { request_id, status, ... }
	 */
	public static function safir_send_otp( $phone_irani, $otp_length = 5 ) {
		$token = self::safir_get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		// تبدیل 09xxxxxxxxx → 989xxxxxxxxxx
		$phone_clean = preg_replace( '/[^0-9]/', '', $phone_irani );
		if ( strpos( $phone_clean, '09' ) === 0 ) {
			$phone_intl = '98' . substr( $phone_clean, 1 );
		} elseif ( strpos( $phone_clean, '98' ) === 0 ) {
			$phone_intl = $phone_clean;
		} else {
			return new WP_Error( 'safir_bad_phone', __( 'فرمت شماره تلفن نامعتبر است.', 'balepay' ) );
		}

		$otp_length = max( 3, min( 8, absint( $otp_length ) ) );

		$response = wp_remote_post( 'https://safir.bale.ai/api/v2/send_otp', array(
			'timeout'   => 15,
			'headers'   => array(
				'Content-Type'  => 'application/json',
				'Authorization' => 'Bearer ' . $token,
			),
			'body'      => wp_json_encode( array(
				'phone_number' => $phone_intl,
				'otp_length'   => $otp_length,
			) ),
			'sslverify' => true,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code >= 400 || ! ( $body['success'] ?? false ) ) {
			$msg = $body['message'] ?? "HTTP {$code}";
			BalePay_Log::error( "Safir send_otp failed: {$msg}" );
			return new WP_Error( 'safir_otp_failed', $msg );
		}

		BalePay_Log::info( "Safir OTP sent to {$phone_intl} (request_id: {$body['request_id']})" );
		return $body;
	}

	/**
	 * بررسی وضعیت درخواست OTP قبلی.
	 */
	public static function safir_check_otp_status( $request_id ) {
		$token = self::safir_get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_get(
			'https://safir.bale.ai/api/v2/send_otp/' . rawurlencode( $request_id ),
			array(
				'timeout'   => 10,
				'headers'   => array( 'Authorization' => 'Bearer ' . $token ),
				'sslverify' => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $body ) ? $body : new WP_Error( 'safir_parse', 'Invalid response.' );
	}

	/* ============================================================
	 * HELPERS
	 * ============================================================ */

	/** ساخت payload غیرقابل حدس برای invoice. */
	private static function make_payload( $order_id, $tx_id ) {
		$nonce = bin2hex( random_bytes( 4 ) ); // 8 hex chars ≈ 32 bits entropy.
		$payload = 'bp:' . absint( $order_id ) . ':' . absint( $tx_id ) . ':' . $nonce;
		// حداکثر ۱۲۸ بایت.
		return substr( $payload, 0, 128 );
	}

	/** رمزنگاری حساس (bot token, provider token) در دیتابیس با AES-256-GCM. */
	public static function encrypt_sensitive( $plaintext ) {
		if ( empty( $plaintext ) ) {
			return '';
		}
		$key = self::get_encryption_key();
		if ( ! $key ) {
			return $plaintext; // Fallback: بدون کلید، plain store (بهتر از crash).
		}
		$iv       = random_bytes( 12 ); // 96-bit IV for GCM.
		$ciphertext = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
		if ( false === $ciphertext ) {
			return $plaintext;
		}
		return base64_encode( $iv . $tag . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	public static function decrypt_sensitive( $encrypted ) {
		if ( empty( $encrypted ) ) {
			return '';
		}
		$key = self::get_encryption_key();
		if ( ! $key ) {
			return $encrypted;
		}
		$raw = base64_decode( $encrypted ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) < 28 ) {
			return $encrypted; // Not encrypted or corrupted.
		}
		$iv         = substr( $raw, 0, 12 );
		$tag        = substr( $raw, 12, 16 );
		$ciphertext = substr( $raw, 28 );
		$decrypted  = openssl_decrypt( $ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
		return false !== $decrypted ? $decrypted : $encrypted;
	}

	private static function get_encryption_key() {
		$salt = defined( 'AUTH_KEY' ) ? AUTH_KEY : ( defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '' );
		if ( empty( $salt ) ) {
			return '';
		}
		return hash( 'sha256', 'balepay_v1_' . $salt, true ); // 32-byte key for AES-256.
	}
}