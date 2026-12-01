<?php
/**
 * Plugin settings, stored in a single non-autoloaded option.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class STEM_Settings {

	const OPTION = 'stem_settings';

	public static function defaults() {
		return array(
			'provider'           => 'brevo', // brevo | wpmail.
			'rate_per_hour'      => 300,     // wpmail only.
			'api_key'            => '',
			'sender_name'        => '',
			'sender_email'       => '',
			'reply_to'           => '',
			'sending_domain'     => '',
			'list_id'            => 0,
			'test_emails'        => '',
			'send_day'           => 0, // 0 = Sunday.
			'send_time'          => '09:00',
			'utm_source'         => 'newsletter',
			'utm_medium'         => 'email',
			'audience_mode'      => 'all', // all | selected (see the Audience page).
			'auto_sync'          => 0,
			'ban_include_excluded' => 0, // Also skip the ban plugin's "Excluded Customers" list.
			'log_delivered'      => 0,
			'log_retention_days' => 90,
			'webhook_secret'     => '',
			'webhook_id'         => 0,
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::defaults(), $saved );
	}

	public static function get( $key ) {
		// The API key can be pinned in wp-config.php instead of the database.
		if ( 'api_key' === $key && defined( 'STEM_BREVO_API_KEY' ) && STEM_BREVO_API_KEY ) {
			return (string) STEM_BREVO_API_KEY;
		}
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function update( array $values ) {
		$saved = get_option( self::OPTION, null );
		$new   = array_merge( is_array( $saved ) ? $saved : array(), $values );
		if ( null === $saved ) {
			add_option( self::OPTION, $new, '', 'no' );
		} else {
			update_option( self::OPTION, $new, 'no' );
		}
	}

	/**
	 * Test recipients as a clean list of valid addresses.
	 */
	public static function test_emails() {
		$raw    = preg_split( '/[\s,;]+/', (string) self::get( 'test_emails' ) );
		$emails = array();
		foreach ( $raw as $email ) {
			$email = strtolower( trim( $email ) );
			if ( '' !== $email && is_email( $email ) ) {
				$emails[ $email ] = $email;
			}
		}
		return array_values( $emails );
	}

	/**
	 * The domain that must be authenticated in Brevo.
	 */
	public static function sending_domain() {
		$domain = trim( (string) self::get( 'sending_domain' ) );
		if ( '' === $domain ) {
			$email = (string) self::get( 'sender_email' );
			$at    = strrpos( $email, '@' );
			if ( false !== $at ) {
				$domain = substr( $email, $at + 1 );
			}
		}
		return strtolower( $domain );
	}
}
