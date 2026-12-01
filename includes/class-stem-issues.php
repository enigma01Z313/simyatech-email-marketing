<?php
/**
 * Newsletter issues: post type, editor, and the test / schedule / send actions.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class STEM_Issues {

	const POST_TYPE = 'stem_issue';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'add_meta_boxes_' . self::POST_TYPE, array( __CLASS__, 'meta_boxes' ) );
		add_action( 'save_post_' . self::POST_TYPE, array( __CLASS__, 'save' ) );
		add_action( 'admin_post_stem_issue_action', array( __CLASS__, 'handle_action' ) );
		add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
	}

	public static function register() {
		$cap = 'manage_options';
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'       => array(
					'name'          => 'Newsletter issues',
					'singular_name' => 'Issue',
					'menu_name'     => 'Issues',
					'all_items'     => 'Issues',
					'add_new'       => 'Add issue',
					'add_new_item'  => 'Add issue',
					'edit_item'     => 'Edit issue',
					'search_items'  => 'Search issues',
					'not_found'     => 'No issues yet.',
				),
				'public'       => false,
				'show_ui'      => true,
				'show_in_menu' => 'stem',
				'show_in_rest' => false,
				'supports'     => array( 'title' ),
				'map_meta_cap' => false,
				'capabilities' => array(
					'edit_post'              => $cap,
					'read_post'              => $cap,
					'delete_post'            => $cap,
					'edit_posts'             => $cap,
					'edit_others_posts'      => $cap,
					'publish_posts'          => $cap,
					'read_private_posts'     => $cap,
					'delete_posts'           => $cap,
					'delete_private_posts'   => $cap,
					'delete_published_posts' => $cap,
					'delete_others_posts'    => $cap,
					'edit_private_posts'     => $cap,
					'edit_published_posts'   => $cap,
					'create_posts'           => $cap,
				),
			)
		);
	}

	// ------------------------------------------------------------------
	// Status and content helpers
	// ------------------------------------------------------------------

	/**
	 * @return string draft | scheduled | sending | sent
	 */
	public static function status( $issue_id ) {
		$status = (string) get_post_meta( $issue_id, '_stem_status', true );
		return in_array( $status, array( 'scheduled', 'sending', 'sent' ), true ) ? $status : 'draft';
	}

	public static function set_status( $issue_id, $status, $provider = null ) {
		update_post_meta( $issue_id, '_stem_status', $status );
		if ( null !== $provider ) {
			update_post_meta( $issue_id, '_stem_provider', $provider );
		}
		if ( 'draft' === $status ) {
			delete_post_meta( $issue_id, '_stem_scheduled_for' );
		}
	}

	/**
	 * The saved HTML with UTM parameters added to links. Template tags such as
	 * {{ unsubscribe }} are left in place for the sending route to fill.
	 */
	public static function render_html( $issue_id ) {
		$html     = (string) get_post_meta( $issue_id, '_stem_html', true );
		$campaign = (string) get_post_meta( $issue_id, '_stem_utm_campaign', true );
		if ( '' === $html || '' === $campaign ) {
			return $html;
		}

		$utm = array(
			'utm_source'   => rawurlencode( (string) STEM_Settings::get( 'utm_source' ) ),
			'utm_medium'   => rawurlencode( (string) STEM_Settings::get( 'utm_medium' ) ),
			'utm_campaign' => rawurlencode( $campaign ),
		);
		$utm = array_filter( $utm, 'strlen' );

		return preg_replace_callback(
			'/href=(["\'])(https?:\/\/[^"\']+)\1/i',
			function ( $m ) use ( $utm ) {
				$url = html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' );
				if ( false !== stripos( $url, 'utm_source=' ) ) {
					return $m[0];
				}
				return 'href=' . $m[1] . esc_attr( add_query_arg( $utm, $url ) ) . $m[1];
			},
			$html
		);
	}

	/**
	 * Fill the template tags for one recipient (WordPress mailer route only;
	 * Brevo fills the same tags itself).
	 */
	public static function personalize( $html, $issue_id, array $contact ) {
		$email = isset( $contact['email'] ) ? $contact['email'] : '';
		$tags  = array(
			'unsubscribe'       => esc_url( STEM_Public::unsubscribe_url( $email ) ),
			'mirror'            => esc_url( STEM_Public::view_url( $issue_id, $email ) ),
			'contact.firstname' => esc_html( isset( $contact['first_name'] ) ? $contact['first_name'] : '' ),
			'contact.lastname'  => esc_html( isset( $contact['last_name'] ) ? $contact['last_name'] : '' ),
			'contact.email'     => esc_html( $email ),
		);
		return preg_replace_callback(
			'/\{\{\s*([a-z.]+)\s*\}\}/i',
			function ( $m ) use ( $tags ) {
				$key = strtolower( $m[1] );
				return isset( $tags[ $key ] ) ? $tags[ $key ] : $m[0];
			},
			$html
		);
	}

	/**
	 * Next weekly send slot (site timezone) as a datetime-local value.
	 */
	public static function default_schedule() {
		$time  = (string) STEM_Settings::get( 'send_time' );
		$parts = preg_match( '/^(\d{1,2}):(\d{2})$/', $time, $m ) ? array( (int) $m[1], (int) $m[2] ) : array( 9, 0 );
		$day   = (int) STEM_Settings::get( 'send_day' );
		$now   = new DateTime( 'now', wp_timezone() );
		$slot  = clone $now;
		$slot->setTime( $parts[0], $parts[1], 0 );
		for ( $i = 0; $i < 8; $i++ ) {
			if ( (int) $slot->format( 'w' ) === $day && $slot > $now ) {
				break;
			}
			$slot->modify( '+1 day' );
		}
		return $slot->format( 'Y-m-d\TH:i' );
	}

	// ------------------------------------------------------------------
	// Editor
	// ------------------------------------------------------------------

	public static function meta_boxes() {
		add_meta_box( 'stem_content', 'Email', array( __CLASS__, 'box_content' ), self::POST_TYPE, 'normal', 'high' );
		add_meta_box( 'stem_send', 'Test and send', array( __CLASS__, 'box_send' ), self::POST_TYPE, 'side', 'high' );
	}

	public static function box_content( $post ) {
		wp_nonce_field( 'stem_save_issue', 'stem_issue_nonce' );

		$subject  = (string) get_post_meta( $post->ID, '_stem_subject', true );
		$preview  = (string) get_post_meta( $post->ID, '_stem_preview', true );
		$utm      = (string) get_post_meta( $post->ID, '_stem_utm_campaign', true );
		$html     = (string) get_post_meta( $post->ID, '_stem_html', true );
		$template = STEM_DIR . 'templates/issue-starter.html';
		$starter  = is_readable( $template ) ? (string) file_get_contents( $template ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
		?>
		<p class="description">The title above is the internal name (and the campaign name in Brevo). Recipients do not see it.</p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="stem_subject">Subject line</label></th>
				<td><input type="text" class="large-text" id="stem_subject" name="stem_subject" value="<?php echo esc_attr( $subject ); ?>"></td>
			</tr>
			<tr>
				<th scope="row"><label for="stem_preview">Preview text</label></th>
				<td>
					<input type="text" class="large-text" id="stem_preview" name="stem_preview" value="<?php echo esc_attr( $preview ); ?>">
					<p class="description">Shown next to the subject in the inbox. Do not repeat it in the HTML; it is added for you.</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="stem_utm_campaign">UTM campaign</label></th>
				<td>
					<input type="text" class="regular-text" id="stem_utm_campaign" name="stem_utm_campaign" value="<?php echo esc_attr( $utm ); ?>" placeholder="issue01">
					<p class="description">If set, utm_source, utm_medium and utm_campaign are added to every link that does not already have them.</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="stem_html">Email HTML</label></th>
				<td>
					<textarea id="stem_html" name="stem_html" rows="24" class="large-text code" spellcheck="false" style="font-family:Consolas,Menlo,monospace;font-size:12px;white-space:pre;overflow:auto;"><?php echo esc_textarea( $html ); ?></textarea>
					<p>
						<?php if ( '' !== $starter ) : ?>
							<button type="button" class="button" id="stem_load_starter">Load starter template</button>
						<?php endif; ?>
					</p>
					<p class="description">
						Use <code>{{ unsubscribe }}</code> for the unsubscribe link and <code>{{ mirror }}</code> for "View in browser". Both sending routes fill them.
						<code>{{ contact.FIRSTNAME }}</code> inserts the first name.
					</p>
				</td>
			</tr>
		</table>
		<?php if ( '' !== $starter ) : ?>
			<script>
			( function () {
				var starter = <?php echo wp_json_encode( $starter ); ?>;
				var button = document.getElementById( 'stem_load_starter' );
				var field = document.getElementById( 'stem_html' );
				if ( ! button || ! field ) { return; }
				button.addEventListener( 'click', function () {
					if ( field.value.trim() !== '' && ! window.confirm( 'Replace the current HTML with the starter template?' ) ) { return; }
					field.value = starter;
				} );
			} )();
			</script>
			<?php
		endif;
	}

	public static function box_send( $post ) {
		$status   = self::status( $post->ID );
		$driver   = STEM_Senders::for_issue( $post->ID );
		$schedule = (string) get_post_meta( $post->ID, '_stem_schedule', true );
		$labels   = array(
			'draft'     => 'Not sent',
			'scheduled' => 'Scheduled',
			'sending'   => 'Sending',
			'sent'      => 'Sent',
		);

		echo '<p><strong>Status:</strong> ' . esc_html( $labels[ $status ] );
		$scheduled_for = (int) get_post_meta( $post->ID, '_stem_scheduled_for', true );
		if ( 'scheduled' === $status && $scheduled_for ) {
			echo ' for ' . esc_html( wp_date( 'D j M Y H:i', $scheduled_for ) );
		}
		echo '<br><strong>Sending route:</strong> ' . esc_html( $driver->label() );
		echo '<br><strong>Audience:</strong> ';
		if ( STEM_Audience::selection_active() ) {
			echo '<span style="color:#996800">only the ' . esc_html( number_format( count( STEM_Audience::selected_set() ) ) ) . ' customers ticked on the <a href="' . esc_url( admin_url( 'admin.php?page=stem-audience' ) ) . '">Audience page</a></span>';
		} else {
			echo 'everyone eligible';
		}
		echo '</p>';

		if ( in_array( $status, array( 'draft', 'scheduled' ), true ) ) {
			echo '<p><label for="stem_schedule"><strong>Send time</strong> (' . esc_html( wp_timezone_string() ) . ')</label><br>';
			echo '<input type="datetime-local" id="stem_schedule" name="stem_schedule" style="width:100%" value="' . esc_attr( '' !== $schedule ? $schedule : self::default_schedule() ) . '"></p>';
		}

		if ( 'auto-draft' === $post->post_status ) {
			echo '<p class="description">Save the issue first. The test and send buttons appear after that.</p>';
			return;
		}

		$stats = $driver->stats_rows( $post->ID );
		if ( $stats ) {
			echo '<table class="widefat striped" style="margin-bottom:12px"><tbody>';
			foreach ( $stats as $label => $value ) {
				echo '<tr><td>' . esc_html( $label ) . '</td><td>' . esc_html( $value ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		$buttons = array(
			array( 'preview', 'Preview', '', true ),
		);
		if ( in_array( $status, array( 'draft', 'scheduled' ), true ) ) {
			$buttons[] = array( 'dryrun', 'Dry run (checks only)', '', false );
			$buttons[] = array( 'test', 'Send test', '', false );
			$buttons[] = array( 'schedule', 'scheduled' === $status ? 'Reschedule' : 'Schedule', 'Schedule this issue for the saved send time?', false );
		}
		if ( 'draft' === $status ) {
			$buttons[] = array( 'send', 'Send now', 'Send this issue to the whole audience now? This cannot be undone.', false );
		}
		if ( 'scheduled' === $status ) {
			$buttons[] = array( 'cancel', 'Cancel schedule', 'Cancel the scheduled send?', false );
		}
		if ( 'sending' === $status ) {
			$buttons[] = array( 'cancel', 'Stop sending', 'Stop sending? Emails still waiting in the queue will not be sent.', false );
		}
		if ( 'brevo' === $driver->id() && get_post_meta( $post->ID, '_stem_campaign_id', true ) ) {
			$buttons[] = array( 'stats', 'Refresh stats', '', false );
		}

		echo '<p>';
		foreach ( $buttons as $button ) {
			printf(
				'<a class="button%s" style="margin:0 4px 6px 0" href="%s"%s%s>%s</a>',
				'send' === $button[0] ? ' button-primary' : '',
				esc_url( self::action_url( $post->ID, $button[0] ) ),
				$button[3] ? ' target="_blank" rel="noopener"' : '',
				'' !== $button[2] ? ' onclick="return confirm(' . esc_attr( wp_json_encode( $button[2] ) ) . ');"' : '',
				esc_html( $button[1] )
			);
		}
		echo '</p>';
		echo '<p class="description">Buttons use the last saved version. Save your changes first.</p>';
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=stem-logs&issue_id=' . $post->ID ) ) . '">View logs for this issue</a></p>';
	}

	public static function action_url( $issue_id, $do ) {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=stem_issue_action&do=' . $do . '&issue=' . (int) $issue_id ),
			'stem_issue_' . (int) $issue_id
		);
	}

	public static function save( $post_id ) {
		if ( ! isset( $_POST['stem_issue_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['stem_issue_nonce'] ), 'stem_save_issue' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$subject = isset( $_POST['stem_subject'] ) ? sanitize_text_field( wp_unslash( $_POST['stem_subject'] ) ) : '';
		$preview = isset( $_POST['stem_preview'] ) ? sanitize_text_field( wp_unslash( $_POST['stem_preview'] ) ) : '';
		$utm     = isset( $_POST['stem_utm_campaign'] ) ? preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) wp_unslash( $_POST['stem_utm_campaign'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// Email HTML is stored as written: only administrators can reach this, and filtering would break the markup.
		$html = isset( $_POST['stem_html'] ) ? (string) wp_unslash( $_POST['stem_html'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		update_post_meta( $post_id, '_stem_subject', wp_slash( $subject ) );
		update_post_meta( $post_id, '_stem_preview', wp_slash( $preview ) );
		update_post_meta( $post_id, '_stem_utm_campaign', $utm );
		update_post_meta( $post_id, '_stem_html', wp_slash( $html ) );

		if ( isset( $_POST['stem_schedule'] ) ) {
			$schedule = sanitize_text_field( wp_unslash( $_POST['stem_schedule'] ) );
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $schedule ) ) {
				update_post_meta( $post_id, '_stem_schedule', $schedule );
			}
		}
	}

	// ------------------------------------------------------------------
	// Actions
	// ------------------------------------------------------------------

	public static function handle_action() {
		$issue_id = isset( $_GET['issue'] ) ? absint( $_GET['issue'] ) : 0;
		$do       = isset( $_GET['do'] ) ? sanitize_key( $_GET['do'] ) : '';

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to do this.', 403 );
		}
		check_admin_referer( 'stem_issue_' . $issue_id );

		$post = get_post( $issue_id );
		if ( ! $post || self::POST_TYPE !== $post->post_type || 'trash' === $post->post_status ) {
			wp_die( 'Issue not found.', 404 );
		}

		if ( 'preview' === $do ) {
			self::output_preview( $issue_id );
		}

		$driver = STEM_Senders::for_issue( $issue_id );
		$status = self::status( $issue_id );

		switch ( $do ) {
			case 'dryrun':
				self::dry_run( $issue_id );
				break;

			case 'test':
				$emails = STEM_Settings::test_emails();
				$errors = STEM_Checks::blocking( STEM_Checks::run( $issue_id, false ), true );
				if ( ! $emails ) {
					$errors[] = 'No test recipients. Add them under Newsletter → Settings.';
				}
				if ( $errors ) {
					self::notice_errors( 'Test not sent.', $errors );
					break;
				}
				self::notice_result( $driver->send_test( $issue_id, $emails ) );
				break;

			case 'schedule':
			case 'send':
				if ( in_array( $status, array( 'sending', 'sent' ), true ) || ( 'send' === $do && 'draft' !== $status ) ) {
					STEM_Admin::notice( 'error', 'This issue is already ' . $status . '.' );
					break;
				}
				$errors = STEM_Checks::blocking( STEM_Checks::run( $issue_id, true ) );
				if ( $errors ) {
					self::notice_errors( 'Not sent. Fix these first:', $errors );
					STEM_Logger::log( 'warning', 'campaign', 'Send blocked by pre-send checks.', array( 'issue_id' => $issue_id, 'context' => $errors ) );
					break;
				}
				if ( 'send' === $do ) {
					self::notice_result( $driver->send_now( $issue_id ) );
					break;
				}
				$when = DateTime::createFromFormat( 'Y-m-d\TH:i', (string) get_post_meta( $issue_id, '_stem_schedule', true ), wp_timezone() );
				if ( ! $when ) {
					STEM_Admin::notice( 'error', 'Set a send time, save the issue, then schedule it.' );
					break;
				}
				if ( $when->getTimestamp() < time() + 5 * MINUTE_IN_SECONDS ) {
					STEM_Admin::notice( 'error', 'The send time must be at least 5 minutes from now.' );
					break;
				}
				$result = $driver->schedule( $issue_id, $when );
				if ( $result['ok'] ) {
					update_post_meta( $issue_id, '_stem_scheduled_for', $when->getTimestamp() );
				}
				self::notice_result( $result );
				break;

			case 'cancel':
				self::notice_result( $driver->cancel( $issue_id ) );
				break;

			case 'stats':
				self::notice_result( $driver->refresh_stats( $issue_id ) );
				break;

			default:
				STEM_Admin::notice( 'error', 'Unknown action.' );
		}

		wp_safe_redirect( get_edit_post_link( $issue_id, 'url' ) );
		exit;
	}

	private static function dry_run( $issue_id ) {
		$results = STEM_Checks::run( $issue_id, true );
		$errors  = 0;
		$lines   = array();
		foreach ( $results as $result ) {
			if ( 'error' === $result['level'] ) {
				$errors++;
			}
			$type = 'ok' === $result['level'] ? 'success' : $result['level'];
			STEM_Admin::notice( $type, 'Dry run — ' . $result['msg'] );
			$lines[] = strtoupper( $result['level'] ) . ': ' . $result['msg'];
		}
		$summary = $errors
			? sprintf( 'Dry run finished: %d problem(s) block sending. Nothing was sent.', $errors )
			: 'Dry run finished: no blocking problems. Nothing was sent.';
		STEM_Admin::notice( $errors ? 'error' : 'success', $summary );
		STEM_Logger::log( $errors ? 'warning' : 'info', 'dryrun', $summary, array( 'issue_id' => $issue_id, 'context' => $lines ) );
	}

	private static function output_preview( $issue_id ) {
		$html = self::render_html( $issue_id );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( "Content-Security-Policy: sandbox allow-popups; script-src 'none'" );
		echo '' !== $html ? $html : '<p>This issue has no HTML yet.</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- email HTML authored by an administrator, served sandboxed.
		exit;
	}

	private static function notice_result( array $result ) {
		STEM_Admin::notice( $result['ok'] ? 'success' : 'error', $result['message'] );
	}

	private static function notice_errors( $intro, array $errors ) {
		STEM_Admin::notice( 'error', $intro . ' ' . implode( ' ', $errors ) );
	}

	// ------------------------------------------------------------------
	// List table
	// ------------------------------------------------------------------

	public static function columns( $columns ) {
		$date = isset( $columns['date'] ) ? $columns['date'] : null;
		unset( $columns['date'] );
		$columns['stem_subject'] = 'Subject';
		$columns['stem_status']  = 'Send status';
		if ( null !== $date ) {
			$columns['date'] = $date;
		}
		return $columns;
	}

	public static function column( $column, $post_id ) {
		if ( 'stem_subject' === $column ) {
			echo esc_html( (string) get_post_meta( $post_id, '_stem_subject', true ) );
		}
		if ( 'stem_status' === $column ) {
			$status = self::status( $post_id );
			echo esc_html( 'draft' === $status ? 'Not sent' : ucfirst( $status ) );
			$scheduled_for = (int) get_post_meta( $post_id, '_stem_scheduled_for', true );
			if ( 'scheduled' === $status && $scheduled_for ) {
				echo '<br>' . esc_html( wp_date( 'D j M Y H:i', $scheduled_for ) );
			}
		}
	}
}
