<?php
/**
 * Brevo driver: the issue becomes a Brevo email campaign sent to a Brevo list.
 * Brevo handles sending, scheduling, tracking and unsubscribes.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class STEM_Sender_Brevo extends STEM_Sender {

	public function id() {
		return 'brevo';
	}

	public function label() {
		return 'Brevo (campaign API)';
	}

	public function config_errors() {
		$errors = array();
		if ( '' === (string) STEM_Settings::get( 'api_key' ) ) {
			$errors[] = 'Brevo API key is not set.';
		}
		if ( (int) STEM_Settings::get( 'list_id' ) < 1 ) {
			$errors[] = 'No Brevo list is selected.';
		}
		return $errors;
	}

	public function remote_checks() {
		$checks = array();
		$domain = STEM_Settings::sending_domain();
		if ( '' === $domain || '' === (string) STEM_Settings::get( 'api_key' ) ) {
			return $checks;
		}
		$status = self::domain_status( $domain );
		if ( null === $status ) {
			$checks[] = array( 'warning', sprintf( 'Could not confirm in Brevo that %s is authenticated.', $domain ) );
		} elseif ( ! $status ) {
			$checks[] = array( 'error', sprintf( 'Brevo reports that %s is not authenticated. Do not send until it is.', $domain ) );
		} else {
			$checks[] = array( 'ok', sprintf( '%s is authenticated in Brevo.', $domain ) );
		}
		if ( ! STEM_Audience::selection_active() ) {
			$checks[] = array( 'ok', 'Recipients: the Brevo list selected in Settings. Sync Bookly customers before sending.' );
			return $checks;
		}

		// Brevo sends to everyone in the list, so with a limited audience the list
		// must not hold more contacts than are selected.
		$list_id  = (int) STEM_Settings::get( 'list_id' );
		$audience = STEM_Audience::get_customers();
		$selected = (int) $audience['stats']['eligible'];
		$response = STEM_Brevo_Client::request( 'GET', '/contacts/lists/' . $list_id, null, array( 'quiet' => true ) );
		$in_list  = null;
		if ( $response['ok'] ) {
			foreach ( array( 'totalSubscribers', 'uniqueSubscribers' ) as $field ) {
				if ( isset( $response['body'][ $field ] ) ) {
					$in_list = (int) $response['body'][ $field ];
					break;
				}
			}
		}
		if ( $selected < 1 ) {
			$checks[] = array( 'error', 'The audience is limited to selected customers and none are selected.' );
		} elseif ( null === $in_list ) {
			$checks[] = array( 'error', sprintf( 'The audience is limited to %d selected customers, but the size of Brevo list #%d could not be read, so sending is blocked.', $selected, $list_id ) );
		} elseif ( $in_list > $selected ) {
			$checks[] = array( 'error', sprintf( 'The audience is limited to %d selected customers, but Brevo list #%d holds %d contacts. Run the sync again (it removes the others) or use an empty list.', $selected, $list_id, $in_list ) );
		} else {
			$checks[] = array( 'ok', sprintf( 'Recipients: %d selected customers; Brevo list #%d holds %d contacts.', $selected, $list_id, $in_list ) );
		}
		return $checks;
	}

	/**
	 * @return bool|null True/false from Brevo, null when unknown.
	 */
	public static function domain_status( $domain ) {
		$response = STEM_Brevo_Client::request( 'GET', '/senders/domains/' . rawurlencode( $domain ), null, array( 'quiet' => true ) );
		if ( ! $response['ok'] || ! isset( $response['body']['authenticated'] ) ) {
			return null;
		}
		return (bool) $response['body']['authenticated'];
	}

	/**
	 * Create the Brevo campaign for this issue, or update it with the saved content.
	 *
	 * @return array { ok: bool, id: int, error: string }
	 */
	private function ensure_campaign( $issue_id, $scheduled_at = null ) {
		$payload = array(
			'name'        => get_the_title( $issue_id ) ? get_the_title( $issue_id ) : 'Issue ' . $issue_id,
			'subject'     => (string) get_post_meta( $issue_id, '_stem_subject', true ),
			'sender'      => array(
				'name'  => (string) STEM_Settings::get( 'sender_name' ),
				'email' => (string) STEM_Settings::get( 'sender_email' ),
			),
			'htmlContent' => STEM_Issues::render_html( $issue_id ),
			'recipients'  => array( 'listIds' => array( (int) STEM_Settings::get( 'list_id' ) ) ),
		);
		if ( '' === $payload['sender']['name'] ) {
			unset( $payload['sender']['name'] );
		}
		$preview = trim( (string) get_post_meta( $issue_id, '_stem_preview', true ) );
		if ( '' !== $preview ) {
			$payload['previewText'] = $preview;
		}
		$reply_to = (string) STEM_Settings::get( 'reply_to' );
		if ( is_email( $reply_to ) ) {
			$payload['replyTo'] = $reply_to;
		}
		if ( $scheduled_at ) {
			$payload['scheduledAt'] = $scheduled_at;
		}

		$campaign_id = (int) get_post_meta( $issue_id, '_stem_campaign_id', true );

		if ( $campaign_id ) {
			$response = STEM_Brevo_Client::request( 'PUT', '/emailCampaigns/' . $campaign_id, $payload, array( 'issue_id' => $issue_id ) );
			if ( $response['ok'] ) {
				return array(
					'ok'    => true,
					'id'    => $campaign_id,
					'error' => '',
				);
			}
			if ( 404 !== $response['code'] ) {
				return array(
					'ok'    => false,
					'id'    => $campaign_id,
					'error' => $response['error'],
				);
			}
			// The campaign was deleted in Brevo: fall through and create a new one.
			delete_post_meta( $issue_id, '_stem_campaign_id' );
		}

		$response = STEM_Brevo_Client::request( 'POST', '/emailCampaigns', $payload, array( 'issue_id' => $issue_id ) );
		if ( ! $response['ok'] || empty( $response['body']['id'] ) ) {
			return array(
				'ok'    => false,
				'id'    => 0,
				'error' => $response['error'] ? $response['error'] : 'Brevo did not return a campaign ID.',
			);
		}
		$campaign_id = (int) $response['body']['id'];
		update_post_meta( $issue_id, '_stem_campaign_id', $campaign_id );

		return array(
			'ok'    => true,
			'id'    => $campaign_id,
			'error' => '',
		);
	}

	public function send_test( $issue_id, array $emails ) {
		$campaign = $this->ensure_campaign( $issue_id );
		if ( ! $campaign['ok'] ) {
			return $this->result( false, 'Could not save the campaign in Brevo: ' . $campaign['error'] );
		}

		$response = STEM_Brevo_Client::request(
			'POST',
			'/emailCampaigns/' . $campaign['id'] . '/sendTest',
			array( 'emailTo' => array_values( $emails ) ),
			array( 'issue_id' => $issue_id )
		);

		foreach ( $emails as $email ) {
			STEM_Logger::log(
				$response['ok'] ? 'info' : 'error',
				'test',
				$response['ok'] ? 'Test email requested through Brevo.' : 'Test email failed: ' . $response['error'],
				array(
					'issue_id' => $issue_id,
					'email'    => $email,
				)
			);
		}

		if ( ! $response['ok'] ) {
			return $this->result( false, 'Brevo refused the test send: ' . $response['error'] );
		}
		return $this->result( true, sprintf( 'Test sent through Brevo to %s (campaign #%d).', implode( ', ', $emails ), $campaign['id'] ) );
	}

	public function schedule( $issue_id, DateTime $when ) {
		$campaign = $this->ensure_campaign( $issue_id, $when->format( 'Y-m-d\TH:i:sP' ) );
		if ( ! $campaign['ok'] ) {
			return $this->result( false, 'Brevo did not schedule the campaign: ' . $campaign['error'] );
		}
		STEM_Issues::set_status( $issue_id, 'scheduled', $this->id() );
		$message = sprintf( 'Scheduled in Brevo for %s (campaign #%d).', $when->format( 'D j M Y H:i T' ), $campaign['id'] );
		STEM_Logger::log( 'info', 'campaign', $message, array( 'issue_id' => $issue_id ) );
		return $this->result( true, $message );
	}

	public function send_now( $issue_id ) {
		$campaign = $this->ensure_campaign( $issue_id );
		if ( ! $campaign['ok'] ) {
			return $this->result( false, 'Could not save the campaign in Brevo: ' . $campaign['error'] );
		}
		$response = STEM_Brevo_Client::request( 'POST', '/emailCampaigns/' . $campaign['id'] . '/sendNow', null, array( 'issue_id' => $issue_id ) );
		if ( ! $response['ok'] ) {
			return $this->result( false, 'Brevo did not start the send: ' . $response['error'] );
		}
		STEM_Issues::set_status( $issue_id, 'sent', $this->id() );
		$message = sprintf( 'Brevo is sending campaign #%d to list #%d.', $campaign['id'], (int) STEM_Settings::get( 'list_id' ) );
		STEM_Logger::log( 'info', 'campaign', $message, array( 'issue_id' => $issue_id ) );
		return $this->result( true, $message );
	}

	public function cancel( $issue_id ) {
		$campaign_id = (int) get_post_meta( $issue_id, '_stem_campaign_id', true );
		if ( ! $campaign_id ) {
			return $this->result( false, 'This issue has no Brevo campaign.' );
		}
		$response = STEM_Brevo_Client::request(
			'PUT',
			'/emailCampaigns/' . $campaign_id . '/status',
			array( 'status' => 'draft' ),
			array( 'issue_id' => $issue_id )
		);
		if ( ! $response['ok'] ) {
			return $this->result( false, 'Brevo did not cancel the schedule: ' . $response['error'] );
		}
		STEM_Issues::set_status( $issue_id, 'draft' );
		$message = sprintf( 'Schedule cancelled; campaign #%d is a draft again.', $campaign_id );
		STEM_Logger::log( 'info', 'campaign', $message, array( 'issue_id' => $issue_id ) );
		return $this->result( true, $message );
	}

	public function refresh_stats( $issue_id ) {
		$campaign_id = (int) get_post_meta( $issue_id, '_stem_campaign_id', true );
		if ( ! $campaign_id ) {
			return $this->result( false, 'This issue has no Brevo campaign yet.' );
		}
		$response = STEM_Brevo_Client::request( 'GET', '/emailCampaigns/' . $campaign_id, null, array( 'issue_id' => $issue_id, 'quiet' => true ) );
		if ( ! $response['ok'] ) {
			return $this->result( false, 'Could not read the campaign from Brevo: ' . $response['error'] );
		}

		$body   = $response['body'];
		$keys   = array( 'sent', 'delivered', 'hardBounces', 'softBounces', 'complaints', 'unsubscriptions', 'uniqueViews', 'uniqueClicks' );
		$totals = array_fill_keys( $keys, 0 );
		$source = array();
		if ( ! empty( $body['statistics']['campaignStats'] ) && is_array( $body['statistics']['campaignStats'] ) ) {
			$source = $body['statistics']['campaignStats'];
		} elseif ( ! empty( $body['statistics']['globalStats'] ) ) {
			$source = array( $body['statistics']['globalStats'] );
		}
		foreach ( $source as $row ) {
			foreach ( $keys as $key ) {
				$totals[ $key ] += isset( $row[ $key ] ) ? (int) $row[ $key ] : 0;
			}
		}

		$brevo_status = isset( $body['status'] ) ? (string) $body['status'] : '';
		update_post_meta(
			$issue_id,
			'_stem_brevo_stats',
			array(
				'status'  => $brevo_status,
				'totals'  => $totals,
				'fetched' => time(),
			)
		);
		if ( 'sent' === $brevo_status ) {
			STEM_Issues::set_status( $issue_id, 'sent', $this->id() );
		}

		return $this->result( true, 'Stats refreshed from Brevo (campaign status: ' . ( $brevo_status ? $brevo_status : 'unknown' ) . ').' );
	}

	public function stats_rows( $issue_id ) {
		$rows        = array();
		$campaign_id = (int) get_post_meta( $issue_id, '_stem_campaign_id', true );
		if ( $campaign_id ) {
			$rows['Brevo campaign'] = '#' . $campaign_id;
		}
		$stats = get_post_meta( $issue_id, '_stem_brevo_stats', true );
		if ( ! is_array( $stats ) || empty( $stats['totals'] ) ) {
			return $rows;
		}

		$t    = $stats['totals'];
		$sent = max( 0, (int) $t['sent'] );
		$rate = function ( $count ) use ( $sent ) {
			return $sent ? ' (' . number_format( 100 * $count / $sent, 2 ) . '%)' : '';
		};

		$rows['Brevo status'] = $stats['status'];
		$rows['Sent']         = number_format( $sent );
		$rows['Delivered']    = number_format( $t['delivered'] );
		$rows['Hard bounces'] = number_format( $t['hardBounces'] ) . $rate( $t['hardBounces'] ) . ( $sent && $t['hardBounces'] / $sent >= 0.005 ? ' — above the 0.5% target' : '' );
		$rows['Soft bounces'] = number_format( $t['softBounces'] );
		$rows['Complaints']   = number_format( $t['complaints'] ) . $rate( $t['complaints'] ) . ( $sent && $t['complaints'] / $sent >= 0.001 ? ' — above the 0.1% target' : '' );
		$rows['Unsubscribes'] = number_format( $t['unsubscriptions'] );
		$rows['Opens']        = number_format( $t['uniqueViews'] );
		$rows['Clicks']       = number_format( $t['uniqueClicks'] );
		$rows['Fetched']      = wp_date( 'j M H:i', (int) $stats['fetched'] );

		return $rows;
	}
}
