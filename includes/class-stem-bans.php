<?php
/**
 * Reads the "Ban Bookly Customers" plugin (ban-customer-simyatech) so banned
 * customers never receive the newsletter.
 *
 * That plugin stores its rules in two tables with the same shape:
 *   {prefix}simyatech_ban_customers      type 1 = phone, type 0 = email, value
 *   {prefix}simyatech_exclude_customers  same columns ("Excluded Customers")
 *
 * We only read those tables; the plugin itself is never modified.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class STEM_Bans {

	const MIN_PHONE_DIGITS = 7;

	public static function ban_table() {
		global $wpdb;
		return $wpdb->prefix . 'simyatech_ban_customers';
	}

	public static function exclude_table() {
		global $wpdb;
		return $wpdb->prefix . 'simyatech_exclude_customers';
	}

	private static function table_exists( $table ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}

	public static function available() {
		return self::table_exists( self::ban_table() );
	}

	/**
	 * Digits only, Persian and Arabic digits converted, leading zeros removed.
	 */
	public static function normalize_phone( $phone ) {
		$phone = strtr(
			(string) $phone,
			array(
				'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
				'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
			)
		);
		return ltrim( preg_replace( '/\D+/', '', $phone ), '0' );
	}

	/**
	 * The email without its last dot-part, as the ban plugin compares emails on
	 * the booking form ("name@gmail.com" and "name@gmail.co" are the same person there).
	 */
	private static function email_stem( $email ) {
		$pos = strrpos( $email, '.' );
		return false === $pos ? $email : substr( $email, 0, $pos );
	}

	/**
	 * Load the rules once per call site.
	 *
	 * @return array { emails: set, stems: set, phones: set, email_rules: int, phone_rules: int, available: bool }
	 */
	public static function rules() {
		global $wpdb;

		$rules = array(
			'available'   => self::available(),
			'emails'      => array(),
			'stems'       => array(),
			'phones'      => array(),
			'email_rules' => 0,
			'phone_rules' => 0,
		);

		$tables = array();
		if ( $rules['available'] ) {
			$tables[] = self::ban_table();
		}
		if ( STEM_Settings::get( 'ban_include_excluded' ) && self::table_exists( self::exclude_table() ) ) {
			$tables[] = self::exclude_table();
		}

		foreach ( $tables as $table ) {
			$rows = $wpdb->get_results( "SELECT type, value FROM {$table}" );
			foreach ( (array) $rows as $row ) {
				$value = trim( (string) $row->value );
				if ( '' === $value ) {
					continue;
				}

				// Trust the content over the type flag: anything with an @ is an email.
				if ( false !== strpos( $value, '@' ) || 1 !== (int) $row->type ) {
					$email                             = strtolower( $value );
					$rules['emails'][ $email ]         = true;
					$rules['stems'][ self::email_stem( $email ) ] = true;
					$rules['email_rules']++;
					continue;
				}

				$digits = self::normalize_phone( $value );
				if ( strlen( $digits ) < self::MIN_PHONE_DIGITS ) {
					continue; // Too short to match safely.
				}
				$rules['phones'][ $digits ] = true;
				// A rule saved with a country code must also match a number stored without one.
				if ( strlen( $digits ) > 10 ) {
					$rules['phones'][ substr( $digits, -10 ) ] = true;
				}
				$rules['phone_rules']++;
			}
		}

		return $rules;
	}

	/**
	 * @return string Why this customer is banned ('' when not banned).
	 */
	public static function match( $email, $phone, array $rules ) {
		$email = strtolower( trim( (string) $email ) );
		if ( '' !== $email ) {
			if ( isset( $rules['emails'][ $email ] ) ) {
				return 'banned email';
			}
			if ( isset( $rules['stems'][ self::email_stem( $email ) ] ) ) {
				return 'banned email (same address, different ending)';
			}
		}

		if ( $rules['phones'] ) {
			$digits = self::normalize_phone( $phone );
			$length = strlen( $digits );
			if ( $length >= self::MIN_PHONE_DIGITS ) {
				// Compare the whole number, then its endings, so +989121234567 matches a rule saved as 09121234567.
				for ( $take = $length; $take >= min( $length, 8 ); $take-- ) {
					if ( isset( $rules['phones'][ substr( $digits, -$take ) ] ) ) {
						return 'banned phone ' . $phone;
					}
				}
			}
		}

		return '';
	}
}
