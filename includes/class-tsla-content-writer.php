<?php
/**
 * TSLA_Content_Writer - Revision-safe post-content writer for Tessara Site Link Audit.
 * Shared by TSLA_Unlink (unlink op) and TSLA_Inline_Edit (edit op).
 * No network, no logging. SQL is limited to verifying stored bytes and listing undo records.
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */
defined( 'ABSPATH' ) || exit;

class TSLA_Content_Writer {

	private const LOCK_TTL = 30;

	public const BACKUP_KEY = '_tsla_link_backup';

	private const LEGACY_KEY = '_tsla_content_snapshot';

	private const MAX_CONTENT = 4194304;

	/** @var array Per-request cache of row plans. */
	private static $plans = array();

	/**
	 * Whether a stored link value refers to $url.
	 *
	 * @param string $value Decoded value found in content.
	 * @param string $url   Target URL.
	 * @return bool
	 */
	public static function same_url( string $value, string $url ): bool {
		if ( $value === $url ) {
			return true;
		}
		$value = trim( $value );
		if ( $value === $url ) {
			return true;
		}
		if ( '' === $value || ! preg_match( '/^https?:\/\//i', $value ) ) {
			return false;
		}
		return esc_url_raw( $value ) === $url;
	}

	/**
	 * Decode an HTML attribute value.
	 *
	 * @param string $raw Raw value.
	 * @return string
	 */
	public static function decode_attr( string $raw ): string {
		return html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Parse the attributes of one tag.
	 *
	 * @param string $tag    Full tag text.
	 * @param int    $offset Offset where attributes start.
	 * @return array[] Attributes with name, start, end, value_start, value_end, quote and value.
	 */
	public static function parse_attrs( string $tag, int $offset ): array {
		$attrs = array();
		$len   = strlen( $tag );
		$i     = $offset;
		while ( $i < $len ) {
			$start = $i;
			while ( $i < $len && ( ctype_space( $tag[ $i ] ) || '/' === $tag[ $i ] ) ) {
				++$i;
			}
			if ( $i >= $len || '>' === $tag[ $i ] || ']' === $tag[ $i ] ) {
				break;
			}
			$n = $i;
			while ( $i < $len && ! ctype_space( $tag[ $i ] ) && false === strpos( '=>/]', $tag[ $i ] ) ) {
				++$i;
			}
			if ( $i === $n ) {
				++$i;
				continue;
			}
			$attr = array(
				'name'        => strtolower( substr( $tag, $n, $i - $n ) ),
				'start'       => $start,
				'end'         => $i,
				'value_start' => $i,
				'value_end'   => $i,
				'quote'       => '',
				'value'       => '',
				'has_value'   => false,
			);
			$j = $i;
			while ( $j < $len && ctype_space( $tag[ $j ] ) ) {
				++$j;
			}
			if ( $j < $len && '=' === $tag[ $j ] ) {
				++$j;
				while ( $j < $len && ctype_space( $tag[ $j ] ) ) {
					++$j;
				}
				$attr['has_value'] = true;
				if ( $j < $len && ( '"' === $tag[ $j ] || "'" === $tag[ $j ] ) ) {
					$q     = $tag[ $j ];
					$close = strpos( $tag, $q, $j + 1 );
					if ( false === $close ) {
						return $attrs;
					}
					$attr['quote']       = $q;
					$attr['value_start'] = $j + 1;
					$attr['value_end']   = $close;
					$attr['value']       = substr( $tag, $j + 1, $close - $j - 1 );
					$i                   = $close + 1;
				} else {
					$v = $j;
					while ( $j < $len && ! ctype_space( $tag[ $j ] ) && '>' !== $tag[ $j ] && ']' !== $tag[ $j ] ) {
						++$j;
					}
					$attr['value_start'] = $v;
					$attr['value_end']   = $j;
					$attr['value']       = substr( $tag, $v, $j - $v );
					$i                   = $j;
				}
				$attr['end'] = $i;
			}
			$attrs[] = $attr;
		}
		return $attrs;
	}

	/**
	 * Find the end of an HTML tag that starts at $pos.
	 *
	 * @param string $html HTML.
	 * @param int    $pos  Offset of '<'.
	 * @return int Offset of '>' or -1.
	 */
	private static function tag_end( string $html, int $pos ): int {
		$len   = strlen( $html );
		$quote = '';
		$prev  = '';
		for ( $i = $pos + 1; $i < $len; $i++ ) {
			$c = $html[ $i ];
			if ( '' !== $quote ) {
				if ( $c === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( '>' === $c ) {
				return $i;
			}
			if ( ( '"' === $c || "'" === $c ) && '=' === $prev ) {
				$quote = $c;
				continue;
			}
			if ( ! ctype_space( $c ) ) {
				$prev = $c;
			}
		}
		return -1;
	}

	/**
	 * Rewrite anchors in an HTML fragment.
	 *
	 * @param string $html  Fragment.
	 * @param array  $ctx   Operation context, updated in place.
	 * @param string $block Enclosing block name.
	 * @return string
	 */
	public static function rewrite_html( string $html, array &$ctx, string $block = '' ): string {
		$out = '';
		$len = strlen( $html );
		$pos = 0;
		$cur = 0;
		while ( $pos < $len ) {
			$lt = strpos( $html, '<', $pos );
			if ( false === $lt ) {
				break;
			}
			if ( 0 === substr_compare( $html, '<!--', $lt, 4 ) ) {
				$end = strpos( $html, '-->', $lt + 4 );
				if ( false === $end ) {
					break;
				}
				$pos = $end + 3;
				continue;
			}
			if ( ! preg_match( '/\G<([a-zA-Z][a-zA-Z0-9:-]*)/', $html, $m, 0, $lt ) ) {
				$pos = $lt + 1;
				continue;
			}
			$name = strtolower( $m[1] );
			$gt   = self::tag_end( $html, $lt );
			if ( $gt < 0 ) {
				break;
			}
			$tag = substr( $html, $lt, $gt - $lt + 1 );
			$pos = $gt + 1;
			if ( 'script' === $name || 'style' === $name || 'textarea' === $name ) {
				$close = stripos( $html, '</' . $name, $pos );
				$pos   = false === $close ? $len : $close + 2;
				if ( 'script' !== $name ) {
					continue;
				}
			}
			$attrs = self::parse_attrs( $tag, strlen( $m[0] ) );
			$href  = null;
			$class = '';
			foreach ( $attrs as $attr ) {
				if ( 'class' === $attr['name'] ) {
					$class = $attr['value'];
				}
				if ( 'href' === $attr['name'] && 'a' === $name && null === $href ) {
					$href = $attr;
					continue;
				}
				if ( 'core/file' === $block && 'object' === $name && 'data' === $attr['name'] && 'edit' === $ctx['op'] && '' !== $attr['quote'] && self::same_url( self::decode_attr( $attr['value'] ), $ctx['url'] ) ) {
					$out .= substr( $html, $cur, $lt - $cur ) . substr( $tag, 0, $attr['value_start'] ) . esc_attr( $ctx['new'] ) . substr( $tag, $attr['value_end'] );
					$cur  = $gt + 1;
					$ctx['count']++;
					continue;
				}
				if ( in_array( $attr['name'], array( 'src', 'href', 'data-href', 'data-src', 'poster', 'data' ), true ) && $attr['has_value'] && self::same_url( self::decode_attr( $attr['value'] ), $ctx['url'] ) ) {
					$ctx[ in_array( $attr['name'], array( 'src', 'data-src', 'poster', 'data' ), true ) ? 'media' : 'other' ]++;
				}
			}
			if ( null === $href || ! $href['has_value'] || ! self::same_url( self::decode_attr( $href['value'] ), $ctx['url'] ) ) {
				continue;
			}
			$kind = self::anchor_kind( $block, $class );
			if ( 'unsupported' === $kind || ( 'file' === $kind && 'unlink' === $ctx['op'] ) ) {
				$ctx['unsupported']++;
				continue;
			}
			$out .= substr( $html, $cur, $lt - $cur );
			if ( 'edit' === $ctx['op'] ) {
				$q    = '' === $href['quote'] ? '"' : $href['quote'];
				$from = '' === $href['quote'] ? $href['value_start'] : $href['value_start'] - 1;
				$to   = '' === $href['quote'] ? $href['value_end'] : $href['value_end'] + 1;
				$out .= substr( $tag, 0, $from ) . $q . esc_attr( $ctx['new'] ) . $q . substr( $tag, $to );
				$cur  = $gt + 1;
			} elseif ( 'button' === $kind ) {
				$kept = '';
				$at   = 0;
				foreach ( $attrs as $attr ) {
					if ( in_array( $attr['name'], array( 'href', 'target', 'rel' ), true ) ) {
						$kept .= substr( $tag, $at, $attr['start'] - $at );
						$at    = $attr['end'];
					}
				}
				$out .= $kept . substr( $tag, $at );
				$cur  = $gt + 1;
			} else {
				if ( ! preg_match( '/<\/a\s*>/i', $html, $cm, PREG_OFFSET_CAPTURE, $pos ) ) {
					$ctx['unsupported']++;
					$cur = $lt;
					continue;
				}
				$inner = substr( $html, $pos, $cm[0][1] - $pos );
				if ( preg_match( '/<a[\s>]/i', $inner ) ) {
					$ctx['unsupported']++;
					$cur = $lt;
					continue;
				}
				$out .= self::rewrite_html( $inner, $ctx, $block ); // UL1-KEEP-TEXT
				$cur  = $cm[0][1] + strlen( $cm[0][0] );
				$pos  = $cur;
			}
			$ctx['count']++;
		}
		return $out . substr( $html, $cur );
	}

	/**
	 * Classify an anchor by its enclosing block.
	 *
	 * @param string $block Block name.
	 * @param string $class Anchor class attribute.
	 * @return string inline|button|file|unsupported
	 */
	private static function anchor_kind( string $block, string $class ): string {
		$classes = preg_split( '/\s+/', $class );
		if ( 'core/button' === $block ) {
			return 'button';
		}
		if ( 'core/file' === $block ) {
			return 'file';
		}
		if ( in_array( 'wp-block-button__link', $classes, true ) || in_array( 'wp-block-file__button', $classes, true ) ) {
			return 'unsupported';
		}
		if ( '' === $block ) {
			return 'inline';
		}
		if ( 0 !== strpos( $block, 'core/' ) ) {
			return 'unsupported';
		}
		$structural = array( 'core/image', 'core/media-text', 'core/social-link', 'core/social-links', 'core/navigation-link', 'core/navigation-submenu', 'core/embed', 'core/audio', 'core/video', 'core/cover', 'core/gallery', 'core/code', 'core/shortcode' );
		return in_array( $block, $structural, true ) ? 'unsupported' : 'inline';
	}

	/**
	 * Whether a decoded JSON value contains $url.
	 *
	 * @param mixed  $value Value.
	 * @param string $url   URL.
	 * @return bool
	 */
	private static function json_has_url( $value, string $url ): bool {
		if ( is_string( $value ) ) {
			if ( self::same_url( $value, $url ) ) {
				return true;
			}
			return false !== strpos( $value, '<' ) && false !== strpos( self::decode_attr( $value ), $url );
		}
		if ( is_array( $value ) || is_object( $value ) ) {
			foreach ( $value as $child ) {
				if ( self::json_has_url( $child, $url ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Rewrite one block comment's attributes when needed.
	 *
	 * @param string $comment Full comment.
	 * @param string $block   Block name.
	 * @param string $json    Attribute JSON.
	 * @param array  $ctx     Context.
	 * @return string
	 */
	private static function rewrite_block_comment( string $comment, string $block, string $json, array &$ctx ): string {
		if ( '' === $json ) {
			return $comment;
		}
		$data = json_decode( $json, false, 64 );
		if ( ! is_object( $data ) ) {
			if ( false !== strpos( $json, $ctx['url'] ) ) {
				$ctx['unsupported']++;
			}
			return $comment;
		}
		if ( ! self::json_has_url( $data, $ctx['url'] ) ) {
			return $comment;
		}
		$key = 'core/file' === $block ? 'href' : ( 'core/button' === $block ? 'url' : '' );
		if ( '' === $key || ! isset( $data->$key ) || ! is_string( $data->$key ) || ! self::same_url( $data->$key, $ctx['url'] ) ) {
			$ctx['unsupported']++;
			return $comment;
		}
		foreach ( $data as $k => $v ) {
			if ( $k !== $key && self::json_has_url( $v, $ctx['url'] ) ) {
				$ctx['unsupported']++;
				return $comment;
			}
		}
		if ( 'edit' === $ctx['op'] ) {
			$data->$key = $ctx['new'];
		} elseif ( 'core/button' === $block ) {
			unset( $data->$key );
		} else {
			$ctx['unsupported']++;
			return $comment;
		}
		$ctx['count']++;
		$encoded = serialize_block_attributes( $data );
		$at      = strpos( $comment, $json );
		if ( '[]' === $encoded || '{}' === $encoded ) {
			return rtrim( substr( $comment, 0, $at ) ) . ' -->';
		}
		return substr( $comment, 0, $at ) . $encoded . substr( $comment, $at + strlen( $json ) );
	}

	/**
	 * New operation context.
	 *
	 * @param string $op  edit|unlink.
	 * @param string $url Target URL.
	 * @param string $new Replacement URL.
	 * @return array
	 */
	public static function context( string $op, string $url, string $new = '' ): array {
		return array(
			'op'          => $op,
			'url'         => $url,
			'new'         => $new,
			'count'       => 0,
			'media'       => 0,
			'other'       => 0,
			'unsupported' => 0,
			'divi'        => 0,
		);
	}

	/**
	 * Rewrite post content, block by block, leaving untouched bytes alone.
	 *
	 * @param string $content Content.
	 * @param array  $ctx     Context.
	 * @param bool   $divi    Whether Divi shortcode attributes are handled.
	 * @return string
	 */
	public static function rewrite_content( string $content, array &$ctx, bool $divi = false ): string {
		if ( ! preg_match_all( '/<!--\s+(\/)?wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)\s+(\{(?:(?!-->).)*?\}\s+)?(\/)?-->/s', $content, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return self::rewrite_segment( $content, $ctx, '', $divi );
		}
		$out   = '';
		$pos   = 0;
		$stack = array();
		foreach ( $tokens as $t ) {
			$block = empty( $stack ) ? '' : end( $stack );
			$out  .= self::rewrite_segment( substr( $content, $pos, $t[0][1] - $pos ), $ctx, $block, $divi );
			$ns    = isset( $t[2] ) && $t[2][1] >= 0 && '' !== $t[2][0] ? $t[2][0] : 'core/';
			$name  = $ns . $t[3][0];
			$close = isset( $t[1] ) && '/' === $t[1][0];
			$self  = isset( $t[5] ) && '/' === $t[5][0];
			$text  = $t[0][0];
			if ( $close ) {
				array_pop( $stack );
			} else {
				$json = isset( $t[4] ) && $t[4][1] >= 0 ? rtrim( $t[4][0] ) : '';
				$text = self::rewrite_block_comment( $text, $name, $json, $ctx );
				if ( ! $self ) {
					$stack[] = $name;
				}
			}
			$out .= $text;
			$pos  = $t[0][1] + strlen( $t[0][0] );
		}
		return $out . self::rewrite_segment( substr( $content, $pos ), $ctx, empty( $stack ) ? '' : end( $stack ), $divi );
	}

	/**
	 * Rewrite one segment of content.
	 *
	 * @param string $segment Segment.
	 * @param array  $ctx     Context.
	 * @param string $block   Block name.
	 * @param bool   $divi    Handle Divi attributes.
	 * @return string
	 */
	private static function rewrite_segment( string $segment, array &$ctx, string $block, bool $divi ): string {
		if ( '' === $segment ) {
			return $segment;
		}
		if ( $divi ) {
			$segment = TSLA_Divi::rewrite_attributes( $segment, $ctx );
		}
		return self::rewrite_html( $segment, $ctx, $block );
	}

	/**
	 * Remove every anchor in $html whose decoded href equals $url exactly.
	 * Returns 'unsupported' marker string when the link cannot be removed safely.
	 *
	 * @param string $html Post content.
	 * @param string $url  Exact URL to match (decoded comparison).
	 * @return string|null
	 */
	public static function remove_anchor( string $html, string $url ): ?string {
		$ctx    = self::context( 'unlink', $url );
		$result = self::rewrite_content( $html, $ctx );
		return $ctx['unsupported'] ? 'unsupported' : $result;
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
		if ( preg_match( '/[\x00-\x1F\x7F\s\\\\"\'<>]/', $new_url ) ) {
			return '';
		}
		if ( ! preg_match( '#^https?://[^/]#i', $new_url ) ) {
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
		$clean = esc_url_raw( $new_url, array( 'http', 'https' ) ); // IE1-ESCURL
		if ( '' === $clean || ! preg_match( '#^https?://[^/]#i', $clean ) ) {
			return '';
		}
		return $clean;
	}

	/**
	 * Replace href values matching $url in $html with $clean.
	 *
	 * @param string $html  Post content.
	 * @param string $url   URL to replace.
	 * @param string $clean Replacement URL (already validated and esc_url_raw'd).
	 * @return string|null
	 */
	public static function replace_href( string $html, string $url, string $clean ): ?string {
		$ctx = self::context( 'edit', $url, $clean );
		return self::rewrite_content( $html, $ctx );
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
	 * Load a post that may be edited.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $undo    Whether this is an undo.
	 * @return WP_Post|null
	 */
	public static function editable_post( int $post_id, bool $undo = false ): ?WP_Post {
		if ( $post_id <= 0 ) {
			return null;
		}
		clean_post_cache( $post_id );
		$post = get_post( $post_id );
		if ( ! ( $post instanceof WP_Post ) || 'revision' === $post->post_type || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return null;
		}
		$statuses = $undo ? array( 'publish', 'private' ) : array( 'publish' );
		if ( ! in_array( $post->post_status, $statuses, true ) || ! post_type_supports( $post->post_type, 'editor' ) ) {
			return null;
		}
		return $post;
	}

	/**
	 * Read stored post content straight from the database.
	 *
	 * @param int $post_id Post ID.
	 * @return string|null
	 */
	private static function stored_content( int $post_id ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the bytes that were actually stored.
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT post_content FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) );
		return null === $value ? null : (string) $value;
	}

	/**
	 * Read one stored meta value straight from the database.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return string|null
	 */
	private static function stored_meta( int $post_id, string $key ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the bytes that were actually stored.
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 2', $wpdb->postmeta, $post_id, $key ) );
		if ( ! is_array( $rows ) || 1 !== count( $rows ) ) {
			return null;
		}
		return (string) $rows[0];
	}

	/**
	 * Hash of the Elementor data, or empty when there is none.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function elementor_hash( int $post_id ): string {
		$raw = get_post_meta( $post_id, TSLA_Elementor::META_KEY, true );
		return is_string( $raw ) && '' !== $raw ? hash( 'sha256', $raw ) : '';
	}

	/**
	 * Work out the change for one post without writing.
	 *
	 * @param WP_Post $post Post.
	 * @param string  $op   edit|unlink.
	 * @param string  $url  Target URL.
	 * @param string  $new  Replacement URL.
	 * @return array
	 */
	private static function plan( WP_Post $post, string $op, string $url, string $new ): array {
		$ctx     = self::context( $op, $url, $new );
		$content = (string) $post->post_content;
		if ( strlen( $content ) > self::MAX_CONTENT ) {
			return array( 'status' => 'unsupported' );
		}
		$divi    = TSLA_Divi::is_divi_post( $post->ID );
		$updated = self::rewrite_content( $content, $ctx, $divi );

		$raw     = get_post_meta( $post->ID, TSLA_Elementor::META_KEY, true );
		$el_new  = null;
		$el_old  = is_string( $raw ) ? $raw : '';
		if ( '' !== $el_old ) {
			$el_new = TSLA_Elementor::rewrite_data( $el_old, $ctx );
			if ( null === $el_new ) {
				return array( 'status' => 'unsupported' );
			}
		} elseif ( ! is_string( $raw ) && ! empty( $raw ) ) {
			return array( 'status' => 'unsupported' );
		}

		if ( $ctx['unsupported'] ) {
			return array( 'status' => 'unsupported' );
		}
		if ( $ctx['media'] ) {
			return array( 'status' => 'media' );
		}
		if ( $ctx['other'] ) {
			return array( 'status' => 'unsupported' );
		}
		if ( 0 === $ctx['count'] ) {
			return array( 'status' => 'no_change' );
		}
		if ( $ctx['divi'] && ! TSLA_Divi::attributes_allowed() ) {
			return array( 'status' => 'plan_required' );
		}
		return array(
			'status'  => 'ok',
			'content' => $updated,
			'el_old'  => $el_old,
			'el_new'  => ( null !== $el_new && $el_new !== $el_old ) ? $el_new : null,
			'count'   => $ctx['count'],
			'divi'    => $ctx['divi'] > 0,
		);
	}

	/**
	 * Whether a row action can be offered.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $url     URL.
	 * @param string $op      edit|unlink.
	 * @return string ok or a reason code.
	 */
	public static function availability( int $post_id, string $url, string $op ): string {
		$key = get_current_blog_id() . '|' . $post_id . '|' . $op . '|' . $url;
		if ( isset( self::$plans[ $key ] ) ) {
			return self::$plans[ $key ];
		}
		$post = get_post( $post_id );
		if ( ! ( $post instanceof WP_Post ) || 'publish' !== $post->post_status || 'revision' === $post->post_type || ! post_type_supports( $post->post_type, 'editor' ) ) {
			$status = 'not_found';
		} else {
			$probe  = 'https://example.invalid/tsla-probe';
			$plan   = self::plan( $post, $op, $url, $probe === $url ? 'https://example.invalid/tsla-probe-2' : $probe );
			$status = $plan['status'];
		}
		self::$plans[ $key ] = $status;
		return $status;
	}

	/**
	 * Whether the current user may store this content unchanged.
	 *
	 * @param string|null $content   Post content.
	 * @param string|null $elementor Elementor JSON.
	 * @return bool
	 */
	private static function kses_allows( ?string $content, ?string $elementor ): bool {
		if ( current_user_can( 'unfiltered_html' ) ) {
			return true;
		}
		if ( null !== $content && wp_kses_post( $content ) !== $content ) {
			return false;
		}
		if ( null !== $elementor && ! TSLA_Elementor::kses_allows( $elementor ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Store content and/or Elementor data and verify the stored bytes.
	 *
	 * @param int         $post_id   Post ID.
	 * @param string|null $content   New content or null.
	 * @param string|null $elementor New Elementor JSON or null.
	 * @return bool
	 */
	private static function write_data( int $post_id, ?string $content, ?string $elementor ): bool {
		$hooked = remove_action( 'save_post', array( 'TSLA_Extractor', 'on_save_post' ), 10 );
		try {
			if ( null !== $elementor ) {
				update_post_meta( $post_id, TSLA_Elementor::META_KEY, wp_slash( $elementor ) );
				if ( self::stored_meta( $post_id, TSLA_Elementor::META_KEY ) !== $elementor ) {
					return false;
				}
			}
			if ( null !== $content ) {
				$result = wp_update_post(
					wp_slash(
						array(
							'ID'           => $post_id,
							'post_content' => $content,
						)
					),
					true
				);
				if ( is_wp_error( $result ) || ! $result ) {
					return false;
				}
			}
		} finally {
			if ( $hooked ) {
				add_action( 'save_post', array( 'TSLA_Extractor', 'on_save_post' ), 10, 2 );
			}
			if ( null !== $elementor ) {
				TSLA_Elementor::clear_cache( $post_id );
			}
			clean_post_cache( $post_id );
			wp_cache_delete( $post_id, 'post_meta' );
		}
		if ( null !== $content && self::stored_content( $post_id ) !== $content ) {
			return false;
		}
		if ( null !== $elementor && self::stored_meta( $post_id, TSLA_Elementor::META_KEY ) !== $elementor ) {
			return false;
		}
		return true;
	}

	/**
	 * Save a backup record and verify it.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $record  Record.
	 * @return bool
	 */
	private static function save_backup( int $post_id, array $record ): bool {
		update_post_meta( $post_id, self::BACKUP_KEY, wp_slash( $record ) );
		wp_cache_delete( $post_id, 'post_meta' );
		$stored = self::stored_meta( $post_id, self::BACKUP_KEY );
		return null !== $stored && maybe_unserialize( $stored ) === $record;
	}

	/**
	 * Put back the backup that existed before this attempt.
	 *
	 * @param int         $post_id  Post ID.
	 * @param string|null $previous Previous raw record.
	 */
	private static function restore_backup( int $post_id, ?string $previous ): void {
		if ( null === $previous ) {
			delete_post_meta( $post_id, self::BACKUP_KEY );
		} else {
			update_post_meta( $post_id, self::BACKUP_KEY, wp_slash( maybe_unserialize( $previous ) ) );
		}
		wp_cache_delete( $post_id, 'post_meta' );
	}

	/**
	 * Load the backup record that belongs to this post and subsite.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	public static function get_backup( int $post_id ): ?array {
		global $wpdb;
		$record = get_post_meta( $post_id, self::BACKUP_KEY, true );
		if ( ! is_array( $record ) || empty( $record['id'] ) || ! is_string( $record['id'] ) ) {
			return null;
		}
		if ( (int) ( $record['post_id'] ?? 0 ) !== $post_id || (int) ( $record['site_id'] ?? 0 ) !== (int) get_current_blog_id() || ( $record['prefix'] ?? '' ) !== $wpdb->prefix ) {
			return null;
		}
		return $record;
	}

	/**
	 * Apply a content change to post $post_id.
	 * op='unlink': removes the broken-link anchor; op='edit': replaces the href.
	 *
	 * @param int    $post_id        Post ID.
	 * @param string $op             Operation: 'unlink' or 'edit'.
	 * @param string $url            URL to target.
	 * @param string $expected_hash  sha256 of expected post_content.
	 * @param string $new_url        Replacement URL for 'edit' op; empty for 'unlink'.
	 * @param string $elementor_hash sha256 of expected Elementor data.
	 * @return array { status: string, revision_id?: int, new_hash?: string, backup_id?: string }
	 */
	public static function apply( int $post_id, string $op, string $url, string $expected_hash, string $new_url = '', string $elementor_hash = '' ): array {
		global $wpdb;
		if ( $post_id <= 0 ) { // WM-BAD-POST-APPLY
			return array( 'status' => 'not_found' );
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) { // WM-CAP-WRITER
			return array( 'status' => 'forbidden' );
		}

		if ( null === self::editable_post( $post_id ) ) { // WM-POST-INSTANCE-APPLY
			return array( 'status' => 'not_found' );
		}

		if ( ! in_array( $op, array( 'edit', 'unlink' ), true ) ) {
			return array( 'status' => 'unsupported' );
		}
		if ( '' === $url || strlen( $url ) > 2048 ) {
			return array( 'status' => 'invalid_url' );
		}
		$clean = '';
		if ( 'edit' === $op ) {
			$clean = self::validate_url( $new_url );
			if ( '' === $clean || $clean === $url ) { // IE1-EMPTY-SAME
				return array( 'status' => 'invalid_url' );
			}
		}

		if ( ! self::acquire_lock( $post_id ) ) { // WM-LOCK-APPLY
			return array( 'status' => 'busy' );
		}

		try {
			$post = self::editable_post( $post_id );
			if ( null === $post ) {
				return array( 'status' => 'not_found' );
			}
			wp_cache_delete( $post_id, 'post_meta' );
			$original = (string) $post->post_content;
			if ( ! hash_equals( hash( 'sha256', $original ), $expected_hash ) ) { // WM-STALE
				return array( 'status' => 'stale' );
			}
			$el_hash = self::elementor_hash( $post_id );
			if ( ! hash_equals( $el_hash, $elementor_hash ) ) {
				return array( 'status' => 'stale' );
			}

			$plan = self::plan( $post, $op, $url, $clean );
			if ( 'ok' !== $plan['status'] ) {
				return array( 'status' => $plan['status'] );
			}
			$content = $plan['content'] !== $original ? $plan['content'] : null;
			$el_new  = $plan['el_new'];
			if ( ( null === $content && null === $el_new ) || '' === $content ) {
				return array( 'status' => 'no_change' );
			}
			if ( ! self::kses_allows( $content, $el_new ) ) {
				return array( 'status' => 'filtered' );
			}

			$rows    = TSLA_Extractor::link_rows( $post_id, $url );
			$new_row = 'edit' === $op ? TSLA_Extractor::link_rows( $post_id, $clean ) : array();
			$record  = array(
				'id'        => bin2hex( random_bytes( 12 ) ),
				'post_id'   => $post_id,
				'site_id'   => (int) get_current_blog_id(),
				'prefix'    => $wpdb->prefix,
				'op'        => $op,
				'url'       => $url,
				'new_url'   => $clean,
				'time'      => time(),
				'divi'      => $plan['divi'],
				'content'   => null === $content ? null : array(
					'before' => $original,
					'hash'   => hash( 'sha256', $original ),
					'after'  => hash( 'sha256', $content ),
				),
				'elementor' => null === $el_new ? null : array(
					'before' => $plan['el_old'],
					'hash'   => hash( 'sha256', $plan['el_old'] ),
					'after'  => hash( 'sha256', $el_new ),
				),
				'rows'      => $rows,
				'new_rows'  => $new_row,
			);

			$previous = self::stored_meta( $post_id, self::BACKUP_KEY );
			if ( ! self::save_backup( $post_id, $record ) ) {
				if ( self::stored_meta( $post_id, self::BACKUP_KEY ) !== $previous ) {
					self::restore_backup( $post_id, $previous );
				}
				return array( 'status' => 'backup_failed' );
			}

			$revision_id = 0;
			if ( 0 !== wp_revisions_to_keep( $post ) ) { // WM-REVISIONS-ON
				$revision_id = wp_save_post_revision( $post_id ); // WM-REVISION
				if ( ! $revision_id ) {
					$revision_id = self::identical_revision_id( $post_id, $original ); // WM-REV-NULL-IDENTICAL
				}
				if ( ! $revision_id || is_wp_error( $revision_id ) ) {
					self::restore_backup( $post_id, $previous );
					return array( 'status' => 'revision_failed' );
				}
			}

			if ( ! self::write_data( $post_id, $content, $el_new ) ) {
				$back_c = null === $content ? null : $original;
				$back_e = null === $el_new ? null : $plan['el_old'];
				if ( self::write_data( $post_id, $back_c, $back_e ) ) {
					self::restore_backup( $post_id, $previous );
					return array( 'status' => 'write_failed' );
				}
				if ( null !== $record['content'] ) {
					$record['content']['after'] = hash( 'sha256', (string) self::stored_content( $post_id ) );
				}
				if ( null !== $record['elementor'] ) {
					$record['elementor']['after'] = hash( 'sha256', (string) self::stored_meta( $post_id, TSLA_Elementor::META_KEY ) );
				}
				$record['rows']     = array();
				$record['new_rows'] = array();
				$record['partial']  = true;
				self::save_backup( $post_id, $record );
				return array(
					'status'    => 'partial_failure',
					'backup_id' => $record['id'],
				);
			}

			delete_post_meta( $post_id, self::LEGACY_KEY );
			delete_post_meta( $post_id, TSLA_Divi::UNDO_META_KEY );
			TSLA_Extractor::record_change( $post_id, $url, $clean );
			self::$plans = array();

			return array(
				'status'      => 'ok',
				'revision_id' => is_int( $revision_id ) ? $revision_id : 0,
				'new_hash'    => hash( 'sha256', null === $content ? $original : $content ),
				'backup_id'   => $record['id'],
				'count'       => $plan['count'],
			);
		} finally {
			self::release_lock( $post_id ); // WM-RELEASE-APPLY
		}
	}

	/**
	 * Decode one backed-up location.
	 *
	 * @param array $part Location record.
	 * @return string|null
	 */
	private static function unpack_part( array $part ): ?string {
		$data = $part['before'] ?? null;
		if ( ! is_string( $data ) || ! hash_equals( (string) ( $part['hash'] ?? '' ), hash( 'sha256', $data ) ) ) {
			return null;
		}
		return $data;
	}

	/**
	 * Undo the change stored in this post's backup record.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $backup_id Backup record ID.
	 * @return array { status: string }
	 */
	public static function undo_backup( int $post_id, string $backup_id ): array {
		if ( $post_id <= 0 ) { // WM-BAD-POST-UNDO
			return array( 'status' => 'not_found' );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) { // WM-UNDO-CAP
			return array( 'status' => 'forbidden' );
		}
		if ( null === self::editable_post( $post_id, true ) ) {
			return array( 'status' => 'not_found' );
		}
		if ( ! self::acquire_lock( $post_id ) ) { // WM-LOCK-UNDO
			return array( 'status' => 'busy' );
		}
		try {
			wp_cache_delete( $post_id, 'post_meta' );
			$record = self::get_backup( $post_id );
			if ( null === $record || '' === $backup_id || ! hash_equals( $record['id'], $backup_id ) ) {
				return array( 'status' => 'no_backup' );
			}
			if ( ! empty( $record['divi'] ) && ! TSLA_Divi::attributes_allowed() ) {
				return array( 'status' => 'plan_required' );
			}
			$content = null;
			$el      = null;
			$cur_c   = null;
			$cur_e   = null;
			if ( ! empty( $record['content'] ) ) {
				$content = self::unpack_part( (array) $record['content'] );
				$cur_c   = self::stored_content( $post_id );
				if ( null === $content || null === $cur_c ) {
					return array( 'status' => 'no_backup' );
				}
				if ( ! hash_equals( (string) ( $record['content']['after'] ?? '' ), hash( 'sha256', $cur_c ) ) ) {
					return array( 'status' => 'conflict' );
				}
			}
			if ( ! empty( $record['elementor'] ) ) {
				$el    = self::unpack_part( (array) $record['elementor'] );
				$cur_e = self::stored_meta( $post_id, TSLA_Elementor::META_KEY );
				if ( null === $el ) {
					return array( 'status' => 'no_backup' );
				}
				if ( null === $cur_e || ! hash_equals( (string) ( $record['elementor']['after'] ?? '' ), hash( 'sha256', $cur_e ) ) ) {
					return array( 'status' => 'conflict' );
				}
			}
			if ( null === $content && null === $el ) {
				return array( 'status' => 'no_backup' );
			}
			if ( ! self::kses_allows( $content, $el ) ) {
				return array( 'status' => 'filtered' );
			}
			if ( ! self::write_data( $post_id, $content, $el ) ) {
				self::write_data( $post_id, $cur_c, $cur_e );
				return array( 'status' => 'write_failed' );
			}
			delete_post_meta( $post_id, self::BACKUP_KEY );
			if ( empty( $record['partial'] ) ) {
				$url = (string) ( $record['url'] ?? '' );
				$new = (string) ( $record['new_url'] ?? '' );
				TSLA_Extractor::restore_change( $post_id, $url, $new, (array) ( $record['rows'] ?? array() ), (array) ( $record['new_rows'] ?? array() ) );
			}
			self::$plans = array();
			return array( 'status' => 'ok' );
		} finally {
			self::release_lock( $post_id ); // WM-RELEASE-UNDO
		}
	}

	/**
	 * Whether legacy undo data from an earlier version exists for this post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function has_legacy( int $post_id ): bool {
		$snapshot = get_post_meta( $post_id, self::LEGACY_KEY, true );
		return is_array( $snapshot ) && isset( $snapshot['content'], $snapshot['hash'] ) && is_string( $snapshot['content'] ) && is_string( $snapshot['hash'] );
	}

	/**
	 * Undo a write made by an earlier version, from a revision or legacy snapshot.
	 *
	 * @param int    $post_id      Post ID.
	 * @param int    $revision_id  Revision ID, or 0 to use snapshot meta.
	 * @param string $current_hash sha256 of expected current post_content (post-write hash).
	 * @return array { status: string }
	 */
	public static function undo( int $post_id, int $revision_id, string $current_hash ): array {
		if ( $post_id <= 0 ) {
			return array( 'status' => 'not_found' );
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return array( 'status' => 'forbidden' );
		}

		if ( null === self::editable_post( $post_id, true ) ) { // WM-POST-INSTANCE-UNDO
			return array( 'status' => 'not_found' );
		}

		if ( ! self::acquire_lock( $post_id ) ) {
			return array( 'status' => 'busy' );
		}

		try {
			wp_cache_delete( $post_id, 'post_meta' );
			if ( null !== self::stored_meta( $post_id, self::BACKUP_KEY ) ) {
				return array( 'status' => 'no_backup' );
			}
			$current = (string) self::stored_content( $post_id );
			if ( ! hash_equals( hash( 'sha256', $current ), $current_hash ) ) { // WM-UNDO-STALE
				return array( 'status' => 'conflict' );
			}

			if ( 0 !== $revision_id ) {
				$revision = wp_get_post_revision( $revision_id );
				if ( ! $revision || 'revision' !== $revision->post_type || (int) $revision->post_parent !== $post_id || wp_is_post_autosave( $revision ) ) {
					return array( 'status' => 'not_found' );
				}
				$restored = $revision->post_content;
			} else {
				if ( ! self::has_legacy( $post_id ) ) {
					return array( 'status' => 'no_backup' );
				}
				$snapshot = get_post_meta( $post_id, self::LEGACY_KEY, true );
				if ( ! hash_equals( $snapshot['hash'], hash( 'sha256', $snapshot['content'] ) ) ) {
					return array( 'status' => 'no_backup' );
				}
				$restored = $snapshot['content'];
			}
			if ( $restored === $current ) {
				return array( 'status' => 'no_backup' );
			}
			if ( ! self::kses_allows( $restored, null ) ) {
				return array( 'status' => 'filtered' );
			}
			if ( ! self::write_data( $post_id, $restored, null ) ) {
				self::write_data( $post_id, $current, null );
				return array( 'status' => 'write_failed' );
			}
			delete_post_meta( $post_id, self::LEGACY_KEY ); // WM-SNAP-CLEANUP
			TSLA_Extractor::register_post( $post_id );
			return array( 'status' => 'ok' );
		} finally {
			self::release_lock( $post_id );
		}
	}

	/**
	 * Restore a legacy Divi snapshot made by an earlier version.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $restored Snapshot content.
	 * @return array { status: string }
	 */
	public static function undo_legacy_divi( int $post_id, string $restored ): array {
		if ( $post_id <= 0 ) {
			return array( 'status' => 'not_found' );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return array( 'status' => 'forbidden' );
		}
		if ( null === self::editable_post( $post_id, true ) ) {
			return array( 'status' => 'not_found' );
		}
		if ( ! self::acquire_lock( $post_id ) ) {
			return array( 'status' => 'busy' );
		}
		try {
			$current = (string) self::stored_content( $post_id );
			if ( ! self::kses_allows( $restored, null ) ) {
				return array( 'status' => 'filtered' );
			}
			if ( ! self::write_data( $post_id, $restored, null ) ) {
				self::write_data( $post_id, $current, null );
				return array( 'status' => 'write_failed' );
			}
			delete_post_meta( $post_id, TSLA_Divi::UNDO_META_KEY );
			TSLA_Extractor::register_post( $post_id );
			return array( 'status' => 'ok' );
		} finally {
			self::release_lock( $post_id );
		}
	}

	/**
	 * Posts with a pending undo on this site.
	 *
	 * @return int[]
	 */
	public static function recent_changes(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Small list of this plugin's undo records on the admin screen.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT post_id FROM %i WHERE meta_key IN (%s, %s) ORDER BY meta_id DESC LIMIT 50', $wpdb->postmeta, self::BACKUP_KEY, self::LEGACY_KEY ) );
		return array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
	}

	/**
	 * Original URL of a backup record.
	 *
	 * @param array $record Record.
	 * @return string
	 */
	public static function backup_url( array $record ): string {
		return (string) ( $record['url'] ?? '' );
	}

	/**
	 * Translated message for a status code.
	 *
	 * @param string $status Status code.
	 * @return string
	 */
	public static function message( string $status ): string {
		$messages = array(
			'ok'              => __( 'The link URL was updated. It will be rechecked by the next scan.', 'tessara-site-link-audit' ),
			'undo_ok'         => __( 'The URL change was undone.', 'tessara-site-link-audit' ),
			'stale'           => __( 'The post content changed since this page was loaded. Reload the page and try again.', 'tessara-site-link-audit' ),
			'conflict'        => __( 'This post was edited after the link change, so Undo was not applied. Your later edit was kept.', 'tessara-site-link-audit' ),
			'busy'            => __( 'Another link change for this post is in progress. Please try again in a moment.', 'tessara-site-link-audit' ),
			'forbidden'       => __( 'You do not have permission to edit this post.', 'tessara-site-link-audit' ),
			'unsupported'     => __( 'This link is stored in a format that cannot be changed safely here. Use Edit Post to change it.', 'tessara-site-link-audit' ),
			'media'           => __( 'This URL is used as an image or embed source, which is not changed here. Use Edit Post to change it.', 'tessara-site-link-audit' ),
			'filtered'        => __( 'WordPress would filter this content for your account, so no changes were made. Contact your site administrator.', 'tessara-site-link-audit' ),
			'not_found'       => __( 'This post could not be edited. Only published posts and pages can be changed here.', 'tessara-site-link-audit' ),
			'revision_failed' => __( 'Could not save a revision before writing. No changes were made.', 'tessara-site-link-audit' ),
			'backup_failed'   => __( 'Could not save a backup before writing. No changes were made.', 'tessara-site-link-audit' ),
			'write_failed'    => __( 'WordPress did not save the change as expected. The previous content was put back.', 'tessara-site-link-audit' ),
			'partial_failure' => __( 'The change was only partly saved. Use Undo to restore the previous content.', 'tessara-site-link-audit' ),
			'no_change'       => __( 'This link was not found in the post content. No changes were made.', 'tessara-site-link-audit' ),
			'no_backup'       => __( 'There is no saved link change to undo for this post.', 'tessara-site-link-audit' ),
			'invalid_url'     => __( 'Enter a different, complete URL that starts with http:// or https://.', 'tessara-site-link-audit' ),
			'invalid_request' => __( 'The request was incomplete. Reload the page and try again.', 'tessara-site-link-audit' ),
			'plan_required'   => TSLA_Divi::plan_message(),
		);
		return $messages[ $status ] ?? __( 'The link change could not be completed.', 'tessara-site-link-audit' );
	}

	/**
	 * Read one POST field as a string.
	 *
	 * @param string $field Field name.
	 * @return string|null Null when the field is present but not a string.
	 */
	public static function post_field( string $field ): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Callers verify the nonce and validate each field.
		if ( ! isset( $_POST[ $field ] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Callers verify the nonce and validate each field.
		return is_string( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : null;
	}

	/**
	 * Require POST and permission to edit the target post before the nonce is checked.
	 *
	 * @return int Post ID.
	 */
	public static function guard_request(): int {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		$raw    = self::post_field( 'post_id' );
		$id     = ( null !== $raw && preg_match( '/^[1-9][0-9]{0,18}$/', $raw ) ) ? (int) $raw : 0;
		if ( 0 === $id ) {
			if ( ! current_user_can( 'edit_posts' ) ) {
				wp_die( esc_html__( 'You do not have permission to edit this post.', 'tessara-site-link-audit' ), '', array( 'response' => 403 ) );
			}
			wp_die( esc_html__( 'Invalid post.', 'tessara-site-link-audit' ), '', array( 'response' => 400 ) );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You do not have permission to edit this post.', 'tessara-site-link-audit' ), '', array( 'response' => 403 ) );
		}
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'This action requires a form submission.', 'tessara-site-link-audit' ), '', array( 'response' => 405 ) );
		}
		return $id;
	}

	/**
	 * Verify the submitted nonce against the allowed actions.
	 *
	 * @param string[] $actions Allowed nonce actions.
	 * @return string The matching action.
	 */
	public static function verify_request_nonce( array $actions ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Reading the nonce itself.
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( '' !== $nonce ) {
			foreach ( $actions as $action ) {
				if ( wp_verify_nonce( $nonce, $action ) ) {
					return $action;
				}
			}
		}
		wp_die( esc_html__( 'The link you followed has expired. Reload the page and try again.', 'tessara-site-link-audit' ), '', array( 'response' => 403 ) );
		return '';
	}

	/**
	 * Reject revision and missing posts after authorization.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function require_post( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! ( $post instanceof WP_Post ) || 'revision' === $post->post_type ) {
			wp_die( esc_html__( 'Invalid post.', 'tessara-site-link-audit' ), '', array( 'response' => 400 ) );
		}
	}
}
