<?php
/**
 * The login door.
 *
 * Counts failed logins per address. Too many inside 15 minutes locks that address out, and each
 * lockout in the same day lasts longer: 15 minutes, then 1 hour, then 24 hours. Covers wp-login.php,
 * the WooCommerce My Account login, XML-RPC (including system.multicall) and application passwords.
 *
 * Botnets spread their guesses over thousands of addresses to stay under per-address limits, so
 * Ropeline also watches each account. When one account fails 10 times in an hour from 3 or more
 * addresses, it is closed to new devices for an hour. Devices that logged in before still work,
 * and the real owner can always reset their password by email.
 *
 * @package Ropeline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Guards the login door.
 */
class Ropeline_Login_Shield {

	const WINDOW           = 900;
	const ERROR            = 'ropeline_locked';
	const GUARD_ERROR      = 'ropeline_account_guard';
	const ACCOUNT_FAILS    = 10;
	const ACCOUNT_NETWORKS = 3;
	const ACCOUNT_WINDOW   = HOUR_IN_SECONDS;
	const DEVICE_COOKIE    = 'ropeline_device_';

	/**
	 * Hooks in when the login door is turned on.
	 */
	public static function init() {
		if ( ! Ropeline_Settings::get( 'login' ) ) {
			return;
		}
		// Late, so a lockout wins over a correct password checked at priority 20.
		add_filter( 'authenticate', array( __CLASS__, 'gate' ), 999, 3 );
		add_action( 'wp_login_failed', array( __CLASS__, 'failed' ), 10, 2 );
		add_action( 'application_password_failed_authentication', array( __CLASS__, 'app_password_failed' ) );
		add_action( 'wp_authenticate_application_password_errors', array( __CLASS__, 'app_password_gate' ), 10, 1 );
		add_action( 'wp_login', array( __CLASS__, 'remember_device' ), 10, 2 );
		add_action( 'after_password_reset', array( __CLASS__, 'remember_device_after_reset' ) );
		// WooCommerce fires after_password_reset only from version 10.9; this covers older versions.
		add_action( 'woocommerce_customer_reset_password', array( __CLASS__, 'remember_device_after_reset' ) );
		add_action( 'lostpassword_post', array( __CLASS__, 'lost_password_limit' ), 5, 2 );
	}

	/**
	 * Limits password reset emails: 5 requests an hour from one address, and 3 emails an hour to
	 * one account. Stops bots flooding a customer's inbox, or the site's mail quota.
	 *
	 * @param WP_Error      $errors    Errors so far.
	 * @param WP_User|false $user_data The account, or false.
	 */
	public static function lost_password_limit( $errors, $user_data ) {
		$ip = Ropeline_Plugin::client_ip();
		if ( '' === $ip || Ropeline_Plugin::is_allowlisted( $ip ) || ! is_wp_error( $errors ) || $errors->has_errors() ) {
			return;
		}
		$by_ip      = Ropeline_Limiter::hit( 'lostpw', Ropeline_Plugin::rate_key( $ip ), HOUR_IN_SECONDS );
		$by_account = $user_data instanceof WP_User ? Ropeline_Limiter::hit( 'lostpw_account', $user_data->ID, HOUR_IN_SECONDS ) : 0;
		if ( $by_ip <= 5 && $by_account <= 3 ) {
			return;
		}
		$reason = $by_ip > 5
			? __( 'More than 5 password reset requests from one address in an hour', 'ropeline' )
			/* translators: %s: username */
			: sprintf( __( 'More than 3 password reset emails to "%s" in an hour', 'ropeline' ), $user_data->user_login );
		if ( Ropeline_Settings::is_learning() ) {
			Ropeline_Log::add( 'login', 'watched', $reason );
			do_action( 'ropeline_would_block', 'login' );
			return;
		}
		Ropeline_Log::add( 'login', 'blocked', $reason );
		$errors->add( 'ropeline_lostpw', __( '<strong>Error:</strong> Too many password reset requests. Please check your inbox, or try again in an hour.', 'ropeline' ) . ( $by_ip > 5 ? Ropeline_Human::offer() : '' ) );
	}

	/**
	 * Lockout lengths in seconds for the 1st, 2nd and 3rd-or-later lockout in a day.
	 *
	 * @return int[]
	 */
	public static function steps() {
		return (array) apply_filters( 'ropeline_login_lockout_steps', array( 15 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS, DAY_IN_SECONDS ) );
	}

	/**
	 * Refuses any login, right password or not, while the address is locked out.
	 *
	 * @param WP_User|WP_Error|null $user     Result so far.
	 * @param string                $username Username or email tried.
	 * @param string                $password Password tried.
	 * @return WP_User|WP_Error|null
	 */
	public static function gate( $user, $username, $password ) {
		if ( '' === (string) $username && '' === (string) $password ) {
			return $user;
		}
		$ip    = Ropeline_Plugin::client_ip();
		$until = self::visitor_locked_until( $ip );
		if ( $until ) {
			// Someone who logs in from this browser, with the right password, is not the bot that
			// caused the lockout. Shared networks (offices, cafes, mobile carriers) lock out many
			// people at once; their usual browsers keep working. Bots never have the device mark.
			if ( $user instanceof WP_User && self::known_device( $user ) ) {
				Ropeline_Log::add( 'login', 'allowed', __( 'Let in during a lockout: right password, from a browser that logged in before', 'ropeline' ) );
				return $user;
			}
			Ropeline_Log::add( 'login', 'blocked', __( 'Login attempt during a lockout', 'ropeline' ) );
			return self::locked_error( $until );
		}

		$account = $user instanceof WP_User ? $user : self::find_user( $username );
		if ( $account && self::guarded( $account ) && ! Ropeline_Plugin::is_allowlisted( $ip ) && ! self::known_device( $account ) ) {
			Ropeline_Log::add(
				'login',
				'blocked',
				/* translators: %s: username */
				sprintf( __( 'Login to protected account "%s" from a new device', 'ropeline' ), $account->user_login )
			);
			return new WP_Error(
				self::GUARD_ERROR,
				sprintf(
					/* translators: %s: lost password URL */
					__( '<strong>Error:</strong> This account is getting a lot of failed login attempts from around the internet, so for the next hour it only opens on devices that have logged in before. To get in now, <a href="%s">reset your password</a>.', 'ropeline' ),
					esc_url( wp_lostpassword_url() )
				)
			);
		}
		return $user;
	}

	/**
	 * A login failed: wrong password or unknown username.
	 *
	 * @param string        $username The username that was tried.
	 * @param WP_Error|null $error    Why it failed.
	 */
	public static function failed( $username, $error = null ) {
		if ( is_wp_error( $error ) && self::ERROR === $error->get_error_code() ) {
			return; // Already logged by the gate.
		}
		$name = mb_substr( sanitize_user( (string) $username ), 0, 60 );
		/* translators: %s: the username someone tried to log in with */
		self::count_failure( sprintf( __( 'Failed login as "%s"', 'ropeline' ), $name ) );
		if ( ! ( is_wp_error( $error ) && self::GUARD_ERROR === $error->get_error_code() ) ) {
			self::count_account_failure( $username );
		}
	}

	/**
	 * Counts a failure against the account, from any address, and guards the account when a
	 * botnet is clearly working on it.
	 *
	 * @param string $username Username or email tried.
	 */
	private static function count_account_failure( $username ) {
		$user = self::find_user( $username );
		$ip   = Ropeline_Plugin::client_ip();
		if ( ! $user || '' === $ip || Ropeline_Plugin::is_allowlisted( $ip ) || self::guarded( $user ) ) {
			return;
		}
		$fails = Ropeline_Limiter::hit( 'account', $user->ID, self::ACCOUNT_WINDOW );

		// Which addresses the failures came from, so one person mistyping is never mistaken for a botnet.
		$name  = 'ropeline_account_nets_' . $user->ID;
		$nets  = get_transient( $name );
		$nets  = is_array( $nets ) ? $nets : array();
		$after = Ropeline_Limiter::now() - self::ACCOUNT_WINDOW;
		$nets  = array_filter(
			$nets,
			function ( $t ) use ( $after ) {
				return $t > $after;
			}
		);
		$nets[ Ropeline_Plugin::bucket( $ip ) ] = Ropeline_Limiter::now();
		$nets                                   = array_slice( $nets, -100, null, true );
		set_transient( $name, $nets, self::ACCOUNT_WINDOW );

		if ( $fails < self::ACCOUNT_FAILS || count( $nets ) < self::ACCOUNT_NETWORKS ) {
			return;
		}
		$reason = sprintf(
			/* translators: 1: username, 2: number of failed logins, 3: number of addresses */
			__( 'Botnet attack on account "%1$s": %2$d failed logins from %3$d addresses in an hour. New devices locked out for an hour.', 'ropeline' ),
			$user->user_login,
			$fails,
			count( $nets )
		);
		if ( Ropeline_Settings::is_learning() ) {
			Ropeline_Log::add( 'login', 'watched', __( 'Would have: ', 'ropeline' ) . $reason, '' );
			do_action( 'ropeline_would_block', 'login' );
			return;
		}
		Ropeline_Limiter::lock( 'account', $user->ID, self::ACCOUNT_WINDOW );
		Ropeline_Log::add( 'login', 'blocked', $reason, '' );
	}

	/**
	 * Whether an account is closed to new devices right now.
	 *
	 * @param WP_User $user User.
	 * @return bool
	 */
	public static function guarded( $user ) {
		return Ropeline_Limiter::locked_until( 'account', $user->ID ) > 0;
	}

	/**
	 * The user a login form value refers to: a username or an email address.
	 *
	 * @param string $login Username or email.
	 * @return WP_User|false
	 */
	private static function find_user( $login ) {
		$login = (string) $login;
		if ( '' === $login ) {
			return false;
		}
		$user = get_user_by( 'login', $login );
		if ( ! $user && is_email( $login ) ) {
			$user = get_user_by( 'email', $login );
		}
		return $user;
	}

	/**
	 * Marks this browser as one the user logs in from, for a year. The mark stops working when
	 * the password changes.
	 *
	 * @param string  $user_login Username.
	 * @param WP_User $user       User.
	 */
	public static function remember_device( $user_login, $user ) {
		unset( $user_login );
		if ( ! $user instanceof WP_User || headers_sent() ) {
			return;
		}
		$time = Ropeline_Limiter::now();
		setcookie(
			self::DEVICE_COOKIE . $user->ID,
			$time . '.' . self::device_mac( $user, $time ),
			array(
				'expires'  => $time + YEAR_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? (string) COOKIE_DOMAIN : '', // WordPress defaults it to false.
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * After a password reset, the browser that did it can log in even while the account is guarded.
	 *
	 * @param WP_User $user User.
	 */
	public static function remember_device_after_reset( $user ) {
		static $done = array();
		$fresh = $user instanceof WP_User ? get_userdata( $user->ID ) : false; // Re-read: the password just changed.
		if ( $fresh && empty( $done[ $fresh->ID ] ) ) {
			$done[ $fresh->ID ] = true; // WooCommerce 10.9+ fires both reset hooks.
			self::remember_device( $fresh->user_login, $fresh );
		}
	}

	/**
	 * Whether this browser has logged in to the account before.
	 *
	 * @param WP_User $user User.
	 * @return bool
	 */
	public static function known_device( $user ) {
		$name  = self::DEVICE_COOKIE . $user->ID;
		$value = isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
		$parts = explode( '.', $value );
		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) ) {
			return false;
		}
		return hash_equals( self::device_mac( $user, (int) $parts[0] ), $parts[1] );
	}

	/**
	 * Signature for a device mark. Includes the password hash, so changing the password
	 * forgets every device.
	 *
	 * @param WP_User $user User.
	 * @param int     $time When the mark was made.
	 * @return string
	 */
	public static function device_mac( $user, $time ) {
		return hash_hmac( 'sha256', $user->ID . '|' . $time . '|' . $user->user_pass, wp_salt( 'auth' ) );
	}

	/**
	 * An application password (REST API or XML-RPC basic auth) was wrong.
	 */
	public static function app_password_failed() {
		self::count_failure( __( 'Failed application password login', 'ropeline' ) );
	}

	/**
	 * Refuses a correct application password while the address is locked out.
	 *
	 * @param WP_Error $errors Errors so far.
	 */
	public static function app_password_gate( $errors ) {
		// WordPress then fires application_password_failed_authentication, which logs the attempt.
		$until = self::visitor_locked_until( Ropeline_Plugin::client_ip() );
		if ( $until && is_wp_error( $errors ) ) {
			$errors->add( self::ERROR, self::locked_error( $until )->get_error_message() );
		}
	}

	/**
	 * Counts one failure and locks the address out when it has had too many.
	 *
	 * @param string $reason What to write in the log.
	 */
	private static function count_failure( $reason ) {
		$ip = Ropeline_Plugin::client_ip();
		if ( '' === $ip || Ropeline_Plugin::is_allowlisted( $ip ) ) {
			Ropeline_Log::add( 'login', 'allowed', $reason );
			return;
		}
		if ( self::visitor_locked_until( $ip ) ) {
			Ropeline_Log::add( 'login', 'blocked', __( 'Login attempt during a lockout', 'ropeline' ) );
			return;
		}

		$limit = (int) Ropeline_Settings::get( 'login_limit' );
		if ( Ropeline_Plugin::known_bad( $ip ) && '' === Ropeline_Human::pass( $ip ) ) {
			$limit = min( $limit, 2 ); // Other stores already caught this address.
		}
		$key   = Ropeline_Plugin::rate_key( $ip );
		$fails = Ropeline_Limiter::hit( 'login', $key, self::WINDOW );
		Ropeline_Log::add( 'login', 'watched', $reason );
		if ( $fails < $limit ) {
			return;
		}

		if ( Ropeline_Settings::is_learning() ) {
			Ropeline_Log::add(
				'login',
				'watched',
				/* translators: %d: number of failed logins */
				sprintf( __( 'Would have locked this address out after %d failed logins (learning mode)', 'ropeline' ), $limit )
			);
			do_action( 'ropeline_would_block', 'login' );
			return;
		}

		$steps   = self::steps();
		$strikes = Ropeline_Limiter::hit( 'login_strike', $key, DAY_IN_SECONDS );
		$seconds = (int) $steps[ min( $strikes, count( $steps ) ) - 1 ];
		Ropeline_Limiter::lock( 'login', $key, $seconds );
		Ropeline_Limiter::reset( 'login', $key );
		do_action( 'ropeline_bad_actor', $ip, 'login' );
		Ropeline_Log::add(
			'login',
			'blocked',
			/* translators: 1: how long, such as "15 mins", 2: number of failed logins */
			sprintf( __( 'Locked out for %1$s after %2$d failed logins', 'ropeline' ), human_time_diff( 0, $seconds ), $limit )
		);
	}

	/**
	 * When this address's lockout ends, or 0. Allowlisted addresses are never locked.
	 *
	 * @param string $ip Address.
	 * @return int
	 */
	public static function locked_until( $ip ) {
		if ( '' === $ip || Ropeline_Plugin::is_allowlisted( $ip ) ) {
			return 0;
		}
		return Ropeline_Limiter::locked_until( 'login', Ropeline_Plugin::bucket( $ip ) );
	}

	/**
	 * When this visitor's lockout ends, or 0. A visitor who passed the "prove you're human"
	 * check is counted on their own, so their network's lockout does not apply to them.
	 *
	 * @param string $ip Address.
	 * @return int
	 */
	private static function visitor_locked_until( $ip ) {
		if ( '' === $ip || Ropeline_Plugin::is_allowlisted( $ip ) ) {
			return 0;
		}
		return Ropeline_Limiter::locked_until( 'login', Ropeline_Plugin::rate_key( $ip ) );
	}

	/**
	 * The message a locked-out visitor sees.
	 *
	 * @param int $until When the lockout ends.
	 * @return WP_Error
	 */
	private static function locked_error( $until ) {
		return new WP_Error(
			self::ERROR,
			sprintf(
				/* translators: 1: time left, such as "14 mins", 2: lost password URL */
				__( '<strong>Error:</strong> Too many failed login attempts from your network. Please try again in %1$s, or <a href="%2$s">reset your password</a> to log in now.', 'ropeline' ),
				human_time_diff( Ropeline_Limiter::now(), $until ),
				esc_url( wp_lostpassword_url() )
			) . Ropeline_Human::offer()
		);
	}
}
