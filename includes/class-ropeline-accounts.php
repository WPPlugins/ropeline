<?php
/**
 * Fake accounts: the signups bots made, which pile up in a site's customer list. Ropeline only
 * looks and reports; Ropeline Pro adds a button that deletes them (ropeline_fake_accounts).
 *
 * @package Ropeline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Finds accounts that look fake.
 */
class Ropeline_Accounts {

	/**
	 * The last check's result.
	 */
	const OPTION = 'ropeline_account_check';

	/**
	 * User meta: the owner said this account is real, so it is never flagged again.
	 */
	const KEEP = 'ropeline_not_fake';

	/**
	 * Only these accounts are looked at. Staff accounts (any other role) never are.
	 */
	const ROLES = array( 'customer', 'subscriber' );

	/**
	 * This many accounts made inside BURST_WINDOW, none with anything to show for it, is a bot's work.
	 */
	const BURST        = 10;
	const BURST_WINDOW = 600;

	/**
	 * Accounts to one inbox before that looks like a bot farming signups (Gmail ignores dots and
	 * everything after a +, so j.o.h.n.smith@ and johnsmith+3@ reach the same person).
	 */
	const SAME_INBOX = 3;

	/**
	 * The newest accounts checked, and how many are read from the database at a time.
	 */
	const MOST  = 100000;
	const BATCH = 5000;

	/**
	 * Sites with up to this many accounts are checked by themselves when the Overview opens.
	 */
	const AUTO = 20000;

	/**
	 * Hooks in (admin screens only).
	 */
	public static function init() {
		add_action( 'admin_post_ropeline_check_accounts', array( __CLASS__, 'handle_check' ) );
		add_action( 'admin_post_ropeline_not_fake', array( __CLASS__, 'handle_not_fake' ) );
		add_filter( 'ropeline_notice', array( __CLASS__, 'notice' ), 10, 3 );
	}

	/**
	 * Why an account looks fake, as the owner reads it.
	 *
	 * @return array Reason key => label.
	 */
	public static function reasons() {
		return array(
			'throwaway' => __( 'Throwaway email address', 'ropeline' ),
			'link'      => __( 'Web link in the name', 'ropeline' ),
			'inbox'     => __( 'Shares one inbox with other accounts', 'ropeline' ),
			'dots'      => __( 'Gmail address with dots scattered through it', 'ropeline' ),
			'burst'     => __( 'Made in a burst of signups', 'ropeline' ),
		);
	}

	/**
	 * Every customer and subscriber account that looks fake. An account only counts when it has
	 * nothing to show (no orders, no posts, no approved comments), the owner hasn't kept it, and
	 * at least one sign points to a bot.
	 *
	 * @param int $most Newest accounts to check.
	 * @return array checked (accounts looked at), all (whether that was every one), accounts (ID => reason keys, newest first).
	 */
	public static function suspects( $most = self::MOST ) {
		global $wpdb;
		$real    = self::real_ids();
		$linked  = self::linked_ids();
		$caps    = $wpdb->get_blog_prefix() . 'capabilities';
		$me      = get_current_user_id();
		$found   = array();
		$quiet   = array(); // ID => signup time, for accounts with nothing to show.
		$inboxes = array(); // Inbox => IDs of quiet accounts going there.
		$counts  = array(); // Inbox => every checked account going there.
		$checked = 0;
		$below   = PHP_INT_MAX;
		$all     = true;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One read of many accounts; nothing to cache.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT u.ID, u.user_email, u.user_registered, u.display_name, m.meta_value AS caps FROM {$wpdb->users} u INNER JOIN {$wpdb->usermeta} m ON m.user_id = u.ID AND m.meta_key = %s WHERE u.ID < %d ORDER BY u.ID DESC LIMIT %d", $caps, $below, self::BATCH ) );
			foreach ( $rows as $row ) {
				$id    = (int) $row->ID;
				$below = $id;
				$roles = array_keys( array_filter( (array) maybe_unserialize( $row->caps ) ) );
				if ( ! $roles || array_diff( $roles, self::ROLES ) || $id === $me ) {
					continue;
				}
				if ( $checked >= $most ) {
					$all = false;
					break 2;
				}
				++$checked;
				$inbox            = self::inbox( $row->user_email );
				$counts[ $inbox ] = isset( $counts[ $inbox ] ) ? $counts[ $inbox ] + 1 : 1;
				if ( isset( $real[ $id ] ) ) {
					continue;
				}
				$why = array();
				if ( '' !== self::throwaway_domain( $row->user_email ) ) {
					$why[] = 'throwaway';
				}
				if ( isset( $linked[ $id ] ) || self::has_link( $row->display_name ) ) {
					$why[] = 'link';
				}
				if ( self::dotted_gmail( $row->user_email ) ) {
					$why[] = 'dots';
				}
				if ( $why ) {
					$found[ $id ] = $why;
				}
				$quiet[ $id ]       = strtotime( $row->user_registered . ' UTC' );
				$inboxes[ $inbox ][] = $id;
			}
		} while ( count( $rows ) === self::BATCH );

		foreach ( $inboxes as $inbox => $ids ) {
			if ( $counts[ $inbox ] >= self::SAME_INBOX ) {
				foreach ( $ids as $id ) {
					$found[ $id ][] = 'inbox';
				}
			}
		}
		foreach ( self::bursts( $quiet ) as $id ) {
			$found[ $id ][] = 'burst';
		}
		krsort( $found );
		return array(
			'checked'  => $checked,
			'all'      => $all,
			'accounts' => $found,
		);
	}

	/**
	 * Checks the accounts now and keeps a summary for the Overview.
	 *
	 * @return array See last().
	 */
	public static function check() {
		$s       = self::suspects();
		$reasons = array();
		foreach ( $s['accounts'] as $why ) {
			foreach ( $why as $reason ) {
				$reasons[ $reason ] = isset( $reasons[ $reason ] ) ? $reasons[ $reason ] + 1 : 1;
			}
		}
		$summary = array(
			'at'      => time(),
			'checked' => $s['checked'],
			'all'     => $s['all'],
			'fake'    => count( $s['accounts'] ),
			'reasons' => $reasons,
			'sample'  => array_slice( $s['accounts'], 0, 5, true ),
		);
		update_option( self::OPTION, $summary, false );
		return $summary;
	}

	/**
	 * The last check: at, checked, all, fake (how many look fake), reasons (key => accounts) and
	 * sample (up to 5 newest, ID => reason keys). Null before the first check.
	 *
	 * @return array|null
	 */
	public static function last() {
		$last = get_option( self::OPTION );
		return is_array( $last ) && isset( $last['at'], $last['fake'] ) ? $last : null;
	}

	/**
	 * The last check, after checking now when there isn't a recent one and the site is small
	 * enough to check while the page loads. Bigger sites get a button.
	 *
	 * @return array|null
	 */
	public static function current() {
		global $wpdb;
		$last = self::last();
		if ( $last && time() - (int) $last['at'] < WEEK_IN_SECONDS ) {
			return $last;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$users = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
		return $users <= self::AUTO ? self::check() : $last;
	}

	/**
	 * Accounts that have something to show, so are never fake: an order, a post, an approved
	 * comment, or the owner's word. Plugins that keep members elsewhere can add theirs with the
	 * ropeline_real_accounts filter.
	 *
	 * @return array ID => true.
	 */
	private static function real_ids() {
		global $wpdb;
		$ids = array();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lists of IDs, read once per check.
		if ( function_exists( 'wc_get_orders' ) ) {
			$hpos = class_exists( 'Automattic\WooCommerce\Utilities\OrderUtil' ) && Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
			$ids  = $hpos
				? $wpdb->get_col( "SELECT DISTINCT customer_id FROM {$wpdb->prefix}wc_orders WHERE customer_id > 0" )
				: $wpdb->get_col( "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_customer_user' AND meta_value > 0" );
		}
		$ids = array_merge(
			$ids,
			$wpdb->get_col( "SELECT DISTINCT post_author FROM {$wpdb->posts} WHERE post_author > 0" ),
			$wpdb->get_col( "SELECT DISTINCT user_id FROM {$wpdb->comments} WHERE user_id > 0 AND comment_approved = '1'" ),
			$wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s", self::KEEP ) )
		);
		// phpcs:enable

		/**
		 * Accounts that are real, so never counted as fake: members of a membership plugin, say.
		 *
		 * @param int[] $ids User IDs.
		 */
		$ids = (array) apply_filters( 'ropeline_real_accounts', array_map( 'intval', $ids ) );
		return array_fill_keys( array_map( 'intval', $ids ), true );
	}

	/**
	 * Accounts with a web link in their name, where spam bots put what they advertise.
	 *
	 * @return array ID => true.
	 */
	private static function linked_ids() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key IN ('first_name', 'last_name', 'nickname', 'billing_first_name', 'billing_last_name', 'billing_company') AND ( meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s )", '%http://%', '%https://%', '%www.%' ) );
		return array_fill_keys( array_map( 'intval', $ids ), true );
	}

	/**
	 * Whether a name holds a web link.
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	public static function has_link( $name ) {
		return (bool) preg_match( '~https?://|www\.~i', (string) $name );
	}

	/**
	 * The inbox an address really reaches: without a +tag, and for Gmail without dots.
	 *
	 * @param string $email Email.
	 * @return string
	 */
	public static function inbox( $email ) {
		$parts = explode( '@', strtolower( trim( (string) $email ) ) );
		if ( 2 !== count( $parts ) ) {
			return (string) $email;
		}
		$local = preg_replace( '/\+.*$/', '', $parts[0] );
		if ( in_array( $parts[1], array( 'gmail.com', 'googlemail.com' ), true ) ) {
			return str_replace( '.', '', $local ) . '@gmail.com';
		}
		return $local . '@' . $parts[1];
	}

	/**
	 * A Gmail address with dots scattered through it (jo.hn.sm.ith@gmail.com): three or more dots,
	 * with pieces of two letters or so between them. Gmail ignores dots, so one inbox makes endless
	 * "new" addresses, which is how bots sign up many times. first.middle.last stays normal.
	 *
	 * @param string $email Email.
	 * @return bool
	 */
	public static function dotted_gmail( $email ) {
		$parts = explode( '@', strtolower( trim( (string) $email ) ) );
		if ( 2 !== count( $parts ) || ! in_array( $parts[1], array( 'gmail.com', 'googlemail.com' ), true ) ) {
			return false;
		}
		$pieces = explode( '.', preg_replace( '/\+.*$/', '', $parts[0] ) );
		return count( $pieces ) >= 4 && strlen( implode( '', $pieces ) ) / count( $pieces ) <= 2.5;
	}

	/**
	 * The throwaway email service an address belongs to, or ''.
	 *
	 * @param string $email Email.
	 * @return string The matching domain.
	 */
	public static function throwaway_domain( $email ) {
		static $list = null;
		$at = strrpos( (string) $email, '@' );
		if ( false === $at ) {
			return '';
		}
		if ( null === $list ) {
			/**
			 * Throwaway email services. Subdomains match too.
			 *
			 * @param string[] $domains Domains.
			 */
			$list = array_fill_keys( (array) apply_filters( 'ropeline_disposable_domains', require ROPELINE_DIR . 'includes/disposable-domains.php' ), true );
		}
		$labels = explode( '.', strtolower( trim( substr( $email, $at + 1 ), " .\t\n\r" ) ) );
		while ( count( $labels ) >= 2 ) {
			$candidate = implode( '.', $labels );
			if ( isset( $list[ $candidate ] ) ) {
				return $candidate;
			}
			array_shift( $labels );
		}
		return '';
	}

	/**
	 * Accounts made in a burst: BURST or more inside BURST_WINDOW seconds.
	 *
	 * @param array $times ID => signup time.
	 * @return int[] IDs.
	 */
	public static function bursts( $times ) {
		asort( $times );
		$ids    = array_keys( $times );
		$at     = array_values( $times );
		$n      = count( $at );
		$out    = array();
		$marked = 0; // Everything before this index is already in $out.
		for ( $i = 0, $j = 0; $i < $n; $i++ ) {
			$j = max( $j, $i );
			while ( $j < $n && $at[ $j ] - $at[ $i ] <= self::BURST_WINDOW ) {
				++$j;
			}
			if ( $j - $i >= self::BURST ) {
				for ( $k = max( $i, $marked ); $k < $j; $k++ ) {
					$out[] = $ids[ $k ];
				}
				$marked = $j;
			}
		}
		return $out;
	}

	/**
	 * The Overview's "Fake accounts" box.
	 *
	 * @param bool $ask Whether it may offer Ropeline Pro (it does when it found fake accounts).
	 * @return bool Whether it did.
	 */
	public static function overview( $ask = true ) {
		if ( ! current_user_can( 'list_users' ) ) {
			return false;
		}
		$asked   = false;
		$last    = self::current();
		$reasons = self::reasons();
		?>
		<div class="ropeline-pro-teaser ropeline-accounts">
			<h2><?php esc_html_e( 'Fake accounts', 'ropeline' ); ?></h2>
			<?php if ( ! $last ) : ?>
				<p><?php esc_html_e( 'Bots make fake customer accounts: throwaway email addresses, links in their names, dozens in a few minutes. Ropeline can look through your accounts and count them. It only reads them; none are changed or deleted.', 'ropeline' ); ?></p>
				<?php Ropeline_Admin::post_button( 'ropeline_check_accounts', __( 'Check my accounts', 'ropeline' ) ); ?>
			<?php elseif ( 0 === (int) $last['fake'] ) : ?>
				<div class="ropeline-accounts__head">
					<strong>
						<?php
						/* translators: %s: number of accounts */
						echo esc_html( sprintf( _n( 'Your %s customer account looks real.', 'None of your %s customer accounts look fake.', $last['checked'], 'ropeline' ), number_format_i18n( $last['checked'] ) ) );
						?>
					</strong>
					<?php self::checked_when( $last ); ?>
				</div>
			<?php else : ?>
				<div class="ropeline-accounts__head">
					<strong>
						<?php
						/* translators: 1: number of fake-looking accounts, 2: number of accounts checked */
						echo esc_html( sprintf( _n( '%1$s of your %2$s customer accounts looks fake.', '%1$s of your %2$s customer accounts look fake.', $last['fake'], 'ropeline' ), number_format_i18n( $last['fake'] ), number_format_i18n( $last['checked'] ) ) );
						?>
					</strong>
					<?php self::checked_when( $last ); ?>
				</div>
				<ul>
					<?php foreach ( $reasons as $key => $label ) : ?>
						<?php if ( ! empty( $last['reasons'][ $key ] ) ) : ?>
							<li>
								<?php
								/* translators: 1: a reason, like "Throwaway email address", 2: number of accounts */
								echo esc_html( sprintf( __( '%1$s: %2$s', 'ropeline' ), $label, number_format_i18n( $last['reasons'][ $key ] ) ) );
								?>
							</li>
						<?php endif; ?>
					<?php endforeach; ?>
				</ul>
				<?php self::sample( $last ); ?>
				<?php if ( has_action( 'ropeline_fake_accounts' ) ) : ?>
					<?php
					/**
					 * After the fake-account count, for sites with Ropeline Pro: its delete button.
					 *
					 * @param array $last The last check (see Ropeline_Accounts::last()).
					 */
					do_action( 'ropeline_fake_accounts', $last );
					?>
				<?php elseif ( $ask ) : ?>
					<?php $asked = true; ?>
					<p>
						<?php esc_html_e( 'Ropeline Pro deletes them in one click, after checking each again, and stops new fake signups at the door.', 'ropeline' ); ?>
						<a href="<?php echo esc_url( Ropeline_Admin::trial_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Try Pro free for a week, no card', 'ropeline' ); ?></a>
					</p>
				<?php endif; ?>
			<?php endif; ?>
			<p class="description"><?php esc_html_e( 'Only customer and subscriber accounts with no orders, posts or approved comments can count as fake. Staff accounts never do.', 'ropeline' ); ?></p>
		</div>
		<?php
		return $asked;
	}

	/**
	 * "Checked 2 hours ago", and a button to check again.
	 *
	 * @param array $last The last check.
	 */
	private static function checked_when( $last ) {
		if ( empty( $last['all'] ) ) {
			/* translators: %s: number of accounts */
			echo esc_html( sprintf( __( '(The newest %s.)', 'ropeline' ), number_format_i18n( $last['checked'] ) ) ) . ' ';
		}
		/* translators: %s: time since the check, like "5 mins" */
		echo esc_html( sprintf( __( 'Checked %s ago.', 'ropeline' ), human_time_diff( (int) $last['at'] ) ) ) . ' ';
		Ropeline_Admin::post_button( 'ropeline_check_accounts', __( 'Check again', 'ropeline' ) );
	}

	/**
	 * The newest few, so the owner can see what was found and keep a real one.
	 *
	 * @param array $last The last check.
	 */
	private static function sample( $last ) {
		$reasons = self::reasons();
		$rows    = array();
		foreach ( (array) $last['sample'] as $id => $why ) {
			$user = get_userdata( (int) $id );
			if ( $user ) {
				$rows[] = array( $user, (array) $why );
			}
		}
		if ( ! $rows ) {
			return;
		}
		?>
		<table class="widefat striped ropeline-log">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Account', 'ropeline' ); ?></th>
					<th><?php esc_html_e( 'Made', 'ropeline' ); ?></th>
					<th><?php esc_html_e( 'Why it looks fake', 'ropeline' ); ?></th>
					<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'ropeline' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td><a href="<?php echo esc_url( get_edit_user_link( $row[0]->ID ) ); ?>"><?php echo esc_html( $row[0]->user_login ); ?></a><br><code><?php echo esc_html( $row[0]->user_email ); ?></code></td>
						<td>
							<?php
							/* translators: %s: time since the account was made, like "5 days" */
							echo esc_html( sprintf( __( '%s ago', 'ropeline' ), human_time_diff( strtotime( $row[0]->user_registered . ' UTC' ) ) ) );
							?>
						</td>
						<td><?php echo esc_html( implode( ' · ', array_intersect_key( $reasons, array_flip( $row[1] ) ) ) ); ?></td>
						<td><?php Ropeline_Admin::post_button( 'ropeline_not_fake', __( 'It\'s real', 'ropeline' ), array( 'user' => $row[0]->ID ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * "Check my accounts" and "Check again".
	 */
	public static function handle_check() {
		if ( ! current_user_can( Ropeline_Admin::CAP ) || ! current_user_can( 'list_users' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'ropeline' ), 403 );
		}
		check_admin_referer( 'ropeline_check_accounts' );
		$last = self::check();
		Ropeline_Admin::back( 'overview', 'accounts_checked', (string) $last['fake'] );
	}

	/**
	 * "It's real": never count this account as fake again.
	 */
	public static function handle_not_fake() {
		if ( ! current_user_can( Ropeline_Admin::CAP ) || ! current_user_can( 'list_users' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'ropeline' ), 403 );
		}
		check_admin_referer( 'ropeline_not_fake' );
		$id = isset( $_POST['user'] ) ? absint( $_POST['user'] ) : 0;
		if ( $id && get_userdata( $id ) ) {
			update_user_meta( $id, self::KEEP, 1 );
			self::check();
		}
		Ropeline_Admin::back( 'overview', 'kept_account' );
	}

	/**
	 * Messages after the buttons.
	 *
	 * @param array|null $notice Message.
	 * @param string     $key    Notice key.
	 * @param string     $value  Notice value.
	 * @return array|null
	 */
	public static function notice( $notice, $key, $value ) {
		if ( 'accounts_checked' === $key ) {
			$n = absint( $value );
			/* translators: %s: number of accounts */
			return array( $n ? sprintf( _n( 'Checked: %s account looks fake.', 'Checked: %s accounts look fake.', $n, 'ropeline' ), number_format_i18n( $n ) ) : __( 'Checked: no accounts look fake.', 'ropeline' ), true );
		}
		if ( 'kept_account' === $key ) {
			return array( __( 'Got it. Ropeline won\'t count that account as fake again.', 'ropeline' ), true );
		}
		return $notice;
	}
}
