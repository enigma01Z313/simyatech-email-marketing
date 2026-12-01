<?php
/**
 * Receives Brevo marketing webhooks: logs each event and adds unsubscribes,
 * hard bounces and spam complaints to the local suppression list.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class STEM_Webhook {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			'stem/v1',
			'/brevo-webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => array( __CLASS__, 'authorize' ),
			)
		);
	}

	public static function url() {
		return add_query_arg( 'token', STEM_Settings::get( 'webhook_secret' ), rest_url( 'stem/v1/brevo-webhook' ) );
	}

	public static function authorize( WP_REST_Request $request ) {
		$secret = (string) STEM_Settings::get( 'webhook_secret' );
		return '' !== $secret && hash_equals( $secret, (string) $request->get_param( 'token' ) );
	}

	public static function handle( WP_REST_Request $request ) {
		$data = $request->get_json_params();
		if ( ! is_array( $data ) ) {
			$data = $request->get_body_params();
		}
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		// Brevo names events differently per webhook type (unsubscribe / unsubscribed, hard_bounce / hardBounce).
		$event = isset( $data['event'] ) ? preg_replace( '/[^a-z]/', '', strtolower( (string) $data['event'] ) ) : '';
		$email = isset( $data['email'] ) ? sanitize_email( (string) $data['email'] ) : '';

		$noisy = in_array( $event, array( 'delivered', 'opened', 'uniqueopened', 'click', 'request', 'listaddition' ), true );
		if ( $noisy && ! STEM_Settings::get( 'log_delivered' ) ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		$reason = '';
		if ( 0 === strpos( $event, 'unsubscribe' ) ) {
			$reason = 'unsubscribed';
		} elseif ( 'hardbounce' === $event ) {
			$reason = 'hard_bounce';
		} elseif ( 'spam' === $event || 'complaint' === $event ) {
			$reason = 'complaint';
		}
		if ( '' !== $reason && '' !== $email ) {
			STEM_Audience::suppress( $email, $reason );
		}

		$issue_id = 0;
		$campaign = isset( $data['camp_id'] ) ? absint( $data['camp_id'] ) : 0;
		if ( $campaign ) {
			$issue_id = self::issue_for_campaign( $campaign );
		}

		$level = in_array( $event, array( 'hardbounce', 'softbounce', 'spam', 'complaint', 'blocked', 'error', 'invalidemail' ), true ) ? 'warning' : 'info';
		STEM_Logger::log(
			$level,
			'webhook',
			sprintf( 'Brevo event: %s%s', '' !== $event ? $event : 'unknown', '' !== $reason ? ' (address suppressed)' : '' ),
			array(
				'issue_id' => $issue_id,
				'email'    => $email,
				'context'  => $data,
			)
		);

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	private static function issue_for_campaign( $campaign_id ) {
		$ids = get_posts(
			array(
				'post_type'      => STEM_Issues::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_stem_campaign_id',
				'meta_value'     => $campaign_id,
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}
}
