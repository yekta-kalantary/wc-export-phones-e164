<?php
/**
 * Plugin Name: Woo Export Phones (E.164) from wc_order_addresses
 * Description: Export billing first name, last name, phone from wc_order_addresses as CSV and normalize phones to E.164 (Iran +98 by default).
 * Version: 1.0.0
 * Author: Your Team
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class WC_Export_Phones_E164 {
	const CAPABILITY = 'manage_woocommerce';
	const NONCE_ACTION = 'wc_export_phones_e164';

	public static function init(): void {
		add_action( 'admin_menu', [ __CLASS__, 'menu' ] );
		add_action( 'admin_post_wc_export_phones_e164', [ __CLASS__, 'handle_export' ] );
	}

	public static function menu(): void {
		add_submenu_page(
			'woocommerce',
			'Export Phones (E.164)',
			'Export Phones (E.164)',
			self::CAPABILITY,
			'wc-export-phones-e164',
			[ __CLASS__, 'page' ]
		);
	}

	public static function page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( 'Access denied.' );
		}

		$hpos_table_exists = self::hpos_table_exists();
		?>
		<div class="wrap">
			<h1>Export Phones (E.164)</h1>

			<?php if ( ! $hpos_table_exists ) : ?>
				<div class="notice notice-error">
					<p>
						جدول <code><?php echo esc_html( self::table_name() ); ?></code> پیدا نشد.
						احتمالاً HPOS فعال نیست یا هنوز مهاجرت انجام نشده است.
					</p>
				</div>
			<?php else : ?>
				<p>خروجی CSV شامل: نام، نام خانوادگی، شماره موبایل (E.164)</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wc_export_phones_e164">
					<?php wp_nonce_field( self::NONCE_ACTION, '_wpnonce' ); ?>

					<p>
						<label>
							<input type="checkbox" name="unique_by_phone" value="1" checked>
							فقط شماره‌های یکتا (بر اساس شماره E.164)
						</label>
					</p>

					<p>
						<button class="button button-primary">دانلود CSV</button>
					</p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function handle_export(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( 'Access denied.' );
		}
		check_admin_referer( self::NONCE_ACTION );

		if ( ! self::hpos_table_exists() ) {
			wp_die( 'HPOS table wc_order_addresses not found.' );
		}

		global $wpdb;
		$table = self::table_name();

		// Latest orders first so "unique" keeps newest name for the same phone.
		$rows = $wpdb->get_results(
			"SELECT order_id, first_name, last_name, phone
			 FROM {$table}
			 WHERE address_type = 'billing'
			   AND phone IS NOT NULL
			   AND phone <> ''
			 ORDER BY order_id DESC",
			ARRAY_A
		);

		$unique = isset( $_POST['unique_by_phone'] ) && $_POST['unique_by_phone'] === '1';

		$out = [];
		$seen = [];

		foreach ( $rows as $r ) {
			$first = (string) ( $r['first_name'] ?? '' );
			$last  = (string) ( $r['last_name'] ?? '' );
			$raw   = (string) ( $r['phone'] ?? '' );

			$e164 = self::to_e164_iran( $raw );
			if ( $e164 === '' ) {
				continue;
			}

			if ( $unique ) {
				if ( isset( $seen[ $e164 ] ) ) {
					continue;
				}
				$seen[ $e164 ] = true;
			}

			$out[] = [
				'first_name' => $first,
				'last_name'  => $last,
				'phone_e164' => $e164,
			];
		}

		self::send_csv( $out );
		exit;
	}

	private static function send_csv( array $rows ): void {
		$filename = 'wc-phones-e164-' . gmdate('Y-m-d') . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		$fh = fopen( 'php://output', 'w' );

		// UTF-8 BOM for Excel
		fwrite( $fh, "\xEF\xBB\xBF" );

		fputcsv( $fh, [ 'first_name', 'last_name', 'phone_e164' ] );

		foreach ( $rows as $row ) {
			fputcsv( $fh, [ $row['first_name'], $row['last_name'], $row['phone_e164'] ] );
		}

		fclose( $fh );
	}

	private static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'wc_order_addresses';
	}

	private static function hpos_table_exists(): bool {
		global $wpdb;
		$table = self::table_name();
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) );
		return ( $found === $table );
	}

	/**
	 * Normalize Iranian mobile numbers to E.164 (+98...)
	 */
	private static function to_e164_iran( string $phone ): string {
		$phone = trim( $phone );
		if ( $phone === '' ) return '';

		// Convert Persian/Arabic digits to English digits.
		$map = [
			'۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
			'٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
		];
		$phone = strtr( $phone, $map );

		// Keep +, digits; remove other chars.
		$phone = preg_replace( '/[^\d\+]/', '', $phone );
		if ( $phone === '' ) return '';

		// 00.. => +..
		if ( str_starts_with( $phone, '00' ) ) {
			$phone = '+' . substr( $phone, 2 );
		}

		// If starts with 98... (without +) convert to +98...
		if ( preg_match( '/^98\d+$/', $phone ) ) {
			$phone = '+' . $phone;
		}

		// Now handle Iran mobile patterns
		if ( str_starts_with( $phone, '+98' ) ) {
			$rest = substr( $phone, 3 );
			$rest = preg_replace( '/\D/', '', $rest );

			// common: +989xxxxxxxxx (10 digits after 98, starting with 9)
			if ( preg_match( '/^9\d{9}$/', $rest ) ) {
				return '+98' . $rest;
			}
			// sometimes with leading 0 after +98: +9809xxxxxxxxx
			if ( preg_match( '/^0?9\d{9}$/', $rest ) ) {
				$rest = ltrim( $rest, '0' );
				return '+98' . $rest;
			}
			// If it's not a mobile, you can decide to return as-is; here we reject.
			return '';
		}

		// Local mobile: 09xxxxxxxxx
		if ( preg_match( '/^09\d{9}$/', $phone ) ) {
			return '+98' . substr( $phone, 1 );
		}

		// Local mobile: 9xxxxxxxxx
		if ( preg_match( '/^9\d{9}$/', $phone ) ) {
			return '+98' . $phone;
		}

		return '';
	}
}

WC_Export_Phones_E164::init();
