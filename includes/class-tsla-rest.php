<?php
/**
 * TSLA_Rest - REST API endpoints for scanner result callbacks, ownership verification and key rotation.
 * M2-R4: check_auth rejects replayed nonces via get_transient/set_transient
 *         (key = sha256(key_hash + "|" + nonce), TTL 1h).
 * D-2:   Accepts X-BLG-Key-Hash (sha256 of site key) for HMAC-signed callbacks.
 *         Canonical for key-hash path uses the hash as the key field.
 * R6C:   FA-06 adds /verify (challenge-echo ownership proof).
 *         authenticate() extracted from check_auth to serve both /result and /verify;
 *         both canonical-path expressions use the $route argument.
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */
defined( "ABSPATH" ) || exit;

class TSLA_Rest {
    private const NS     = "tsla/v1";
    private const ROUTE  = "/result";
    const ROUTE_VERIFY   = "/verify";
    private const ROTATE = "/rotate-key";

    public static function init(): void {
        add_action( "rest_api_init", [ __CLASS__, "register_routes" ] );
    }

    public static function register_routes(): void {
        /**
         * /verify — challenge-echo ownership proof (R6C FA-06).
         * Registered before /result so WordPress matches it first.
         */
        register_rest_route(
            "tsla/v1", "/verify",
            [
                "methods"             => WP_REST_Server::CREATABLE,
                "callback"            => [ __CLASS__, "handle_verify" ],
                "permission_callback" => [ __CLASS__, "check_verify_auth" ],
            ]
        );
        register_rest_route(
            "tsla/v1", "/result",
            [
                "methods"             => WP_REST_Server::CREATABLE,
                "callback"            => [ __CLASS__, "handle_result" ],
                "permission_callback" => [ __CLASS__, "check_auth" ],
                "args"                => [
                    "url"       => [ "type" => "string", "required" => true,  "sanitize_callback" => "esc_url_raw" ],
                    "status"    => [ "type" => "string", "required" => true,  "sanitize_callback" => "sanitize_text_field",
                                     "enum" => [ "ok", "broken", "warning", "blocked" ] ],
                    "http_code" => [ "type" => "integer", "required" => false ],
                    "final_url" => [ "type" => "string",  "required" => false, "sanitize_callback" => "esc_url_raw" ],
                ],
            ]
        );
        register_rest_route(
            self::NS, self::ROTATE,
            [
                "methods"             => WP_REST_Server::CREATABLE,
                "callback"            => [ __CLASS__, "handle_rotate" ],
                "permission_callback" => [ __CLASS__, "check_rotate_perm" ],
            ]
        );
    }

    /**
     * Common HMAC authentication (R6C: extracted from check_auth for /verify re-use).
     * M2-R4: reject replayed nonces (get_transient before accepting; set_transient after).
     * D-2:   Accepts X-BLG-Key-Hash (sha256 of site key).
     *
     * @param \WP_REST_Request $request
     * @param string           $route   e.g. self::ROUTE ("/result") or self::ROUTE_VERIFY ("/verify")
     * @return true|\WP_Error
     */
    private static function authenticate( \WP_REST_Request $request, $route ) {
        $timestamp       = $request->get_header( "x_timestamp" );
        $nonce           = $request->get_header( "x_nonce" );
        $signature       = $request->get_header( "x_signature" );
        $key_hash        = $request->get_header( "x_blg_key_hash" );
        $site_key_header = $request->get_header( "x_site_key" );

        $secret = get_option( "tsla_hmac_secret", "" );
        if ( empty( $secret ) ) {
            return new \WP_Error( "tsla_unauthorized", "Secret not configured", [ "status" => 401 ] );
        }

        $body = $request->get_body();

        // --- D-2 new path: X-BLG-Key-Hash ---
        if ( ! empty( $key_hash ) ) {
            if ( empty( $timestamp ) || empty( $nonce ) || empty( $signature ) ) {
                return new \WP_Error( "tsla_unauthorized", "Missing auth headers", [ "status" => 401 ] );
            }
            $stored_site_key = get_option( "tsla_site_key", "" );
            if ( empty( $stored_site_key ) ) {
                return new \WP_Error( "tsla_unauthorized", "Site key not configured", [ "status" => 401 ] );
            }
            // Verify key hash matches stored site key
            if ( ! hash_equals( hash( "sha256", $stored_site_key ), $key_hash ) ) {
                return new \WP_Error( "tsla_unauthorized", "Invalid key hash", [ "status" => 401 ] );
            }
            // Canonical uses key_hash as the key field; $route makes the path unique per endpoint
            $ok = TSLA_Auth::verify_request(
                "POST",
                "/wp-json/" . self::NS . $route,
                $key_hash, $secret, $body, $timestamp, $nonce, $signature
            );
            if ( ! $ok ) {
                return new \WP_Error( "tsla_unauthorized", "Signature mismatch", [ "status" => 401 ] );
            }
            // Nonce replay check using key_hash as identity (M2-R4)
            $nonce_key = "tsla_nonce_" . hash( "sha256", $key_hash . "|" . $nonce );
            if ( get_transient( $nonce_key ) !== false ) {
                return new \WP_Error( "tsla_replay", "Nonce already used", [ "status" => 401 ] );
            }
            set_transient( $nonce_key, 1, HOUR_IN_SECONDS );
            return true;
        }

        // --- Legacy path: X-Site-Key ---
        if ( empty( $site_key_header ) || empty( $timestamp ) || empty( $nonce ) || empty( $signature ) ) {
            return new \WP_Error( "tsla_unauthorized", "Missing auth headers", [ "status" => 401 ] );
        }

        $stored_site_key = get_option( "tsla_site_key", "" );
        if ( empty( $stored_site_key ) || ! hash_equals( $stored_site_key, $site_key_header ) ) {
            return new \WP_Error( "tsla_unauthorized", "Invalid site key", [ "status" => 401 ] );
        }

        $ok = TSLA_Auth::verify_request(
            "POST",
            "/wp-json/" . self::NS . $route,
            $site_key_header, $secret, $body, $timestamp, $nonce, $signature
        );

        if ( ! $ok ) {
            return new \WP_Error( "tsla_unauthorized", "Signature mismatch", [ "status" => 401 ] );
        }

        // M2-R4: nonce replay check (after signature verified)
        $nonce_key = "tsla_nonce_" . hash( "sha256", $site_key_header . "|" . $nonce );
        if ( get_transient( $nonce_key ) !== false ) {
            return new \WP_Error( "tsla_replay", "Nonce already used", [ "status" => 401 ] );
        }
        set_transient( $nonce_key, 1, HOUR_IN_SECONDS );

        return true;
    }

    /**
     * Permission callback for /result.
     */
    public static function check_auth( \WP_REST_Request $request ) {
        return self::authenticate( $request, self::ROUTE );
    }

    /**
     * Permission callback for /verify (R6C FA-06).
     */
    public static function check_verify_auth( \WP_REST_Request $request ) {
        return self::authenticate( $request, self::ROUTE_VERIFY );
    }

    public static function check_rotate_perm( \WP_REST_Request $request ) {
        if ( ! current_user_can( "manage_options" ) ) {
            return new \WP_Error( "tsla_forbidden", "Admin only", [ "status" => 403 ] );
        }
        return true;
    }

    public static function handle_result( \WP_REST_Request $request ) {
        global $wpdb;
        $url       = $request->get_param( "url" );
        $status    = $request->get_param( "status" );
        $http_code = $request->get_param( "http_code" );
        $final_url = $request->get_param( "final_url" );
        $table = $wpdb->prefix . "tsla_links";
        $wpdb->update(
            $table,
            [
                "status"       => $status,
                "http_code"    => $http_code,
                "final_url"    => $final_url,
                "last_checked" => current_time( "mysql" ),
                "updated_at"   => current_time( "mysql" ),
            ],
            [ "url" => $url ]
        );
        return rest_ensure_response( [ "updated" => true ] );
    }

    /**
     * Handle /verify: challenge-echo ownership proof (R6C FA-06).
     * Validates the challenge then returns HMAC-SHA256(secret, challenge).
     * No database write; never puts the secret in the response.
     *
     * @param \WP_REST_Request $request
     * @return array|\WP_Error
     */
    public static function handle_verify( \WP_REST_Request $request ) {
        $challenge = $request->get_param( "challenge" );

        // Validate: hex string, 32–64 chars
        if ( ! is_string( $challenge ) || ! preg_match( '/^[0-9a-f]{32,64}$/', $challenge ) ) {
            return new \WP_Error( "tsla_bad_challenge", "Bad challenge", [ "status" => 400 ] );
        }

        $secret = get_option( "tsla_hmac_secret", "" );
        if ( empty( $secret ) ) {
            return new \WP_Error( "tsla_key_missing", "Secret not configured", [ "status" => 500 ] );
        }

        $echo = hash_hmac( "sha256", $challenge, $secret );

        return rest_ensure_response( [
            "ok"   => true,
            "echo" => $echo,
        ] );
    }

    public static function handle_rotate( \WP_REST_Request $request ) {
        // A2-05: delegate to TSLA_Admin::perform_rotation()
        $result = TSLA_Admin::perform_rotation();
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        return rest_ensure_response( [ "rotated" => true ] );
    }
}
