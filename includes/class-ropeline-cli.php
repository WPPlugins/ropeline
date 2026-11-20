<?php
/**
 * WP-CLI command, for whoever has a server's command line when a person is locked out:
 *
 *   wp ropeline unlock 203.0.113.7         clears that address's lockouts and counters
 *   wp ropeline unlock jo@example.com      clears the checkout pause and account guard on that email
 *
 * It lets them in again once, the same as Unlock on the Overview: it doesn't trust them for good.
 *
 * @package Ropeline
 */

defined( 'ABSPATH' ) || exit;

/**
 * The ropeline command.
 */
class Ropeline_CLI {

	/**
	 * Adds the command when WP-CLI is running.
	 */
	public static function register() {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'ropeline', __CLASS__ );
		}
	}

	/**
	 * Lets an address or an email in again.
	 *
	 * @param string $who Address or email.
	 * @return array ok (bool), message (string).
	 */
	public static function do_unlock( $who ) {
		$who = trim( (string) $who );
		if ( ! Ropeline_Plugin::unlock( $who ) ) {
			return array(
				'ok'      => false,
				'message' => 'Give an IP address (like 203.0.113.7) or an email address.',
			);
		}
		return array(
			'ok'      => true,
			'message' => sprintf( '%s can try again now. It isn\'t trusted for good: keep getting the password wrong and the lockout comes back.', $who ),
		);
	}

	/**
	 * Lets a locked-out address or email in again, once.
	 *
	 * ## OPTIONS
	 *
	 * <who>
	 * : An IP address, or the email address of a customer whose checkout or account was paused.
	 *
	 * ## EXAMPLES
	 *
	 *     wp ropeline unlock 203.0.113.7
	 *     wp ropeline unlock jo@example.com
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function unlock( $args, $assoc_args ) {
		$result = self::do_unlock( isset( $args[0] ) ? $args[0] : '' );
		if ( $result['ok'] ) {
			WP_CLI::success( $result['message'] );
		} else {
			WP_CLI::error( $result['message'] );
		}
	}
}
