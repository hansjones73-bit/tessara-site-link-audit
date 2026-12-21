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

if ( ! defined( 'ABSPATH' ) ) { exit; }

class TSLA_Elementor {

	const META_KEY       = '_elementor_data';
	const MAX_JSON_BYTES = 2097152;

	public function extract_post_links( $links, $post_id ) {
		if ( ! is_array( $links ) ) {
			$links = array();
		}
		$raw = get_post_meta( (int) $post_id, self::META_KEY, true );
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
		wp_send_json_success( array( 'post_id' => $post_id, 'links' => $links ) );
	}

	public function register() {
		add_filter( 'tsla_extract_post_links', array( $this, 'extract_post_links' ), 10, 2 );
		add_action( 'wp_ajax_tsla_elementor_scan', array( $this, 'handle_ajax_scan' ) );
	}
}
