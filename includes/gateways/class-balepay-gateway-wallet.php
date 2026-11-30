<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * گیت‌وی پرداخت از طریق کیف پول بله.
 * H1 FIX: حذف thankyou_page از گیت‌وی.
 * H3 FIX: حذف فیلد PIN (مسئولیت امنیتی).
 * M9 FIX: بازگشت WP_Error در process_refund.
 * L1 ADD: حالت سندباکس.
 */
class BalePay_Gateway_Wallet extends WC_Payment_Gateway {

	const ID = 'balepay_wallet';

	public function __construct() {
		$this->id                 = self::ID;
		$this->method_title       = __( 'بله‌پی | کیف پول بله', 'balepay' );
		$this->method_description = __( 'پرداخت از موجودی کیف پول کاربر بدون واسطه بیرونی.', 'balepay' );
		$this->has_fields         = true;
		$this->supports           = array( 'products', 'refunds' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( $this, 'register_block_support' ) );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'      => array(
				'title'   => __( 'فعال/غیرفعال', 'balepay' ),
				'type'    => 'checkbox',
				'label'   => __( 'فعال کردن پرداخت با کیف پول بله', 'balepay' ),
				'default' => 'no',
			),
			'title'        => array(
				'title'       => __( 'عنوان', 'balepay' ),
				'type'        => 'text',
				'description' => __( 'عنوان نمایش داده شده در صفحه پرداخت.', 'balepay' ),
				'default'     => __( 'کیف پول بله', 'balepay' ),
			),
			'description'  => array(
				'title'       => __( 'توضیحات', 'balepay' ),
				'type'        => 'textarea',
				'description' => __( 'متن راهنما زیر دکمه پرداخت.', 'balepay' ),
				'default'     => __( 'مبلغ سفارش از موجودی کیف پول بله شما کسر خواهد شد.', 'balepay' ),
			),
			'instructions' => array(
				'title'       => __( 'دستورالعمل‌ها', 'balepay' ),
				'type'        => 'textarea',
				'description' => __( 'متن اختیاری نمایش داده شده هنگام انتخاب این روش.', 'balepay' ),
				'default'     => __( 'شماره همراه بله خود را وارد کنید. لینک پرداخت از طریق ربات بله ارسال می‌شود.', 'balepay' ),
			),
			'min_amount'   => array(
				'title'       => __( 'حداقل مبلغ', 'balepay' ),
				'type'        => 'number',
				'description' => __( 'حداقل مقدار سفارش برای استفاده از این روش (ریال).', 'balepay' ),
				'default'     => '',
			),
			'max_amount'   => array(
				'title'       => __( 'حداکثر مبلغ', 'balepay' ),
				'type'        => 'number',
				'description' => __( 'حداکثر مقدار سفارش برای استفاده از این روش (ریال).', 'balepay' ),
				'default'     => '',
			),
			'sandbox_mode' => array(
				'title'       => __( 'حالت آزمایشی (Sandbox)', 'balepay' ),
				'type'        => 'checkbox',
				'label'       => __( 'فعال کردن حالت تست: تراکنش‌ها خودکار تأیید می‌شوند.', 'balepay' ),
				'description' => __( 'در این حالت سفارش بلافاصله Processing می‌شود.', 'balepay' ),
				'default'     => 'no',
			),
		);
	}

	public function register_block_support( $registry ) {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}
		$registry->register( new BalePay_Blocks_Wallet_Support() );
	}

	public function is_available() {
		if ( ! parent::is_available() ) {
			return false;
		}
		$total = WC()->cart ? WC()->cart->get_total( 'edit' ) : 0;
		$min   = (float) $this->get_option( 'min_amount' );
		$max   = (float) $this->get_option( 'max_amount' );
		if ( $min && $total < $min ) {
			return false;
		}
		if ( $max && $total > $max ) {
			return false;
		}
		return true;
	}

	public function payment_fields() {
		echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );

		$instructions = $this->get_option( 'instructions' );
		if ( $instructions ) {
			echo '<fieldset class="wc-payment-form"><legend>' . esc_html( $this->title ) . '</legend>';
			echo wp_kses_post( wpautop( $instructions ) );
			echo '</fieldset>';
		}

		wp_nonce_field( 'balepay_wallet_pay', 'balepay_wallet_nonce' );
		?>
		<p class="form-row form-row-wide">
			<label for="balepay_wallet_phone"><?php esc_html_e( 'شماره موبایل بله', 'balepay' ); ?> <span class="required">*</span></label>
			<input type="tel" class="input-text" name="balepay_wallet_phone" id="balepay_wallet_phone" required pattern="^09[0-9]{9}$" placeholder="09xxxxxxxxx" autocomplete="tel" inputmode="numeric" maxlength="11" />
		</p>
		<!-- H3 FIX: فیلد PIN حذف شد -->
		<p class="form-row notice-info"><small><?php esc_html_e( 'لینک پرداخت از طریق ربات بله به شماره وارد شده ارسال خواهد شد.', 'balepay' ); ?></small></p>
		<?php
	}

	public function validate_fields() {
		parent::validate_fields();

		$phone = preg_replace( '/[^0-9]/', '', isset( $_POST['balepay_wallet_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['balepay_wallet_phone'] ) ) : '' );
		if ( strlen( $phone ) !== 11 || strpos( $phone, '09' ) !== 0 ) {
			wc_add_notice( __( 'شماره موبایل معتبر نیست. باید با 09 شروع شود و ۱۱ رقم باشد.', 'balepay' ), 'error' );
			return false;
		}

		return true;
	}

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wc_add_notice( __( 'سفارش یافت نشد.', 'balepay' ), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( $order->is_paid() ) {
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		if ( empty( $_POST['balepay_wallet_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['balepay_wallet_nonce'] ), 'balepay_wallet_pay' ) ) {
			wc_add_notice( __( 'اعتبارسنجی امنیتی ناموفق بود. لطفاً دوباره تلاش کنید.', 'balepay' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$phone = preg_replace( '/[^0-9]/', '', isset( $_POST['balepay_wallet_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['balepay_wallet_phone'] ) ) : '' );

		$order->update_meta_data( '_balepay_gateway', self::ID );
		$order->update_meta_data( '_balepay_wallet_phone', $phone );
		$order->save();

		$tx_id = BalePay_Transactions::record_transaction( $order, self::ID, array(
			'reference' => 'wallet-' . wp_generate_password( 12, false ),
			'phone'     => $phone,
		) );

		if ( ! $tx_id ) {
			wc_add_notice( __( 'خطا در ثبت تراکنش. لطفاً دوباره تلاش کنید.', 'balepay' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$sandbox = 'yes' === $this->get_option( 'sandbox_mode' );

		if ( $sandbox ) {
			BalePay_Transactions::set_status( $tx_id, BalePay_Transactions::STATUS_VERIFIED, 'تأیید خودکار در حالت آزمایشی.' );
			$order->payment_complete( 'bp-sandbox-' . $tx_id );
			$order->add_order_note( __( '[بله‌پی] تراکنش در حالت آزمایشی خودکار تأیید شد.', 'balepay' ) );
		} else {
			$order->update_status( 'on-hold', __( '[بله‌پی] درخواست پرداخت از کیف پول ثبت شد؛ در انتظار تأیید داخلی.', 'balepay' ) );
			$order->add_order_note( sprintf( __( 'شماره همراه ثبت‌شده: %s', 'balepay' ), $phone ) );

			// ارسال فاکتور پرداخت از طریق ربات بله.
			if ( BalePay_Bale_Client::is_configured() ) {
				$invoice_result = BalePay_Bale_Client::send_invoice( $phone, $order, $tx_id );
				if ( is_wp_error( $invoice_result ) ) {
					$order->add_order_note( sprintf(
						__( '[بله‌پی] خطای ارسال فاکتور به بله: %s — سفارش در حالت On-Hold ماند.', 'balepay' ),
						$invoice_result->get_error_message()
					) );
				} else {
					$order->update_meta_data( '_balepay_wallet_phone', $phone );
					$order->save();
				}
			} else {
				$order->add_order_note( __( '[بله‌پی] Bot Token بله تنظیم نشده؛ پرداخت باید دستی تأیید شود.', 'balepay' ) );
			}
		}

		WC()->cart->empty_cart();

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'balepay_refund_error', __( 'سفارش یافت نشد.', 'balepay' ) );
		}
		$tx = BalePay_Transactions::get_by_order( $order_id, self::ID );
		if ( ! $tx ) {
			return new WP_Error( 'balepay_no_tx', __( 'تراکنشی برای بازگشت وجه وجود ندارد.', 'balepay' ) );
		}

		$order->add_order_note( sprintf(
			/* translators: 1: amount, 2: reason */
			__( '[بله‌پی] درخواست بازگشت وجه %1$s ریال ثبت شد. دلیل: %2$s', 'balepay' ),
			number_format_i18n( (float) $amount, 0 ),
			sanitize_textarea_field( $reason )
		) );

		BalePay_Transactions::set_status( $tx->id, BalePay_Transactions::STATUS_REJECTED, 'بازگشت وجه: ' . $reason );
		do_action( 'balepay_refund_requested', $tx->id, $amount, $reason, $order );

		// M9 FIX: بازگرداندن WP_Error.
		return new WP_Error( 'balepay_manual_refund', __( 'بازگشت وجه کیف پول باید به‌صورت دستی انجام شود. یادداشت روی سفارش ثبت گردید.', 'balepay' ) );
	}
}

/**
 * پشتیبانی از WooCommerce Blocks برای کیف پول بله.
 */
if ( class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {

	class BalePay_Blocks_Wallet_Support extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {

		protected $gateway;

		public function initialize() {
			$gateways = WC()->payment_gateways->payment_gateways();
			$this->gateway = $gateways[ BalePay_Gateway_Wallet::ID ] ?? null;
		}

		public function is_active() {
			return $this->gateway && $this->gateway->is_available();
		}

		public function get_payment_method_script_handles() {
			wp_register_script(
				'balepay-wallet-blocks-integration',
				BALEPAY_URL . 'assets/js/balepay-blocks-wallet.js',
				array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
				BALEPAY_VERSION,
				true
			);
			return array( 'balepay-wallet-blocks-integration' );
		}

		public function get_payment_method_data() {
			return array(
				'title'        => $this->gateway->title ?? __( 'کیف پول بله', 'balepay' ),
				'description'  => $this->gateway->description ?? '',
				'instructions' => $this->gateway->get_option( 'instructions' ) ?? '',
			);
		}
	}
}