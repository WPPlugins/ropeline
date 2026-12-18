<?php
/**
 * Ropeline's settings, stored in one option.
 *
 * @package Ropeline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads, cleans and answers questions about the settings.
 */
class Ropeline_Settings {

	const OPTION        = 'ropeline_settings';
	const LEARNING_DAYS = 7;

	/**
	 * Settings a fresh install starts with.
	 *
	 * @return array
	 */
	public static function defaults() {
		$defaults = array(
			'login'           => true,
			'login_limit'     => 5,       // Failed logins from one address, inside 15 minutes, before a lockout.
			'checkout_lock'   => true,    // Lock an address out of WooCommerce checkout after 5 failed payments in an hour.
			'card_alarm'      => true,    // Email the owner when WooCommerce payments start failing in a burst.
			'learning'        => 'auto',  // auto = first 7 days, on = always watch, off = block now.
			'trusted_proxies' => array(), // Load balancers or proxies allowed to pass on the visitor's address.
			'turnstile_site'   => '',      // Cloudflare Turnstile keys for the optional "prove you're human" check.
			'turnstile_secret' => '',
		);

		/**
		 * Lets add-ons store their own settings next to Ropeline's.
		 *
		 * @param array $defaults Setting names and their starting values.
		 */
		return (array) apply_filters( 'ropeline_setting_defaults', $defaults );
	}

	/**
	 * All settings, with defaults filled in.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Cleans what the settings form sends before it is saved.
	 *
	 * @param mixed $input Raw form values.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$clean = self::defaults();

		$switches = array( 'login', 'checkout_lock', 'card_alarm' );

		/**
		 * On/off settings, including any an add-on added.
		 *
		 * @param string[] $switches Setting names.
		 */
		foreach ( (array) apply_filters( 'ropeline_setting_switches', $switches ) as $key ) {
			$clean[ $key ] = ! empty( $input[ $key ] );
		}

		$limit                = isset( $input['login_limit'] ) ? absint( $input['login_limit'] ) : 5;
		$clean['login_limit'] = max( 3, min( 20, $limit ) );

		$mode              = isset( $input['learning'] ) ? sanitize_key( $input['learning'] ) : 'auto';
		$clean['learning'] = in_array( $mode, array( 'auto', 'on', 'off' ), true ) ? $mode : 'auto';

		$clean['trusted_proxies'] = self::clean_proxies( isset( $input['trusted_proxies'] ) ? $input['trusted_proxies'] : array() );

		foreach ( array( 'turnstile_site', 'turnstile_secret' ) as $key ) {
			$value         = isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? trim( $input[ $key ] ) : '';
			$clean[ $key ] = preg_match( '/^[A-Za-z0-9_.-]{1,200}$/', $value ) ? $value : '';
		}

		/**
		 * Lets add-ons clean their own settings.
		 *
		 * @param array $clean Cleaned settings.
		 * @param array $input Raw form values.
		 */
		return (array) apply_filters( 'ropeline_settings_sanitize', $clean, $input );
	}

	/**
	 * Keeps only valid addresses and CIDR ranges, from a list or from text with one per line or
	 * separated by commas.
	 *
	 * @param mixed $value Raw value.
	 * @return string[]
	 */
	public static function clean_proxies( $value ) {
		$items = is_array( $value ) ? $value : preg_split( '/[\s,]+/', (string) $value );
		$out   = array();
		foreach ( $items as $item ) {
			$item  = trim( (string) $item );
			$parts = explode( '/', $item, 2 );
			if ( ! filter_var( $parts[0], FILTER_VALIDATE_IP ) ) {
				continue;
			}
			$max = filter_var( $parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? 128 : 32;
			if ( isset( $parts[1] ) && ( ! ctype_digit( $parts[1] ) || (int) $parts[1] > $max ) ) {
				continue;
			}
			$out[] = $item;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Seconds left in the automatic learning period. 0 once it is over.
	 *
	 * @return int
	 */
	public static function learning_seconds_left() {
		$installed = (int) get_option( 'ropeline_installed_at', time() );
		return max( 0, $installed + self::LEARNING_DAYS * DAY_IN_SECONDS - time() );
	}

	/**
	 * True while Ropeline should only watch and record, never block.
	 *
	 * @return bool
	 */
	public static function is_learning() {
		$mode = self::get( 'learning' );
		if ( 'on' === $mode ) {
			return true;
		}
		if ( 'off' === $mode ) {
			return false;
		}
		return self::learning_seconds_left() > 0;
	}
}
