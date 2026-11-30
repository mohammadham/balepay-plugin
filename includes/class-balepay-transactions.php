<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * لایه دسترسی به تراکنش‌ها و رسیدها + منطق اعتبارسنجی مجدد.
 */
class BalePay_Transactions {

	const STATUS_PENDING   = 'pending';
	const STATUS_VERIFIED  = 'verified';
	const STATUS_REJECTED  = 'rejected';
	const STATUS_EXPIRED   = 'expired';

	public static function table_tx() {
		global $wpdb;
		return $wpdb->prefix . 'balepay_transactions';
	}

	public static function table_rc() {
		global $wpdb;
		return $wpdb->prefix . 'balepay_receipts';
	}

	/**
	 * ثبت یا به‌روزرسانی تراکنش برای یک سفارش.
	 * H4 FIX: استفاده از ON DUPLICATE KEY UPDATE برای جلوگیری از Race Condition.
	 * H8 FIX: Sanitize کردن مقادیر meta قبل از ذخیره.
	 */
	public static function record_transaction( WC_Order $order, $method_id, $meta = array() ) {
		global $wpdb;

		$table = self::table_tx();

		// Sanitize meta payload before storing as JSON.
		$clean_meta = array();
		foreach ( $meta as $k => $v ) {
			if ( is_string( $v ) ) {
				$clean_meta[ sanitize_key( $k ) ] = sanitize_text_field( $v );
			} elseif ( is_numeric( $v ) ) {
				$clean_meta[ sanitize_key( $k ) ] = $v;
			} elseif ( is_array( $v ) ) {
				$clean_meta[ sanitize_key( $k ) ] = array_map( 'sanitize_text_field', $v );
			} else {
				$clean_meta[ sanitize_key( $k ) ] = '';
			}
		}

		$order_id    = $order->get_id();
		$user_id     = $order->get_customer_id();
		$method      = sanitize_key( $method_id );
		$amount      = (float) $order->get_total();
		$currency    = sanitize_text_field( $order->get_currency() );
		$status      = self::STATUS_PENDING;
		$reference   = isset( $clean_meta['reference'] ) ? $clean_meta['reference'] : '';
		$dest_card   = isset( $clean_meta['destination_card'] ) ? preg_replace( '/[^0-9]/', '', $clean_meta['destination_card'] ) : '';
		$raw_payload = wp_json_encode( $clean_meta, JSON_UNESCAPED_UNICODE );
		$now         = current_time( 'mysql' );

		$idempotency_key = md5( $order_id . '|' . $method . '|' . $amount . '|' . $order->get_cart_hash() );

		// K3 FIX & Phase 1: حفظ وضعیت‌های نهایی + قفل منطقی version + idempotency.
		$sql = $wpdb->prepare(
			"INSERT INTO {$table} (order_id, user_id, method_id, amount, currency, status, reference, destination_card, trace_code, idempotency_key, version, raw_payload, created_at, updated_at)
			VALUES (%d, %d, %s, %f, %s, %s, %s, %s, %s, %s, 1, %s, %s, %s)
			ON DUPLICATE KEY UPDATE
				user_id          = VALUES(user_id),
				amount           = IF(status IN ('verified','rejected','expired'), amount, VALUES(amount)),
				currency         = IF(status IN ('verified','rejected','expired'), currency, VALUES(currency)),
				status           = IF(status IN ('verified','rejected','expired'), status, VALUES(status)),
				reference        = IF(status IN ('verified','rejected','expired'), reference, VALUES(reference)),
				destination_card = IF(status IN ('verified','rejected','expired'), destination_card, VALUES(destination_card)),
				trace_code       = IF(status IN ('verified','rejected','expired'), trace_code, VALUES(trace_code)),
				idempotency_key  = VALUES(idempotency_key),
				version          = version + 1,
				raw_payload      = IF(status IN ('verified','rejected','expired'), raw_payload, VALUES(raw_payload)),
				updated_at       = VALUES(updated_at)",
			$order_id,
			$user_id,
			$method,
			$amount,
			$currency,
			$status,
			$reference,
			$dest_card,
			isset( $clean_meta['trace_code'] ) ? $clean_meta['trace_code'] : '',
			$idempotency_key,
			$raw_payload,
			$now,
			$now
		);

		$result = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		if ( false === $result ) {
			BalePay_Log::error( 'Failed to record transaction for order #' . $order_id . ': ' . $wpdb->last_error );
			return 0;
		}

		// Retrieve the ID (whether inserted or updated).
		$tx = self::get_by_order( $order_id, $method );
		return $tx ? (int) $tx->id : 0;
	}

	/**
	 * دریافت تراکنش بر اساس سفارش.
	 * @param int $order_id
	 * @param string|null $method_id Optional filter by method.
	 */
	public static function get_by_order( $order_id, $method_id = null ) {
		global $wpdb;
		$table = self::table_tx();
		if ( $method_id ) {
			return $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d AND method_id = %s ORDER BY id DESC LIMIT 1", absint( $order_id ), sanitize_key( $method_id ) )
			);
		}
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d ORDER BY id DESC LIMIT 1", absint( $order_id ) )
		);
	}

	public static function get_by_id( $tx_id ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM " . self::table_tx() . " WHERE id = %d", absint( $tx_id ) )
		);
	}

	public static function get_by_reference( $ref ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM " . self::table_tx() . " WHERE reference = %s LIMIT 1", sanitize_text_field( $ref ) )
		);
	}

	public static function get_pending( $limit = 20 ) {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM " . self::table_tx() . " WHERE status = %s AND created_at < DATE_SUB(NOW(), INTERVAL 1 MINUTE) ORDER BY id ASC LIMIT %d",
				self::STATUS_PENDING,
				absint( $limit )
			)
		);
	}

	public static function set_status( $tx_id, $status, $note = '', $expected_version = null ) {
		global $wpdb;
		$valid = array( self::STATUS_PENDING, self::STATUS_VERIFIED, self::STATUS_REJECTED, self::STATUS_EXPIRED );
		if ( ! in_array( $status, $valid, true ) ) {
			return false;
		}

		$table = self::table_tx();
		$note  = sanitize_textarea_field( $note );
		$now   = current_time( 'mysql' );

		// اگر expected_version مشخص شده باشد (Optimistic Lock)
		if ( null !== $expected_version ) {
			$affected = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} 
					 SET status = %s, admin_note = %s, version = version + 1, updated_at = %s 
					 WHERE id = %d AND version = %d",
					$status,
					$note,
					$now,
					absint( $tx_id ),
					absint( $expected_version )
				)
			);
			return $affected > 0;
		}

		// در غیر این صورت به‌روزرسانی با افزایش خودکار version
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} 
				 SET status = %s, admin_note = %s, version = version + 1, updated_at = %s 
				 WHERE id = %d",
				$status,
				$note,
				$now,
				absint( $tx_id )
			)
		);

		return $affected !== false;
	}

	/* ---------- Receipts ---------- */

	public static function add_receipt( $tx_id, $attachment_id, $uploaded_by ) {
		global $wpdb;
		$wpdb->insert(
			self::table_rc(),
			array(
				'transaction_id' => absint( $tx_id ),
				'attachment_id'  => absint( $attachment_id ),
				'status'         => self::STATUS_PENDING,
				'uploaded_by'    => absint( $uploaded_by ),
				'created_at'     => current_time( 'mysql' ),
			),
			array( '%d', '%d', '%s', '%d', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	public static function receipts_for( $tx_id ) {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.*, a.guid, a.post_mime_type FROM " . self::table_rc() . " r LEFT JOIN {$wpdb->posts} a ON a.ID = r.attachment_id WHERE r.transaction_id = %d ORDER BY r.id DESC",
				absint( $tx_id )
			)
		);
	}

	public static function verify_receipt( $receipt_id, $approved, $admin_user_id, $note = '' ) {
		global $wpdb;
		$status = $approved ? self::STATUS_VERIFIED : self::STATUS_REJECTED;
		$wpdb->update(
			self::table_rc(),
			array(
				'status'      => $status,
				'verified_by' => absint( $admin_user_id ),
				'verified_at' => current_time( 'mysql' ),
				'admin_note'  => sanitize_textarea_field( $note ),
			),
			array( 'id' => absint( $receipt_id ) ),
			array( '%s', '%d', '%s', '%s' ),
			array( '%d' )
		);

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT transaction_id FROM " . self::table_rc() . " WHERE id = %d", absint( $receipt_id ) )
		);
		if ( $row ) {
			self::set_status( $row->transaction_id, $status, $note );
		}
		return $row ? (int) $row->transaction_id : 0;
	}

	/**
	 * دریافت تراکنش بر اساس شناسه اصلی (Primary Key).
	 * نام مستعار get_by_id برای جلوگیری از خطای Fatal call to undefined method.
	 *
	 * @param int $tx_id
	 * @return object|null
	 */
	public static function get( $tx_id ) {
		return self::get_by_id( $tx_id );
	}

	/**
	 * یافتن تراکنش معلق برای یک شناسه چت کاربری بله.
	 * در فرآیند ارسال فیش از طریق ربات کاربرد دارد.
	 *
	 * @param int $chat_id
	 * @return object|null
	 */
	public static function find_pending_by_bale_chat( $chat_id ) {
		global $wpdb;
		$table = self::table_tx();
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT t.* FROM {$table} t 
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = t.order_id AND pm.meta_key = '_balepay_bale_chat_id' AND pm.meta_value = %s
				 WHERE t.status = %s ORDER BY t.id DESC LIMIT 1",
				(string) $chat_id,
				self::STATUS_PENDING
			)
		);
	}

	/* ---------- Re-validation ---------- */

	/**
	 * بازبینی مجدد اطلاعات تراکنش — صرفاً دریافت پیام موفق کافی نیست.
	 * تطبیق مبلغ، مقصد کارت و مرجع را کنترل می‌کند.
	 */
	public static function revalidate( $tx_id ) {
		global $wpdb;
		$tx = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM " . self::table_tx() . " WHERE id = %d", absint( $tx_id ) )
		);
		if ( ! $tx || $tx->status !== self::STATUS_PENDING ) {
			return new WP_Error( 'bp_noop', 'تراکنش در وضعیت قابل بررسی نیست.' );
		}

		$order = wc_get_order( $tx->order_id );
		if ( ! $order ) {
			return new WP_Error( 'bp_no_order', 'سفارش یافت نشد.' );
		}

		// مبلغ باید دقیقاً برابر کل سفارش باشد (تلورانس صفر).
		if ( abs( (float) $tx->amount - (float) $order->get_total() ) > 0.001 ) {
			self::set_status( $tx_id, self::STATUS_REJECTED, 'عدم تطابق مبلغ با فاکتور.' );
			return new WP_Error( 'bp_amount_mismatch', 'مبلغ واریزی با مبلغ سفارش مطابقت ندارد.' );
		}

		// اگر مقصد کارت ثبت شده، باید در فهرست کارت‌های فعال فروشگاه باشد.
		if ( ! empty( $tx->destination_card ) ) {
			$cards = BalePay_Cards::active_cards();
			$found = false;
			foreach ( $cards as $c ) {
				if ( preg_replace( '/[^0-9]/', '', $c->card_number ) === $tx->destination_card ) {
					$found = true;
					break;
				}
			}
			if ( ! $found ) {
				self::set_status( $tx_id, self::STATUS_REJECTED, 'کارت مقصد ناشناس.' );
				return new WP_Error( 'bp_unknown_card', 'کارت مقصد در تنظیمات فروشگاه وجود ندارد.' );
			}
		}

		// مهلت زمانی پرداخت.
		$timeout = (int) get_option( 'balepay_payment_timeout_minutes', 60 );
		$created_ts = strtotime( $tx->created_at );
		if ( $created_ts && strtotime( '+' . $timeout . ' minutes', $created_ts ) < time() ) {
			self::set_status( $tx_id, self::STATUS_EXPIRED, 'مهلت پرداخت سپری شد.' );
			return new WP_Error( 'bp_expired', 'مهلت پرداخت به پایان رسیده است.' );
		}

		return $tx;
	}

	/** شمارش وضعیت‌ها برای داشبورد. */
	public static function count_by_status() {
		global $wpdb;
		$rows = $wpdb->get_results(
			'SELECT status, COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS total FROM ' . self::table_tx() . ' GROUP BY status'
		);
		$out = array();
		foreach ( $rows as $r ) {
			$out[ $r->status ] = array(
				'count' => (int) $r->cnt,
				'total' => (float) $r->total,
			);
		}
		return $out;
	}
}