<?php
/**
 * Local connection state: the stale-key (401) flag and the Disconnect button.
 *
 * Single purpose. This class makes NO network request and reads or writes NO server data:
 * it only edits this WordPress site's own options. Disconnect removes the key and secret
 * stored on this site and nothing else; the customer's plan on our servers is never
 * changed from here.
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( 'ABSPATH' ) || exit;

final class TSLA_Connection {

	/** Set only by mark_invalid(), after the scanner API answered 401 to a Scan Now. */
	const OPT_INVALID = 'tsla_conn_invalid';

	/** Approved customer copy (Helios 2026-12-16 2:09 AM ET). */
	const MSG_UNAUTHORIZED       = "This site's connection key is no longer valid. Email support@brokenlinkguard.com and we'll reconnect it without touching your plan.";
	const MSG_ALREADY_REGISTERED = "This site is already registered with Tessara Site Link Audit. Email support@brokenlinkguard.com and we'll confirm you own the site, then reconnect it without touching your plan.";
	const MSG_DISCONNECTED       = 'Disconnected. Connect your site again to resume scanning.';

	/** Options removed by Disconnect (this site only). */
	const LOCAL_OPTIONS = array( 'tsla_site_key', 'tsla_hmac_secret', 'tsla_site_id', 'tsla_plan', 'tsla_last_pull', 'tsla_last_pull_id', 'tsla_conn_invalid' );

	/** Transients removed by Disconnect (this site only). */
	const LOCAL_TRANSIENTS = array( 'tsla_plan_checked', 'tsla_plan_fail' );

	public static function init(): void {
		add_action( 'admin_post_tsla_disconnect', array( __CLASS__, 'handle_disconnect' ) );
	}

	public static function is_invalid(): bool {
		return '1' === (string) get_option( self::OPT_INVALID, '' );
	}

	/** The only writer of the flag. Autoload off. */
	public static function mark_invalid(): void {
		update_option( self::OPT_INVALID, '1', false );
	}

	public static function clear_invalid(): void {
		delete_option( self::OPT_INVALID );
	}

	/** A 2xx answer from the API (scan submit or plan refresh) proves the key works, so a stale flag is dropped. */
	public static function note_api_ok(): void {
		if ( self::is_invalid() ) {
			self::clear_invalid();
		}
	}

	/** The Disconnect button: shown only while the flag is set, and only to administrators. */
	public static function render_disconnect_form(): void {
		if ( ! self::is_invalid() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tsla-disconnect-form">
			<?php wp_nonce_field( 'tsla_disconnect' ); ?>
			<input type="hidden" name="action" value="tsla_disconnect" />
			<?php submit_button( __( 'Disconnect', 'tessara-site-link-audit' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/** admin-post tsla_disconnect: nonce, then capability, then the flag, then the local delete. */
	public static function handle_disconnect(): void {
		check_admin_referer( 'tsla_disconnect' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'tessara-site-link-audit' ), '', 403 );
		}
		$page = add_query_arg(
			array(
				'page'        => TSLA_Admin::PAGE_SLUG,
				'_tsla_nonce' => wp_create_nonce( 'tsla_notice' ),
			),
			admin_url( 'admin.php' )
		);
		if ( ! self::is_invalid() ) {
			// A stale tab or a forged request cannot disconnect a connection the plugin has not seen fail.
			wp_safe_redirect( $page );
			exit;
		}
		foreach ( self::LOCAL_OPTIONS as $opt ) {
			delete_option( $opt );
		}
		foreach ( self::LOCAL_TRANSIENTS as $transient ) {
			delete_transient( $transient );
		}
		wp_safe_redirect( add_query_arg( 'tsla_notice', 'disconnected', $page ) );
		exit;
	}
}
