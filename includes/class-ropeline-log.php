<?php
/**
 * The activity log: what Ropeline saw, kept for 30 days.
 *
 * Repeats of the same event from the same address within ten minutes are merged into one row
 * with a hit count, so an attack of 100,000 attempts does not become 100,000 rows.
 *
 * @package Ropeline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates, writes, reads and prunes the log table.
 */
class Ropeline_Log {

	const DB_VERSION   = '2';
	const KEEP_DAYS    = 30;
	const MERGE_WINDOW = 600;
	const MAX_ROWS     = 100000;
	const DOORS        = array( 'login', 'signup', 'checkout', 'form', 'agent' );
	const ACTIONS      = array( 'blocked', 'watched', 'allowed', 'verified' );

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'ropeline_log';
	}

	/**
	 * Creates or updates the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			door varchar(20) NOT NULL,
			action varchar(20) NOT NULL,
			ip varchar(45) NOT NULL DEFAULT '',
			reason varchar(255) NOT NULL DEFAULT '',
			hits int(10) unsigned NOT NULL DEFAULT 1,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY ip (ip)
			) {$charset};"
		);
		update_option( 'ropeline_db_version', self::DB_VERSION, false );
	}

	/**
	 * Records one event, or adds a hit to the same event seen in the last ten minutes.
	 *
	 * @param string      $door   Which door: login, signup, checkout, form or agent.
	 * @param string      $action What Ropeline did: blocked, watched, allowed or verified.
	 * @param string      $reason Plain-English reason for the store owner.
	 * @param string|null $ip     Visitor address. Defaults to the current visitor.
	 * @return bool
	 */
	public static function add( $door, $action, $reason, $ip = null ) {
		global $wpdb;
		if ( ! in_array( $door, self::DOORS, true ) || ! in_array( $action, self::ACTIONS, true ) ) {
			return false;
		}
		if ( 'blocked' === $action ) {
			self::bump_total( $door );
		}
		$ip     = null === $ip ? Ropeline_Plugin::client_ip() : (string) $ip;
		$ip     = filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
		$reason = mb_substr( wp_strip_all_tags( (string) $reason ), 0, 255 );
		$table  = self::table();
		$since  = gmdate( 'Y-m-d H:i:s', time() - self::MERGE_WINDOW );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$same = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE ip = %s AND door = %s AND action = %s AND reason = %s AND created_at >= %s ORDER BY id DESC LIMIT 1', $table, $ip, $door, $action, $reason, $since ) );
		if ( $same ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1 WHERE id = %d', $table, $same ) );
		}

		return (bool) $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$table,
			array(
				'created_at' => current_time( 'mysql', true ),
				'door'       => $door,
				'action'     => $action,
				'ip'         => $ip,
				'reason'     => $reason,
				'hits'       => 1,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d' )
		);
	}

	/**
	 * Lifetime count of blocked events per door. The log is pruned; these totals are not.
	 *
	 * @return array door => count, plus "since" => Unix time.
	 */
	public static function totals() {
		$totals = get_option( 'ropeline_totals', array() );
		return is_array( $totals ) ? $totals : array();
	}

	/**
	 * Adds one to a door's lifetime total.
	 *
	 * @param string $door Door.
	 */
	private static function bump_total( $door ) {
		$totals = self::totals();
		if ( empty( $totals['since'] ) ) {
			$totals['since'] = time();
		}
		$totals[ $door ] = ( isset( $totals[ $door ] ) ? (int) $totals[ $door ] : 0 ) + 1;
		update_option( 'ropeline_totals', $totals, false );
	}

	/**
	 * Newest events first.
	 *
	 * @param int $limit How many.
	 * @return array
	 */
	public static function recent( $limit = 50 ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, created_at, door, action, ip, reason, hits FROM %i ORDER BY id DESC LIMIT %d', $table, absint( $limit ) ) );
	}

	/**
	 * Event counts per door and action over the last few days.
	 *
	 * @param int $days How far back.
	 * @return array door => action => count.
	 */
	public static function counts( $days = 7 ) {
		global $wpdb;
		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - absint( $days ) * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT door, action, SUM(hits) AS n FROM %i WHERE created_at >= %s GROUP BY door, action', $table, $since ) );

		$out = array();
		foreach ( $rows as $row ) {
			$out[ $row->door ][ $row->action ] = (int) $row->n;
		}
		return $out;
	}

	/**
	 * Deletes events older than KEEP_DAYS, and the oldest events beyond MAX_ROWS, so even a
	 * huge botnet attack cannot fill the database. Runs daily.
	 */
	public static function prune() {
		global $wpdb;
		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $table, $cutoff ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$newest = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', $table ) );
		if ( $newest > self::MAX_ROWS ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id <= %d', $table, $newest - self::MAX_ROWS ) );
		}
	}
}
