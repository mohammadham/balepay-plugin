<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * سرویس متمرکز تبدیل و استانداردسازی واحدهای پولی ایران برای درگاه بله.
 * بله در مستندات رسمی خود (docs.bale.ai) مبالغ را الزاماً به «ریال» (IRR) دریافت می‌کند.
 */
class BalePay_Currency_Converter {

	/**
	 * تبدیل هر مبلغی از واحد پول ووکامرس به واحد ریال ایران (عدد صحیح بدون اعشار).
	 *
	 * @param float|int|string $amount مبلغ در واحد پول فعال فروشگاه
	 * @param string|null      $currency واحد پول (اختیاری؛ پیش‌فرض: ارز جاری ووکامرس)
	 * @return int مبلغ به ریال (IRR)
	 */
	public static function to_rials( $amount, $currency = null ) {
		$raw_amount = (float) $amount;
		if ( empty( $currency ) ) {
			$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'IRR';
		}
		$currency = strtoupper( trim( (string) $currency ) );

		// بر اساس واحد پولی ووکامرس
		switch ( $currency ) {
			case 'IRT':
			case 'TOMAN':
			case 'TMN':
				$rials = $raw_amount * 10;
				break;

			case 'IRHT': // هزار تومان
				$rials = $raw_amount * 10000;
				break;

			case 'IRHR': // هزار ریال
				$rials = $raw_amount * 1000;
				break;

			case 'IRR':
			default:
				$rials = $raw_amount;
				break;
		}

		return (int) round( $rials );
	}

	/**
	 * تبدیل ریال به واحد پولی سفارش برای ذخیره در متادیتا یا مقایسه.
	 *
	 * @param int         $rials_amount مبلغ به ریال
	 * @param string|null $target_currency واحد پول مقصد
	 * @return float
	 */
	public static function from_rials( $rials_amount, $target_currency = null ) {
		$rials = (float) $rials_amount;
		if ( empty( $target_currency ) ) {
			$target_currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'IRR';
		}
		$target_currency = strtoupper( trim( (string) $target_currency ) );

		switch ( $target_currency ) {
			case 'IRT':
			case 'TOMAN':
			case 'TMN':
				return round( $rials / 10, 2 );

			case 'IRHT':
				return round( $rials / 10000, 4 );

			case 'IRHR':
				return round( $rials / 1000, 2 );

			case 'IRR':
			default:
				return $rials;
		}
	}

	/**
	 * نام فارسی واحد پولی فعال.
	 *
	 * @param string|null $currency
	 * @return string
	 */
	public static function get_currency_label( $currency = null ) {
		if ( empty( $currency ) ) {
			$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'IRR';
		}
		$currency = strtoupper( trim( (string) $currency ) );

		$labels = array(
			'IRR'   => __( 'ریال', 'balepay' ),
			'IRT'   => __( 'تومان', 'balepay' ),
			'TOMAN' => __( 'تومان', 'balepay' ),
			'TMN'   => __( 'تومان', 'balepay' ),
			'IRHT'  => __( 'هزار تومان', 'balepay' ),
			'IRHR'  => __( 'هزار ریال', 'balepay' ),
		);

		return $labels[ $currency ] ?? $currency;
	}
}
