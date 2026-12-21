<?php
/**
 * TSLA_Content_Writer - Revision-safe post-content writer for Tessara Site Link Audit.
 * Shared by TSLA_Unlink (unlink op) and TSLA_Inline_Edit (edit op).
 * No add_action, no add_filter, no SQL, no network, no logging.
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */
defined( 'ABSPATH' ) || exit;

class TSLA_Content_Writer {

    private const LOCK_TTL = 30;

    /**
     * Remove every anchor in $html whose decoded href equals $url exactly.
     * Returns the modified string, or null on PCRE error.
     * Returns 'unsupported' marker string when a matching anchor is a block button/file or the URL
     * appears inside a block comment.
     *
     * @param string $html Post content.
     * @param string $url  Exact URL to match (decoded comparison).
     * @return string|null
     */
    public static function remove_anchor( string $html, string $url ): ?string {
        $unsupported = false;

        if ( preg_match( '/<!--\s*wp:[^>]*' . preg_quote( $url, '/' ) . '/i', $html ) ) {
            $unsupported = true;
        }

        $result = preg_replace_callback(
            '/<a\b([^>]*)>(.*?)<\/a>/is',
            static function ( array $m ) use ( $url, &$unsupported ): string {
                $attrs = $m[1];
                if ( ! preg_match( '/\bhref\s*=\s*(["\'])([^"\']*)\1/i', $attrs, $hm ) &&
                     ! preg_match( '/\bhref\s*=\s*([^\s>]+)/i', $attrs, $hm2 ) ) {
                    return $m[0];
                }
                $raw_href = isset( $hm[2] ) ? $hm[2] : $hm2[1];
                $href = html_entity_decode( $raw_href, ENT_QUOTES, 'UTF-8' );
                if ( $href !== $url ) { // UL1-HREF-MATCH
                    return $m[0];
                }
                if ( preg_match( '/\bclass\s*=\s*["\'][^"\']*(?:wp-block-button__link|wp-block-file)[^"\']*["\']/', $attrs ) ) {
                    $unsupported = true;
                    return $m[0];
                }
                return $m[2]; // UL1-KEEP-TEXT
            },
            $html
        );

        if ( PREG_NO_ERROR !== preg_last_error() ) { // UL1-PCRE
            return null;
        }

        if ( $unsupported ) {
            return 'unsupported';
        }

        return $result;
    }

    /**
     * Validate a URL for inline edit. Returns cleaned URL or empty string on failure.
     *
     * @param string $new_url Candidate URL.
     * @return string
     */
    public static function validate_url( string $new_url ): string {
        if ( strlen( $new_url ) < 1 || strlen( $new_url ) > 2048 ) {
            return '';
        }
        if ( preg_match( '/[\x00-\x1F\x7F\s]/', $new_url ) ) {
            return '';
        }
        $scheme = strtolower( (string) wp_parse_url( $new_url, PHP_URL_SCHEME ) );
        if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) { // IE1-SCHEME
            return '';
        }
        $host = wp_parse_url( $new_url, PHP_URL_HOST );
        if ( empty( $host ) ) {
            return '';
        }
        $clean = esc_url_raw( $new_url ); // IE1-ESCURL
        return $clean;
    }

    /**
     * Replace href values matching $url in $html with $clean.
     * Returns null on PCRE error.
     *
     * @param string $html  Post content.
     * @param string $url   URL to replace.
     * @param string $clean Replacement URL (already validated and esc_url_raw'd).
     * @return string|null
     */
    public static function replace_href( string $html, string $url, string $clean ): ?string {
        $pattern = '/(<a\s(?:[^>]*?\s)?href\s*=\s*)(["\'])(.*?)\2/is'; // IE1-HREF-BOUNDARY
        $result = preg_replace_callback(
            $pattern,
            function ( array $m ) use ( $url, $clean ): string {
                $href = html_entity_decode( $m[3], ENT_QUOTES );
                if ( $href !== $url ) { // IE1-HREF-MATCH
                    return $m[0];
                }
                return $m[1] . $m[2] . esc_attr( $clean ) . $m[2]; // IE1-REPLACE-HREF
            },
            $html
        );
        if ( PREG_NO_ERROR !== preg_last_error() ) { // IE1-PCRE
            return null;
        }
        return $result;
    }

    /**
     * Acquire a per-post write lock. Returns true when acquired.
     *
     * @param int $post_id Post ID.
     * @return bool
     */
    private static function acquire_lock( int $post_id ): bool {
        $locked = add_option( 'tsla_wlock_' . $post_id, time(), '', false ); // WM-LOCK
        if ( ! $locked ) {
            $ts = (int) get_option( 'tsla_wlock_' . $post_id, 0 );
            if ( $ts > 0 && ( time() - $ts ) > self::LOCK_TTL ) {
                delete_option( 'tsla_wlock_' . $post_id );
                $locked = add_option( 'tsla_wlock_' . $post_id, time(), '', false );
            }
        }
        return (bool) $locked;
    }

    /**
     * Release the per-post write lock.
     *
     * @param int $post_id Post ID.
     */
    private static function release_lock( int $post_id ): void {
        delete_option( 'tsla_wlock_' . $post_id );
    }

    /**
     * Return the id of the newest revision when its content equals $content, else 0.
     *
     * @param int    $post_id Post ID.
     * @param string $content Expected content.
     * @return int
     */
    private static function identical_revision_id( int $post_id, string $content ): int {
        $revisions = wp_get_post_revisions(
            $post_id,
            array(
                'posts_per_page' => 1,
                'post_type'      => 'revision',
                'post_parent'    => $post_id,
            )
        );
        if ( empty( $revisions ) ) {
            return 0;
        }
        $rev = reset( $revisions );
        if ( $rev->post_content === $content ) {
            return (int) $rev->ID;
        }
        return 0;
    }

    /**
     * Apply a content change to post $post_id.
     * op='unlink': removes the broken-link anchor; op='edit': replaces the href.
     *
     * @param int    $post_id       Post ID.
     * @param string $op            Operation: 'unlink' or 'edit'.
     * @param string $url           URL to target.
     * @param string $expected_hash sha256 of expected post_content.
     * @param string $new_url       Replacement URL for 'edit' op; empty for 'unlink'.
     * @return array { status: string, revision_id?: int, new_hash?: string }
     */
    public static function apply( int $post_id, string $op, string $url, string $expected_hash, string $new_url = '' ): array {
        if ( $post_id <= 0 ) { // WM-BAD-POST-APPLY
            return array( 'status' => 'not_found' );
        }

        if ( ! current_user_can( 'edit_post', $post_id ) ) { // WM-CAP-WRITER
            return array( 'status' => 'forbidden' );
        }

        $post = get_post( $post_id );
        if ( ! ( $post instanceof WP_Post ) ) { // WM-POST-INSTANCE-APPLY
            return array( 'status' => 'not_found' );
        }

        $type = get_post_type( $post );
        if ( ! in_array( $post->post_status, array( 'publish', 'private' ), true ) ||
             ! post_type_supports( $type, 'editor' ) ) {
            return array( 'status' => 'not_found' );
        }

        if ( ! self::acquire_lock( $post_id ) ) { // WM-LOCK-APPLY
            return array( 'status' => 'busy' );
        }

        try {
            if ( ! hash_equals( $expected_hash, hash( 'sha256', $post->post_content ) ) ) { // WM-STALE
                return array( 'status' => 'stale' );
            }

            $original = $post->post_content;

            if ( 'unlink' === $op ) {
                $updated = self::remove_anchor( $original, $url );

                if ( null === $updated ) {
                    return array( 'status' => 'stale' );
                }

                if ( 'unsupported' === $updated ) {
                    return array( 'status' => 'unsupported' );
                }

                if ( $updated === $original ) {
                    return array( 'status' => 'no_change' );
                }

                if ( '' === $updated || strlen( $updated ) >= strlen( $original ) ) { // UL1-SHORTER
                    return array( 'status' => 'stale' );
                }

                if ( ! current_user_can( 'unfiltered_html' ) && wp_kses_post( $updated ) !== $updated ) {
                    return array( 'status' => 'filtered' );
                }
            } elseif ( 'edit' === $op ) {
                $clean = self::validate_url( $new_url );
                if ( '' === $clean ) {
                    return array( 'status' => 'invalid_url' );
                }

                if ( '' === $clean || $clean === $url ) { // IE1-EMPTY-SAME
                    return array( 'status' => 'invalid_url' );
                }

                $updated = self::replace_href( $original, $url, $clean );

                if ( null === $updated ) {
                    return array( 'status' => 'stale' );
                }

                if ( $updated === $original ) {
                    return array( 'status' => 'no_change' );
                }

                if ( '' === $updated || false === strpos( $updated, esc_attr( $clean ) ) ) { // IE1-EMPTY-UPDATED
                    return array( 'status' => 'stale' );
                }

                if (
                    preg_match( '/<a[^>]+class=["\'][^"\']*(?:wp-block-button__link|wp-block-file)[^"\']*["\'][^>]*>/', $original )
                    || preg_match( '/<!--\s*wp:[^\n]*' . preg_quote( $url, '/' ) . '/', $original )
                ) {
                    return array( 'status' => 'unsupported' );
                }

                if ( ! current_user_can( 'unfiltered_html' ) && wp_kses_post( $updated ) !== $updated ) {
                    return array( 'status' => 'filtered' );
                }
            } else {
                return array( 'status' => 'unsupported' );
            }

            delete_post_meta( $post_id, '_tsla_content_snapshot' );

            $revision_id = 0;

            if ( 0 !== wp_revisions_to_keep( $post ) ) { // WM-REVISIONS-ON
                $revision_id = wp_save_post_revision( $post_id ); // WM-REVISION
                if ( ! $revision_id ) {
                    $revision_id = self::identical_revision_id( $post_id, $original ); // WM-REV-NULL-IDENTICAL
                }
                if ( ! $revision_id || is_wp_error( $revision_id ) ) {
                    return array( 'status' => 'revision_failed' );
                }
            } else {
                $snapshot = array(
                    'content' => $original,
                    'hash'    => hash( 'sha256', $original ),
                );
                update_post_meta( $post_id, '_tsla_content_snapshot', wp_slash( $snapshot ) ); // WM-SNAPSHOT
                $revision_id = 0;
            }

            $result = wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_content' => $updated ) ), true );

            if ( is_wp_error( $result ) ) {
                return array( 'status' => 'revision_failed' );
            }

            return array(
                'status'      => 'ok',
                'revision_id' => is_int( $revision_id ) ? $revision_id : 0,
                'new_hash'    => hash( 'sha256', $updated ),
            );
        } finally {
            self::release_lock( $post_id ); // WM-RELEASE-APPLY
        }
    }

    /**
     * Undo a previous write by restoring content from a revision or snapshot.
     *
     * @param int    $post_id      Post ID.
     * @param int    $revision_id  Revision ID, or 0 to use snapshot meta.
     * @param string $current_hash sha256 of expected current post_content (post-write hash).
     * @return array { status: string }
     */
    public static function undo( int $post_id, int $revision_id, string $current_hash ): array {
        if ( $post_id <= 0 ) { // WM-BAD-POST-UNDO
            return array( 'status' => 'not_found' );
        }

        if ( ! current_user_can( 'edit_post', $post_id ) ) { // WM-UNDO-CAP
            return array( 'status' => 'forbidden' );
        }

        $post = get_post( $post_id );
        if ( ! ( $post instanceof WP_Post ) ) { // WM-POST-INSTANCE-UNDO
            return array( 'status' => 'not_found' );
        }

        if ( ! self::acquire_lock( $post_id ) ) { // WM-LOCK-UNDO
            return array( 'status' => 'busy' );
        }

        try {
            if ( ! hash_equals( $current_hash, hash( 'sha256', $post->post_content ) ) ) { // WM-UNDO-STALE
                return array( 'status' => 'stale' );
            }

            if ( 0 !== $revision_id ) {
                $revision = wp_get_post_revision( $revision_id );
                if ( ! $revision || 'revision' !== $revision->post_type || (int) $revision->post_parent !== $post_id ) {
                    return array( 'status' => 'not_found' );
                }
                $restored = $revision->post_content;
            } else {
                $snapshot = get_post_meta( $post_id, '_tsla_content_snapshot', true );
                if ( ! is_array( $snapshot ) || ! isset( $snapshot['content'], $snapshot['hash'] ) ) {
                    return array( 'status' => 'not_found' );
                }
                if ( ! hash_equals( $snapshot['hash'], hash( 'sha256', $snapshot['content'] ) ) ) {
                    return array( 'status' => 'stale' );
                }
                $restored = $snapshot['content'];
            }

            $result = wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_content' => $restored ) ), true );

            if ( is_wp_error( $result ) ) {
                return array( 'status' => 'revision_failed' );
            }

            if ( 0 === $revision_id ) {
                delete_post_meta( $post_id, '_tsla_content_snapshot' ); // WM-SNAP-CLEANUP
            }

            return array( 'status' => 'ok' );
        } finally {
            self::release_lock( $post_id ); // WM-RELEASE-UNDO
        }
    }
}
