<?php
/**
 * TSLA full-history CSV export admin wiring. TSLA v1.2 real wiring pass.
 *
 * Changes from base (TSLA-V12-WIRE-PLUGIN-1-V2):
 * - Reads option tsla_api_url only (never the old base-URL filter approach).
 * - Calls real endpoint {tsla_api_url}/blg/v1/sites/{site_id}/export/full-csv.
 * - Sends real X-Site-Key header plus HMAC signature headers via TSLA_Auth.
 * - Nonce check BEFORE capability check.
 * - Registers the tsla_current_plan provider from stored tsla_plan option (display only).
 * - Plan provider registered once via init(), shared with Elementor and Divi.
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( 'ABSPATH' ) || exit;

class TSLA_Full_CSV_Export {

	const ACTION       = 'tsla_export_full_csv';
	const NONCE_ACTION = 'tsla_export_full_csv_nonce';

	/**
	 * Register admin-post handler and the tsla_current_plan provider.
	 * The plan provider is registered once here and shared by all v1.2 modules.
	 */
	public static function register() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_admin_post' ) );
		// Real tsla_current_plan provider: returns stored tsla_plan (normalized, never from request).
		add_filter( 'tsla_current_plan', array( __CLASS__, 'provide_current_plan' ), 5 );
	}

	/**
	 * Return the stored plan from options, normalized to lowercase.
	 * This is the real provider so paid sites are never treated as free.
	 *
	 * @param mixed $plan  Incoming value from other filters (ignored; we override).
	 * @return string      Normalized plan name e.g. 'pro', 'agency', 'starter', 'free'.
	 */
	public static function provide_current_plan( $plan ) {
		$stored = (string) get_option( 'tsla_plan', 'free' );
		$stored = strtolower( trim( $stored ) );
		return '' !== $stored ? $stored : 'free';
	}

	/**
	 * Whether the current user may export. Capability only; no plan or
	 * license check (Guideline 5). $plan is accepted for backward compatibility
	 * with existing callers and ignored.
	 */
	public static function can_export( $plan = null ) {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Build the signed admin-post URL for the export button.
	 */
	public static function build_export_url( $site_id ) {
		$url = add_query_arg(
			array(
				'action'  => self::ACTION,
				'site_id' => absint( $site_id ),
			),
			admin_url( 'admin-post.php' )
		);
		return wp_nonce_url( $url, self::NONCE_ACTION );
	}

	/**
	 * Sanitize a Content-Disposition filename.
	 */
	public static function sanitize_download_filename( $filename ) {
		$filename = (string) $filename;
		$filename = str_replace( array( "\r", "\n", '"', "'", '/', '\\' ), '', $filename );
		if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,118}$/', $filename )
			|| false !== strpos( $filename, '..' ) ) {
			return 'tsla-history-export.csv';
		}
		return $filename;
	}

	/**
	 * Render the export button (any administrator; no plan check).
	 */
	public static function render_export_button( $site_id, $plan ) {
		if ( ! self::can_export( $plan ) ) {
			return '';
		}
		return '<a class="button" href="' . esc_url( self::build_export_url( $site_id ) ) . '">'
			. esc_html__( 'Export full history (CSV)', 'tessara-site-link-audit' ) . '</a>';
	}

	/**
	 * Handle the admin-post request.
	 * Nonce check FIRST, then capability check (SPEC req 2 & 3).
	 */
	public static function handle_admin_post() {
		// NONCE BEFORE CAPABILITY (B21 / SPEC req 3).
		check_admin_referer( self::NONCE_ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden', 'tessara-site-link-audit' ), '', array( 'response' => 403 ) );
		}

		// Read stored site_id; reject request site_id mismatch.
		$stored_site_id = absint( get_option( 'tsla_site_id', 0 ) );
		$req_site_id    = isset( $_GET['site_id'] ) ? absint( wp_unslash( $_GET['site_id'] ) ) : 0;
		if ( $req_site_id < 1 || $req_site_id !== $stored_site_id ) {
			wp_die( esc_html__( 'Forbidden', 'tessara-site-link-audit' ), '', array( 'response' => 403 ) );
		}

		// Read real options: tsla_api_url, tsla_site_key, tsla_hmac_secret.
		$api_url     = untrailingslashit( (string) get_option( 'tsla_api_url', 'https://api.brokenlinkguard.com' ) );
		$site_key    = (string) get_option( 'tsla_site_key', '' );
		$hmac_secret = (string) get_option( 'tsla_hmac_secret', '' );

		// Fail closed if secrets are empty or api_url is not https.
		if ( '' === $site_key || '' === $hmac_secret
			|| 'https' !== strtolower( (string) wp_parse_url( $api_url, PHP_URL_SCHEME ) ) ) {
			wp_die( esc_html__( 'Export not configured', 'tessara-site-link-audit' ), '', array( 'response' => 503 ) );
		}

		// Build real endpoint: {tsla_api_url}/blg/v1/sites/{site_id}/export/full-csv
		$path = '/blg/v1/sites/' . absint( $stored_site_id ) . '/export/full-csv';
		$url  = $api_url . $path;

		// Sign request using the real TSLA_Auth HMAC scheme:
		// X-Site-Key, X-Timestamp, X-Nonce, X-Signature (over GET method, path, site_key, ts, nonce, body_hash).
		$auth_headers = TSLA_Auth::sign_request( 'GET', $path, $site_key, $hmac_secret, '' );

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'     => 30,
				'redirection' => 0,
				'headers'     => $auth_headers,
			)
		);

		$resp_code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 404 === $resp_code ) {
			self::stream_local_csv( 'tsla-history-export.csv' );
			if ( class_exists( 'TSLA_Exit' ) ) {
				throw new TSLA_Exit( 0 );
			} else {
				exit;
			}
		}
		if ( is_wp_error( $response ) || 200 !== $resp_code ) {
			wp_die( esc_html__( 'Export failed', 'tessara-site-link-audit' ), '', array( 'response' => 502 ) );
		}

		$remote = wp_remote_retrieve_header( $response, 'content-disposition' );
		$name   = self::sanitize_download_filename( self::filename_from_disposition( $remote ) );

		if ( ! headers_sent() ) {
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'Cache-Control: no-store' );
			header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		}
		$body = wp_remote_retrieve_body( $response );
		if ( is_string( $body ) ) {
			echo self::guard_remote_csv( $body ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary/CSV attachment download stream; Content-Type: text/csv + X-Content-Type-Options: nosniff.
		}
		if ( class_exists( 'TSLA_Exit' ) ) {
			throw new TSLA_Exit( 0 );
		} else {
			exit; }
	}

	/**
	 * Escape a CSV cell value and neutralize spreadsheet formula prefixes.
	 *
	 * @param mixed $value Raw cell value.
	 * @return string RFC 4180 safe CSV cell.
	 */
	private static function csv_cell( $value ): string {
		$str = null === $value ? '' : (string) $value;
		if ( '' !== $str && in_array( $str[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$str = "'" . $str;
		}
		return '"' . str_replace( '"', '""', $str ) . '"';
	}

	/**
	 * Parse remote CSV and apply the same formula guard used by the local export.
	 *
	 * @param string $csv Raw CSV body.
	 * @return string Guarded CSV.
	 */
	private static function guard_remote_csv( string $csv ): string {
		$bom = '';
		if ( 0 === strncmp( $csv, "\xEF\xBB\xBF", 3 ) ) {
			$bom = "\xEF\xBB\xBF";
			$csv = substr( $csv, 3 );
		}
		$len    = strlen( $csv );
		$out    = '';
		$row    = array();
		$cell   = '';
		$quoted = false;
		$start  = true;
		$i      = 0;
		$open   = false;
		while ( $i < $len ) {
			$c    = $csv[ $i ];
			$open = true;
			if ( $quoted ) {
				if ( '"' === $c ) {
					if ( $i + 1 < $len && '"' === $csv[ $i + 1 ] ) {
						$cell .= '"';
						$i    += 2;
						continue;
					}
					$quoted = false;
				} else {
					$cell .= $c;
				}
				++$i;
				continue;
			}
			if ( '"' === $c && $start ) {
				$quoted = true;
				$start  = false;
			} elseif ( ',' === $c ) {
				$row[] = self::csv_cell( $cell );
				$cell  = '';
				$start = true;
			} elseif ( "\r" === $c || "\n" === $c ) {
				$row[] = self::csv_cell( $cell );
				$out  .= implode( ',', $row ) . "\r\n";
				$row   = array();
				$cell  = '';
				$start = true;
				$open  = false;
				if ( "\r" === $c && $i + 1 < $len && "\n" === $csv[ $i + 1 ] ) {
					++$i;
				}
			} else {
				$cell .= $c;
				$start = false;
			}
			++$i;
		}
		if ( $open ) {
			$row[] = self::csv_cell( $cell );
			$out  .= implode( ',', $row ) . "\r\n";
		}
		return $bom . $out;
	}

	/**
	 * Stream the local plugin link history table as CSV when the remote export route returns 404.
	 *
	 * @param string $filename Safe download filename.
	 */
	private static function stream_local_csv( string $filename ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'tsla_links';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- On-demand admin CSV export of plugin link table.
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, post_id, url, status, http_code, final_url, last_checked, created_at, updated_at FROM %i ORDER BY id ASC LIMIT %d',
				$table,
				50000
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			$rows = array();
		}
		$safe_name = self::sanitize_download_filename( $filename );
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'Cache-Control: no-store' );
			header( 'Content-Disposition: attachment; filename="' . $safe_name . '"' );
		}
		$cols = array( 'id', 'post_id', 'url', 'status', 'http_code', 'final_url', 'last_checked', 'created_at', 'updated_at' );
		$out  = implode( ',', $cols ) . "\r\n";
		foreach ( $rows as $row ) {
			$line = array();
			foreach ( $cols as $col ) {
				$line[] = self::csv_cell( isset( $row[ $col ] ) ? $row[ $col ] : '' );
			}
			$out .= implode( ',', $line ) . "\r\n";
		}
		echo $out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV attachment download stream; Content-Type: text/csv + X-Content-Type-Options: nosniff.
	}

	private static function filename_from_disposition( $disposition ) {
		$disposition = (string) $disposition;
		if ( preg_match( '/filename="([^"]+)"/', $disposition, $m_ ) ) {
			return $m_[1];
		}
		return 'tsla-history-export.csv';
	}
}
