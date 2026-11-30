<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * C5 FIX: کلاس مشترک آپلود رسید — حذف Reflection.
 * هم گیت‌وی و هم admin از این کلاس استفاده می‌کنند.
 */
class BalePay_Upload_Handler {

	const MAX_SIZE = 2097152; // 2MB
	const ALLOWED_MIMES = array(
		'image/jpeg'        => 'jpg|jpeg',
		'image/png'         => 'png',
		'image/webp'        => 'webp',
		'application/pdf'   => 'pdf',
	);

	/**
	 * پردازش و ذخیره فایل رسید.
	 * @param array $file $_FILES entry
	 * @param WC_Order $order
	 * @return int|WP_Error attachment ID or error
	 */
	public static function handle_receipt_upload( $file, WC_Order $order ) {
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}

		if ( empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'bp_no_file', __( 'فایلی ارسال نشده است.', 'balepay' ) );
		}

		if ( isset( $file['size'] ) && $file['size'] > self::MAX_SIZE ) {
			return new WP_Error( 'bp_too_big', __( 'حجم فایل رسید بیش از ۲ مگابایت است.', 'balepay' ) );
		}

		// بررسی MIME واقعی.
		$finfo     = finfo_open( FILEINFO_MIME_TYPE );
		$real_mime = finfo_file( $finfo, $file['tmp_name'] );
		finfo_close( $finfo );

		if ( ! isset( self::ALLOWED_MIMES[ $real_mime ] ) ) {
			return new WP_Error( 'bp_bad_mime', __( 'نوع محتوای فایل مجاز نیست (JPEG، PNG، WebP یا PDF).', 'balepay' ) );
		}

		$overrides = array(
			'test_form' => false,
			'mimes'     => self::ALLOWED_MIMES,
		);

		$moved = wp_handle_upload( $file, $overrides );
		if ( isset( $moved['error'] ) ) {
			return new WP_Error( 'bp_upload_err', $moved['error'] );
		}

		$filename = basename( $moved['file'] );
		$type     = wp_check_filetype( $filename, self::ALLOWED_MIMES );
		if ( ! $type['ext'] ) {
			@unlink( $moved['file'] );
			return new WP_Error( 'bp_bad_type', __( 'نوع فایل مجاز نیست.', 'balepay' ) );
		}

		$attachment = array(
			'post_mime_type' => $type['type'],
			'post_title'     => sprintf( 'BalePay Receipt #%d', $order->get_id() ),
			'post_content'   => '',
			'post_status'    => 'private',
			'post_author'    => get_current_user_id() ?: 1,
		);

		$att_id = wp_insert_attachment( $attachment, $moved['file'], 0 );
		if ( ! $att_id || is_wp_error( $att_id ) ) {
			@unlink( $moved['file'] );
			return new WP_Error( 'bp_att_fail', __( 'ذخیره پیوست شکست خورد.', 'balepay' ) );
		}

		wp_update_attachment_metadata( $att_id, wp_generate_attachment_metadata( $att_id, $moved['file'] ) );
		update_post_meta( $att_id, '_balepay_order_id', $order->get_id() );

		return (int) $att_id;
	}
}