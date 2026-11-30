<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * پردازنده مشترک رویدادهای بله — هم برای webhook، هم long-poller.
 * این کلاس منطق dispatch را از BalePay_Webhook جدا کرده تا تکرار کد حذف شود.
 */
class BalePay_Event_Processor {

	/**
	 * @param array $update ساختار کامل update از API بله.
	 */
	public static function dispatch( $update ) {
		if ( empty( $update ) || ! is_array( $update ) ) {
			return;
		}

		$update_id = isset( $update['update_id'] ) ? absint( $update['update_id'] ) : 0;
		if ( $update_id && self::already_processed( $update_id ) ) {
			return;
		}

		try {
			if ( isset( $update['callback_query'] ) ) {
				self::handle_callback_query( $update['callback_query'] );
			} elseif ( isset( $update['pre_checkout_query'] ) ) {
				self::handle_pre_checkout( $update['pre_checkout_query'] );
			} elseif ( isset( $update['successful_payment'] ) ) {
				self::handle_successful_payment( $update['successful_payment'] );
			} elseif ( isset( $update['message'] ) ) {
				self::handle_message( $update['message'] );
			}
		} catch ( Exception $e ) {
			BalePay_Log::error( 'Event processor exception: ' . $e->getMessage() );
		}

		if ( $update_id ) {
			self::mark_processed( $update_id );
		}
	}

	private static function handle_pre_checkout( $query ) {
		$t0 = microtime( true ); // S4 FIX: بودجه زمانی ۱۰ ثانیه‌ای پاسخ.
		$query_id = isset( $query['id'] ) ? sanitize_text_field( $query['id'] ) : '';
		$payload  = isset( $query['invoice_payload'] ) ? sanitize_text_field( $query['invoice_payload'] ) : '';
		$amount   = isset( $query['total_amount'] ) ? (int) $query['total_amount'] : 0;

		if ( ! $query_id ) {
			return;
		}

		$order = self::resolve_order_from_payload( $payload );

		// اگر زمان کم آوردیم، کوئری سنگین ریسک را رد کن و fail-open فقط روی اعتبار سفارش.
		if ( ( microtime( true ) - $t0 ) > 6.0 ) {
			if ( $order instanceof WC_Order && ! $order->is_paid() ) {
				BalePay_Bale_Client::answer_pre_checkout_query( $query_id, true );
				BalePay_Log::warning( "pre_checkout {$query_id} approved fast-path (time budget)" );
			} else {
				BalePay_Bale_Client::answer_pre_checkout_query( $query_id, false, __( 'سفارش نامعتبر است.', 'balepay' ) );
			}
			return;
		}

		$risk  = BalePay_Risk_Engine::score( $order, $amount, $query );

		if ( ! $order || $risk['reject'] ) {
			BalePay_Bale_Client::answer_pre_checkout_query(
				$query_id,
				false,
				$risk['reason'] ?: __( 'سفارش نامعتبر است.', 'balepay' )
			);
			BalePay_Log::warning( "pre_checkout {$query_id} rejected: " . ( $risk['reason'] ?? 'unknown' ) );
			return;
		}

		BalePay_Bale_Client::answer_pre_checkout_query( $query_id, true );
		BalePay_Log::info( "pre_checkout {$query_id} approved for order #{$order->get_id()} (risk={$risk['score']})" );
	}

	private static function handle_successful_payment( $payment ) {
		$payload     = isset( $payment['invoice_payload'] ) ? sanitize_text_field( $payment['invoice_payload'] ) : '';
		$telegram_id = isset( $payment['telegram_payment_charge_id'] ) ? sanitize_text_field( $payment['telegram_payment_charge_id'] ) : '';
		$provider_id = isset( $payment['provider_payment_charge_id'] ) ? sanitize_text_field( $payment['provider_payment_charge_id'] ) : '';
		$total       = isset( $payment['total_amount'] ) ? (int) $payment['total_amount'] : 0;

		$order = self::resolve_order_from_payload( $payload );
		if ( ! $order ) {
			BalePay_Log::error( "successful_payment with unknown payload: {$payload}" );
			return;
		}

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
			__( '[بله‌پی] پرداخت موفق از کیف پول بله. شناسه تراکنش: %1$s — مبلغ: %2$s ریال', 'balepay' ),
			$telegram_id ?: '—',
			balepay_format_amount( $total )
		) );

		$bale_uid = $order->get_meta( '_balepay_bale_chat_id' );
		if ( $bale_uid ) {
			BalePay_Notifier::send_to_bale_user( $bale_uid, 'payment_success', $order );
		} else {
			BalePay_Notifier::send_email( 'payment_success', $order );
		}

		BalePay_Log::info( "successful_payment processed for order #{$order->get_id()}" );
	}

	private static function handle_message( $message ) {
		$from_chat_id = isset( $message['chat']['id'] ) ? absint( $message['chat']['id'] ) : 0;
		$text         = isset( $message['text'] ) ? trim( (string) $message['text'] ) : '';

		// پشتیبانی از دستور دیپ‌لینک: /start pay_123
		if ( ! empty( $text ) && strpos( $text, '/start' ) === 0 && $from_chat_id > 0 ) {
			if ( preg_match( '/^\/start\s+pay_(\d+)$/', $text, $matches ) ) {
				$order_id = absint( $matches[1] );
				$order    = wc_get_order( $order_id );
				if ( $order ) {
					// اتصال شناسه چت بله مشتری به متادیتا سفارش جهت ردیابی دریافت فیش بعدی
					$order->update_meta_data( '_balepay_bale_chat_id', (string) $from_chat_id );
					$order->save();

					$reply = sprintf(
						"👋 <b>سلام %s عزیز!</b>\n\nسفارش شماره #%d شما در سیستم شناسایی شد.\n💰 مبلغ قابل پرداخت: <b>%s ریال</b>\n\n📌 لطفاً پس از واریز به یکی از کارت‌های فروشگاه، عکس رسید واریز را همینجا ارسال فرمایید تا به صورت خودکار بررسی گردد.",
						esc_html( $order->get_billing_first_name() ?: 'مشتری' ),
						$order->get_id(),
						balepay_format_amount( $order->get_total() )
					);
					BalePay_Bale_Client::send_message( $from_chat_id, $reply );
					return;
				}
			}
		}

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

		$tx = BalePay_Transactions::find_pending_by_bale_chat( $from_chat_id );
		if ( ! $tx ) {
			return;
		}

		$order = wc_get_order( $tx->order_id );
		if ( ! $order ) {
			return;
		}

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
			BalePay_Notifier::send_to_bale_user( $from_chat_id, 'receipt_uploaded', $order );
		}

		if ( ! empty( $downloaded['path'] ) && file_exists( $downloaded['path'] ) ) {
			@unlink( $downloaded['path'] );
		}
	}

	/**
	 * پردازش کلیک روی دکمه‌های اینلاین در بازوی بله توسط مدیر (تأیید یا رد فیش از داخل پیام‌رسان بله).
	 */
	private static function handle_callback_query( $cb ) {
		$cb_id   = isset( $cb['id'] ) ? sanitize_text_field( $cb['id'] ) : '';
		$data    = isset( $cb['data'] ) ? sanitize_text_field( $cb['data'] ) : '';
		$from_id = isset( $cb['from']['id'] ) ? absint( $cb['from']['id'] ) : 0;
		$chat_id = isset( $cb['message']['chat']['id'] ) ? absint( $cb['message']['chat']['id'] ) : 0;

		if ( empty( $data ) ) {
			return;
		}

		// اعتبارسنجی امنیتی: فقط Chat ID مجاز مدیر حق کلیک روی دکمه‌های تأیید/رد را دارد
		$admin_bale_chat = trim( (string) get_option( 'balepay_admin_bale_chat_id', '' ) );
		if ( ! empty( $admin_bale_chat ) && (string) $from_id !== $admin_bale_chat && (string) $chat_id !== $admin_bale_chat ) {
			BalePay_Log::warning( "Unauthorized callback click by Bale user ID {$from_id} on {$data}" );
			BalePay_Bale_Client::send_message( $chat_id, __( '⛔ شما دسترسی مدیریت این فروشگاه را ندارید.', 'balepay' ) );
			return;
		}

		// ساختار داده callback: bp_appr_{receipt_id} یا bp_rejc_{receipt_id}
		if ( strpos( $data, 'bp_appr_' ) === 0 ) {
			$receipt_id = absint( str_replace( 'bp_appr_', '', $data ) );
			$tx_id = BalePay_Transactions::verify_receipt( $receipt_id, true, 0, 'تأیید از طریق بازوی بله' );
			if ( $tx_id ) {
				$tx = BalePay_Transactions::get( $tx_id );
				if ( $tx ) {
					$order = wc_get_order( $tx->order_id );
					if ( $order && ! $order->is_paid() ) {
						$order->payment_complete( 'bp-balebot-' . $tx_id );
						$order->add_order_note( sprintf( __( '[بله‌پی] رسید توسط ادمین بله (Chat ID: %d) تأیید شد.', 'balepay' ), $from_id ) );
						BalePay_Notifier::send_email( 'receipt_verified', $order );
					}
				}
				BalePay_Bale_Client::send_message( $chat_id, sprintf( __( '✅ رسید شماره #%d و سفارش مربوطه با موفقیت تأیید شد.', 'balepay' ), $receipt_id ) );
			}
		} elseif ( strpos( $data, 'bp_rejc_' ) === 0 ) {
			$receipt_id = absint( str_replace( 'bp_rejc_', '', $data ) );
			$tx_id = BalePay_Transactions::verify_receipt( $receipt_id, false, 0, 'رد از طریق بازوی بله' );
			if ( $tx_id ) {
				$tx = BalePay_Transactions::get( $tx_id );
				if ( $tx ) {
					$order = wc_get_order( $tx->order_id );
					if ( $order ) {
						$order->update_status( 'failed', sprintf( __( '[بله‌پی] رسید توسط ادمین بله (Chat ID: %d) رد شد.', 'balepay' ), $from_id ) );
						BalePay_Notifier::send_email( 'receipt_rejected', $order );
					}
				}
				BalePay_Bale_Client::send_message( $chat_id, sprintf( __( '❌ رسید شماره #%d با موفقیت رد شد.', 'balepay' ), $receipt_id ) );
			}
		}
	}

	/* ---------- Shared helpers ---------- */

	public static function resolve_order_from_payload( $payload ) {
		// فرمت جدید: bp:{order_id}:{tx_id}:{nonce8}
		if ( preg_match( '/^bp:(\d+):(\d+):[a-f0-9]{4,}$/', $payload, $m ) ) {
			$order = wc_get_order( absint( $m[1] ) );
			if ( $order ) {
				return $order;
			}
		}
		// فرمت قدیمی: bp:{order_id}:{nonce}
		if ( preg_match( '/^bp:(\d+):[a-f0-9]{8,}$/', $payload, $m ) ) {
			$order = wc_get_order( absint( $m[1] ) );
			if ( $order ) {
				return $order;
			}
		}
		// Fallback: جستجو بر اساس reference.
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT order_id FROM ' . BalePay_Transactions::table_tx() . ' WHERE reference = %s LIMIT 1',
				$payload
			)
		);
		return $row ? wc_get_order( absint( $row->order_id ) ) : null;
	}

	public static function already_processed( $update_id ) {
		return (bool) get_transient( 'balepay_upd_' . $update_id );
	}

	public static function mark_processed( $update_id ) {
		// S-MED FIX: TTL بلندتر از دوره نگهداری آپدیت‌ها (۲۴ ساعت) تا پردازش تکراری نشود.
		set_transient( 'balepay_upd_' . $update_id, 1, DAY_IN_SECONDS + 3600 );
	}
}