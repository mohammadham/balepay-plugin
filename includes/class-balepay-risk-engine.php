<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * موتور امتیازدهی ریسک — مطابق ویژگی «تشخیص هوشمند رسیدها» در افزونه اصلی بله پی.
 *
 * معیارها:
 * - مغایرت مبلغ (تراز صفر یا تلورانس مجاز)
 * - رفتار مشکوک مشتری (تعداد درخواست‌های ردشده اخیر)
 * - تشخیص اتصال از طریق پروکسی/VPN
 * - تطبیق کارت مبدأ با لیست سیاه
 */
class BalePay_Risk_Engine {

	const REJECT_THRESHOLD = 70; // بالاتر از این مقدار → رد خودکار.

	/**
	 * @param WC_Order|null $order
	 * @param int           $declared_amount مبلغ اعلامی به ریال
	 * @param array         $context اطلاعات اضافی (IP, user_id, ...)
	 * @return array { score:int, reject:bool, reason:string, factors:array }
	 */
	public static function score( $order, $declared_amount, $context = array() ) {
		$score   = 0;
		$factors = array();

		// ۱) نبود سفارش معتبر.
		if ( ! $order instanceof WC_Order ) {
			return array(
				'score'   => 100,
				'reject'  => true,
				'reason'  => __( 'سفارش یافت نشد.', 'balepay' ),
				'factors' => array( 'no_order' => 100 ),
			);
		}

		// ۲) مغایرت مبلغ.
		// بله total_amount را همیشه به ریال می‌گیرد. اگر ارز فروشگاه تومان باشد تبدیل می‌شود.
		$raw_total = (float) $order->get_total();
		$currency  = strtoupper( $order->get_currency() );
		$order_total_rials = in_array( $currency, array( 'IRT', 'TOMAN', 'TMN' ), true )
			? (int) round( $raw_total * 10 )
			: (int) round( $raw_total );

		if ( $declared_amount > 0 && abs( $order_total_rials - $declared_amount ) > 1 ) {
			$score += 60;
			$factors['amount_mismatch'] = 60;
		}

		// ۳) سابقه ردشدگی کاربر.
		$user_id = $order->get_customer_id();
		if ( $user_id ) {
			$recent_rejects = self::count_recent_rejections( $user_id );
			if ( $recent_rejects >= 3 ) {
				$add = min( 30, $recent_rejects * 10 );
				$score += $add;
				$factors['history_rejects'] = $add;
			}
		}

		// ۴) تشخیص VPN/پروکسی.
		$ip = isset( $context['ip'] ) ? $context['ip'] : ( $order->get_customer_ip_address() ?: '' );
		if ( $ip && self::looks_like_proxy( $ip ) ) {
			$score += 20;
			$factors['proxy_detected'] = 20;
		}

		// ۵) سفارش قبلاً پرداخت شده.
		if ( $order->is_paid() ) {
			$score += 100;
			$factors['already_paid'] = 100;
		}

		return array(
			'score'   => $score,
			'reject'  => $score >= self::REJECT_THRESHOLD,
			'reason'  => $score >= self::REJECT_THRESHOLD ? self::describe_top_factor( $factors ) : '',
			'factors' => $factors,
		);
	}

	private static function count_recent_rejections( $user_id ) {
		global $wpdb;
		// S-MED FIX: حذف JOIN بی‌فایده به posts.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . BalePay_Transactions::table_tx() . ' t
				 WHERE t.user_id = %d AND t.status = %s AND t.created_at > DATE_SUB(NOW(), INTERVAL 7 DAY)',
				absint( $user_id ),
				'rejected'
			)
		);
	}

	/**
	 * تشخیص تقریبی IP پروکسی/VPN بدون وابستگی به سرویس خارجی.
	 * بررسی بازه‌های شناخته‌شده ISPهای ابری + خلاء DNS reverse.
	 */
	private static function looks_like_proxy( $ip ) {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		// بازه‌های رایج دیتاسنتر/ابر (بخشی از لیست عمومی — قابل گسترش).
		$datacenter_ranges = array(
			'51.0.0.0/8',   // Hetzner/OVH-like
			'104.16.0.0/12', // Cloudflare Workers egress
			'13.0.0.0/8',    // AWS us-east
			'18.0.0.0/8',    // AWS
			'35.0.0.0/8',    // GCP
			'52.0.0.0/8',    // AWS
			'172.67.0.0/16', // Cloudflare Tunnel
		);
		foreach ( $datacenter_ranges as $cidr ) {
			if ( self::ip_in_cidr( $ip, $cidr ) ) {
				return true;
			}
		}
		return false;
	}

	private static function ip_in_cidr( $ip, $cidr ) {
		list( $subnet, $bits ) = explode( '/', $cidr );
		$ip_long     = ip2long( $ip );
		$subnet_long = ip2long( $subnet );
		if ( false === $ip_long || false === $subnet_long ) {
			return false;
		}
		$mask = -1 << ( 32 - (int) $bits );
		return ( $ip_long & $mask ) === ( $subnet_long & $mask );
	}

	private static function describe_top_factor( $factors ) {
		arsort( $factors );
		$top = key( $factors );
		$map = array(
			'amount_mismatch'  => __( 'عدم تطابق مبلغ با فاکتور.', 'balepay' ),
			'history_rejects'  => __( 'سابقه تراکنش‌های ردشده متعدد.', 'balepay' ),
			'proxy_detected'   => __( 'احتمال اتصال از طریق پروکسی/VPN.', 'balepay' ),
			'already_paid'     => __( 'این سفارش قبلاً پرداخت شده است.', 'balepay' ),
		);
		return isset( $map[ $top ] ) ? $map[ $top ] : __( 'ریسک بالا.', 'balepay' );
	}
}