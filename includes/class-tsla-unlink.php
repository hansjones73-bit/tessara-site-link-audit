<?php
/**
 * TSLA_Unlink - Admin-post handlers for the Tessara Site Link Audit Unlink feature.
 * Registers only admin_post hooks (never ajax, cron, bulk, multisite, or logging).
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */
defined( 'ABSPATH' ) || exit;

class TSLA_Unlink {

    public static function init(): void {
        add_action( 'admin_post_tsla_unlink_link', array( __CLASS__, 'handle_unlink' ) );
        add_action( 'admin_post_tsla_unlink_undo', array( __CLASS__, 'handle_undo' ) ); // UL1-INIT-UNDO
        add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) ); // UL1-NOTICE-HOOK
    }

    /**
     * Handle the Unlink form submission.
     */
    public static function handle_unlink(): void {
        check_admin_referer( 'tsla_unlink_link' );
        $post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) );
        if ( ! current_user_can( 'edit_post', $post_id ) ) { // UL1-CAP-UNLINK
            wp_die( esc_html__( 'You do not have permission to edit this post.', 'tessara-site-link-audit' ), '', array( 'response' => 403 ) );
        }
        // The existing URL is matched byte-for-byte against the href in the post, so it is kept
        // exactly as submitted after wp_unslash(). sanitize_text_field() would delete every
        // percent-encoded sequence (for example %20), so an encoded link would no longer match.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- exact-match input; sanitizing it would corrupt the URL.
        $url_raw = isset( $_POST['url'] ) && is_string( $_POST['url'] ) ? wp_unslash( $_POST['url'] ) : '';
        if ( strlen( $url_raw ) < 1 || strlen( $url_raw ) > 2048 ) {
            wp_die( esc_html__( 'Invalid URL.', 'tessara-site-link-audit' ) );
        }
        $url = $url_raw;
        $hash_raw = isset( $_POST['content_hash'] ) && is_string( $_POST['content_hash'] ) ? sanitize_text_field( wp_unslash( $_POST['content_hash'] ) ) : '';
        if ( ! preg_match( '/^[0-9a-f]{64}$/', $hash_raw ) ) {
            wp_die( esc_html__( 'Invalid hash.', 'tessara-site-link-audit' ) );
        }
        $result = TSLA_Content_Writer::apply( $post_id, 'unlink', $url, $hash_raw );
        $status = $result['status'] ?? 'stale';
        $rev_id = isset( $result['revision_id'] ) ? (int) $result['revision_id'] : 0;
        $new_hash = $result['new_hash'] ?? '';
        $status_args = array( 'tsla_ul_status' => rawurlencode( $status ), 'tsla_ul_post' => $post_id, 'tsla_ul_rev' => $rev_id, 'tsla_ul_hash' => rawurlencode( $new_hash ), '_tsla_ul_nonce' => wp_create_nonce( 'tsla_ul_notice' ) );
        $redirect = add_query_arg(
            array_merge(
                array(
                    'page' => TSLA_Admin::PAGE_SLUG,
                    'tab'  => 'links',
                ),
                $status_args
            ),
            admin_url( 'admin.php' )
        );
        $referer = wp_get_referer();
        $target = $referer ? remove_query_arg( array( 'tsla_ul_status', 'tsla_ul_post', 'tsla_ul_rev', 'tsla_ul_hash', '_tsla_ul_nonce' ), $referer ) : $redirect;
        wp_safe_redirect( add_query_arg( $status_args, $target ), 302 ); // UL1-REDIRECT-STATUS-UNLINK
        exit;
    }

    /**
     * Handle the Undo form submission.
     */
    public static function handle_undo(): void {
        check_admin_referer( 'tsla_unlink_undo' );
        $post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) );
        if ( ! current_user_can( 'edit_post', $post_id ) ) { // UL1-CAP-UNDO
            wp_die( esc_html__( 'You do not have permission to edit this post.', 'tessara-site-link-audit' ), '', array( 'response' => 403 ) );
        }
        $rev_id = absint( wp_unslash( $_POST['revision_id'] ?? 0 ) );
        $hash_raw = isset( $_POST['content_hash'] ) && is_string( $_POST['content_hash'] ) ? sanitize_text_field( wp_unslash( $_POST['content_hash'] ) ) : '';
        if ( ! preg_match( '/^[0-9a-f]{64}$/', $hash_raw ) ) {
            wp_die( esc_html__( 'Invalid hash.', 'tessara-site-link-audit' ) );
        }
        $result = TSLA_Content_Writer::undo( $post_id, $rev_id, $hash_raw );
        $status = ( 'ok' === ( $result['status'] ?? '' ) ) ? 'restored' : ( $result['status'] ?? 'stale' ); // UL1-UNDO-RESTORED
        $status_args = array( 'tsla_ul_status' => rawurlencode( $status ), 'tsla_ul_post' => $post_id, '_tsla_ul_nonce' => wp_create_nonce( 'tsla_ul_notice' ) );
        $redirect = add_query_arg(
            array_merge(
                array(
                    'page' => TSLA_Admin::PAGE_SLUG,
                    'tab'  => 'links',
                ),
                $status_args
            ),
            admin_url( 'admin.php' )
        );
        $referer = wp_get_referer();
        $target = $referer ? remove_query_arg( array( 'tsla_ul_status', 'tsla_ul_post', 'tsla_ul_rev', 'tsla_ul_hash', '_tsla_ul_nonce' ), $referer ) : $redirect;
        wp_safe_redirect( add_query_arg( $status_args, $target ), 302 ); // UL1-REDIRECT-STATUS-UNDO
        exit;
    }

    /**
     * Render an admin notice for the unlink result (validate before printing).
     */
    public static function render_notice(): void {
        if ( ! isset( $_GET['tsla_ul_status'], $_GET['_tsla_ul_nonce'] ) ) {
            return;
        }
        if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_tsla_ul_nonce'] ) ), 'tsla_ul_notice' ) ) {
            return;
        }
        $allowed_statuses = array( 'ok', 'stale', 'busy', 'forbidden', 'unsupported', 'filtered', 'not_found', 'revision_failed', 'no_change', 'restored' );
        $status_raw = isset( $_GET['tsla_ul_status'] ) && is_string( $_GET['tsla_ul_status'] ) ? sanitize_text_field( wp_unslash( $_GET['tsla_ul_status'] ) ) : '';
        $status = sanitize_key( $status_raw );
        if ( ! in_array( $status, $allowed_statuses, true ) ) {
            return;
        }
        $post_id = absint( wp_unslash( $_GET['tsla_ul_post'] ?? 0 ) );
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
        $rev_id = absint( wp_unslash( $_GET['tsla_ul_rev'] ?? 0 ) );
        $new_hash = '';
        if ( isset( $_GET['tsla_ul_hash'] ) && is_string( $_GET['tsla_ul_hash'] ) ) {
            $raw = sanitize_text_field( wp_unslash( $_GET['tsla_ul_hash'] ) );
            if ( preg_match( '/^[0-9a-f]{64}$/', $raw ) ) {
                $new_hash = $raw;
            }
        }
        $notice_class = in_array( $status, array( 'ok', 'restored' ), true ) ? 'notice-success' : 'notice-warning'; // UL1-F2-SUCCESS
        $keep_revisions = ( 0 !== wp_revisions_to_keep( $post ) );
        switch ( $status ) {
            case 'ok':
                if ( $rev_id > 0 ) {
                    if ( $keep_revisions ) {
                        $msg = esc_html__( 'The broken link was removed and the anchor text was kept. You can undo this below or restore from the post Revisions screen.', 'tessara-site-link-audit' );
                    } else {
                        $msg = esc_html__( 'The broken link was removed and the anchor text was kept. This Undo is the only restore option because revisions are off.', 'tessara-site-link-audit' );
                    }
                } else {
                    if ( $keep_revisions ) {
                        $msg = esc_html__( 'The broken link was removed. You can undo this or restore from the post Revisions screen.', 'tessara-site-link-audit' );
                    } else {
                        $msg = esc_html__( 'The broken link was removed. This Undo is the only restore option because revisions are off.', 'tessara-site-link-audit' );
                    }
                }
                break;
            case 'restored':
                $msg = esc_html__( 'Link restored.', 'tessara-site-link-audit' ); // UL1-RESTORED-COPY
                break;
            case 'stale':
                $msg = esc_html__( 'The post content changed since the scan. Please reload and try again.', 'tessara-site-link-audit' );
                break;
            case 'no_change':
                $msg = esc_html__( 'No change: the link was already removed.', 'tessara-site-link-audit' );
                break;
            case 'unsupported':
                $msg = esc_html__( 'This link is inside a block element that cannot be safely unlinked here.', 'tessara-site-link-audit' );
                break;
            case 'filtered':
                $msg = esc_html__( 'The resulting content could not be saved because it was filtered by WordPress. Contact your site administrator.', 'tessara-site-link-audit' );
                break;
            case 'revision_failed':
                $msg = esc_html__( 'Could not save a revision before writing. No changes were made.', 'tessara-site-link-audit' );
                break;
            case 'forbidden':
                $msg = esc_html__( 'You do not have permission to edit this post.', 'tessara-site-link-audit' );
                break;
            case 'busy':
                $msg = esc_html__( 'Another Unlink is in progress. Please try again in a moment.', 'tessara-site-link-audit' );
                break;
            default:
                $msg = esc_html__( 'An unexpected error occurred. No changes were made.', 'tessara-site-link-audit' );
                break;
        }
        $undo_form = '';
        if ( 'ok' === $status && $post_id > 0 && '' !== $new_hash ) {
            $undo_form = self::undo_form( $post_id, $rev_id, $new_hash );
        }
        printf(
            '<div class="notice %s is-dismissible"><p>%s</p>%s</div>',
            esc_attr( $notice_class ),
            esc_html( $msg ),
            wp_kses(
                $undo_form,
                array(
                    'form'   => array( 'method' => array(), 'action' => array(), 'class' => array(), 'style' => array() ),
                    'input'  => array( 'type' => array(), 'name' => array(), 'value' => array(), 'id' => array() ),
                    'button' => array( 'type' => array(), 'class' => array(), 'name' => array() ),
                    'p'      => array(),
                )
            )
        );
    }

    /**
     * Build the Undo form HTML.
     *
     * @param int    $post_id     Post ID.
     * @param int    $revision_id Revision ID or 0.
     * @param string $current_hash sha256 of post_content after the unlink.
     * @return string
     */
    private static function undo_form( int $post_id, int $revision_id, string $current_hash ): string {
        ob_start();
        ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <?php wp_nonce_field( 'tsla_unlink_undo' ); ?>
            <input type="hidden" name="action" value="tsla_unlink_undo" />
            <input type="hidden" name="post_id" value="<?php echo esc_attr( (string) $post_id ); ?>" />
            <input type="hidden" name="revision_id" value="<?php echo esc_attr( (string) $revision_id ); ?>" />
            <input type="hidden" name="content_hash" value="<?php echo esc_attr( $current_hash ); ?>" />
            <button type="submit" class="button"><?php esc_html_e( 'Undo Unlink', 'tessara-site-link-audit' ); ?></button>
        </form>
        <?php
        return ob_get_clean();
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
        $hash = hash( 'sha256', $post->post_content );
        ob_start();
        ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <?php wp_nonce_field( 'tsla_unlink_link' ); ?>
            <input type="hidden" name="action" value="tsla_unlink_link" />
            <input type="hidden" name="post_id" value="<?php echo esc_attr( (string) $post_id ); ?>" />
            <input type="hidden" name="url" value="<?php echo esc_attr( $url ); ?>" />
            <input type="hidden" name="content_hash" value="<?php echo esc_attr( $hash ); ?>" />
            <button type="submit" class="button button-small"><?php esc_html_e( 'Unlink', 'tessara-site-link-audit' ); ?></button>
        </form>
        <?php
        return ob_get_clean();
    }
}
