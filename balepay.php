<?php
/**
 * Plugin Name:       بله‌پی | درگاه پرداخت بله و کارت‌به‌کارت برای ووکامرس
 * Plugin URI:        https://example.com/balepay
 * Description:       یک درگاه پرداخت بومی و کاملاً مستقل برای ووکامرس: پرداخت از کیف پول بله، کارت‌به‌کارت با چند کارت مقصد، آپلود رسید، تأیید خودکار/دستی تراکنش، مدیریت وضعیت سفارش، بازگشت وجه و گزارش‌گیری. بدون هیچ وابستگی به سرویس ثالث.
 * Version:           1.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            BalePay Clone
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       balepay
 * Domain Path:       /languages
 * WC requires at least: 5.0
 * WC tested up to:   9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BALEPAY_VERSION', '1.4.0' );
define( 'BALEPAY_FILE', __FILE__ );
define( 'BALEPAY_PATH', plugin_dir_path( __FILE__ ) );
define( 'BALEPAY_URL', plugin_dir_url( __FILE__ ) );
define( 'BALEPAY_DB_VERSION', '1.4' );

require_once BALEPAY_PATH . 'includes/class-balepay-install.php';
require_once BALEPAY_PATH . 'includes/class-balepay-helpers.php';
require_once BALEPAY_PATH . 'includes/class-balepay-transactions.php';
require_once BALEPAY_PATH . 'includes/class-balepay-cards.php';
require_once BALEPAY_PATH . 'includes/class-balepay-log.php';
require_once BALEPAY_PATH . 'includes/class-balepay-upload-handler.php';
require_once BALEPAY_PATH . 'includes/class-balepay-bale-client.php';
require_once BALEPAY_PATH . 'includes/class-balepay-risk-engine.php';
require_once BALEPAY_PATH . 'includes/class-balepay-notifier.php';
require_once BALEPAY_PATH . 'includes/class-balepay-event-processor.php';
require_once BALEPAY_PATH . 'includes/class-balepay-webhook.php';
require_once BALEPAY_PATH . 'includes/class-balepay-longpoller.php';

final class BalePay {

	/** @var BalePay|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		register_activation_hook( BALEPAY_FILE, array( 'BalePay_Install', 'activate' ) );
		register_deactivation_hook( BALEPAY_FILE, array( 'BalePay_Install', 'deactivate' ) );
		add_action( 'before_woocommerce_init', array( $this, 'declare_hpos_compatibility' ) );
		add_action( 'plugins_loaded', array( $this, 'init' ), 5 );
	}

	/** اعلام سازگاری با High-Performance Order Storage */
	public function declare_hpos_compatibility() {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', BALEPAY_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', BALEPAY_FILE, true );
		}
	}

	public function init() {
		load_plugin_textdomain( 'balepay', false, dirname( plugin_basename( BALEPAY_FILE ) ) . '/languages' );

		// اطمینان از وجود ووکامرس.
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'woocommerce_missing_notice' ) );
			return;
		}

		// لود سرویس متمرکز ارز
		require_once BALEPAY_PATH . 'includes/class-balepay-currency.php';

		BalePay_Install::maybe_upgrade();

		// ثبت گیت‌وی‌ها هنگام آماده‌شدن ووکامرس.
		add_filter( 'woocommerce_payment_gateways', array( $this, 'register_gateways' ) );

		// بخش‌های پیشخوان.
		require_once BALEPAY_PATH . 'includes/admin/class-balepay-admin-menu.php';
		new BalePay_Admin_Menu();

		require_once BALEPAY_PATH . 'includes/admin/class-balepay-settings.php';

		// هوک‌های سمت کاربر (چک‌اوت، صفحه تشکر، جزئیات سفارش).
		require_once BALEPAY_PATH . 'includes/frontend/class-balepay-frontend.php';
		new BalePay_Frontend();

		// کران: بررسی دوره‌ای رسیدهای بلاتکلیف.
		require_once BALEPAY_PATH . 'includes/class-balepay-cron.php';
		BalePay_Cron::init();

		// REST API داخلی.
		require_once BALEPAY_PATH . 'includes/class-balepay-rest-api.php';

		do_action( 'balepay_loaded', $this );
	}

	public function register_gateways( $gateways ) {
		require_once BALEPAY_PATH . 'includes/gateways/class-balepay-gateway-wallet.php';
		require_once BALEPAY_PATH . 'includes/gateways/class-balepay-gateway-cardtocard.php';

		$gateways[] = 'BalePay_Gateway_Wallet';
		$gateways[] = 'BalePay_Gateway_CardToCard';

		return $gateways;
	}

	public function woocommerce_missing_notice() {
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'افزونه «بله‌پی» برای فعال شدن به WooCommerce نیاز دارد. لطفاً ووکامرس را نصب و فعال کنید.', 'balepay' )
		);
	}
}

BalePay::instance();