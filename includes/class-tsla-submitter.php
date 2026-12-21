<?php
/**
 * TSLA_Submitter - Sends queued URLs to the off-server scanner API.
 * No link checking happens in WP. Link checks run on our servers; the plugin only does light local work.
 * D-2: After submit step, always pull results from /api/v1/results (pull_results).
 * D-N4: submit_batch() returns ['result'=><code>,'http'=><int>]; Scan Now shows the real result.
 * D-N6: map_status() maps redirect_ok->ok, dns_error/dns_nxdomain->broken.
 * FA-14: parse_quota_body() validates the quota_exceeded 429 body; sets tsla_quota_notice transient.
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( 'ABSPATH' ) || exit;

class TSLA_Submitter {

    private const BATCH_SIZE = 50;
    private const API_PATH   = '/api/v1/submit';
    private const PULL_PATH  = '/api/v1/results';
    private const PULL_PAGE  = 500; // server page size for /api/v1/results

    public static function init(): void {
        add_action( 'tsla_submit_batch', [ __CLASS__, 'submit_batch' ] );
    }

    /**
     * D-N6: Map raw API status to canonical plugin status.
     *
     * @param mixed $raw Raw status from API response.
     * @return string One of 'ok', 'broken', 'warning', 'blocked'.
     * Notable mappings: redirect_ok => ok, dns_error => broken, dns_nxdomain => broken.
     */
    private static function map_status( $raw ): string {
        if ( ! is_string( $raw ) ) {
            return 'warning';
        }
        $map = [
            'ok'                => 'ok',
            'redirect_ok'       => 'ok',
            'broken'            => 'broken',
            'dns_error'         => 'broken',
            'dns_nxdomain'      => 'broken',
            'timeout'           => 'warning',
            'tls_error'         => 'warning',
            'unknown'           => 'warning',
            'warning'           => 'warning',
            'blocked'           => 'blocked',
            'blocked_unverified' => 'blocked',
            'ssrf_blocked'      => 'blocked',
        ];
        return $map[ $raw ] ?? 'warning';
    }

    /**
     * FA-14: Parse a quota / limit 429 body from /api/v1/submit or /api/v1/provision.
     * Returns null unless the body is JSON with a recognised error code.
     * v1.0.2: error field is the reason directly (monthly_limit, daily_limit,
     *   link_limit, site_limit).  No quota_exceeded wrapper any more.
     * Returns a normalised array with keys: reason, plan, used, limit, resets_at, upgrade_url.
     *
     * @param string $body Raw response body.
     * @return array|null Normalised quota data or null.
     */
    public static function parse_quota_body( string $body ): ?array {
        $decoded = json_decode( $body, true );
        if ( ! is_array( $decoded ) ) {
            return null;
        }
        $error = $decoded['error'] ?? '';
        $valid_errors = [ 'monthly_limit', 'daily_limit', 'link_limit', 'site_limit', 'quota_exceeded' ];
        if ( ! in_array( $error, $valid_errors, true ) ) {
            return null;
        }
        // v1.0.2: error IS the reason; quota_exceeded keeps its reason when that is site_limit (A4), else falls back to monthly_limit.
        $reason = ( 'quota_exceeded' === $error ) ? ( ( 'site_limit' === ( $decoded['reason'] ?? '' ) ) ? 'site_limit' : 'monthly_limit' ) : $error;
        $raw_plan = sanitize_key( (string) ( $decoded['plan'] ?? 'free' ) );
        $plan     = substr( $raw_plan, 0, 20 );
        if ( '' === $plan ) {
            $plan = 'free';
        }
        $used      = absint( $decoded['used']      ?? 0 );
        $limit     = absint( $decoded['limit']     ?? 0 );
        $resets_at = sanitize_text_field( (string) ( $decoded['resets_at'] ?? '' ) );
        $resets_at = substr( $resets_at, 0, 40 );
        // v1.0.1 S-2g: no external upgrade URL any more; the key stays with ''. A4: 'counts' is true only when plan, used and limit were all sent.
        $upgrade_url = '';
        return compact( 'reason', 'plan', 'used', 'limit', 'resets_at', 'upgrade_url' ) + array( 'counts' => isset( $decoded['plan'], $decoded['used'], $decoded['limit'] ) );
    }

    /**
     * Submit a batch of pending URLs to the scanner API, then pull results.
     * D-N4: Returns ['result'=><code>, 'http'=><int>] where code is one of:
     *   not_connected, nothing_pending, submitted, request_failed,
     *   quota_exceeded, rate_limited, http_error.
     * D-2: Does NOT return early on empty URLs; always calls pull_results after submit.
     * The cron hook ignores the return value.
     *
     * @return array{result:string, http:int}
     */
    public static function submit_batch(): array {
        $site_key = get_option( 'tsla_site_key', '' );
        $secret   = get_option( 'tsla_hmac_secret', '' );
        $api_url  = get_option( 'tsla_api_url', '' );

        if ( empty( $site_key ) || empty( $secret ) || empty( $api_url ) ) {
            // D-2: skip pull when not connected
            return [ 'result' => 'not_connected', 'http' => 0 ];
        }

        $urls   = self::get_pending_urls();
        // V3-B3: private or local URLs are marked 'skipped' locally and never sent, so they
        // leave the pending set and cannot stall get_pending_urls() (LIMIT 50) or keep
        // the first-scan notice and the 60 second reschedule alive.
        for ( $pass = 0; $pass < 20 && ! empty( $urls ); $pass++ ) {
            $unsafe = array_values( array_filter( $urls, static function ( $u ) {
                return ! self::is_safe_external_url( (string) $u );
            } ) );
            if ( empty( $unsafe ) ) {
                break;
            }
            self::mark_skipped( $unsafe );
            $urls = self::get_pending_urls();
        }
        // Belt and braces: never send an unsafe URL even if the pass cap was reached.
        $urls   = array_values( array_filter( $urls, [ __CLASS__, 'is_safe_external_url' ] ) );
        $result = 'nothing_pending';
        $http   = 0;

        if ( ! empty( $urls ) ) {
            // D-N17: include alert_email from site option (sanitized)
            $alert_email = sanitize_email( (string) get_option( 'tsla_alert_email', '' ) );
            $submit_data = [ 'urls' => $urls ];
            if ( '' !== $alert_email ) {
                $submit_data['alert_email'] = $alert_email;
            }
            $body    = wp_json_encode( $submit_data );
            $headers = TSLA_Auth::sign_request( 'POST', self::API_PATH, $site_key, $secret, $body );
            $headers['Content-Type'] = 'application/json';

            $endpoint = rtrim( $api_url, '/' ) . self::API_PATH;
            $response = wp_safe_remote_post(
                $endpoint,
                [
                    'headers'     => $headers,
                    'body'        => $body,
                    'timeout'     => 15,
                    'redirection' => 0,
                    'data_format' => 'body',
                ]
            );

            if ( is_wp_error( $response ) ) {
                $result = 'request_failed';
            } else {
                $code = (int) wp_remote_retrieve_response_code( $response );
                $http = $code;
                if ( in_array( $code, [ 200, 202 ], true ) ){
                    // V3-FU2: URLs the server reports in skipped_urls become 'skipped', the rest 'submitted'.
                    $skipped = self::parse_skipped_urls( (string) wp_remote_retrieve_body( $response ), $urls );
                    if ( ! empty( $skipped ) ) {
                        self::mark_skipped( $skipped );
                    }
                    self::mark_submitted( array_values( array_diff( $urls, $skipped ) ) );
                    delete_transient( 'tsla_quota_notice' );
                    $result = 'submitted';
                    // R6 F2-01: while pending links remain, schedule an
                    // immediate follow-up batch 60 seconds out, so a
                    // first full check finishes over the first few days
                    // (10 batches of BATCH_SIZE=50) instead of waiting for
                    // the next cadence tick.
                    if ( ! empty( self::get_pending_urls() ) ) {
                        wp_schedule_single_event( time() + 60, 'tsla_submit_batch' );
                    }
                } elseif ( 429 === $code ) {
                    $raw_body = wp_remote_retrieve_body( $response );
                    // R6 F3-01: a partial first scan returns the accepted URL
                    // list; mark exactly those URLs submitted so the next tick
                    // does not re-send them and double-count the allowance.
                    $decoded_429 = json_decode( $raw_body, true );
                    if ( is_array( $decoded_429 )
                        && ! empty( $decoded_429['first_scan_partial'] )
                        && isset( $decoded_429['accepted_urls'] )
                        && is_array( $decoded_429['accepted_urls'] ) ) {
                        $accepted = array_values( array_filter( $decoded_429['accepted_urls'], 'is_string' ) );
                        if ( ! empty( $accepted ) ) {
                            self::mark_submitted( $accepted );
                        }
                    }
                    $quota = self::parse_quota_body( $raw_body );
                    if ( null !== $quota ) {
                        set_transient( 'tsla_quota_notice', $quota, DAY_IN_SECONDS );
                        $result = ( 'site_limit' === ( $quota['reason'] ?? '' ) ) ? 'site_limit' : 'quota_exceeded';
                    } else {
                        $result = 'rate_limited';
                    }
                } else {
                    $result = 'http_error';
                }
            }
        }

        // D-2: Always pull results after the submit step
        self::pull_results( $api_url, $site_key, $secret );

        if ( $http >= 200 && $http < 300 ) {
            TSLA_Connection::note_api_ok();
        }

        return [ 'result' => $result, 'http' => $http ];
    }

    /**
     * D-2: Pull scan results from /api/v1/results?since=<tsla_last_pull>&since_id=<tsla_last_pull_id>.
     * D-N6: Uses map_status() to normalise raw API statuses.
     * MF-3: Composite cursor (checked_at, id) prevents stalls when >500 results share the same second.
     * Updates tsla_links rows, tsla_last_pull and tsla_last_pull_id options.
     * Silently returns on any error.
     *
     * @param string $api_url  Base API URL.
     * @param string $site_key Site key.
     * @param string $secret   HMAC secret.
     */
    private static function pull_results( string $api_url, string $site_key, string $secret ): void {
        global $wpdb;

        $since    = (int) get_option( 'tsla_last_pull', 0 );
        $since_id = (int) get_option( 'tsla_last_pull_id', 0 );
        $table    = $wpdb->prefix . 'tsla_links';
        $pages    = 0;

        // PLANCAP-1: page forward until a short page comes back. tsla_last_pull
        // advances only as far as the newest checked_at actually applied, never
        // to time(), so no returned result is ever skipped for good.
        while ( $pages < 10 ) {
            $pages++;

            $path    = self::PULL_PATH;
            $headers = TSLA_Auth::sign_request( 'GET', $path, $site_key, $secret, '' );

            // MF-3: pass composite cursor (since + since_id) so server skips already-seen rows
            $endpoint = rtrim( $api_url, '/' ) . $path . '?since=' . $since . '&since_id=' . $since_id;
            $response = wp_safe_remote_get(
                $endpoint,
                [
                    'headers'     => $headers,
                    'timeout'     => 15,
                    'redirection' => 0,
                ]
            );

            if ( is_wp_error( $response ) ) {
                return;
            }

            $code = (int) wp_remote_retrieve_response_code( $response );
            if ( 200 !== $code ) {
                return;
            }

            $decoded = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( ! is_array( $decoded ) || ! isset( $decoded['results'] ) || ! is_array( $decoded['results'] ) ) {
                return;
            }

            $max_applied = 0;
            $max_id      = 0;
            $applied     = 0;

            foreach ( $decoded['results'] as $item ) {
                if ( ! is_array( $item ) || ! isset( $item['url'] ) || ! is_string( $item['url'] ) ) {
                    continue;
                }
                // D-N6: map raw API status to canonical status
                $status = self::map_status( $item['status'] ?? '' );
                $wpdb->update(
                    $table,
                    [
                        'status'       => $status,
                        'http_code'    => isset( $item['http_code'] ) ? (int) $item['http_code'] : null,
                        'final_url'    => isset( $item['final_url'] ) ? esc_url_raw( (string) $item['final_url'] ) : null,
                        'last_checked' => current_time( 'mysql' ),
                        'updated_at'   => current_time( 'mysql' ),
                    ],
                    [ 'url' => $item['url'] ]
                );
                $applied++;
                $checked_at = isset( $item['checked_at'] ) ? (int) $item['checked_at'] : 0;
                // R6 N8: clamp the server checked_at to at most now + 300 s so
                // a bad future value cannot freeze the pull cursor.
                $checked_at = min( $checked_at, time() + 300 );
                $item_id    = isset( $item['id'] ) ? (int) $item['id'] : 0;
                // MF-3: track max (checked_at, id) pair for composite cursor
                if ( $checked_at > $max_applied
                    || ( $checked_at === $max_applied && $item_id > $max_id ) ) {
                    $max_applied = $checked_at;
                    $max_id      = $item_id;
                }
            }

            if ( $applied > 0 && ( $max_applied > $since || ( $max_applied === $since && $max_id > $since_id ) ) ) {
                update_option( 'tsla_last_pull', $max_applied );
                update_option( 'tsla_last_pull_id', $max_id );
                $since    = $max_applied;
                $since_id = $max_id;
            } elseif ( count( $decoded['results'] ) >= self::PULL_PAGE ) {
                // Full page but cursor cannot advance: stop rather than loop on the same page.
                return;
            }

            if ( count( $decoded['results'] ) < self::PULL_PAGE ) {
                return;
            }
        }
    }

    /**
     * V3-FU2: Parse skipped_urls from a 200 or 202 submit reply.
     * Returns only strings that were really sent in this batch. A missing, empty or
     * non-array skipped_urls gives an empty list. The server caps the list at 50 and may
     * add skipped_urls_truncated or skipped_count; when the list is truncated the unlisted
     * remainder cannot be identified, so it stays 'submitted' (never re-sent, no double count).
     *
     * @param string   $body Raw reply body.
     * @param string[] $sent URLs sent in this batch.
     * @return string[]
     */
    private static function parse_skipped_urls( string $body, array $sent ): array {
        $decoded = json_decode( $body, true );
        if ( ! is_array( $decoded ) || ! isset( $decoded['skipped_urls'] ) || ! is_array( $decoded['skipped_urls'] ) ) {
            return [];
        }
        $listed = array_values( array_filter( $decoded['skipped_urls'], 'is_string' ) );
        return array_values( array_unique( array_intersect( $listed, $sent ) ) );
    }

    /**
     * V3-B3: Mark pending URLs as 'skipped' so they leave the pending set.
     *
     * @param string[] $urls
     */
    private static function mark_skipped( array $urls ): void {
        global $wpdb;
        $table = $wpdb->prefix . 'tsla_links';
        foreach ( $urls as $url ) {
            $wpdb->update(
                $table,
                [ 'status' => 'skipped', 'updated_at' => current_time( 'mysql' ) ],
                [ 'url' => $url, 'status' => 'pending' ]
            );
        }
    }

    /**
     * V3-B3: Returns true if the URL is safe to submit to the API.
     * Rejects non-http(s) schemes, localhost, *.local, *.localhost, 0.0.0.0/8, loopback
     * (127.0.0.0/8 and ::1), RFC1918, link-local (169.254.0.0/16 and fe80::/10), IPv6
     * unique-local (fc00::/7), the IPv6 unspecified address and IPv4-mapped IPv6 (::ffff:).
     * The server SSRF guard stays authoritative; this is a client-side courtesy filter.
     *
     * @param string $url
     * @return bool
     */
    private static function is_safe_external_url( string $url ): bool {
        $parsed = wp_parse_url( $url );
        if ( ! is_array( $parsed ) ) {
            return false;
        }
        $scheme = isset( $parsed['scheme'] ) ? strtolower( $parsed['scheme'] ) : '';
        if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
            return false;
        }
        $host = isset( $parsed['host'] ) ? strtolower( $parsed['host'] ) : '';
        if ( '' === $host ) {
            return false;
        }
        if ( 'localhost' === $host || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.localhost' ) ) {
            return false;
        }
        $ip = $host;
        if ( str_starts_with( $ip, '[' ) && str_ends_with( $ip, ']' ) ) {
            $ip = substr( $ip, 1, -1 );
        }
        if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
            return true;
        }
        $packed = inet_pton( $ip );
        if ( false === $packed ) {
            return false;
        }
        if ( 4 === strlen( $packed ) ) {
            $long = ip2long( $ip );
            if ( false === $long ) { return false; }
            if ( ( $long & 0xFF000000 ) === 0x00000000 ) { return false; } // 0.0.0.0/8
            if ( ( $long & 0xFF000000 ) === 0x7F000000 ) { return false; } // 127.0.0.0/8
            if ( ( $long & 0xFF000000 ) === 0x0A000000 ) { return false; } // 10.0.0.0/8
            if ( ( $long & 0xFFF00000 ) === 0xAC100000 ) { return false; } // 172.16.0.0/12
            if ( ( $long & 0xFFFF0000 ) === 0xC0A80000 ) { return false; } // 192.168.0.0/16
            if ( ( $long & 0xFFFF0000 ) === 0xA9FE0000 ) { return false; } // 169.254.0.0/16
            return true;
        }
        if ( str_repeat( "\0", 16 ) === $packed ) { return false; }                    // :: unspecified
        if ( str_repeat( "\0", 15 ) . "\x01" === $packed ) { return false; }           // ::1 loopback
        if ( ( ord( $packed[0] ) & 0xFE ) === 0xFC ) { return false; }                 // fc00::/7
        if ( ( ( ( ord( $packed[0] ) << 8 ) | ord( $packed[1] ) ) & 0xFFC0 ) === 0xFE80 ) { return false; } // fe80::/10
        if ( str_repeat( "\0", 10 ) === substr( $packed, 0, 10 ) && "\xff\xff" === substr( $packed, 10, 2 ) ) { return false; } // ::ffff:0:0/96
        return true;
    }

    /**
     * Get pending URLs for submission.
     *
     * @return string[]
     */
    private static function get_pending_urls(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'tsla_links';
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT url FROM %i WHERE status = %s LIMIT %d",
                $table,
                'pending',
                self::BATCH_SIZE
            ),
            ARRAY_A
        );
        return array_column( $rows ?: [], 'url' );
    }

    /**
     * Mark submitted URLs as 'submitted'.
     *
     * @param string[] $urls
     */
    private static function mark_submitted( array $urls ): void {
        global $wpdb;
        $table = $wpdb->prefix . 'tsla_links';
        foreach ( $urls as $url ) {
            $wpdb->update(
                $table,
                [ 'status' => 'submitted', 'updated_at' => current_time( 'mysql' ) ],
                [ 'url'    => $url ]
            );
        }
    }
}
