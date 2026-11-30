<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** CRUD ساده روی جدول کارت‌های مقصد. */
class BalePay_Cards {

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'balepay_cards';
	}

	public static function all() {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY sort_order ASC, id ASC' );
	}

	public static function active_cards() {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' WHERE enabled = 1 ORDER BY sort_order ASC, id ASC' );
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', absint( $id ) ) );
	}

	public static function save( $args, $id = 0 ) {
		global $wpdb;

		// S-AUTH FIX: این CRUD نباید مستقل از context اجرایی شود؛ همیشه cap بررسی گردد.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return new WP_Error( 'bp_forbidden', __( 'شما اجازه مدیریت کارت‌ها را ندارید.', 'balepay' ) );
		}

		$card = preg_replace( '/[^0-9]/', '', (string) ( $args['card_number'] ?? '' ) );
		if ( strlen( $card ) !== 16 ) {
			return new WP_Error( 'bp_bad_card', __( 'شماره کارت باید دقیقاً ۱۶ رقم باشد.', 'balepay' ) );
		}
		if ( ! self::luhn_valid( $card ) ) {
			return new WP_Error( 'bp_luhn', __( 'شماره کارت از نظر الگوریتم Luhn نامعتبر است.', 'balepay' ) );
		}

		// K2 FIX: شبا را کامل نگه دار (IR + 24 رقم) و همان را اعتبارسنجی کن.
		$sheba_full = strtoupper( preg_replace( '/[^0-9A-Za-z]/', '', (string) ( $args['sheba'] ?? '' ) ) );
		if ( strpos( $sheba_full, 'IR' ) !== 0 ) {
			$sheba_full = $sheba_full ? 'IR' . $sheba_full : '';
		}
		if ( $sheba_full && ! self::sheba_valid( $sheba_full ) ) {
			return new WP_Error( 'bp_sheba', __( 'شماره شبا نامعتبر است (باید IR + 24 رقم باشد و mod-97 معتبر).', 'balepay' ) );
		}
		// ذخیره بدون پیشوند IR (ساختار جدول همان ۲۴ رقم را دارد).
		$sheba = $sheba_full ? substr( $sheba_full, 2 ) : '';

		// S-DUP FIX: جلوگیری از ثبت کارت تکراری در دیتابیس (revalidate را مبهم می‌کرد).
		$duplicate = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM ' . self::table() . ' WHERE card_number = %s AND %d <> id LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$card,
				absint( $id )
			)
		);
		if ( $duplicate ) {
			return new WP_Error( 'bp_dup_card', __( 'این شماره کارت قبلاً ثبت شده است.', 'balepay' ) );
		}

		$data = array(
			'label'       => sanitize_text_field( $args['label'] ?? '' ),
			'bank'        => sanitize_text_field( $args['bank'] ?? '' ),
			'card_number' => $card,
			'sheba'       => $sheba,
			'holder'      => sanitize_text_field( $args['holder'] ?? '' ),
			'is_default'  => ! empty( $args['is_default'] ) ? 1 : 0,
			'sort_order'  => absint( $args['sort_order'] ?? 0 ),
			'enabled'     => ! empty( $args['enabled'] ) ? 1 : 0,
		);

		// S-TXN FIX: نوشتن کارت + پاک‌کردن default دیگران باید اتمیک باشد تا پنجره «بدون default» نباشد.
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
		try {
			if ( $id > 0 ) {
				$wpdb->update( self::table(), $data, array( 'id' => absint( $id ) ) );
				$new_id = absint( $id );
			} else {
				$data['created_at'] = current_time( 'mysql' );
				$wpdb->insert( self::table(), $data );
				$new_id = (int) $wpdb->insert_id;
			}

			if ( ! $new_id ) {
				throw new RuntimeException( 'insert_failed' );
			}

			if ( $data['is_default'] ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET is_default = 0 WHERE id != %d', $new_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
			return new WP_Error( 'bp_save_fail', __( 'ذخیره کارت با خطا مواجه شد.', 'balepay' ) );
		}

		return $new_id;
	}

	public static function delete( $id ) {
		global $wpdb;
		// بررسی دسترسی دفاع‌درعمق برای حذف کارت
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}
		return (bool) $wpdb->delete( self::table(), array( 'id' => absint( $id ) ) );
	}

	/* ---- Validation Helpers ---- */

	public static function luhn_valid( $num ) {
		$sum   = 0;
		$alt   = false;
		for ( $i = strlen( $num ) - 1; $i >= 0; $i-- ) {
			$n = (int) $num[ $i ];
			if ( $alt ) {
				$n *= 2;
				if ( $n > 9 ) {
					$n -= 9;
				}
			}
			$sum += $n;
			$alt = ! $alt;
		}
		return ( $sum % 10 ) === 0;
	}

	/**
	 * K2 FIX: الگوریتم صحیح اعتبارسنجی شبا ایران (ISO 13616 / mod 97).
	 * ورودی: شکل کامل «IR» + 24 رقم (یا 24 رقم خالص که IR اضافه می‌شود).
	 * مراحل: IR00... → جابه‌جایی «IR00» به انتها → تبدیل I=18,R=27 → mod 97 == 1.
	 */
	public static function sheba_valid( $iban ) {
		$iban = strtoupper( preg_replace( '/[^0-9A-Za-z]/', '', (string) $iban ) );
		if ( strpos( $iban, 'IR' ) !== 0 ) {
			$iban = 'IR' . $iban;
		}
		// IR + 2 رقم چک + 22 رقم حساب = 26 کاراکتر.
		if ( ! preg_match( '/^IR\d{24}$/', $iban ) ) {
			return false;
		}

		// حرکت چهار کاراکتر اول (IR + 2 check digit) به انتها.
		$rearranged = substr( $iban, 4 ) . substr( $iban, 0, 4 );

		// تبدیل حروف به عدد (A=10 ... Z=35).
		$letters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
		$num_str = '';
		for ( $i = 0; $i < strlen( $rearranged ); $i++ ) {
			$ch  = $rearranged[ $i ];
			$pos = strpos( $letters, $ch );
			$num_str .= ( $pos !== false ) ? (string) ( $pos + 10 ) : $ch;
		}

		// mod 97 روی رشته طولانی بدون overflow.
		$remainder = 0;
		for ( $i = 0; $i < strlen( $num_str ); $i++ ) {
			$remainder = ( $remainder * 10 + (int) $num_str[ $i ] ) % 97;
		}
		return $remainder === 1;
	}

	public static function mask_card( $card ) {
		$card = preg_replace( '/[^0-9]/', '', (string) $card );
		if ( strlen( $card ) !== 16 ) {
			return $card;
		}
		return substr( $card, 0, 4 ) . ' **** **** ' . substr( $card, 12, 4 );
	}
}