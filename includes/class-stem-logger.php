<?php
/**
 * Log table: every API call, sync, test send, campaign action and webhook event.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class STEM_Logger {

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'stem_logs';
	}

	/**
	 * @param string $level   info | warning | error.
	 * @param string $type    api | sync | campaign | test | dryrun | webhook | settings.
	 * @param string $message Human readable line.
	 * @param array  $args    Optional: issue_id, email, context (array or string).
	 */
	public static function log( $level, $type, $message, $args = array() ) {
		global $wpdb;

		$context = isset( $args['context'] ) ? $args['context'] : null;
		if ( null !== $context && ! is_string( $context ) ) {
			$context = wp_json_encode( $context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}

		$wpdb->insert(
			self::table(),
			array(
				'created_at' => current_time( 'mysql', true ),
				'level'      => substr( (string) $level, 0, 10 ),
				'type'       => substr( (string) $type, 0, 20 ),
				'issue_id'   => isset( $args['issue_id'] ) ? absint( $args['issue_id'] ) : 0,
				'email'      => isset( $args['email'] ) ? substr( strtolower( (string) $args['email'] ), 0, 190 ) : '',
				'message'    => (string) $message,
				'context'    => $context,
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * @return array { rows: object[], total: int }
	 */
	public static function query( $filters = array(), $page = 1, $per_page = 50 ) {
		global $wpdb;
		$table  = self::table();
		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $filters['level'] ) ) {
			$where[]  = 'level = %s';
			$params[] = $filters['level'];
		}
		if ( ! empty( $filters['type'] ) ) {
			$where[]  = 'type = %s';
			$params[] = $filters['type'];
		}
		if ( ! empty( $filters['issue_id'] ) ) {
			$where[]  = 'issue_id = %d';
			$params[] = (int) $filters['issue_id'];
		}
		if ( ! empty( $filters['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$where[]  = '(email LIKE %s OR message LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}

		$where_sql = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) );

		$page     = max( 1, (int) $page );
		$per_page = max( 1, (int) $per_page );
		$params[] = $per_page;
		$params[] = ( $page - 1 ) * $per_page;

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d", $params )
		);

		return array(
			'rows'  => $rows ? $rows : array(),
			'total' => $total,
		);
	}

	public static function prune( $days ) {
		global $wpdb;
		$days = (int) $days;
		if ( $days < 1 ) {
			return;
		}
		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) );
	}

	public static function clear() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( "TRUNCATE TABLE {$table}" );
	}
}
