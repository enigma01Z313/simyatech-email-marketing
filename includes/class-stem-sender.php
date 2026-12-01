<?php
/**
 * Sender drivers. Each driver knows how to test, schedule and send an issue
 * through one delivery route. Add a new route (e.g. Mailchimp) by extending
 * STEM_Sender and registering it with the "stem_senders" filter.
 *
 * Every action returns array { ok: bool, message: string }.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class STEM_Sender {

	abstract public function id();

	abstract public function label();

	/**
	 * Configuration problems that make this driver unusable.
	 *
	 * @return string[]
	 */
	abstract public function config_errors();

	/**
	 * Extra checks for a dry run.
	 *
	 * @return array[] Each: { 0: ok|warning|error, 1: message }
	 */
	public function remote_checks() {
		return array();
	}

	abstract public function send_test( $issue_id, array $emails );

	abstract public function schedule( $issue_id, DateTime $when );

	abstract public function send_now( $issue_id );

	abstract public function cancel( $issue_id );

	abstract public function refresh_stats( $issue_id );

	/**
	 * @return array label => value, shown in the issue's Send box.
	 */
	abstract public function stats_rows( $issue_id );

	protected function result( $ok, $message ) {
		return array(
			'ok'      => (bool) $ok,
			'message' => (string) $message,
		);
	}
}

class STEM_Senders {

	private static $drivers = null;

	/**
	 * @return STEM_Sender[] Keyed by driver id.
	 */
	public static function all() {
		if ( null === self::$drivers ) {
			$drivers = array();
			foreach ( apply_filters( 'stem_senders', array( new STEM_Sender_Brevo(), new STEM_Sender_WPMail() ) ) as $driver ) {
				if ( $driver instanceof STEM_Sender ) {
					$drivers[ $driver->id() ] = $driver;
				}
			}
			self::$drivers = $drivers;
		}
		return self::$drivers;
	}

	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	public static function current() {
		$driver = self::get( (string) STEM_Settings::get( 'provider' ) );
		if ( ! $driver ) {
			$all    = self::all();
			$driver = reset( $all );
		}
		return $driver;
	}

	/**
	 * An issue that is already scheduled or sending stays with the driver it started on.
	 */
	public static function for_issue( $issue_id ) {
		if ( 'draft' !== STEM_Issues::status( $issue_id ) ) {
			$driver = self::get( (string) get_post_meta( $issue_id, '_stem_provider', true ) );
			if ( $driver ) {
				return $driver;
			}
		}
		return self::current();
	}
}
