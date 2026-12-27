<?php
/**
 * TSLA_Inline_Edit - handles inline URL edit from the Broken Links screen.
 * No nopriv, no ajax, no cron, no bulk actions, no switch_to_blog.
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */
defined( 'ABSPATH' ) || exit;

class TSLA_Inline_Edit {

    public static function init(): void {
        add_action( 'admin_post_tsla_inline_edit', array( __CLASS__, 'handle_edit' ) );
        add_action( 'admin_post_tsla_inline_edit_undo', array( __CLASS__, 'handle_undo' ) ); // IE1-INIT-UNDO
        add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) ); // IE1-NOTICE-HOOK
    }

    /**
     * Handle the inline edit form submission.
     */
    public static function handle_edit(): void {
        $post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) );
        check_admin_referer( 'tsla_inline_edit_' . $post_id );
        if ( ! current_user_can( 'edit_post', $post_id ) ) { // IE1-CAP-EDIT
            wp_die( esc_html__( 'You do not have permission to edit this post.', 'tessara-site-link-audit' ), '', array( 'response' => 403 ) );
        }

        // The existing URL is matched byte-for-byte against the href in the post, so it is kept
        // exactly as submitted after wp_unslash(). sanitize_text_field() would delete every
        // percent-encoded sequence (for example %20), so an encoded link would no longer match.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- exact-match input; sanitizing it would corrupt the URL.
        $url_raw = isset( $_POST['url'] ) && is_string( $_POST['url'] ) ? wp_unslash( $_POST['url'] ) : '';
        // The replacement URL keeps its percent-encoding: TSLA_Content_Writer::validate_url() rejects
        // whitespace, control characters and scheme-less or non-http(s) values exactly as before, then
        // applies esc_url_raw(). sanitize_text_field() would delete percent-encoded sequences.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by TSLA_Content_Writer::validate_url(), which applies esc_url_raw().
        $new_url_raw = isset( $_POST['new_url'] ) && is_string( $_POST['new_url'] ) ? trim( wp_unslash( $_POST['new_url'] ) ) : '';
        $new_url_raw = TSLA_Content_Writer::validate_url( $new_url_raw );
        $hash_raw = isset( $_POST['hash'] ) && is_string( $_POST['hash'] ) ? sanitize_text_field( wp_unslash( $_POST['hash'] ) ) : '';

        if ( strlen( $url_raw ) < 1 || strlen( $url_raw ) > 2048 ) {
            $status_args = array( 'tsla_ie_status' => rawurlencode( 'invalid_url' ), 'tsla_ie_post' => $post_id, '_tsla_ie_nonce' => wp_create_nonce( 'tsla_ie_notice' ) );
            $redirect = add_query_arg(
                $status_args,
                admin_url( 'admin.php?page=tessara-site-link-audit' )
            );
            $referer = wp_get_referer();
            $target = $referer ? remove_query_arg( array( 'tsla_ie_status', 'tsla_ie_post', 'tsla_ie_rev', 'tsla_ie_hash', '_tsla_ie_nonce' ), $referer ) : $redirect;
            wp_safe_redirect( add_query_arg( $status_args, $target ), 302 );
            exit;
        }

        if ( ! preg_match( '/^[0-9a-f]{64}$/', $hash_raw ) ) {
            $status_args = array( 'tsla_ie_status' => rawurlencode( 'invalid_url' ), 'tsla_ie_post' => $post_id, '_tsla_ie_nonce' => wp_create_nonce( 'tsla_ie_notice' ) );
            $redirect = add_query_arg(
                $status_args,
                admin_url( 'admin.php?page=tessara-site-link-audit' )
            );
            $referer = wp_get_referer();
            $target = $referer ? remove_query_arg( array( 'tsla_ie_status', 'tsla_ie_post', 'tsla_ie_rev', 'tsla_ie_hash', '_tsla_ie_nonce' ), $referer ) : $redirect;
            wp_safe_redirect( add_query_arg( $status_args, $target ), 302 );
            exit;
        }

        $result = TSLA_Content_Writer::apply( $post_id, 'edit', $url_raw, $hash_raw, $new_url_raw );
        $status = $result['status'] ?? 'stale';
        $rev_id = isset( $result['revision_id'] ) ? (int) $result['revision_id'] : 0;
        $new_hash = $result['new_hash'] ?? '';

        $status_args = array( 'tsla_ie_status' => rawurlencode( $status ), 'tsla_ie_post' => $post_id, 'tsla_ie_rev' => $rev_id, 'tsla_ie_hash' => rawurlencode( $new_hash ), '_tsla_ie_nonce' => wp_create_nonce( 'tsla_ie_notice' ) );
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
        $target = $referer ? remove_query_arg( array( 'tsla_ie_status', 'tsla_ie_post', 'tsla_ie_rev', 'tsla_ie_hash', '_tsla_ie_nonce' ), $referer ) : $redirect;
        wp_safe_redirect( add_query_arg( $status_args, $target ), 302 ); // IE1-REDIRECT-STATUS-EDIT
        exit;
    }

    /**
     * Handle the undo form submission.
     */
    public static function handle_undo(): void {
        $post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) );
        check_admin_referer( 'tsla_inline_edit_undo_' . $post_id );
        if ( ! current_user_can( 'edit_post', $post_id ) ) { // IE1-CAP-UNDO
            wp_die( esc_html__( 'You do not have permission to edit this post.', 'tessara-site-link-audit' ), '', array( 'response' => 403 ) );
        }

        $rev_id = absint( wp_unslash( $_POST['revision_id'] ?? 0 ) );
        $hash_raw = isset( $_POST['hash'] ) && is_string( $_POST['hash'] ) ? sanitize_text_field( wp_unslash( $_POST['hash'] ) ) : '';

        if ( ! preg_match( '/^[0-9a-f]{64}$/', $hash_raw ) ) {
            $status_args = array( 'tsla_ie_status' => rawurlencode( 'invalid_url' ), 'tsla_ie_post' => $post_id, '_tsla_ie_nonce' => wp_create_nonce( 'tsla_ie_notice' ) );
            $redirect = add_query_arg(
                $status_args,
                admin_url( 'admin.php?page=tessara-site-link-audit' )
            );
            $referer = wp_get_referer();
            $target = $referer ? remove_query_arg( array( 'tsla_ie_status', 'tsla_ie_post', 'tsla_ie_rev', 'tsla_ie_hash', '_tsla_ie_nonce' ), $referer ) : $redirect;
            wp_safe_redirect( add_query_arg( $status_args, $target ), 302 );
            exit;
        }

        $result = TSLA_Content_Writer::undo( $post_id, $rev_id, $hash_raw );
        $status = ( 'ok' === ( $result['status'] ?? '' ) ) ? 'undo_ok' : ( $result['status'] ?? 'stale' ); // IE1-UNDO-RESTORED

        $status_args = array( 'tsla_ie_status' => rawurlencode( $status ), 'tsla_ie_post' => $post_id, '_tsla_ie_nonce' => wp_create_nonce( 'tsla_ie_notice' ) );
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
        $target = $referer ? remove_query_arg( array( 'tsla_ie_status', 'tsla_ie_post', 'tsla_ie_rev', 'tsla_ie_hash', '_tsla_ie_nonce' ), $referer ) : $redirect;
        wp_safe_redirect( add_query_arg( $status_args, $target ), 302 ); // IE1-REDIRECT-STATUS-UNDO
        exit;
    }

    /**
     * Return a small inline-edit form for a row in the broken links table.
     *
     * @param int    $post_id Post ID.
     * @param string $url     Broken link URL.
     * @return string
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
            <input type="hidden" name="action" value="tsla_inline_edit" />
            <?php wp_nonce_field( 'tsla_inline_edit_' . $post_id ); ?>
            <input type="hidden" name="post_id" value="<?php echo esc_attr( (string) $post_id ); ?>" />
            <input type="hidden" name="url" value="<?php echo esc_attr( $url ); ?>" />
            <input type="hidden" name="hash" value="<?php echo esc_attr( $hash ); ?>" />
            <input type="text" name="new_url" value="<?php echo esc_attr( $url ); ?>" class="tsla-new-url" />
            <button type="submit" class="button button-small"><?php esc_html_e( 'Save URL', 'tessara-site-link-audit' ); ?></button>
        </form>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Render an admin notice based on a redirect status parameter.
     */
    public static function render_notice(): void {
        if ( ! isset( $_GET['tsla_ie_status'], $_GET['_tsla_ie_nonce'] ) ) {
            return;
        }
        if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_tsla_ie_nonce'] ) ), 'tsla_ie_notice' ) ) {
            return;
        }
        $allowed_statuses = array(
            'ok', 'stale', 'busy', 'forbidden', 'unsupported', 'filtered',
            'not_found', 'revision_failed', 'no_change', 'invalid_url', 'undo_ok',
        );
        $status_raw = isset( $_GET['tsla_ie_status'] ) && is_string( $_GET['tsla_ie_status'] ) ? sanitize_text_field( wp_unslash( $_GET['tsla_ie_status'] ) ) : '';
        $status = sanitize_key( $status_raw );
        if ( ! in_array( $status, $allowed_statuses, true ) ) {
            return;
        }

        $post_id = absint( wp_unslash( $_GET['tsla_ie_post'] ?? 0 ) );
        if ( $post_id <= 0 ) { // IE1-NOTICE-POSTID
            return;
        }
        $post = get_post( $post_id );
        if ( ! ( $post instanceof WP_Post ) ) { // IE1-NOTICE-WPPOST
            return;
        }
        if ( ! current_user_can( 'edit_post', $post_id ) ) { // IE1-NOTICE-CAP
            return;
        }
        $rev_id = absint( wp_unslash( $_GET['tsla_ie_rev'] ?? 0 ) );
        $hash = '';
        if ( isset( $_GET['tsla_ie_hash'] ) && is_string( $_GET['tsla_ie_hash'] ) ) {
            $raw = sanitize_text_field( wp_unslash( $_GET['tsla_ie_hash'] ) );
            if ( preg_match( '/^[0-9a-f]{64}$/', $raw ) ) {
                $hash = $raw;
            }
        }

        $notice_class = in_array( $status, array( 'ok', 'undo_ok' ), true ) ? 'notice-success' : 'notice-warning'; // IE1-F2-SUCCESS

        if ( 'ok' === $status ) {
            $message = __( 'The link URL was updated. It will be rechecked by the next scan.', 'tessara-site-link-audit' );
            echo '<div class="notice ' . esc_attr( $notice_class ) . ' is-dismissible"><p>' . esc_html( $message );
            if ( $post_id > 0 && $hash && preg_match( '/^[0-9a-f]{64}$/', $hash ) ) {
                echo ' ';
                ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
                    <input type="hidden" name="action" value="tsla_inline_edit_undo" />
                    <?php wp_nonce_field( 'tsla_inline_edit_undo_' . $post_id ); ?>
                    <input type="hidden" name="post_id" value="<?php echo esc_attr( (string) $post_id ); ?>" />
                    <input type="hidden" name="revision_id" value="<?php echo esc_attr( (string) $rev_id ); ?>" />
                    <input type="hidden" name="hash" value="<?php echo esc_attr( $hash ); ?>" />
                    <button type="submit" class="button button-small"><?php esc_html_e( 'Undo', 'tessara-site-link-audit' ); ?></button>
                </form>
                <?php
            }
            echo '</p></div>';
        } elseif ( 'undo_ok' === $status ) {
            echo '<div class="notice ' . esc_attr( $notice_class ) . ' is-dismissible"><p>' . esc_html__( 'The URL change was undone.', 'tessara-site-link-audit' ) . '</p></div>';
        } else {
            echo '<div class="notice ' . esc_attr( $notice_class ) . ' is-dismissible"><p>' . esc_html( $status ) . '</p></div>';
        }
    }
}
