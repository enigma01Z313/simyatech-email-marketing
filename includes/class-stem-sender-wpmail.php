<?php
/**
 * WordPress mailer driver: sends each email with wp_mail(), so it uses whatever
 * the site's SMTP plugin is configured with (Google, Brevo SMTP, SES, ...).
 * The plugin itself handles the queue, rate limit, unsubscribe link and headers.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class STEM_Sender_WPMail extends STEM_Sender {

	private static $last_error = '';

	public function id() {
		return 'wpmail';
	}

	public function label() {
		return 'WordPress mailer (your SMTP plugin)';
	}

	public function config_errors() {
		$errors = array();
		if ( ! STEM_Audience::bookly_available() ) {
			$errors[] = 'The Bookly customers table was not found. Is Bookly active?';
		}
		return $errors;
	}

	public function remote_checks() {
		$checks = array();
		if ( ! self::smtp_plugin_detected() ) {
			$checks[] = array( 'warning', 'No SMTP plugin detected. wp_mail() would use the server\'s PHP mailer, which is not suitable for a newsletter.' );
		}
		$stats    = STEM_Audience::get_customers();
		$eligible = (int) $stats['stats']['eligible'];
		$per_hour = max( 1, (int) STEM_Settings::get( 'rate_per_hour' ) );
		if ( $eligible < 1 ) {
			$checks[] = array( 'error', 'No eligible Bookly customers to send to.' );
		} else {
			$checks[] = array(
				'ok',
				sprintf( 'Recipients: %s Bookly customers. At %s emails/hour the send takes about %s hours.', number_format( $eligible ), number_format( $per_hour ), number_format( $eligible / $per_hour, 1 ) )
			);
		}
		$checks[] = array( 'warning', 'This route cannot see bounces or spam complaints. Watch them in your mail provider\'s dashboard.' );
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$checks[] = array( 'ok', 'WP-Cron is disabled in wp-config.php; make sure a server cron job calls wp-cron.php every minute.' );
		} else {
			$checks[] = array( 'warning', 'The queue runs on WP-Cron, which only fires when the site gets visits. Set up a server cron job for wp-cron.php for steady sending.' );
		}
		return $checks;
	}

	public static function smtp_plugin_detected() {
		return function_exists( 'wp_mail_smtp' )
			|| class_exists( 'PostmanOptions' )
			|| class_exists( 'FluentMail\App\Services\Mailer\Manager' )
			|| defined( 'EASY_WP_SMTP_PLUGIN_VERSION' )
			|| defined( 'EasyWPSMTP_PLUGIN_VERSION' );
	}

	/**
	 * Send one email. Returns '' on success or the error message.
	 */
	public static function deliver( $issue_id, array $contact, $subject_prefix = '' ) {
		$html    = STEM_Issues::personalize( STEM_Issues::render_html( $issue_id ), $issue_id, $contact );
		$preview = trim( (string) get_post_meta( $issue_id, '_stem_preview', true ) );
		if ( '' !== $preview ) {
			$preheader = '<div style="display:none; max-height:0; overflow:hidden; mso-hide:all;">' . esc_html( $preview ) . str_repeat( '&nbsp;&zwnj;', 30 ) . '</div>';
			$count     = 0;
			$html      = preg_replace_callback(
				'/<body\b[^>]*>/i',
				function ( $m ) use ( $preheader ) {
					return $m[0] . $preheader;
				},
				$html,
				1,
				$count
			);
			if ( ! $count ) {
				$html = $preheader . $html;
			}
		}

		$headers      = array( 'Content-Type: text/html; charset=UTF-8' );
		$sender_email = (string) STEM_Settings::get( 'sender_email' );
		$sender_name  = (string) STEM_Settings::get( 'sender_name' );
		if ( is_email( $sender_email ) ) {
			$name      = str_replace( array( '"', "\r", "\n" ), '', $sender_name );
			$headers[] = '' !== $name ? sprintf( 'From: "%s" <%s>', $name, $sender_email ) : 'From: ' . $sender_email;
		}
		$reply_to = (string) STEM_Settings::get( 'reply_to' );
		if ( is_email( $reply_to ) ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}
		$headers[] = 'List-Unsubscribe: <' . STEM_Public::unsubscribe_url( $contact['email'] ) . '>';
		$headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';

		$subject = $subject_prefix . (string) get_post_meta( $issue_id, '_stem_subject', true );

		self::$last_error = '';
		add_action( 'wp_mail_failed', array( __CLASS__, 'capture_error' ) );
		$ok = wp_mail( $contact['email'], $subject, $html, $headers );
		remove_action( 'wp_mail_failed', array( __CLASS__, 'capture_error' ) );

		if ( $ok ) {
			return '';
		}
		return '' !== self::$last_error ? self::$last_error : 'wp_mail() returned false.';
	}

	public static function capture_error( $error ) {
		if ( is_wp_error( $error ) ) {
			self::$last_error = $error->get_error_message();
		}
	}

	/**
	 * Queue all recipients and switch the issue to "sending".
	 */
	public static function start( $issue_id ) {
		$queued = STEM_Queue::enqueue( $issue_id );
		if ( $queued < 1 ) {
			STEM_Issues::set_status( $issue_id, 'draft' );
			STEM_Logger::log( 'error', 'campaign', 'Send not started: no eligible Bookly customers.', array( 'issue_id' => $issue_id ) );
			return 0;
		}
		STEM_Issues::set_status( $issue_id, 'sending', 'wpmail' );
		STEM_Queue::ensure_cron();
		STEM_Logger::log(
			'info',
			'campaign',
			sprintf( 'Queued %d recipients; sending at up to %d emails/hour.', $queued, (int) STEM_Settings::get( 'rate_per_hour' ) ),
			array( 'issue_id' => $issue_id )
		);
		return $queued;
	}

	public function send_test( $issue_id, array $emails ) {
		$failed = array();
		foreach ( $emails as $email ) {
			$error = self::deliver(
				$issue_id,
				array(
					'email'      => $email,
					'first_name' => 'Test',
					'last_name'  => '',
				),
				'[TEST] '
			);
			STEM_Logger::log(
				'' === $error ? 'info' : 'error',
				'test',
				'' === $error ? 'Test email sent through the WordPress mailer.' : 'Test email failed: ' . $error,
				array(
					'issue_id' => $issue_id,
					'email'    => $email,
				)
			);
			if ( '' !== $error ) {
				$failed[] = $email . ' (' . $error . ')';
			}
		}
		if ( $failed ) {
			return $this->result( false, 'Test send failed for: ' . implode( '; ', $failed ) );
		}
		return $this->result( true, 'Test sent through the WordPress mailer to ' . implode( ', ', $emails ) . '.' );
	}

	public function schedule( $issue_id, DateTime $when ) {
		update_post_meta( $issue_id, '_stem_schedule_ts', $when->getTimestamp() );
		STEM_Issues::set_status( $issue_id, 'scheduled', $this->id() );
		STEM_Queue::ensure_cron();
		$message = sprintf( 'Scheduled for %s. Recipients are taken from Bookly when the send starts.', $when->format( 'D j M Y H:i T' ) );
		STEM_Logger::log( 'info', 'campaign', $message, array( 'issue_id' => $issue_id ) );
		return $this->result( true, $message );
	}

	public function send_now( $issue_id ) {
		$queued = self::start( $issue_id );
		if ( $queued < 1 ) {
			return $this->result( false, 'No eligible Bookly customers to send to.' );
		}
		return $this->result( true, sprintf( 'Queued %s recipients. Sending starts within a minute and runs in the background.', number_format( $queued ) ) );
	}

	public function cancel( $issue_id ) {
		$status = STEM_Issues::status( $issue_id );
		if ( 'scheduled' === $status ) {
			delete_post_meta( $issue_id, '_stem_schedule_ts' );
			STEM_Issues::set_status( $issue_id, 'draft' );
			STEM_Logger::log( 'info', 'campaign', 'Schedule cancelled.', array( 'issue_id' => $issue_id ) );
			return $this->result( true, 'Schedule cancelled.' );
		}
		if ( 'sending' === $status ) {
			$removed = STEM_Queue::clear_pending( $issue_id );
			STEM_Issues::set_status( $issue_id, 'sent', $this->id() );
			$message = sprintf( 'Sending stopped. %d queued emails were not sent.', $removed );
			STEM_Logger::log( 'warning', 'campaign', $message, array( 'issue_id' => $issue_id ) );
			return $this->result( true, $message );
		}
		return $this->result( false, 'Nothing to cancel.' );
	}

	public function refresh_stats( $issue_id ) {
		return $this->result( true, 'Queue counts are always live for this sending route.' );
	}

	public function stats_rows( $issue_id ) {
		$counts = STEM_Queue::counts( $issue_id );
		if ( ! array_sum( $counts ) ) {
			return array();
		}
		return array(
			'Waiting' => number_format( $counts['pending'] ),
			'Sent'    => number_format( $counts['sent'] ),
			'Failed'  => number_format( $counts['failed'] ),
			'Skipped' => number_format( $counts['skipped'] ),
		);
	}
}
