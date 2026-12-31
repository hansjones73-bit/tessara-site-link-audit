<?php
/**
 * TSLA_Review_Prompt - one-time WordPress.org review card on the plugin page.
 *
 * All state is kept in this site's own options. Nothing here makes a network request
 * or sends an event. On Multisite every site has its own state.
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( 'ABSPATH' ) || exit;

final class TSLA_Review_Prompt {

	private const ACTION        = 'tsla_review_prompt';
	private const REVIEW_URL    = 'https://wordpress.org/support/plugin/tessara-site-link-audit/reviews/#new-post';
	private const MIN_AGE       = 3 * DAY_IN_SECONDS;
	private const OPT_INSTALLED = 'tsla_installed_at';
	private const OPT_VIEWED    = 'tsla_review_results_viewed';
	private const OPT_SHOWN     = 'tsla_review_shown';
	private const OPT_CLICKED   = 'tsla_review_clicked';
	private const OPT_DISMISSED = 'tsla_review_dismissed';
	private const OPT_INTERNAL  = 'tsla_review_internal_account';

	/** True when this request already printed a notice that leaves no trace in the URL. */
	private static bool $suppressed = false;

	public static function init(): void {
		self::record_install_time();
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'handle_choice' ) );
	}

	/** Set on activation, or on the first load after an upgrade. Never moved afterwards. */
	public static function record_install_time(): void {
		if ( false === get_option( self::OPT_INSTALLED ) ) {
			add_option( self::OPT_INSTALLED, time() );
		}
	}

	/** Remember only whether the connected account is a Tessara one, not the address itself. */
	public static function note_connected_email( string $email ): void {
		update_option( self::OPT_INTERNAL, self::is_internal_email( $email ) ? '1' : '0', false );
	}

	public static function suppress_for_request(): void {
		self::$suppressed = true;
	}

	/** Call after the results were rendered. Counts only when a full scan has finished. */
	public static function note_results_viewed(): void {
		if ( '1' !== (string) get_option( self::OPT_VIEWED, '' ) && self::is_scan_finished() ) {
			update_option( self::OPT_VIEWED, '1', false );
		}
	}

	/** Call before the page prints anything, so notices of this request are still detectable. */
	public static function should_show(): bool {
		return current_user_can( 'manage_options' )
			&& ! self::is_closed()
			&& '1' === (string) get_option( self::OPT_VIEWED, '' )
			&& time() - (int) get_option( self::OPT_INSTALLED, time() ) >= self::MIN_AGE
			&& ! self::is_test_install()
			&& ! self::has_notice_or_error()
			&& self::is_scan_finished();
	}

	public static function render(): void {
		update_option( self::OPT_SHOWN, '1', false );
		?>
		<div id="tsla-review-prompt" class="tsla-card tsla-review-prompt" data-nonce="<?php echo esc_attr( wp_create_nonce( self::ACTION ) ); ?>">
			<p><?php esc_html_e( 'If Tessara Site Link Audit has been useful, a short review on WordPress.org helps other site owners decide if it fits their site.', 'tessara-site-link-audit' ); ?></p>
			<a class="button button-primary" data-tsla-review="clicked" href="<?php echo esc_url( self::REVIEW_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Write a review', 'tessara-site-link-audit' ); ?></a>
			<button type="button" class="button" data-tsla-review="dismissed"><?php esc_html_e( 'No thanks', 'tessara-site-link-audit' ); ?></button>
		</div>
		<?php
	}

	/** Admin-ajax: store which button closed the card. */
	public static function handle_choice(): void {
		check_ajax_referer( self::ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		$options = array(
			'clicked'   => self::OPT_CLICKED,
			'dismissed' => self::OPT_DISMISSED,
		);
		$choice  = isset( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';
		if ( ! isset( $options[ $choice ] ) ) {
			wp_send_json_error( null, 400 );
		}
		update_option( $options[ $choice ], '1', false );
		wp_send_json_success();
	}

	private static function is_closed(): bool {
		foreach ( array( self::OPT_SHOWN, self::OPT_CLICKED, self::OPT_DISMISSED ) as $option ) {
			if ( '1' === (string) get_option( $option, '' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function is_internal_email( string $email ): bool {
		$email = strtolower( trim( $email ) );
		return str_ends_with( $email, '@tessarallc.com' ) || str_ends_with( $email, '@tessara.trade' );
	}

	private static function is_test_install(): bool {
		if ( defined( 'TSLA_DISABLE_REVIEW_PROMPT' ) && true === TSLA_DISABLE_REVIEW_PROMPT ) {
			return true;
		}
		if ( defined( 'TSLA_ALLOW_INSECURE_LOCALHOST' ) && TSLA_ALLOW_INSECURE_LOCALHOST ) {
			return true;
		}
		// Sites connected before 1.2.8 have no internal-account flag, so the alert address is checked as well.
		return '1' === (string) get_option( self::OPT_INTERNAL, '' )
			|| self::is_internal_email( (string) get_option( 'admin_email', '' ) )
			|| self::is_internal_email( (string) get_option( 'tsla_alert_email', '' ) );
	}

	private static function has_notice_or_error(): bool {
		// Every action in this plugin reports its result through an extra query argument.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( self::$suppressed || array_diff( array_keys( $_GET ), array( 'page', 'tab' ) ) ) {
			return true;
		}
		return TSLA_Connection::is_invalid()
			|| false !== get_transient( 'tsla_quota_notice' )
			|| false !== get_transient( 'tsla_rotate_error' );
	}

	/** Connected, results were pulled, and no link is still waiting for its check. */
	private static function is_scan_finished(): bool {
		if ( ! get_option( 'tsla_site_key', '' ) || ! get_option( 'tsla_hmac_secret', '' ) || (int) get_option( 'tsla_last_pull', 0 ) <= 0 ) {
			return false;
		}
		global $wpdb;
		$counts = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS total, SUM(status IN (%s, %s)) AS waiting FROM %i',
				'pending',
				'submitted',
				$wpdb->prefix . 'tsla_links'
			)
		);
		return null !== $counts && (int) $counts->total > 0 && 0 === (int) $counts->waiting;
	}
}
