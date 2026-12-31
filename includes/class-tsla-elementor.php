<?php
/**
 * Elementor builder support for TSLA. TSLA v1.2 real wiring pass.
 *
 * Changes from base (TSLA-V12-WIRE-PLUGIN-1-V2):
 * - handle_ajax_scan: nonce check BEFORE capability check.
 * - No plan check: the Elementor scan is a local feature available on every plan.
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

class TSLA_Elementor {

	const META_KEY       = '_elementor_data';
	const MAX_JSON_BYTES = 2097152;

	public function extract_post_links( $links, $post_id ) {
		if ( ! is_array( $links ) ) {
			$links = array();
		}
		$post_id = (int) $post_id;
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post || 'publish' !== $post->post_status ) {
			return $links;
		}
		$raw = get_post_meta( $post_id, self::META_KEY, true );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return $links;
		}
		if ( strlen( $raw ) > self::MAX_JSON_BYTES ) {
			return $links;
		}
		$tree = json_decode( $raw, true, 64 );
		if ( ! is_array( $tree ) ) {
			return $links;
		}
		$found = array();
		$this->walk_elements( $tree, $found );
		foreach ( $found as $url ) {
			$clean = esc_url_raw( $url, array( 'http', 'https' ) );
			if ( '' !== $clean && ! in_array( $clean, $links, true ) ) {
				$links[] = $clean;
			}
		}
		return $links;
	}

	private function walk_elements( $nodes, &$found ) {
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			if ( isset( $node['settings'] ) && is_array( $node['settings'] ) ) {
				$this->scan_settings( $node['settings'], $found );
			}
			if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
				$this->walk_elements( $node['elements'], $found );
			}
		}
	}

	private function scan_settings( $settings, &$found ) {
		$link_keys  = array( 'link', 'button_link', 'title_link', 'image_link', 'header_link', 'cta_link' );
		$media_keys = array( 'image', 'background_image', 'background_overlay_image', 'fallback_image' );
		$html_keys  = array( 'editor', 'description', 'text', 'html', 'tab_content', 'accordion_content' );
		foreach ( $settings as $key => $value ) {
			if ( in_array( $key, $link_keys, true ) || in_array( $key, $media_keys, true ) ) {
				if ( is_array( $value ) && isset( $value['url'] ) && is_string( $value['url'] ) ) {
					$found[] = $value['url'];
				}
			} elseif ( in_array( $key, $html_keys, true ) && is_string( $value ) ) {
				if ( preg_match_all( '/(?:href|src)\s*=\s*"([^"]*)"/i', $value, $matches ) ) {
					foreach ( $matches[1] as $url ) {
						$found[] = $url;
					}
				}
			} elseif ( is_array( $value ) ) {
				$this->scan_settings( $value, $found );
			}
		}
	}

	/**
	 * Rewrite link fields and anchors in Elementor JSON.
	 *
	 * @param string $raw Stored JSON.
	 * @param array  $ctx Writer context.
	 * @return string|null Updated JSON, the original when unchanged, or null when invalid.
	 */
	public static function rewrite_data( string $raw, array &$ctx ): ?string {
		if ( strlen( $raw ) > self::MAX_JSON_BYTES ) {
			return null;
		}
		$tree = json_decode( $raw, false, 64 );
		if ( ! is_array( $tree ) || JSON_ERROR_NONE !== json_last_error() ) {
			return null;
		}
		$before = $ctx['count'];
		self::rewrite_elements( $tree, $ctx );
		if ( $ctx['count'] === $before ) {
			return $raw;
		}
		$flags = 0;
		if ( false === strpos( $raw, '\\/' ) && false !== strpos( $raw, '/' ) ) {
			$flags |= JSON_UNESCAPED_SLASHES;
		}
		if ( preg_match( '/[\x80-\xFF]/', $raw ) ) {
			$flags |= JSON_UNESCAPED_UNICODE;
		}
		$json = wp_json_encode( $tree, $flags );
		return is_string( $json ) && strlen( $json ) <= self::MAX_JSON_BYTES ? $json : null;
	}

	/**
	 * Walk Elementor elements.
	 *
	 * @param array $nodes Elements.
	 * @param array $ctx   Context.
	 */
	private static function rewrite_elements( array $nodes, array &$ctx ): void {
		foreach ( $nodes as $node ) {
			if ( ! is_object( $node ) ) {
				continue;
			}
			if ( isset( $node->settings ) && is_object( $node->settings ) ) {
				$type   = isset( $node->widgetType ) && is_string( $node->widgetType ) ? $node->widgetType : '';
				$locked = in_array( $type, array( 'global', 'template' ), true ) || ! empty( $node->templateID );
				self::rewrite_settings( $node->settings, $ctx, $locked );
			}
			if ( isset( $node->elements ) && is_array( $node->elements ) ) {
				self::rewrite_elements( $node->elements, $ctx );
			}
		}
	}

	/**
	 * Rewrite the same link and HTML settings that scan_settings() reads.
	 *
	 * @param object $settings Settings object.
	 * @param array  $ctx      Context.
	 * @param bool   $locked   Whether this widget is a global or template widget.
	 */
	private static function rewrite_settings( object $settings, array &$ctx, bool $locked ): void {
		$link_keys  = array( 'link', 'button_link', 'title_link', 'image_link', 'header_link', 'cta_link' );
		$media_keys = array( 'image', 'background_image', 'background_overlay_image', 'fallback_image' );
		$html_keys  = array( 'editor', 'description', 'text', 'html', 'tab_content', 'accordion_content' );
		$dynamic    = isset( $settings->__dynamic__ ) && is_object( $settings->__dynamic__ ) ? $settings->__dynamic__ : null;
		foreach ( get_object_vars( $settings ) as $key => $value ) {
			$key = (string) $key;
			if ( '__dynamic__' === $key || '__globals__' === $key ) {
				continue;
			}
			$bound = $locked || ( null !== $dynamic && isset( $dynamic->$key ) );
			if ( in_array( $key, $link_keys, true ) || in_array( $key, $media_keys, true ) ) {
				if ( ! is_object( $value ) || ! isset( $value->url ) || ! is_string( $value->url ) || ! TSLA_Content_Writer::same_url( $value->url, $ctx['url'] ) ) {
					continue;
				}
				if ( in_array( $key, $media_keys, true ) ) {
					$ctx['media']++;
				} elseif ( $bound ) {
					$ctx['unsupported']++;
				} else {
					$value->url = 'edit' === $ctx['op'] ? $ctx['new'] : '';
					$ctx['count']++;
				}
			} elseif ( in_array( $key, $html_keys, true ) && is_string( $value ) ) {
				$count   = $ctx['count'];
				$updated = TSLA_Content_Writer::rewrite_html( $value, $ctx );
				if ( $ctx['count'] !== $count ) {
					if ( $bound ) {
						$ctx['unsupported']++;
					} else {
						$settings->$key = $updated;
					}
				}
			} elseif ( is_object( $value ) ) {
				self::rewrite_settings( $value, $ctx, $bound );
			} elseif ( is_array( $value ) ) {
				foreach ( $value as $item ) {
					if ( is_object( $item ) ) {
						self::rewrite_settings( $item, $ctx, $bound );
					}
				}
			}
		}
	}

	/**
	 * Whether every string in the Elementor data passes the kses rules unchanged.
	 *
	 * @param string $raw JSON.
	 * @return bool
	 */
	public static function kses_allows( string $raw ): bool {
		$tree = json_decode( $raw, true, 64 );
		if ( ! is_array( $tree ) ) {
			return false;
		}
		$ok = true;
		array_walk_recursive(
			$tree,
			static function ( $value ) use ( &$ok ) {
				if ( $ok && is_string( $value ) && ( false !== strpos( $value, '<' ) || false !== strpos( $value, '>' ) ) && wp_kses_post( $value ) !== $value ) {
					$ok = false;
				}
			}
		);
		return $ok;
	}

	/**
	 * Clear this post's generated Elementor CSS and cache when Elementor is active.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function clear_cache( int $post_id ): void {
		if ( ! defined( 'ELEMENTOR_VERSION' ) || ! class_exists( '\Elementor\Plugin' ) ) {
			return;
		}
		if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) && method_exists( '\Elementor\Core\Files\CSS\Post', 'create' ) ) {
			$file = \Elementor\Core\Files\CSS\Post::create( $post_id );
			if ( is_object( $file ) && method_exists( $file, 'delete' ) ) {
				$file->delete();
			}
		}
		$plugin = method_exists( '\Elementor\Plugin', 'instance' ) ? \Elementor\Plugin::instance() : null;
		if ( is_object( $plugin ) && isset( $plugin->documents ) && method_exists( $plugin->documents, 'get' ) ) {
			$document = $plugin->documents->get( $post_id );
			if ( is_object( $document ) && method_exists( $document, 'delete_meta' ) ) {
				$document->delete_meta( '_elementor_element_cache' );
			}
		}
	}

	/**
	 * AJAX handler: scan Elementor links for a post.
	 * Nonce check FIRST, then capability check.
	 */
	public function handle_ajax_scan() {
		// NONCE BEFORE CAPABILITY (SPEC req 2 / B21).
		check_ajax_referer( 'tsla_elementor_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'code' => 'forbidden' ), 403 );
		}
		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		if ( $post_id <= 0 ) {
			wp_send_json_error( array( 'code' => 'invalid_post_id' ), 400 );
		}
		$links = apply_filters( 'tsla_extract_post_links', array(), $post_id );
		wp_send_json_success(
			array(
				'post_id' => $post_id,
				'links'   => $links,
			)
		);
	}

	public function register() {
		add_filter( 'tsla_extract_post_links', array( $this, 'extract_post_links' ), 10, 2 );
		add_action( 'wp_ajax_tsla_elementor_scan', array( $this, 'handle_ajax_scan' ) );
	}
}
