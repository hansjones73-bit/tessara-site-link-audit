<?php
/**
 * Safe 1-click 301 redirect manager for Tessara Site Link Audit.
 *
 * Redirects are applied on template_redirect with HTTP status 301.
 * Targets are limited to same-site hosts (filterable allowlist) or
 * validated http/https URLs; javascript:, data: and protocol-relative
 * targets are rejected. Loop prevention blocks self-redirects and
 * redirect cycles. wp_safe_redirect() prevents open redirects. Every
 * add / delete / undo action requires manage_options plus a nonce
 * (check_admin_referer). All DB access goes through $wpdb->prepare.
 *
 * @package tessara-site-link-audit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( 'ABSPATH' ) || exit;

class TSLA_Redirects {

	const MAX_CHAIN   = 5;
	const UNDO_OPTION = 'tsla_last_deleted_redirect';

	public function register(): void {
		add_action( 'template_redirect', array( $this, 'maybe_redirect' ), 1 );
		add_action( 'admin_post_tsla_add_redirect', array( $this, 'handle_add' ) );
		add_action( 'admin_post_tsla_delete_redirect', array( $this, 'handle_delete' ) );
		add_action( 'admin_post_tsla_undo_delete', array( $this, 'handle_undo_delete' ) );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'tsla_redirects';
	}

	public static function install(): void {
		global $wpdb;
		$table           = self::table();
		$charset_collate = $wpdb->get_charset_collate();
		// dbDelta() formatting: no IF NOT EXISTS, one field per line, two spaces after PRIMARY KEY.
		$sql  = "CREATE TABLE {$table} (\n";
		$sql .= "id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,\n";
		$sql .= "source_path VARCHAR(255) NOT NULL,\n";
		$sql .= "target_url TEXT NOT NULL,\n";
		$sql .= "status VARCHAR(16) NOT NULL DEFAULT 'active',\n";
		$sql .= "created_at DATETIME NOT NULL,\n";
		$sql .= "PRIMARY KEY  (id),\n";
		$sql .= "KEY source_path (source_path)\n";
		$sql .= ") {$charset_collate};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	const SCHEMA_VERSION = '1';
	const SCHEMA_OPTION  = 'tsla_redirects_schema_version';

	/**
	 * Install or upgrade the redirects table when the stored schema version
	 * differs (covers plugin upgrades where the activation hook never fires).
	 */
	public static function maybe_upgrade(): void {
		if ( (string) get_option( self::SCHEMA_OPTION, '' ) === self::SCHEMA_VERSION ) {
			return;
		}
		self::install();
		update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
	}

	public function maybe_redirect(): void {
		if ( is_admin() ) {
			return;
		}
		// Keep percent-encoding so /my%20file matches the stored source path (sanitize_text_field() deletes %XX).
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by self::sanitize_path(), which Plugin Check does not recognize; the path is only a prepared-query lookup key.
		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? self::sanitize_path( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = self::normalize_path( $uri );
		if ( '' === $path ) {
			return;
		}
		$target = $this->resolve_target( $path );
		if ( '' === $target ) {
			return;
		}
		wp_safe_redirect( esc_url_raw( $target ), 301 ); // 301 permanent; wp_safe_redirect blocks open redirects.
		exit;
	}

	/**
	 * Follow the redirect chain with a visited set (loop prevention):
	 * self-redirects and redirect cycles return '' and nothing happens.
	 */
	public function resolve_target( string $path ): string {
		$visited = array( $path => true );
		$current = $path;
		$target  = '';
		for ( $i = 0; $i < self::MAX_CHAIN; $i++ ) {
			$row = $this->lookup( $current );
			if ( null === $row ) {
				break;
			}
			$candidate = self::validate_target( $row, $current );
			if ( '' === $candidate ) {
				return '';
			}
			$next = self::site_path( $candidate );
			if ( '' === $next ) {
				return $candidate; // External validated target ends the chain.
			}
			if ( isset( $visited[ $next ] ) ) {
				return ''; // Redirect loop detected: refuse to redirect.
			}
			$visited[ $next ] = true;
			$target           = $candidate;
			$current          = $next;
		}
		return $target;
	}

	private function lookup( string $path ): ?string {
		global $wpdb;
		$table = self::table();
		$val   = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT target_url FROM %i WHERE source_path = %s AND status = %s LIMIT 1',
				$table,
				$path,
				'active'
			)
		);
		return null === $val ? null : (string) $val;
	}

	/**
	 * Sanitize a request path or redirect source path while keeping percent-encoded octets.
	 * A value without a leading slash or scheme gets a leading slash first, so esc_url_raw()
	 * does not prepend "http://". esc_url_raw() keeps percent-encoded sequences such as %20
	 * (which sanitize_text_field() deletes) and drops unsafe characters. Non-string input
	 * (for example an array) returns ''.
	 *
	 * @param mixed $value Raw path.
	 * @return string
	 */
	public static function sanitize_path( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		if ( '/' !== $value[0] && '' === (string) wp_parse_url( $value, PHP_URL_SCHEME ) ) {
			$value = '/' . $value;
		}
		return esc_url_raw( $value );
	}

	public static function normalize_path( string $uri ): string {
		if ( '' === $uri ) {
			return '';
		}
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( '' === $path ) {
			return '';
		}
		$path = '/' . ltrim( $path, '/' );
		$trim = rtrim( $path, '/' );
		return '' === $trim ? '/' : $trim;
	}

	/**
	 * Map a validated URL back to a same-site path, or '' for external hosts.
	 */
	public static function site_path( string $url ): string {
		$home_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$parts     = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		if ( ! empty( $parts['host'] ) && strtolower( (string) $parts['host'] ) !== $home_host ) {
			return '';
		}
		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		$path = '/' . ltrim( $path, '/' );
		$trim = rtrim( $path, '/' );
		return '' === $trim ? '/' : $trim;
	}

	/**
	 * Validate a redirect target. Returns the full validated URL or ''.
	 * Allowlist: same-site host by default, filterable via tsla_redirect_allowed_hosts.
	 * Rejects javascript:, data:, protocol-relative and non-http(s) schemes,
	 * and self-redirects (loop prevention).
	 */
	public static function validate_target( string $target, string $source_path = '' ): string {
		$target = trim( $target );
		if ( '' === $target ) {
			return '';
		}
		if ( 0 === strpos( $target, '//' ) ) {
			return ''; // Reject protocol-relative targets.
		}
		$parts = wp_parse_url( $target );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		if ( ! empty( $parts['scheme'] ) ) {
			$scheme = strtolower( (string) $parts['scheme'] );
			if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
				return ''; // Rejects javascript:, data: and every other scheme.
			}
			if ( empty( $parts['host'] ) ) {
				return '';
			}
			$home_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
			$allowed   = apply_filters( 'tsla_redirect_allowed_hosts', array( $home_host ) );
			$allowed   = array_map( 'strtolower', array_filter( (array) $allowed, 'is_string' ) );
			if ( ! in_array( strtolower( (string) $parts['host'] ), $allowed, true ) ) {
				return ''; // Host not on the allowlist.
			}
			$full = $target;
		} else {
			if ( '/' !== $target[0] ) {
				return ''; // Relative targets must be site-absolute paths.
			}
			$full = home_url( $target );
		}
		if ( '' !== $source_path && self::site_path( $full ) === $source_path ) {
			return ''; // Self-redirect: loop prevention.
		}
		return $full;
	}

	public function handle_add(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage redirects.', 'tessara-site-link-audit' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'tsla_add_redirect' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by self::sanitize_path(), which Plugin Check does not recognize; the path is stored and matched exactly.
		$source_in = isset( $_POST['tsla_source'] ) ? wp_unslash( $_POST['tsla_source'] ) : '';
		$source    = is_string( $source_in ) ? self::sanitize_path( $source_in ) : '';
		// Only a string target is accepted; an array (or other non-string) value is treated as empty
		// so esc_url_raw() never receives a non-string.
		$target     = '';
		$raw_target = wp_unslash( filter_input( INPUT_POST, 'tsla_target' ) ?? '' );
		if ( is_string( $raw_target ) ) {
			$target = esc_url_raw( trim( $raw_target ) );
		}
		$source = '/' . ltrim( $source, '/' );
		$trim   = rtrim( $source, '/' );
		$source = '' === $trim ? '/' : $trim;
		$valid  = self::validate_target( $target, $source );
		if ( '/' === $source || '' === $valid ) {
			$this->back( 'invalid' );
		}
		global $wpdb;
		$table = self::table();
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (source_path, target_url, status, created_at) VALUES (%s, %s, %s, %s)',
				$table,
				$source,
				$valid,
				'active',
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		$this->back( 'added' );
	}

	/**
	 * Reversible delete: the removed row is kept in an option so
	 * handle_undo_delete() can restore it (undo).
	 */
	public function handle_delete(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage redirects.', 'tessara-site-link-audit' ), '', array( 'response' => 403 ) );
		}
		$id = isset( $_GET['tsla_id'] ) ? absint( wp_unslash( $_GET['tsla_id'] ) ) : 0;
		check_admin_referer( 'tsla_delete_redirect_' . $id );
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, source_path, target_url, status, created_at FROM %i WHERE id = %d',
				$table,
				$id
			),
			ARRAY_A
		);
		if ( $row ) {
			update_option( self::UNDO_OPTION, $row, false );
			$wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE id = %d',
					$table,
					$id
				)
			);
		}
		$this->back( 'deleted' );
	}

	public function handle_undo_delete(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage redirects.', 'tessara-site-link-audit' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'tsla_undo_delete' );
		$row = get_option( self::UNDO_OPTION, null );
		if ( is_array( $row ) && isset( $row['source_path'], $row['target_url'] ) ) {
			$source = self::sanitize_path( (string) $row['source_path'] );
			// FU-3: re-validate the stored target before restoring it (undo).
			$valid = self::validate_target( (string) $row['target_url'], $source );
			if ( '' === $valid ) {
				delete_option( self::UNDO_OPTION );
				$this->back( 'invalid' );
			}
			global $wpdb;
			$table = self::table();
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (source_path, target_url, status, created_at) VALUES (%s, %s, %s, %s)',
					$table,
					$source,
					esc_url_raw( $valid ),
					'active',
					gmdate( 'Y-m-d H:i:s' )
				)
			);
			delete_option( self::UNDO_OPTION );
		}
		$this->back( 'restored' );
	}

	private function back( string $msg ): void {
		$url = add_query_arg( 'tsla_msg', rawurlencode( sanitize_key( $msg ) ), admin_url( 'admin.php?page=tsla-redirects' ) );
		wp_safe_redirect( esc_url_raw( $url ) );
		exit;
	}
}
