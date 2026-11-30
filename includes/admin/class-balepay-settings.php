<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * صفحه تنظیمات بله‌پی — توکن‌های ربات، provider_token، وبهوک secret،
 * Safir OTP credentials، و تست اتصال.
 */
class BalePay_Settings_Page {

	private static $registered = false;

	public function __construct() {
		if ( ! self::$registered ) {
			add_action( 'admin_init', array( $this, 'register_settings' ) );
			self::$registered = true;
		}
	}

	public function register_settings() {
		register_setting( 'balepay_api_group', 'balepay_bot_token', array(
			'type'              => 'string',
			'sanitize_callback' => array( __CLASS__, 'encrypt_sensitive_option' ),
		) );
		register_setting( 'balepay_api_group', 'balepay_provider_token', array(
			'type'              => 'string',
			'sanitize_callback' => array( __CLASS__, 'encrypt_sensitive_option' ),
		) );
		register_setting( 'balepay_api_group', 'balepay_webhook_secret', array(
			'type'              => 'string',
			'sanitize_callback' => array( __CLASS__, 'encrypt_sensitive_option' ),
		) );
		register_setting( 'balepay_api_group', 'balepay_use_webhook', array(
			'type'              => 'string',
			'sanitize_callback' => array( $this, 'sanitize_checkbox' ),
			'default'           => 'no',
		) );
		register_setting( 'balepay_api_group', 'balepay_bot_username', array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
		) );
		register_setting( 'balepay_api_group', 'balepay_admin_bale_chat_id', array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
		) );
		register_setting( 'balepay_api_group', 'balepay_safir_client_id', array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
		) );
		register_setting( 'balepay_api_group', 'balepay_safir_client_secret', array(
			'type'              => 'string',
			'sanitize_callback' => array( __CLASS__, 'encrypt_sensitive_option' ),
		) );
		register_setting( 'balepay_api_group', 'balepay_payment_timeout_minutes', array(
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
			'default'           => 60,
		) );

		// Section: API Bale.
		add_settings_section( 'balepay_bale_api', __( 'API ربات بله', 'balepay' ), array( $this, 'render_bale_section_desc' ), 'balepay-settings' );

		add_settings_field( 'balepay_bot_token', __( 'Bot Token', 'balepay' ), array( $this, 'field_bot_token' ), 'balepay-settings', 'balepay_bale_api' );
		add_settings_field( 'balepay_provider_token', __( 'Provider Token (کیف پول)', 'balepay' ), array( $this, 'field_provider_token' ), 'balepay-settings', 'balepay_bale_api' );
		add_settings_field( 'balepay_webhook_secret', __( 'Webhook Secret Token', 'balepay' ), array( $this, 'field_webhook_secret' ), 'balepay-settings', 'balepay_bale_api' );
		add_settings_field( 'balepay_use_webhook', __( 'استفاده از Webhook', 'balepay' ), array( $this, 'field_use_webhook' ), 'balepay-settings', 'balepay_bale_api' );
		add_settings_field( 'balepay_bot_username', __( 'نام کاربری ربات بله (بدون @)', 'balepay' ), array( $this, 'field_bot_username' ), 'balepay-settings', 'balepay_bale_api' );
		add_settings_field( 'balepay_admin_bale_chat_id', __( 'شناسه چت یا کانال مدیر در بله', 'balepay' ), array( $this, 'field_admin_bale_chat' ), 'balepay-settings', 'balepay_bale_api' );

		// Section: Safir OTP.
		add_settings_section( 'balepay_safir', __( 'سامانه Safir (احراز خودکار)', 'balepay' ), array( $this, 'render_safir_section_desc' ), 'balepay-settings' );

		add_settings_field( 'balepay_safir_client_id', __( 'Safir Client ID', 'balepay' ), array( $this, 'field_safir_client_id' ), 'balepay-settings', 'balepay_safir' );
		add_settings_field( 'balepay_safir_client_secret', __( 'Safir Client Secret', 'balepay' ), array( $this, 'field_safir_client_secret' ), 'balepay-settings', 'balepay_safir' );

		// Section: General.
		add_settings_section( 'balepay_general', __( 'عمومی', 'balepay' ), null, 'balepay-settings' );
		add_settings_field( 'balepay_payment_timeout_minutes', __( 'مهلت پرداخت (دقیقه)', 'balepay' ), array( $this, 'field_timeout' ), 'balepay-settings', 'balepay_general' );
	}

	public function render_bale_section_desc() {
		echo '<p>' . esc_html__( 'توکن‌ها را از @botfather در پیام‌رسان بله دریافت کنید. Bot Token برای ارسال فاکتور و پیام ضروری است؛ Provider Token فقط برای پرداخت از کیف پول لازم است.', 'balepay' ) . '</p>';
		echo '<p><strong>' . esc_html__( 'مسیر وبهوک:', 'balepay' ) . '</strong> <code dir="ltr">' . esc_url( rest_url( 'balepay/v1/webhook' ) ) . '</code></p>';
	}

	public function render_safir_section_desc() {
		echo '<p>' . esc_html__( 'برای احراز خودکار تراکنش کارت‌به‌کارت از طریق SMS بانک، به credentials سامانه Safir نیاز دارید. این بخش اختیاری است؛ بدون آن فرآیند دستی (آپلود رسید + تأیید مدیر) انجام می‌شود.', 'balepay' ) . '</p>';
	}

	public function field_bot_token() {
		printf(
			'<input type="password" name="balepay_bot_token" value="%s" class="regular-text" dir="ltr" autocomplete="new-password" readonly onfocus="this.removeAttribute(\'readonly\')" />',
			esc_attr( $this->reveal_token( 'balepay_bot_token' ) ) // S-DEC FIX: رمزگشایی برای نمایش.
		);
		echo '<p class="description">' . esc_html__( 'فرمت: 123456789:ABCdefGHIjklMNOpqrsTUVwxyz — این مقدار رمزنگاری ذخیره می‌شود.', 'balepay' ) . '</p>';
		$this->test_button( 'getMe', __( 'تست اعتبار توکن', 'balepay' ) );
	}

	public function field_provider_token() {
		printf(
			'<input type="password" name="balepay_provider_token" value="%s" class="regular-text" dir="ltr" autocomplete="new-password" readonly onfocus="this.removeAttribute(\'readonly\')" />',
			esc_attr( $this->reveal_token( 'balepay_provider_token' ) ) // S-DEC FIX.
		);
		echo '<p class="description">' . esc_html__( 'از همان @botfather → Payments → Wallet دریافت می‌شود.', 'balepay' ) . '</p>';
	}

	public function field_webhook_secret() {
		printf(
			'<input type="password" name="balepay_webhook_secret" value="%s" class="regular-text" dir="ltr" autocomplete="new-password" readonly onfocus="this.removeAttribute(\'readonly\')" id="bp_wh_sec" />',
			esc_attr( $this->reveal_token( 'balepay_webhook_secret' ) ) // S-DEC FIX.
		);
		echo '<p class="description">' . esc_html__( 'یک رشته تصادفی حداقل ۳۲ کاراکتر. با setWebhook به بله ثبت می‌شود و در هدر X-Bale-Secret-Token بررسی می‌گردد.', 'balepay' ) . '</p>';
		echo '<button type="button" class="button" onclick="document.getElementById(\'bp_wh_sec\').removeAttribute(\'readonly\');document.getElementById(\'bp_wh_sec\').value = crypto.getRandomValues(new Uint8Array(32)).reduce((s,b)=>s+b.toString(16).padStart(2,\'0\'),\'\');">' . esc_html__( 'تولید تصادفی', 'balepay' ) . '</button>';
	}

	public function field_use_webhook() {
		$val = get_option( 'balepay_use_webhook', 'no' );
		printf(
			'<label><input type="checkbox" name="balepay_use_webhook" value="yes" %s /> %s</label>',
			checked( $val, 'yes', false ),
			esc_html__( 'فعال (نیازمند HTTPS معتبر). اگر غیرفعال باشد، Long-Polling جایگزین استفاده می‌شود.', 'balepay' )
		);
		echo '<p class="description">' . esc_html__( 'بله فقط پورت‌های ۴۴۳ و ۸۸ را پشتیبانی می‌کند.', 'balepay' ) . '</p>';
	}

	public function field_bot_username() {
		printf(
			'<input type="text" name="balepay_bot_username" value="%s" class="regular-text" dir="ltr" placeholder="my_shop_bot" />',
			esc_attr( ltrim( (string) get_option( 'balepay_bot_username', '' ), '@' ) )
		);
		echo '<p class="description">' . esc_html__( 'نام کاربری ربات بله بدون @ جهت ساخت لینک شروع خودکار (Deep-link) برای ارسال فیش در صفحه سفارش.', 'balepay' ) . '</p>';
	}

	public function field_admin_bale_chat() {
		printf(
			'<input type="text" name="balepay_admin_bale_chat_id" value="%s" class="regular-text" dir="ltr" placeholder="مثلاً: 123456789 یا @channel" />',
			esc_attr( get_option( 'balepay_admin_bale_chat_id', '' ) )
		);
		echo '<p class="description">' . esc_html__( 'شناسه چت یا کانال برای ارسال فوری فیش‌ها و دکمه‌های شیشه‌ای تأیید/رد سفارش از داخل بله.', 'balepay' ) . '</p>';
	}

	public function field_safir_client_id() {
		printf(
			'<input type="text" name="balepay_safir_client_id" value="%s" class="regular-text" dir="ltr" />',
			esc_attr( get_option( 'balepay_safir_client_id', '' ) )
		);
	}

	public function field_safir_client_secret() {
		printf(
			'<input type="password" name="balepay_safir_client_secret" value="%s" class="regular-text" dir="ltr" autocomplete="new-password" />',
			esc_attr( get_option( 'balepay_safir_client_secret', '' ) )
		);
		echo '<p class="description">' . esc_html__( 'این مقدار رمزنگاری‌شده ذخیره می‌شود.', 'balepay' ) . '</p>';
	}

	public function field_timeout() {
		printf(
			'<input type="number" name="balepay_payment_timeout_minutes" value="%d" min="5" max="1440" step="5" />',
			(int) get_option( 'balepay_payment_timeout_minutes', 60 )
		);
		echo ' ' . esc_html__( 'دقیقه', 'balepay' );
	}

	private function sanitize_checkbox( $val ) {
		return in_array( $val, array( 'yes', 'no' ), true ) ? $val : 'no';
	}

	/** S-SEC FIX: رمزنگاری توکن‌های حساس هنگام ذخیره (AES-256-GCM از طریق Bale Client). */
	public static function encrypt_sensitive_option( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		// اگر ورودی خود به نظر می‌رسد از قبل base64 رمزنگاری‌شده است یا بدون تغییر مانده، دوباره رمز نکن
		$dec = BalePay_Bale_Client::decrypt_sensitive( $value );
		if ( $dec !== $value && ! empty( $dec ) ) {
			// قبلاً به شکل معتبر رمز شده است
			return $value;
		}
		return BalePay_Bale_Client::encrypt_sensitive( $value );
	}

	/** S-DEC FIX: رمزگشایی هنگام خواندن برای نمایش در فرم تنظیمات. */
	private function reveal_token( $option_name ) {
		$stored = get_option( $option_name, '' );
		if ( '' === $stored ) {
			return '';
		}
		$decrypted = BalePay_Bale_Client::decrypt_sensitive( $stored );
		// اگر مقدار هنوز plain است (سازگاری با نسخه‌های قبل)، همان را برگردان.
		return is_string( $decrypted ) ? $decrypted : $stored;
	}

	private function test_button( $method, $label ) {
		printf(
			'<button type="button" class="button button-secondary balepay-test-btn" data-method="%s">%s</button> <span class="balepay-test-result"></span>',
			esc_attr( $method ),
			esc_html( $label )
		);
	}
}
new BalePay_Settings_Page();