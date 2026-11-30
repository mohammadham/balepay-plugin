<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * گیت‌وی کارت‌به‌کارت با چند کارت مقصد + آپلود رسید + تأیید دستی/خودکار.
 * H1 FIX: حذف thankyou_page از گیت‌وی (frontend آن را مدیریت می‌کند).
 * C3 FIX: ماسک کردن شماره کارت در Blocks JS data.
 * C5 FIX: استفاده از BalePay_Upload_Handler مشترک.
 * M9 FIX: بازگشت WP_Error در process_refund.
 * L1 ADD: حالت سندباکس.
 */
class BalePay_Gateway_CardToCard extends WC_Payment_Gateway {

	const ID = 'balepay_c2c';

	public function __construct() {
		$this->id                 = self::ID;
		$this->method_title       = __( 'بله‌پی | کارت‌به‌کارت', 'balepay' );
		$this->method_description = __( 'واریز مستقیم به کارت‌های تعریف‌شده فروشگاه با امکان ارسال رسید و تأیید توسط مدیر.', 'balepay' );
		$this->has_fields         = true;
		$this->supports           = array( 'products', 'refunds' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( $this, 'register_block_support' ) );

		// S1/S2 FIX: هندلرهای AJAX برای QR داخلی و کپی امن شماره کارت/شبا.
		add_action( 'wp_ajax_balepay_qr', array( $this, 'ajax_render_qr' ) );
		add_action( 'wp_ajax_nopriv_balepay_qr', array( $this, 'ajax_render_qr' ) );
		add_action( 'wp_ajax_balepay_copy_value', array( $this, 'ajax_copy_value' ) );
		add_action( 'wp_ajax_nopriv_balepay_copy_value', array( $this, 'ajax_copy_value' ) );
	}

	/**
	 * S2 FIX: تولید QR Code محلی (PNG) بدون ارسال شماره کارت به سرویس خارجی.
	 * الگوریتم QR ساده‌سازی‌شده با GD؛ در صورت نبود GD خروجی SVG متنی.
	 */
	public function ajax_render_qr() {
		$card_id = absint( $_GET['balepay_qr'] ?? 0 );
		$nonce   = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		if ( ! $card_id || ! wp_verify_nonce( $nonce, 'balepay_qr_' . $card_id ) ) {
			status_header( 403 );
			nocache_headers();
			exit;
		}
		$card = BalePay_Cards::get( $card_id );
		if ( ! $card || ! $card->enabled ) {
			status_header( 404 );
			nocache_headers();
			exit;
		}

		$data = (string) $card->card_number; // فقط برای رندر محلی؛ از سرور بیرون نمی‌رود.
		header( 'Content-Type: image/png' );
		header( 'Cache-Control: private, no-transform, max-age=300' );

		echo balepay_generate_qr_png( $data, 120 ); // تابع کمکی زیر.
		exit;
	}

	/**
	 * S1 FIX: بازگرداندن مقدار واقعی کارت/شبا فقط پس از تأیید nonce — نه چاپ در DOM.
	 */
	public function ajax_copy_value() {
		check_ajax_referer( 'balepay_copy', 'nonce' );
		$card_id = absint( $_POST['card_id'] ?? 0 );
		$field   = sanitize_key( $_POST['field'] ?? '' );

		$card = $card_id ? BalePay_Cards::get( $card_id ) : null;
		if ( ! $card || ! $card->enabled ) {
			wp_send_json_error( array( 'message' => __( 'کارت نامعتبر.', 'balepay' ) ), 404 );
		}

		$value = '';
		if ( 'card' === $field ) {
			$value = (string) $card->card_number;
		} elseif ( 'sheba' === $field && $card->sheba ) {
			$value = 'IR' . $card->sheba;
		}

		if ( '' === $value ) {
			wp_send_json_error( array( 'message' => __( 'مقداری برای کپی نیست.', 'balepay' ) ), 400 );
		}
		wp_send_json_success( array( 'value' => $value ) );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'              => array(
				'title'   => __( 'فعال/غیرفعال', 'balepay' ),
				'type'    => 'checkbox',
				'label'   => __( 'فعال کردن کارت‌به‌کارت', 'balepay' ),
				'default' => 'yes',
			),
			'title'                => array(
				'title'       => __( 'عنوان', 'balepay' ),
				'type'        => 'text',
				'description' => __( 'عنوان نمایش داده شده در صفحه پرداخت.', 'balepay' ),
				'default'     => __( 'کارت‌به‌کارت', 'balepay' ),
			),
			'description'          => array(
				'title'       => __( 'توضیحات', 'balepay' ),
				'type'        => 'textarea',
				'description' => __( 'راهنمای کلی برای مشتری.', 'balepay' ),
				'default'     => __( 'لطفاً مبلغ دقیق سفارش را به یکی از کارت‌های زیر واریز کرده و رسید آن را بارگذاری کنید.', 'balepay' ),
			),
			'instructions'         => array(
				'title'       => __( 'دستورالعمل‌ها', 'balepay' ),
				'type'        => 'textarea',
				'description' => __( 'متنی که پس از انتخاب این روش پرداخت به مشتری نمایش داده می‌شود.', 'balepay' ),
				'default'     => __( 'مبلغ را دقیقاً به یکی از کارت‌های زیر واریز کنید. سپس رسید تصویری را بارگذاری نمایید.', 'balepay' ),
			),
			'receipt_required'     => array(
				'title'   => __( 'لزوم آپلود رسید', 'balepay' ),
				'type'    => 'checkbox',
				'label'   => __( 'مشتری باید تصویر رسید واریز را بارگذاری کند.', 'balepay' ),
				'default' => 'yes',
			),
			'allow_multiple_cards' => array(
				'title'   => __( 'اجازه انتخاب چند کارت مقصد', 'balepay' ),
				'type'    => 'checkbox',
				'label'   => __( 'اگر بیش از یک کارت فعال دارید، مشتری می‌تواند انتخاب کند.', 'balepay' ),
				'default' => 'yes',
			),
			'payment_timeout'      => array(
				'title'       => __( 'مهلت پرداخت (دقیقه)', 'balepay' ),
				'type'        => 'number',
				'description' => __( 'پس از این مدت، تراکنش منقضی تلقی می‌شود.', 'balepay' ),
				'default'     => 60,
			),
			'min_amount'           => array(
				'title'       => __( 'حداقل مبلغ', 'balepay' ),
				'type'        => 'number',
				'description' => __( 'حداقل مقدار سفارش برای استفاده از این روش (ریال). خالی = بدون محدودیت.', 'balepay' ),
				'default'     => '',
			),
			'max_amount'           => array(
				'title'       => __( 'حداکثر مبلغ', 'balepay' ),
				'type'        => 'number',
				'description' => __( 'حداکثر مقدار سفارش برای استفاده از این روش (ریال). خالی = بدون محدودیت.', 'balepay' ),
				'default'     => '',
			),
			'sandbox_mode'         => array(
				'title'       => __( 'حالت آزمایشی (Sandbox)', 'balepay' ),
				'type'        => 'checkbox',
				'label'       => __( 'فعال کردن حالت تست: تراکنش‌ها خودکار تأیید می‌شوند.', 'balepay' ),
				'description' => __( 'در این حالت نیازی به بررسی دستی رسید نیست و سفارش بلافاصله Processing می‌شود.', 'balepay' ),
				'default'     => 'no',
			),
			'autoview_enabled'     => array(
				'title'       => __( 'احراز خودکار واریز (بلوپال/Safir)', 'balepay' ),
				'type'        => 'checkbox',
				'label'       => __( 'استفاده از Safir OTP برای تأیید خودکار تراکنش بدون نیاز به رسید.', 'balepay' ),
				'description' => __( 'نیازمند تنظیم Safir Client ID/Secret در صفحه تنظیمات بله‌پی. در صورت عدم کانفیگ، فرآیند دستی انجام می‌شود.', 'balepay' ),
				'default'     => 'no',
			),
			'qr_code_display'      => array(
				'title'   => __( 'نمایش QR Code کارت', 'balepay' ),
				'type'    => 'checkbox',
				'label'   => __( 'ساخت QR Code برای اسکن سریع شماره کارت توسط مشتری.', 'balepay' ),
				'default' => 'yes',
			),
			'copy_to_clipboard'    => array(
				'title'   => __( 'دکمه کپی یک‌کلیکی', 'balepay' ),
				'type'    => 'checkbox',
				'label'   => __( 'امکان کپی شماره کارت یا شبا با یک کلیک.', 'balepay' ),
				'default' => 'yes',
			),
		);
	}

	public function register_block_support( $registry ) {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}
		$registry->register( new BalePay_Blocks_CardToCard_Support() );
	}

	public function enqueue_assets() {
		if ( ! is_checkout() && ! is_wc_endpoint_url( 'order-received' ) && ! is_account_page() ) {
			return;
		}
		wp_enqueue_style( 'balepay-checkout', BALEPAY_URL . 'assets/css/balepay.css', array(), BALEPAY_VERSION );
		wp_enqueue_script( 'balepay-checkout', BALEPAY_URL . 'assets/js/balepay.js', array( 'jquery' ), BALEPAY_VERSION, true );
		wp_localize_script( 'balepay-checkout', 'balepayCheckout', array(
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'copyNonce' => wp_create_nonce( 'balepay_copy' ), // S1 FIX: nonce برای AJAX کپی.
			'i18n'      => array(
				'receiptTooBig' => __( 'حجم فایل رسید نباید بیشتر از ۲ مگابایت باشد.', 'balepay' ),
				'badType'       => __( 'فقط JPG، PNG، WebP یا PDF مجاز است.', 'balepay' ),
				'confirmSubmit' => __( 'آیا مطمئن هستید؟ پس از ثبت، امکان ویرایش وجود ندارد.', 'balepay' ),
			),
		) );
	}

	public function is_available() {
		if ( ! parent::is_available() ) {
			return false;
		}
		$cards = BalePay_Cards::active_cards();
		if ( empty( $cards ) ) {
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

		$cards = BalePay_Cards::active_cards();
		if ( empty( $cards ) ) {
			echo '<p class="balepay-error">' . esc_html__( 'هیچ کارت مقصدی تنظیم نشده است. با پشتیبانی تماس بگیرید.', 'balepay' ) . '</p>';
			return;
		}

		wp_nonce_field( 'balepay_c2c_pay', 'balepay_c2c_nonce' );

		$multiple = count( $cards ) > 1 && 'yes' === $this->get_option( 'allow_multiple_cards' );
		?>
		<div class="balepay-cards-list" role="radiogroup" aria-label="<?php esc_attr_e( 'انتخاب کارت مقصد', 'balepay' ); ?>">
		<?php foreach ( $cards as $index => $card ) : ?>
			<label class="balepay-card-option <?php echo $multiple ? '' : 'single'; ?>" tabindex="0">
				<?php if ( $multiple ) : ?>
					<input type="radio" name="balepay_dest_card" value="<?php echo esc_attr( $card->id ); ?>" <?php checked( $index, 0 ); ?> required aria-label="<?php echo esc_attr( $card->holder . ' - ' . BalePay_Cards::mask_card( $card->card_number ) ); ?>" />
				<?php else : ?>
					<input type="hidden" name="balepay_dest_card" value="<?php echo esc_attr( $card->id ); ?>" />
				<?php endif; ?>
				<span class="balepay-card-meta">
					<strong><?php echo esc_html( $card->holder ?: $card->label ); ?></strong><br/>
					<?php // S1 FIX: نمایش ماسک‌شده؛ مقدار واقعی فقط در attribute امن برای AJAX copy. ?>
					<code dir="ltr" class="balepay-copyable" data-card-id="<?php echo esc_attr( $card->id ); ?>">
						<?php echo esc_html( BalePay_Cards::mask_card( $card->card_number ) ); ?>
						<?php if ( 'yes' === $this->get_option( 'copy_to_clipboard' ) ) : ?>
							<button type="button" class="balepay-copy-btn" data-field="card" aria-label="<?php esc_attr_e( 'کپی شماره کارت', 'balepay' ); ?>">📋</button>
						<?php endif; ?>
					</code><br/>
					<?php if ( $card->sheba ) : ?>
						<small class="balepay-copyable" data-card-id="<?php echo esc_attr( $card->id ); ?>">
							شبا: <?php echo esc_html( 'IR' . substr( $card->sheba, 0, 4 ) . str_repeat( '•', max( 0, strlen( $card->sheba ) - 8 ) ) . substr( $card->sheba, -4 ) ); ?>
							<?php if ( 'yes' === $this->get_option( 'copy_to_clipboard' ) ) : ?>
								<button type="button" class="balepay-copy-btn" data-field="sheba" aria-label="<?php esc_attr_e( 'کپی شبا', 'balepay' ); ?>">📋</button>
							<?php endif; ?>
						</small><br/>
					<?php endif; ?>
					<small>🏦 <?php echo esc_html( ! empty( $card->bank ) ? $card->bank : balepay_detect_bank( $card->card_number ) ); ?></small>
					<?php // S2 FIX: QR داخلی (no third-party). لینک دانلود QR از endpoint احراز هویت‌شده. ?>
					<?php if ( 'yes' === $this->get_option( 'qr_code_display' ) ) : ?>
						<br/><img src="<?php echo esc_url( add_query_arg( array( 'balepay_qr' => $card->id, '_wpnonce' => wp_create_nonce( 'balepay_qr_' . $card->id ) ), admin_url( 'admin-ajax.php' ) ) ); ?>" alt="QR" class="balepay-qr" width="120" height="120" loading="lazy" />
					<?php endif; ?>
				</span>
			</label>
		<?php endforeach; ?>
		</div>

		<p class="form-row form-row-wide">
			<label for="balepay_trace_code"><?php esc_html_e( 'کد رهگیری / ۱۰ رقم آخر کارت مبدأ (اختیاری)', 'balepay' ); ?></label>
			<input type="text" class="input-text" name="balepay_trace_code" id="balepay_trace_code" maxlength="40" autocomplete="off" />
		</p>

		<?php if ( 'yes' === $this->get_option( 'receipt_required' ) ) : ?>
			<p class="form-row form-row-wide">
				<label for="balepay_receipt_file"><?php esc_html_e( 'تصویر یا فایل رسید واریز', 'balepay' ); ?> <span class="required">*</span></label>
				<input type="file" name="balepay_receipt_file" id="balepay_receipt_file" accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf" required />
				<small><?php esc_html_e( 'حداکثر حجم: ۲ مگابایت — فرمت‌های مجاز: JPG, PNG, WebP, PDF', 'balepay' ); ?></small>
			</p>
		<?php endif; ?>
		<?php
	}

	public function validate_fields() {
		parent::validate_fields();

		if ( 'yes' === $this->get_option( 'receipt_required' ) && empty( $_FILES['balepay_receipt_file']['tmp_name'] ) ) {
			wc_add_notice( __( 'بارگذاری رسید الزامی است.', 'balepay' ), 'error' );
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

		if ( empty( $_POST['balepay_c2c_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['balepay_c2c_nonce'] ), 'balepay_c2c_pay' ) ) {
			wc_add_notice( __( 'اعتبارسنجی امنیتی ناموفق بود.', 'balepay' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$dest_id = absint( $_POST['balepay_dest_card'] ?? 0 );
		$cards   = BalePay_Cards::active_cards();
		if ( empty( $cards ) ) {
			wc_add_notice( __( 'کارت مقصدی تنظیم نشده است.', 'balepay' ), 'error' );
			return array( 'result' => 'failure' );
		}
		if ( ! $dest_id ) {
			$dest_id = $cards[0]->id;
		}
		$dest = BalePay_Cards::get( $dest_id );
		if ( ! $dest || ! $dest->enabled ) {
			wc_add_notice( __( 'کارت مقصد انتخاب‌شده نامعتبر است.', 'balepay' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$trace = isset( $_POST['balepay_trace_code'] ) ? sanitize_text_field( wp_unslash( $_POST['balepay_trace_code'] ) ) : '';
		$trace = mb_substr( $trace, 0, 40 );

		$order->update_meta_data( '_balepay_gateway', self::ID );
		$order->update_meta_data( '_balepay_dest_card_id', $dest->id );
		$order->save();

		$tx_id = BalePay_Transactions::record_transaction( $order, self::ID, array(
			'reference'        => 'c2c-' . wp_generate_password( 12, false ),
			'destination_card' => $dest->card_number,
			'trace_code'       => $trace,
		) );

		if ( ! $tx_id ) {
			wc_add_notice( __( 'خطا در ثبت تراکنش. لطفاً دوباره تلاش کنید.', 'balepay' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$sandbox = 'yes' === $this->get_option( 'sandbox_mode' );

		// آپلود رسید اگر الزامی باشد.
		if ( 'yes' === $this->get_option( 'receipt_required' ) ) {
			if ( empty( $_FILES['balepay_receipt_file']['tmp_name'] ) ) {
				wc_add_notice( __( 'بارگذاری رسید الزامی است.', 'balepay' ), 'error' );
				BalePay_Transactions::set_status( $tx_id, BalePay_Transactions::STATUS_REJECTED, 'رسید دریافت نشد.' );
				return array( 'result' => 'failure' );
			}

			$file = $_FILES['balepay_receipt_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- handled below.
			$att_id = BalePay_Upload_Handler::handle_receipt_upload( $file, $order );
			if ( is_wp_error( $att_id ) ) {
				wc_add_notice( $att_id->get_error_message(), 'error' );
				BalePay_Transactions::set_status( $tx_id, BalePay_Transactions::STATUS_REJECTED, 'خطا در آپلود رسید.' );
				return array( 'result' => 'failure' );
			}
			BalePay_Transactions::add_receipt( $tx_id, $att_id, get_current_user_id() );
		}

			if ( $sandbox ) {
				BalePay_Transactions::set_status( $tx_id, BalePay_Transactions::STATUS_VERIFIED, 'تأیید خودکار در حالت آزمایشی.' );
				$order->payment_complete( 'bp-sandbox-' . $tx_id );
				$order->add_order_note( __( '[بله‌پی] تراکنش در حالت آزمایشی خودکار تأیید شد.', 'balepay' ) );
			} elseif ( 'yes' === $this->get_option( 'autoview_enabled' ) ) { // C2 FIX: حذف دو-نفی گیج‌کننده؛ OTP برای مهمان هم مجاز.
				// احراز خودکار از طریق Safir OTP (بدون نیاز به رسید).
				$customer_phone = $order->get_billing_phone();
				if ( $customer_phone ) {
					$otp_result = BalePay_Bale_Client::safir_send_otp( $customer_phone, 5 );
					if ( ! is_wp_error( $otp_result ) ) {
						$order->update_meta_data( '_balepay_safir_request_id', $otp_result['request_id'] ?? '' );
						$order->save();
						$order->update_status( 'on-hold', sprintf(
							__( '[بله‌پی] کد تأیید به %s ارسال شد. پس از وارد کردن کد، تراکنش خودکار تأیید می‌گردد.', 'balepay' ),
							balepay_masked_phone( $customer_phone )
						) );
						BalePay_Notifier::send_email( 'receipt_uploaded', $order, array( 'note' => 'OTP ارسالی' ) );
					} else {
						// Fallback به حالت دستی اگر Safir خطا داد.
						$order->update_status( 'on-hold', sprintf(
							__( '[بله‌پی] واریز اعلام شد؛ در انتظار بررسی. خطای Safir: %s', 'balepay' ),
							$otp_result->get_error_message()
						) );
					}
				} else {
					$order->update_status( 'on-hold', __( '[بله‌پی] شماره تلفن مشتری موجود نیست؛ بررسی دستی لازم است.', 'balepay' ) );
				}
			} else {
				$order->update_status( 'on-hold', sprintf(
					/* translators: 1: masked card, 2: trace */
					__( '[بله‌پی] واریز کارت‌به‌کارت اعلام شد؛ در انتظار بررسی رسید. کارت مقصد: %1$s — کد رهگیری: %2$s', 'balepay' ),
					BalePay_Cards::mask_card( $dest->card_number ),
					$trace ?: '—'
				) );
				// نوتیفیکیشن مدیر.
				BalePay_Notifier::notify_admin_new_receipt( $tx_id, $order );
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
			__( '[بله‌پی] درخواست بازگشت وجه %1$s ریال به کارت مبدأ ثبت شد. دلیل: %2$s', 'balepay' ),
			number_format_i18n( (float) $amount, 0 ),
			sanitize_textarea_field( $reason )
		) );

		BalePay_Transactions::set_status( $tx->id, BalePay_Transactions::STATUS_REJECTED, 'بازگشت وجه درخواست شد: ' . $reason );
		do_action( 'balepay_refund_requested', $tx->id, $amount, $reason, $order );

		// M9 FIX: بازگرداندن WP_Error به جای true تا ووکامرس بداند بازگشت وجه واقعی انجام نشده.
		return new WP_Error( 'balepay_manual_refund', __( 'بازگشت وجه کارت‌به‌کارت باید به‌صورت دستی انجام شود. یادداشت روی سفارش ثبت گردید.', 'balepay' ) );
	}
}

/**
 * پشتیبانی از WooCommerce Blocks برای کارت‌به‌کارت.
 * C3 FIX: ماسک کردن شماره کارت و شبا در داده‌های JS.
 */
if ( class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {

	class BalePay_Blocks_CardToCard_Support extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {

		protected $gateway;

		public function initialize() {
			$gateways = WC()->payment_gateways->payment_gateways();
			$this->gateway = $gateways[ BalePay_Gateway_CardToCard::ID ] ?? null;
		}

		public function is_active() {
			return $this->gateway && $this->gateway->is_available();
		}

		public function get_payment_method_script_handles() {
			wp_register_script(
				'balepay-c2c-blocks-integration',
				BALEPAY_URL . 'assets/js/balepay-blocks.js',
				array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
				BALEPAY_VERSION,
				true
			);
			return array( 'balepay-c2c-blocks-integration' );
		}

		public function get_payment_method_data() {
			$cards = BalePay_Cards::active_cards();
			return array(
				'title'          => $this->gateway->title ?? __( 'کارت‌به‌کارت', 'balepay' ),
				'description'    => $this->gateway->description ?? '',
				'instructions'   => $this->gateway->get_option( 'instructions' ) ?? '',
				'receiptRequired' => 'yes' === ( $this->gateway->get_option( 'receipt_required' ) ?? 'no' ),
				'allowMultipleCards' => 'yes' === ( $this->gateway->get_option( 'allow_multiple_cards' ) ?? 'no' ),
				'cards'          => array_map( function( $c ) {
					return array(
						'id'         => (int) $c->id,
						'label'      => $c->label,
						'bank'       => $c->bank,
							'cardNumber' => BalePay_Cards::mask_card( $c->card_number ), // C3 FIX: masked
							'sheba'      => $c->sheba ? balepay_mask_sheba( $c->sheba ) : '', // C3 FIX: consistent masking
						'holder'     => $c->holder,
					);
				}, $cards ),
			);
		}
	}
}