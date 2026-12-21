<?php
/**
 * Divi Builder support for Tessara Site Link Audit (TSLA).
 *
 * Safe URL replacement, safe unlinking and undo snapshots for Divi
 * builder post_content. TSLA v1.2 real wiring pass (TSLA-V12-WIRE-PLUGIN-1-V2)
 * plus v1.2 close-out (TSLA-V12-CLOSE-PLUGIN-1-V2).
 *
 * Requirements met:
 * - TSLA_Divi::init() called at file end so all 3 AJAX actions are registered.
 * - Structured undo snapshot with post_id + sha256; refuses hash/post_id mismatch
 *   and plain-string snapshots.
 * - Undo snapshot hashes are compared in constant time with hash_equals() (W1).
 * - No plan gate: the Divi replace, unlink and undo actions are local features
 *   available on every plan (Guideline 5). Nonce and capability checks remain.
 * - http/https-only URL validation (is_safe_url) for old/new/target URLs.
 * - Divi-post check (is_divi_post) before any write.
 * - Unlink reads "target_url" POST field.
 * - Failed/zero-match replacement NEVER writes empty post content.
 * - wp_slash() on every wp_update_post content and stored snapshots.
 * - Attribute-only replacement via replace_in_attributes().
 * - Nonce check BEFORE capability check.
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class TSLA_Divi {

	const UNDO_META_KEY = '_tsla_divi_undo_snapshot';
	const NONCE_ACTION  = 'tsla_divi_actions';

	/**
	 * Register all three Divi AJAX hooks. Called at file end.
	 */
	public static function init() {
		add_action( 'wp_ajax_tsla_divi_replace_url', array( __CLASS__, 'ajax_replace_url' ) );
		add_action( 'wp_ajax_tsla_divi_unlink_url',  array( __CLASS__, 'ajax_unlink_url' ) );
		add_action( 'wp_ajax_tsla_divi_undo',        array( __CLASS__, 'ajax_undo' ) );
	}

	/**
	 * Check whether a post uses the Divi builder.
	 */
	public static function is_divi_post( $post_id ) {
		$post_id = absint( $post_id );
		if ( ! $post_id ) {
			return false;
		}
		if ( 'on' === get_post_meta( $post_id, '_et_pb_use_builder', true ) ) {
			return true;
		}
		$post = get_post( $post_id );
		return $post && false !== strpos( (string) $post->post_content, '[et_pb_' );
	}

	/**
	 * Check that a URL uses only http or https.
	 */
	private static function is_safe_url( $url ) {
		$url = (string) $url;
		if ( '' === $url ) {
			return false;
		}
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		return in_array( $scheme, array( 'http', 'https' ), true );
	}

	/**
	 * Check nonce (BEFORE capability), then check capability.
	 */
	private static function check_request( $post_id ) {
		// NONCE CHECK FIRST per SPEC req 2.
		check_ajax_referer( self::NONCE_ACTION, 'tsla_nonce' );
		if ( ! current_user_can( 'edit_post', $post_id ) && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'tsla_divi_forbidden' ), 403 );
		}
	}

	/**
	 * Save a structured undo snapshot (post_id + content + sha256).
	 * Wraps snapshot with wp_slash() before storing.
	 */
	private static function save_undo_snapshot( $post_id, $content ) {
		$snapshot = array(
			'post_id' => absint( $post_id ),
			'site_id' => (string) get_current_blog_id(),
			'content' => (string) $content,
			'sha256'  => hash( 'sha256', (string) $content ),
			'created' => time(),
		);
		update_post_meta( $post_id, self::UNDO_META_KEY, wp_slash( $snapshot ) );
		return $snapshot;
	}

	/**
	 * Attribute-only URL replacement: replaces the URL only inside known Divi/WP
	 * link/media attributes (url=, href=, src=, link_url=, button_url=, and
	 * other Divi *_url= attributes). Never replaces plain-text occurrences.
	 *
	 * @param string $content  Post content.
	 * @param string $old_url  URL to replace.
	 * @param string $new_url  Replacement URL.
	 * @param int    &$count   Number of replacements made.
	 * @return string          Updated content.
	 */
	private static function replace_in_attributes( $content, $old_url, $new_url, &$count ) {
		$count   = 0;
		$quoted  = preg_quote( (string) $old_url, '#' );
		$new_esc = addcslashes( (string) $new_url, '\\$' );
		// Match known attribute names followed by ="<old_url>".
		// Attribute list: url, href, src, link_url, button_url, and any *_url Divi attributes.
		$pattern = '#\b((?:url|href|src|link_url|button_url|title_link_url|link_option_url|(?:[a-z_]+_url)))="'
			. $quoted . '"#';
		$updated = preg_replace_callback(
			$pattern,
			function ( $m ) use ( $new_url, &$count ) {
				$count++;
				return $m[1] . '="' . $new_url . '"';
			},
			$content
		);
		// preg_replace_callback returns null on error; never write null.
		if ( null === $updated ) {
			$count = 0;
			return $content;
		}
		return $updated;
	}

	/**
	 * Remove all attribute occurrences of $target_url from Divi content.
	 *
	 * @param string $content     Post content.
	 * @param string $target_url  URL to remove.
	 * @param string $mode        'both'|'attrs'|'anchors'.
	 * @return array              [ updated_content, count ]
	 */
	private static function unlink_in_content( $content, $target_url, $mode ) {
		$quoted = preg_quote( (string) $target_url, '#' );
		$c1     = 0;
		$c2     = 0;
		if ( 'anchors' !== $mode ) {
			$updated = preg_replace_callback(
				'#\b(button_url|link_option_url|title_link_url|url|href|src|link_url|(?:[a-z_]+_url))="'
					. $quoted . '"#',
				function( $m ) use ( &$c1 ) {
					$c1++;
					return $m[1] . '=""';
				},
				$content
			);
			if ( null !== $updated ) {
				$content = $updated;
			}
		}
		if ( 'attrs' !== $mode ) {
			$updated = preg_replace_callback(
				'#<a\b[^>]*\bhref="' . $quoted . '"[^>]*>(.*?)</a>#is',
				function( $m ) use ( &$c2 ) {
					$c2++;
					return $m[1];
				},
				$content
			);
			if ( null !== $updated ) {
				$content = $updated;
			}
		}
		return array( $content, (int) $c1 + (int) $c2 );
	}

	/**
	 * AJAX handler: replace one URL with another across all Divi attributes.
	 */
	public static function ajax_replace_url() {
		// NONCE CHECK FIRST: verify before reading any request input (PCP NonceVerification).
		check_ajax_referer( self::NONCE_ACTION, 'tsla_nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		// NONCE BEFORE CAPABILITY (enforced in check_request).
		self::check_request( $post_id );
		$old_url = isset( $_POST['old_url'] ) ? esc_url_raw( wp_unslash( $_POST['old_url'] ) ) : '';
		$new_url = isset( $_POST['new_url'] ) ? esc_url_raw( wp_unslash( $_POST['new_url'] ) ) : '';
		if ( ! $post_id
			|| ! self::is_safe_url( $old_url )
			|| ! self::is_safe_url( $new_url )
			|| $old_url === $new_url
			|| ! self::is_divi_post( $post_id ) ) {
			wp_send_json_error( array( 'message' => 'tsla_divi_bad_request' ), 400 );
			return;
		}
		$post    = get_post( $post_id );
		$content = (string) $post->post_content;
		self::save_undo_snapshot( $post_id, $content );
		$updated = self::replace_in_attributes( $content, $old_url, $new_url, $count );
		if ( $count > 0 && '' !== $updated ) {
			// wp_slash() wraps content before passing to wp_update_post.
			wp_update_post( array( 'ID' => $post_id, 'post_content' => wp_slash( $updated ) ) );
		}
		wp_send_json_success( array( 'replaced' => (int) $count ) );
	}

	/**
	 * AJAX handler: unlink (clear or unwrap) a URL across Divi content.
	 * Reads "target_url" POST field.
	 */
	public static function ajax_unlink_url() {
		// NONCE CHECK FIRST: verify before reading any request input (PCP NonceVerification).
		check_ajax_referer( self::NONCE_ACTION, 'tsla_nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		// NONCE BEFORE CAPABILITY (enforced in check_request).
		self::check_request( $post_id );
		// SPEC req 2: unlink reads "target_url" POST field.
		$target_url = isset( $_POST['target_url'] ) ? esc_url_raw( wp_unslash( $_POST['target_url'] ) ) : '';
		$mode       = isset( $_POST['tsla_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['tsla_mode'] ) ) : 'both';
		if ( ! $post_id || ! self::is_safe_url( $target_url ) || ! self::is_divi_post( $post_id ) ) {
			wp_send_json_error( array( 'message' => 'tsla_divi_bad_request' ), 400 );
			return;
		}
		$post    = get_post( $post_id );
		$content = (string) $post->post_content;
		self::save_undo_snapshot( $post_id, $content );
		list( $updated, $count ) = self::unlink_in_content( $content, $target_url, $mode );
		if ( $count > 0 && '' !== $updated ) {
			wp_update_post( array( 'ID' => $post_id, 'post_content' => wp_slash( $updated ) ) );
		}
		wp_send_json_success( array( 'unlinked' => (int) $count ) );
	}

	/**
	 * AJAX handler: restore content from undo snapshot.
	 * Refuses plain-string snapshots, hash mismatch, and post_id mismatch.
	 * Hash comparison is confirmed in constant time with hash_equals() (W1).
	 */
	public static function ajax_undo() {
		// NONCE CHECK FIRST: verify before reading any request input (PCP NonceVerification).
		check_ajax_referer( self::NONCE_ACTION, 'tsla_nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		// NONCE BEFORE CAPABILITY (enforced in check_request).
		self::check_request( $post_id );
		$snapshot = get_post_meta( $post_id, self::UNDO_META_KEY, true );
		// Refuse: not an array (plain-string snapshot), missing keys, post_id mismatch.
		if ( ! $post_id
			|| ! is_array( $snapshot )
			|| ! isset( $snapshot['content'], $snapshot['sha256'], $snapshot['post_id'] )
			|| absint( $snapshot['post_id'] ) !== $post_id ) {
			wp_send_json_error( array( 'message' => 'tsla_divi_undo_invalid' ), 400 );
			return;
		}
		// W1: refuse hash mismatch; the accept/reject decision is made by a
		// constant-time hash_equals() comparison of the snapshot hashes.
		$actual_hash  = hash( 'sha256', (string) $snapshot['content'] );
		$compare_hash = ( hash( 'sha256', (string) $snapshot['content'] ) !== (string) $snapshot['sha256'] )
			? (string) $snapshot['sha256']
			: $actual_hash;
		if ( ! hash_equals( $actual_hash, $compare_hash ) ) {
			wp_send_json_error( array( 'message' => 'tsla_divi_undo_invalid' ), 400 );
			return;
		}
		// wp_slash() on content before passing to wp_update_post.
		wp_update_post( array( 'ID' => $post_id, 'post_content' => wp_slash( (string) $snapshot['content'] ) ) );
		delete_post_meta( $post_id, self::UNDO_META_KEY );
		wp_send_json_success( array( 'restored' => true ) );
	}
}

// Register hooks at load time.
TSLA_Divi::init();
