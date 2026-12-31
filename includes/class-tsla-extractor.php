<?php
/**
 * TSLA_Extractor - Extracts links from post content on save.
 * No link checking happens here. Link checks run on our servers; the plugin only does light local work.
 * D-N7: extracted URLs are html_entity_decode-d before wp_parse_url and esc_url_raw.
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( 'ABSPATH' ) || exit;

class TSLA_Extractor {

	public static function init(): void {
		add_action( 'save_post', array( __CLASS__, 'on_save_post' ), 10, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_status_change' ), 10, 3 );
	}

	/**
	 * Extract links from post content and queue them for checking.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 */
	public static function on_save_post( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		// Only published posts are scanned. Private, draft and other unpublished posts are skipped.
		if ( 'publish' !== $post->post_status ) {
			return;
		}
		$content = $post->post_content;
		$urls    = self::extract_urls( $content );
		$urls    = apply_filters( 'tsla_extract_post_links', $urls, $post_id );
		if ( ! is_array( $urls ) ) {
			$urls = array();
		}
		$urls = array_values( array_unique( array_filter( $urls, 'is_string' ) ) );
		if ( empty( $urls ) ) {
			return;
		}
		self::upsert_links( $post_id, $urls );
	}

	/**
	 * Extract all HTTP/HTTPS URLs from HTML content.
	 * D-N7: each captured URL is html_entity_decode-d (ENT_QUOTES|ENT_HTML5, UTF-8)
	 *       and trim()-med BEFORE wp_parse_url and esc_url_raw, so HTML entities like
	 *       &amp; in href values are stored and checked in their decoded form.
	 *
	 * @param  string $html Raw post content.
	 * @return string[]     Unique absolute URLs.
	 */
	public static function extract_urls( string $html ): array {
		$urls = array();
		// href attributes
		if ( preg_match_all( '/href=["\'"]([^"\'"]+)["\'"]/i', $html, $m ) ) {
			foreach ( $m[1] as $u ) {
				$urls[] = $u;
			}
		}
		// src attributes (images, iframes)
		if ( preg_match_all( '/src=["\'"]([^"\'"]+)["\'"]/i', $html, $m ) ) {
			foreach ( $m[1] as $u ) {
				$urls[] = $u;
			}
		}
		$filtered = array();
		foreach ( array_unique( $urls ) as $u ) {
			// D-N7: decode HTML entities before parsing/storing
			$u = trim( html_entity_decode( $u, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( ! preg_match( '/^https?:\/\//i', $u ) ) {
				continue;
			}
			$parsed = wp_parse_url( $u );
			if ( empty( $parsed['host'] ) ) {
				continue;
			}
			$filtered[] = esc_url_raw( $u );
		}
		return array_values( array_unique( $filtered ) );
	}

	/**
	 * Upsert extracted URLs into tsla_links table.
	 *
	 * @param int      $post_id Post ID.
	 * @param string[] $urls    URLs to upsert.
	 */
	private static function upsert_links( int $post_id, array $urls ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'tsla_links';
		foreach ( $urls as $url ) {
			$exists = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE post_id = %d AND url = %s LIMIT 1',
					$table,
					$post_id,
					$url
				)
			);
			if ( null === $exists ) {
				$wpdb->insert(
					$table,
					array(
						'post_id'    => $post_id,
						'url'        => $url,
						'status'     => 'pending',
						'created_at' => current_time( 'mysql' ),
						'updated_at' => current_time( 'mysql' ),
					)
				);
			}
		}
	}

	/**
	 * Handle post status transitions to catch un-publish events.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post object.
	 */
	public static function on_status_change( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( $new_status === $old_status ) {
			return;
		}
		if ( 'publish' === $new_status ) {
			self::on_save_post( $post->ID, $post );
		}
	}

	/**
	 * Register a post for immediate link extraction.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function register_post( int $post_id ): void {
		$post = get_post( $post_id );
		if ( $post instanceof \WP_Post ) {
			self::on_save_post( $post_id, $post );
		}
	}

	/**
	 * Reset or advance the backfill page counter.
	 *
	 * @param int $page Page number to set.
	 */
	public static function backfill_page( int $page = 0 ): void {
		update_option( 'tsla_backfill_page', (string) $page );
	}

	/**
	 * Link rows of one post for one URL.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $url     URL.
	 * @return array[]
	 */
	public static function link_rows( int $post_id, string $url ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin link table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE post_id = %d AND url = %s', $wpdb->prefix . 'tsla_links', $post_id, $url ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			if ( (string) $row['url'] === $url ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/**
	 * Remove the rows of one post for one URL.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $url     URL.
	 */
	private static function drop_rows( int $post_id, string $url ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'tsla_links';
		foreach ( self::link_rows( $post_id, $url ) as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin link table.
			$wpdb->delete( $table, array( 'id' => (int) $row['id'], 'post_id' => $post_id ) );
		}
	}

	/**
	 * Insert one link row.
	 *
	 * @param array $row Row.
	 */
	private static function add_row( array $row ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin link table.
		$wpdb->insert( $wpdb->prefix . 'tsla_links', $row );
	}

	/**
	 * Record a saved link change for this post only.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $url     Old URL.
	 * @param string $new_url Replacement URL or empty.
	 */
	public static function record_change( int $post_id, string $url, string $new_url ): void {
		self::drop_rows( $post_id, $url );
		if ( '' === $new_url ) {
			return;
		}
		self::drop_rows( $post_id, $new_url );
		self::add_row(
			array(
				'post_id'    => $post_id,
				'url'        => $new_url,
				'status'     => 'pending',
				'created_at' => current_time( 'mysql' ),
				'updated_at' => current_time( 'mysql' ),
			)
		);
	}

	/**
	 * Restore the link rows saved before a change.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $url      Old URL.
	 * @param string $new_url  Replacement URL or empty.
	 * @param array  $rows     Saved rows for the old URL.
	 * @param array  $new_rows Saved rows for the replacement URL.
	 */
	public static function restore_change( int $post_id, string $url, string $new_url, array $rows, array $new_rows ): void {
		if ( '' !== $new_url ) {
			self::drop_rows( $post_id, $new_url );
			foreach ( $new_rows as $row ) {
				if ( is_array( $row ) && (int) ( $row['post_id'] ?? 0 ) === $post_id ) {
					self::add_row( $row );
				}
			}
		}
		if ( '' === $url ) {
			return;
		}
		self::drop_rows( $post_id, $url );
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && (int) ( $row['post_id'] ?? 0 ) === $post_id ) {
				self::add_row( $row );
			}
		}
		if ( empty( $rows ) ) {
			self::upsert_links( $post_id, array( $url ) );
		}
	}
}
