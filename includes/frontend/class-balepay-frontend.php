<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * هوک‌های سمت کاربر: نمایش جزئیات پرداخت در صفحه سفارش،
 * افزودن لینک آپلود مجدد رسید، و نمایش راهنمای کارت‌ها.
 */
class BalePay_Frontend {

	public function __construct() {
		add_action( 'woocommerce_thankyou_balepay_c2c', array( $this, 'order_received_instructions' ), 10, 1 );
		add_action( 'woocommerce_thankyou_balepay_wallet', array( $this, 'order_received_wallet_info' ), 10, 1 );
		add_action( 'woocommerce_view_order', array( $this, 'view_order_details' ), 10, 1 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'display_payment_meta' ), 10, 1 );
	}

	/** صفحه تشکر کارت‌به‌کارت: نمایش کارت مقصد + راهنمای واریز. */
	public function order_received_instructions( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) return;

		$tx = BalePay_Transactions::get_by_order( $order_id, 'balepay_c2c' );
		if ( ! $tx ) return;

		$dest_card = $tx->destination_card;
		$cards     = BalePay_Cards::all();
		$matched   = null;
		foreach ( $cards as $c ) {
			if ( preg_replace( '/[^0-9]/', '', $c->card_number ) === $dest_card ) {
				$matched = $c;
				break;
			}
		}
		?>
		<div class="balepay-thanks">
			<h3><?php esc_html_e( 'راهنمای واریز', 'balepay' ); ?></h3>
			<p><?php printf( esc_html__( 'شناسه پیگیری: %s', 'balepay' ), '<code>' . esc_html( $tx->reference ) . '</code>' ); ?></p>
			<?php if ( $matched ) : ?>
			<table style="width:100%;border-collapse:collapse;margin:10px 0;">
				<tr><td style="padding:6px;border:1px solid #ddd;font-weight:bold;"><?php esc_html_e( 'بانک', 'balepay' ); ?></td>
					<td style="padding:6px;border:1px solid #ddd;"><?php echo esc_html( $matched->bank ); ?></td></tr>
				<tr><td style="padding:6px;border:1px solid #ddd;font-weight:bold;"><?php esc_html_e( 'شماره کارت', 'balepay' ); ?></td>
					<td style="padding:6px;border:1px solid #ddd;" dir="ltr"><code><?php echo esc_html( $matched->card_number ); ?></code></td></tr>
				<?php if ( $matched->sheba ) : ?>
				<tr><td style="padding:6px;border:1px solid #ddd;font-weight:bold;"><?php esc_html_e( 'شماره شبا', 'balepay' ); ?></td>
					<td style="padding:6px;border:1px solid #ddd;" dir="ltr"><code>IR<?php echo esc_html( $matched->sheba ); ?></code></td></tr>
				<?php endif; ?>
				<tr><td style="padding:6px;border:1px solid #ddd;font-weight:bold;"><?php esc_html_e( 'نام صاحب حساب', 'balepay' ); ?></td>
					<td style="padding:6px;border:1px solid #ddd;"><?php echo esc_html( $matched->holder ); ?></td></tr>
				<tr><td style="padding:6px;border:1px solid #ddd;font-weight:bold;"><?php esc_html_e( 'مبلغ دقیق', 'balepay' ); ?></td>
					<td style="padding:6px;border:1px solid #ddd;color:#b3261e;font-weight:bold;"><?php echo esc_html( balepay_format_amount( $order->get_total() ) ); ?> <?php esc_html_e( 'ریال', 'balepay' ); ?></td></tr>
			</table>
			<?php endif; ?>
			<?php
			$timeout_mins = (int) get_option( 'balepay_payment_timeout_minutes', 60 );
			$remaining_sec = max( 0, $timeout_mins * 60 - ( current_time( 'timestamp' ) - strtotime( $order->get_date_created() ) ) );
			?>
			<div id="balepay-countdown-timer" data-seconds="<?php echo esc_attr( $remaining_sec ); ?>" style="margin:12px 0;padding:10px;background:#fef3c7;border:1px solid #f59e0b;border-radius:6px;font-size:13px;display:inline-block;">
				⏱️ <strong><?php esc_html_e( 'زمان باقیمانده جهت واریز وجه:', 'balepay' ); ?></strong>
				<span class="balepay-timer-value" style="font-family:monospace;font-weight:bold;color:#b45309;font-size:15px;margin-right:6px;">--:--</span>
			</div>
			<?php
			$bot_name = get_option( 'balepay_bot_username', '' );
			if ( ! empty( $bot_name ) ) :
			?>
			<div style="margin:10px 0;">
				<a href="<?php echo esc_url( 'https://ble.ir/' . ltrim( $bot_name, '@' ) . '?start=pay_' . $order->get_id() ); ?>" target="_blank" class="button" style="background:#059669;color:#fff;border-radius:6px;text-decoration:none;padding:8px 16px;display:inline-flex;align-items:center;gap:6px;">
					💬 <?php esc_html_e( 'ارسال فیش و پیگیری در پیام‌رسان بله', 'balepay' ); ?>
				</a>
			</div>
			<?php endif; ?>
			<p><?php esc_html_e( 'لطفاً مبلغ فوق را به صورت دقیق واریز کرده و رسید آن را در پنل کاربری یا از طریق دکمه فوق در پیام‌رسان بله ارسال فرمایید.', 'balepay' ); ?></p>
			<p><strong><?php esc_html_e( 'مهلت واریز:', 'balepay' ); ?></strong> <?php echo esc_html( (int) get_option( 'balepay_payment_timeout_minutes', 60 ) ); ?> <?php esc_html_e( 'دقیقه', 'balepay' ); ?></p>
		</div>
		<?php
	}

	/** صفحه تشکر کیف پول بله. */
	public function order_received_wallet_info( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) return;
		echo '<div class="balepay-thanks balepay-status-onhold">';
		esc_html_e( 'درخواست پرداخت شما از کیف پول بله ثبت شد و پس از بررسی نهایی تأیید خواهد گردید.', 'balepay' );
		echo '</div>';
	}

	/** نمایش جزئیات پرداخت در صفحه مشاهده سفارش مشتری. */
	public function view_order_details( $order_id ) {
		$this->display_payment_meta( wc_get_order( $order_id ) );
	}

	public function display_payment_meta( $order ) {
		if ( ! $order instanceof WC_Order ) return;

		$methods = array( 'balepay_c2c', 'balepay_wallet' );
		foreach ( $methods as $mid ) {
			$tx = BalePay_Transactions::get_by_order( $order->get_id(), $mid );
			if ( ! $tx ) continue;
			?>
			<section class="balepay-order-payment-meta">
				<h3><?php esc_html_e( 'جزئیات پرداخت بله‌پی', 'balepay' ); ?></h3>
				<ul>
					<li><?php printf( esc_html__( 'شناسه تراکنش: %s', 'balepay' ), '<code>' . esc_html( $tx->reference ) . '</code>' ); ?></li>
					<li><?php printf( esc_html__( 'وضعیت: %s', 'balepay' ), '<strong>' . esc_html( balepay_status_label_fa( $tx->status ) ) . '</strong>' ); ?></li>
					<?php if ( $tx->destination_card ) : ?>
					<li><?php printf( esc_html__( 'کارت مقصد: %s', 'balepay' ), '<code dir="ltr">' . esc_html( BalePay_Cards::mask_card( $tx->destination_card ) ) . '</code>' ); ?></li>
					<?php endif; ?>
					<?php if ( $tx->trace_code ) : ?>
					<li><?php printf( esc_html__( 'کد رهگیری: %s', 'balepay' ), '<code>' . esc_html( $tx->trace_code ) . '</code>' ); ?></li>
					<?php endif; ?>
					<li><?php printf( esc_html__( 'تاریخ: %s', 'balepay' ), esc_html( balepay_shamsi_datetime( $tx->created_at ) ) ); ?></li>
				</ul>
				<?php
				// امکان آپلود مجدد رسید اگر هنوز pending است.
				if ( $tx->status === 'pending' && $mid === 'balepay_c2c' ) {
					$this->render_reupload_form( $tx, $order );
				}
				?>
			</section>
			<?php
		}
	}

	private function render_reupload_form( $tx, $order ) {
		if ( ! is_user_logged_in() || get_current_user_id() !== (int) $order->get_customer_id() ) {
			return;
		}
		?>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="balepay_reupload" />
			<input type="hidden" name="balepay_tx_id" value="<?php echo esc_attr( $tx->id ); ?>" />
			<?php wp_nonce_field( 'balepay_reupload_' . $tx->id, 'balepay_reupload_nonce' ); ?>
			<p>
				<label for="balepay_reupload_file"><?php esc_html_e( 'آپلود رسید واریز', 'balepay' ); ?>:</label>
				<input type="file" name="balepay_reupload_file" id="balepay_reupload_file" accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf" required />
			</p>
			<button type="submit" class="button"><?php esc_html_e( 'ارسال رسید', 'balepay' ); ?></button>
		</form>
		<?php
	}
}

/** برچسب فارسی وضعیت تراکنش. */
if ( ! function_exists( 'balepay_status_label_fa' ) ) {
	function balepay_status_label_fa( $status ) {
		$map = array(
			'pending'  => __( 'در انتظار', 'balepay' ),
			'verified' => __( 'تأییدشده', 'balepay' ),
			'rejected' => __( 'ردشده', 'balepay' ),
			'expired'  => __( 'منقضی', 'balepay' ),
		);
		return $map[ $status ] ?? ucfirst( $status );
	}
}
