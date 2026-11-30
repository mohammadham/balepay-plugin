<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * منوی پیشخوان: تراکنش‌ها، کارت‌های مقصد، تنظیمات بله و لاگ سیستم.
 * C5 FIX: حذف Reflection — استفاده از BalePay_Upload_Handler مشترک.
 * H5 FIX: استفاده از get_edit_order_url() برای سازگاری HPOS+CPT.
 * M4 FIX: حذف rawurlencode در redirect notice.
 */
class BalePay_Admin_Menu {

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_post_balepay_reupload', array( $this, 'handle_frontend_reupload' ) );
		add_action( 'admin_post_nopriv_balepay_reupload', array( $this, 'handle_frontend_reupload' ) );
		add_action( 'admin_post_balepay_set_webhook', array( $this, 'handle_set_webhook' ) );
		add_action( 'admin_post_balepay_delete_webhook', array( $this, 'handle_delete_webhook' ) );
		add_action( 'admin_post_balepay_export_csv', array( $this, 'handle_export_csv' ) );
	}

	public function handle_set_webhook() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'اجازه دسترسی ندارید.', 'balepay' ) );
		}
		check_admin_referer( 'balepay_set_webhook' );

		$url    = rest_url( 'balepay/v1/webhook' );
		$secret = trim( (string) BalePay_Bale_Client::decrypt_sensitive( get_option( 'balepay_webhook_secret', '' ) ) );
		$result = BalePay_Bale_Client::set_webhook( $url, $secret );

		if ( is_wp_error( $result ) ) {
			$this->redirect_with_notice( 'balepay-settings', sprintf( __( 'خطا در ثبت وبهوک: %s', 'balepay' ), $result->get_error_message() ), true );
		} else {
			BalePay_Log::info( 'Webhook registered: ' . $url );
			$this->redirect_with_notice( 'balepay-settings', __( 'وبهوک با موفقیت نزد سرور بله ثبت شد.', 'balepay' ) );
		}
	}

	public function handle_delete_webhook() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'اجازه دسترسی ندارید.', 'balepay' ) );
		}
		check_admin_referer( 'balepay_delete_webhook' );

		$result = BalePay_Bale_Client::api_call( 'deleteWebhook', array() );
		if ( is_wp_error( $result ) ) {
			$this->redirect_with_notice( 'balepay-settings', $result->get_error_message(), true );
		} else {
			delete_option( 'balepay_last_update_offset' );
			BalePay_LongPoller::maybe_schedule(); // فعال کردن polling جایگزین.
			$this->redirect_with_notice( 'balepay-settings', __( 'وبهوک حذف شد؛ Long-Polling فعال گردید.', 'balepay' ) );
		}
	}

	/**
	 * خروجی رسمی CSV تراکنش‌های بله‌پی جهت امور مالی و حسابداری فروشگاه.
	 */
	public function handle_export_csv() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'اجازه دسترسی ندارید.', 'balepay' ) );
		}
		check_admin_referer( 'balepay_export_csv' );

		global $wpdb;
		$table = BalePay_Transactions::table_tx();
		$rows  = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id DESC LIMIT 5000" );

		$filename = 'balepay-transactions-' . date( 'Y-m-d-His' ) . '.csv';

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );

		$out = fopen( 'php://output', 'w' );
		// افزودن UTF-8 BOM جهت نمایش صحیح فارسی در نرم‌افزار اکسل
		fputs( $out, "\xEF\xBB\xBF" );

		fputcsv( $out, array( 'شناسه تراکنش', 'شماره سفارش', 'روش پرداخت', 'مبلغ', 'واحد پول', 'وضعیت', 'کد پیگیری', 'کارت مقصد', 'تاریخ ثبت' ) );

		if ( ! empty( $rows ) ) {
			foreach ( $rows as $r ) {
				fputcsv( $out, array(
					$r->id,
					$r->order_id,
					$r->method_id === 'balepay_wallet' ? 'کیف پول بله' : 'کارت به کارت',
					$r->amount,
					$r->currency,
					balepay_status_label_fa( $r->status ),
					$r->trace_code ?: $r->reference,
					$r->destination_card,
					$r->created_at,
				) );
			}
		}

		fclose( $out );
		exit;
	}

	/** S6 FIX: بررسی دسترسی دفاع‌درعمق برای همه صفحات نمایش. */
	private function guard_cap() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'اجازه دسترسی ندارید.', 'balepay' ), 403 );
		}
	}

	public function register_menu() {
		$cap = 'manage_woocommerce';

		add_menu_page(
			__( 'بله‌پی', 'balepay' ),
			__( 'بله‌پی', 'balepay' ),
			$cap,
			'balepay',
			array( $this, 'render_dashboard_page' ),
			'dashicons-money-alt',
			58
		);

		add_submenu_page( 'balepay', __( 'داشبورد', 'balepay' ), __( 'داشبورد', 'balepay' ), $cap, 'balepay', array( $this, 'render_dashboard_page' ) );
		add_submenu_page( 'balepay', __( 'تراکنش‌ها', 'balepay' ), __( 'تراکنش‌ها', 'balepay' ), $cap, 'balepay-transactions', array( $this, 'render_transactions_page' ) );
		add_submenu_page( 'balepay', __( 'کارت‌های مقصد', 'balepay' ), __( 'کارت‌های مقصد', 'balepay' ), $cap, 'balepay-cards', array( $this, 'render_cards_page' ) );
		add_submenu_page( 'balepay', __( 'تنظیمات بله‌پی', 'balepay' ), __( 'تنظیمات افزونه', 'balepay' ), $cap, 'balepay-settings', array( $this, 'render_settings_page' ) );
		add_submenu_page( 'balepay', __( 'لاگ سیستم', 'balepay' ), __( 'لاگ سیستم', 'balepay' ), $cap, 'balepay-logs', array( $this, 'render_logs_page' ) );
	}

	public function render_settings_page() {
		$this->guard_cap(); // S6 FIX: یکپارچه با سایر صفحات.
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'تنظیمات بله‌پی', 'balepay' ); ?></h1>
			<?php $this->print_notices(); ?>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'balepay_api_group' );
				do_settings_sections( 'balepay-settings' );
				submit_button( __( 'ذخیره تنظیمات', 'balepay' ) );
				?>
			</form>

			<hr/>
			<h2><?php esc_html_e( 'ثبت/بازنشانی وبهوک', 'balepay' ); ?></h2>
			<p><?php esc_html_e( 'پس از ذخیره تنظیمات بالا، روی دکمه زیر بزنید تا آدرس وبهوک نزد سرور بله ثبت شود:', 'balepay' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'balepay_set_webhook' ); ?>
				<input type="hidden" name="action" value="balepay_set_webhook" />
				<button type="submit" class="button button-primary"><?php esc_html_e( 'ثبت وبهوک نزد بله', 'balepay' ); ?></button>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-top:8px;">
				<?php wp_nonce_field( 'balepay_delete_webhook' ); ?>
				<input type="hidden" name="action" value="balepay_delete_webhook" />
				<button type="submit" class="button"><?php esc_html_e( 'حذف وبهوک (بازگشت به Polling)', 'balepay' ); ?></button>
			</form>
		</div>
		<?php
	}

	public function enqueue_assets( $hook ) {
		if ( strpos( $hook, 'balepay' ) === false ) {
			return;
		}
		wp_enqueue_style( 'balepay-admin', BALEPAY_URL . 'assets/css/balepay-admin.css', array(), BALEPAY_VERSION );
	}

	/* ---------- Actions ---------- */

	public function handle_actions() {
		if ( empty( $_REQUEST['balepay_action'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'اجازه دسترسی ندارید.', 'balepay' ) );
		}

		$action = sanitize_key( $_REQUEST['balepay_action'] );

		switch ( $action ) {
			case 'verify_receipt':
				check_admin_referer( 'bp_verify_' . absint( $_REQUEST['receipt_id'] ?? 0 ) );
				$this->do_verify_receipt( true );
				break;
			case 'reject_receipt':
				check_admin_referer( 'bp_reject_' . absint( $_REQUEST['receipt_id'] ?? 0 ) );
				$this->do_verify_receipt( false );
				break;
			case 'save_card':
				check_admin_referer( 'bp_save_card' );
				$this->do_save_card();
				break;
			case 'delete_card':
				check_admin_referer( 'bp_delete_card_' . absint( $_REQUEST['card_id'] ?? 0 ) );
				BalePay_Cards::delete( absint( $_REQUEST['card_id'] ) );
				$this->redirect_with_notice( 'balepay-cards', __( 'کارت حذف شد.', 'balepay' ) );
				break;
			case 'bulk_verify':
				check_admin_referer( 'bp_bulk_verify' );
				$this->do_bulk_verify();
				break;
			case 'save_api':
				check_admin_referer( 'bp_save_api' );
				$this->do_save_api();
				break;
			case 'test_api':
				check_admin_referer( 'bp_test_api' );
				$this->do_test_api();
				break;
			case 'set_webhook':
				check_admin_referer( 'bp_set_webhook' );
				$this->do_set_webhook();
				break;
		}
	}

	/** آپلود مجدد رسید از سمت کاربر (صفحه view-order). */
	public function handle_frontend_reupload() {
		$tx_id = absint( $_GET['balepay_reupload'] ?? $_POST['balepay_tx_id'] ?? 0 );
		if ( ! $tx_id ) {
			wp_die( 'Invalid transaction.' );
		}

		$tx = BalePay_Transactions::get( $tx_id );
		if ( ! $tx || $tx->status !== 'pending' ) {
			wp_safe_redirect( home_url() ); exit;
		}

		$order = wc_get_order( $tx->order_id );
		if ( ! $order || get_current_user_id() !== (int) $order->get_customer_id() ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این سفارش را ندارید.', 'balepay' ) );
		}

		if ( empty( $_POST['balepay_reupload_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['balepay_reupload_nonce'] ), 'balepay_reupload_' . $tx_id ) ) {
			wp_die( esc_html__( 'اعتبارسنجی امنیتی ناموفق بود.', 'balepay' ) );
		}

		if ( empty( $_FILES['balepay_reupload_file']['tmp_name'] ) ) {
			wp_safe_redirect( $order->get_view_order_url() ); exit;
		}

		// C5 FIX: استفاده مستقیم از BalePay_Upload_Handler بدون Reflection.
		$att_id = BalePay_Upload_Handler::handle_receipt_upload( $_FILES['balepay_reupload_file'], $order );
		if ( is_wp_error( $att_id ) ) {
			set_transient( 'balepay_reupload_error_' . get_current_user_id(), $att_id->get_error_message(), 30 );
			wp_safe_redirect( $order->get_view_order_url() ); exit;
		}

		BalePay_Transactions::add_receipt( $tx_id, $att_id, get_current_user_id() );
		$order->add_order_note( __( '[بله‌پی] رسید جدید توسط مشتری بارگذاری شد.', 'balepay' ) );
		BalePay_Log::info( "Customer uploaded receipt for Tx #{$tx_id}" );

		wp_safe_redirect( $order->get_view_order_url() . '?balepay_msg=receipt_uploaded' );
		exit;
	}

	private function do_verify_receipt( $approved ) {
		$receipt_id = absint( $_REQUEST['receipt_id'] ?? 0 );
		$note       = isset( $_REQUEST['admin_note'] ) ? sanitize_textarea_field( wp_unslash( $_REQUEST['admin_note'] ) ) : '';

		$tx_id = BalePay_Transactions::verify_receipt( $receipt_id, $approved, get_current_user_id(), $note );
		if ( ! $tx_id ) {
			$this->redirect_with_notice( 'balepay-transactions', __( 'رسید یافت نشد.', 'balepay' ), true );
			return;
		}

		$tx    = BalePay_Transactions::get( $tx_id );
		$order = $tx ? wc_get_order( $tx->order_id ) : null;
		if ( $order ) {
			if ( $approved ) {
				$order->payment_complete( 'bp-' . $tx_id );
				$order->add_order_note( sprintf( __( '[بله‌پی] رسید تأیید شد توسط کاربر #%d. %s', 'balepay' ), get_current_user_id(), $note ) );
				BalePay_Notifier::send_email( 'receipt_verified', $order, array( 'note' => $note ) );
			} else {
				$order->update_status( 'failed', sprintf( __( '[بله‌پی] رسید رد شد توسط کاربر #%d. دلیل: %s', 'balepay' ), get_current_user_id(), $note ) );
				BalePay_Notifier::send_email( 'receipt_rejected', $order, array( 'note' => $note ) );
			}
		}

		BalePay_Log::info( sprintf( 'Receipt #%d %s for tx #%d', $receipt_id, $approved ? 'verified' : 'rejected', $tx_id ) );
		$this->redirect_with_notice( 'balepay-transactions', $approved ? __( 'رسید تأیید و سفارش تکمیل شد.', 'balepay' ) : __( 'رسید رد و سفارش ناموفق شد.', 'balepay' ) );
	}

	private function do_bulk_verify() {
		$ids = isset( $_REQUEST['receipt_ids'] ) ? array_map( 'absint', (array) $_REQUEST['receipt_ids'] ) : array();
		$count = 0;
		foreach ( $ids as $rid ) {
			if ( ! $rid ) continue;
			$tx_id = BalePay_Transactions::verify_receipt( $rid, true, get_current_user_id(), 'تأیید دسته‌جمعی' );
			if ( $tx_id ) {
				$tx = BalePay_Transactions::get( $tx_id );
				if ( $tx ) {
					$order = wc_get_order( $tx->order_id );
					if ( $order && ! $order->is_paid() ) {
						$order->payment_complete( 'bp-bulk-' . $tx_id );
						$order->add_order_note( sprintf( __( '[بله‌پی] رسید در تأیید دسته‌جمعی تأیید شد توسط کاربر #%d.', 'balepay' ), get_current_user_id() ) );
						BalePay_Notifier::send_email( 'receipt_verified', $order );
					}
				}
				$count++;
			}
		}
		$this->redirect_with_notice( 'balepay-transactions', sprintf( __( '%d رسید تأیید شد.', 'balepay' ), $count ) );
	}

	private function do_save_card() {
		$id   = absint( $_REQUEST['card_id'] ?? 0 );
		$args = array(
			'label'       => sanitize_text_field( wp_unslash( $_REQUEST['label'] ?? '' ) ),
			'bank'        => sanitize_text_field( wp_unslash( $_REQUEST['bank'] ?? '' ) ),
			'card_number' => preg_replace( '/[^0-9]/', '', wp_unslash( $_REQUEST['card_number'] ?? '' ) ),
			'sheba'       => strtoupper( preg_replace( '/[^0-9A-Za-z]/', '', wp_unslash( $_REQUEST['sheba'] ?? '' ) ) ),
			'holder'      => sanitize_text_field( wp_unslash( $_REQUEST['holder'] ?? '' ) ),
			'is_default'  => ! empty( $_REQUEST['is_default'] ),
			'sort_order'  => absint( $_REQUEST['sort_order'] ?? 0 ),
			'enabled'     => ! empty( $_REQUEST['enabled'] ),
		);

		$result = BalePay_Cards::save( $args, $id );
		if ( is_wp_error( $result ) ) {
			$this->redirect_with_notice( 'balepay-cards', $result->get_error_message(), true );
			return;
		}
		$this->redirect_with_notice( 'balepay-cards', __( 'کارت ذخیره شد.', 'balepay' ) );
	}

	private function do_save_api() {
		$raw_bot      = sanitize_text_field( wp_unslash( $_POST['bot_token'] ?? '' ) );
		$raw_provider = sanitize_text_field( wp_unslash( $_POST['provider_token'] ?? '' ) );
		$raw_secret   = sanitize_text_field( wp_unslash( $_POST['webhook_secret'] ?? '' ) );

		// اگر کاربر مقدار جدیدی وارد کرده باشد، رمزنگاری AES-256 می‌شود؛ در غیر اینصورت مقدار قبلی حفظ می‌شود.
		if ( ! empty( $raw_bot ) ) {
			update_option( 'balepay_bot_token', BalePay_Settings_Page::encrypt_sensitive_option( $raw_bot ) );
		}
		if ( ! empty( $raw_provider ) ) {
			update_option( 'balepay_provider_token', BalePay_Settings_Page::encrypt_sensitive_option( $raw_provider ) );
		}
		if ( ! empty( $raw_secret ) ) {
			update_option( 'balepay_webhook_secret', BalePay_Settings_Page::encrypt_sensitive_option( $raw_secret ) );
		}

		$this->redirect_with_notice( 'balepay-api', __( 'تنظیمات API بله با رمزنگاری ایمن ذخیره شد.', 'balepay' ) );
	}

	private function do_test_api() {
		$result = BalePay_Bale_Client::get_me();
		if ( is_wp_error( $result ) ) {
			$this->redirect_with_notice( 'balepay-api', __( 'خطا: ', 'balepay' ) . $result->get_error_message(), true );
			return;
		}
		$name = $result['username'] ?? 'unknown';
		if ( ! empty( $name ) && $name !== 'unknown' ) {
			update_option( 'balepay_bot_username', '@' . ltrim( $name, '@' ) );
		}
		$this->redirect_with_notice( 'balepay-api', sprintf( __( 'ربات متصل است: @%s (ذخیره شد)', 'balepay' ), $name ) );
	}

	private function do_set_webhook() {
		$secret = trim( (string) BalePay_Bale_Client::decrypt_sensitive( get_option( 'balepay_webhook_secret', '' ) ) );
		$url    = rest_url( 'balepay/v1/webhook' );
		$result = BalePay_Bale_Client::set_webhook( $url, $secret );
		if ( is_wp_error( $result ) ) {
			$this->redirect_with_notice( 'balepay-api', __( 'خطای ثبت وبهوک: ', 'balepay' ) . $result->get_error_message(), true );
			return;
		}
		$this->redirect_with_notice( 'balepay-api', __( 'وبهوک رسمی با موفقیت نزد سرور بله ثبت شد.', 'balepay' ) );
	}

	private function redirect_with_notice( $page_slug, $msg, $error = false ) {
		// M4 FIX: حذف rawurlencode؛ اتکا به escape در زمان چاپ.
		$url = add_query_arg(
			array(
				'page'             => $page_slug,
				'balepay_notice'   => $msg,
				'balepay_is_error' => $error ? '1' : '0',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/* ---------- Pages ---------- */

	private function print_notices() {
		if ( ! empty( $_GET['balepay_notice'] ) ) {
			$is_error = ! empty( $_GET['balepay_is_error'] );
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				esc_attr( $is_error ? 'error' : 'success' ),
				esc_html( sanitize_text_field( wp_unslash( $_GET['balepay_notice'] ) ) )
			);
		}
	}

	public function render_dashboard_page() {
		$this->guard_cap(); // S6 FIX.
		$stats = BalePay_Transactions::count_by_status();
		$pending_count = isset( $stats['pending']['count'] ) ? $stats['pending']['count'] : 0;
		$verified_total = isset( $stats['verified']['total'] ) ? $stats['verified']['total'] : 0;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'داشبورد بله‌پی', 'balepay' ); ?></h1>
			<?php $this->print_notices(); ?>
			<div class="bp-stats-grid">
				<div class="bp-stat-card ok">
					<h3><?php esc_html_e( 'مجموع دریافتی تأییدشده', 'balepay' ); ?></h3>
					<strong><?php echo esc_html( balepay_format_amount( $verified_total ) ); ?></strong>
					<small><?php esc_html_e( 'ریال', 'balepay' ); ?></small>
				</div>
				<div class="bp-stat-card warn">
					<h3><?php esc_html_e( 'در انتظار بررسی', 'balepay' ); ?></h3>
					<strong><?php echo esc_html( balepay_to_persian_digits( number_format_i18n( $pending_count ) ) ); ?></strong>
				</div>
				<div class="bp-stat-card">
					<h3><?php esc_html_e( 'کل تراکنش‌ها', 'balepay' ); ?></h3>
					<strong><?php
						$total = 0;
						foreach ( $stats as $s ) { $total += $s['count']; }
						echo esc_html( balepay_to_persian_digits( number_format_i18n( $total ) ) );
					?></strong>
				</div>
			</div>

			<h2><?php esc_html_e( 'آخرین تراکنش‌ها', 'balepay' ); ?></h2>
			<?php $this->render_transactions_table( 10 ); ?>

			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=balepay-transactions' ) ); ?>" class="button button-primary"><?php esc_html_e( 'مشاهده همه تراکنش‌ها', 'balepay' ); ?></a></p>
		</div>
		<?php
	}

	public function render_transactions_page() {
		$this->guard_cap(); // S6 FIX.
		$paged = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$per_page = 30;
		$status_filter = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';

		global $wpdb;
		$table = BalePay_Transactions::table_tx();

		$where  = '';
		$params = array();
		if ( $status_filter && in_array( $status_filter, array( 'pending', 'verified', 'rejected', 'expired' ), true ) ) {
			$where  = 'WHERE t.status = %s';
			$params[] = $status_filter;
		}

		$count_sql = "SELECT COUNT(*) FROM {$table} t {$where}";
		$total_rows = $params ? (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : (int) $wpdb->get_var( $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$offset = ( $paged - 1 ) * $per_page;

		$sql = "SELECT t.* FROM {$table} t {$where} ORDER BY t.id DESC LIMIT %d OFFSET %d";
		$params2 = array_merge( $params, array( $per_page, $offset ) );
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params2 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		?>
		<div class="wrap"><h1><?php esc_html_e( 'تراکنش‌های بله‌پی', 'balepay' ); ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:15px;">
			<input type="hidden" name="action" value="balepay_export_csv" />
			<?php wp_nonce_field( 'balepay_export_csv' ); ?>
			<button type="submit" class="button button-secondary"><?php esc_html_e( '📥 خروجی اکسل/CSV', 'balepay' ); ?></button>
		</form>
		</h1>
		<?php $this->print_notices(); ?>

		<ul class="subsubsub">
			<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=balepay-transactions' ) ); ?>" <?php echo ! $status_filter ? 'class="current"' : ''; ?>><?php esc_html_e( 'همه', 'balepay' ); ?></a> |</li>
			<li><a href="<?php echo esc_url( add_query_arg( array( 'page' => 'balepay-transactions', 'status' => 'pending' ), admin_url( 'admin.php' ) ) ); ?>" <?php echo $status_filter === 'pending' ? 'class="current"' : ''; ?>><?php esc_html_e( 'در انتظار', 'balepay' ); ?></a> |</li>
			<li><a href="<?php echo esc_url( add_query_arg( array( 'page' => 'balepay-transactions', 'status' => 'verified' ), admin_url( 'admin.php' ) ) ); ?>" <?php echo $status_filter === 'verified' ? 'class="current"' : ''; ?>><?php esc_html_e( 'تأییدشده', 'balepay' ); ?></a> |</li>
			<li><a href="<?php echo esc_url( add_query_arg( array( 'page' => 'balepay-transactions', 'status' => 'rejected' ), admin_url( 'admin.php' ) ) ); ?>" <?php echo $status_filter === 'rejected' ? 'class="current"' : ''; ?>><?php esc_html_e( 'ردشده', 'balepay' ); ?></a> |</li>
			<li><a href="<?php echo esc_url( add_query_arg( array( 'page' => 'balepay-transactions', 'status' => 'expired' ), admin_url( 'admin.php' ) ) ); ?>" <?php echo $status_filter === 'expired' ? 'class="current"' : ''; ?>><?php esc_html_e( 'منقضی', 'balepay' ); ?></a></li>
		</ul>

		<form method="post" id="bp-transactions-form">
		<?php if ( $status_filter === 'pending' && ! empty( $rows ) ) : ?>
		<div style="margin:10px 0;">
			<?php wp_nonce_field( 'bp_bulk_verify' ); ?>
			<input type="hidden" name="balepay_action" value="bulk_verify" />
			<button type="submit" class="button button-secondary"><?php esc_html_e( 'تأیید دسته‌جمعی رسیدهای انتخاب‌شده', 'balepay' ); ?></button>
		</div>
		<?php endif; ?>

		<?php $this->render_transactions_table( $rows, true ); ?>
		</form>

		<?php
		$total_pages = ceil( $total_rows / $per_page );
		if ( $total_pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo paginate_links( array(
				'base'    => add_query_arg( 'paged', '%#%' ),
				'format'  => '',
				'current' => $paged,
				'total'   => $total_pages,
			) );
			echo '</div></div>';
		}
		?>
		</div>
		<?php
	}

	private function render_transactions_table( $rows_or_limit, $show_forms = false ) {
		if ( is_int( $rows_or_limit ) ) {
			global $wpdb;
			$table = BalePay_Transactions::table_tx();
			$rows = $wpdb->get_results( "SELECT t.* FROM {$table} t ORDER BY t.id DESC LIMIT " . absint( $rows_or_limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$rows = $rows_or_limit;
		}
		?>
		<table class="widefat striped" style="clear:both;margin-top:10px;">
			<thead>
				<tr>
					<?php if ( $show_forms ) : ?><th style="width:30px;"><input type="checkbox" data-checkall="1" /></th><?php endif; ?>
					<th><?php esc_html_e( 'ID', 'balepay' ); ?></th>
					<th><?php esc_html_e( 'سفارش', 'balepay' ); ?></th>
					<th><?php esc_html_e( 'روش', 'balepay' ); ?></th>
					<th><?php esc_html_e( 'مبلغ', 'balepay' ); ?></th>
					<th><?php esc_html_e( 'کارت مقصد', 'balepay' ); ?></th>
					<th><?php esc_html_e( 'وضعیت', 'balepay' ); ?></th>
					<th><?php esc_html_e( 'تاریخ', 'balepay' ); ?></th>
					<th><?php esc_html_e( 'عملیات', 'balepay' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php if ( empty( $rows ) ) : ?>
				<tr><td colspan="<?php echo $show_forms ? 9 : 8; ?>"><?php esc_html_e( 'تراکنشی ثبت نشده است.', 'balepay' ); ?></td></tr>
			<?php else : foreach ( $rows as $r ) :
				$receipts = BalePay_Transactions::receipts_for( $r->id );
				$method_label = $r->method_id === 'balepay_c2c' ? __( 'کارت‌به‌کارت', 'balepay' ) : __( 'کیف پول', 'balepay' );
				$order_obj = wc_get_order( $r->order_id );
				$edit_url = $order_obj ? $order_obj->get_edit_order_url() : admin_url( 'admin.php?page=wc-orders&action=edit&order=' . $r->order_id );
				?>
				<tr>
					<?php if ( $show_forms ) : ?><td><input type="checkbox" class="bp-row-check" name="receipt_ids[]" value="<?php echo esc_attr( ! empty( $receipts ) ? $receipts[0]->id : 0 ); ?>" /></td><?php endif; ?>
					<td><?php echo esc_html( $r->id ); ?></td>
					<td><a href="<?php echo esc_url( $edit_url ); ?>">#<?php echo esc_html( $r->order_id ); ?></a></td>
					<td><?php echo esc_html( $method_label ); ?></td>
					<td><?php echo esc_html( balepay_format_amount( $r->amount ) ); ?></td>
					<td dir="ltr"><?php echo esc_html( $r->destination_card ? BalePay_Cards::mask_card( $r->destination_card ) : '—' ); ?></td>
					<td><span class="bp-status bp-<?php echo esc_attr( $r->status ); ?>"><?php echo esc_html( balepay_status_label_fa( $r->status ) ); ?></span></td>
					<td><?php echo esc_html( balepay_shamsi_datetime( $r->created_at ) ); ?></td>
					<td>
						<?php if ( ! empty( $receipts ) ) : ?>
							<a href="#bp-receipts-<?php echo esc_attr( $r->id ); ?>" class="button button-small toggle-receipts" data-target="bp-receipts-<?php echo esc_attr( $r->id ); ?>"><?php esc_html_e( 'رسیدها', 'balepay' ); ?> (<?php echo count( $receipts ); ?>)</a>
						<?php endif; ?>
						<?php if ( $r->status === 'pending' && ! empty( $receipts ) ) : ?>
							<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'balepay_action' => 'verify_receipt', 'receipt_id' => $receipts[0]->id ), admin_url( 'admin.php?page=balepay-transactions' ) ), 'bp_verify_' . $receipts[0]->id ) ); ?>" class="button button-primary button-small"><?php esc_html_e( 'تأیید', 'balepay' ); ?></a>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=balepay-transactions' ) ); ?>" style="display:inline-block;margin-right:4px;">
								<?php wp_nonce_field( 'bp_reject_' . $receipts[0]->id ); ?>
								<input type="hidden" name="balepay_action" value="reject_receipt" />
								<input type="hidden" name="receipt_id" value="<?php echo esc_attr( $receipts[0]->id ); ?>" />
								<input type="text" name="admin_note" size="12" placeholder="<?php esc_attr_e( 'دلیل رد...', 'balepay' ); ?>" />
								<button class="button button-small"><?php esc_html_e( 'رد', 'balepay' ); ?></button>
							</form>
						<?php elseif ( $r->status === 'pending' && empty( $receipts ) ) : ?>
							<em style="color:#999;"><?php esc_html_e( 'بدون رسید', 'balepay' ); ?></em>
						<?php endif; ?>
					</td>
				</tr>
				<?php if ( ! empty( $receipts ) ) : ?>
				<tr id="bp-receipts-<?php echo esc_attr( $r->id ); ?>" style="display:none;"><td colspan="<?php echo $show_forms ? 9 : 8; ?>">
					<div class="bp-receipt-gallery">
					<?php foreach ( $receipts as $rc ) : ?>
						<figure>
							<?php if ( ! empty( $rc->post_mime_type ) && strpos( $rc->post_mime_type, 'image/' ) === 0 ) : ?>
								<img src="<?php echo esc_url( wp_get_attachment_thumb_url( $rc->attachment_id ) ?: wp_get_attachment_url( $rc->attachment_id ) ); ?>" alt="receipt" loading="lazy" />
							<?php elseif ( ! empty( $rc->attachment_id ) ) : ?>
								<a href="<?php echo esc_url( wp_get_attachment_url( $rc->attachment_id ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'مشاهده فایل', 'balepay' ); ?></a>
							<?php endif; ?>
							<figcaption>
								<span class="bp-status bp-<?php echo esc_attr( $rc->status ); ?>"><?php echo esc_html( balepay_status_label_fa( $rc->status ) ); ?></span>
								— <?php echo esc_html( balepay_shamsi_datetime( $rc->created_at ) ); ?>
								<?php if ( ! empty( $rc->admin_note ) ) : ?><br/><small><?php echo esc_html( $rc->admin_note ); ?></small><?php endif; ?>
							</figcaption>
						</figure>
					<?php endforeach; ?>
					</div>
				</td></tr>
				<?php endif; ?>
			<?php endforeach; endif; ?>
			</tbody>
		</table>
		<script>
		document.addEventListener('DOMContentLoaded',function(){
			var ca=document.querySelector('[data-checkall]');
			if(ca){ca.addEventListener('change',function(){var c=this.checked;document.querySelectorAll('.bp-row-check').forEach(function(el){el.checked=c;});});}
			document.querySelectorAll('.toggle-receipts').forEach(function(a){a.addEventListener('click',function(e){e.preventDefault();var t=document.getElementById(this.dataset.target);if(t)t.style.display=t.style.display==='none'?'':'none';});});
		});
		</script>
		<?php
	}

	public function render_cards_page() {
		$this->guard_cap(); // S6 FIX.
		$editing_id = absint( $_GET['edit'] ?? 0 );
		$card       = $editing_id ? BalePay_Cards::get( $editing_id ) : null;
		?>
		<div class="wrap"><h1><?php esc_html_e( 'کارت‌های مقصد فروشگاه', 'balepay' ); ?></h1>
		<?php $this->print_notices(); ?>

		<table class="widefat striped">
			<thead><tr>
				<th><?php esc_html_e( 'برچسب', 'balepay' ); ?></th>
				<th><?php esc_html_e( 'بانک', 'balepay' ); ?></th>
				<th><?php esc_html_e( 'شماره کارت', 'balepay' ); ?></th>
				<th><?php esc_html_e( 'شبا', 'balepay' ); ?></th>
				<th><?php esc_html_e( 'دارنده', 'balepay' ); ?></th>
				<th><?php esc_html_e( 'پیش‌فرض', 'balepay' ); ?></th>
				<th><?php esc_html_e( 'فعال', 'balepay' ); ?></th>
				<th><?php esc_html_e( 'عملیات', 'balepay' ); ?></th>
			</tr></thead>
			<tbody>
			<?php $cards = BalePay_Cards::all(); if ( empty( $cards ) ) : ?>
				<tr><td colspan="8"><?php esc_html_e( 'هنوز کارتی اضافه نشده است.', 'balepay' ); ?></td></tr>
			<?php else : foreach ( $cards as $c ) : ?>
				<tr>
					<td><?php echo esc_html( $c->label ); ?></td>
					<td><?php echo esc_html( $c->bank ); ?></td>
					<td dir="ltr"><code><?php echo esc_html( $c->card_number ); ?></code></td>
					<td dir="ltr"><?php echo $c->sheba ? esc_html( 'IR' . $c->sheba ) : '—'; ?></td>
					<td><?php echo esc_html( $c->holder ); ?></td>
					<td><?php echo $c->is_default ? '✔' : ''; ?></td>
					<td><?php echo $c->enabled ? '✔' : '✘'; ?></td>
					<td>
						<a class="button button-small" href="<?php echo esc_url( add_query_arg( array( 'page' => 'balepay-cards', 'edit' => $c->id ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'ویرایش', 'balepay' ); ?></a>
						<form method="post" style="display:inline-block;">
							<?php wp_nonce_field( 'bp_delete_card_' . $c->id ); ?>
							<input type="hidden" name="balepay_action" value="delete_card" />
							<input type="hidden" name="card_id" value="<?php echo esc_attr( $c->id ); ?>" />
							<button class="button button-small" onclick="return confirm('<?php esc_attr_e( 'این کارت حذف شود؟', 'balepay' ); ?>');"><?php esc_html_e( 'حذف', 'balepay' ); ?></button>
						</form>
					</td>
				</tr>
			<?php endforeach; endif; ?>
			</tbody>
		</table>

		<h2><?php echo $card ? esc_html__( 'ویرایش کارت', 'balepay' ) : esc_html__( 'افزودن کارت جدید', 'balepay' ); ?></h2>
		<form method="post" class="bp-card-form">
			<?php wp_nonce_field( 'bp_save_card' ); ?>
			<input type="hidden" name="balepay_action" value="save_card" />
			<input type="hidden" name="card_id" value="<?php echo esc_attr( $card ? $card->id : 0 ); ?>" />
			<table class="form-table"><tbody>
				<tr><th><label for="label"><?php esc_html_e( 'برچسب', 'balepay' ); ?></label></th>
					<td><input type="text" name="label" id="label" value="<?php echo esc_attr( $card ? $card->label : '' ); ?>" /></td></tr>
				<tr><th><label for="bank"><?php esc_html_e( 'نام بانک', 'balepay' ); ?></label></th>
					<td><input type="text" name="bank" id="bank" value="<?php echo esc_attr( $card ? $card->bank : '' ); ?>" /></td></tr>
				<tr><th><label for="card_number"><?php esc_html_e( 'شماره کارت (۱۶ رقم)', 'balepay' ); ?></label></th>
					<td><input type="text" name="card_number" id="card_number" dir="ltr" inputmode="numeric" maxlength="19" value="<?php echo esc_attr( $card ? $card->card_number : '' ); ?>" required pattern="[0-9\s\-]{16,19}" /><small><?php esc_html_e( 'الگوریتم Luhn بررسی می‌شود.', 'balepay' ); ?></small></td></tr>
				<tr><th><label for="sheba"><?php esc_html_e( 'شماره شبا (اختیاری)', 'balepay' ); ?></label></th>
					<td><input type="text" name="sheba" id="sheba" dir="ltr" maxlength="26" value="<?php echo esc_attr( $card ? $card->sheba : '' ); ?>" placeholder="IR..." /><small><?php esc_html_e( 'اعتبارسنجی mod-97 انجام می‌شود.', 'balepay' ); ?></small></td></tr>
				<tr><th><label for="holder"><?php esc_html_e( 'نام صاحب حساب', 'balepay' ); ?></label></th>
					<td><input type="text" name="holder" id="holder" value="<?php echo esc_attr( $card ? $card->holder : '' ); ?>" /></td></tr>
				<tr><th><?php esc_html_e( 'تنظیمات', 'balepay' ); ?></th>
					<td>
						<label><input type="checkbox" name="is_default" value="1" <?php checked( $card ? $card->is_default : 0, 1 ); ?> /> <?php esc_html_e( 'کارت پیش‌فرض', 'balepay' ); ?></label><br/>
						<label><input type="checkbox" name="enabled" value="1" <?php checked( $card ? $card->enabled : 1, 1 ); ?> /> <?php esc_html_e( 'فعال', 'balepay' ); ?></label><br/>
						<label><?php esc_html_e( 'ترتیب نمایش:', 'balepay' ); ?> <input type="number" name="sort_order" min="0" value="<?php echo esc_attr( $card ? $card->sort_order : 0 ); ?>" /></label>
					</td></tr>
			</tbody></table>
			<?php submit_button( $card ? __( 'ذخیره تغییرات', 'balepay' ) : __( 'افزودن کارت', 'balepay' ) ); ?>
		</form>
		</div>
		<?php
	}

	public function render_api_settings_page() {
		$this->guard_cap(); // S6 FIX.
		$token         = get_option( 'balepay_bot_token', '' );
		$provider      = get_option( 'balepay_provider_token', '' );
		$webhook_sec   = get_option( 'balepay_webhook_secret', '' );
		$configured    = BalePay_Bale_Client::is_configured();
		$webhook_url   = rest_url( 'balepay/v1/webhook/bale' );
		?>
		<div class="wrap"><h1><?php esc_html_e( 'تنظیمات API ربات بله', 'balepay' ); ?></h1>
		<?php $this->print_notices(); ?>

		<?php if ( ! $configured ) : ?>
			<div class="notice notice-warning"><p><?php esc_html_e( 'برای فعال‌سازی پرداخت کیف پول بله، Bot Token و Provider Token را از @botfather دریافت و اینجا وارد کنید.', 'balepay' ); ?></p></div>
		<?php else : ?>
			<div class="notice notice-success"><p><?php esc_html_e( 'API بله کانفیگ شده است. می‌توانید تست اتصال و ثبت وبهوک را انجام دهید.', 'balepay' ); ?></p></div>
		<?php endif; ?>

		<form method="post">
			<?php wp_nonce_field( 'bp_save_api' ); ?>
			<input type="hidden" name="balepay_action" value="save_api" />
			<table class="form-table"><tbody>
				<tr><th><label for="bot_token"><?php esc_html_e( 'Bot Token', 'balepay' ); ?></label></th>
					<td><input type="text" name="bot_token" id="bot_token" dir="ltr" value="<?php echo esc_attr( $token ); ?>" class="regular-text" placeholder="123456789:ABCdef..." />
					<p class="description"><?php esc_html_e( 'از @botfather در پیام‌رسان بله دریافت کنید.', 'balepay' ); ?></p></td></tr>
				<tr><th><label for="provider_token"><?php esc_html_e( 'Provider Token', 'balepay' ); ?></label></th>
					<td><input type="text" name="provider_token" id="provider_token" dir="ltr" value="<?php echo esc_attr( $provider ); ?>" class="regular-text" />
					<p class="description"><?php esc_html_e( 'توکن کیف پول پرداخت که از همان ربات پدر دریافت می‌شود.', 'balepay' ); ?></p></td></tr>
				<tr><th><label for="webhook_secret"><?php esc_html_e( 'Webhook Secret', 'balepay' ); ?></label></th>
					<td><input type="text" name="webhook_secret" id="webhook_secret" dir="ltr" value="<?php echo esc_attr( $webhook_sec ); ?>" class="regular-text" />
					<p class="description"><?php esc_html_e( 'یک رشته تصادفی ۲۵۶ بیتی برای امضای HMAC وبهوک.', 'balepay' ); ?></p></td></tr>
			</tbody></table>
			<?php submit_button( __( 'ذخیره تنظیمات', 'balepay' ) ); ?>
		</form>

		<hr/>
		<h2><?php esc_html_e( 'ابزارهای تست', 'balepay' ); ?></h2>
		<p><?php esc_html_e( 'URL وبهوک فعلی:', 'balepay' ); ?> <code dir="ltr"><?php echo esc_html( $webhook_url ); ?></code></p>

		<form method="post" style="display:inline-block;margin-left:10px;">
			<?php wp_nonce_field( 'bp_test_api' ); ?>
			<input type="hidden" name="balepay_action" value="test_api" />
			<button class="button"><?php esc_html_e( 'تست اتصال ربات (getMe)', 'balepay' ); ?></button>
		</form>

		<form method="post" style="display:inline-block;">
			<?php wp_nonce_field( 'bp_set_webhook' ); ?>
			<input type="hidden" name="balepay_action" value="set_webhook" />
			<button class="button button-secondary"><?php esc_html_e( 'ثبت وبهوک پرداخت در بله', 'balepay' ); ?></button>
		</form>

		<p class="description" style="margin-top:14px;">
			<?php esc_html_e( 'پس از ثبت وبهوک، رویدادهای pre_checkout_query و successful_payment به آدرس بالا ارسال می‌شوند و وضعیت سفارش خودکار به‌روزرسانی می‌گردد.', 'balepay' ); ?>
		</p>
		</div>
		<?php
	}

	public function render_logs_page() {
		$this->guard_cap(); // S6 FIX.
		$lines = BalePay_Log::read( 500 );
		?>
		<div class="wrap"><h1><?php esc_html_e( 'لاگ سیستم', 'balepay' ); ?></h1>
		<?php $this->print_notices(); ?>
		<pre class="bp-log-viewer" dir="ltr"><?php echo esc_html( implode( "\n", $lines ) ); ?></pre>
		</div>
		<?php
	}
}