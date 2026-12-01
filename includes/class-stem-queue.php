<?php
/**
 * Send queue for the WordPress mailer driver. A one-minute cron job starts due
 * issues and sends a rate-limited batch of pending emails.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class STEM_Queue {

	const HOOK         = 'stem_queue_event';
	const MAX_ATTEMPTS = 3;

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'stem_queue';
	}

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( self::HOOK, array( __CLASS__, 'process' ) );
	}

	public static function cron_schedules( $schedules ) {
		$schedules['stem_minute'] = array(
			'interval' => 60,
			'display'  => 'Every minute (newsletter queue)',
		);
		return $schedules;
	}

	public static function ensure_cron() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'stem_minute', self::HOOK );
		}
	}

	/**
	 * Snapshot the eligible Bookly customers into the queue for one issue.
	 *
	 * @return int Number of recipients queued.
	 */
	public static function enqueue( $issue_id ) {
		global $wpdb;
		$table = self::table();
		$data  = STEM_Audience::get_customers();
		$now   = current_time( 'mysql', true );

		foreach ( array_chunk( $data['contacts'], 500 ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $contact ) {
				$values[] = $wpdb->prepare( '(%d, %s, %s, %s, %s, %s)', $issue_id, $contact['email'], $contact['first_name'], $contact['last_name'], 'pending', $now );
			}
			$wpdb->query( "INSERT IGNORE INTO {$table} (issue_id, email, first_name, last_name, status, updated_at) VALUES " . implode( ', ', $values ) );
		}

		$counts = self::counts( $issue_id );
		return array_sum( $counts );
	}

	/**
	 * @return array status => count (pending, sent, failed, skipped).
	 */
	public static function counts( $issue_id ) {
		global $wpdb;
		$table  = self::table();
		$counts = array(
			'pending' => 0,
			'sent'    => 0,
			'failed'  => 0,
			'skipped' => 0,
		);
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS total FROM {$table} WHERE issue_id = %d GROUP BY status", $issue_id ) );
		foreach ( (array) $rows as $row ) {
			$counts[ $row->status ] = (int) $row->total;
		}
		return $counts;
	}

	/**
	 * Drop everything that has not been sent yet for one issue.
	 *
	 * @return int Rows removed.
	 */
	public static function clear_pending( $issue_id ) {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE issue_id = %d AND status = 'pending'", $issue_id ) );
	}

	/**
	 * Cron tick.
	 */
	public static function process() {
		global $wpdb;

		if ( get_transient( 'stem_queue_lock' ) ) {
			return;
		}
		set_transient( 'stem_queue_lock', 1, 2 * MINUTE_IN_SECONDS );

		self::start_due_issues();

		if ( (int) get_option( 'stem_queue_paused_until', 0 ) > time() ) {
			delete_transient( 'stem_queue_lock' );
			return;
		}

		$table    = self::table();
		$per_hour = max( 1, (int) STEM_Settings::get( 'rate_per_hour' ) );
		$limit    = max( 1, (int) ceil( $per_hour / 60 ) );
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'pending' ORDER BY id ASC LIMIT %d", $limit ) );

		$started    = time();
		$failures   = 0;
		$issue_ids  = array();
		$suppressed = array();

		foreach ( (array) $rows as $row ) {
			if ( time() - $started > 40 ) {
				break;
			}
			$issue_id               = (int) $row->issue_id;
			$issue_ids[ $issue_id ] = true;

			if ( ! isset( $suppressed[ $row->email ] ) ) {
				$suppressed[ $row->email ] = STEM_Audience::is_suppressed( $row->email );
			}
			if ( $suppressed[ $row->email ] ) {
				self::mark( $row->id, 'skipped', (int) $row->attempts, 'Unsubscribed before sending.' );
				continue;
			}

			$error = STEM_Sender_WPMail::deliver(
				$issue_id,
				array(
					'email'      => $row->email,
					'first_name' => $row->first_name,
					'last_name'  => $row->last_name,
				)
			);

			if ( '' === $error ) {
				$failures = 0;
				self::mark( $row->id, 'sent', (int) $row->attempts + 1, '' );
				STEM_Logger::log( 'info', 'send', 'Sent.', array( 'issue_id' => $issue_id, 'email' => $row->email ) );
				continue;
			}

			$failures++;
			$attempts = (int) $row->attempts + 1;
			$final    = $attempts >= self::MAX_ATTEMPTS;
			self::mark( $row->id, $final ? 'failed' : 'pending', $attempts, $error );
			STEM_Logger::log(
				'error',
				'send',
				sprintf( 'Send failed (attempt %d of %d): %s', $attempts, self::MAX_ATTEMPTS, $error ),
				array( 'issue_id' => $issue_id, 'email' => $row->email )
			);

			// Several failures in a row usually mean the mailer itself is down.
			if ( $failures >= 5 ) {
				update_option( 'stem_queue_paused_until', time() + 15 * MINUTE_IN_SECONDS, false );
				STEM_Logger::log( 'error', 'send', 'Five sends failed in a row. The queue is paused for 15 minutes; check the SMTP plugin.', array( 'issue_id' => $issue_id ) );
				break;
			}
		}

		foreach ( array_keys( $issue_ids ) as $issue_id ) {
			self::maybe_finish( $issue_id );
		}

		delete_transient( 'stem_queue_lock' );
	}

	private static function mark( $row_id, $status, $attempts, $error ) {
		global $wpdb;
		$wpdb->update(
			self::table(),
			array(
				'status'     => $status,
				'attempts'   => $attempts,
				'error'      => $error,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $row_id ),
			array( '%s', '%d', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Start issues whose scheduled time has arrived.
	 */
	private static function start_due_issues() {
		$due = get_posts(
			array(
				'post_type'      => STEM_Issues::POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => 5,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'   => '_stem_status',
						'value' => 'scheduled',
					),
					array(
						'key'   => '_stem_provider',
						'value' => 'wpmail',
					),
					array(
						'key'     => '_stem_schedule_ts',
						'value'   => time(),
						'compare' => '<=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		foreach ( $due as $issue_id ) {
			STEM_Sender_WPMail::start( $issue_id );
		}
	}

	private static function maybe_finish( $issue_id ) {
		if ( 'sending' !== STEM_Issues::status( $issue_id ) ) {
			return;
		}
		$counts = self::counts( $issue_id );
		if ( $counts['pending'] > 0 ) {
			return;
		}
		STEM_Issues::set_status( $issue_id, 'sent', 'wpmail' );
		STEM_Logger::log(
			$counts['failed'] ? 'warning' : 'info',
			'campaign',
			sprintf( 'Issue finished: %d sent, %d failed, %d skipped.', $counts['sent'], $counts['failed'], $counts['skipped'] ),
			array( 'issue_id' => $issue_id )
		);
	}
}
