<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * سیستم اطلاع‌رسانی — مطابق افزونه اصلی:
 * - ارسال پیام از طریق ربات بله (sendMessage)
 * - ارسال ایمیل ووکامرس
 * - پشتیبانی از متغیرهای پویا: {order_id}, {total}, {customer}, {note}, {tracking}
 */
class BalePay_Notifier {

	/** کلید‌های رویداد پشتیبانی‌شده. */
	const EVENTS = array(
		'payment_success',
		'payment_failed',
		'receipt_uploaded',
		'receipt_verified',
		'receipt_rejected',
		'order_cancelled_timeout',
		'refund_requested',
	);

	/**
	 * ارسال پیام به کاربر از طریق ربات بله.
	 */
	public static function send_to_bale_user( $bale_user_id, $event, WC_Order $order, $extra = array() ) {
		$template = self::get_template( $event, 'bale' );
		if ( '' === $template ) {
			return;
		}
		$text = self::interpolate( $template, $order, $extra );
		BalePay_Bale_Client::send_message( $bale_user_id, $text );
	}

	/**
	 * ارسال ایمیل ووکامرس (بدون وابستگی خارجی).
	 */
	public static function send_email( $event, WC_Order $order, $extra = array() ) {
		$template = self::get_template( $event, 'email' );
		if ( '' === $template ) {
			return;
		}

		$recipient = $order->get_billing_email();
		if ( ! $recipient || ! is_email( $recipient ) ) {
			return;
		}

		$subject = self::interpolate( self::get_subject( $event ), $order, $extra );
		$body    = self::interpolate( $template, $order, $extra );

		wp_mail( $recipient, $subject, nl2br( esc_html( $body ) ) );
	}

	/**
	 * نوتیفیکیشن مدیر هنگام دریافت رسید جدید.
	 */
	public static function notify_admin_new_receipt( $tx_id, WC_Order $order, $receipt_id = 0 ) {
		$admin_email = get_option( 'admin_email' );
		$subject     = sprintf( __( '[بله‌پی] رسید جدید برای سفارش #%d', 'balepay' ), $order->get_id() );
		$body        = sprintf(
			/* translators: 1: order id, 2: amount, 3: tracking */
			__( "سلام،\n\nرسید جدیدی برای سفارش #%1\$d بارگذاری شد.\nمبلغ: %2\$s ریال\nشناسه پیگیری: %3\$s\n\nبرای بررسی به پیشخوان وردپرس مراجعه کنید.", 'balepay' ),
			$order->get_id(),
			balepay_format_amount( $order->get_total() ),
			'BALPAY-TX-' . $tx_id
		);
		wp_mail( $admin_email, $subject, $body );

		// اگر chat_id مدیر برای دریافت اعلان‌های بازوی بله تنظیم شده باشد
		$admin_bale_chat = get_option( 'balepay_admin_bale_chat_id', '' );
		if ( ! empty( $admin_bale_chat ) && $receipt_id > 0 ) {
			$msg_text = sprintf(
				"🔔 <b>رسید پرداخت جدید دریافت شد!</b>\n\n📦 <b>شماره سفارش:</b> #%d\n💰 <b>مبلغ فاکتور:</b> %s %s\n👤 <b>مشتری:</b> %s\n\nجهت تعیین وضعیت سفارش از دکمه‌های زیر استفاده کنید:",
				$order->get_id(),
				balepay_format_amount( $order->get_total() ),
				BalePay_Currency_Converter::get_currency_label( $order->get_currency() ),
				esc_html( $order->get_formatted_billing_full_name() )
			);

			$keyboard = array(
				'inline_keyboard' => array(
					array(
						array(
							'text'          => '✅ تأیید و تکمیل سفارش',
							'callback_data' => 'bp_appr_' . absint( $receipt_id ),
						),
						array(
							'text'          => '❌ رد رسید',
							'callback_data' => 'bp_rejc_' . absint( $receipt_id ),
						),
					),
				),
			);

			BalePay_Bale_Client::send_message( $admin_bale_chat, $msg_text, 'HTML', $keyboard );
		}
	}

	/* ---------- Template management ---------- */

	private static function get_template( $event, $channel ) {
		$options = get_option( 'balepay_notification_templates', array() );
		$key     = $event . '_' . $channel;
		if ( isset( $options[ $key ] ) && '' !== $options[ $key ] ) {
			return $options[ $key ];
		}
		return self::default_template( $event, $channel );
	}

	private static function get_subject( $event ) {
		$subjects = array(
			'payment_success'         => __( 'پرداخت شما با موفقیت تأیید شد — سفارش {order_id}', 'balepay' ),
			'payment_failed'          => __( 'پرداخت ناموفق — سفارش {order_id}', 'balepay' ),
			'receipt_uploaded'        => __( 'رسید شما دریافت شد — سفارش {order_id}', 'balepay' ),
			'receipt_verified'        => __( 'رسید شما تأیید شد — سفارش {order_id}', 'balepay' ),
			'receipt_rejected'        => __( 'رسید شما رد شد — سفارش {order_id}', 'balepay' ),
			'order_cancelled_timeout' => __( 'سفارش {order_id} به دلیل عدم پرداخت لغو شد', 'balepay' ),
			'refund_requested'        => __( 'درخواست بازگشت وجه ثبت شد — سفارش {order_id}', 'balepay' ),
		);
		return isset( $subjects[ $event ] ) ? $subjects[ $event ] : __( 'بله‌پی — سفارش {order_id}', 'balepay' );
	}

	private static function default_template( $event, $channel ) {
		$defaults = array(
			'payment_success' => array(
				'bale'  => __( '✅ پرداخت سفارش #{order_id} با موفقیت انجام شد.\nمبلغ: {total} ریال\nسپاس از خرید شما 🌹', 'balepay' ),
				'email' => __( 'سلام {customer}،\n\nپرداخت سفارش #{order_id} به مبلغ {total} ریال با موفقیت انجام شد.\n\nبا تشکر', 'balepay' ),
			),
			'receipt_uploaded' => array(
				'bale'  => __( '📥 رسید سفارش #{order_id} دریافت شد. پس از بررسی، نتیجه اطلاع داده می‌شود.', 'balepay' ),
				'email' => __( 'سلام {customer}،\n\nرسید پرداخت سفارش #{order_id} دریافت شد و در حال بررسی است.', 'balepay' ),
			),
			'receipt_verified' => array(
				'bale'  => __( '✅ رسید سفارش #{order_id} تأیید شد. سفارش در حال پردازش است.', 'balepay' ),
				'email' => __( 'سلام {customer}،\n\nرسید پرداخت سفارش #{order_id} تأیید شد.\n{note}', 'balepay' ),
			),
			'receipt_rejected' => array(
				'bale'  => __( '❌ رسید سفارش #{order_id} رد شد.\nدلیل: {note}\nلطفاً مجدداً اقدام کنید.', 'balepay' ),
				'email' => __( 'سلام {customer}،\n\nمتأسفانه رسید پرداخت سفارش #{order_id} رد شد.\nدلیل: {note}', 'balepay' ),
			),
			'payment_failed' => array(
				'bale'  => __( '❌ پرداخت سفارش #{order_id} ناموفق بود.', 'balepay' ),
				'email' => __( 'سلام {customer}،\n\nپرداخت سفارش #{order_id} ناموفق بود.\n{note}', 'balepay' ),
			),
			'order_cancelled_timeout' => array(
				'bale'  => __( '⏱️ مهلت پرداخت سفارش #{order_id} به پایان رسید و سفارش لغو شد.', 'balepay' ),
				'email' => __( 'سلام {customer}،\n\nبه دلیل عدم پرداخت در مهلت مقرر، سفارش #{order_id} لغو شد.', 'balepay' ),
			),
			'refund_requested' => array(
				'bale'  => __( '↩️ درخواست بازگشت وجه سفارش #{order_id} ثبت شد.', 'balepay' ),
				'email' => __( 'سلام {customer}،\n\nدرخواست بازگشت وجه سفارش #{order_id} ثبت شد و پس از پردازش اطلاع داده می‌شود.', 'balepay' ),
			),
		);
		return isset( $defaults[ $event ][ $channel ] ) ? $defaults[ $event ][ $channel ] : '';
	}

	/** جایگزینی متغیرهای پویا در متن قالب. */
	private static function interpolate( $text, WC_Order $order, $extra = array() ) {
		$replacements = array_merge( array(
			'{order_id}'  => (string) $order->get_id(),
			'{total}'     => balepay_format_amount( $order->get_total() ),
			'{customer}'  => $order->get_billing_first_name() ?: $order->get_billing_email(),
			'{note}'      => isset( $extra['note'] ) ? $extra['note'] : '',
			'{tracking}'  => isset( $extra['tracking'] ) ? $extra['tracking'] : '',
			'{date}'      => balepay_shamsi_datetime( current_time( 'mysql' ) ),
		), $extra );

		return strtr( $text, $replacements );
	}

	/** ذخیره قالب‌های سفارشی از پیشخوان. */
	public static function save_templates( $templates ) {
		$clean = array();
		foreach ( (array) $templates as $key => $val ) {
			if ( in_array( $key, array_map(
				function( $e ) { return array( $e . '_bale', $e . '_email' ); },
				self::EVENTS
			), true ) || preg_match( '/^[a-z_]+_(bale|email)$/', $key ) ) {
				$clean[ $key ] = sanitize_textarea_field( $val );
			}
		}
		update_option( 'balepay_notification_templates', $clean );
	}
}