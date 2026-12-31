<?php
/**
 * TSLA_Unlink - Admin-post handlers for the Tessara Site Link Audit Unlink feature.
 * Registers only admin_post hooks (never ajax, cron, bulk, multisite, or logging).
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */
defined( 'ABSPATH' ) || exit;

class TSLA_Unlink {

	private const ARGS = array( 'tsla_ul_status', 'tsla_ul_post', 'tsla_ul_rev', 'tsla_ul_hash', 'tsla_ul_backup', '_tsla_ul_nonce', 'tsla_ie_status', 'tsla_ie_post', 'tsla_ie_rev', 'tsla_ie_hash', 'tsla_ie_backup', '_tsla_ie_nonce' );

	public static function init(): void {
		add_action( 'admin_post_tsla_unlink_link', array( __CLASS__, 'handle_unlink' ) );
		add_action( 'admin_post_tsla_unlink_undo', array( __CLASS__, 'handle_undo' ) ); // UL1-INIT-UNDO
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) ); // UL1-NOTICE-HOOK
	}

	/**
	 * Redirect back with a status.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $status  Status code.
	 * @param string $backup  Backup ID.
	 */
	private static function finish( int $post_id, string $status, string $backup = '' ): void {
		$status_args = array(
			'tsla_ul_status' => rawurlencode( $status ),
			'tsla_ul_post'   => $post_id,
			'_tsla_ul_nonce' => wp_create_nonce( 'tsla_ul_notice' ),
		);
		if ( '' !== $backup ) {
			$status_args['tsla_ul_backup'] = rawurlencode( $backup );
		}
		$redirect = add_query_arg(
			array(
				'page' => TSLA_Admin::PAGE_SLUG,
				'tab'  => 'links',
			),
			admin_url( 'admin.php' )
		);
		$referer = wp_get_referer();
		$target  = $referer ? remove_query_arg( self::ARGS, $referer ) : $redirect;
		wp_safe_redirect( add_query_arg( $status_args, $target ), 302 ); // UL1-REDIRECT-STATUS-UNLINK
		exit;
	}

	/**
	 * Handle the Unlink form submission.
	 */
	public static function handle_unlink(): void {
		$post_id = TSLA_Content_Writer::guard_request(); // UL1-CAP-UNLINK
		// The earlier action-wide nonce stays valid for existing integrations.
		TSLA_Content_Writer::verify_request_nonce( array( 'tsla_unlink_link_' . $post_id, 'tsla_unlink_link' ) );
		TSLA_Content_Writer::require_post( $post_id );
		// The existing URL is matched byte-for-byte against the href in the post, so it is kept
		// exactly as submitted after wp_unslash(). sanitize_text_field() would delete every
		// percent-encoded sequence (for example %20), so an encoded link would no longer match.
		$url_raw = TSLA_Content_Writer::post_field( 'url' );
		if ( null === $url_raw || strlen( $url_raw ) < 1 || strlen( $url_raw ) > 2048 ) {
			wp_die( esc_html__( 'Invalid URL.', 'tessara-site-link-audit' ), '', array( 'response' => 400 ) );
		}
		$hash_raw = TSLA_Content_Writer::post_field( 'content_hash' );
		$el_hash  = TSLA_Content_Writer::post_field( 'elementor_hash' );
		if ( null === $hash_raw || null === $el_hash || ! preg_match( '/^[0-9a-f]{64}$/', $hash_raw ) || ( '' !== $el_hash && ! preg_match( '/^[0-9a-f]{64}$/', $el_hash ) ) ) {
			wp_die( esc_html__( 'Invalid hash.', 'tessara-site-link-audit' ), '', array( 'response' => 400 ) );
		}
		$result = TSLA_Content_Writer::apply( $post_id, 'unlink', $url_raw, $hash_raw, '', $el_hash );
		self::finish( $post_id, $result['status'] ?? 'stale', $result['backup_id'] ?? '' );
	}

	/**
	 * Handle the Undo form submission.
	 */
	public static function handle_undo(): void {
		$post_id = TSLA_Content_Writer::guard_request(); // UL1-CAP-UNDO
		$backup  = TSLA_Content_Writer::post_field( 'backup_id' );
		$backup  = ( null !== $backup && preg_match( '/^[0-9a-f]{24}$/', $backup ) ) ? $backup : '';
		$actions = '' !== $backup ? array( 'tsla_unlink_undo_' . $post_id . '_' . $backup ) : array( 'tsla_unlink_undo' );
		TSLA_Content_Writer::verify_request_nonce( $actions );
		TSLA_Content_Writer::require_post( $post_id );
		if ( '' !== $backup ) {
			$result = TSLA_Content_Writer::undo_backup( $post_id, $backup );
		} else {
			$rev      = TSLA_Content_Writer::post_field( 'revision_id' );
			$hash_raw = TSLA_Content_Writer::post_field( 'content_hash' );
			if ( null === $rev || null === $hash_raw || ( '' !== $rev && ! ctype_digit( $rev ) ) || ! preg_match( '/^[0-9a-f]{64}$/', $hash_raw ) ) {
				wp_die( esc_html__( 'Invalid hash.', 'tessara-site-link-audit' ), '', array( 'response' => 400 ) );
			}
			$result = TSLA_Content_Writer::undo( $post_id, (int) $rev, $hash_raw );
		}
		$status = ( 'ok' === ( $result['status'] ?? '' ) ) ? 'restored' : ( $result['status'] ?? 'stale' ); // UL1-UNDO-RESTORED
		self::finish( $post_id, $status );
	}

	/**
	 * Render an admin notice for the unlink result (validate before printing).
	 */
	public static function render_notice(): void {
		if ( ! isset( $_GET['tsla_ul_status'], $_GET['_tsla_ul_nonce'] ) || ! is_string( $_GET['tsla_ul_status'] ) || ! is_string( $_GET['_tsla_ul_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_tsla_ul_nonce'] ) ), 'tsla_ul_notice' ) ) {
			return;
		}
		$status = sanitize_key( wp_unslash( $_GET['tsla_ul_status'] ) );
		if ( '' === $status ) {
			return;
		}
		$post_id = isset( $_GET['tsla_ul_post'] ) && is_string( $_GET['tsla_ul_post'] ) ? absint( wp_unslash( $_GET['tsla_ul_post'] ) ) : 0;
		if ( $post_id <= 0 ) { // UL1-NOTICE-POSTID
			return;
		}
		$post = get_post( $post_id );
		if ( ! ( $post instanceof WP_Post ) ) { // UL1-NOTICE-WPPOST
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) { // UL1-NOTICE-CAP
			return;
		}
		$backup       = isset( $_GET['tsla_ul_backup'] ) && is_string( $_GET['tsla_ul_backup'] ) ? sanitize_key( wp_unslash( $_GET['tsla_ul_backup'] ) ) : '';
		$notice_class = in_array( $status, array( 'ok', 'restored' ), true ) ? 'notice-success' : 'notice-warning'; // UL1-F2-SUCCESS
		switch ( $status ) {
			case 'ok':
				$msg = __( 'The broken link was removed and the anchor text was kept. You can undo this below.', 'tessara-site-link-audit' );
				break;
			case 'restored':
				$msg = __( 'Link restored.', 'tessara-site-link-audit' ); // UL1-RESTORED-COPY
				break;
			default:
				$msg = TSLA_Content_Writer::message( $status );
				break;
		}
		$undo_form = '';
		if ( in_array( $status, array( 'ok', 'partial_failure' ), true ) && '' !== $backup ) {
			$record = TSLA_Content_Writer::get_backup( $post_id );
			if ( null !== $record && hash_equals( $record['id'], $backup ) ) {
				$undo_form = self::undo_form( $post_id, $backup );
			}
		}
		printf(
			'<div class="notice %s is-dismissible tsla-link-notice"><p>%s</p>%s</div>',
			esc_attr( $notice_class ),
			esc_html( $msg ),
			wp_kses( $undo_form, TSLA_Inline_Edit::allowed_markup() )
		);
	}

	/**
	 * Build the Undo form HTML.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $backup  Backup ID.
	 * @return string
	 */
	public static function undo_form( int $post_id, string $backup ): string {
		ob_start();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tsla-undo-form">
			<?php wp_nonce_field( 'tsla_unlink_undo_' . $post_id . '_' . $backup ); ?>
			<input type="hidden" name="action" value="tsla_unlink_undo" />
			<input type="hidden" name="post_id" value="<?php echo esc_attr( (string) $post_id ); ?>" />
			<input type="hidden" name="backup_id" value="<?php echo esc_attr( $backup ); ?>" />
			<button type="submit" class="button button-small"><?php esc_html_e( 'Undo', 'tessara-site-link-audit' ); ?></button>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Build the Unlink row-action form for one broken-link row.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $url     Broken link URL.
	 * @return string HTML or empty string when the user cannot edit the post.
	 */
	public static function row_form( int $post_id, string $url ): string {
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return '';
		}
		$post = get_post( $post_id );
		if ( ! $post ) {
			return '';
		}
		if ( 'ok' !== TSLA_Content_Writer::availability( $post_id, $url, 'edit' ) ) {
			return '';
		}
		if ( 'ok' !== TSLA_Content_Writer::availability( $post_id, $url, 'unlink' ) ) {
			return '<p class="tsla-row-note">' . esc_html__( 'This block link can be replaced here but not removed.', 'tessara-site-link-audit' ) . '</p>';
		}
		$hash    = hash( 'sha256', $post->post_content );
		$el_hash = TSLA_Content_Writer::elementor_hash( $post_id );
		ob_start();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tsla-remove-form">
			<?php wp_nonce_field( 'tsla_unlink_link_' . $post_id ); ?>
			<input type="hidden" name="action" value="tsla_unlink_link" />
			<input type="hidden" name="post_id" value="<?php echo esc_attr( (string) $post_id ); ?>" />
			<input type="hidden" name="url" value="<?php echo esc_attr( $url ); ?>" />
			<input type="hidden" name="content_hash" value="<?php echo esc_attr( $hash ); ?>" />
			<input type="hidden" name="elementor_hash" value="<?php echo esc_attr( $el_hash ); ?>" />
			<button type="submit" class="button button-small"><?php esc_html_e( 'Remove link', 'tessara-site-link-audit' ); ?></button>
		</form>
		<?php
		return (string) ob_get_clean();
	}
}
