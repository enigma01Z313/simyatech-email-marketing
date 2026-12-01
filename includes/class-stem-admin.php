<?php
/**
 * Admin screens: Overview (audience + connection), Logs and Settings.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class STEM_Admin {

	const CAP = 'manage_options';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 9 );
		add_action( 'admin_menu', array( __CLASS__, 'menu_late' ), 11 );
		add_action( 'admin_notices', array( __CLASS__, 'render_notices' ) );
		add_action( 'admin_init', array( 'STEM_Queue', 'ensure_cron' ) );

		foreach ( array( 'save_settings', 'save_audience', 'test_connection', 'register_webhook', 'sync', 'clear_logs', 'run_queue' ) as $action ) {
			add_action( 'admin_post_stem_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
	}

	public static function menu() {
		add_menu_page( 'Newsletter', 'Newsletter', self::CAP, 'stem', array( __CLASS__, 'page_overview' ), 'dashicons-email-alt', 26 );
		add_submenu_page( 'stem', 'Newsletter overview', 'Overview', self::CAP, 'stem', array( __CLASS__, 'page_overview' ) );
	}

	public static function menu_late() {
		add_submenu_page( 'stem', 'Newsletter audience', 'Audience', self::CAP, 'stem-audience', array( __CLASS__, 'page_audience' ) );
		add_submenu_page( 'stem', 'Newsletter logs', 'Logs', self::CAP, 'stem-logs', array( __CLASS__, 'page_logs' ) );
		add_submenu_page( 'stem', 'Newsletter settings', 'Settings', self::CAP, 'stem-settings', array( __CLASS__, 'page_settings' ) );
	}

	// ------------------------------------------------------------------
	// Notices
	// ------------------------------------------------------------------

	/**
	 * @param string $type success | warning | error | info.
	 */
	public static function notice( $type, $message ) {
		$key       = 'stem_notices_' . get_current_user_id();
		$notices   = get_transient( $key );
		$notices   = is_array( $notices ) ? $notices : array();
		$notices[] = array( $type, (string) $message );
		set_transient( $key, $notices, 5 * MINUTE_IN_SECONDS );
	}

	public static function render_notices() {
		$key     = 'stem_notices_' . get_current_user_id();
		$notices = get_transient( $key );
		if ( ! is_array( $notices ) || ! $notices ) {
			return;
		}
		delete_transient( $key );
		foreach ( $notices as $notice ) {
			$type = in_array( $notice[0], array( 'success', 'warning', 'error', 'info' ), true ) ? $notice[0] : 'info';
			echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $notice[1] ) . '</p></div>';
		}
	}

	private static function guard( $nonce_action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'You are not allowed to do this.', 403 );
		}
		check_admin_referer( $nonce_action );
	}

	private static function back( $page = 'stem' ) {
		wp_safe_redirect( admin_url( 'admin.php?page=' . $page ) );
		exit;
	}

	private static function action_button( $action, $label, $class = 'button', $confirm = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 6px 6px 0">';
		echo '<input type="hidden" name="action" value="' . esc_attr( 'stem_' . $action ) . '">';
		wp_nonce_field( 'stem_' . $action );
		echo '<button type="submit" class="' . esc_attr( $class ) . '"' . ( '' !== $confirm ? ' onclick="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');"' : '' ) . '>' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	// ------------------------------------------------------------------
	// Overview
	// ------------------------------------------------------------------

	public static function page_overview() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$driver    = STEM_Senders::current();
		$audience  = STEM_Audience::get_customers();
		$stats     = $audience['stats'];
		$last_sync = get_option( 'stem_last_sync' );
		$problems  = $driver->config_errors();
		if ( ! is_email( (string) STEM_Settings::get( 'sender_email' ) ) ) {
			$problems[] = 'Sender email is not set.';
		}
		?>
		<div class="wrap">
			<h1>Newsletter</h1>

			<h2>Sending route</h2>
			<p><strong><?php echo esc_html( $driver->label() ); ?></strong> — <a href="<?php echo esc_url( admin_url( 'admin.php?page=stem-settings' ) ); ?>">change in Settings</a></p>
			<?php if ( $problems ) : ?>
				<ul style="list-style:disc;margin-left:20px;color:#b32d2e">
					<?php foreach ( $problems as $problem ) : ?>
						<li><?php echo esc_html( $problem ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php else : ?>
				<p>Configuration looks complete.</p>
			<?php endif; ?>

			<?php if ( 'brevo' === $driver->id() ) : ?>
				<?php self::action_button( 'test_connection', 'Test Brevo connection' ); ?>
			<?php else : ?>
				<p>
					SMTP plugin: <strong><?php echo STEM_Sender_WPMail::smtp_plugin_detected() ? 'detected' : 'not detected'; ?></strong>.
					Rate limit: <strong><?php echo esc_html( number_format( (int) STEM_Settings::get( 'rate_per_hour' ) ) ); ?></strong> emails/hour.
					<?php if ( (int) get_option( 'stem_queue_paused_until', 0 ) > time() ) : ?>
						<span style="color:#b32d2e">The queue is paused after repeated failures until <?php echo esc_html( wp_date( 'H:i', (int) get_option( 'stem_queue_paused_until' ) ) ); ?>.</span>
					<?php endif; ?>
				</p>
				<?php self::action_button( 'run_queue', 'Run the send queue now' ); ?>
			<?php endif; ?>

			<h2>Audience: Bookly customers</h2>
			<?php if ( ! $stats['available'] ) : ?>
				<p style="color:#b32d2e">The Bookly customers table (<code><?php echo esc_html( STEM_Audience::bookly_table() ); ?></code>) was not found. Is Bookly installed and active?</p>
			<?php else : ?>
				<table class="widefat striped" style="max-width:520px">
					<tbody>
						<tr><td>Customers in Bookly</td><td><?php echo esc_html( number_format( $stats['rows'] ) ); ?></td></tr>
						<tr><td>Without an email address</td><td><?php echo esc_html( number_format( $stats['no_email'] ) ); ?></td></tr>
						<tr><td>Invalid email address</td><td><?php echo esc_html( number_format( $stats['invalid'] ) ); ?></td></tr>
						<tr><td>Duplicate email address</td><td><?php echo esc_html( number_format( $stats['duplicates'] ) ); ?></td></tr>
						<tr><td>Banned (Ban Bookly Customers plugin)</td><td><?php echo esc_html( number_format( $stats['banned'] ) ); ?></td></tr>
						<tr><td>Unsubscribed / bounced / complained (suppressed)</td><td><?php echo esc_html( number_format( $stats['suppressed'] ) ); ?></td></tr>
						<?php if ( ! empty( $stats['selection'] ) ) : ?>
							<tr><td>Not selected on the Audience page</td><td><?php echo esc_html( number_format( $stats['not_selected'] ) ); ?></td></tr>
						<?php endif; ?>
						<tr><td><strong>Will receive the newsletter</strong></td><td><strong><?php echo esc_html( number_format( $stats['eligible'] ) ); ?></strong></td></tr>
					</tbody>
				</table>
				<?php if ( ! empty( $stats['selection'] ) ) : ?>
					<p style="color:#996800"><strong>Limited audience is on:</strong> sends and Brevo syncs only include the customers ticked on the <a href="<?php echo esc_url( admin_url( 'admin.php?page=stem-audience' ) ); ?>">Audience page</a>.</p>
				<?php else : ?>
					<p>To try a send on a few people first, pick them on the <a href="<?php echo esc_url( admin_url( 'admin.php?page=stem-audience' ) ); ?>">Audience page</a>.</p>
				<?php endif; ?>
				<p class="description">Suppression list: <?php echo esc_html( number_format( STEM_Audience::suppressed_count() ) ); ?> addresses in total.</p>

				<h2>Banned customers</h2>
				<?php $ban_rules = STEM_Bans::rules(); ?>
				<?php if ( ! $ban_rules['available'] ) : ?>
					<p style="color:#b32d2e">The Ban Bookly Customers plugin was not detected (table <code><?php echo esc_html( STEM_Bans::ban_table() ); ?></code> is missing), so no customers are skipped as banned.</p>
				<?php else : ?>
					<p>
						Ban list in use: <strong><?php echo esc_html( number_format( count( $ban_rules['list'] ) ) ); ?></strong> rows
						(<?php echo esc_html( number_format( $ban_rules['email_rules'] ) ); ?> emails, <?php echo esc_html( number_format( $ban_rules['phone_rules'] ) ); ?> phone numbers<?php echo $ban_rules['unknown_rules'] ? ', ' . esc_html( number_format( $ban_rules['unknown_rules'] ) ) . ' not readable' : ''; ?>)<?php echo STEM_Settings::get( 'ban_include_excluded' ) ? ', including the "Excluded Customers" list' : ''; ?>.
						They exclude <strong><?php echo esc_html( number_format( $stats['banned'] ) ); ?></strong> Bookly customer email addresses from the newsletter.
						<?php if ( $stats['banned_no_email'] ) : ?>
							Another <?php echo esc_html( number_format( $stats['banned_no_email'] ) ); ?> banned Bookly records have no email address, so there is nothing to send to them.
						<?php endif; ?>
					</p>

					<table class="widefat striped" style="max-width:980px">
						<thead><tr><th style="width:40px">#</th><th style="width:80px">List</th><th style="width:70px">Type</th><th style="width:220px">Value</th><th style="width:90px">Bookly records</th><th>Matched customers</th></tr></thead>
						<tbody>
							<?php foreach ( $audience['ban_rules'] as $rule_index => $rule ) : ?>
								<tr>
									<td><?php echo (int) $rule_index + 1; ?></td>
									<td><?php echo esc_html( $rule['source'] ); ?></td>
									<td><?php echo esc_html( $rule['kind'] ); ?></td>
									<td style="word-break:break-all"><?php echo esc_html( $rule['value'] ); ?></td>
									<td><?php echo esc_html( number_format( $rule['matches'] ) ); ?></td>
									<td>
										<?php if ( 'unknown' === $rule['kind'] ) : ?>
											<span style="color:#b32d2e">Not an email and has no digits, so it cannot be matched.</span>
										<?php elseif ( ! $rule['matches'] ) : ?>
											<span style="color:#996800">No Bookly customer has this <?php echo esc_html( $rule['kind'] ); ?>.</span>
										<?php else : ?>
											<?php echo esc_html( implode( '; ', $rule['customers'] ) ); ?>
											<?php if ( $rule['matches'] > count( $rule['customers'] ) ) : ?>
												… and <?php echo esc_html( number_format( $rule['matches'] - count( $rule['customers'] ) ) ); ?> more
											<?php endif; ?>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>

					<?php if ( $audience['banned'] ) : ?>
						<details style="margin-top:10px">
							<summary>Show the<?php echo esc_html( number_format( count( $audience['banned'] ) ) ); ?> excluded addresses</summary>
							<table class="widefat striped" style="max-width:720px;margin-top:8px">
								<thead><tr><th>Email</th><th>Why</th></tr></thead>
								<tbody>
									<?php foreach ( $audience['banned'] as $banned_email => $ban_reason ) : ?>
										<tr><td><?php echo esc_html( $banned_email ); ?></td><td><?php echo esc_html( $ban_reason ); ?></td></tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						</details>
					<?php endif; ?>
				<?php endif; ?>
			<?php endif; ?>

			<?php if ( 'brevo' === $driver->id() ) : ?>
				<p>
					Brevo sends to its own contact list, so Bookly customers must be copied there before each send.
					<?php if ( is_array( $last_sync ) ) : ?>
						Last sync: <?php echo esc_html( wp_date( 'D j M Y H:i', (int) $last_sync['time'] ) ); ?> (<?php echo esc_html( number_format( (int) $last_sync['count'] ) ); ?> contacts).
					<?php else : ?>
						Not synced yet.
					<?php endif; ?>
				</p>
				<?php self::action_button( 'sync', 'Sync Bookly customers to Brevo', 'button button-primary' ); ?>

				<h2>Brevo webhook</h2>
				<p>The webhook tells this site about unsubscribes, bounces and complaints, so those addresses are never synced again.</p>
				<p><code style="word-break:break-all"><?php echo esc_html( STEM_Webhook::url() ); ?></code></p>
				<p>Status: <strong><?php echo STEM_Settings::get( 'webhook_id' ) ? 'registered (#' . (int) STEM_Settings::get( 'webhook_id' ) . ')' : 'not registered'; ?></strong></p>
				<?php self::action_button( 'register_webhook', STEM_Settings::get( 'webhook_id' ) ? 'Update webhook in Brevo' : 'Register webhook in Brevo' ); ?>
			<?php else : ?>
				<p>With the WordPress mailer, recipients are read from Bookly at the moment a send starts. No sync is needed.</p>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function handle_test_connection() {
		self::guard( 'stem_test_connection' );
		$account = STEM_Brevo_Client::request( 'GET', '/account' );
		if ( ! $account['ok'] ) {
			self::notice( 'error', 'Brevo connection failed: ' . $account['error'] );
			self::back();
		}
		$company = isset( $account['body']['companyName'] ) ? $account['body']['companyName'] : '';
		$email   = isset( $account['body']['email'] ) ? $account['body']['email'] : '';
		self::notice( 'success', sprintf( 'Connected to Brevo account: %s', trim( $company . ' ' . $email ) ) );

		$domain = STEM_Settings::sending_domain();
		if ( '' !== $domain ) {
			$status = STEM_Sender_Brevo::domain_status( $domain );
			if ( null === $status ) {
				self::notice( 'warning', sprintf( 'Could not find %s among the domains in this Brevo account.', $domain ) );
			} elseif ( $status ) {
				self::notice( 'success', sprintf( '%s is authenticated in Brevo.', $domain ) );
			} else {
				self::notice( 'error', sprintf( '%s is in Brevo but not authenticated yet. Finish the DNS setup before sending.', $domain ) );
			}
		}
		delete_transient( 'stem_brevo_lists' );
		self::back();
	}

	public static function handle_register_webhook() {
		self::guard( 'stem_register_webhook' );
		$events = array( 'unsubscribed', 'hardBounce', 'softBounce', 'spam' );
		if ( STEM_Settings::get( 'log_delivered' ) ) {
			$events[] = 'delivered';
		}
		$webhook_id = (int) STEM_Settings::get( 'webhook_id' );
		$response   = null;

		if ( $webhook_id ) {
			$response = STEM_Brevo_Client::request( 'PUT', '/webhooks/' . $webhook_id, array( 'url' => STEM_Webhook::url(), 'events' => $events ) );
			if ( ! $response['ok'] && 404 === $response['code'] ) {
				$webhook_id = 0;
			}
		}
		if ( ! $webhook_id ) {
			$response = STEM_Brevo_Client::request(
				'POST',
				'/webhooks',
				array(
					'url'         => STEM_Webhook::url(),
					'description' => 'Simyatech Email Marketing',
					'events'      => $events,
					'type'        => 'marketing',
				)
			);
			if ( $response['ok'] && ! empty( $response['body']['id'] ) ) {
				STEM_Settings::update( array( 'webhook_id' => (int) $response['body']['id'] ) );
			}
		}

		if ( $response['ok'] ) {
			self::notice( 'success', 'Webhook saved in Brevo for: ' . implode( ', ', $events ) . '.' );
		} else {
			self::notice( 'error', 'Brevo did not accept the webhook: ' . $response['error'] );
		}
		self::back();
	}

	public static function handle_sync() {
		self::guard( 'stem_sync' );
		$result = STEM_Audience::sync();
		self::notice( $result['ok'] ? 'success' : 'error', $result['message'] );
		self::back();
	}

	public static function handle_run_queue() {
		self::guard( 'stem_run_queue' );
		delete_option( 'stem_queue_paused_until' );
		STEM_Queue::process();
		self::notice( 'success', 'Queue run finished. See Logs for the result of each email.' );
		self::back();
	}

	// ------------------------------------------------------------------
	// Audience selection
	// ------------------------------------------------------------------

	public static function page_audience() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$data     = STEM_Audience::get_customers();
		$selected = STEM_Audience::selected_set();
		$active   = STEM_Audience::selection_active();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$search = isset( $_GET['s'] ) ? strtolower( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : '';
		$view   = isset( $_GET['view'] ) ? sanitize_key( $_GET['view'] ) : 'all';
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable

		$selected_eligible = 0;
		$rows              = array();
		foreach ( $data['all_contacts'] as $contact ) {
			$is_selected = isset( $selected[ $contact['email'] ] );
			if ( $is_selected ) {
				$selected_eligible++;
			}
			if ( ( 'selected' === $view && ! $is_selected ) || ( 'unselected' === $view && $is_selected ) ) {
				continue;
			}
			$name = trim( $contact['first_name'] . ' ' . $contact['last_name'] );
			if ( '' !== $search && false === strpos( $contact['email'], $search ) && false === strpos( strtolower( $name ), $search ) ) {
				continue;
			}
			$rows[] = array( $contact['email'], $name, $is_selected );
		}

		$per_page = 100;
		$total    = count( $rows );
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		$page     = min( $page, $pages );
		$rows     = array_slice( $rows, ( $page - 1 ) * $per_page, $per_page );
		$base     = add_query_arg(
			array_filter(
				array(
					'page' => 'stem-audience',
					's'    => $search,
					'view' => 'all' === $view ? '' : $view,
				)
			),
			admin_url( 'admin.php' )
		);
		?>
		<div class="wrap">
			<h1>Newsletter audience</h1>
			<p>
				Choose who a send or a Brevo sync includes. Use this to try the newsletter on a few customers before sending to everyone.
				Banned, unsubscribed and invalid addresses are never listed here because they are never emailed.
			</p>
			<?php if ( ! $data['stats']['available'] ) : ?>
				<p style="color:#b32d2e">The Bookly customers table was not found. Is Bookly installed and active?</p>
			<?php endif; ?>

			<form method="get" style="margin:12px 0">
				<input type="hidden" name="page" value="stem-audience">
				<select name="view">
					<option value="all" <?php selected( $view, 'all' ); ?>>All customers</option>
					<option value="selected" <?php selected( $view, 'selected' ); ?>>Selected only</option>
					<option value="unselected" <?php selected( $view, 'unselected' ); ?>>Not selected only</option>
				</select>
				<input type="search" name="s" placeholder="Name or email" value="<?php echo esc_attr( $search ); ?>">
				<button class="button">Filter</button>
				<a class="button-link" style="margin-left:8px" href="<?php echo esc_url( admin_url( 'admin.php?page=stem-audience' ) ); ?>">Reset</a>
			</form>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="stem_save_audience">
				<input type="hidden" name="return" value="<?php echo esc_attr( add_query_arg( 'paged', $page, $base ) ); ?>">
				<?php wp_nonce_field( 'stem_save_audience' ); ?>

				<div style="background:#fff;border:1px solid #c3c4c7;padding:12px 16px;max-width:860px;margin-bottom:12px">
					<label style="display:block;margin-bottom:6px">
						<input type="radio" name="audience_mode" value="all" <?php checked( ! $active ); ?>>
						<strong>Everyone</strong> — all <?php echo esc_html( number_format( count( $data['all_contacts'] ) ) ); ?> eligible customers (the ticks below are ignored)
					</label>
					<label style="display:block">
						<input type="radio" name="audience_mode" value="selected" <?php checked( $active ); ?>>
						<strong>Only the ticked customers</strong> — currently <?php echo esc_html( number_format( $selected_eligible ) ); ?> selected
					</label>
				</div>

				<p>
					<button class="button button-primary" name="op" value="save">Save</button>
					<button class="button" name="op" value="select_all" onclick="return confirm('Tick every eligible customer? You can then untick the ones to leave out.');">Tick everyone</button>
					<button class="button" name="op" value="clear" onclick="return confirm('Untick every customer?');">Untick everyone</button>
					<span class="description" style="margin-left:8px">"Save" stores the mode and the ticks on this page. Ticks on other pages are kept.</span>
				</p>

				<table class="widefat striped" style="max-width:860px">
					<thead>
						<tr>
							<td style="width:30px"><input type="checkbox" id="stem_toggle_all" title="Tick or untick everyone on this page"></td>
							<th>Email</th>
							<th>Name</th>
						</tr>
					</thead>
					<tbody>
					<?php if ( ! $rows ) : ?>
						<tr><td colspan="3">No customers match.</td></tr>
					<?php endif; ?>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<td>
								<input type="hidden" name="visible[]" value="<?php echo esc_attr( $row[0] ); ?>">
								<input type="checkbox" class="stem-pick" name="picked[]" value="<?php echo esc_attr( $row[0] ); ?>" <?php checked( $row[2] ); ?>>
							</td>
							<td><?php echo esc_html( $row[0] ); ?></td>
							<td><?php echo esc_html( $row[1] ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>

				<p>
					<button class="button button-primary" name="op" value="save">Save</button>
					<span style="margin-left:12px">
						<?php echo esc_html( number_format( $total ) ); ?> customers shown.
						<?php if ( $page > 1 ) : ?>
							<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $page - 1, $base ) ); ?>">&larr; Previous</a>
						<?php endif; ?>
						Page <?php echo (int) $page; ?> of <?php echo (int) $pages; ?>
						<?php if ( $page < $pages ) : ?>
							<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $page + 1, $base ) ); ?>">Next &rarr;</a>
						<?php endif; ?>
					</span>
				</p>
				<p class="description">Save before moving to another page, or the ticks you changed on this page are lost.</p>
			</form>
			<script>
			( function () {
				var toggle = document.getElementById( 'stem_toggle_all' );
				if ( ! toggle ) { return; }
				toggle.addEventListener( 'change', function () {
					document.querySelectorAll( '.stem-pick' ).forEach( function ( box ) { box.checked = toggle.checked; } );
				} );
			} )();
			</script>
		</div>
		<?php
	}

	public static function handle_save_audience() {
		self::guard( 'stem_save_audience' );
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().

		$op   = isset( $post['op'] ) ? sanitize_key( $post['op'] ) : 'save';
		$mode = isset( $post['audience_mode'] ) && 'selected' === $post['audience_mode'] ? 'selected' : 'all';
		STEM_Settings::update( array( 'audience_mode' => $mode ) );

		$selected = STEM_Audience::selected_set();
		if ( 'select_all' === $op ) {
			$data     = STEM_Audience::get_customers();
			$selected = array();
			foreach ( $data['all_contacts'] as $contact ) {
				$selected[ $contact['email'] ] = true;
			}
		} elseif ( 'clear' === $op ) {
			$selected = array();
		} else {
			$visible = isset( $post['visible'] ) && is_array( $post['visible'] ) ? array_map( 'strtolower', array_map( 'strval', $post['visible'] ) ) : array();
			$picked  = isset( $post['picked'] ) && is_array( $post['picked'] ) ? array_map( 'strtolower', array_map( 'strval', $post['picked'] ) ) : array();
			foreach ( $visible as $email ) {
				unset( $selected[ $email ] );
			}
			foreach ( array_intersect( $picked, $visible ) as $email ) {
				$selected[ $email ] = true;
			}
		}
		STEM_Audience::save_selected( array_keys( $selected ) );

		$count = count( STEM_Audience::selected_set() );
		STEM_Logger::log(
			'info',
			'settings',
			sprintf( 'Audience saved by %s: %s, %d customers ticked.', wp_get_current_user()->user_login, 'selected' === $mode ? 'only ticked customers' : 'everyone', $count )
		);
		self::notice(
			'selected' === $mode ? 'warning' : 'success',
			'selected' === $mode
				? sprintf( 'Saved. Sends and Brevo syncs are now limited to the %d ticked customers.', $count )
				: 'Saved. Sends and Brevo syncs include everyone eligible.'
		);

		$return = isset( $post['return'] ) ? esc_url_raw( (string) $post['return'] ) : '';
		wp_safe_redirect( '' !== $return ? $return : admin_url( 'admin.php?page=stem-audience' ) );
		exit;
	}

	// ------------------------------------------------------------------
	// Logs
	// ------------------------------------------------------------------

	public static function page_logs() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$filters = array(
			'level'    => isset( $_GET['level'] ) ? sanitize_key( $_GET['level'] ) : '',
			'type'     => isset( $_GET['type'] ) ? sanitize_key( $_GET['type'] ) : '',
			'issue_id' => isset( $_GET['issue_id'] ) ? absint( $_GET['issue_id'] ) : 0,
			'search'   => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
		);
		$page    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		$per_page = 50;
		$data     = STEM_Logger::query( $filters, $page, $per_page );
		$pages    = max( 1, (int) ceil( $data['total'] / $per_page ) );
		$types    = array( 'send', 'test', 'campaign', 'dryrun', 'sync', 'unsubscribe', 'webhook', 'api', 'settings' );
		$base     = add_query_arg(
			array_filter(
				array(
					'page'     => 'stem-logs',
					'level'    => $filters['level'],
					'type'     => $filters['type'],
					'issue_id' => $filters['issue_id'],
					's'        => $filters['search'],
				)
			),
			admin_url( 'admin.php' )
		);
		$colors   = array(
			'error'   => '#b32d2e',
			'warning' => '#996800',
			'info'    => '#50575e',
		);
		?>
		<div class="wrap">
			<h1>Newsletter logs</h1>
			<form method="get" style="margin:12px 0">
				<input type="hidden" name="page" value="stem-logs">
				<select name="level">
					<option value="">All levels</option>
					<?php foreach ( array( 'info', 'warning', 'error' ) as $level ) : ?>
						<option value="<?php echo esc_attr( $level ); ?>" <?php selected( $filters['level'], $level ); ?>><?php echo esc_html( ucfirst( $level ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<select name="type">
					<option value="">All types</option>
					<?php foreach ( $types as $type ) : ?>
						<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $filters['type'], $type ); ?>><?php echo esc_html( $type ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="number" name="issue_id" min="0" placeholder="Issue ID" style="width:100px" value="<?php echo $filters['issue_id'] ? esc_attr( $filters['issue_id'] ) : ''; ?>">
				<input type="search" name="s" placeholder="Email or message" value="<?php echo esc_attr( $filters['search'] ); ?>">
				<button class="button">Filter</button>
				<a class="button-link" style="margin-left:8px" href="<?php echo esc_url( admin_url( 'admin.php?page=stem-logs' ) ); ?>">Reset</a>
			</form>

			<p><?php echo esc_html( number_format( $data['total'] ) ); ?> entries. Entries older than <?php echo (int) STEM_Settings::get( 'log_retention_days' ); ?> days are removed automatically.</p>

			<table class="widefat striped">
				<thead>
					<tr><th style="width:150px">Time</th><th style="width:70px">Level</th><th style="width:90px">Type</th><th style="width:70px">Issue</th><th style="width:220px">Email</th><th>Message</th></tr>
				</thead>
				<tbody>
				<?php if ( ! $data['rows'] ) : ?>
					<tr><td colspan="6">No log entries.</td></tr>
				<?php endif; ?>
				<?php foreach ( $data['rows'] as $row ) : ?>
					<tr>
						<td><?php echo esc_html( get_date_from_gmt( $row->created_at, 'Y-m-d H:i:s' ) ); ?></td>
						<td><strong style="color:<?php echo esc_attr( isset( $colors[ $row->level ] ) ? $colors[ $row->level ] : '#50575e' ); ?>"><?php echo esc_html( $row->level ); ?></strong></td>
						<td><?php echo esc_html( $row->type ); ?></td>
						<td>
							<?php if ( $row->issue_id ) : ?>
								<a href="<?php echo esc_url( (string) get_edit_post_link( (int) $row->issue_id, 'url' ) ); ?>">#<?php echo (int) $row->issue_id; ?></a>
							<?php endif; ?>
						</td>
						<td style="word-break:break-all"><?php echo esc_html( $row->email ); ?></td>
						<td>
							<?php echo esc_html( $row->message ); ?>
							<?php if ( null !== $row->context && '' !== $row->context && 'null' !== $row->context ) : ?>
								<details><summary>Details</summary><pre style="white-space:pre-wrap;word-break:break-all;max-height:320px;overflow:auto"><?php echo esc_html( $row->context ); ?></pre></details>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<p>
				<?php if ( $page > 1 ) : ?>
					<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $page - 1, $base ) ); ?>">&larr; Newer</a>
				<?php endif; ?>
				Page <?php echo (int) $page; ?> of <?php echo (int) $pages; ?>
				<?php if ( $page < $pages ) : ?>
					<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $page + 1, $base ) ); ?>">Older &rarr;</a>
				<?php endif; ?>
			</p>

			<?php self::action_button( 'clear_logs', 'Delete all logs', 'button button-link-delete', 'Delete every log entry? This cannot be undone.' ); ?>
		</div>
		<?php
	}

	public static function handle_clear_logs() {
		self::guard( 'stem_clear_logs' );
		STEM_Logger::clear();
		STEM_Logger::log( 'info', 'settings', 'Logs cleared by ' . wp_get_current_user()->user_login . '.' );
		self::notice( 'success', 'Logs deleted.' );
		self::back( 'stem-logs' );
	}

	// ------------------------------------------------------------------
	// Settings
	// ------------------------------------------------------------------

	/**
	 * @return array|null List id => label, or null when Brevo cannot be reached.
	 */
	private static function brevo_lists() {
		if ( '' === (string) STEM_Settings::get( 'api_key' ) ) {
			return null;
		}
		$lists = get_transient( 'stem_brevo_lists' );
		if ( is_array( $lists ) ) {
			return $lists;
		}
		$response = STEM_Brevo_Client::request( 'GET', '/contacts/lists', null, array( 'query' => array( 'limit' => '50', 'offset' => '0' ), 'quiet' => true ) );
		if ( ! $response['ok'] || ! isset( $response['body']['lists'] ) || ! is_array( $response['body']['lists'] ) ) {
			return null;
		}
		$lists = array();
		foreach ( $response['body']['lists'] as $list ) {
			if ( isset( $list['id'], $list['name'] ) ) {
				$count               = isset( $list['uniqueSubscribers'] ) ? ' — ' . number_format( (int) $list['uniqueSubscribers'] ) . ' contacts' : '';
				$lists[ $list['id'] ] = '#' . $list['id'] . ' ' . $list['name'] . $count;
			}
		}
		set_transient( 'stem_brevo_lists', $lists, 5 * MINUTE_IN_SECONDS );
		return $lists;
	}

	public static function page_settings() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$s          = STEM_Settings::all();
		$key        = (string) STEM_Settings::get( 'api_key' );
		$key_locked = defined( 'STEM_BREVO_API_KEY' ) && STEM_BREVO_API_KEY;
		$lists      = self::brevo_lists();
		$days       = array( 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' );
		?>
		<div class="wrap">
			<h1>Newsletter settings</h1>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="stem_save_settings">
				<?php wp_nonce_field( 'stem_save_settings' ); ?>

				<h2>Sending route</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Send through</th>
						<td>
							<?php foreach ( STEM_Senders::all() as $driver ) : ?>
								<label style="display:block;margin-bottom:6px">
									<input type="radio" name="provider" value="<?php echo esc_attr( $driver->id() ); ?>" <?php checked( STEM_Senders::current()->id(), $driver->id() ); ?>>
									<?php echo esc_html( $driver->label() ); ?>
								</label>
							<?php endforeach; ?>
							<p class="description">
								<strong>Brevo</strong>: Brevo sends the campaign and tracks opens, clicks, bounces and unsubscribes.<br>
								<strong>WordPress mailer</strong>: this site sends each email through your SMTP plugin (the same route Bookly notifications use), in a rate-limited background queue.
							</p>
						</td>
					</tr>
				</table>

				<h2>Sender</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="sender_name">From name</label></th>
						<td><input type="text" class="regular-text" id="sender_name" name="sender_name" value="<?php echo esc_attr( $s['sender_name'] ); ?>" placeholder="Daroon"></td>
					</tr>
					<tr>
						<th scope="row"><label for="sender_email">From email</label></th>
						<td>
							<input type="email" class="regular-text" id="sender_email" name="sender_email" value="<?php echo esc_attr( $s['sender_email'] ); ?>" placeholder="hello@news.example.com">
							<p class="description">With the WordPress mailer, your SMTP plugin may force its own From address.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="reply_to">Reply-to</label></th>
						<td><input type="email" class="regular-text" id="reply_to" name="reply_to" value="<?php echo esc_attr( $s['reply_to'] ); ?>" placeholder="hello@example.com"></td>
					</tr>
				</table>

				<h2>Test runs</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="test_emails">Test recipients</label></th>
						<td>
							<textarea id="test_emails" name="test_emails" rows="4" class="large-text code"><?php echo esc_textarea( $s['test_emails'] ); ?></textarea>
							<p class="description">One address per line. "Send test" on an issue sends only to these addresses.</p>
						</td>
					</tr>
				</table>

				<h2>Banned customers</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Ban Bookly Customers plugin</th>
						<td>
							<p>
								<?php if ( STEM_Bans::available() ) : ?>
									Detected. Customers on its ban list (by email or phone) never receive the newsletter.
								<?php else : ?>
									<span style="color:#b32d2e">Not detected: its table <code><?php echo esc_html( STEM_Bans::ban_table() ); ?></code> does not exist, so no customers are skipped as banned.</span>
								<?php endif; ?>
							</p>
							<label><input type="checkbox" name="ban_include_excluded" value="1" <?php checked( (int) $s['ban_include_excluded'], 1 ); ?>> Also skip customers on that plugin's "Excluded Customers" list</label>
						</td>
					</tr>
				</table>

				<h2>Weekly schedule</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Default send slot</th>
						<td>
							<select name="send_day">
								<?php foreach ( $days as $index => $day ) : ?>
									<option value="<?php echo (int) $index; ?>" <?php selected( (int) $s['send_day'], $index ); ?>><?php echo esc_html( $day ); ?></option>
								<?php endforeach; ?>
							</select>
							at <input type="time" name="send_time" value="<?php echo esc_attr( $s['send_time'] ); ?>">
							<p class="description">New issues are pre-filled with the next slot (site timezone: <?php echo esc_html( wp_timezone_string() ); ?>). You can change it per issue.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">UTM defaults</th>
						<td>
							source <input type="text" name="utm_source" value="<?php echo esc_attr( $s['utm_source'] ); ?>" style="width:140px">
							medium <input type="text" name="utm_medium" value="<?php echo esc_attr( $s['utm_medium'] ); ?>" style="width:140px">
						</td>
					</tr>
				</table>

				<h2>Brevo</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="api_key">API key</label></th>
						<td>
							<?php if ( $key_locked ) : ?>
								<p>Set in <code>wp-config.php</code> (<code>STEM_BREVO_API_KEY</code>).</p>
							<?php else : ?>
								<input type="password" class="regular-text" id="api_key" name="api_key" value="" autocomplete="new-password" placeholder="<?php echo '' !== $key ? esc_attr( 'Saved (ends in ' . substr( $key, -4 ) . ')' ) : 'xkeysib-…'; ?>">
								<p class="description">Leave empty to keep the saved key.
									<?php if ( '' !== $key ) : ?>
										<label><input type="checkbox" name="api_key_remove" value="1"> Remove the saved key</label>
									<?php endif; ?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sending_domain">Sending domain</label></th>
						<td>
							<input type="text" class="regular-text" id="sending_domain" name="sending_domain" value="<?php echo esc_attr( $s['sending_domain'] ); ?>" placeholder="news.example.com">
							<p class="description">The domain authenticated in Brevo. Leave empty to use the domain of the From email. Sending is blocked while Brevo reports it as not authenticated.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="list_id">Contact list</label></th>
						<td>
							<?php if ( is_array( $lists ) && $lists ) : ?>
								<select id="list_id" name="list_id">
									<option value="0">— Select a list —</option>
									<?php foreach ( $lists as $id => $label ) : ?>
										<option value="<?php echo (int) $id; ?>" <?php selected( (int) $s['list_id'], (int) $id ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							<?php else : ?>
								<input type="number" min="0" id="list_id" name="list_id" value="<?php echo (int) $s['list_id']; ?>" style="width:120px">
								<p class="description">Brevo list ID. Save a working API key and this becomes a dropdown.</p>
							<?php endif; ?>
							<p class="description">Bookly customers are copied into this list, and campaigns are sent to it. Use a list created only for this newsletter.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Sync</th>
						<td><label><input type="checkbox" name="auto_sync" value="1" <?php checked( (int) $s['auto_sync'], 1 ); ?>> Copy Bookly customers to Brevo automatically once a day</label></td>
					</tr>
					<tr>
						<th scope="row">Webhook events</th>
						<td><label><input type="checkbox" name="log_delivered" value="1" <?php checked( (int) $s['log_delivered'], 1 ); ?>> Also log "delivered" events (one log line per recipient per issue)</label></td>
					</tr>
				</table>

				<h2>WordPress mailer</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="rate_per_hour">Emails per hour</label></th>
						<td>
							<input type="number" min="1" max="100000" id="rate_per_hour" name="rate_per_hour" value="<?php echo (int) $s['rate_per_hour']; ?>" style="width:120px">
							<p class="description">Stay below your mail provider's limit. Google Workspace allows about 2,000 recipients per day per account (about 80/hour), which is too low for a large list.</p>
						</td>
					</tr>
				</table>

				<h2>Logs</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="log_retention_days">Keep logs for</label></th>
						<td><input type="number" min="1" max="3650" id="log_retention_days" name="log_retention_days" value="<?php echo (int) $s['log_retention_days']; ?>" style="width:100px"> days</td>
					</tr>
				</table>

				<?php submit_button( 'Save settings' ); ?>
			</form>
		</div>
		<?php
	}

	public static function handle_save_settings() {
		self::guard( 'stem_save_settings' );

		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$text = function ( $key ) use ( $post ) {
			return isset( $post[ $key ] ) ? sanitize_text_field( (string) $post[ $key ] ) : '';
		};

		$provider = sanitize_key( $text( 'provider' ) );
		$values   = array(
			'provider'           => STEM_Senders::get( $provider ) ? $provider : 'brevo',
			'sender_name'        => $text( 'sender_name' ),
			'sender_email'       => sanitize_email( $text( 'sender_email' ) ),
			'reply_to'           => sanitize_email( $text( 'reply_to' ) ),
			'sending_domain'     => strtolower( preg_replace( '/[^A-Za-z0-9.\-]/', '', $text( 'sending_domain' ) ) ),
			'list_id'            => isset( $post['list_id'] ) ? absint( $post['list_id'] ) : 0,
			'test_emails'        => isset( $post['test_emails'] ) ? sanitize_textarea_field( (string) $post['test_emails'] ) : '',
			'send_day'           => isset( $post['send_day'] ) ? min( 6, absint( $post['send_day'] ) ) : 0,
			'send_time'          => preg_match( '/^\d{2}:\d{2}$/', $text( 'send_time' ) ) ? $text( 'send_time' ) : '09:00',
			'utm_source'         => preg_replace( '/[^A-Za-z0-9_\-]/', '', $text( 'utm_source' ) ),
			'utm_medium'         => preg_replace( '/[^A-Za-z0-9_\-]/', '', $text( 'utm_medium' ) ),
			'auto_sync'          => empty( $post['auto_sync'] ) ? 0 : 1,
			'ban_include_excluded' => empty( $post['ban_include_excluded'] ) ? 0 : 1,
			'log_delivered'      => empty( $post['log_delivered'] ) ? 0 : 1,
			'rate_per_hour'      => isset( $post['rate_per_hour'] ) ? max( 1, absint( $post['rate_per_hour'] ) ) : 300,
			'log_retention_days' => isset( $post['log_retention_days'] ) ? max( 1, absint( $post['log_retention_days'] ) ) : 90,
		);

		$key_changed = false;
		if ( ! empty( $post['api_key_remove'] ) ) {
			$values['api_key'] = '';
			$key_changed       = true;
		} elseif ( isset( $post['api_key'] ) && '' !== trim( (string) $post['api_key'] ) ) {
			$values['api_key'] = trim( sanitize_text_field( (string) $post['api_key'] ) );
			$key_changed       = true;
		}

		STEM_Settings::update( $values );
		delete_transient( 'stem_brevo_lists' );

		STEM_Logger::log(
			'info',
			'settings',
			'Settings saved by ' . wp_get_current_user()->user_login . ( $key_changed ? ' (API key changed).' : '.' )
		);
		self::notice( 'success', 'Settings saved.' );
		self::back( 'stem-settings' );
	}
}
