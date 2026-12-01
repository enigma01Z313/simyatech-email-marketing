<?php
/**
 * Pre-send checks. Errors block scheduling and sending; only the ones flagged
 * "blocks_test" also block a test send.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class STEM_Checks {

	const MAX_BYTES = 102400; // Gmail clips emails above ~102 KB.

	/**
	 * @param int  $post_id Issue ID.
	 * @param bool $remote  Also run the sending route's own checks (domain, recipients, queue).
	 *
	 * @return array[] Each: { level: ok|warning|error, msg: string, blocks_test: bool }
	 */
	public static function run( $post_id, $remote = true ) {
		$results = array();
		$add     = function ( $level, $msg, $blocks_test = false ) use ( &$results ) {
			$results[] = array(
				'level'       => $level,
				'msg'         => $msg,
				'blocks_test' => $blocks_test,
			);
		};

		// --- Configuration -------------------------------------------------
		$driver = STEM_Senders::for_issue( $post_id );
		foreach ( $driver->config_errors() as $config_error ) {
			$add( 'error', $config_error, true );
		}
		$sender = (string) STEM_Settings::get( 'sender_email' );
		if ( ! is_email( $sender ) ) {
			$add( 'error', 'Sender email is not set.', true );
		} elseif ( preg_match( '/^no-?reply@/i', $sender ) ) {
			$add( 'warning', 'Sender is a no-reply address. Use a real, monitored address.' );
		}
		// --- Content -------------------------------------------------------
		$subject = (string) get_post_meta( $post_id, '_stem_subject', true );
		$html    = STEM_Issues::render_html( $post_id );

		if ( '' === trim( $subject ) ) {
			$add( 'error', 'Subject line is empty.', true );
		}
		if ( '' === trim( $html ) ) {
			$add( 'error', 'Email HTML is empty.', true );
			return $results;
		}
		if ( '' === trim( (string) get_post_meta( $post_id, '_stem_preview', true ) ) ) {
			$add( 'warning', 'Preview text is empty.' );
		}

		$placeholder_links = preg_match_all( '/href\s*=\s*(["\'])\s*#?\s*\1/i', $html );
		if ( $placeholder_links ) {
			$add( 'error', sprintf( '%d link(s) still point to "#" or are empty.', $placeholder_links ) );
		}
		if ( preg_match_all( '/\[(?:company|your|insert|add)\b[^\]]*\]/i', $html, $m ) ) {
			$add( 'error', 'Unfilled placeholder text: ' . implode( ', ', array_unique( $m[0] ) ) );
		}
		if ( false !== stripos( $html, 'SAMPLE PREVIEW BAR' ) ) {
			$add( 'error', 'The sample preview bar is still in the HTML. Remove it before sending.' );
		}
		if ( ! preg_match( '/\{\{\s*unsubscribe\s*\}\}/i', $html ) ) {
			$add( 'error', 'No {{ unsubscribe }} link in the HTML.' );
		}
		if ( ! preg_match( '/\{\{\s*mirror\s*\}\}/i', $html ) ) {
			$add( 'warning', 'No {{ mirror }} ("View in browser") link in the HTML.' );
		}

		$bytes = strlen( $html );
		if ( $bytes > self::MAX_BYTES ) {
			$add( 'error', sprintf( 'HTML is %s KB; keep it under 102 KB or Gmail will clip it.', number_format( $bytes / 1024, 1 ) ) );
		} else {
			$add( 'ok', sprintf( 'HTML size is %s KB.', number_format( $bytes / 1024, 1 ) ) );
		}

		// --- Sending route (domain, recipients, queue) ----------------------
		if ( $remote ) {
			foreach ( $driver->remote_checks() as $check ) {
				$add( $check[0], $check[1] );
			}
		}

		return $results;
	}

	/**
	 * Messages of the errors that block the given action.
	 */
	public static function blocking( array $results, $for_test = false ) {
		$messages = array();
		foreach ( $results as $result ) {
			if ( 'error' !== $result['level'] ) {
				continue;
			}
			if ( $for_test && ! $result['blocks_test'] ) {
				continue;
			}
			$messages[] = $result['msg'];
		}
		return $messages;
	}
}
