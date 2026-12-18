<?php
/**
 * Admin screens: Overview (what Ropeline saw) and Settings.
 *
 * @package Ropeline
 */

defined( 'ABSPATH' ) || exit;

require_once ROPELINE_DIR . 'includes/class-ropeline-accounts.php'; // The Overview's fake-account box, wherever the Overview is drawn.
require_once ROPELINE_DIR . 'includes/class-ropeline-lookback.php'; // And its card-testing look-back.

/**
 * The Ropeline menu in wp-admin.
 */
class Ropeline_Admin {

	const CAP  = 'manage_options';
	const SLUG = 'ropeline';

	/**
	 * The review ask: where its answer is kept, how many bots stopped before asking, and
	 * WordPress.org's review form.
	 */
	const REVIEW       = 'ropeline_review_ask';
	const REVIEW_AFTER = 50;
	const REVIEW_URL   = 'https://wordpress.org/support/plugin/ropeline/reviews/#new-post';

	/**
	 * The free-week Pro prompt on the Overview: where the owner's answer is kept, and how many bots
	 * the login must have stopped in the last 7 days before it shows.
	 */
	const PRO_PROMPT       = 'ropeline_pro_prompt';
	const PRO_PROMPT_AFTER = 20;

	/**
	 * Ropeline Pro's free trial, started from here: getropeline.com, where checkout is; the key
	 * its welcome page sends back before Pro is installed, kept for Pro to take when it's activated;
	 * a key's shape; and the store plans by the most paid orders in 30 days each is for (as in
	 * Ropeline Pro; the largest plan takes any number).
	 */
	const PRO_SITE    = 'https://getropeline.com';
	const PRO_KEY     = 'ropeline_pro_key';
	const PRO_FORMAT  = '/^RL(-[A-Z0-9]{5}){4}$/';
	const STORE_SIZES = array(
		'store'      => 500,
		'store_plus' => 3000,
	);
	const PAID_ORDERS = 'ropeline_paid_orders';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_ropeline_allow', array( __CLASS__, 'handle_allow' ) );
		add_action( 'admin_post_ropeline_unallow', array( __CLASS__, 'handle_unallow' ) );
		add_action( 'admin_post_ropeline_trust_proxy', array( __CLASS__, 'handle_trust_proxy' ) );
		add_action( 'admin_post_ropeline_unlock', array( __CLASS__, 'handle_unlock' ) );
		add_action( 'admin_post_ropeline_dismiss_proxy', array( __CLASS__, 'handle_dismiss_proxy' ) );
		add_action( 'admin_post_ropeline_go_live', array( __CLASS__, 'handle_go_live' ) );
		add_action( 'admin_post_ropeline_review', array( __CLASS__, 'handle_review' ) );
		add_action( 'admin_post_ropeline_pro_prompt', array( __CLASS__, 'handle_pro_prompt' ) );
		add_action( 'admin_post_ropeline_save_pro_key', array( __CLASS__, 'handle_save_pro_key' ) );
		add_action( 'admin_post_ropeline_forget_pro_key', array( __CLASS__, 'handle_forget_pro_key' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ROPELINE_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Menu and sub-pages.
	 */
	public static function menu() {
		add_menu_page( __( 'Ropeline', 'ropeline' ), __( 'Ropeline', 'ropeline' ), self::CAP, self::SLUG, array( __CLASS__, 'overview_page' ), self::icon(), 81 );
		add_submenu_page( self::SLUG, __( 'Ropeline overview', 'ropeline' ), __( 'Overview', 'ropeline' ), self::CAP, self::SLUG, array( __CLASS__, 'overview_page' ) );
		add_submenu_page( self::SLUG, __( 'Ropeline settings', 'ropeline' ), __( 'Settings', 'ropeline' ), self::CAP, self::SLUG . '-settings', array( __CLASS__, 'settings_page' ) );
	}

	/**
	 * Menu icon: the velvet rope between two posts. WordPress recolours it to match the admin theme.
	 *
	 * @return string
	 */
	private static function icon() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><g fill="black">'
			. '<circle cx="3" cy="4.4" r="1.6"/><rect x="2.2" y="5.6" width="1.6" height="10"/><rect x="1" y="15.6" width="4" height="1.6" rx=".5"/>'
			. '<circle cx="17" cy="4.4" r="1.6"/><rect x="16.2" y="5.6" width="1.6" height="10"/><rect x="15" y="15.6" width="4" height="1.6" rx=".5"/></g>'
			. '<path d="M3.8 7.2c2.6 4.6 9.8 4.6 12.4 0" fill="none" stroke="black" stroke-width="1.7" stroke-linecap="round"/></svg>';
		return 'data:image/svg+xml;base64,' . Ropeline_Plugin::to_base64( $svg, SODIUM_BASE64_VARIANT_ORIGINAL );
	}

	/**
	 * Registers the settings option so options.php can save it.
	 */
	public static function register_settings() {
		register_setting(
			'ropeline',
			Ropeline_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'Ropeline_Settings', 'sanitize' ),
				'default'           => Ropeline_Settings::defaults(),
			)
		);
	}

	/**
	 * Suggested wording for the site's privacy policy, under Settings > Privacy > Policy Guide.
	 */
	public static function privacy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$paragraphs = array(
			__( 'This site uses Ropeline to protect accounts from bots.', 'ropeline' ),
			__( 'When you log in, create an account or reset a password, Ropeline may record your IP address, the time, and what happened (for example, a failed login and the username that was tried). These records are kept for 30 days and used only to stop attacks.', 'ropeline' ),
			__( 'When you log in, Ropeline sets a cookie named ropeline_device_ followed by your user number. It holds a timestamp and a signature, lasts a year, and lets you keep logging in from this browser if your account is ever under attack.', 'ropeline' ),
		);
		if ( Ropeline_Lookback::has_woocommerce() && ! in_array( Ropeline_Checkout_Lock::state(), array( 'pro', 'off' ), true ) ) {
			$paragraphs[] = __( 'When you place an order, Ropeline notes with it the IP address it came from. If several payments from one address fail within an hour, Ropeline records that address for 30 days and stops it from checking out for an hour. This keeps criminals from testing stolen cards on this site.', 'ropeline' );
		}
		/**
		 * Lets add-ons add to the suggested privacy policy wording.
		 *
		 * @param string[] $paragraphs Plain-text paragraphs.
		 */
		$paragraphs = (array) apply_filters( 'ropeline_privacy_paragraphs', $paragraphs );
		wp_add_privacy_policy_content( 'Ropeline', '<p>' . implode( '</p><p>', array_map( 'esc_html', $paragraphs ) ) . '</p>' );
	}

	/**
	 * Styles, only on Ropeline's own screens.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function assets( $hook ) {
		if ( in_array( $hook, array( 'toplevel_page_ropeline', 'ropeline_page_ropeline-settings' ), true ) ) {
			wp_enqueue_style( 'ropeline-admin', ROPELINE_URL . 'assets/admin.css', array(), ROPELINE_VERSION );
		}
		// With Ropeline Pro on, its own script takes a key sent back from getropeline.com. Inline, so
		// the plugin stays PHP, CSS and text files only.
		if ( 'ropeline_page_ropeline-settings' === $hook && ! self::pro_active() ) {
			wp_register_script( 'ropeline-admin', false, array(), ROPELINE_VERSION, true );
			wp_enqueue_script( 'ropeline-admin' );
			wp_add_inline_script( 'ropeline-admin', self::key_back_script() );
		}
	}

	/**
	 * Settings, before Ropeline Pro is installed: when getropeline.com's welcome page sends the owner
	 * back here with their new key, shows it with a "Save my key" button. The key comes after the #
	 * in the address, which the browser never sends to any server (this site's included). Nothing is
	 * kept until the owner clicks the button.
	 *
	 * @return string
	 */
	public static function key_back_script() {
		return "( function () {\n"
			. "\tvar match = window.location.hash.match( /^#ropeline-key=(RL(?:-[A-Z0-9]{5}){4})$/ );\n"
			. "\tvar box = document.getElementById( 'ropeline-key-back' );\n"
			. "\tif ( ! match || ! box ) {\n\t\treturn;\n\t}\n"
			. "\twindow.history.replaceState( null, '', window.location.pathname + window.location.search );\n"
			. "\tdocument.getElementById( 'ropeline-key-value' ).value = match[ 1 ];\n"
			. "\tdocument.getElementById( 'ropeline-key-shown' ).textContent = match[ 1 ];\n"
			. "\tbox.hidden = false;\n"
			. "} )();\n";
	}

	/**
	 * "Settings" link on the Plugins screen, and on stores, one to the card-testing look-back.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( $links ) {
		$url = admin_url( 'admin.php?page=' . self::SLUG . '-settings' );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'ropeline' ) . '</a>' );
		if ( Ropeline_Lookback::has_woocommerce() ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '#ropeline-lookback' ) ) . '">' . esc_html__( 'Was my store card-tested?', 'ropeline' ) . '</a>' );
		}
		return $links;
	}

	/**
	 * Door names as the owner sees them.
	 *
	 * @return array
	 */
	private static function doors() {
		$doors = array( 'login' => __( 'Login', 'ropeline' ) );
		if ( Ropeline_Lookback::has_woocommerce() && ! Ropeline_Checkout_Lock::pro_has_it() ) {
			$doors['checkout'] = __( 'Checkout', 'ropeline' );
		}
		/**
		 * Doors shown on the Overview. Ropeline Pro adds the ones it guards.
		 *
		 * @param array $doors Key => label.
		 */
		return (array) apply_filters( 'ropeline_doors', $doors );
	}

	/**
	 * Label for what Ropeline did.
	 *
	 * @param string $action Stored action.
	 * @return string
	 */
	private static function action_label( $action ) {
		$labels = array(
			'blocked'  => __( 'Stopped', 'ropeline' ),
			'watched'  => __( 'Watched', 'ropeline' ),
			'allowed'  => __( 'Let in', 'ropeline' ),
			'verified' => __( 'Verified', 'ropeline' ),
		);
		return isset( $labels[ $action ] ) ? $labels[ $action ] : $action;
	}

	/**
	 * Overview: status, the card-testing look-back, money saved, last 7 days per door, recent activity.
	 */
	public static function overview_page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$doors  = self::doors();
		$counts = Ropeline_Log::counts( 7 );
		$events = Ropeline_Log::recent( 50 );
		// The page asks about Ropeline Pro in one place at most: the first below with a reason to. With
		// a key waiting, the only thing left is the last step (waiting_key_box()), so nothing asks.
		$asked = '' !== self::waiting_pro_key();
		?>
		<div class="wrap ropeline">
			<h1><?php esc_html_e( 'Ropeline', 'ropeline' ); ?></h1>
			<?php self::notices(); ?>
			<?php self::proxy_notice(); ?>
			<?php do_action( 'ropeline_overview_top' ); ?>
			<?php $asked = self::card_testing_banner( ! $asked ) || $asked; ?>
			<?php self::status_banner(); ?>
			<?php
			// When the Pro prompt shows, the review ask waits for another page load.
			if ( self::pro_prompt() ) {
				$asked = true;
			} else {
				self::review_ask();
			}
			$asked = Ropeline_Lookback::overview( null, ! $asked ) || $asked;
			?>
			<?php
			if ( has_action( 'ropeline_meter' ) ) {
				do_action( 'ropeline_meter' );
			} else {
				self::meter();
			}
			?>

			<h2><?php esc_html_e( 'Last 7 days', 'ropeline' ); ?></h2>
			<div class="ropeline-doors">
				<?php
				foreach ( $doors as $key => $label ) :
					$c = isset( $counts[ $key ] ) ? $counts[ $key ] : array();
					if ( 'agent' === $key ) {
						$big = isset( $c['verified'] ) ? $c['verified'] : 0;
						/* translators: %s: number of fakes */
						$sub = sprintf( __( 'verified · %s fakes caught', 'ropeline' ), number_format_i18n( isset( $c['watched'] ) ? $c['watched'] : 0 ) );
					} else {
						$stopped = isset( $c['blocked'] ) ? $c['blocked'] : 0;
						$watched = isset( $c['watched'] ) ? $c['watched'] : 0;
						$big     = $stopped + $watched;
						/* translators: 1: number stopped, 2: number watched */
						$sub = sprintf( __( '%1$s stopped · %2$s watched', 'ropeline' ), number_format_i18n( $stopped ), number_format_i18n( $watched ) );
					}
					?>
					<div class="ropeline-door">
						<span class="ropeline-door__label"><?php echo esc_html( $label ); ?></span>
						<strong class="ropeline-door__n"><?php echo esc_html( number_format_i18n( $big ) ); ?></strong>
						<span class="ropeline-door__sub"><?php echo esc_html( $sub ); ?></span>
					</div>
				<?php endforeach; ?>
			</div>

			<?php do_action( 'ropeline_overview_notes' ); ?>

			<?php $asked = Ropeline_Accounts::overview( ! $asked ) || $asked; ?>

			<?php self::pro_teaser( ! $asked ); ?>

			<h2><?php esc_html_e( 'Activity', 'ropeline' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ropeline-unlock">
				<input type="hidden" name="action" value="ropeline_unlock">
				<?php wp_nonce_field( 'ropeline_unlock' ); ?>
				<label for="ropeline-unlock-who"><?php esc_html_e( 'A customer cannot get in?', 'ropeline' ); ?></label>
				<input id="ropeline-unlock-who" type="text" name="who" class="regular-text" placeholder="<?php esc_attr_e( 'Their email address or IP address', 'ropeline' ); ?>">
				<button type="submit" class="button"><?php esc_html_e( 'Unlock', 'ropeline' ); ?></button>
				<span class="description"><?php esc_html_e( 'Lifts their lockouts once. It does not trust them for good.', 'ropeline' ); ?></span>
			</form>
			<?php if ( empty( $events ) ) : ?>
				<p class="ropeline-empty"><?php esc_html_e( 'Nothing yet. When a login fails or a bot knocks, it shows up here.', 'ropeline' ); ?></p>
			<?php else : ?>
				<table class="widefat striped ropeline-log">
					<thead>
						<tr>
							<th><?php esc_html_e( 'When', 'ropeline' ); ?></th>
							<th><?php esc_html_e( 'Door', 'ropeline' ); ?></th>
							<th><?php esc_html_e( 'What happened', 'ropeline' ); ?></th>
							<th><?php esc_html_e( 'Address', 'ropeline' ); ?></th>
							<th><?php esc_html_e( 'Ropeline', 'ropeline' ); ?></th>
							<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'ropeline' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $events as $event ) : ?>
							<tr>
								<td>
									<?php
									/* translators: %s: time since the event, like "5 mins" */
									echo esc_html( sprintf( __( '%s ago', 'ropeline' ), human_time_diff( strtotime( $event->created_at . ' UTC' ) ) ) );
									?>
								</td>
								<td><?php echo esc_html( isset( $doors[ $event->door ] ) ? $doors[ $event->door ] : $event->door ); ?></td>
								<td>
									<?php echo esc_html( $event->reason ); ?>
									<?php if ( (int) $event->hits > 1 ) : ?>
										<span class="ropeline-hits" title="<?php esc_attr_e( 'Times this happened within 10 minutes', 'ropeline' ); ?>">&times;<?php echo esc_html( number_format_i18n( (int) $event->hits ) ); ?></span>
									<?php endif; ?>
								</td>
								<td><?php echo '' !== $event->ip ? '<code>' . esc_html( $event->ip ) . '</code>' : '&mdash;'; ?></td>
								<td><span class="ropeline-chip ropeline-chip--<?php echo esc_attr( $event->action ); ?>"><?php echo esc_html( self::action_label( $event->action ) ); ?></span></td>
								<td>
									<?php
									if ( 'blocked' === $event->action && '' !== $event->ip && ! Ropeline_Plugin::is_allowlisted( $event->ip ) ) {
										self::post_button( 'ropeline_unlock', __( 'Unlock', 'ropeline' ), array( 'who' => $event->ip ) );
									}
									self::allow_control( $event->ip );
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The meter: bots stopped since Ropeline started.
	 */
	private static function meter() {
		$totals  = Ropeline_Log::totals();
		$stopped = 0;
		foreach ( array( 'login', 'signup', 'checkout', 'form' ) as $door ) {
			$stopped += isset( $totals[ $door ] ) ? (int) $totals[ $door ] : 0;
		}
		$since = ! empty( $totals['since'] ) ? (int) $totals['since'] : (int) get_option( 'ropeline_installed_at', time() );
		?>
		<div class="ropeline-meter">
			<div>
				<span class="ropeline-meter__label"><?php esc_html_e( 'Bots stopped', 'ropeline' ); ?></span>
				<strong class="ropeline-meter__n"><?php echo esc_html( number_format_i18n( $stopped ) ); ?></strong>
			</div>
			<p class="ropeline-meter__note">
				<?php
				/* translators: %s: date */
				echo esc_html( sprintf( __( 'Since %s.', 'ropeline' ), wp_date( get_option( 'date_format' ), $since ) ) );
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Warns when the site seems to sit behind a proxy Ropeline does not trust yet, because then
	 * every visitor would look like the proxy and one lockout would hit everyone.
	 */
	private static function proxy_notice() {
		$hint = Ropeline_Plugin::proxy_hint();
		if ( ! $hint ) {
			return;
		}
		if ( $hint['private'] ) {
			?>
			<div class="ropeline-banner ropeline-banner--attack">
				<strong><?php esc_html_e( 'Your site looks like it is behind a proxy or load balancer.', 'ropeline' ); ?></strong>
				<?php
				/* translators: %s: an IP address */
				echo esc_html( sprintf( __( 'Every visitor reaches WordPress from %s, so Ropeline cannot tell them apart. If that address is your host\'s load balancer, trust it so Ropeline uses each visitor\'s real address.', 'ropeline' ), $hint['remote'] ) );
				?>
				<?php self::post_button( 'ropeline_trust_proxy', __( 'Trust this proxy', 'ropeline' ), array( 'ip' => $hint['remote'] ) ); ?>
			</div>
			<?php
			return;
		}
		if ( get_option( 'ropeline_proxy_dismissed' ) === $hint['remote'] ) {
			return;
		}
		?>
		<div class="ropeline-banner ropeline-banner--learning">
			<strong><?php esc_html_e( 'Is your site behind a CDN or firewall service?', 'ropeline' ); ?></strong>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: an IP address, 2: a header name, 3: an IP address */
					__( 'Your visit reached WordPress from %1$s, but its %2$s header says it started at %3$s. Do you use a service like Sucuri or QUIC.cloud? Then trust it, so Ropeline sees each visitor\'s real address. Without that, all your visitors look the same, and one lockout would stop everyone.', 'ropeline' ),
					$hint['remote'],
					$hint['header'],
					$hint['claimed']
				)
			);
			?>
			<?php self::post_button( 'ropeline_trust_proxy', __( 'Trust this proxy', 'ropeline' ), array( 'ip' => $hint['remote'] ) ); ?>
			<?php self::post_button( 'ropeline_dismiss_proxy', __( 'No, it isn\'t', 'ropeline' ), array( 'ip' => $hint['remote'] ) ); ?>
		</div>
		<?php
	}

	/**
	 * The owner says there's no CDN: the question goes away for that address, and the checkout lock
	 * may start (Ropeline_Checkout_Lock::look()).
	 */
	public static function handle_dismiss_proxy() {
		self::require_cap();
		check_admin_referer( 'ropeline_dismiss_proxy' );
		$ip = isset( $_POST['ip'] ) ? sanitize_text_field( wp_unslash( $_POST['ip'] ) ) : '';
		if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			update_option( 'ropeline_proxy_dismissed', $ip, false );
		}
		self::back( 'overview', 'proxy_dismissed' );
	}

	/**
	 * Lifts lockouts for one customer, once.
	 */
	public static function handle_unlock() {
		self::require_cap();
		check_admin_referer( 'ropeline_unlock' );
		$who = isset( $_POST['who'] ) ? sanitize_text_field( wp_unslash( $_POST['who'] ) ) : '';
		if ( Ropeline_Plugin::unlock( $who ) ) {
			self::back( 'overview', 'unlocked', $who );
		}
		self::back( 'overview', 'bad_unlock' );
	}

	/**
	 * Adds the connecting proxy to the trusted list.
	 */
	public static function handle_trust_proxy() {
		self::require_cap();
		check_admin_referer( 'ropeline_trust_proxy' );
		$ip = isset( $_POST['ip'] ) ? sanitize_text_field( wp_unslash( $_POST['ip'] ) ) : '';
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			self::back( 'overview', 'bad_ip' );
		}
		$settings                    = Ropeline_Settings::all();
		$settings['trusted_proxies'] = Ropeline_Settings::clean_proxies( array_merge( (array) $settings['trusted_proxies'], array( $ip ) ) );
		update_option( Ropeline_Settings::OPTION, $settings );
		self::back( 'overview', 'proxy_trusted', $ip );
	}

	/**
	 * Learning mode or live, in one line.
	 */
	private static function status_banner() {
		if ( Ropeline_Settings::is_learning() ) {
			if ( 'on' === Ropeline_Settings::get( 'learning' ) ) {
				$title = __( 'Learning mode is on.', 'ropeline' );
			} else {
				$left = Ropeline_Settings::learning_seconds_left();
				/* translators: %s: time left, like "6 days" */
				$title = sprintf( __( 'Learning mode: %s left.', 'ropeline' ), human_time_diff( time(), time() + $left ) );
			}
			$text  = Ropeline_Glance::locks_in_a_burst()
				/* translators: %s: number of failed payments */
				? sprintf( __( 'Ropeline is watching and recording, but not blocking anyone yet. Card testing is the exception: if %s payments fail within an hour, it locks those addresses out of checkout straight away. Check what it would stop below.', 'ropeline' ), number_format_i18n( Ropeline_Glance::CARD_TESTING ) )
				: __( 'Ropeline is watching and recording, but not blocking anyone yet. Check what it would stop below.', 'ropeline' );
			$class = 'ropeline-banner--learning';
		} else {
			$title = __( 'Ropeline is on.', 'ropeline' );
			$text  = __( 'Bots get stopped at the doors you turned on in Settings.', 'ropeline' );
			$class = 'ropeline-banner--live';
		}
		printf( '<div class="ropeline-banner %s"><strong>%s</strong> %s', esc_attr( $class ), esc_html( $title ), esc_html( $text ) );
		if ( Ropeline_Settings::is_learning() ) {
			self::post_button( 'ropeline_go_live', __( 'Start blocking now', 'ropeline' ) );
		}
		echo '</div>';
	}

	/**
	 * A warning when WooCommerce's failed payments look like card testing and Ropeline Pro doesn't guard
	 * the checkout, with what this plugin is doing about it.
	 *
	 * @param bool $ask Whether it may also offer Ropeline Pro.
	 * @return bool Whether it did.
	 */
	private static function card_testing_banner( $ask ) {
		if ( ! Ropeline_Glance::card_testing_suspected() ) {
			return false;
		}
		$failed = Ropeline_Glance::failed_payments();
		?>
		<div class="ropeline-banner ropeline-banner--attack">
			<strong>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: number of failed payments */
						_n( '%s failed payment in the last 24 hours.', '%s failed payments in the last 24 hours.', $failed, 'ropeline' ),
						number_format_i18n( $failed )
					)
				);
				?>
			</strong>
			<?php echo esc_html( __( 'A burst like this is often card testing: bots trying stolen cards on your checkout.', 'ropeline' ) . ' ' . Ropeline_Checkout_Lock::in_words() . ' ' . __( 'Don\'t ship orders that look odd, and turn on your payment provider\'s fraud rules.', 'ropeline' ) ); ?>
			<a href="https://getropeline.com/card-testing" target="_blank" rel="noopener"><?php esc_html_e( 'What to do now', 'ropeline' ); ?></a>
			<?php if ( $ask ) : ?>
				&middot;
				<a href="<?php echo esc_url( self::trial_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Ropeline Pro goes further (a free week, no card)', 'ropeline' ); ?></a>
			<?php endif; ?>
		</div>
		<?php
		return (bool) $ask;
	}

	/**
	 * Bots stopped since Ropeline started, at every door.
	 *
	 * @return int
	 */
	public static function stopped_total() {
		$totals  = Ropeline_Log::totals();
		$stopped = 0;
		foreach ( array( 'login', 'signup', 'checkout', 'form' ) as $door ) {
			$stopped += isset( $totals[ $door ] ) ? (int) $totals[ $door ] : 0;
		}
		return $stopped;
	}

	/**
	 * Whether to ask for a review: on this Overview only, once Ropeline has been blocking for two
	 * weeks and has stopped at least REVIEW_AFTER bots, and the owner hasn't answered or snoozed it.
	 *
	 * @return bool
	 */
	public static function review_due() {
		$ask = get_option( self::REVIEW, array() );
		$ask = is_array( $ask ) ? $ask : array();
		if ( ! empty( $ask['done'] ) || ( ! empty( $ask['later'] ) && (int) $ask['later'] > time() ) ) {
			return false;
		}
		$installed = (int) get_option( 'ropeline_installed_at', time() );
		return ! Ropeline_Settings::is_learning() && time() - $installed >= 14 * DAY_IN_SECONDS && self::stopped_total() >= self::REVIEW_AFTER;
	}

	/**
	 * A polite ask for a WordPress.org review, with the site's own number. Reviews are how other
	 * site owners find Ropeline. Three answers: review now, later (a month), or never ask again.
	 */
	private static function review_ask() {
		if ( ! self::review_due() ) {
			return;
		}
		?>
		<div class="ropeline-banner ropeline-banner--review">
			<strong>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: number of bots */
						__( 'Ropeline has stopped %s bots on this site.', 'ropeline' ),
						number_format_i18n( self::stopped_total() )
					)
				);
				?>
			</strong>
			<?php esc_html_e( 'If it\'s helping, a short review on WordPress.org helps other site owners find it. It takes a minute, and it means a lot to a small team.', 'ropeline' ); ?>
			<span class="ropeline-review-actions">
				<?php
				self::post_button( 'ropeline_review', __( 'Leave a review', 'ropeline' ), array( 'answer' => 'yes' ) );
				self::post_button( 'ropeline_review', __( 'Maybe later', 'ropeline' ), array( 'answer' => 'later' ) );
				self::post_button( 'ropeline_review', __( 'Don\'t ask again', 'ropeline' ), array( 'answer' => 'never' ) );
				?>
			</span>
		</div>
		<?php
	}

	/**
	 * The owner's answer to the review ask. "Leave a review" goes on to WordPress.org's review form.
	 */
	public static function handle_review() {
		self::require_cap();
		check_admin_referer( 'ropeline_review' );
		$answer = isset( $_POST['answer'] ) ? sanitize_key( wp_unslash( $_POST['answer'] ) ) : '';
		if ( 'later' === $answer ) {
			update_option( self::REVIEW, array( 'later' => time() + 30 * DAY_IN_SECONDS ), false );
			self::back( 'overview', 'review_later' );
		}
		update_option( self::REVIEW, array( 'done' => time() ), false );
		if ( 'yes' === $answer ) {
			wp_redirect( self::REVIEW_URL ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- WordPress.org's own review form.
			exit;
		}
		self::back( 'overview', 'review_never' );
	}

	/**
	 * Bots stopped at the login in the last 7 days: the Pro prompt's number, and when it shows.
	 *
	 * @return int
	 */
	public static function login_stopped_week() {
		$counts = Ropeline_Log::counts( 7 );
		return isset( $counts['login']['blocked'] ) ? (int) $counts['login']['blocked'] : 0;
	}

	/**
	 * Whether to show the free-week Pro prompt: to someone who manages Ropeline, on a site without
	 * Ropeline Pro or a key waiting for it, out of learning mode, not in a card-testing burst (that has
	 * its own banner), once the login stopped PRO_PROMPT_AFTER or more bots in 7 days, and unless the
	 * owner said "Don't show again" or "Not now" less than a month ago.
	 *
	 * @return bool
	 */
	public static function pro_prompt_due() {
		if ( ! current_user_can( self::CAP ) || self::pro_active() || '' !== self::waiting_pro_key() || Ropeline_Settings::is_learning() ) {
			return false;
		}
		$answer = get_option( self::PRO_PROMPT, array() );
		$answer = is_array( $answer ) ? $answer : array();
		if ( ! empty( $answer['never'] ) || ( ! empty( $answer['later'] ) && (int) $answer['later'] > time() ) ) {
			return false;
		}
		return ! Ropeline_Glance::card_testing_suspected() && self::login_stopped_week() >= self::PRO_PROMPT_AFTER;
	}

	/**
	 * A calm word about Ropeline Pro on the Overview, with this week's own number (pro_prompt_due()).
	 * Stores hear about checkout protection, other sites about leaked passwords. Three answers: try Pro
	 * for a week with no card, not now (a month), or don't show again.
	 *
	 * @param bool|null $woo Whether WooCommerce is on (tests pass it); null to check.
	 * @return bool Whether it showed.
	 */
	public static function pro_prompt( $woo = null ) {
		if ( ! self::pro_prompt_due() ) {
			return false;
		}
		$woo     = null === $woo ? Ropeline_Lookback::has_woocommerce() : (bool) $woo;
		$stopped = self::login_stopped_week();
		if ( $woo ) {
			/* translators: %s: number of bots */
			$title = sprintf( _n( 'Ropeline stopped %s bot at your store\'s login this week.', 'Ropeline stopped %s bots at your store\'s login this week.', $stopped, 'ropeline' ), number_format_i18n( $stopped ) );
			$text  = sprintf(
				/* translators: 1: what this plugin does at checkout, 2: what Ropeline Pro adds */
				__( 'Your checkout is the other door bots try, with stolen cards. %1$s %2$s', 'ropeline' ),
				Ropeline_Checkout_Lock::in_words(),
				Ropeline_Lookback::what_pro_adds()
			);
		} else {
			/* translators: %s: number of bots */
			$title = sprintf( _n( 'Ropeline stopped %s bot at your login this week.', 'Ropeline stopped %s bots at your login this week.', $stopped, 'ropeline' ), number_format_i18n( $stopped ) );
			$text  = __( 'Bots that keep guessing often bring passwords leaked from other sites\' data breaches. Ropeline Pro refuses passwords that are already leaked, and hides your usernames, so bots don\'t know whom to guess.', 'ropeline' );
		}
		?>
		<div class="ropeline-banner ropeline-banner--pro">
			<strong><?php echo esc_html( $title ); ?></strong>
			<?php echo esc_html( $text . ' ' . __( 'Everything Ropeline does for you now stays free.', 'ropeline' ) ); ?>
			<span class="ropeline-review-actions">
				<a class="button button-small button-primary" href="<?php echo esc_url( self::trial_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Try Pro free for a week, no card', 'ropeline' ); ?></a>
				<?php
				self::post_button( 'ropeline_pro_prompt', __( 'Not now', 'ropeline' ), array( 'answer' => 'later' ) );
				self::post_button( 'ropeline_pro_prompt', __( 'Don\'t show again', 'ropeline' ), array( 'answer' => 'never' ) );
				?>
			</span>
		</div>
		<?php
		return true;
	}

	/**
	 * The owner's answer to the Pro prompt: "Not now" waits a month; anything else is "Don't show again".
	 */
	public static function handle_pro_prompt() {
		self::require_cap();
		check_admin_referer( 'ropeline_pro_prompt' );
		$answer = isset( $_POST['answer'] ) ? sanitize_key( wp_unslash( $_POST['answer'] ) ) : '';
		if ( 'later' === $answer ) {
			update_option( self::PRO_PROMPT, array( 'later' => time() + 30 * DAY_IN_SECONDS ), false );
			self::back( 'overview', 'pro_prompt_later' );
		}
		update_option( self::PRO_PROMPT, array( 'never' => time() ), false );
		self::back( 'overview', 'pro_prompt_never' );
	}

	/**
	 * Ends learning mode now.
	 */
	public static function handle_go_live() {
		self::require_cap();
		check_admin_referer( 'ropeline_go_live' );
		$settings             = get_option( Ropeline_Settings::OPTION, array() );
		$settings             = is_array( $settings ) ? $settings : array();
		$settings['learning'] = 'off';
		update_option( Ropeline_Settings::OPTION, $settings );
		self::back( 'overview', 'live' );
	}

	/**
	 * "Always let in" button for one address.
	 *
	 * @param string $ip Address from the log.
	 */
	private static function allow_control( $ip ) {
		if ( '' === $ip ) {
			return;
		}
		if ( Ropeline_Plugin::is_allowlisted( $ip ) ) {
			echo '<span class="ropeline-allowed">' . esc_html__( 'Always let in', 'ropeline' ) . '</span>';
			return;
		}
		self::post_button( 'ropeline_allow', __( 'Always let in', 'ropeline' ), array( 'ip' => $ip ) );
	}

	/**
	 * A small form that posts one admin action.
	 *
	 * @param string $action admin-post action, also the nonce action.
	 * @param string $label  Button text.
	 * @param array  $fields Extra hidden fields.
	 */
	public static function post_button( $action, $label, $fields = array() ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ropeline-inline">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<?php foreach ( $fields as $key => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>">
			<?php endforeach; ?>
			<?php wp_nonce_field( $action ); ?>
			<button type="submit" class="button button-small"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Stops anyone who may not manage Ropeline.
	 */
	private static function require_cap() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'ropeline' ), 403 );
		}
	}

	/**
	 * Back to a Ropeline screen with a notice.
	 *
	 * @param string $page   overview or settings.
	 * @param string $notice Notice key.
	 * @param string $value  Notice value.
	 */
	public static function back( $page, $notice, $value = '1' ) {
		$slug = 'settings' === $page ? self::SLUG . '-settings' : self::SLUG;
		wp_safe_redirect( add_query_arg( 'ropeline_notice', rawurlencode( $notice . ':' . $value ), admin_url( 'admin.php?page=' . $slug ) ) );
		exit;
	}

	/**
	 * Saves an "always let in" click.
	 */
	public static function handle_allow() {
		self::require_cap();
		check_admin_referer( 'ropeline_allow' );
		$ip = isset( $_POST['ip'] ) ? sanitize_text_field( wp_unslash( $_POST['ip'] ) ) : '';
		if ( Ropeline_Plugin::allow( $ip ) ) {
			self::back( 'overview', 'allowed', $ip );
		}
		self::back( 'overview', 'bad_ip' );
	}

	/**
	 * Removes an address from the always-let-in list.
	 */
	public static function handle_unallow() {
		self::require_cap();
		check_admin_referer( 'ropeline_unallow' );
		$ip = isset( $_POST['ip'] ) ? sanitize_text_field( wp_unslash( $_POST['ip'] ) ) : '';
		Ropeline_Plugin::unallow( $ip );
		self::back( 'settings', 'unallowed', $ip );
	}

	/**
	 * Confirmation after an admin action.
	 */
	private static function notices() {
		if ( ! isset( $_GET['ropeline_notice'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$raw   = sanitize_text_field( wp_unslash( $_GET['ropeline_notice'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$parts = explode( ':', $raw, 2 );
		$key   = $parts[0];
		$value = isset( $parts[1] ) ? $parts[1] : '';
		$ok    = true;
		switch ( $key ) {
			case 'allowed':
				/* translators: %s: an IP address */
				$msg = filter_var( $value, FILTER_VALIDATE_IP ) ? sprintf( __( '%s will always be let in.', 'ropeline' ), $value ) : '';
				break;
			case 'unallowed':
				/* translators: %s: an IP address */
				$msg = filter_var( $value, FILTER_VALIDATE_IP ) ? sprintf( __( '%s is no longer on the always-let-in list.', 'ropeline' ), $value ) : '';
				break;
			case 'unlocked':
				/* translators: %s: an email or IP address */
				$msg = sprintf( __( '%s is unlocked and can try again now.', 'ropeline' ), $value );
				break;
			case 'bad_unlock':
				$msg = __( 'Enter the customer\'s email address or IP address.', 'ropeline' );
				$ok  = false;
				break;
			case 'live':
				$msg = __( 'Learning mode is off: Ropeline is blocking now.', 'ropeline' );
				break;
			case 'proxy_dismissed':
				$msg = __( 'Got it. Ropeline will not ask about that address again.', 'ropeline' );
				break;
			case 'proxy_trusted':
				/* translators: %s: an IP address */
				$msg = filter_var( $value, FILTER_VALIDATE_IP ) ? sprintf( __( 'Ropeline now trusts %s to pass on visitor addresses.', 'ropeline' ), $value ) : '';
				break;
			case 'bad_ip':
				$msg = __( 'That is not a valid address.', 'ropeline' );
				$ok  = false;
				break;
			case 'review_later':
				$msg = __( 'No problem. Ropeline will ask again in a month.', 'ropeline' );
				break;
			case 'review_never':
				$msg = __( 'Got it. Ropeline won\'t ask again.', 'ropeline' );
				break;
			case 'pro_prompt_later':
				$msg = __( 'No problem. You won\'t see that message for a month.', 'ropeline' );
				break;
			case 'pro_prompt_never':
				$msg = __( 'Got it. You won\'t see that message again.', 'ropeline' );
				break;
			case 'pro_key':
				$msg = __( 'Your Ropeline Pro key is saved. Last step: install Ropeline Pro (below), and it switches on with this key.', 'ropeline' );
				break;
			case 'bad_pro_key':
				$msg = __( 'That doesn\'t look like a Ropeline Pro key. Copy it from getropeline.com\'s welcome page or the email it sent you.', 'ropeline' );
				$ok  = false;
				break;
			case 'forgot_pro_key':
				$msg = __( 'The Ropeline Pro key is forgotten.', 'ropeline' );
				break;
			default:
				/**
				 * Messages for add-ons' actions: array( message, good news? ), or null.
				 *
				 * @param array|null $notice Message.
				 * @param string     $key    Notice key.
				 * @param string     $value  Notice value.
				 */
				$notice = apply_filters( 'ropeline_notice', null, $key, $value );
				$msg    = is_array( $notice ) ? (string) $notice[0] : '';
				$ok     = is_array( $notice ) ? (bool) $notice[1] : true;
		}
		if ( $msg ) {
			printf( '<div class="notice %s is-dismissible"><p>%s</p></div>', $ok ? 'notice-success' : 'notice-error', esc_html( $msg ) );
		}
	}

	/**
	 * What Ropeline Pro adds, in one paragraph, for sites without it.
	 */
	private static function pro_text() {
		?>
		<p class="description">
			<?php esc_html_e( 'Ropeline Pro adds leaked-password checks, hidden usernames, stronger card-testing protection for checkout, fake-signup and spam blocking, one-click fake-account cleanup, AI-shopper checks, card-skimmer alerts, a weekly report and the Ropeline Network. Everything on this page stays free.', 'ropeline' ); ?>
			<a href="<?php echo esc_url( self::trial_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Try it free for a week, no card', 'ropeline' ); ?></a>
		</p>
		<?php
	}

	/**
	 * Whether Ropeline Pro is installed and on (it adds its own rows to Settings).
	 *
	 * @return bool
	 */
	private static function pro_active() {
		return (bool) has_action( 'ropeline_settings_rows' );
	}

	/**
	 * The plan a free trial started here should be on: the store plan for this store's size (its
	 * paid orders in the last 30 days, counted as Ropeline Pro counts them), or Site without
	 * WooCommerce. The count is kept for 12 hours.
	 *
	 * @return string
	 */
	public static function pro_plan() {
		if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'wc_get_is_paid_statuses' ) ) {
			return 'site';
		}
		$orders = get_transient( self::PAID_ORDERS );
		if ( false === $orders ) {
			try {
				$result = wc_get_orders(
					array(
						'type'         => 'shop_order',
						'status'       => wc_get_is_paid_statuses(),
						'date_created' => '>' . ( time() - 30 * DAY_IN_SECONDS ),
						'limit'        => 1,
						'paginate'     => true,
						'return'       => 'ids',
					)
				);
				$orders = is_object( $result ) && isset( $result->total ) ? (int) $result->total : 0;
			} catch ( Throwable $e ) {
				$orders = 0;
			}
			set_transient( self::PAID_ORDERS, $orders, 12 * HOUR_IN_SECONDS );
		}
		foreach ( self::STORE_SIZES as $plan => $most ) {
			if ( (int) $orders <= $most ) {
				return $plan;
			}
		}
		return 'store_max';
	}

	/**
	 * Where to start a free week of Ropeline Pro (no card), on the plan that fits this site. Once the
	 * key is made, getropeline.com offers to send it back to this site's Ropeline settings. The page
	 * also links to the 14-day trial with a card. The link is the same wherever it's shown: it never
	 * says where it was clicked (WordPress.org's plugin guidelines 7 and 11).
	 *
	 * @return string
	 */
	public static function trial_url() {
		return add_query_arg(
			array(
				'plan' => rawurlencode( self::pro_plan() ),
				'back' => rawurlencode( admin_url( 'admin.php?page=' . self::SLUG . '-settings' ) ),
			),
			self::PRO_SITE . '/free'
		);
	}

	/**
	 * Keeps a Ropeline Pro key for Pro to take when it's activated.
	 *
	 * @param mixed $raw The key as sent.
	 * @return bool Whether it is a key's shape and was kept.
	 */
	public static function save_pro_key( $raw ) {
		$key = is_string( $raw ) ? strtoupper( trim( $raw ) ) : '';
		if ( ! preg_match( self::PRO_FORMAT, $key ) ) {
			return false;
		}
		update_option( self::PRO_KEY, $key, false );
		return true;
	}

	/**
	 * The key kept for Ropeline Pro, or ''.
	 *
	 * @return string
	 */
	public static function waiting_pro_key() {
		$key = get_option( self::PRO_KEY, '' );
		return is_string( $key ) && preg_match( self::PRO_FORMAT, $key ) ? $key : '';
	}

	/**
	 * "Save my key", after getropeline.com's welcome page sent a key back here.
	 */
	public static function handle_save_pro_key() {
		self::require_cap();
		check_admin_referer( 'ropeline_save_pro_key' );
		$raw = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		self::back( 'settings', self::save_pro_key( $raw ) ? 'pro_key' : 'bad_pro_key' );
	}

	/**
	 * "Forget this key".
	 */
	public static function handle_forget_pro_key() {
		self::require_cap();
		check_admin_referer( 'ropeline_forget_pro_key' );
		delete_option( self::PRO_KEY );
		self::back( 'settings', 'forgot_pro_key' );
	}

	/**
	 * Settings, when getropeline.com's welcome page sent the owner back here with a new key before
	 * Ropeline Pro is installed. assets/admin.js fills in the key and shows this; nothing is kept
	 * until the owner clicks "Save my key".
	 */
	public static function key_back_form() {
		?>
		<div id="ropeline-key-back" class="notice notice-info inline" hidden>
			<p><strong><?php esc_html_e( 'Your Ropeline Pro key is here:', 'ropeline' ); ?></strong> <code id="ropeline-key-shown"></code></p>
			<p><?php esc_html_e( 'Save it, then install Ropeline Pro: Pro switches on with this key by itself, with nothing to copy or paste.', 'ropeline' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ropeline_save_pro_key">
				<?php wp_nonce_field( 'ropeline_save_pro_key' ); ?>
				<input type="hidden" name="key" id="ropeline-key-value" value="">
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save my key', 'ropeline' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/**
	 * The last step of a free trial started here: install Ropeline Pro, which takes the key kept for
	 * it and switches on.
	 */
	public static function waiting_key_box() {
		$key = self::waiting_pro_key();
		if ( '' === $key ) {
			return;
		}
		?>
		<div class="ropeline-pro-teaser ropeline-pro-waiting">
			<h2><?php esc_html_e( 'Last step: install Ropeline Pro', 'ropeline' ); ?></h2>
			<p>
				<?php
				/* translators: %s: the last 5 characters of the Ropeline Pro key */
				printf( esc_html__( 'Your Ropeline Pro key (ending %s) is saved. Download Ropeline Pro, upload it on the Plugins screen and activate it: it switches on with this key by itself.', 'ropeline' ), esc_html( substr( $key, -5 ) ) );
				?>
			</p>
			<div class="ropeline-pro-actions">
				<form class="ropeline-inline" method="post" action="<?php echo esc_url( self::PRO_SITE . '/download/pro' ); ?>" target="_blank">
					<input type="hidden" name="key" value="<?php echo esc_attr( $key ); ?>">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Download Ropeline Pro', 'ropeline' ); ?></button>
				</form>
				<?php if ( current_user_can( 'install_plugins' ) ) : ?>
					<a class="button" href="<?php echo esc_url( admin_url( 'plugin-install.php?tab=upload' ) ); ?>"><?php esc_html_e( 'Upload it', 'ropeline' ); ?></a>
				<?php endif; ?>
				<?php self::post_button( 'ropeline_forget_pro_key', __( 'Forget this key', 'ropeline' ) ); ?>
			</div>
			<p class="description"><?php esc_html_e( 'The download button sends this key to getropeline.com, which made it: Ropeline Pro is only for keys in their free trial or paid. Don\'t unzip the file before uploading it.', 'ropeline' ); ?></p>
		</div>
		<?php
	}

	/**
	 * What Ropeline Pro adds, on the Overview, for sites without it; or, with a key waiting for it,
	 * the last step.
	 *
	 * @param bool $ask Whether it may offer Pro: not when something above already did.
	 */
	private static function pro_teaser( $ask ) {
		if ( self::pro_active() ) {
			return;
		}
		if ( '' !== self::waiting_pro_key() ) {
			self::waiting_key_box();
			return;
		}
		if ( ! $ask ) {
			return;
		}
		?>
		<div class="ropeline-pro-teaser">
			<h2><?php esc_html_e( 'Guard every door with Ropeline Pro', 'ropeline' ); ?></h2>
			<p><?php echo esc_html( Ropeline_Lookback::has_woocommerce() ? __( 'This free plugin guards your login, and locks an address out of checkout when its payments keep failing. Ropeline Pro, a separate add-on, also:', 'ropeline' ) : __( 'This free plugin guards your login. Ropeline Pro, a separate add-on, also:', 'ropeline' ) ); ?></p>
			<ul>
				<li><?php esc_html_e( 'refuses passwords already leaked in data breaches, and hides your usernames from bots', 'ropeline' ); ?></li>
				<li><?php esc_html_e( 'fights card testing on WooCommerce beyond one address: it counts failed payments by email, browser and account too, covers PayPal\'s buttons and saved cards, and has an attack mode for the whole store', 'ropeline' ); ?></li>
				<li><?php esc_html_e( 'blocks fake signups, spam comments, fake reviews and contact-form spam, and deletes fake accounts already here in one click', 'ropeline' ); ?></li>
				<li><?php esc_html_e( 'lets verified AI shoppers through, and joins the Ropeline Network, where sites warn each other about bots', 'ropeline' ); ?></li>
				<li><?php esc_html_e( 'alerts you to card skimmers and emails a weekly report', 'ropeline' ); ?></li>
			</ul>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( self::trial_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Try Pro free for a week, no card', 'ropeline' ); ?></a>
				<a class="button" href="https://getropeline.com/install" target="_blank" rel="noopener"><?php esc_html_e( 'How to install it', 'ropeline' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Settings: login, passwords, learning mode, proxies, allowlist, and any add-on's settings.
	 */
	public static function settings_page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$s    = Ropeline_Settings::all();
		$name = Ropeline_Settings::OPTION;
		$box  = function ( $key, $label ) use ( $s, $name ) {
			printf(
				'<label><input type="checkbox" name="%s" value="1" %s> %s</label><br>',
				esc_attr( $name . '[' . $key . ']' ),
				checked( ! empty( $s[ $key ] ), true, false ),
				esc_html( $label )
			);
		};
		?>
		<div class="wrap ropeline">
			<h1><?php esc_html_e( 'Ropeline settings', 'ropeline' ); ?></h1>
			<?php settings_errors(); ?>
			<?php self::notices(); ?>
			<?php
			if ( ! self::pro_active() ) {
				self::key_back_form();
				self::waiting_key_box();
			}
			?>
			<form method="post" action="options.php">
				<?php settings_fields( 'ropeline' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Login', 'ropeline' ); ?></th>
						<td>
							<?php $box( 'login', __( 'Lock out addresses that keep getting the password wrong', 'ropeline' ) ); ?>
							<label for="ropeline-limit"><?php esc_html_e( 'Lock out after', 'ropeline' ); ?></label>
							<input id="ropeline-limit" class="small-text" type="number" min="3" max="20" name="<?php echo esc_attr( $name . '[login_limit]' ); ?>" value="<?php echo esc_attr( $s['login_limit'] ); ?>">
							<?php esc_html_e( 'failed logins in 15 minutes', 'ropeline' ); ?>
							<p class="description"><?php esc_html_e( 'The first lockout lasts 15 minutes, the second an hour, the third a day.', 'ropeline' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Card testing', 'ropeline' ); ?></th>
						<td>
							<?php
							$limits = Ropeline_Checkout_Lock::limits();
							/* translators: %s: number of failed payments */
							$box( 'checkout_lock', sprintf( __( 'Lock an address out of checkout after %s failed payments in an hour', 'ropeline' ), number_format_i18n( $limits['fails'] ) ) );
							?>
							<p class="description">
								<?php
								switch ( Ropeline_Checkout_Lock::state() ) {
									case 'pro':
										esc_html_e( 'For WooCommerce stores. Ropeline Pro\'s own checkout protection, below, takes over from this one.', 'ropeline' );
										break;
									case 'proxy':
										esc_html_e( 'For WooCommerce stores. Paused: your site seems to be behind a proxy Ropeline doesn\'t know, so all your shoppers look like one address. Trust the proxy on Ropeline\'s Overview, or add it under Trusted proxies below, and this starts working.', 'ropeline' );
										break;
									default:
										esc_html_e( 'For WooCommerce stores. The lock lasts an hour, and shoppers at other addresses carry on as usual. It covers the checkout block, the classic checkout and the page for paying an existing order.', 'ropeline' );
								}
								?>
							</p>
							<br>
							<?php $box( 'card_alarm', __( 'Email me when payments start failing in a burst', 'ropeline' ) ); ?>
							<p class="description">
								<?php
								/* translators: %s: number of failed payments */
								echo esc_html( sprintf( __( 'For WooCommerce stores. %s failed payments inside an hour is often card testing: bots trying stolen cards on your checkout. At most one email a day, sent to the site\'s admin email address.', 'ropeline' ), number_format_i18n( Ropeline_Glance::CARD_TESTING ) ) );
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Prove you\'re human', 'ropeline' ); ?></th>
						<td>
							<p><label for="ropeline-turnstile-site"><?php esc_html_e( 'Turnstile site key', 'ropeline' ); ?></label><br>
							<input type="text" id="ropeline-turnstile-site" class="regular-text code" name="<?php echo esc_attr( $name . '[turnstile_site]' ); ?>" value="<?php echo esc_attr( $s['turnstile_site'] ); ?>" autocomplete="off"></p>
							<p><label for="ropeline-turnstile-secret"><?php esc_html_e( 'Turnstile secret key', 'ropeline' ); ?></label><br>
							<input type="password" id="ropeline-turnstile-secret" class="regular-text code" name="<?php echo esc_attr( $name . '[turnstile_secret]' ); ?>" value="<?php echo esc_attr( $s['turnstile_secret'] ); ?>" autocomplete="new-password"></p>
							<p class="description"><?php esc_html_e( 'Optional. When a limit stops a real person, for example because a bot on the same Wi-Fi caused a lockout, they can pass a quick Cloudflare Turnstile check and carry on straight away instead of waiting. Turnstile is free: add a widget for this site under Turnstile in your Cloudflare dashboard, then paste both keys here.', 'ropeline' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ropeline-learning"><?php esc_html_e( 'Learning mode', 'ropeline' ); ?></label></th>
						<td>
							<select id="ropeline-learning" name="<?php echo esc_attr( $name . '[learning]' ); ?>">
								<option value="auto" <?php selected( $s['learning'], 'auto' ); ?>><?php esc_html_e( 'First 7 days only (recommended)', 'ropeline' ); ?></option>
								<option value="on" <?php selected( $s['learning'], 'on' ); ?>><?php esc_html_e( 'Always: watch, never block', 'ropeline' ); ?></option>
								<option value="off" <?php selected( $s['learning'], 'off' ); ?>><?php esc_html_e( 'Off: start blocking now', 'ropeline' ); ?></option>
							</select>
							<p class="description">
								<?php
								esc_html_e( 'In learning mode Ropeline records what it would stop, without blocking anyone.', 'ropeline' );
								if ( Ropeline_Lookback::has_woocommerce() ) {
									/* translators: %s: number of failed payments */
									echo ' ' . esc_html( sprintf( __( 'One exception in the first 7 days: if %s payments fail within an hour, card testers are locked out of checkout straight away.', 'ropeline' ), number_format_i18n( Ropeline_Glance::CARD_TESTING ) ) );
								}
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ropeline-proxies"><?php esc_html_e( 'Trusted proxies', 'ropeline' ); ?></label></th>
						<td>
							<textarea id="ropeline-proxies" class="regular-text code" rows="2" name="<?php echo esc_attr( $name . '[trusted_proxies]' ); ?>"><?php echo esc_textarea( implode( "\n", (array) $s['trusted_proxies'] ) ); ?></textarea>
							<p class="description">
								<?php esc_html_e( 'Only if your host puts a load balancer or proxy in front of WordPress: its addresses or ranges, one per line. Cloudflare is recognised automatically.', 'ropeline' ); ?>
								<?php
								$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
								$via    = array(
									'cloudflare' => __( 'through Cloudflare', 'ropeline' ),
									'trusted'    => __( 'through a trusted proxy', 'ropeline' ),
									'direct'     => __( 'directly', 'ropeline' ),
								);
								/* translators: 1: an IP address, 2: how it was found, such as "through Cloudflare" */
								echo '<br>' . esc_html( sprintf( __( 'Right now Ropeline sees you as %1$s (%2$s).', 'ropeline' ), Ropeline_Plugin::client_ip(), $via[ Ropeline_Plugin::proxy_kind( filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '' ) ] ) );
								?>
							</p>
						</td>
					</tr>
					<?php if ( has_action( 'ropeline_settings_rows' ) ) : ?>
						<?php
						/**
						 * Settings rows from add-ons, saved with Ropeline's own settings.
						 *
						 * @param array  $s    Current settings.
						 * @param string $name Option name for the form fields.
						 */
						do_action( 'ropeline_settings_rows', $s, $name );
						?>
					<?php else : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Ropeline Pro', 'ropeline' ); ?></th>
						<td><?php self::pro_text(); ?></td>
					</tr>
					<?php endif; ?>
				</table>
				<?php submit_button( __( 'Save settings', 'ropeline' ) ); ?>
			</form>

			<?php do_action( 'ropeline_settings_after_form' ); ?>

			<h2><?php esc_html_e( 'Always let in', 'ropeline' ); ?></h2>
			<?php $list = (array) get_option( 'ropeline_allowlist', array() ); ?>
			<?php if ( empty( $list ) ) : ?>
				<p><?php esc_html_e( 'No addresses yet. Use "Always let in" on the Overview to add one.', 'ropeline' ); ?></p>
			<?php else : ?>
				<table class="widefat striped ropeline-allowlist">
					<tbody>
						<?php foreach ( $list as $ip ) : ?>
							<tr>
								<td><code><?php echo esc_html( $ip ); ?></code></td>
								<td><?php self::post_button( 'ropeline_unallow', __( 'Remove', 'ropeline' ), array( 'ip' => $ip ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}
