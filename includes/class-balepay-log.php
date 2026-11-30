<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** لاگ ساده روی فایل داخل uploads با محافظت دسترسی و محدودیت اندازه. */
class BalePay_Log {

	const MAX_BYTES = 512000; // ~500KB

	/**
	 * پسوند .php و گارد زیر باعث می‌شود درخواست مستقیم مرورگر روی هر وب‌سروری
	 * (nginx هم که .htaccess را نمی‌خواند) فایل را اجرا کند و خروجی خالی بدهد،
	 * نه متن لاگ. .htaccess/web.config فقط برای Apache/IIS هستند.
	 */
	const FILE_NAME = 'balepay.log.php';
	const GUARD     = "<?php __halt_compiler();\n";

	public static function dir() {
		$uploads = wp_upload_dir();
		$dir     = trailingslashit( $uploads['basedir'] ) . 'balepay-logs';
		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
			self::protect_directory( $dir );
		}
		self::migrate_plain_log( $dir );
		return $dir;
	}

	public static function path() {
		return self::dir() . '/' . self::FILE_NAME;
	}

	/** انتقال لاگ قدیمی balepay.log (بدون گارد) به فایل امن جدید. */
	private static function migrate_plain_log( $dir ) {
		$old = $dir . '/balepay.log';
		$new = $dir . '/' . self::FILE_NAME;
		if ( ! file_exists( $old ) || file_exists( $new ) ) {
			return;
		}
		$body = file_get_contents( $old ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false !== $body ) {
			file_put_contents( $new, self::GUARD . $body, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@unlink( $old );
		}
	}

	/** H2 FIX: محافظت از دایرکتوری لاگ در برابر دسترسی وب (Apache/IIS). */
	private static function protect_directory( $dir ) {
		// .htaccess برای Apache.
		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "Deny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		// index.php خالی برای جلوگیری از فهرست شدن.
		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		// web.config برای IIS.
		$webconfig = $dir . '/web.config';
		if ( ! file_exists( $webconfig ) ) {
			file_put_contents( $webconfig, '<?xml version="1.0" encoding="UTF-8"?><configuration><system.webServer><security><requestFiltering><hiddenSegments><add segment="balepay-logs" /></hiddenSegments></requestFiltering></security></system.webServer></configuration>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	public static function write( $level, $message ) {
		$log_level = get_option( 'balepay_log_level', 'info' );
		$levels    = array( 'debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3 );
		if ( isset( $levels[ $log_level ] ) && isset( $levels[ $level ] ) && $levels[ $level ] < $levels[ $log_level ] ) {
			return; // رد کردن پیام‌های زیر سطح تنظیم‌شده.
		}

		$line = sprintf( "[%s] [%s] %s\n", gmdate( 'Y-m-d H:i:s' ), strtoupper( $level ), $message );
		$path = self::path();
		if ( ! file_exists( $path ) ) {
			file_put_contents( $path, self::GUARD, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		file_put_contents( $path, $line, FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		self::rotate_if_needed( $path );
	}

	public static function debug( $msg )   { self::write( 'debug', $msg ); }
	public static function info( $msg )    { self::write( 'info', $msg ); }
	public static function warning( $msg ) { self::write( 'warning', $msg ); }
	public static function error( $msg )   { self::write( 'error', $msg ); }

	public static function read( $limit_lines = 200 ) {
		$path = self::path();
		if ( ! file_exists( $path ) ) {
			return array();
		}
		$content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content ) {
			return array();
		}
		if ( 0 === strpos( $content, self::GUARD ) ) {
			$content = substr( $content, strlen( self::GUARD ) );
		}
		$lines = array_filter( explode( "\n", trim( $content ) ) );
		return array_slice( $lines, -$limit_lines );
	}

	private static function rotate_if_needed( $path ) {
		if ( file_exists( $path ) && filesize( $path ) > self::MAX_BYTES ) {
			// پسوند .php حفظ می‌شود تا آرشیو چرخیده‌شده هم از وب قابل خواندن نباشد.
			rename( $path, $path . '.' . time() . '.php' );
			$dir = dirname( $path );
			$old = glob( $dir . '/' . self::FILE_NAME . '.*.php' );
			if ( $old ) {
				rsort( $old );
				foreach ( array_slice( $old, 5 ) as $f ) {
					@unlink( $f );
				}
			}
		}
	}
}
