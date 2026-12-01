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
 * Every row is kept as a rule and reported, including rows that match nobody.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class STEM_Bans {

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
	 * Load every rule.
	 *
	 * The ban plugin sets "type" with is_numeric(), so a phone typed with spaces,
	 * dashes or brackets is saved as an email. The value decides here instead:
	 * anything with an @ is an email, anything else with digits is a phone.
	 *
	 * @return array {
	 *     available: bool,
	 *     list: array[] each { source, kind (email|phone|unknown), value },
	 *     emails / stems / phones: lookup => rule indexes,
	 *     email_rules / phone_rules / unknown_rules: int
	 * }
	 */
	public static function rules() {
		global $wpdb;

		$rules = array(
			'available'     => self::available(),
			'list'          => array(),
			'emails'        => array(),
			'stems'         => array(),
			'phones'        => array(),
			'email_rules'   => 0,
			'phone_rules'   => 0,
			'unknown_rules' => 0,
		);

		$tables = array();
		if ( $rules['available'] ) {
			$tables['Banned'] = self::ban_table();
		}
		if ( STEM_Settings::get( 'ban_include_excluded' ) && self::table_exists( self::exclude_table() ) ) {
			$tables['Excluded'] = self::exclude_table();
		}

		foreach ( $tables as $source => $table ) {
			$rows = $wpdb->get_results( "SELECT type, value FROM {$table} ORDER BY id ASC" );
			foreach ( (array) $rows as $row ) {
				$value = trim( (string) $row->value );
				$index = count( $rules['list'] );
				$kind  = 'unknown';

				if ( false !== strpos( $value, '@' ) ) {
					$kind                                         = 'email';
					$email                                        = strtolower( $value );
					$rules['emails'][ $email ][]                  = $index;
					$rules['stems'][ self::email_stem( $email ) ][] = $index;
					$rules['email_rules']++;
				} else {
					$digits = self::normalize_phone( $value );
					if ( '' !== $digits ) {
						$kind                         = 'phone';
						$rules['phones'][ $digits ][] = $index;
						// A rule saved with a country code must also match a number stored without one.
						if ( strlen( $digits ) > 10 ) {
							$rules['phones'][ substr( $digits, -10 ) ][] = $index;
						}
						$rules['phone_rules']++;
					} else {
						$rules['unknown_rules']++;
					}
				}

				$rules['list'][] = array(
					'source' => $source,
					'kind'   => $kind,
					'value'  => $value,
				);
			}
		}

		return $rules;
	}

	/**
	 * @return int[] Indexes of every rule this customer matches (empty when not banned).
	 */
	public static function match( $email, $phone, array $rules ) {
		$hits  = array();
		$email = strtolower( trim( (string) $email ) );

		if ( '' !== $email ) {
			if ( isset( $rules['emails'][ $email ] ) ) {
				$hits = array_merge( $hits, $rules['emails'][ $email ] );
			}
			$stem = self::email_stem( $email );
			if ( isset( $rules['stems'][ $stem ] ) ) {
				$hits = array_merge( $hits, $rules['stems'][ $stem ] );
			}
		}

		if ( $rules['phones'] ) {
			$digits = self::normalize_phone( $phone );
			$length = strlen( $digits );
			// Compare the whole number, then its endings (8 digits or more), so
			// +989121234567 matches a rule saved as 09121234567 or 9121234567.
			for ( $take = $length; $take >= 1 && $take >= min( $length, 8 ); $take-- ) {
				$part = substr( $digits, -$take );
				if ( isset( $rules['phones'][ $part ] ) ) {
					$hits = array_merge( $hits, $rules['phones'][ $part ] );
				}
			}
		}

		return array_values( array_unique( $hits ) );
	}

	/**
	 * Short text for one matched rule, e.g. "banned phone 09121234567".
	 */
	public static function describe( array $rule ) {
		return strtolower( $rule['source'] ) . ' ' . $rule['kind'] . ' ' . $rule['value'];
	}
}
