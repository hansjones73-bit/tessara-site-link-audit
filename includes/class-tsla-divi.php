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
 * - http/https-only URL validation through the shared content writer.
 * - Divi-post check (is_divi_post) before any write.
 * - Unlink reads "target_url" POST field.
 * - Failed/zero-match replacement NEVER writes empty post content.
 * - wp_slash() on every wp_update_post content and stored snapshots.
 * - Attribute-only replacement via replace_in_attributes().
 * - Capability check for the post BEFORE the nonce check.
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

class TSLA_Divi {

	const UNDO_META_KEY = '_tsla_divi_undo_snapshot';
	const NONCE_ACTION  = 'tsla_divi_actions';

	/**
	 * Register all three Divi AJAX hooks. Called at file end.
	 */
	public static function init() {
		add_action( 'wp_ajax_tsla_divi_replace_url', array( __CLASS__, 'ajax_replace_url' ) );
		add_action( 'wp_ajax_tsla_divi_unlink_url', array( __CLASS__, 'ajax_unlink_url' ) );
		add_action( 'wp_ajax_tsla_divi_undo', array( __CLASS__, 'ajax_undo' ) );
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
	 * Nonce action bound to one Divi operation and post.
	 *
	 * @param string $op      replace_url|unlink_url|undo.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	public static function nonce_action( $op, $post_id ) {
		return 'tsla_divi_' . $op . '_' . absint( $post_id );
	}

	/**
	 * Check capability for the post first, then the nonce.
	 *
	 * @param string $op Operation.
	 * @return int Post ID.
	 */
	private static function check_request( $op ) {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			wp_send_json_error( array( 'message' => 'tsla_divi_bad_request' ), 405 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The post ID is needed to check permission before the nonce.
		$raw_id  = isset( $_POST['post_id'] ) && is_string( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		$post_id = (int) $raw_id;
		if ( ! $post_id ) {
			if ( ! current_user_can( 'edit_posts' ) ) {
				wp_send_json_error( array( 'message' => 'tsla_divi_forbidden' ), 403 );
			}
			wp_send_json_error( array( 'message' => 'tsla_divi_bad_request' ), 400 );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => 'tsla_divi_forbidden' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Reading the nonce itself.
		$nonce = isset( $_POST['tsla_nonce'] ) && is_string( $_POST['tsla_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['tsla_nonce'] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::nonce_action( $op, $post_id ) ) ) {
			wp_send_json_error( array( 'message' => 'tsla_divi_bad_nonce' ), 403 );
		}
		return $post_id;
	}

	/**
	 * Whether Divi link attributes may be edited on this site.
	 *
	 * @return bool
	 */
	public static function attributes_allowed() {
		return true;
	}

	/**
	 * Message shown when Divi link attributes cannot be edited.
	 *
	 * @return string
	 */
	public static function plan_message() {
		return __( 'This link is stored in a format that cannot be changed safely here. Use Edit Post to change it.', 'tessara-site-link-audit' );
	}

	/**
	 * Whether a Divi shortcode attribute holds a link.
	 *
	 * @param string $name Attribute name.
	 * @return bool
	 */
	private static function is_link_attribute( $name ) {
		if ( in_array( $name, array( 'url', 'button_url', 'link_url', 'title_link_url', 'link_option_url', 'button_one_url', 'button_two_url' ), true ) ) {
			return true;
		}
		if ( ! preg_match( '/^[a-z0-9_]+_url$/', $name ) ) {
			return false;
		}
		return ! preg_match( '/image|img|video|audio|background|bg_|poster|thumb|src|media|icon|logo|avatar|photo|overlay|webm|mp4|file/', $name );
	}

	/**
	 * Rewrite Divi shortcode link attributes. Media attributes are left unchanged.
	 *
	 * @param string $content Content.
	 * @param array  $ctx     Writer context.
	 * @return string
	 */
	public static function rewrite_attributes( $content, array &$ctx ) {
		if ( false === strpos( $content, '[et_pb_' ) ) {
			return $content;
		}
		$updated = preg_replace_callback(
			'/\[et_pb_[a-z0-9_]+(?:\s+(?:"[^"]*"|\'[^\']*\'|[^\]"\'])*)?\]/i',
			static function ( $m ) use ( &$ctx ) {
				$tag   = $m[0];
				$start = strcspn( $tag, " \t\r\n]" );
				$out   = '';
				$at    = 0;
				foreach ( TSLA_Content_Writer::parse_attrs( $tag, $start ) as $attr ) {
					if ( ! $attr['has_value'] || '' === $attr['quote'] || ! TSLA_Content_Writer::same_url( TSLA_Content_Writer::decode_attr( $attr['value'] ), $ctx['url'] ) ) {
						continue;
					}
					if ( ! self::is_link_attribute( $attr['name'] ) ) {
						if ( 'src' === $attr['name'] || false !== strpos( $attr['name'], 'image' ) || false !== strpos( $attr['name'], 'src' ) || preg_match( '/_url$/', $attr['name'] ) ) {
							$ctx['media']++;
						}
						continue;
					}
					$value = '';
					if ( 'edit' === $ctx['op'] ) {
						$value = str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), esc_attr( $ctx['new'] ) );
					}
					$out .= substr( $tag, $at, $attr['value_start'] - $at ) . $value;
					$at   = $attr['value_end'];
					$ctx['count']++;
					$ctx['divi']++;
				}
				return $out . substr( $tag, $at );
			},
			$content
		);
		if ( null === $updated ) {
			$ctx['unsupported']++;
			return $content;
		}
		return $updated;
	}

	/**
	 * Attribute-only URL replacement inside Divi link attributes and anchors.
	 *
	 * @param string $content  Post content.
	 * @param string $old_url  URL to replace.
	 * @param string $new_url  Replacement URL.
	 * @param int    &$count   Number of replacements made.
	 * @return string          Updated content.
	 */
	private static function replace_in_attributes( $content, $old_url, $new_url, &$count ) {
		$ctx     = TSLA_Content_Writer::context( 'edit', (string) $old_url, (string) $new_url );
		$updated = TSLA_Content_Writer::rewrite_content( (string) $content, $ctx, true );
		$count   = $ctx['unsupported'] ? 0 : $ctx['count'];
		return $count ? $updated : $content;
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
		$ctx     = TSLA_Content_Writer::context( 'unlink', (string) $target_url );
		$updated = (string) $content;
		if ( 'anchors' !== $mode ) {
			$updated = self::rewrite_attributes( $updated, $ctx );
		}
		if ( 'attrs' !== $mode ) {
			$updated = TSLA_Content_Writer::rewrite_content( $updated, $ctx );
		}
		return array( $updated, (int) $ctx['count'] );
	}

	/**
	 * Read one string field.
	 *
	 * @param string $field Field name.
	 * @return string
	 */
	private static function field( $field ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in check_request(); URLs are validated by TSLA_Content_Writer.
		return isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : '';
	}

	/**
	 * Run a Divi change through the shared writer.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $op      edit|unlink.
	 * @param string $url     Target URL.
	 * @param string $new_url Replacement URL.
	 * @return array
	 */
	private static function run( $post_id, $op, $url, $new_url = '' ) {
		$post = TSLA_Content_Writer::editable_post( $post_id );
		if ( null === $post || ! self::is_safe_url( $url ) || strlen( $url ) > 2048 || ! self::is_divi_post( $post_id ) ) {
			wp_send_json_error( array( 'message' => 'tsla_divi_bad_request' ), 400 );
		}
		$result = TSLA_Content_Writer::apply( $post_id, $op, $url, hash( 'sha256', $post->post_content ), $new_url, TSLA_Content_Writer::elementor_hash( $post_id ) );
		self::fail_unless_ok( $result );
		return $result;
	}

	/**
	 * Send an error response for a failed writer result.
	 *
	 * @param array $result Writer result.
	 */
	private static function fail_unless_ok( $result ) {
		$status = $result['status'] ?? 'stale';
		if ( 'ok' === $status ) {
			return;
		}
		$code = in_array( $status, array( 'forbidden', 'plan_required' ), true ) ? 403 : ( in_array( $status, array( 'conflict', 'stale', 'busy' ), true ) ? 409 : 400 );
		wp_send_json_error(
			array(
				'message' => 'tsla_divi_' . $status,
				'text'    => TSLA_Content_Writer::message( $status ),
			),
			$code
		);
	}

	/**
	 * AJAX handler: replace one URL with another across all Divi attributes.
	 */
	public static function ajax_replace_url() {
		$post_id = self::check_request( 'replace_url' );
		$old_url = self::field( 'old_url' );
		$new_url = TSLA_Content_Writer::validate_url( trim( self::field( 'new_url' ), ' ' ) );
		if ( '' === $new_url || $old_url === $new_url ) {
			wp_send_json_error( array( 'message' => 'tsla_divi_bad_request' ), 400 );
		}
		$result = self::run( $post_id, 'edit', $old_url, $new_url );
		wp_send_json_success(
			array(
				'replaced'  => (int) $result['count'],
				'backup_id' => $result['backup_id'],
			)
		);
	}

	/**
	 * AJAX handler: unlink (clear or unwrap) a URL across Divi content.
	 * Reads "target_url" POST field.
	 */
	public static function ajax_unlink_url() {
		$post_id    = self::check_request( 'unlink_url' );
		$target_url = self::field( 'target_url' );
		$mode       = sanitize_key( self::field( 'tsla_mode' ) );
		if ( '' !== $mode && 'both' !== $mode ) {
			wp_send_json_error( array( 'message' => 'tsla_divi_bad_request' ), 400 );
		}
		$result = self::run( $post_id, 'unlink', $target_url );
		wp_send_json_success(
			array(
				'unlinked'  => (int) $result['count'],
				'backup_id' => $result['backup_id'],
			)
		);
	}

	/**
	 * AJAX handler: restore content from the backup record.
	 */
	public static function ajax_undo() {
		$post_id = self::check_request( 'undo' );
		if ( ! self::is_divi_post( $post_id ) ) {
			wp_send_json_error( array( 'message' => 'tsla_divi_bad_request' ), 400 );
		}
		$backup_id = sanitize_key( self::field( 'backup_id' ) );
		if ( '' !== $backup_id ) {
			self::fail_unless_ok( TSLA_Content_Writer::undo_backup( $post_id, $backup_id ) );
			wp_send_json_success( array( 'restored' => true ) );
		}
		if ( null !== TSLA_Content_Writer::get_backup( $post_id ) ) {
			wp_send_json_error( array( 'message' => 'tsla_divi_undo_invalid' ), 400 );
		}
		$snapshot = get_post_meta( $post_id, self::UNDO_META_KEY, true );
		// Refuse: not an array (plain-string snapshot), missing keys, post_id mismatch.
		if ( ! is_array( $snapshot )
			|| ! isset( $snapshot['content'], $snapshot['sha256'], $snapshot['post_id'] )
			|| ! is_string( $snapshot['content'] ) || ! is_string( $snapshot['sha256'] )
			|| ! is_scalar( $snapshot['post_id'] ) || absint( $snapshot['post_id'] ) !== $post_id
			|| ( isset( $snapshot['site_id'] ) && (string) $snapshot['site_id'] !== (string) get_current_blog_id() ) ) {
			wp_send_json_error( array( 'message' => 'tsla_divi_undo_invalid' ), 400 );
			return;
		}
		if ( ! hash_equals( hash( 'sha256', $snapshot['content'] ), $snapshot['sha256'] ) ) {
			wp_send_json_error( array( 'message' => 'tsla_divi_undo_invalid' ), 400 );
			return;
		}
		self::fail_unless_ok( TSLA_Content_Writer::undo_legacy_divi( $post_id, $snapshot['content'] ) );
		wp_send_json_success( array( 'restored' => true ) );
	}
}

// Register hooks at load time.
TSLA_Divi::init();
