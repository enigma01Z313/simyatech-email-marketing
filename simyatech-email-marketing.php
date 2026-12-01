<?php
/**
 * Plugin Name:       Simyatech Email Marketing
 * Description:       Weekly newsletter for Bookly customers, sent through Brevo or the site's SMTP plugin. Includes issue editor, dry runs, test sends, scheduling, unsubscribe handling and logs.
 * Version:           0.0.4
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Simyatech
 * License:           GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'STEM_VERSION', '0.0.4' );
define( 'STEM_DB_VERSION', '2' );
define( 'STEM_FILE', __FILE__ );
define( 'STEM_DIR', plugin_dir_path( __FILE__ ) );

require_once STEM_DIR . 'includes/class-stem-settings.php';
require_once STEM_DIR . 'includes/class-stem-logger.php';
require_once STEM_DIR . 'includes/class-stem-brevo-client.php';
require_once STEM_DIR . 'includes/class-stem-bans.php';
require_once STEM_DIR . 'includes/class-stem-audience.php';
require_once STEM_DIR . 'includes/class-stem-sender.php';
require_once STEM_DIR . 'includes/class-stem-sender-brevo.php';
require_once STEM_DIR . 'includes/class-stem-sender-wpmail.php';
require_once STEM_DIR . 'includes/class-stem-queue.php';
require_once STEM_DIR . 'includes/class-stem-checks.php';
require_once STEM_DIR . 'includes/class-stem-issues.php';
require_once STEM_DIR . 'includes/class-stem-public.php';
require_once STEM_DIR . 'includes/class-stem-webhook.php';
require_once STEM_DIR . 'includes/class-stem-admin.php';

/**
 * Create or update the plugin tables and defaults.
 */
function stem_install() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$charset = $wpdb->get_charset_collate();
	$logs    = STEM_Logger::table();
	$supp    = STEM_Audience::suppression_table();

	dbDelta(
		"CREATE TABLE {$logs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			level varchar(10) NOT NULL DEFAULT 'info',
			type varchar(20) NOT NULL DEFAULT '',
			issue_id bigint(20) unsigned NOT NULL DEFAULT 0,
			email varchar(190) NOT NULL DEFAULT '',
			message text NOT NULL,
			context longtext NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY type (type),
			KEY email (email)
		) {$charset};"
	);

	dbDelta(
		"CREATE TABLE {$supp} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			email varchar(190) NOT NULL,
			reason varchar(30) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY email (email)
		) {$charset};"
	);

	$queue = STEM_Queue::table();
	dbDelta(
		"CREATE TABLE {$queue} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			issue_id bigint(20) unsigned NOT NULL,
			email varchar(190) NOT NULL,
			first_name varchar(190) NOT NULL DEFAULT '',
			last_name varchar(190) NOT NULL DEFAULT '',
			status varchar(10) NOT NULL DEFAULT 'pending',
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			error text NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY issue_email (issue_id,email),
			KEY status_id (status,id)
		) {$charset};"
	);

	// Make sure a webhook secret exists.
	if ( '' === STEM_Settings::get( 'webhook_secret' ) ) {
		STEM_Settings::update( array( 'webhook_secret' => wp_generate_password( 32, false ) ) );
	}

	if ( ! wp_next_scheduled( 'stem_daily_event' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'stem_daily_event' );
	}

	update_option( 'stem_db_version', STEM_DB_VERSION );
}
register_activation_hook( __FILE__, 'stem_install' );

register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'stem_daily_event' );
		wp_clear_scheduled_hook( STEM_Queue::HOOK );
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( get_option( 'stem_db_version' ) !== STEM_DB_VERSION ) {
			stem_install();
		}
	}
);

/**
 * Daily housekeeping: prune old logs and, if enabled, sync Bookly customers to Brevo.
 */
add_action(
	'stem_daily_event',
	function () {
		STEM_Logger::prune( (int) STEM_Settings::get( 'log_retention_days' ) );
		if ( STEM_Settings::get( 'auto_sync' ) && 'brevo' === STEM_Senders::current()->id() ) {
			STEM_Audience::sync();
		}
	}
);

STEM_Queue::init();
STEM_Public::init();
STEM_Issues::init();
STEM_Webhook::init();
STEM_Admin::init();
