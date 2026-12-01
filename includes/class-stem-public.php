<?php
/**
 * Public endpoints used by emails sent through the WordPress mailer:
 * the unsubscribe page (also RFC 8058 one-click) and "View in browser".
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class STEM_Public {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			'stem/v1',
			'/unsubscribe',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( __CLASS__, 'unsubscribe' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'stem/v1',
			'/view',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'view' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function token( $email ) {
		return substr( hash_hmac( 'sha256', strtolower( trim( (string) $email ) ), wp_salt( 'auth' ) . '|stem' ), 0, 32 );
	}

	public static function unsubscribe_url( $email ) {
		return add_query_arg(
			array(
				'e' => rawurlencode( strtolower( $email ) ),
				't' => self::token( $email ),
			),
			rest_url( 'stem/v1/unsubscribe' )
		);
	}

	public static function view_url( $issue_id, $email ) {
		return add_query_arg(
			array(
				'issue' => (int) $issue_id,
				'e'     => rawurlencode( strtolower( $email ) ),
				't'     => self::token( $email ),
			),
			rest_url( 'stem/v1/view' )
		);
	}

	/**
	 * @return string Verified email, or '' when the link is not valid.
	 */
	private static function verified_email( WP_REST_Request $request ) {
		$email = strtolower( trim( (string) $request->get_param( 'e' ) ) );
		$token = (string) $request->get_param( 't' );
		if ( '' === $email || ! is_email( $email ) || ! hash_equals( self::token( $email ), $token ) ) {
			return '';
		}
		return $email;
	}

	public static function unsubscribe( WP_REST_Request $request ) {
		$email = self::verified_email( $request );
		if ( '' === $email ) {
			self::page( 'Link not valid', '<p>This unsubscribe link is not valid. Please use the link from a recent email.</p>', 400 );
		}

		// GET only shows a confirmation button, so link scanners cannot unsubscribe people.
		if ( 'POST' !== $request->get_method() ) {
			$form = sprintf(
				'<p>Stop sending the newsletter to <strong>%s</strong>?</p><form method="post" action="%s"><button type="submit">Unsubscribe</button></form>',
				esc_html( $email ),
				esc_url( self::unsubscribe_url( $email ) )
			);
			self::page( 'Unsubscribe', $form );
		}

		if ( ! STEM_Audience::is_suppressed( $email ) ) {
			STEM_Audience::suppress( $email, 'unsubscribed' );
			STEM_Logger::log( 'info', 'unsubscribe', 'Unsubscribed through the email link.', array( 'email' => $email ) );
		}
		self::page( 'You are unsubscribed', sprintf( '<p><strong>%s</strong> will not receive the newsletter any more.</p>', esc_html( $email ) ) );
	}

	public static function view( WP_REST_Request $request ) {
		$email    = self::verified_email( $request );
		$issue_id = absint( $request->get_param( 'issue' ) );
		$post     = $issue_id ? get_post( $issue_id ) : null;

		$allowed = $post && STEM_Issues::POST_TYPE === $post->post_type && 'trash' !== $post->post_status && '' !== $email;
		if ( $allowed ) {
			// Unsent issues are only visible to the test recipients.
			$is_out  = in_array( STEM_Issues::status( $issue_id ), array( 'sending', 'sent' ), true );
			$allowed = $is_out || in_array( $email, STEM_Settings::test_emails(), true );
		}
		if ( ! $allowed ) {
			self::page( 'Not available', '<p>This newsletter is not available.</p>', 404 );
		}

		$html = STEM_Issues::personalize(
			STEM_Issues::render_html( $issue_id ),
			$issue_id,
			array(
				'email'      => $email,
				'first_name' => '',
				'last_name'  => '',
			)
		);

		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( "Content-Security-Policy: sandbox allow-popups allow-popups-to-escape-sandbox allow-top-navigation-by-user-activation allow-forms; script-src 'none'" );
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- email HTML authored by an administrator, served sandboxed.
		exit;
	}

	private static function page( $title, $body_html, $status = 200 ) {
		status_header( $status );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
		echo '<title>' . esc_html( $title ) . '</title>';
		echo '<style>body{font-family:Arial,Helvetica,sans-serif;background:#f4f4f4;color:#2b2b2b;margin:0;padding:48px 16px}main{max-width:460px;margin:0 auto;background:#fff;border-radius:8px;padding:32px}h1{font-size:22px;margin:0 0 16px}p{line-height:1.6}button{font-size:15px;padding:12px 24px;border:0;border-radius:6px;background:#2b2b2b;color:#fff;cursor:pointer}</style>';
		echo '</head><body><main><h1>' . esc_html( $title ) . '</h1>' . $body_html . '</main></body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
		exit;
	}
}
