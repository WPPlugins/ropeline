<?php
/**
 * Counters and lockouts that every door shares.
 *
 * Counters are sliding windows: a list of recent timestamps kept in a transient, so they work
 * with or without a persistent object cache and clean themselves up when they expire.
 *
 * @package Ropeline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Counts hits per key and holds lockouts.
 */
class Ropeline_Limiter {

	const MAX_HITS = 200;

	/**
	 * Fixed clock for tests. Null means the real time.
	 *
	 * @var int|null
	 */
	public static $clock = null;

	/**
	 * The current time.
	 *
	 * @return int
	 */
	public static function now() {
		return null === self::$clock ? time() : (int) self::$clock;
	}

	/**
	 * Records one hit and returns how many hits are in the window, this one included.
	 *
	 * @param string $bucket What is being counted, such as "login".
	 * @param string $key    Who is being counted, such as an address.
	 * @param int    $window Window length in seconds.
	 * @return int
	 */
	public static function hit( $bucket, $key, $window ) {
		$name = self::name( $bucket, $key );
		return self::one_at_a_time(
			$name,
			function () use ( $name, $window ) {
				$hits   = self::live( self::stored( $name ), $window );
				$hits[] = self::now();
				$hits   = array_slice( $hits, -self::MAX_HITS );
				set_transient( $name, $hits, $window );
				return count( $hits );
			}
		);
	}

	/**
	 * Runs $update while no other request updates the same counter. Bots often fire many requests
	 * at the same moment; without this, each would read the count before the others had written
	 * theirs, and most hits would go uncounted. The lock is a database row only one request can add
	 * (or an object cache key, on sites with a persistent object cache). If it cannot be had within
	 * about a second, the update runs anyway: a slow database must never hold up a login.
	 *
	 * @param string   $name   Counter name.
	 * @param callable $update What to do while holding the lock.
	 * @return mixed What $update returns.
	 */
	private static function one_at_a_time( $name, $update ) {
		global $wpdb;
		$lock   = 'ropeline_lock_' . md5( $name );
		$cached = wp_using_ext_object_cache();
		$held   = false;
		for ( $try = 0; $try < 50 && ! $held; $try++ ) {
			if ( $cached ) {
				$held = wp_cache_add( $lock, time(), 'ropeline', 10 );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An insert only one request can win is the lock itself; nothing to cache.
				$held = (bool) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $lock, (string) time() ) );
				if ( ! $held ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads the lock row itself.
					$since = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $lock ) );
					if ( null === $since ) {
						continue; // Released a moment ago.
					}
					if ( (int) $since < time() - 10 ) {
						// Left behind by a request that died. Only that one: another request may have the lock by now.
						$wpdb->delete( $wpdb->options, array( 'option_name' => $lock, 'option_value' => $since ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- As above.
						continue;
					}
				}
			}
			if ( ! $held ) {
				usleep( 20000 );
			}
		}
		try {
			return $update();
		} finally {
			if ( $held && $cached ) {
				wp_cache_delete( $lock, 'ropeline' );
			} elseif ( $held ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Releases the lock.
			}
		}
	}

	/**
	 * A counter as stored right now, not as this request first read it: another request may have
	 * added a hit since.
	 *
	 * @param string $name Counter name.
	 * @return mixed
	 */
	private static function stored( $name ) {
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_get( $name, 'transient', true );
		}
		wp_cache_delete( '_transient_' . $name, 'options' );
		wp_cache_delete( '_transient_timeout_' . $name, 'options' );
		$missing = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $missing ) && ( isset( $missing[ '_transient_' . $name ] ) || isset( $missing[ '_transient_timeout_' . $name ] ) ) ) {
			unset( $missing[ '_transient_' . $name ], $missing[ '_transient_timeout_' . $name ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}
		return get_transient( $name );
	}

	/**
	 * How many hits are in the window, without adding one.
	 *
	 * @param string $bucket What is being counted.
	 * @param string $key    Who is being counted.
	 * @param int    $window Window length in seconds.
	 * @return int
	 */
	public static function count( $bucket, $key, $window ) {
		return count( self::live( get_transient( self::name( $bucket, $key ) ), $window ) );
	}

	/**
	 * Forgets all hits for a key.
	 *
	 * @param string $bucket What is being counted.
	 * @param string $key    Who is being counted.
	 */
	public static function reset( $bucket, $key ) {
		delete_transient( self::name( $bucket, $key ) );
	}

	/**
	 * Locks a key out for a while.
	 *
	 * @param string $bucket  What the lock is for.
	 * @param string $key     Who is locked out.
	 * @param int    $seconds How long.
	 */
	public static function lock( $bucket, $key, $seconds ) {
		set_transient( self::name( $bucket . '_lock', $key ), self::now() + (int) $seconds, (int) $seconds );
	}

	/**
	 * When the lock ends, or 0 when there is no lock.
	 *
	 * @param string $bucket What the lock is for.
	 * @param string $key    Who might be locked out.
	 * @return int Unix time.
	 */
	public static function locked_until( $bucket, $key ) {
		$until = (int) get_transient( self::name( $bucket . '_lock', $key ) );
		return $until > self::now() ? $until : 0;
	}

	/**
	 * Lifts a lock early.
	 *
	 * @param string $bucket What the lock is for.
	 * @param string $key    Who is locked out.
	 */
	public static function unlock( $bucket, $key ) {
		delete_transient( self::name( $bucket . '_lock', $key ) );
	}

	/**
	 * Keeps only timestamps inside the window.
	 *
	 * @param mixed $hits   Stored timestamps.
	 * @param int   $window Window length in seconds.
	 * @return int[]
	 */
	private static function live( $hits, $window ) {
		$after = self::now() - (int) $window;
		$out   = array();
		foreach ( is_array( $hits ) ? $hits : array() as $t ) {
			if ( (int) $t > $after ) {
				$out[] = (int) $t;
			}
		}
		return $out;
	}

	/**
	 * Transient name. Keys are hashed so addresses and emails never appear in option names.
	 *
	 * @param string $bucket What is being counted.
	 * @param string $key    Who is being counted.
	 * @return string
	 */
	private static function name( $bucket, $key ) {
		return 'ropeline_' . $bucket . '_' . md5( strtolower( (string) $key ) );
	}
}
