<?php
/**
 * TSLA_Auth - HMAC-SHA256 v2 request signing for scanner API calls.
 * Binds method, path, site_key, body hash, timestamp, nonce.
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( 'ABSPATH' ) || exit;

class TSLA_Auth {

    /**
     * Sign a request and return the auth headers.
     *
     * @param string $method   HTTP method (POST|GET).
     * @param string $path     Request path e.g. /api/v1/submit.
     * @param string $site_key Site key.
     * @param string $secret   HMAC secret.
     * @param string $body     Raw request body.
     * @return array           Headers array.
     */
    public static function sign_request(
        string $method,
        string $path,
        string $site_key,
        string $secret,
        string $body = ''
    ): array {
        $timestamp  = time();
        $nonce      = bin2hex( random_bytes( 8 ) );
        $body_hash  = hash( 'sha256', $body );
        $canonical  = implode( "\n", [
            strtoupper( $method ),
            $path,
            $site_key,
            (string) $timestamp,
            $nonce,
            $body_hash,
        ] );
        $signature = hash_hmac( 'sha256', $canonical, $secret );
        return [
            'X-Site-Key'  => $site_key,
            'X-Timestamp' => (string) $timestamp,
            'X-Nonce'     => $nonce,
            'X-Signature' => $signature,
        ];
    }

    /**
     * Verify an incoming request signature.
     *
     * @param string $method     HTTP method.
     * @param string $path       Request path.
     * @param string $site_key   Site key from header.
     * @param string $secret     Stored secret.
     * @param string $body       Raw request body.
     * @param string $timestamp  Timestamp from header.
     * @param string $nonce      Nonce from header.
     * @param string $signature  Signature from header.
     * @param int    $window     Acceptable clock skew in seconds.
     * @return bool
     */
    public static function verify_request(
        string $method,
        string $path,
        string $site_key,
        string $secret,
        string $body,
        string $timestamp,
        string $nonce,
        string $signature,
        int    $window = 300
    ): bool {
        $ts = (int) $timestamp;
        $now = time();
        if ( abs( $now - $ts ) > $window ) {
            return false;
        }
        $body_hash = hash( 'sha256', $body );
        $canonical = implode( "\n", [
            strtoupper( $method ),
            $path,
            $site_key,
            (string) $ts,
            $nonce,
            $body_hash,
        ] );
        $expected = hash_hmac( 'sha256', $canonical, $secret );
        return hash_equals( $expected, $signature );
    }
}
