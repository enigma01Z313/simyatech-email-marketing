<?php
/**
 * Thin Brevo v3 API client. Every call is written to the log (without the API key,
 * the email HTML or the contact list).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class STEM_Brevo_Client {

	const BASE = 'https://api.brevo.com/v3';

	/**
	 * @param string     $method GET | POST | PUT | DELETE.
	 * @param string     $path   e.g. /emailCampaigns.
	 * @param array|null $body   JSON body.
	 * @param array      $args   Optional: query (array), issue_id (int), quiet (bool, skip success log).
	 *
	 * @return array { ok: bool, code: int, body: array|null, error: string }
	 */
	public static function request( $method, $path, $body = null, $args = array() ) {
		$api_key = STEM_Settings::get( 'api_key' );
		if ( '' === (string) $api_key ) {
			return array(
				'ok'    => false,
				'code'  => 0,
				'body'  => null,
				'error' => 'Brevo API key is not set.',
			);
		}

		$url = self::BASE . $path;
		if ( ! empty( $args['query'] ) ) {
			$url = add_query_arg( array_map( 'rawurlencode', $args['query'] ), $url );
		}

		$request = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array(
				'api-key'      => $api_key,
				'accept'       => 'application/json',
				'content-type' => 'application/json',
			),
		);
		if ( null !== $body ) {
			$request['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $request );

		$result = array(
			'ok'    => false,
			'code'  => 0,
			'body'  => null,
			'error' => '',
		);

		if ( is_wp_error( $response ) ) {
			$result['error'] = $response->get_error_message();
		} else {
			$result['code'] = (int) wp_remote_retrieve_response_code( $response );
			$raw            = wp_remote_retrieve_body( $response );
			$decoded        = '' !== $raw ? json_decode( $raw, true ) : null;
			$result['body'] = is_array( $decoded ) ? $decoded : null;
			$result['ok']   = $result['code'] >= 200 && $result['code'] < 300;
			if ( ! $result['ok'] ) {
				$result['error'] = isset( $decoded['message'] ) ? (string) $decoded['message'] : 'HTTP ' . $result['code'];
			}
		}

		if ( ! $result['ok'] || empty( $args['quiet'] ) ) {
			STEM_Logger::log(
				$result['ok'] ? 'info' : 'error',
				'api',
				sprintf( '%s %s -> %s%s', $method, $path, $result['code'] ? $result['code'] : 'no response', $result['ok'] ? '' : ' (' . $result['error'] . ')' ),
				array(
					'issue_id' => isset( $args['issue_id'] ) ? $args['issue_id'] : 0,
					'context'  => array(
						'request'  => self::redact( $body ),
						'response' => $result['ok'] ? self::trim_response( $result['body'] ) : $result['body'],
					),
				)
			);
		}

		return $result;
	}

	/**
	 * Keep large or personal payload parts out of the log.
	 */
	private static function redact( $body ) {
		if ( ! is_array( $body ) ) {
			return $body;
		}
		if ( isset( $body['htmlContent'] ) ) {
			$body['htmlContent'] = '[' . strlen( $body['htmlContent'] ) . ' bytes of HTML]';
		}
		if ( isset( $body['jsonBody'] ) && is_array( $body['jsonBody'] ) ) {
			$body['jsonBody'] = '[' . count( $body['jsonBody'] ) . ' contacts]';
		}
		return $body;
	}

	private static function trim_response( $body ) {
		if ( ! is_array( $body ) ) {
			return $body;
		}
		unset( $body['htmlContent'], $body['statistics'], $body['lists'] );
		return $body;
	}
}
