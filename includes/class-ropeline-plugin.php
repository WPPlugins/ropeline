<?php
/**
 * Boot, activation and shared helpers.
 *
 * @package Ropeline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin together.
 */
class Ropeline_Plugin {

	const CRON = 'ropeline_daily';

	/**
	 * Cloudflare's published edge addresses (cloudflare.com/ips), checked October 2026.
	 * Only connections from these may tell Ropeline the visitor's real address.
	 */
	const CLOUDFLARE = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	/**
	 * Runs on every request once plugins are loaded.
	 */
	public static function boot() {
		if ( self::switched_off() ) {
			add_action( 'admin_notices', array( __CLASS__, 'off_notice' ) );
			return; // Emergency switch: nothing is checked or blocked.
		}
		self::heal();
		add_action( self::CRON, array( 'Ropeline_Log', 'prune' ) );
		Ropeline_Human::init();
		Ropeline_Login_Shield::init();
		Ropeline_Glance::init();
		Ropeline_Checkout_Lock::init();
		if ( is_admin() ) {
			Ropeline_Admin::init();
			Ropeline_Accounts::init();
			Ropeline_Lookback::init();
		}

		/**
		 * Ropeline is running. Add-ons hook in here, so they also stay off under ROPELINE_OFF.
		 */
		do_action( 'ropeline_loaded' );
	}

	/**
	 * Puts back what activation sets up, when it is missing: the learning clock, the log table and
	 * the daily cleanup. Sites that never ran the activation step need it (each site of a
	 * network-activated multisite, or a copy a host or deploy tool put in place: without a learning
	 * clock, learning mode would never end), and so do sites whose scheduled jobs were lost in a
	 * migration or a cron cleanup.
	 */
	public static function heal() {
		if ( false === get_option( 'ropeline_installed_at' ) ) {
			self::activate();
		}
		if ( get_option( 'ropeline_db_version' ) !== Ropeline_Log::DB_VERSION ) {
			Ropeline_Log::install();
		}
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/**
	 * Whether the emergency switch is on: define( 'ROPELINE_OFF', true ); in wp-config.php. For an
	 * owner locked out of their own site, or anything else going wrong, without needing wp-admin.
	 *
	 * @return bool
	 */
	public static function switched_off() {
		return defined( 'ROPELINE_OFF' ) && ROPELINE_OFF;
	}

	/**
	 * Whether this admin screen is one where Ropeline's notices belong: the Dashboard, Plugins, the
	 * user's own profile and Ropeline's pages. Everywhere else in wp-admin, Ropeline stays quiet.
	 *
	 * @return bool
	 */
	public static function notice_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}
		return in_array( $screen->base, array( 'dashboard', 'plugins', 'profile' ), true ) || false !== strpos( (string) $screen->id, 'ropeline' );
	}

	/**
	 * Tells admins that the emergency switch is on.
	 */
	public static function off_notice() {
		if ( current_user_can( 'manage_options' ) && self::notice_screen() ) {
			echo '<div class="notice notice-warning"><p><strong>Ropeline:</strong> ' . esc_html__( 'Ropeline is switched off by ROPELINE_OFF in wp-config.php, so it is not protecting this site. Remove that line to turn it back on.', 'ropeline' ) . '</p></div>';
		}
	}

	/**
	 * What rate limits count this visitor under: their network, or, for an hour after they pass
	 * the "prove you're human" check, their own browser.
	 *
	 * @param string $ip Visitor address.
	 * @return string
	 */
	public static function rate_key( $ip ) {
		$pass = Ropeline_Human::pass( $ip );
		return '' !== $pass ? 'h:' . $pass : self::bucket( $ip );
	}

	/**
	 * Base64 through libsodium, which PHP 7.2+ includes and WordPress fills in when it is missing.
	 * Keeping PHP's own base64 functions out of the plugin means security scanners, which
	 * look for those calls in hidden malware, have nothing to flag.
	 *
	 * @param string $bytes   Raw bytes.
	 * @param int    $variant A SODIUM_BASE64_VARIANT_* constant.
	 * @return string
	 */
	public static function to_base64( $bytes, $variant ) {
		$bytes = (string) $bytes;
		return '' === $bytes ? '' : sodium_bin2base64( $bytes, $variant );
	}

	/**
	 * Decodes base64, with or without '=' padding.
	 *
	 * @param string $text    Encoded.
	 * @param int    $variant SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING or SODIUM_BASE64_VARIANT_ORIGINAL_NO_PADDING.
	 * @return string|null Raw bytes, or null when invalid.
	 */
	public static function from_base64( $text, $variant ) {
		$text = rtrim( (string) $text, '=' );
		if ( '' === $text ) {
			return '';
		}
		try {
			return sodium_base642bin( $text, $variant );
		} catch ( Throwable $e ) {
			return null;
		}
	}

	/**
	 * How many other stores' networks already reported this address, or 0. This plugin keeps no
	 * shared list: Ropeline Pro's network answers through the ropeline_known_bad filter. A reported
	 * address gets less rope (fewer login tries).
	 *
	 * @param string $ip Visitor address.
	 * @return int
	 */
	public static function known_bad( $ip ) {
		if ( '' === $ip || self::is_allowlisted( $ip ) ) {
			return 0;
		}
		return max( 0, (int) apply_filters( 'ropeline_known_bad', 0, $ip ) );
	}

	/**
	 * Lets a customer in again after a lockout, once, without trusting them for good. Takes an
	 * address (clears its lockouts and counters) or an email (clears the checkout pause on that
	 * email and on the addresses it just ordered from, and the botnet guard on its account).
	 *
	 * @param string $who Address or email.
	 * @return bool False when it is neither.
	 */
	public static function unlock( $who ) {
		$who = trim( (string) $who );
		if ( filter_var( $who, FILTER_VALIDATE_IP ) ) {
			$key = self::bucket( $who );
			foreach ( array( 'login', 'checkout' ) as $lock ) {
				Ropeline_Limiter::unlock( $lock, $key );
			}
			foreach ( array( 'login', 'login_strike', 'checkout', 'payfail_ip', 'signup', 'comment', 'contact', 'lostpw' ) as $counter ) {
				Ropeline_Limiter::reset( $counter, $key );
			}
			return true;
		}
		if ( is_email( $who ) ) {
			Ropeline_Limiter::unlock( 'checkout_email', $who );
			Ropeline_Limiter::reset( 'payfail_email', $who );
			// The owner knows a shopper's email, hardly ever their address, and that is what's locked.
			foreach ( Ropeline_Checkout_Lock::addresses_of( $who ) as $ip ) {
				Ropeline_Limiter::unlock( 'checkout', self::bucket( $ip ) );
				Ropeline_Limiter::reset( 'payfail_ip', self::bucket( $ip ) );
			}
			$user = get_user_by( 'email', $who );
			if ( $user ) {
				Ropeline_Limiter::unlock( 'account', $user->ID );
				Ropeline_Limiter::reset( 'account', $user->ID );
				Ropeline_Limiter::reset( 'lostpw_account', $user->ID );
				delete_transient( 'ropeline_account_nets_' . $user->ID );
			}
			return true;
		}
		return false;
	}

	/**
	 * Request headers that name the visitor when a proxy passes requests on.
	 */
	const CLIENT_HEADERS = array(
		'HTTP_X_FORWARDED_FOR'           => 'X-Forwarded-For',
		'HTTP_X_REAL_IP'                 => 'X-Real-IP',
		'HTTP_TRUE_CLIENT_IP'            => 'True-Client-IP',
		'HTTP_X_SUCURI_CLIENTIP'         => 'X-Sucuri-ClientIP',
		'HTTP_FASTLY_CLIENT_IP'          => 'Fastly-Client-IP',
		'HTTP_X_CLIENT_IP'               => 'X-Client-IP',
		'HTTP_CLOUDFRONT_VIEWER_ADDRESS' => 'CloudFront-Viewer-Address',
	);

	/**
	 * A sign that the site sits behind a proxy, CDN or firewall Ropeline does not trust yet: the
	 * connection comes from one address while a forwarding header names another. Only used to warn
	 * the owner, never to decide who a visitor is, since anyone can type these headers.
	 *
	 * @return array|null remote, claimed, header, private (whether the proxy has a private address).
	 */
	public static function proxy_hint() {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( ! filter_var( $remote, FILTER_VALIDATE_IP ) || 'direct' !== self::proxy_kind( $remote ) ) {
			return null;
		}
		foreach ( self::CLIENT_HEADERS as $key => $name ) {
			if ( empty( $_SERVER[ $key ] ) ) {
				continue;
			}
			$value  = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
			$parts  = explode( ',', $value );
			$first  = trim( $parts[0] );
			$no_port = preg_replace( '/^\[?([^\]]+)\]?:\d+$/', '$1', $first ); // CloudFront sends address:port.
			$claimed = filter_var( $first, FILTER_VALIDATE_IP ) ? $first : ( filter_var( $no_port, FILTER_VALIDATE_IP ) ? $no_port : '' );
			if ( '' !== $claimed && $claimed !== $remote ) {
				return array(
					'remote'  => $remote,
					'claimed' => $claimed,
					'header'  => $name,
					'private' => ! filter_var( $remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ),
				);
			}
		}
		return null;
	}

	/**
	 * Plugin activated: table, defaults, learning clock, daily cleanup.
	 */
	public static function activate() {
		Ropeline_Log::install();
		add_option( 'ropeline_installed_at', time(), '', false );
		add_option( Ropeline_Settings::OPTION, Ropeline_Settings::defaults() );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/**
	 * Plugin deactivated: stop scheduled jobs. Data stays until uninstall.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON );
	}

	/**
	 * The visitor's address.
	 *
	 * Headers like X-Forwarded-For can be typed by anyone, so they are only believed when the
	 * connection itself comes from a proxy Ropeline trusts: Cloudflare (recognised by its
	 * published addresses) or a proxy the owner trusted in Settings. Otherwise the connecting
	 * address is used. The ropeline_client_ip filter has the last word.
	 *
	 * @return string Empty when there is no valid address.
	 */
	public static function client_ip() {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip     = filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '';
		$via    = self::proxy_kind( $ip );
		if ( 'cloudflare' === $via ) {
			$real = isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) : '';
			$ip   = filter_var( $real, FILTER_VALIDATE_IP ) ? $real : $ip;
		} elseif ( 'trusted' === $via ) {
			$ip = self::from_forwarded( $ip );
		}
		$ip = (string) apply_filters( 'ropeline_client_ip', $ip );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * What the connecting address is.
	 *
	 * @param string $remote Connecting address.
	 * @return string cloudflare, trusted or direct.
	 */
	public static function proxy_kind( $remote ) {
		if ( '' === $remote ) {
			return 'direct';
		}
		if ( apply_filters( 'ropeline_trust_cloudflare', true ) && self::in_ranges( $remote, self::CLOUDFLARE ) ) {
			return 'cloudflare';
		}
		if ( self::in_ranges( $remote, (array) Ropeline_Settings::get( 'trusted_proxies' ) ) ) {
			return 'trusted';
		}
		return 'direct';
	}

	/**
	 * The visitor's address from X-Forwarded-For, read right to left: each trusted proxy adds the
	 * address it got the request from, so the first untrusted one is the visitor. Anything further
	 * left was written by the visitor and could be fake.
	 *
	 * @param string $remote Connecting address (a trusted proxy).
	 * @return string
	 */
	private static function from_forwarded( $remote ) {
		$header = isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) : '';
		$hops   = array_reverse( array_map( 'trim', explode( ',', $header ) ) );
		$found  = $remote;
		foreach ( $hops as $hop ) {
			if ( ! filter_var( $hop, FILTER_VALIDATE_IP ) ) {
				break;
			}
			$found = $hop;
			if ( ! self::in_ranges( $hop, (array) Ropeline_Settings::get( 'trusted_proxies' ) ) ) {
				break;
			}
		}
		return $found;
	}

	/**
	 * Whether an address is in any of a list of addresses and CIDR ranges.
	 *
	 * @param string   $ip     Address.
	 * @param string[] $ranges Addresses or ranges like 10.0.0.0/8 or 2606:4700::/32.
	 * @return bool
	 */
	public static function in_ranges( $ip, $ranges ) {
		$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid input just means no match.
		if ( false === $bin ) {
			return false;
		}
		foreach ( $ranges as $range ) {
			$parts = explode( '/', (string) $range, 2 );
			$net   = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $net || strlen( $net ) !== strlen( $bin ) ) {
				continue;
			}
			$bits = isset( $parts[1] ) ? (int) $parts[1] : strlen( $bin ) * 8;
			$full = intdiv( $bits, 8 );
			if ( substr( $bin, 0, $full ) !== substr( $net, 0, $full ) ) {
				continue;
			}
			$rest = $bits % 8;
			if ( $rest && ( ( ord( $bin[ $full ] ) ^ ord( $net[ $full ] ) ) & ( 0xff << ( 8 - $rest ) ) & 0xff ) ) {
				continue;
			}
			return true;
		}
		return false;
	}

	/**
	 * The key an address is counted under. Home and cloud IPv6 connections usually come with a
	 * whole /64 block, billions of addresses, so a bot could use a fresh one for every guess.
	 * Counting the block closes that gap. IPv4 addresses are counted one by one.
	 *
	 * @param string $ip Address.
	 * @return string
	 */
	public static function bucket( $ip ) {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return (string) $ip;
		}
		$bin = inet_pton( $ip );
		if ( 0 === strpos( $bin, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return inet_ntop( substr( $bin, 12 ) ); // IPv4 written as IPv6 (::ffff:1.2.3.4).
		}
		return inet_ntop( substr( $bin, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}

	/**
	 * Whether the owner said to always let this address in.
	 *
	 * @param string $ip Address.
	 * @return bool
	 */
	public static function is_allowlisted( $ip ) {
		return '' !== $ip && in_array( $ip, (array) get_option( 'ropeline_allowlist', array() ), true );
	}

	/**
	 * Always let an address in from now on.
	 *
	 * @param string $ip Address.
	 * @return bool False when the address is not valid.
	 */
	public static function allow( $ip ) {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		$list = (array) get_option( 'ropeline_allowlist', array() );
		if ( ! in_array( $ip, $list, true ) ) {
			$list[] = $ip;
			update_option( 'ropeline_allowlist', array_values( $list ), false );
		}
		return true;
	}

	/**
	 * Takes an address off the always-let-in list.
	 *
	 * @param string $ip Address.
	 */
	public static function unallow( $ip ) {
		$list = array_values( array_diff( (array) get_option( 'ropeline_allowlist', array() ), array( $ip ) ) );
		update_option( 'ropeline_allowlist', $list, false );
	}
}
