<?php
/**
 * TSLA_Billing - v1.0.1 revenue path: Upgrade / Manage billing buttons,
 * signed checkout and portal requests, hosted-service plan refresh.
 *
 * Signing (billing API, different from scanner auth): canonical string
 * "v1\n" . METHOD . "\n" . PATH . "\n" . TIMESTAMP . "\n" . NONCE . "\n" . sha256_hex(RAW_BODY),
 * key = tsla_hmac_secret, headers X-Site-Id / X-Timestamp / X-Nonce / X-Signature.
 * The secret, the signature and the site key are never logged or printed.
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( 'ABSPATH' ) || exit;

class TSLA_Billing {

	const PAID_PLANS = array( 'starter', 'pro', 'agency' );
	const ALL_PLANS  = array( 'free', 'starter', 'pro', 'agency' );

	public static function init(): void {
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_stripe_redirect_hosts' ) );
		add_action( 'admin_post_tsla_upgrade', array( __CLASS__, 'handle_upgrade' ) );
		add_action( 'admin_post_tsla_manage_billing', array( __CLASS__, 'handle_manage_billing' ) );
		add_action( 'tsla_refresh_plan', array( __CLASS__, 'cron_refresh_plan' ) );
		add_action( 'current_screen', array( __CLASS__, 'maybe_refresh_on_admin_load' ), 20 );
		add_action( 'admin_init', array( __CLASS__, 'heal_cron' ), 20 );
	}

	/** Schedule the daily plan refresh on activation. */
	public static function activate(): void {
		if ( false === wp_next_scheduled( 'tsla_refresh_plan' ) ) {
			wp_schedule_event( time() + 120, 'daily', 'tsla_refresh_plan' );
		}
	}

	/** Heal a missing daily plan-refresh schedule (admin_init). */
	public static function heal_cron(): void {
		if ( false === wp_next_scheduled( 'tsla_refresh_plan' ) ) {
			wp_schedule_event( time() + 120, 'daily', 'tsla_refresh_plan' );
		}
	}

	/** Daily cron handler: forced refresh. */
	public static function cron_refresh_plan(): void {
		self::refresh_plan( true );
	}

	/** Cached refresh when the plugin admin page loads (never on admin-post/ajax). */
	public static function maybe_refresh_on_admin_load( $screen = null ): void {
		if ( ! ( $screen instanceof WP_Screen ) && function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
		}
		// The same page is registered both as a top-level menu and under Settings
		// (add_options_page with the same slug), so match both screen ids.
		$plugin_screens = array(
			'toplevel_page_' . TSLA_Admin::PAGE_SLUG,
			'settings_page_' . TSLA_Admin::PAGE_SLUG,
		);
		if ( ! ( $screen instanceof WP_Screen ) || ! in_array( $screen->id, $plugin_screens, true ) ) {
			return;
		}
		self::refresh_plan();
	}

	private static function is_connected(): bool {
		return '' !== (string) get_option( 'tsla_site_key', '' )
			&& '' !== (string) get_option( 'tsla_hmac_secret', '' );
	}

	private static function api_base(): string {
		return rtrim( (string) get_option( 'tsla_api_url', '' ), '/' );
	}

	/**
	 * Build the four signed billing headers (plus Content-Type on POST).
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Request path, no query string, no host.
	 * @param string $body   Exact raw body bytes to be sent ('' for GET).
	 * @return array
	 */
	public static function signed_headers( string $method, string $path, string $body ): array {
		$method    = strtoupper( $method );
		$secret    = (string) get_option( 'tsla_hmac_secret', '' );
		$site_id   = absint( get_option( 'tsla_site_id', 0 ) );
		$timestamp = time();
		$nonce     = bin2hex( random_bytes( 12 ) );
		$canonical = "v1\n" . $method . "\n" . $path . "\n" . $timestamp . "\n"
					. $nonce . "\n" . hash( 'sha256', $body );
		$headers   = array(
			'X-Site-Id'   => (string) $site_id,
			'X-Timestamp' => (string) $timestamp,
			'X-Nonce'     => $nonce,
			'X-Signature' => hash_hmac( 'sha256', $canonical, $secret ),
		);
		if ( 'POST' === $method ) {
			$headers['Content-Type'] = 'application/json';
		}
		return $headers;
	}

	/**
	 * Return the stored billing site id, backfilling it from the signed
	 * scanner /api/v1/status endpoint for sites connected by 1.0.0.
	 *
	 * @return int Site id, or 0 when unavailable.
	 */
	public static function ensure_site_id(): int {
		$site_id = absint( get_option( 'tsla_site_id', 0 ) );
		if ( $site_id > 0 ) {
			return $site_id;
		}
		if ( ! self::is_connected() ) {
			return 0;
		}
		$site_key = (string) get_option( 'tsla_site_key', '' );
		$secret   = (string) get_option( 'tsla_hmac_secret', '' );
		$path     = '/api/v1/status';
		$headers  = TSLA_Auth::sign_request( 'GET', $path, $site_key, $secret, '' );
		$response = wp_safe_remote_get(
			self::api_base() . $path,
			array(
				'headers'     => $headers,
				'timeout'     => 20,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) ) {
			return 0;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return 0;
		}
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['site_id'] ) ) {
			return 0;
		}
		if ( ! is_int( $decoded['site_id'] ) || $decoded['site_id'] <= 0 ) {
			return 0;
		}
		$site_id = absint( $decoded['site_id'] );
		update_option( 'tsla_site_id', $site_id );
		return $site_id;
	}

	/**
	 * R6 MF-2: exact Stripe host allowlist, self-contained (PHP built-ins and
	 * wp_parse_url only). Accepts only https URLs on exactly
	 * checkout.stripe.com or billing.stripe.com, no userinfo, port absent or
	 * 443; rejects any backslash, percent-encoded backslash (%5c, any case),
	 * whitespace or control character, and the empty string.
	 */
	private static function allowed_stripe_url( $url ): bool {
		if ( ! is_string( $url ) || '' === $url ) {
			return false;
		}
		if ( false !== strpos( $url, '\\' ) ) {
			return false;
		}
		if ( false !== stripos( $url, '%5c' ) ) {
			return false;
		}
		if ( 1 === preg_match( '/[\s\x00-\x20\x7f]/', $url ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
		if ( 'https' !== $scheme ) {
			return false;
		}
		if ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) {
			return false;
		}
		$host = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
		return in_array( $host, array( 'checkout.stripe.com', 'billing.stripe.com' ), true );
	}

	/**
	 * Allow wp_safe_redirect() to send admins to the Stripe Checkout and
	 * Billing Portal hosts. Only these two exact hosts are added; the
	 * redirect URL itself is still validated by allowed_stripe_url() first.
	 *
	 * @param string[] $hosts Allowed redirect hosts.
	 * @return string[]
	 */
	public static function allow_stripe_redirect_hosts( $hosts ): array {
		$hosts   = is_array( $hosts ) ? $hosts : array();
		$hosts[] = 'checkout.stripe.com';
		$hosts[] = 'billing.stripe.com';
		return array_values( array_unique( $hosts ) );
	}

	private static function redirect_notice( string $code ): void {
		$url = add_query_arg(
			array(
				'page'        => TSLA_Admin::PAGE_SLUG,
				'tsla_notice' => $code,
				'_tsla_nonce' => wp_create_nonce( 'tsla_notice' ),
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/** admin-post tsla_upgrade: signed POST /v1/billing/checkout then Stripe redirect. */
	public static function handle_upgrade(): void {
		check_admin_referer( 'tsla_upgrade' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'tessara-site-link-audit' ), '', 403 );
		}
		$plan = isset( $_POST['plan'] ) ? sanitize_key( wp_unslash( (string) $_POST['plan'] ) ) : '';
		if ( ! in_array( $plan, self::PAID_PLANS, true ) ) {
			self::redirect_notice( 'billing_bad_plan' );
		}
		if ( ! self::is_connected() ) {
			self::redirect_notice( 'billing_not_connected' );
		}
		if ( self::ensure_site_id() <= 0 ) {
			self::redirect_notice( 'billing_need_reconnect' );
		}
		$path     = '/v1/billing/checkout';
		$body     = wp_json_encode( array( 'plan' => $plan ) );
		$headers  = self::signed_headers( 'POST', $path, $body );
		$response = wp_safe_remote_post(
			self::api_base() . $path,
			array(
				'headers'     => $headers,
				'body'        => $body,
				'timeout'     => 20,
				'redirection' => 0,
				'data_format' => 'body',
			)
		);
		if ( is_wp_error( $response ) ) {
			self::redirect_notice( 'billing_unreachable' );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
			$url     = is_array( $decoded ) && isset( $decoded['url'] ) ? $decoded['url'] : '';
			if ( self::allowed_stripe_url( $url ) ) {
				// The customer is about to change the plan at Stripe: drop the 5-minute plan cache so the
				// first plugin page load after the return re-reads the plan instead of showing the old one.
				delete_transient( 'tsla_plan_checked' );
				delete_transient( 'tsla_plan_fail' );
				wp_safe_redirect( $url ); // External Stripe host, allowlisted via allowed_redirect_hosts and allowed_stripe_url().
				exit;
			}
			self::redirect_notice( 'billing_bad_url' );
		}
		if ( 409 === $code ) {
			self::refresh_plan( true );
			self::redirect_notice( 'billing_already_subscribed' );
		}
		if ( 401 === $code ) {
			self::redirect_notice( 'billing_auth_failed' );
		}
		if ( 502 === $code || 503 === $code ) {
			self::redirect_notice( 'billing_unavailable' );
		}
		self::redirect_notice( 'billing_failed' );
	}

	/** admin-post tsla_manage_billing: signed POST /v1/billing/portal then Stripe redirect. */
	public static function handle_manage_billing(): void {
		check_admin_referer( 'tsla_manage_billing' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'tessara-site-link-audit' ), '', 403 );
		}
		if ( ! self::is_connected() ) {
			self::redirect_notice( 'billing_not_connected' );
		}
		if ( self::ensure_site_id() <= 0 ) {
			self::redirect_notice( 'billing_need_reconnect' );
		}
		$path     = '/v1/billing/portal';
		$body     = '{}';
		$headers  = self::signed_headers( 'POST', $path, $body );
		$response = wp_safe_remote_post(
			self::api_base() . $path,
			array(
				'headers'     => $headers,
				'body'        => $body,
				'timeout'     => 20,
				'redirection' => 0,
				'data_format' => 'body',
			)
		);
		if ( is_wp_error( $response ) ) {
			self::redirect_notice( 'billing_unreachable' );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
			$url     = is_array( $decoded ) && isset( $decoded['url'] ) ? $decoded['url'] : '';
			if ( self::allowed_stripe_url( $url ) ) {
				// The customer is about to change the plan at Stripe: drop the 5-minute plan cache so the
				// first plugin page load after the return re-reads the plan instead of showing the old one.
				delete_transient( 'tsla_plan_checked' );
				delete_transient( 'tsla_plan_fail' );
				wp_safe_redirect( $url ); // External Stripe host, allowlisted via allowed_redirect_hosts and allowed_stripe_url().
				exit;
			}
			self::redirect_notice( 'billing_bad_url' );
		}
		if ( 409 === $code ) {
			self::redirect_notice( 'billing_no_customer' );
		}
		if ( 401 === $code ) {
			self::redirect_notice( 'billing_auth_failed' );
		}
		if ( 502 === $code || 503 === $code ) {
			self::redirect_notice( 'billing_unavailable' );
		}
		self::redirect_notice( 'billing_failed' );
	}

	/**
	 * Cancel this site's paid plan through the hosted billing service (POST /v1/billing/cancel, signed).
	 * The plugin's "Cancel my plan now" button calls this.
	 *
	 * @param string $reason Optional cancel reason code.
	 * @return array { ok: bool, code: string, already: bool } ok is true only when the
	 *               service reports HTTP 200 with cancelled=true and status=canceled
	 *               (ended now) or status=cancel_scheduled (the paid plan runs to the
	 *               end of the billing period), both only after Stripe confirms it.
	 */
	public static function cancel_plan_now( string $reason = '' ): array {
		if ( ! self::is_connected() ) {
			return array(
				'ok'      => false,
				'code'    => 'not_connected',
				'already' => false,
			);
		}
		if ( self::ensure_site_id() <= 0 ) {
			return array(
				'ok'      => false,
				'code'    => 'need_reconnect',
				'already' => false,
			);
		}
		$path     = '/v1/billing/cancel';
		$body     = (string) wp_json_encode(
			array(
				'reason'        => $reason,
				'period_end_ok' => true,
			)
		);
		$headers  = self::signed_headers( 'POST', $path, $body );
		$response = wp_safe_remote_post(
			self::api_base() . $path,
			array(
				'headers'     => $headers,
				'body'        => $body,
				'timeout'     => 30,
				'redirection' => 0,
				'data_format' => 'body',
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'      => false,
				'code'    => 'unreachable',
				'already' => false,
			);
		}
		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 === $code && is_array( $decoded )
			&& isset( $decoded['cancelled'], $decoded['status'] )
			&& true === $decoded['cancelled'] && 'cancel_scheduled' === $decoded['status'] ) {
			// E-05: keep the paid plan; the entitlements refresh moves to Free later.
			delete_transient( 'tsla_plan_checked' );
			delete_transient( 'tsla_plan_fail' );
			update_option( 'tsla_cancel_at', isset( $decoded['period_end'] ) && is_numeric( $decoded['period_end'] ) ? (int) $decoded['period_end'] : 0, false );
			return array(
				'ok'      => true,
				'code'    => 'scheduled',
				'already' => ! empty( $decoded['already_cancelled'] ),
			);
		}
		if ( 200 === $code && is_array( $decoded )
			&& isset( $decoded['cancelled'], $decoded['status'] )
			&& true === $decoded['cancelled'] && 'canceled' === $decoded['status'] ) {
			delete_transient( 'tsla_plan_checked' );
			delete_transient( 'tsla_plan_fail' );
			update_option( 'tsla_plan', 'free' );
			update_option( 'tsla_plan_status', 'canceled' );
			delete_option( 'tsla_cancel_at' );
			return array(
				'ok'      => true,
				'code'    => 'canceled',
				'already' => ! empty( $decoded['already_cancelled'] ),
			);
		}
		$err = is_array( $decoded ) && isset( $decoded['error'] ) && is_string( $decoded['error'] ) ? $decoded['error'] : '';
		if ( 409 === $code && 'no_subscription' === $err ) {
			return array(
				'ok'      => false,
				'code'    => 'no_subscription',
				'already' => false,
			);
		}
		if ( 401 === $code ) {
			return array(
				'ok'      => false,
				'code'    => 'auth_failed',
				'already' => false,
			);
		}
		return array(
			'ok'      => false,
			'code'    => 'failed',
			'already' => false,
		);
	}

	/**
	 * Refresh the stored plan from GET /v1/entitlements/<site_id> (signed).
	 * Cached 5 minutes via tsla_plan_checked; failures back off 60 s via tsla_plan_fail.
	 * On any failure nothing changes (plan, cadence, schedules stay).
	 *
	 * @param bool $force Skip the transient caches.
	 * @return bool
	 */
	public static function refresh_plan( bool $force = false ): bool {
		if ( ! self::is_connected() ) {
			return false;
		}
		$site_id = self::ensure_site_id();
		if ( $site_id <= 0 ) {
			return false;
		}
		if ( ! $force ) {
			if ( false !== get_transient( 'tsla_plan_checked' ) ) {
				return false;
			}
			if ( false !== get_transient( 'tsla_plan_fail' ) ) {
				return false;
			}
		}
		$path        = '/v1/entitlements/' . $site_id;
		$headers     = self::signed_headers( 'GET', $path, '' );
		$response    = wp_safe_remote_get(
			self::api_base() . $path,
			array(
				'headers'     => $headers,
				'timeout'     => 20,
				'redirection' => 0,
			)
		);
		$plan        = null;
		$plan_status = '';
		if ( ! is_wp_error( $response )
			&& 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $decoded )
				&& isset( $decoded['plan'] )
				&& is_string( $decoded['plan'] )
				&& in_array( $decoded['plan'], self::ALL_PLANS, true ) ) {
				$plan = $decoded['plan'];
				if ( isset( $decoded['plan_status'] ) && is_string( $decoded['plan_status'] ) ) {
					$plan_status = sanitize_key( $decoded['plan_status'] );
				}
			}
		}
		if ( null === $plan ) {
			set_transient( 'tsla_plan_fail', 1, 60 );
			return false;
		}
		set_transient( 'tsla_plan_checked', 1, 300 );
		TSLA_Connection::note_api_ok();
		if ( $plan !== (string) get_option( 'tsla_plan' ) ) {
			self::apply_plan( $plan, $plan_status );
		}
		return true;
	}

	/**
	 * Store a new hosted-service plan.
	 *
	 * Guideline 5: the plan only describes the optional external hosted service
	 * (brokenlinkguard.com). It never changes the locally configured WP-Cron
	 * scan frequency (tsla_scan_cadence), which the site owner controls.
	 *
	 * @param string $new    One of free|starter|pro|agency.
	 * @param string $status plan_status from the entitlements answer ('' if absent). Unused.
	 */
	public static function apply_plan( string $new, string $status = '' ): void {
		if ( ! in_array( $new, self::ALL_PLANS, true ) ) {
			return;
		}
		update_option( 'tsla_plan', $new );
	}

	public static function render_panel(): void {
		$plan = sanitize_key( (string) get_option( 'tsla_plan', '' ) );
		if ( '' === $plan ) {
			$plan = 'free';
		}
		$connected   = self::is_connected();
		$plan_labels = array(
			'free'    => __( 'Free', 'tessara-site-link-audit' ),
			'starter' => __( 'Starter', 'tessara-site-link-audit' ),
			'pro'     => __( 'Pro', 'tessara-site-link-audit' ),
			'agency'  => __( 'Agency', 'tessara-site-link-audit' ),
		);
		$plan_label  = isset( $plan_labels[ $plan ] ) ? $plan_labels[ $plan ] : $plan;
		$buttons     = array(
			'starter' => __( 'Upgrade to Starter', 'tessara-site-link-audit' ),
			'pro'     => __( 'Upgrade to Pro', 'tessara-site-link-audit' ),
			'agency'  => __( 'Upgrade to Agency', 'tessara-site-link-audit' ),
		);
		echo '<div id="tsla-billing" class="tsla-billing-panel">';
		echo '<p class="tsla-billing-plan">'
			. esc_html__( 'Current plan:', 'tessara-site-link-audit' )
			. ' <strong>' . esc_html( $plan_label ) . '</strong></p>';
		if ( ! $connected ) {
			echo '<p class="tsla-billing-connect-hint">'
				. esc_html__( 'Connect your site first (Settings tab) to upgrade.', 'tessara-site-link-audit' )
				. '</p>';
		}
		echo '<div class="tsla-billing-buttons">';
		foreach ( $buttons as $plan_id => $text ) {
			$is_current = ( $plan_id === $plan );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tsla-billing-form">';
			wp_nonce_field( 'tsla_upgrade' );
			echo '<input type="hidden" name="action" value="tsla_upgrade" />';
			echo '<input type="hidden" name="plan" value="' . esc_attr( $plan_id ) . '" />';
			echo '<button type="submit" class="button button-primary tsla-billing-btn"' . disabled( $is_current, true, false ) . '>'
				. esc_html( $text ) . '</button>';
			echo '</form>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tsla-billing-form">';
		wp_nonce_field( 'tsla_manage_billing' );
		echo '<input type="hidden" name="action" value="tsla_manage_billing" />';
		echo '<button type="submit" class="button tsla-billing-btn">'
			. esc_html__( 'Manage billing', 'tessara-site-link-audit' ) . '</button>';
		echo '</form>';
		echo '</div>';
		echo '</div>';
	}
}
