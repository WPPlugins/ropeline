<?php
/**
 * Ropeline at a glance, outside its own screens: a Dashboard widget, an admin bar alert during
 * a card-testing attack, and Site Health checks.
 *
 * @package Ropeline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Small reminders of what Ropeline is doing.
 */
class Ropeline_Glance {

	/**
	 * Where the failed-payment count is kept between hourly counts.
	 */
	const FAILED = 'ropeline_failed_payments';

	/**
	 * Failed payments in 24 hours that look like card testing. This many inside an hour emails the owner.
	 */
	const CARD_TESTING = 10;

	/**
	 * When the last card-testing email went out.
	 */
	const ALARM = 'ropeline_card_alarm';

	/**
	 * Hooks in.
	 */
	public static function init() {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		add_filter( 'site_status_tests', array( __CLASS__, 'site_health' ) );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'payment_failed' ) );
	}

	/**
	 * Counts a failed WooCommerce payment, and emails the owner when CARD_TESTING of them come
	 * inside an hour on a store Ropeline Pro doesn't guard (it sends its own). Card testing tends to start at night,
	 * when nobody is looking at wp-admin. At most one email a day; once it's sent, failures aren't
	 * counted again until the next day, so a long attack costs no extra work.
	 *
	 * @return bool Whether the email went out.
	 */
	public static function payment_failed() {
		if ( apply_filters( 'ropeline_guards_checkout', false ) || ! Ropeline_Settings::get( 'card_alarm' ) ) {
			return false;
		}
		if ( Ropeline_Limiter::now() - (int) get_option( self::ALARM, 0 ) < DAY_IN_SECONDS ) {
			return false;
		}
		$failed = Ropeline_Limiter::hit( 'payfail_alarm', 'store', HOUR_IN_SECONDS );
		if ( $failed < self::CARD_TESTING ) {
			return false;
		}
		update_option( self::ALARM, Ropeline_Limiter::now(), false );
		Ropeline_Limiter::reset( 'payfail_alarm', 'store' );
		delete_transient( self::FAILED ); // So the Overview and the admin bar show it straight away.
		return self::alarm_email( $failed );
	}

	/**
	 * The card-testing email: what's happening, what this plugin is doing about it, what to do now, and
	 * what Ropeline Pro adds.
	 *
	 * @param int $failed Failed payments in the last hour.
	 * @return bool Whether WordPress sent it.
	 */
	public static function alarm_email( $failed ) {
		require_once ROPELINE_DIR . 'includes/class-ropeline-admin.php'; // The trial link; payments also fail outside wp-admin.
		$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$lines = array(
			/* translators: %s: number of failed payments */
			sprintf( __( '%s payments failed on your store in the last hour.', 'ropeline' ), number_format_i18n( $failed ) ),
			'',
			__( 'A burst like this is often card testing: bots trying stolen card numbers on your checkout, one after another. Left alone it can bring chargebacks, card fees and trouble with your payment provider.', 'ropeline' ),
			'',
			Ropeline_Checkout_Lock::in_words(),
			'',
			__( 'What to do now:', 'ropeline' ),
			'- ' . __( 'Look at your newest orders. Don\'t ship any that look odd.', 'ropeline' ),
			'- ' . __( 'Turn on your payment provider\'s fraud rules (in Stripe, that\'s Radar).', 'ropeline' ),
			'- ' . __( 'Step by step:', 'ropeline' ) . ' https://getropeline.com/card-testing',
			'',
			Ropeline_Lookback::what_pro_adds() . ' ' . __( 'Try it free for a week, no card:', 'ropeline' ),
			Ropeline_Admin::trial_url(),
			__( 'Rather not set it up alone? When you start the free week, you can ask the person who builds Ropeline to set it up with you on a screen-share, while those calls last.', 'ropeline' ),
			'',
			__( 'Ropeline sends this at most once a day. To stop these emails, untick "Email me when payments start failing in a burst" in Ropeline\'s settings:', 'ropeline' ),
			admin_url( 'admin.php?page=ropeline-settings' ),
		);
		return wp_mail(
			(string) apply_filters( 'ropeline_report_email', get_option( 'admin_email' ) ),
			/* translators: 1: site name, 2: number of failed payments */
			sprintf( __( '[%1$s] %2$s failed payments in an hour: card testing?', 'ropeline' ), $site, number_format_i18n( $failed ) ),
			implode( "\n", $lines )
		);
	}

	/**
	 * Registers the Dashboard widget for people who manage the site.
	 */
	public static function dashboard() {
		if ( current_user_can( 'manage_options' ) ) {
			wp_add_dashboard_widget( 'ropeline_glance', __( 'Ropeline', 'ropeline' ), array( __CLASS__, 'widget' ) );
		}
	}

	/**
	 * The Dashboard widget: this week in one line, then what needs looking at. It never mentions
	 * Ropeline Pro: that stays on Ropeline's own screens.
	 */
	public static function widget() {
		$counts  = Ropeline_Log::counts( 7 );
		$stopped = 0;
		foreach ( array( 'login', 'signup', 'checkout', 'form' ) as $door ) {
			$stopped += isset( $counts[ $door ]['blocked'] ) ? (int) $counts[ $door ]['blocked'] : 0;
		}
		echo '<p style="font-size:14px;margin-top:0">';
		echo wp_kses(
			sprintf(
				/* translators: %s: number of bots */
				__( 'This week Ropeline stopped <strong>%s bots</strong>.', 'ropeline' ),
				number_format_i18n( $stopped )
			),
			array( 'strong' => array() )
		);
		echo '</p>';
		if ( self::under_attack() ) {
			echo '<p style="color:#a3233a"><strong>' . esc_html__( 'A card-testing attack is being held off right now.', 'ropeline' ) . '</strong></p>';
		} elseif ( Ropeline_Settings::is_learning() ) {
			echo '<p>' . ( self::locks_in_a_burst()
				? esc_html__( 'Learning mode: watching and recording. The only thing it blocks yet is card testing, in a burst of failed payments.', 'ropeline' )
				: esc_html__( 'Learning mode: watching and recording, not blocking yet.', 'ropeline' ) ) . '</p>';
		}
		if ( self::card_testing_suspected() ) {
			printf(
				'<p style="color:#a3233a"><strong>%s</strong> <a href="https://getropeline.com/card-testing" target="_blank" rel="noopener">%s</a></p>',
				esc_html(
					sprintf(
						/* translators: %s: number of failed payments */
						_n( '%s failed payment in 24 hours: this looks like card testing.', '%s failed payments in 24 hours: this looks like card testing.', self::failed_payments(), 'ropeline' ),
						number_format_i18n( self::failed_payments() )
					)
				),
				esc_html__( 'What to do', 'ropeline' )
			);
		}
		printf( '<p><a href="%s">%s</a></p>', esc_url( admin_url( 'admin.php?page=ropeline' ) ), esc_html__( 'See what happened', 'ropeline' ) );
	}

	/**
	 * Failed WooCommerce payments in the last 24 hours, counted at most once an hour. A burst of them
	 * is the clearest sign of card testing: bots trying stolen cards on the checkout.
	 *
	 * @return int
	 */
	public static function failed_payments() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		$count = get_transient( self::FAILED );
		if ( false === $count ) {
			$count = count(
				wc_get_orders(
					array(
						'status'       => array( 'wc-failed' ),
						'date_created' => '>' . ( time() - DAY_IN_SECONDS ),
						'limit'        => self::CARD_TESTING * 50,
						'return'       => 'ids',
					)
				)
			);
			set_transient( self::FAILED, $count, HOUR_IN_SECONDS );
		}
		return (int) $count;
	}

	/**
	 * Whether this is a store in its first week that would still lock card testers out of checkout.
	 *
	 * @return bool
	 */
	public static function locks_in_a_burst() {
		return class_exists( 'WooCommerce' ) && 'learning' === Ropeline_Checkout_Lock::state();
	}

	/**
	 * Whether the failed payments look like card testing on a store Ropeline Pro doesn't guard.
	 *
	 * @return bool
	 */
	public static function card_testing_suspected() {
		return ! apply_filters( 'ropeline_guards_checkout', false ) && self::failed_payments() >= self::CARD_TESTING;
	}

	/**
	 * Whether Ropeline Pro's checkout protection is holding off a card-testing attack right now.
	 *
	 * @return bool
	 */
	private static function under_attack() {
		return (bool) apply_filters( 'ropeline_under_attack', false );
	}

	/**
	 * A red admin bar item while attack mode is on, or while failed payments look like card testing
	 * on a store Ropeline Pro doesn't guard, so the owner notices on any screen.
	 *
	 * @param WP_Admin_Bar $bar Admin bar.
	 */
	public static function admin_bar( $bar ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( self::under_attack() ) {
			$id    = 'ropeline-attack';
			$title = __( 'Card-testing attack: Ropeline is on it', 'ropeline' );
		} elseif ( self::card_testing_suspected() ) {
			$id = 'ropeline-card-testing';
			/* translators: %s: number of failed payments */
			$title = sprintf( _n( 'Card testing? %s failed payment in 24 hours', 'Card testing? %s failed payments in 24 hours', self::failed_payments(), 'ropeline' ), number_format_i18n( self::failed_payments() ) );
		} else {
			return;
		}
		$bar->add_node(
			array(
				'id'    => $id,
				'title' => '<span style="background:#a3233a;color:#fff;padding:2px 8px;border-radius:3px">' . esc_html( $title ) . '</span>',
				'href'  => admin_url( 'admin.php?page=ropeline' ),
			)
		);
	}

	/**
	 * Adds Ropeline's checks to Tools > Site Health.
	 *
	 * @param array $tests Tests.
	 * @return array
	 */
	public static function site_health( $tests ) {
		$tests['direct']['ropeline_proxy']    = array(
			'label' => __( 'Ropeline can see visitor addresses', 'ropeline' ),
			'test'  => array( __CLASS__, 'health_proxy' ),
		);
		$tests['direct']['ropeline_learning'] = array(
			'label' => __( 'Ropeline is blocking bots', 'ropeline' ),
			'test'  => array( __CLASS__, 'health_learning' ),
		);
		return $tests;
	}

	/**
	 * Site Health: behind a proxy Ropeline does not trust, every visitor looks the same.
	 *
	 * @return array
	 */
	public static function health_proxy() {
		$hint   = Ropeline_Plugin::proxy_hint();
		$behind = $hint && $hint['private'];
		$remote = $hint ? $hint['remote'] : '';
		$result = array(
			'label'       => __( 'Ropeline can see visitor addresses', 'ropeline' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Security', 'ropeline' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Ropeline tells visitors apart by their address, so a lockout only affects the bot that earned it.', 'ropeline' ) . '</p>',
			'test'        => 'ropeline_proxy',
		);
		if ( $behind ) {
			$result['label']       = __( 'Ropeline sees every visitor as your proxy', 'ropeline' );
			$result['status']      = 'critical';
			$result['badge']['color'] = 'red';
			$result['description'] = '<p>' . esc_html(
				sprintf(
					/* translators: %s: an IP address */
					__( 'Every visitor reaches WordPress from %s, which looks like a load balancer or proxy. Until Ropeline trusts it, one lockout would lock out every visitor.', 'ropeline' ),
					$remote
				)
			) . '</p>';
			$result['actions'] = sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=ropeline' ) ), esc_html__( 'Trust this proxy in Ropeline', 'ropeline' ) );
		} elseif ( $hint && get_option( 'ropeline_proxy_dismissed' ) !== $hint['remote'] ) {
			$result['label']       = __( 'Ropeline may be seeing a CDN instead of your visitors', 'ropeline' );
			$result['status']      = 'recommended';
			$result['description'] = '<p>' . esc_html(
				sprintf(
					/* translators: 1: an IP address, 2: a header name */
					__( 'Requests reach WordPress from %1$s with a %2$s header naming someone else. If your site uses a CDN or firewall service, trust it in Ropeline so each visitor is counted separately.', 'ropeline' ),
					$hint['remote'],
					$hint['header']
				)
			) . '</p>';
			$result['actions']     = sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=ropeline' ) ), esc_html__( 'Review in Ropeline', 'ropeline' ) );
		}
		return $result;
	}

	/**
	 * Site Health: learning mode switched on forever means nothing is ever blocked.
	 *
	 * @return array
	 */
	public static function health_learning() {
		$result = array(
			'label'       => __( 'Ropeline is blocking bots', 'ropeline' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Security', 'ropeline' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Ropeline is out of learning mode and stopping bots at the doors you turned on.', 'ropeline' ) . '</p>',
			'test'        => 'ropeline_learning',
		);
		if ( 'on' === Ropeline_Settings::get( 'learning' ) ) {
			$result['label']       = __( 'Ropeline is only watching', 'ropeline' );
			$result['status']      = 'recommended';
			$result['description'] = '<p>' . esc_html__( 'Learning mode is set to "always", so Ropeline records bots but never stops them.', 'ropeline' ) . '</p>';
			$result['actions']     = sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=ropeline-settings' ) ), esc_html__( 'Change learning mode', 'ropeline' ) );
		} elseif ( Ropeline_Settings::is_learning() ) {
			$result['label']       = __( 'Ropeline is learning', 'ropeline' );
			$result['description'] = '<p>' . esc_html(
				sprintf(
					/* translators: %s: time left */
					__( 'For the first week Ropeline only watches. It starts blocking in %s.', 'ropeline' ),
					human_time_diff( time(), time() + Ropeline_Settings::learning_seconds_left() )
				) . ( self::locks_in_a_burst() ? ' ' . __( 'Card testing is the exception: in a burst of failed payments it locks those addresses out of checkout straight away.', 'ropeline' ) : '' )
			) . '</p>';
		}
		return $result;
	}
}
