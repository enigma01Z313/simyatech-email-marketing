<?php
/**
 * Audience: reads Bookly customers, keeps a local suppression list and pushes
 * the contacts to a Brevo list.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class STEM_Audience {

	const CHUNK = 5000;

	public static function bookly_table() {
		global $wpdb;
		return $wpdb->prefix . 'bookly_customers';
	}

	public static function suppression_table() {
		global $wpdb;
		return $wpdb->prefix . 'stem_suppressions';
	}

	public static function bookly_available() {
		global $wpdb;
		$table = self::bookly_table();
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}

	/**
	 * Add an address to the local suppression list (never synced to Brevo again).
	 */
	public static function suppress( $email, $reason ) {
		global $wpdb;
		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return;
		}
		$table = self::suppression_table();
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (email, reason, created_at) VALUES (%s, %s, %s)",
				$email,
				substr( (string) $reason, 0, 30 ),
				current_time( 'mysql', true )
			)
		);
	}

	public static function is_suppressed( $email ) {
		global $wpdb;
		$table = self::suppression_table();
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE email = %s LIMIT 1", strtolower( trim( (string) $email ) ) ) );
	}

	public static function suppressed_count() {
		global $wpdb;
		$table = self::suppression_table();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	private static function suppressed_set() {
		global $wpdb;
		$table = self::suppression_table();
		$rows  = $wpdb->get_col( "SELECT email FROM {$table}" );
		return $rows ? array_fill_keys( $rows, true ) : array();
	}

	/**
	 * Bookly customers that may be emailed: valid address, deduplicated, not suppressed.
	 *
	 * @return array { contacts: array[], stats: array }
	 */
	public static function get_customers() {
		global $wpdb;

		$stats = array(
			'available'  => false,
			'rows'       => 0,
			'no_email'   => 0,
			'invalid'    => 0,
			'duplicates' => 0,
			'banned'     => 0,
			'suppressed' => 0,
			'eligible'   => 0,
		);
		$banned = array(); // email => reason.

		if ( ! self::bookly_available() ) {
			return array(
				'contacts' => array(),
				'banned'   => $banned,
				'stats'    => $stats,
			);
		}
		$stats['available'] = true;

		$table   = self::bookly_table();
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
		$columns = $columns ? $columns : array();
		$select  = array( 'email' );
		foreach ( array( 'first_name', 'last_name', 'full_name', 'phone' ) as $column ) {
			if ( in_array( $column, $columns, true ) ) {
				$select[] = $column;
			}
		}
		if ( ! in_array( 'email', $columns, true ) ) {
			return array(
				'contacts' => array(),
				'banned'   => $banned,
				'stats'    => $stats,
			);
		}

		$rows       = $wpdb->get_results( 'SELECT ' . implode( ', ', $select ) . " FROM {$table}", ARRAY_A );
		$rows       = $rows ? $rows : array();
		$suppressed = self::suppressed_set();
		$ban_rules  = STEM_Bans::rules();
		$contacts   = array();

		$stats['rows'] = count( $rows );

		foreach ( $rows as $row ) {
			$email = strtolower( trim( (string) $row['email'] ) );
			if ( '' === $email ) {
				$stats['no_email']++;
				continue;
			}
			if ( ! is_email( $email ) ) {
				$stats['invalid']++;
				continue;
			}
			if ( isset( $banned[ $email ] ) ) {
				$stats['duplicates']++;
				continue;
			}
			// Checked before de-duplication: one banned Bookly record bans the address,
			// even if another record with the same email has a different phone.
			$ban_reason = STEM_Bans::match( $email, isset( $row['phone'] ) ? $row['phone'] : '', $ban_rules );
			if ( '' !== $ban_reason ) {
				$banned[ $email ] = $ban_reason;
				unset( $contacts[ $email ] );
				continue;
			}
			if ( isset( $contacts[ $email ] ) ) {
				$stats['duplicates']++;
				continue;
			}
			if ( isset( $suppressed[ $email ] ) ) {
				$stats['suppressed']++;
				continue;
			}

			$first = isset( $row['first_name'] ) ? trim( (string) $row['first_name'] ) : '';
			$last  = isset( $row['last_name'] ) ? trim( (string) $row['last_name'] ) : '';
			if ( '' === $first && '' === $last && ! empty( $row['full_name'] ) ) {
				$parts = preg_split( '/\s+/', trim( (string) $row['full_name'] ), 2 );
				$first = isset( $parts[0] ) ? $parts[0] : '';
				$last  = isset( $parts[1] ) ? $parts[1] : '';
			}

			$contacts[ $email ] = array(
				'email'      => $email,
				'first_name' => $first,
				'last_name'  => $last,
			);
		}

		$stats['banned']   = count( $banned );
		$stats['eligible'] = count( $contacts );

		return array(
			'contacts' => array_values( $contacts ),
			'banned'   => $banned,
			'stats'    => $stats,
		);
	}

	/**
	 * Push eligible Bookly customers to the configured Brevo list.
	 *
	 * The import never sets the blacklist flag, so contacts who unsubscribed in
	 * Brevo stay unsubscribed. Brevo processes imports in the background.
	 *
	 * @return array { ok: bool, message: string }
	 */
	public static function sync() {
		$list_id = (int) STEM_Settings::get( 'list_id' );
		if ( $list_id < 1 ) {
			return self::sync_result( false, 'Sync skipped: no Brevo list is selected in Settings.' );
		}

		$data = self::get_customers();
		if ( ! $data['stats']['available'] ) {
			return self::sync_result( false, 'Sync skipped: the Bookly customers table was not found. Is Bookly active?' );
		}
		if ( ! $data['contacts'] ) {
			return self::sync_result( false, 'Sync skipped: no eligible Bookly customers found.' );
		}

		$sent      = 0;
		$processes = array();
		foreach ( array_chunk( $data['contacts'], self::CHUNK ) as $chunk ) {
			$json = array();
			foreach ( $chunk as $contact ) {
				$item = array( 'email' => $contact['email'] );
				$attr = array();
				if ( '' !== $contact['first_name'] ) {
					$attr['FIRSTNAME'] = $contact['first_name'];
				}
				if ( '' !== $contact['last_name'] ) {
					$attr['LASTNAME'] = $contact['last_name'];
				}
				if ( $attr ) {
					$item['attributes'] = $attr;
				}
				$json[] = $item;
			}

			$response = STEM_Brevo_Client::request(
				'POST',
				'/contacts/import',
				array(
					'listIds'                 => array( $list_id ),
					'jsonBody'                => $json,
					'updateExistingContacts'  => true,
					'emptyContactsAttributes' => false,
				)
			);

			if ( ! $response['ok'] ) {
				return self::sync_result(
					false,
					sprintf( 'Sync failed after %d contacts: %s', $sent, $response['error'] ),
					$data['stats']
				);
			}
			$sent += count( $chunk );
			if ( isset( $response['body']['processId'] ) ) {
				$processes[] = $response['body']['processId'];
			}
		}

		update_option( 'stem_last_sync', array( 'time' => time(), 'count' => $sent ), false );

		// Customers banned after an earlier sync are still in the Brevo list: take them out.
		$removed = 0;
		foreach ( array_chunk( array_keys( $data['banned'] ), 150 ) as $chunk ) {
			$response = STEM_Brevo_Client::request(
				'POST',
				'/contacts/lists/' . $list_id . '/contacts/remove',
				array( 'emails' => $chunk ),
				array( 'quiet' => true )
			);
			// Brevo answers 400 when none of the addresses are in the list, which is fine.
			if ( $response['ok'] && isset( $response['body']['contacts']['success'] ) && is_array( $response['body']['contacts']['success'] ) ) {
				$removed += count( $response['body']['contacts']['success'] );
			}
		}

		$stats                       = $data['stats'];
		$stats['processes']          = $processes;
		$stats['removed_from_brevo'] = $removed;

		return self::sync_result(
			true,
			sprintf(
				'Sent %d Bookly customers to Brevo list #%d. %d banned customers were left out%s. Brevo imports contacts in the background, usually within a few minutes.',
				$sent,
				$list_id,
				count( $data['banned'] ),
				$removed ? sprintf( ' and %d were removed from the Brevo list', $removed ) : ''
			),
			$stats
		);
	}

	private static function sync_result( $ok, $message, $context = null ) {
		STEM_Logger::log( $ok ? 'info' : 'error', 'sync', $message, array( 'context' => $context ) );
		return array(
			'ok'      => $ok,
			'message' => $message,
		);
	}
}
