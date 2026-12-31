<?php
/**
 * WooCommerce broken product/category link scanner helper.
 *
 * Scans post content for links to WooCommerce products and product
 * categories and reports: unpublished (draft/pending/private) products,
 * trashed products, stock-depleted products ('outofstock'), product
 * links that resolve to a 404, missing product-category/attribute terms
 * and broken gallery image URLs. Degrades safely when WooCommerce is
 * not active: register() and the scanner become no-ops.
 *
 * @package tessara-site-link-audit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( 'ABSPATH' ) || exit;

class TSLA_WooCommerce {

	public function register(): void {
		if ( ! self::is_woocommerce_active() ) {
			return; // Degrade safely: WooCommerce not active, register no hooks.
		}
		add_filter( 'tsla_scan_extra_issues', array( $this, 'scan_post_links' ), 10, 2 );
	}

	public static function is_woocommerce_active(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' );
	}

	/**
	 * FU-3: treat only same-site URLs as scannable. Relative URLs count as
	 * same-site; links to external hosts are never flagged.
	 */
	public static function is_same_site_url( string $url ): bool {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' === $host ) {
			return true; // Relative URL: same-site.
		}
		$home_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		return strtolower( $host ) === $home_host;
	}

	public function scan_post_links( array $issues, int $post_id ): array {
		if ( ! self::is_woocommerce_active() ) {
			return $issues;
		}
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post || 'publish' !== $post->post_status ) {
			return $issues;
		}
		foreach ( self::extract_urls( (string) $post->post_content ) as $url ) {
			$issue = self::check_url( $url );
			if ( null !== $issue ) {
				$issues[] = $issue;
			}
		}
		return $issues;
	}

	public static function extract_urls( string $html ): array {
		$urls = array();
		if ( preg_match_all( '/(?:href|src)\s*=\s*["\']([^"\']+)["\']/i', $html, $m ) ) {
			foreach ( $m[1] as $raw ) {
				$url = esc_url_raw( trim( (string) $raw ) );
				if ( '' !== $url ) {
					$urls[] = $url;
				}
			}
		}
		return array_values( array_unique( $urls ) );
	}

	public static function check_url( string $url ): ?array {
		// esc_url_raw() alone keeps percent-encoded octets; sanitize_text_field() would delete them.
		$url = esc_url_raw( $url );
		if ( '' === $url ) {
			return null;
		}
		$term_issue = self::check_term_url( $url );
		if ( null !== $term_issue ) {
			return $term_issue;
		}
		$post_id = url_to_postid( $url );
		if ( 0 === $post_id ) {
			if ( self::looks_like_product_url( $url ) ) {
				return self::issue( $url, 'product-404', 404, __( 'Product link resolves to a 404 (no product found).', 'tessara-site-link-audit' ) );
			}
			return null;
		}
		if ( 'product' !== get_post_type( $post_id ) ) {
			return null; // FU-3: status checks apply to products only.
		}
		$status = (string) get_post_status( $post_id );
		if ( 'trash' === $status ) {
			return self::issue( $url, 'product-trashed', 410, __( 'Linked product is in the trash.', 'tessara-site-link-audit' ) );
		}
		if ( in_array( $status, array( 'draft', 'pending', 'private' ), true ) ) {
			return self::issue( $url, 'product-unpublished', 404, __( 'Linked product is unpublished (draft, pending or private).', 'tessara-site-link-audit' ) );
		}
		if ( 'product' === get_post_type( $post_id ) ) {
			$product = wc_get_product( $post_id );
			if ( $product && 'outofstock' === $product->get_stock_status() ) {
				return self::issue( $url, 'product-outofstock', 200, __( 'Linked product is currently not purchasable (stock depleted).', 'tessara-site-link-audit' ) );
			}
			if ( array() !== self::broken_gallery_ids( $product ) ) {
				return self::issue( $url, 'broken-gallery-url', 404, __( 'Product gallery contains broken image attachments.', 'tessara-site-link-audit' ) );
			}
		}
		return null;
	}

	public static function check_term_url( string $url ): ?array {
		if ( ! self::is_same_site_url( $url ) ) {
			return null; // FU-3: external hosts are out of scope.
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( preg_match( '#/product-category/([^/]+)/?#', $path, $m ) ) {
			$term = get_term_by( 'slug', sanitize_title( $m[1] ), 'product_cat' );
			if ( ! $term ) {
				return self::issue( $url, 'category-404', 404, __( 'Product category link resolves to a 404 (missing term).', 'tessara-site-link-audit' ) );
			}
		}
		if ( preg_match( '#/pa_([^/]+)/([^/]+)/?#', $path, $m ) ) {
			$tax  = 'pa_' . sanitize_key( $m[1] );
			$term = get_term_by( 'slug', sanitize_title( $m[2] ), $tax );
			if ( ! $term ) {
				return self::issue( $url, 'attribute-404', 404, __( 'Product attribute link resolves to a 404 (missing term).', 'tessara-site-link-audit' ) );
			}
		}
		return null;
	}

	public static function looks_like_product_url( string $url ): bool {
		if ( ! self::is_same_site_url( $url ) ) {
			return false; // FU-3: external /product/ links are not ours.
		}
		$path  = strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$query = strtolower( (string) wp_parse_url( $url, PHP_URL_QUERY ) );
		return ( false !== strpos( $path, '/product/' ) ) || ( false !== strpos( $query, 'post_type=product' ) );
	}

	private static function broken_gallery_ids( $product ): array {
		$broken = array();
		if ( ! $product || ! method_exists( $product, 'get_gallery_image_ids' ) ) {
			return $broken;
		}
		foreach ( (array) $product->get_gallery_image_ids() as $att_id ) {
			if ( ! wp_get_attachment_url( (int) $att_id ) ) {
				$broken[] = (int) $att_id;
			}
		}
		return $broken;
	}

	private static function issue( string $url, string $code, int $http, string $message ): array {
		return array(
			'url'     => esc_url_raw( $url ),
			'code'    => sanitize_key( $code ),
			'http'    => $http,
			'message' => esc_html( $message ),
		);
	}
}
