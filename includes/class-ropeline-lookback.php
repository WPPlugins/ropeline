<?php
/**
 * The look-back: was this store card-tested? Reads the store's own WooCommerce orders from the
 * last 90 days and finds bursts of orders that failed, were cancelled or were left unpaid, which
 * is what card testing leaves behind. It only reads, through WooCommerce's own order methods, and
 * nothing leaves the site.
 *
 * @package Ropeline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Finds card-testing bursts in the store's order history.
 */
class Ropeline_Lookback {

	/**
	 * The last report.
	 */
	const OPTION = 'ropeline_lookback';

	/**
	 * How far back the report looks.
	 */
	const DAYS = 90;

	/**
	 * This many unpaid orders inside BURST_WINDOW seconds is a burst.
	 */
	const BURST        = 5;
	const BURST_WINDOW = 600;

	/**
	 * The order statuses a card-testing try can end in: the payment failed, the order was cancelled
	 * (WooCommerce cancels unpaid orders by itself), or it is still waiting for payment.
	 */
	const STATUSES = array( 'failed', 'cancelled', 'pending' );

	/**
	 * Orders read at a time, and how long the report may read for: a click of the button, or the
	 * first look, which runs by itself when the Overview opens.
	 */
	const PAGE         = 250;
	const SECONDS      = 20;
	const AUTO_SECONDS = 5;

	/**
	 * Bursts kept with the report (the newest), and how many the Overview shows before "show more".
	 */
	const LISTED = 50;
	const SHOWN  = 10;

	/**
	 * What Ropeline Pro's attack mode does, for the line under the report: failed payments in an hour
	 * across the store before it starts, and how many hours it lasts. The same numbers as
	 * Ropeline_Checkout_Shield::limits() in Ropeline Pro; a test keeps them equal.
	 */
	const PRO_ATTACK       = 10;
	const PRO_ATTACK_HOURS = 2;

	/**
	 * Hooks in (admin screens only).
	 */
	public static function init() {
		add_action( 'admin_post_ropeline_lookback', array( __CLASS__, 'handle_check' ) );
		add_filter( 'ropeline_notice', array( __CLASS__, 'notice' ), 10, 3 );
	}

	/**
	 * Whether WooCommerce is here to be read.
	 *
	 * @return bool
	 */
	public static function has_woocommerce() {
		return function_exists( 'wc_get_orders' ) && class_exists( 'WC_Order' );
	}

	/**
	 * Reads the unpaid orders of the last DAYS days, newest first, a page at a time, and reports the
	 * bursts in them. It stops early when the time is up or memory runs short, and says so, so a
	 * store with a great many orders gets a report of its most recent weeks instead of a timeout.
	 *
	 * @param array $args now (the end of the period, a timestamp), seconds (how long to read for)
	 *                    and page (orders read at a time).
	 * @return array See last().
	 */
	public static function scan( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'now'     => time(),
				'seconds' => self::SECONDS,
				'page'    => self::PAGE,
			)
		);
		$now      = (int) $args['now'];
		$since    = $now - self::DAYS * DAY_IN_SECONDS;
		$size     = max( 1, (int) $args['page'] );
		$started  = microtime( true );
		$rows     = array();
		$complete = true;
		$failed   = false;
		$statuses = array();
		foreach ( self::STATUSES as $status ) {
			$statuses[] = 'wc-' . $status;
		}
		if ( self::has_woocommerce() ) {
			$page = 1;
			do {
				try {
					$orders = wc_get_orders(
						array(
							'type'         => 'shop_order',
							'status'       => $statuses,
							'date_created' => $since . '...' . $now,
							'orderby'      => 'ID',
							'order'        => 'DESC',
							'limit'        => $size,
							'page'         => $page, // WooCommerce's own name for it: both order storages honour it.
							'paginate'     => false,
							'return'       => 'objects',
						)
					);
				} catch ( Throwable $e ) {
					$failed = true;
					break;
				}
				$orders = is_array( $orders ) ? $orders : array();
				$before = count( $rows );
				foreach ( $orders as $order ) {
					if ( $order instanceof WC_Order ) {
						$rows[ $order->get_id() ] = self::row( $order ); // By ID: an order that arrives mid-read can't be counted twice.
					}
				}
				$more = count( $orders ) === $size;
				++$page;
				// Stop when the time is up or memory runs short, and when a full page brought nothing new
				// (something is filtering the query so the pages don't move on), rather than read forever.
				if ( $more && ( microtime( true ) - $started >= (float) $args['seconds'] || self::short_of_memory() || count( $rows ) === $before ) ) {
					$complete = false;
					break;
				}
			} while ( $more );
		}

		$report             = self::analyze( $rows );
		$report['at']       = time();
		$report['days']     = self::DAYS;
		$report['until']    = $now;
		$report['complete'] = $complete;
		$report['failed']   = $failed;
		$report['found']    = count( $report['bursts'] );
		$report['bursts']   = array_slice( $report['bursts'], 0, self::LISTED );
		return $report;
	}

	/**
	 * What the report needs from one order. Email and visitor addresses are only used to count how
	 * many different ones a burst had; they are never kept.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private static function row( $order ) {
		$created = $order->get_date_created();
		$method  = trim( (string) $order->get_payment_method_title() );
		return array(
			'id'       => $order->get_id(),
			'at'       => $created ? $created->getTimestamp() : 0,
			'status'   => (string) $order->get_status(),
			'total'    => (float) $order->get_total(),
			'currency' => (string) $order->get_currency(),
			'email'    => strtolower( trim( (string) $order->get_billing_email() ) ),
			'ip'       => trim( (string) $order->get_customer_ip_address() ),
			'method'   => '' !== $method ? $method : trim( (string) $order->get_payment_method() ),
		);
	}

	/**
	 * Whether memory is running short (over two thirds of PHP's limit), so the reading should stop.
	 *
	 * @return bool
	 */
	private static function short_of_memory() {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		return $limit > 0 && memory_get_usage() > $limit * 2 / 3;
	}

	/**
	 * Finds the bursts in a list of unpaid orders: BURST or more inside BURST_WINDOW seconds. Windows
	 * that overlap are one burst, so an attack that runs for two hours is one row, not twelve.
	 *
	 * @param array $rows Orders, as row() makes them: id, at, status, total, currency, email, ip, method.
	 * @return array orders (how many were looked at), statuses (status => orders), oldest (when the
	 *               oldest of them was made), bursts (newest first, see burst()), in_bursts (orders in
	 *               all bursts) and worst (the day with the most of those: at, count), or null.
	 */
	public static function analyze( $rows ) {
		$rows = array_values( $rows );
		usort(
			$rows,
			function ( $a, $b ) {
				return $a['at'] === $b['at'] ? $a['id'] - $b['id'] : $a['at'] - $b['at'];
			}
		);
		$n        = count( $rows );
		$statuses = array();
		foreach ( $rows as $row ) {
			$statuses[ $row['status'] ] = isset( $statuses[ $row['status'] ] ) ? $statuses[ $row['status'] ] + 1 : 1;
		}

		$ranges = array(); // Each: first index, one past the last index.
		$open   = -1;      // The range being grown, or -1.
		for ( $i = 0, $j = 0; $i < $n; $i++ ) {
			$j = max( $j, $i );
			while ( $j < $n && $rows[ $j ]['at'] - $rows[ $i ]['at'] <= self::BURST_WINDOW ) {
				++$j;
			}
			if ( $j - $i < self::BURST ) {
				continue;
			}
			if ( $open >= 0 && $i < $ranges[ $open ][1] ) {
				$ranges[ $open ][1] = max( $ranges[ $open ][1], $j );
			} else {
				$ranges[] = array( $i, $j );
				$open     = count( $ranges ) - 1;
			}
		}

		$bursts    = array();
		$in_bursts = 0;
		$days      = array(); // Day => orders in bursts that day, and when the first of them was.
		foreach ( $ranges as $range ) {
			$slice      = array_slice( $rows, $range[0], $range[1] - $range[0] );
			$bursts[]   = self::burst( $slice );
			$in_bursts += count( $slice );
			foreach ( $slice as $row ) {
				$day = wp_date( 'Y-m-d', $row['at'] );
				if ( ! isset( $days[ $day ] ) ) {
					$days[ $day ] = array(
						'at'    => $row['at'],
						'count' => 0,
					);
				}
				++$days[ $day ]['count'];
			}
		}
		$worst = null;
		foreach ( $days as $day ) {
			if ( ! $worst || $day['count'] >= $worst['count'] ) { // On a tie, the later day.
				$worst = $day;
			}
		}
		return array(
			'orders'    => $n,
			'statuses'  => $statuses,
			'oldest'    => $n ? $rows[0]['at'] : 0,
			'bursts'    => array_reverse( $bursts ),
			'in_bursts' => $in_bursts,
			'worst'     => $worst,
		);
	}

	/**
	 * One burst, summed up: start and end (timestamps), count, statuses (status => orders), min and
	 * max (order totals), currencies, emails and ips (how many different ones; orders without one
	 * aren't counted), methods (payment method => orders, most used first) and first (the first
	 * order's ID).
	 *
	 * @param array $rows The burst's orders, oldest first.
	 * @return array
	 */
	private static function burst( $rows ) {
		$emails     = array();
		$ips        = array();
		$methods    = array();
		$statuses   = array();
		$currencies = array();
		$totals     = array();
		foreach ( $rows as $row ) {
			$totals[]                    = $row['total'];
			$currencies[ $row['currency'] ] = true;
			$statuses[ $row['status'] ]  = isset( $statuses[ $row['status'] ] ) ? $statuses[ $row['status'] ] + 1 : 1;
			$methods[ $row['method'] ]   = isset( $methods[ $row['method'] ] ) ? $methods[ $row['method'] ] + 1 : 1;
			if ( '' !== $row['email'] ) {
				$emails[ $row['email'] ] = true;
			}
			if ( '' !== $row['ip'] ) {
				$ips[ $row['ip'] ] = true;
			}
		}
		arsort( $methods );
		$last = end( $rows );
		return array(
			'start'      => $rows[0]['at'],
			'end'        => $last['at'],
			'count'      => count( $rows ),
			'statuses'   => $statuses,
			'min'        => min( $totals ),
			'max'        => max( $totals ),
			'currencies' => array_keys( $currencies ),
			'emails'     => count( $emails ),
			'ips'        => count( $ips ),
			'methods'    => $methods,
			'first'      => $rows[0]['id'],
		);
	}

	/**
	 * Reads the orders now and keeps the report for the Overview.
	 *
	 * @param int $seconds How long to read for.
	 * @return array See last().
	 */
	public static function check( $seconds = self::SECONDS ) {
		$report = self::scan( array( 'seconds' => $seconds ) );
		update_option( self::OPTION, $report, false );
		return $report;
	}

	/**
	 * The last report: at (when it was made), days, until, complete (false when the reading stopped
	 * early), failed (WooCommerce couldn't be read), found (bursts in all), and what analyze()
	 * returns, with only the newest LISTED bursts. Null before the first report.
	 *
	 * @return array|null
	 */
	public static function last() {
		$last = get_option( self::OPTION );
		return is_array( $last ) && isset( $last['at'], $last['bursts'], $last['found'], $last['orders'] ) ? $last : null;
	}

	/**
	 * The last report, after making the first one when there is none yet: a new install gets its
	 * answer the first time the Overview opens, within AUTO_SECONDS.
	 *
	 * @return array|null
	 */
	public static function current() {
		$last = self::last();
		return $last || ! self::has_woocommerce() ? $last : self::check( self::AUTO_SECONDS );
	}

	/**
	 * Order statuses as the owner reads them.
	 *
	 * @param array $statuses Status => orders.
	 * @return string Like "38 failed, 2 pending payment".
	 */
	private static function status_words( $statuses ) {
		$parts = array();
		foreach ( self::STATUSES as $status ) {
			$n = isset( $statuses[ $status ] ) ? (int) $statuses[ $status ] : 0;
			if ( ! $n ) {
				continue;
			}
			if ( 'failed' === $status ) {
				/* translators: %s: number of orders */
				$parts[] = sprintf( __( '%s failed', 'ropeline' ), number_format_i18n( $n ) );
			} elseif ( 'cancelled' === $status ) {
				/* translators: %s: number of orders */
				$parts[] = sprintf( __( '%s cancelled', 'ropeline' ), number_format_i18n( $n ) );
			} else {
				/* translators: %s: number of orders still waiting for payment */
				$parts[] = sprintf( __( '%s pending payment', 'ropeline' ), number_format_i18n( $n ) );
			}
		}
		return implode( ', ', $parts );
	}

	/**
	 * A date and time in the site's own timezone and formats.
	 *
	 * @param int  $at   Timestamp.
	 * @param bool $time Whether to add the time of day.
	 * @return string
	 */
	private static function when( $at, $time = true ) {
		$format = (string) get_option( 'date_format', 'F j, Y' );
		if ( $time ) {
			$format .= ', ' . (string) get_option( 'time_format', 'g:i a' );
		}
		return (string) wp_date( $format, (int) $at );
	}

	/**
	 * The Overview's "Was your store card-tested?" box.
	 *
	 * @param bool|null $woo Whether WooCommerce is here; null to look.
	 * @param bool      $ask Whether it may offer Ropeline Pro (it does when it found bursts).
	 * @return bool Whether it did.
	 */
	public static function overview( $woo = null, $ask = true ) {
		if ( ! current_user_can( Ropeline_Admin::CAP ) ) {
			return false;
		}
		$woo = null === $woo ? self::has_woocommerce() : (bool) $woo;
		if ( ! $woo ) {
			?>
			<div class="ropeline-pro-teaser ropeline-lookback" id="ropeline-lookback">
				<h2><?php esc_html_e( 'Was your store card-tested?', 'ropeline' ); ?></h2>
				<p><?php esc_html_e( 'This report reads a store\'s WooCommerce orders, so it needs WooCommerce, which isn\'t active on this site.', 'ropeline' ); ?></p>
			</div>
			<?php
			return false;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}
		$asked = false;
		$last  = self::current();
		$found = $last ? (int) $last['found'] : 0;
		?>
		<div class="ropeline-pro-teaser ropeline-lookback <?php echo esc_attr( $found ? 'ropeline-lookback--found' : 'ropeline-lookback--clear' ); ?>" id="ropeline-lookback">
			<h2><?php esc_html_e( 'Was your store card-tested?', 'ropeline' ); ?></h2>
			<?php if ( ! $last || ! empty( $last['failed'] ) ) : ?>
				<p><?php esc_html_e( 'Ropeline couldn\'t read your WooCommerce orders just now, so there is no report yet.', 'ropeline' ); ?></p>
				<?php Ropeline_Admin::post_button( 'ropeline_lookback', __( 'Check my orders', 'ropeline' ) ); ?>
			<?php else : ?>
				<div class="ropeline-accounts__head">
					<strong><?php echo esc_html( self::headline( $last ) ); ?></strong>
					<?php
					/* translators: %s: time since the report was made, like "5 mins" */
					echo esc_html( sprintf( __( 'Checked %s ago.', 'ropeline' ), human_time_diff( (int) $last['at'] ) ) ) . ' ';
					Ropeline_Admin::post_button( 'ropeline_lookback', __( 'Check again', 'ropeline' ) );
					?>
				</div>
				<p><?php echo esc_html( self::counted( $last ) ); ?></p>
				<?php if ( empty( $last['complete'] ) ) : ?>
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: number of orders, 2: a date */
								__( 'Your store has a great many of these orders, so Ropeline stopped reading early to keep this page quick. It read the newest %1$s, back to %2$s. Older orders aren\'t in this report.', 'ropeline' ),
								number_format_i18n( (int) $last['orders'] ),
								self::when( (int) $last['oldest'], false )
							)
						);
						?>
					</p>
				<?php endif; ?>
				<?php self::table( $last ); ?>
				<?php $asked = self::what_ropeline_does( $found, $ask ); ?>
			<?php endif; ?>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: number of orders, 2: number of minutes */
						__( 'A burst is %1$s or more orders within %2$s minutes that failed, were cancelled or were left unpaid. That is the trail card testing leaves, but a busy sale or a payment outage can leave it too: many different email addresses, small totals and few visitor addresses point to bots. This report only reads your orders. Nothing is changed, and nothing leaves your site.', 'ropeline' ),
						number_format_i18n( self::BURST ),
						number_format_i18n( self::BURST_WINDOW / MINUTE_IN_SECONDS )
					)
				);
				?>
			</p>
		</div>
		<?php
		return $asked;
	}

	/**
	 * The report in one line: how many bursts, how many orders in them, and the worst day.
	 *
	 * @param array $last The report.
	 * @return string
	 */
	public static function headline( $last ) {
		$found = (int) $last['found'];
		if ( ! $found ) {
			/* translators: %s: number of days */
			return sprintf( __( 'No card-testing bursts in the last %s days.', 'ropeline' ), number_format_i18n( (int) $last['days'] ) );
		}
		$line = sprintf(
			/* translators: 1: number of bursts, 2: number of days */
			_n( '%1$s burst that looks like card testing in the last %2$s days,', '%1$s bursts that look like card testing in the last %2$s days,', $found, 'ropeline' ),
			number_format_i18n( $found ),
			number_format_i18n( (int) $last['days'] )
		);
		$line .= ' ' . sprintf(
			/* translators: %s: number of orders */
			_n( 'with %s unpaid order in it.', 'with %s unpaid orders in them.', (int) $last['in_bursts'], 'ropeline' ),
			number_format_i18n( (int) $last['in_bursts'] )
		);
		if ( $found > 1 && ! empty( $last['worst'] ) ) {
			$line .= ' ' . sprintf(
				/* translators: 1: a date, 2: number of orders */
				__( 'The worst day was %1$s (%2$s).', 'ropeline' ),
				self::when( (int) $last['worst']['at'], false ),
				number_format_i18n( (int) $last['worst']['count'] )
			);
		}
		return $line;
	}

	/**
	 * What was looked at: how many orders failed, were cancelled or were left unpaid, bursts or not.
	 *
	 * @param array $last The report.
	 * @return string
	 */
	public static function counted( $last ) {
		$orders = (int) $last['orders'];
		if ( ! $orders ) {
			return __( 'No orders failed, were cancelled or were left unpaid in that time.', 'ropeline' );
		}
		return sprintf(
			/* translators: 1: number of orders, 2: how they ended, like "30 failed, 5 cancelled, 2 pending payment" */
			_n( 'Ropeline read the %1$s order that failed, was cancelled or was left unpaid in that time (%2$s).', 'Ropeline read the %1$s orders that failed, were cancelled or were left unpaid in that time (%2$s).', $orders, 'ropeline' ),
			number_format_i18n( $orders ),
			self::status_words( (array) $last['statuses'] )
		);
	}

	/**
	 * The bursts, newest first: the first SHOWN in sight, the rest behind "Show more".
	 *
	 * @param array $last The report.
	 */
	private static function table( $last ) {
		$bursts = (array) $last['bursts'];
		if ( ! $bursts ) {
			return;
		}
		self::rows( array_slice( $bursts, 0, self::SHOWN ) );
		$rest = array_slice( $bursts, self::SHOWN );
		if ( $rest ) {
			echo '<details><summary>';
			/* translators: %s: number of bursts */
			echo esc_html( sprintf( _n( 'Show %s earlier burst', 'Show %s earlier bursts', count( $rest ), 'ropeline' ), number_format_i18n( count( $rest ) ) ) );
			echo '</summary>';
			self::rows( $rest );
			echo '</details>';
		}
		if ( (int) $last['found'] > count( $bursts ) ) {
			/* translators: 1: number of bursts listed, 2: number of bursts found */
			echo '<p>' . esc_html( sprintf( __( 'The newest %1$s of %2$s bursts are listed.', 'ropeline' ), number_format_i18n( count( $bursts ) ), number_format_i18n( (int) $last['found'] ) ) ) . '</p>';
		}
	}

	/**
	 * A table of bursts.
	 *
	 * @param array $bursts Bursts, as burst() makes them.
	 */
	private static function rows( $bursts ) {
		?>
		<table class="widefat striped ropeline-log">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Started', 'ropeline' ); ?></th>
					<th><?php esc_html_e( 'Lasted', 'ropeline' ); ?></th>
					<th><?php esc_html_e( 'Unpaid orders', 'ropeline' ); ?></th>
					<th><?php esc_html_e( 'Order totals', 'ropeline' ); ?></th>
					<th><?php esc_html_e( 'Email addresses', 'ropeline' ); ?></th>
					<th><?php esc_html_e( 'Visitor addresses', 'ropeline' ); ?></th>
					<th><?php esc_html_e( 'Paid with', 'ropeline' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $bursts as $burst ) : ?>
					<tr>
						<td>
							<?php echo esc_html( self::when( (int) $burst['start'] ) ); ?><br>
							<a href="<?php echo esc_url( self::order_url( (int) $burst['first'] ) ); ?>"><?php esc_html_e( 'First order', 'ropeline' ); ?></a>
						</td>
						<td><?php echo esc_html( self::lasted( (int) $burst['start'], (int) $burst['end'] ) ); ?></td>
						<td><strong><?php echo esc_html( number_format_i18n( (int) $burst['count'] ) ); ?></strong><br><?php echo esc_html( self::status_words( (array) $burst['statuses'] ) ); ?></td>
						<td><?php echo wp_kses_post( self::totals( $burst ) ); ?></td>
						<td><?php echo esc_html( self::different( (int) $burst['emails'] ) ); ?></td>
						<td><?php echo esc_html( self::different( (int) $burst['ips'] ) ); ?></td>
						<td><?php echo esc_html( self::methods( (array) $burst['methods'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Where an order opens in wp-admin, whichever order storage WooCommerce uses.
	 *
	 * @param int $id Order ID.
	 * @return string
	 */
	private static function order_url( $id ) {
		if ( class_exists( 'Automattic\WooCommerce\Utilities\OrderUtil' ) && method_exists( 'Automattic\WooCommerce\Utilities\OrderUtil', 'get_order_admin_edit_url' ) ) {
			return (string) Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_edit_url( $id );
		}
		return admin_url( 'post.php?post=' . absint( $id ) . '&action=edit' );
	}

	/**
	 * How long a burst ran.
	 *
	 * @param int $start First order.
	 * @param int $end   Last order.
	 * @return string
	 */
	private static function lasted( $start, $end ) {
		return $end - $start < MINUTE_IN_SECONDS ? __( 'Under a minute', 'ropeline' ) : human_time_diff( $start, $end );
	}

	/**
	 * A burst's order totals, lowest to highest, as WooCommerce writes prices.
	 *
	 * @param array $burst Burst.
	 * @return string HTML.
	 */
	private static function totals( $burst ) {
		$currencies = (array) $burst['currencies'];
		if ( 1 !== count( $currencies ) ) {
			/* translators: %s: number of currencies */
			return esc_html( sprintf( __( 'In %s currencies', 'ropeline' ), number_format_i18n( count( $currencies ) ) ) );
		}
		$args = array( 'currency' => $currencies[0] );
		$low  = wc_price( (float) $burst['min'], $args );
		if ( (float) $burst['min'] === (float) $burst['max'] ) {
			/* translators: %s: a price */
			return sprintf( __( 'All %s', 'ropeline' ), $low );
		}
		/* translators: 1: lowest price, 2: highest price */
		return sprintf( __( '%1$s to %2$s', 'ropeline' ), $low, wc_price( (float) $burst['max'], $args ) );
	}

	/**
	 * "12 different", or that the orders recorded none.
	 *
	 * @param int $n How many different ones.
	 * @return string
	 */
	private static function different( $n ) {
		if ( ! $n ) {
			return __( 'None recorded', 'ropeline' );
		}
		/* translators: %s: how many different email addresses or visitor addresses */
		return sprintf( _n( 'Just %s', '%s different', $n, 'ropeline' ), number_format_i18n( $n ) );
	}

	/**
	 * A burst's payment methods, most used first.
	 *
	 * @param array $methods Method => orders.
	 * @return string
	 */
	private static function methods( $methods ) {
		$parts = array();
		foreach ( $methods as $name => $n ) {
			$name = '' !== (string) $name ? (string) $name : __( 'None recorded', 'ropeline' );
			/* translators: 1: a payment method, 2: number of orders */
			$parts[] = 1 === count( $methods ) ? $name : sprintf( __( '%1$s (%2$s)', 'ropeline' ), $name, number_format_i18n( (int) $n ) );
		}
		return implode( ', ', $parts );
	}

	/**
	 * What Ropeline Pro adds against card testing, after a line on this plugin's own checkout lock.
	 *
	 * @return string
	 */
	public static function what_pro_adds() {
		return sprintf(
			/* translators: 1: number of failed payments, 2: number of hours */
			__( 'Bots that change address for every card can get around the lock. Ropeline Pro goes further: it also counts by email address, browser and customer account, and after %1$s failed payments across your store in an hour it only takes orders from shoppers who opened your checkout page, for %2$s hours.', 'ropeline' ),
			number_format_i18n( self::PRO_ATTACK ),
			number_format_i18n( self::PRO_ATTACK_HOURS )
		);
	}

	/**
	 * One honest line: what this free plugin does about card testing and what it doesn't. When bursts
	 * were found, and nothing above it on the page offered Ropeline Pro, also what Pro adds.
	 *
	 * @param int  $found Bursts in the report.
	 * @param bool $ask   Whether it may offer Ropeline Pro.
	 * @return bool Whether it did.
	 */
	private static function what_ropeline_does( $found, $ask ) {
		if ( Ropeline_Checkout_Lock::pro_has_it() ) {
			echo '<p>' . esc_html( Ropeline_Checkout_Lock::in_words() ) . '</p>';
			return false;
		}
		$ask   = $ask && $found;
		$warns = sprintf(
			/* translators: %s: number of failed payments */
			__( 'It also warns you in wp-admin when %s or more payments fail within 24 hours.', 'ropeline' ),
			number_format_i18n( Ropeline_Glance::CARD_TESTING )
		);
		if ( Ropeline_Settings::get( 'card_alarm' ) ) {
			$warns = sprintf(
				/* translators: 1: number of failed payments, 2: the same number */
				__( 'It also warns you in wp-admin when %1$s or more payments fail within 24 hours, and emails you when %2$s fail within an hour.', 'ropeline' ),
				number_format_i18n( Ropeline_Glance::CARD_TESTING ),
				number_format_i18n( Ropeline_Glance::CARD_TESTING )
			);
		}
		$limit = $ask ? self::what_pro_adds() : __( 'Bots that change address for every card can get around the lock.', 'ropeline' );
		$line  = __( 'From here on:', 'ropeline' ) . ' ' . Ropeline_Checkout_Lock::in_words() . ' ' . $warns . ' ' . $limit;
		?>
		<p>
			<?php echo esc_html( $line ); ?>
			<?php if ( $ask ) : ?>
				</p><p>
				<a class="button button-primary" href="<?php echo esc_url( Ropeline_Admin::trial_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Try Pro free for a week, no card', 'ropeline' ); ?></a>
			<?php endif; ?>
			<?php if ( $found ) : ?>
				<a href="https://getropeline.com/card-testing" target="_blank" rel="noopener"><?php esc_html_e( 'What to do after card testing', 'ropeline' ); ?></a>
			<?php endif; ?>
		</p>
		<?php
		return (bool) $ask;
	}

	/**
	 * "Check my orders" and "Check again".
	 */
	public static function handle_check() {
		if ( ! current_user_can( Ropeline_Admin::CAP ) || ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'ropeline' ), 403 );
		}
		check_admin_referer( 'ropeline_lookback' );
		if ( ! self::has_woocommerce() ) {
			Ropeline_Admin::back( 'overview', 'lookback_needs_woo' );
		}
		$last = self::check();
		Ropeline_Admin::back( 'overview', 'lookback', (string) $last['found'] );
	}

	/**
	 * Messages after the button.
	 *
	 * @param array|null $notice Message.
	 * @param string     $key    Notice key.
	 * @param string     $value  Notice value.
	 * @return array|null
	 */
	public static function notice( $notice, $key, $value ) {
		if ( 'lookback' === $key ) {
			$n = absint( $value );
			/* translators: %s: number of bursts */
			return array( $n ? sprintf( _n( 'Checked: %s burst that looks like card testing.', 'Checked: %s bursts that look like card testing.', $n, 'ropeline' ), number_format_i18n( $n ) ) : __( 'Checked: no card-testing bursts.', 'ropeline' ), true );
		}
		if ( 'lookback_needs_woo' === $key ) {
			return array( __( 'The card-testing report needs WooCommerce.', 'ropeline' ), false );
		}
		return $notice;
	}
}
