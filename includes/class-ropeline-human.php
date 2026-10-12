<?php
/**
 * "Prove you're human": an optional Cloudflare Turnstile check for people stopped by a limit.
 *
 * Limits count by network address, so a bot on shared Wi-Fi can use up everyone's allowance.
 * A person who passes the check gets their own allowance for an hour: their browser is counted
 * on its own instead of with the whole network. It never lifts the checkout pause after declined
 * cards, the bot traps, or the botnet guard on an account.
 *
 * @package Ropeline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turnstile page, check and pass cookie.
 */
class Ropeline_Human {

	const COOKIE     = 'ropeline_human';
	const LIFETIME   = HOUR_IN_SECONDS;
	const ACTION     = 'ropeline_human';
	const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Cloudflare's verification API, not a copy of a file.
	const SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Turnstile is a service: Cloudflare requires its script to load from Cloudflare. Documented under External services.

	/**
	 * Hooks in.
	 */
	public static function init() {
		add_action( 'login_form_' . self::ACTION, array( __CLASS__, 'page' ) );
	}

	/**
	 * Whether the store owner added Turnstile keys.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return '' !== (string) Ropeline_Settings::get( 'turnstile_site' ) && '' !== (string) Ropeline_Settings::get( 'turnstile_secret' );
	}

	/**
	 * Address of the check, which sends the person back where they were afterwards.
	 *
	 * @param string $back Where to go after passing.
	 * @return string
	 */
	public static function url( $back = '' ) {
		if ( '' === $back ) {
			$referer = wp_get_referer();
			$back    = $referer ? $referer : home_url( '/' );
		}
		return add_query_arg(
			array(
				'action'      => self::ACTION,
				'redirect_to' => rawurlencode( $back ),
			),
			wp_login_url()
		);
	}

	/**
	 * The sentence added to a "please wait" message, or '' when the check is off.
	 *
	 * @param string $back Where to go after passing.
	 * @return string
	 */
	public static function offer( $back = '' ) {
		if ( ! self::enabled() ) {
			return '';
		}
		return ' ' . sprintf(
			/* translators: %s: URL of the "prove you're human" check */
			__( 'Or <a href="%s">prove you\'re human</a> to continue now.', 'ropeline' ),
			esc_url( self::url( $back ) )
		);
	}

	/**
	 * The pass this browser holds for this address, or '' if none. The pass is tied to the
	 * visitor's network, so it cannot be handed out to other machines.
	 *
	 * @param string $ip Visitor address.
	 * @return string Pass ID.
	 */
	public static function pass( $ip ) {
		if ( '' === $ip || empty( $_COOKIE[ self::COOKIE ] ) || ! self::enabled() ) {
			return '';
		}
		$parts = explode( '.', sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) );
		if ( 3 !== count( $parts ) || ! ctype_alnum( $parts[0] ) || ! ctype_digit( $parts[1] ) ) {
			return '';
		}
		list( $id, $time, $mac ) = $parts;
		$age                     = Ropeline_Limiter::now() - (int) $time;
		if ( $age < 0 || $age > self::LIFETIME || ! hash_equals( self::mac( $id, (int) $time, $ip ), $mac ) ) {
			return '';
		}
		return $id;
	}

	/**
	 * Gives this browser a pass for an hour.
	 *
	 * @param string $ip Visitor address.
	 * @return string Cookie value.
	 */
	public static function issue( $ip ) {
		$id                      = wp_generate_password( 20, false );
		$time                    = Ropeline_Limiter::now();
		$value                   = $id . '.' . $time . '.' . self::mac( $id, $time, $ip );
		$_COOKIE[ self::COOKIE ] = $value;
		if ( ! headers_sent() ) {
			setcookie(
				self::COOKIE,
				$value,
				array(
					'expires'  => $time + self::LIFETIME,
					'path'     => COOKIEPATH ? COOKIEPATH : '/',
					'domain'   => COOKIE_DOMAIN ? (string) COOKIE_DOMAIN : '',
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
		}
		return $value;
	}

	/**
	 * Signature over the pass, its time and the visitor's network.
	 *
	 * @param string $id   Pass ID.
	 * @param int    $time When it was issued.
	 * @param string $ip   Visitor address.
	 * @return string
	 */
	private static function mac( $id, $time, $ip ) {
		return hash_hmac( 'sha256', $id . '|' . $time . '|' . Ropeline_Plugin::bucket( $ip ), wp_salt( 'auth' ) . self::COOKIE );
	}

	/**
	 * Asks Cloudflare whether a Turnstile token is good. Only the token and the secret key are sent.
	 *
	 * @param string $token Token from the widget.
	 * @return bool
	 */
	public static function verify( $token ) {
		if ( '' === $token || strlen( $token ) > 2048 ) {
			return false;
		}
		$response = wp_remote_post(
			self::VERIFY_URL,
			array(
				'timeout' => 10,
				'body'    => array(
					'secret'   => (string) Ropeline_Settings::get( 'turnstile_secret' ),
					'response' => $token,
				),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || true !== ( isset( $data['success'] ) ? $data['success'] : false ) ) {
			return false;
		}
		return empty( $data['action'] ) || self::ACTION === $data['action'];
	}

	/**
	 * The check itself, at wp-login.php?action=ropeline_human.
	 */
	public static function page() {
		$back = isset( $_REQUEST['redirect_to'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ), home_url( '/' ) ) : home_url( '/' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only used to send the visitor back.
		if ( ! self::enabled() ) {
			wp_safe_redirect( $back );
			exit;
		}
		$error = '';
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
			$token = isset( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( wp_unslash( $_POST['cf-turnstile-response'] ) ) : '';
			if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), self::ACTION ) ) {
				$error = __( 'This page expired. Please try again.', 'ropeline' );
			} elseif ( self::verify( $token ) ) {
				self::issue( Ropeline_Plugin::client_ip() );
				Ropeline_Log::add( 'login', 'allowed', __( 'Someone passed the "prove you\'re human" check and got their own allowance for an hour', 'ropeline' ) );
				wp_safe_redirect( $back );
				exit;
			} else {
				$error = __( 'The check did not go through. Please try again.', 'ropeline' );
			}
		}

		wp_enqueue_script( 'ropeline-turnstile', self::SCRIPT_URL, array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Cloudflare asks that api.js is loaded unchanged.
		login_header( __( 'Prove you\'re human', 'ropeline' ), '', $error ? new WP_Error( 'ropeline_human', $error ) : new WP_Error() );
		?>
		<form method="post" action="<?php echo esc_url( self::url( $back ) ); ?>">
			<p><?php esc_html_e( 'There has been a lot of activity from your network, so this site paused it. Pass this quick check to carry on straight away.', 'ropeline' ); ?></p>
			<div class="cf-turnstile" data-sitekey="<?php echo esc_attr( (string) Ropeline_Settings::get( 'turnstile_site' ) ); ?>" data-action="<?php echo esc_attr( self::ACTION ); ?>" style="margin:16px 0"></div>
			<?php wp_nonce_field( self::ACTION ); ?>
			<p class="submit"><input type="submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Continue', 'ropeline' ); ?>"></p>
		</form>
		<?php
		login_footer();
		exit;
	}
}
