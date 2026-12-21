<?php
/**
 * TSLA pre-customer hardening helpers for the WordPress plugin side.
 *
 * - update_option_no_autoload(): plugin options are written with
 *   autoload=no to avoid alloptions bloat on every front-end request.
 * - staging detection via wp_get_environment_type() plus host checks.
 * - WooCommerce sensitive path exclusion for pre-scan.
 *
 * No eval, no shell, no unserialization of untrusted input.
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( "ABSPATH" ) || exit;

if ( ! class_exists( "TSLA_Hardening" ) ) {

	class TSLA_Hardening {

		/**
		 * Write an option with autoload disabled.
		 */
		public static function update_option_no_autoload( $name, $value ) {
			$clean_name = sanitize_text_field( (string) $name );
			if ( "" === $clean_name ) {
				return false;
			}
			return update_option( $clean_name, $value, false );
		}

		/**
		 * True when the current environment or site host looks like staging.
		 */
		public static function is_staging_environment( $site_url ) {
			$environment = function_exists( "wp_get_environment_type" ) ? wp_get_environment_type() : "production";
			if ( in_array( strtolower( (string) $environment ), array( "local", "development", "staging" ), true ) ) {
				return true;
			}
			$clean_url = esc_url_raw( (string) $site_url );
			$host      = strtolower( (string) wp_parse_url( $clean_url, PHP_URL_HOST ) );
			if ( "" === $host ) {
				return true;
			}
			$suffixes = array( ".local", ".test", ".invalid", ".localhost", ".wpenginepowered.com" );
			foreach ( $suffixes as $suffix ) {
				if ( substr( $host, -strlen( $suffix ) ) === $suffix ) {
					return true;
				}
			}
			$prefixes = array( "staging.", "dev.", "stage." );
			foreach ( $prefixes as $prefix ) {
				if ( 0 === strpos( $host, $prefix ) ) {
					return true;
				}
			}
			if ( "localhost" === $host || "wpenginepowered.com" === $host ) {
				return true;
			}
			return false;
		}

		/**
		 * True when a URL path is a stateful WooCommerce endpoint.
		 */
		public static function is_woocommerce_sensitive_path( $path ) {
			$clean_path = strtolower( (string) $path );
			$segments   = array( "/cart", "/checkout", "/my-account", "/wc-api", "/wc-ajax", "/order-pay", "/lost-password" );
			foreach ( $segments as $segment ) {
				if ( false !== strpos( "/" . trim( $clean_path, "/" ) . "/", $segment . "/" ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Escape a notice message for safe admin output.
		 */
		public static function render_notice( $message ) {
			return esc_html( sanitize_text_field( (string) $message ) );
		}
	}
}
