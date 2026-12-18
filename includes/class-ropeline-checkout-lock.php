<?php
/**
 * The checkout lock: after 5 failed payments in an hour, a connection can't check out for an hour.
 *
 * Card testers run stolen card numbers through a store's checkout to find the ones that work. This
 * stops the simplest kind, a bot trying card after card from one connection. It covers the checkout
 * block (Store API), classic checkout and the page for paying an existing order.
 *
 * When Ropeline Pro guards the checkout, this stands down and Pro's checks take over. They share the
 * same counters and locks, so nothing is counted twice, or forgotten on the day a store upgrades.
 *
 * @package Ropeline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Locks card testers out of checkout.
 */
class Ropeline_Checkout_Lock {

	const ERROR = 'ropeline_checkout';

	/**
	 * Order meta: the address that placed the order, for when its payment fails later. Ropeline Pro
	 * reads the same one.
	 */
	const IP = '_ropeline_ip';

	/**
	 * Whether Ropeline can tell this store's shoppers apart: yes, no, or not known yet (see look()).
	 */
	const SIGHT = 'ropeline_tells_shoppers_apart';

	/**
	 * Hooks in.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'look' ) );
		add_filter( 'woocommerce_privacy_remove_order_personal_data_meta', array( __CLASS__, 'erase' ) );
		if ( ! Ropeline_Settings::get( 'checkout_lock' ) ) {
			return;
		}
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'classic' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'tag_order' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'store_api' ), 10, 2 );
		add_action( 'wp', array( __CLASS__, 'order_pay' ), 19 ); // Just before WooCommerce handles the pay form at 20.
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'failed' ), 10, 2 );
	}

	/**
	 * The limits, adjustable with the ropeline_checkout_limits filter, as in Ropeline Pro.
	 *
	 * @return array
	 */
	public static function limits() {
		return wp_parse_args(
			(array) apply_filters( 'ropeline_checkout_limits', array() ),
			array(
				'fails'        => 5,
				'fails_window' => HOUR_IN_SECONDS,
				'lock'         => HOUR_IN_SECONDS,
			)
		);
	}

	/**
	 * Whether Ropeline Pro guards the checkout, so this door stands down.
	 *
	 * @return bool
	 */
	public static function pro_has_it() {
		return (bool) apply_filters( 'ropeline_guards_checkout', false );
	}

	/**
	 * Notes whether Ropeline can tell this store's shoppers apart. Behind a proxy or CDN it doesn't
	 * know, every shopper seems to come from the proxy's address, and locking that would close the
	 * checkout for everyone. A shopper can type any header, so theirs don't count. The owner's own
	 * visits to wp-admin come the same way shoppers do, so those decide: until one is seen, and while
	 * they show an unknown proxy, nobody is locked out.
	 */
	public static function look() {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$hint = Ropeline_Plugin::proxy_hint();
		$now  = ! $hint || get_option( 'ropeline_proxy_dismissed' ) === $hint['remote'] ? 'yes' : 'no';
		if ( get_option( self::SIGHT ) !== $now ) {
			update_option( self::SIGHT, $now );
		}
	}

	/**
	 * Whether Ropeline can tell this store's shoppers apart.
	 *
	 * @return bool
	 */
	public static function tells_shoppers_apart() {
		return 'yes' === get_option( self::SIGHT );
	}

	/**
	 * What the lock does on this store right now: pro (Ropeline Pro's own checkout protection takes
	 * over), off (switched off in Settings), watching (set to never block), waiting (no administrator
	 * has opened wp-admin since it was installed or updated, so it doesn't know yet whether it can tell
	 * shoppers apart), proxy (it can't), learning (the first week: it only locks during a burst) or on.
	 *
	 * @return string
	 */
	public static function state() {
		if ( self::pro_has_it() ) {
			return 'pro';
		}
		if ( ! Ropeline_Settings::get( 'checkout_lock' ) ) {
			return 'off';
		}
		if ( 'on' === Ropeline_Settings::get( 'learning' ) ) {
			return 'watching';
		}
		if ( ! self::tells_shoppers_apart() ) {
			return 'no' === get_option( self::SIGHT ) ? 'proxy' : 'waiting';
		}
		return Ropeline_Settings::is_learning() ? 'learning' : 'on';
	}

	/**
	 * The same in a sentence, for the card-testing email and the warnings in wp-admin.
	 *
	 * @return string
	 */
	public static function in_words() {
		$limits = self::limits();
		switch ( self::state() ) {
			case 'pro':
				return __( 'Ropeline Pro\'s checkout protection is switched on for this store.', 'ropeline' );
			case 'off':
				return __( 'Ropeline can lock card testers out of checkout, but that is switched off in its settings.', 'ropeline' );
			case 'waiting':
				return __( 'Open wp-admin once and Ropeline starts locking card testers out of your checkout. It needs one visit from an administrator first, to check that it can tell your shoppers apart.', 'ropeline' );
			case 'proxy':
				return __( 'Ropeline can\'t lock card testers out of checkout yet: your site seems to be behind a proxy it doesn\'t know, so all your shoppers look like one address. The Ropeline page in wp-admin shows how to fix that.', 'ropeline' );
			case 'watching':
				return __( 'Ropeline is set to watch and never block, so it isn\'t locking card testers out of checkout.', 'ropeline' );
			case 'learning':
				/* translators: 1: number of failed payments, 2: number of failed payments */
				return sprintf( __( 'In its first 7 days Ropeline only watches, with one exception: once %1$s payments fail within an hour, it locks any address with %2$s failed payments out of checkout for an hour.', 'ropeline' ), number_format_i18n( Ropeline_Glance::CARD_TESTING ), number_format_i18n( $limits['fails'] ) );
			default:
				/* translators: %s: number of failed payments */
				return sprintf( __( 'Ropeline locks an address out of checkout for an hour after %s failed payments in an hour.', 'ropeline' ), number_format_i18n( $limits['fails'] ) );
		}
	}

	/**
	 * Classic checkout.
	 *
	 * @param array    $data   Posted checkout data.
	 * @param WP_Error $errors Errors so far.
	 */
	public static function classic( $data, $errors ) {
		if ( ! is_wp_error( $errors ) || $errors->has_errors() ) {
			return; // WooCommerce already turned it down: a missing field, say.
		}
		$message = self::guard();
		if ( $message ) {
			$errors->add( self::ERROR, $message );
		}
	}

	/**
	 * Remembers the address on classic checkout orders.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function tag_order( $order ) {
		if ( self::pro_has_it() ) {
			return;
		}
		$order->update_meta_data( self::IP, Ropeline_Plugin::client_ip() );
		self::retry( $order );
	}

	/**
	 * WooCommerce reuses a failed order when the same shopper tries again, so a second decline would
	 * leave its status unchanged and never count: a bot keeping one session could try card after
	 * card. Paying again puts the order back to pending, as a new one would be, so every decline counts.
	 *
	 * @param WC_Order $order Order about to be paid.
	 */
	private static function retry( $order ) {
		if ( $order->has_status( 'failed' ) ) {
			$order->set_status( 'pending' );
		}
	}

	/**
	 * The checkout block and Store API, including paying for an existing order.
	 *
	 * @param WC_Order        $order   Order.
	 * @param WP_REST_Request $request Request.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the checkout is locked.
	 */
	public static function store_api( $order, $request ) {
		if ( self::pro_has_it() || ! $request instanceof WP_REST_Request || 'POST' !== $request->get_method() ) {
			return; // PUT and PATCH only save form progress.
		}
		$order->update_meta_data( self::IP, Ropeline_Plugin::client_ip() );
		$message = self::guard();
		if ( $message && class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( esc_html( self::ERROR ), esc_html( $message ), 429 );
		}
	}

	/**
	 * The form on the page for paying an existing order.
	 */
	public static function order_pay() {
		global $wp;
		// phpcs:disable WordPress.Security.NonceVerification -- WooCommerce checks the nonce right after this; Ropeline only reads.
		if ( ! isset( $_POST['woocommerce_pay'], $_GET['key'] ) || empty( $wp->query_vars['order-pay'] ) || ! function_exists( 'wc_get_order' ) || self::pro_has_it() ) {
			return;
		}
		$order = wc_get_order( absint( $wp->query_vars['order-pay'] ) );
		$key   = sanitize_text_field( wp_unslash( $_GET['key'] ) );
		if ( ! $order || ! hash_equals( $order->get_order_key(), $key ) ) {
			return;
		}
		$order->update_meta_data( self::IP, Ropeline_Plugin::client_ip() );
		$message = self::guard();
		if ( $message ) {
			wc_add_notice( $message, 'error' );
			unset( $_POST['woocommerce_pay'] ); // WooCommerce skips payment without it.
		} else {
			self::retry( $order );
		}
		$order->save();
		// phpcs:enable
	}

	/**
	 * Decides on one checkout attempt, and logs the ones from a locked address.
	 *
	 * @return string What to tell the shopper when it's blocked, or '' when it may go on.
	 */
	private static function guard() {
		$ip = Ropeline_Plugin::client_ip();
		if ( '' === $ip || self::pro_has_it() || ! Ropeline_Limiter::locked_until( 'checkout', Ropeline_Plugin::bucket( $ip ) ) ) {
			return '';
		}
		$reason = __( 'Checkout from an address locked after failed payments', 'ropeline' );
		if ( Ropeline_Plugin::is_allowlisted( $ip ) ) {
			Ropeline_Log::add( 'checkout', 'allowed', $reason );
			return '';
		}
		if ( ! in_array( self::state(), array( 'on', 'learning' ), true ) ) {
			Ropeline_Log::add( 'checkout', 'watched', $reason ); // Something changed since the lock began.
			return '';
		}
		Ropeline_Log::add( 'checkout', 'blocked', $reason );
		return __( 'Several card payments were declined, so checkout is paused for an hour to protect you from card fraud. If you need to order now, please contact the store.', 'ropeline' );
	}

	/**
	 * Whether an address that reaches the limit is only noted, not locked out.
	 *
	 * Learning mode blocks nobody, with one exception in its first week: when enough payments fail in
	 * an hour to look like card testing, the store is under attack now, and one that installed Ropeline
	 * because of it can't wait a week. "Always: watch, never block" has no exceptions.
	 *
	 * Nor is a private address ever locked on a live store: no shopper on the internet has one, so it's
	 * a proxy that doesn't say whom it passes on, and everyone may be behind it.
	 *
	 * @param string $ip          Address.
	 * @param int    $store_fails Failed payments across the store in the last hour.
	 * @return bool
	 */
	private static function only_watching( $ip, $store_fails ) {
		$state = self::state();
		if ( 'on' !== $state && ( 'learning' !== $state || $store_fails < Ropeline_Glance::CARD_TESTING ) ) {
			return true;
		}
		return ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) && ! self::is_local_site();
	}

	/**
	 * Whether this is a store on someone's own computer, where every address is private.
	 *
	 * @return bool
	 */
	private static function is_local_site() {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return 'local' === wp_get_environment_type() || in_array( $host, array( 'localhost', '127.0.0.1', '[::1]' ), true ) || 1 === preg_match( '/\.(local|localhost|test)$/', $host );
	}

	/**
	 * The addresses an email's orders came from in the last day, so "Unlock" can take the email a
	 * locked-out shopper writes from.
	 *
	 * @param string $email Billing email.
	 * @return string[]
	 */
	public static function addresses_of( $email ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$orders = wc_get_orders(
			array(
				'billing_email' => $email,
				'date_created'  => '>' . ( time() - DAY_IN_SECONDS ),
				'limit'         => 50,
				'orderby'       => 'date',
				'order'         => 'DESC',
			)
		);
		$ips    = array();
		foreach ( $orders as $order ) {
			$ips[] = (string) $order->get_meta( self::IP );
		}
		return array_values( array_unique( array_filter( $ips ) ) );
	}

	/**
	 * Adds the address Ropeline keeps on an order to what WooCommerce clears when it erases a
	 * customer's data.
	 *
	 * @param array $meta Order data to clear: key => kind.
	 * @return array
	 */
	public static function erase( $meta ) {
		return array_merge( (array) $meta, array( self::IP => 'ip' ) );
	}

	/**
	 * A payment failed: counts it against the address that placed the order, and locks that address
	 * out of checkout at the limit.
	 *
	 * @param int           $order_id Order ID.
	 * @param WC_Order|null $order    Order.
	 */
	public static function failed( $order_id, $order = null ) {
		// A subscription renewing by itself: no shopper is trying cards, and the address on the order was
		// copied from the one that started the subscription.
		if ( self::pro_has_it() || doing_action( 'woocommerce_scheduled_subscription_payment' ) || doing_action( 'woocommerce_scheduled_subscription_payment_retry' ) ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		$ip    = $order ? (string) $order->get_meta( self::IP ) : '';
		if ( '' === $ip ) {
			return; // Not placed at a checkout this lock watches: an order typed in wp-admin, say.
		}
		$limits = self::limits();
		$store  = Ropeline_Limiter::hit( 'payfail_store', 'store', HOUR_IN_SECONDS );
		$key    = Ropeline_Plugin::bucket( $ip );
		if ( Ropeline_Plugin::is_allowlisted( $ip ) || Ropeline_Limiter::hit( 'payfail_ip', $key, $limits['fails_window'] ) < $limits['fails'] ) {
			return;
		}
		Ropeline_Limiter::reset( 'payfail_ip', $key );
		/* translators: 1: number of failed payments, 2: how long */
		$reason = sprintf( __( 'Locked checkout for this address for %2$s after %1$d failed payments', 'ropeline' ), $limits['fails'], human_time_diff( 0, $limits['lock'] ) );
		if ( self::only_watching( $ip, $store ) ) {
			Ropeline_Log::add( 'checkout', 'watched', __( 'Would have: ', 'ropeline' ) . $reason, $ip );
			do_action( 'ropeline_would_block', 'checkout' );
			return;
		}
		Ropeline_Limiter::lock( 'checkout', $key, $limits['lock'] );
		Ropeline_Log::add( 'checkout', 'blocked', $reason, $ip );
	}
}
