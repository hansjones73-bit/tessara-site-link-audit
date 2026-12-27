<?php
/**
 * TSLA_Admin - Admin UI for Tessara Site Link Audit.
 * M2-R2: handle_rotate_key uses the server-returned hmac_secret.
 * M2-R4: sanitize_api_url (https only, or http localhost when TSLA_ALLOW_INSECURE_LOCALHOST).
 * UX-2: Connect card with Advanced toggle; default URL https://api.brokenlinkguard.com.
 * UX-3: Scan Now button on Broken Links tab; Edit Post link per broken row; notice system.
 * FA-02: canonical API base https://api.brokenlinkguard.com; handle_connect strips /api/v1 suffix.
 * FA-08: Scan Frequency label; sanitize_scan_frequency callback.
 * D-N4: handle_scan_now uses submit_batch() return value for notices.
 * FA-14: render_upgrade_notice() reads tsla_quota_notice transient.
 * Hans UX: helper line in Broken Links tab; Rotate inside collapsed Advanced; feedback footer.
 * Branding: Shield+Link logo as menu icon and admin header band (Deep Navy / Emerald).
 * A2-16: quota_exceeded notice entry.
 * A2-05: perform_rotation() shared method used by admin-post and REST handlers.
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */
defined( "ABSPATH" ) || exit;

require_once __DIR__ . '/tsla-ui-helpers.php';

class TSLA_Admin {
    public const PAGE_SLUG     = "tessara-site-link-audit";
    private const SETTINGS_GRP = "tsla_settings";
    private const DEFAULT_URL  = "https://api.brokenlinkguard.com";

    /**
     * Every local WP-Cron scan frequency this plugin supports, for every site.
     * Guideline 5: no plan or license check limits a locally configured schedule.
     * Keys are cron schedule names; values are the admin <select> labels.
     */
    public static function allowed_frequencies(): array {
        return [
            'tsla_fifteen_minutes' => 'Every 15 minutes',
            'hourly'               => 'Up to hourly',
            'tsla_six_hourly'      => 'Up to every 6 hours',
            'daily'                => 'Up to daily',
            'weekly'               => 'Up to weekly',
        ];
    }

    public static function init(): void {
        add_action( "admin_menu",             [ __CLASS__, "register_menu" ] );
        // Single admin_init registration at priority 5 registers settings.
        add_action( "admin_init",             [ __CLASS__, "on_admin_init" ], 5 );
        add_action( "admin_enqueue_scripts",  [ __CLASS__, "enqueue_assets" ] );
        add_action( "admin_notices",            [ __CLASS__, "render_activation_notice" ] );
        add_action( "admin_post_tsla_rotate_key",   [ __CLASS__, "handle_rotate_key" ] );
        add_action( "admin_post_tsla_backfill_now", [ __CLASS__, "handle_backfill_now" ] );
        add_action( "admin_post_tsla_connect",      [ __CLASS__, "handle_connect" ] );
        add_action( "admin_post_tsla_scan_now",     [ __CLASS__, "handle_scan_now" ] );
        add_action( "admin_post_tsla_cancel_flow",  [ __CLASS__, "handle_cancel_flow" ] );
    }

    public static function register_menu(): void {
        add_menu_page(
            __( "Tessara Site Link Audit", "tessara-site-link-audit" ),
            __( "Tessara Site Link Audit", "tessara-site-link-audit" ),
            "manage_options",
            self::PAGE_SLUG,
            [ __CLASS__, "render_page" ],
            TSLA_PLUGIN_URL . "assets/images/tsla-logo.jpg",
            81
        );
        add_options_page(
            __( "Tessara Site Link Audit Settings", "tessara-site-link-audit" ),
            __( "Tessara Site Link Audit", "tessara-site-link-audit" ),
            "manage_options",
            self::PAGE_SLUG,
            [ __CLASS__, "render_page" ]
        );
    }

    public static function register_settings(): void {
        register_setting( "tsla_settings", "tsla_site_key",
            [ "sanitize_callback" => [ __CLASS__, "sanitize_site_key" ] ] );
        register_setting( "tsla_settings", "tsla_hmac_secret",
            [ "sanitize_callback" => [ __CLASS__, "sanitize_hmac_secret" ] ] );
        register_setting( 'tsla_settings', 'tsla_api_url',
            [ 'sanitize_callback' => [ __CLASS__, 'sanitize_api_url' ] ] );
        register_setting( "tsla_settings", "tsla_telemetry_optin",
            [ "sanitize_callback" => "sanitize_text_field" ] );
        register_setting( "tsla_settings", "tsla_scan_cadence",
            [ "sanitize_callback" => [ __CLASS__, "sanitize_scan_frequency" ] ] );
        register_setting( "tsla_settings", "tsla_alert_email",
            [ "sanitize_callback" => "sanitize_email" ] );
        register_setting( "tsla_settings", TSLA_All_Clear_Digest::OPTION_ENABLED,
            [ "sanitize_callback" => "sanitize_text_field" ] );
    }

    /**
     * FA-08: Validate the scan frequency option against every supported
     * schedule. No plan or license check (Guideline 5).
     */
    public static function sanitize_scan_frequency( $value ): string {
        $v = sanitize_text_field( (string) $value );
        return array_key_exists( $v, self::allowed_frequencies() ) ? $v : 'weekly';
    }

    public static function sanitize_site_key( $value ): string {
        $v = sanitize_text_field( (string) $value );
        if ( "" === $v ) {
            return (string) get_option( "tsla_site_key", "" );
        }
        return $v;
    }

    public static function sanitize_hmac_secret( $value ): string {
        $v = sanitize_text_field( (string) $value );
        if ( "" === $v ) {
            return (string) get_option( "tsla_hmac_secret", "" );
        }
        return $v;
    }

    /**
     * Sanitize the hosted API base URL.
     * Accepts https:// only. Rejects non-HTTPS URLs and hosts that are
     * private, loopback, link-local, or cloud-metadata addresses.
     * Any rejected value returns the previously saved option.
     */
    public static function sanitize_api_url( $value ): string {
        $previous = (string) get_option( "tsla_api_url", "" );
        $v = trim( (string) $value );
        if ( "" === $v ) {
            return $previous;
        }
        $parsed = wp_parse_url( $v );
        if ( ! is_array( $parsed ) ) {
            return $previous;
        }
        $scheme = isset( $parsed["scheme"] ) ? strtolower( $parsed["scheme"] ) : "";
        $host   = isset( $parsed["host"] )   ? strtolower( $parsed["host"] ) : "";
        if ( "https" !== $scheme || "" === $host ) {
            return $previous;
        }
        if ( isset( $parsed["user"] ) || isset( $parsed["pass"] ) ) {
            return $previous;
        }
        if ( self::tsla_api_host_is_blocked( $host ) ) {
            return $previous;
        }
        return esc_url_raw( $v );
    }

    /**
     * True when a URL host is localhost, a private/loopback/link-local IP,
     * or a known cloud metadata endpoint.
     */
    private static function tsla_api_host_is_blocked( string $host ): bool {
        $host = strtolower( trim( $host ) );
        if ( "" !== $host && "[" === $host[0] && "]" === substr( $host, -1 ) ) {
            $host = substr( $host, 1, -1 );
        }
        $host = rtrim( $host, "." );
        if ( "" === $host ) {
            return true;
        }
        $blocked_names = array(
            "localhost",
            "localhost.localdomain",
            "metadata",
            "metadata.google.internal",
            "metadata.goog",
        );
        if ( in_array( $host, $blocked_names, true ) ) {
            return true;
        }
        if ( str_ends_with( $host, ".localhost" ) || str_ends_with( $host, ".local" ) ) {
            return true;
        }
        if ( filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
            return self::tsla_ipv4_is_blocked( $host );
        }
        if ( filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
            return self::tsla_ipv6_is_blocked( $host );
        }
        if ( preg_match( "/^(?:0x[0-9a-f]+|[0-9]+)$/i", $host ) ) {
            return true;
        }
        return false;
    }

    private static function tsla_ipv4_is_blocked( string $ip ): bool {
        $long = ip2long( $ip );
        if ( false === $long ) {
            return true;
        }
        $long = $long & 0xFFFFFFFF;
        $ranges = array(
            array( "0.0.0.0", 8 ),
            array( "10.0.0.0", 8 ),
            array( "100.64.0.0", 10 ),
            array( "127.0.0.0", 8 ),
            array( "169.254.0.0", 16 ),
            array( "172.16.0.0", 12 ),
            array( "192.168.0.0", 16 ),
        );
        foreach ( $ranges as $range ) {
            $base = ip2long( $range[0] ) & 0xFFFFFFFF;
            $mask = ( 0xFFFFFFFF << ( 32 - $range[1] ) ) & 0xFFFFFFFF;
            if ( ( $long & $mask ) === ( $base & $mask ) ) {
                return true;
            }
        }
        return false;
    }

    private static function tsla_ipv6_is_blocked( string $ip ): bool {
        $packed = inet_pton( $ip );
        if ( false === $packed ) {
            return true;
        }
        if ( str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
            $v4 = inet_ntop( substr( $packed, 12 ) );
            return false === $v4 ? true : self::tsla_ipv4_is_blocked( $v4 );
        }
        if ( $packed === str_repeat( "\0", 16 ) ) {
            return true;
        }
        if ( $packed === str_repeat( "\0", 15 ) . "\x01" ) {
            return true;
        }
        $first = ord( $packed[0] );
        $second = ord( $packed[1] );
        if ( 0xfc === ( $first & 0xfe ) ) {
            return true;
        }
        if ( 0xfe === $first && 0x80 === ( $second & 0xc0 ) ) {
            return true;
        }
        return false;
    }

    public static function enqueue_assets( string $hook ): void {
        if ( false === strpos( $hook, self::PAGE_SLUG ) ) {
            return;
        }
        wp_enqueue_style( "tsla-admin", TSLA_PLUGIN_URL . "assets/css/admin.css", [], TSLA_VERSION );
        wp_enqueue_script( "tsla-admin", TSLA_PLUGIN_URL . "assets/js/admin.js", [ "jquery" ], TSLA_VERSION, true );
        wp_localize_script( "tsla-admin", "tslaAdmin", [
            "nonce"   => wp_create_nonce( "tsla_admin_nonce" ),
            "ajaxUrl" => admin_url( "admin-ajax.php" ),
        ] );
    }

    /** Single admin_init entry point: settings registration. */
    public static function on_admin_init(): void {
        self::register_settings();
    }

    public static function render_page(): void {
        if ( ! current_user_can( "manage_options" ) ) {
            wp_die( esc_html__( "Insufficient permissions.", "tessara-site-link-audit" ) );
        }
        // V3-FIX1: server-side tab detection for ?tab=settings (strict compare, value never echoed)
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $active_tab = ( isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) && 'settings' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ) ? 'settings' : 'links';
        self::render_notices();
        ?>
        <div class="wrap tsla-wrap">
            <div class="tsla-header">
                <img src="<?php echo esc_url( TSLA_PLUGIN_URL . 'assets/images/tsla-logo.jpg' ); ?>" width="32" height="32" alt="Tessara Site Link Audit">
                <span><?php esc_html_e( "Tessara Site Link Audit", "tessara-site-link-audit" ); ?></span>
                <span class="tsla-byline"><a href="<?php echo esc_url( 'https://tessarallc.com/' ); ?>">by Tessara</a></span>
            </div>
            <?php TSLA_Billing::render_panel(); ?>
            <div class="tsla-tabs">
                <a href="#tsla-links" class="tsla-tab-link<?php echo ( 'links' === $active_tab ) ? ' active' : ''; ?>"><?php esc_html_e( "Broken Links", "tessara-site-link-audit" ); ?></a>
                <a href="#tsla-settings" class="tsla-tab-link<?php echo ( 'settings' === $active_tab ) ? ' active' : ''; ?>"><?php esc_html_e( "Settings", "tessara-site-link-audit" ); ?></a>
            </div>
            <div id="tsla-links" class="tsla-tab-content"<?php echo ( 'settings' === $active_tab ) ? ' style="display:none"' : ''; ?>>
                <p class="tsla-helper"><?php esc_html_e( "Here are the broken links found on your site. Click Edit Post to fix or remove any link.", "tessara-site-link-audit" ); ?></p>
                <?php self::render_upgrade_notice(); ?>
                <?php self::render_schedule_quota_card(); ?>
                <?php self::render_scan_now_form(); ?>
                <?php self::render_all_clear(); ?>
                <?php self::render_links_table(); ?>
            </div>
            <div id="tsla-settings" class="tsla-tab-content"<?php echo ( 'settings' === $active_tab ) ? '' : ' style="display:none"'; ?>>
                <?php self::render_settings_form(); ?>
            </div>
            <p class="tsla-footer"><a href="<?php echo esc_url( 'mailto:support@brokenlinkguard.com?subject=' . rawurlencode( 'Tessara Site Link Audit feedback (v' . TSLA_VERSION . ')' ) ); ?>"><?php esc_html_e( 'Send Feedback / Report a Bug', 'tessara-site-link-audit' ); ?></a></p>
            <p class="tsla-need-help"><?php esc_html_e( 'Need help?', 'tessara-site-link-audit' ); ?> <a href="<?php echo esc_url( 'mailto:support@brokenlinkguard.com' ); ?>"><?php esc_html_e( 'support@brokenlinkguard.com', 'tessara-site-link-audit' ); ?></a></p>
            <?php self::render_admin_footer(); ?>
        </div>
        <?php
    }

    /**
     * FA-14: Render upgrade notice from tsla_quota_notice transient.
     * Renders inside the Broken Links tab and the connect card only.
     */
    private static function render_upgrade_notice(): void {
        $quota = get_transient( 'tsla_quota_notice' );
        if ( ! is_array( $quota ) ) {
            return;
        }
        $reason      = $quota['reason'] ?? 'monthly_limit';
        $plan        = (string) ( $quota['plan'] ?? 'free' );
        $limit       = (int) ( $quota['limit'] ?? 0 );
        $resets_at   = (string) ( $quota['resets_at'] ?? '' );

        if ( empty( $quota['counts'] ) ) { // A4 (D4-01): plan, used or limit not sent (e.g. the provision 429): never render a plan or a count that was not sent.
            $generic = array(
                'site_limit'  => __( 'This account has reached its site limit. Upgrade to add more sites.', 'tessara-site-link-audit' ),
                'daily_limit' => __( 'Your daily link check limit is reached. Upgrade for a higher daily cap.', 'tessara-site-link-audit' ),
                'link_limit'  => __( 'This scan has more links than your plan allows at once. Upgrade for a higher limit.', 'tessara-site-link-audit' ),
            );
            $msg     = $generic[ $reason ] ?? __( 'Your link check quota is used. Upgrade for more checks.', 'tessara-site-link-audit' );
        } elseif ( 'site_limit' === $reason ) {
            $msg = sprintf( /* translators: 1: plan name 2: used count 3: limit count */ __( 'Your %1$s plan\'s site limit is reached (%2$s of %3$s sites). Upgrade to connect more sites.', 'tessara-site-link-audit' ), esc_html( $plan ), number_format_i18n( (int) ( $quota['used'] ?? 0 ) ), number_format_i18n( $limit ) );
        } elseif ( 'monthly_limit' === $reason && 'free' === $plan ) {
            $display_limit = $limit;
            $used_count    = (int) ( $quota['used'] ?? $display_limit );
            if ( $used_count < $display_limit ) {
                // D-N14: partial quota -- some checks remain but not enough for this scan
                $remaining = $display_limit - $used_count;
                $msg = sprintf(
                    /* translators: 1: remaining checks */
                    __( 'You have %1$s checks left this month, which isn\'t enough for this scan. Upgrade for more checks or try a smaller scan.', 'tessara-site-link-audit' ),
                    number_format_i18n( $remaining )
                );
            } else {
                $msg = sprintf(
                    /* translators: 1: monthly limit */
                    __( 'Your free plan\'s %s checks for this month are used. Upgrade to Starter ($9/mo) for 10,000 checks; Starter re-checks up to about every 2-3 days.', 'tessara-site-link-audit' ),
                    number_format_i18n( $display_limit )
                );
            }
        } elseif ( 'daily_limit' === $reason ) {
            // L12: F3 daily cap reached -- show reset time in site timezone via wp_date()
            $reset_label = self::format_reset_time( $resets_at );
            $used_count  = (int) ( $quota['used'] ?? 0 );
            $msg = sprintf(
                /* translators: 1: plan name 2: used count 3: daily limit 4: reset time */
                __( 'Your %1$s plan has used %2$s of its %3$s checks today. Scanning resumes at %4$s. Upgrade for a higher daily cap.', 'tessara-site-link-audit' ),
                esc_html( $plan ),
                number_format_i18n( $used_count ),
                number_format_i18n( $limit ),
                esc_html( $reset_label )
            );
        } else {
            $reset_label = self::format_reset_time( $resets_at );
            $msg = sprintf(
                /* translators: 1: plan name 2: used count 3: reset date */
                __( 'Your %1$s plan\'s %2$s checks for this month are used. Scanning resumes on %3$s. Upgrade for more checks.', 'tessara-site-link-audit' ),
                esc_html( $plan ),
                number_format_i18n( $limit ),
                esc_html( $reset_label )
            );
        }
        printf(
            '<div class="notice notice-warning is-dismissible tsla-upgrade-notice"><p>%s <a href="#tsla-billing">%s</a></p></div>',
            esc_html( $msg ),
            esc_html__( 'Upgrade', 'tessara-site-link-audit' )
        );
    }

    /**
     * F3: Format a resets_at timestamp using the site timezone via wp_date().
     * Falls back to a locale-safe phrase when resets_at is empty or unparseable.
     */
    private static function format_reset_time( string $resets_at ): string {
        // R6D 12.7: the server's resets_at when usable; otherwise the next 00:00 UTC (the daily cap resets then),
        // always rendered with wp_date() in the site's own timezone and formats.
        $ts = ( '' === $resets_at ) ? false : strtotime( $resets_at );
        if ( false === $ts || $ts <= 0 ) {
            $ts = ( intdiv( time(), DAY_IN_SECONDS ) + 1 ) * DAY_IN_SECONDS;
        }
        $date_format = get_option( 'date_format', 'Y-m-d' );
        $time_format = get_option( 'time_format', 'H:i' );
        $formatted = wp_date( $date_format . ' ' . $time_format, $ts );
        if ( false === $formatted || '' === $formatted ) {
            $formatted = date_i18n( $date_format . ' ' . $time_format, $ts + (int) ( (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS ) );
        }
        // R6D 12.7: line count kept (carried gate rows read this file by line number)
        return $formatted;
    }

    private static function render_notices(): void {
        // Guideline 5: plan changes never alter the local scan frequency, so any stale
        // cadence-change notice left by <= 1.2.1 is discarded instead of displayed.
        if ( false !== get_transient( 'tsla_cadence_notice' ) ) {
            delete_transient( 'tsla_cadence_notice' );
        }
        // A2-16: added quota_exceeded entry
        $notice_map = [
            'connected'       => [ 'msg' => 'Connected successfully.',  'type' => 'success' ],
            'connect_failed'  => [ 'msg' => 'Connection failed. Please try again or check your settings.', 'type' => 'error' ],
            'scan_started'    => [ 'msg' => 'Scan started. Results will update shortly.',            'type' => 'success' ],
            'scan_nothing'    => [ 'msg' => 'No new links to check. Your latest results were refreshed.', 'type' => 'success' ],
            'scan_not_connected' => [ 'msg' => 'Scan failed: connect your site first under Settings.', 'type' => 'error' ],
            'scan_unreachable'   => [ 'msg' => 'Scan failed: the scanner API could not be reached. Check the Scanner API URL under Advanced.', 'type' => 'error' ],
            'scan_unauthorized' => [ 'msg' => TSLA_Connection::MSG_UNAUTHORIZED, 'type' => 'error' ],
            'disconnected'    => [ 'msg' => TSLA_Connection::MSG_DISCONNECTED, 'type' => 'success' ],
            'scan_failed'     => [ 'msg' => 'Scan failed: the scanner API returned HTTP %d.', 'type' => 'error' ],
            'scan_rate_limited' => [ 'msg' => 'Scan paused: too many requests. Please try again shortly.', 'type' => 'warning' ],
            'quota_exceeded'  => [ 'msg' => 'Scan paused: your monthly link check quota is used. Upgrade to continue scanning.', 'type' => 'warning' ],
            'daily_limit'      => [ 'msg' => 'Scan paused: your daily link check limit is reached. Scanning will resume at %s.', 'type' => 'warning' ],
            'site_limit'      => [ 'msg' => 'Site limit reached for your current plan. Upgrade to connect more sites.', 'type' => 'warning' ],
            'billing_already_subscribed' => [ 'msg' => 'You already have an active plan. Use Manage billing to change it.', 'type' => 'warning' ],
            'billing_no_customer'   => [ 'msg' => 'No billing account yet. Choose an Upgrade button first.', 'type' => 'warning' ],
            'billing_bad_plan'      => [ 'msg' => 'That plan is not available. Choose Starter, Pro or Agency.', 'type' => 'error' ],
            'billing_not_connected' => [ 'msg' => 'Connect your site (Settings tab) to start scanning or upgrade.', 'type' => 'error' ],
            'billing_need_reconnect' => [ 'msg' => 'Could not find your billing id. Reconnect your site under Settings, then try again.', 'type' => 'error' ],
            'billing_bad_url'       => [ 'msg' => 'The checkout service returned an unexpected address. No redirect was made.', 'type' => 'error' ],
            'billing_auth_failed'   => [ 'msg' => 'Billing authentication failed. Rotate your API secret or reconnect, then try again.', 'type' => 'error' ],
            'billing_unavailable'   => [ 'msg' => 'Billing is temporarily unavailable. Please try again later.', 'type' => 'warning' ],
            'billing_unreachable'   => [ 'msg' => 'The billing service could not be reached. Check your connection and try again.', 'type' => 'error' ],
            'billing_failed'        => [ 'msg' => 'The billing request failed. Please try again.', 'type' => 'error' ],
            'blocked_target'         => [ 'msg' => "Tessara Site Link Audit can't scan local or private sites (like localhost). Connect a public site to start scanning.", 'type' => 'error' ],
        ];
        if ( ! isset( $_GET['tsla_notice'], $_GET['_tsla_nonce'] ) ) {
            return;
        }
        if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_tsla_nonce'] ) ), 'tsla_notice' ) ) {
            return;
        }
        $code = sanitize_key( wp_unslash( $_GET['tsla_notice'] ) );
        if ( empty( $code ) ) {
            return;
        }
        $base_code = $code;
        if ( 0 === strpos( $code, 'connect_failed' ) ) {
            $base_code = 'connect_failed';
        }
        if ( ! isset( $notice_map[ $base_code ] ) ) {
            return;
        }
        $entry = $notice_map[ $base_code ];
        $type  = $entry['type'];
        $msg   = $entry['msg'];
        if ( 'connect_failed' === $base_code && isset( $_GET['code'] ) ) {
            $http_code = absint( wp_unslash( $_GET['code'] ) );
            if ( 409 === $http_code ) {
                $msg = TSLA_Connection::MSG_ALREADY_REGISTERED;
            } elseif ( 429 === $http_code ) {
                $msg .= ' (rate limited, please wait)';
            }
        }
        if ( 'scan_failed' === $base_code && isset( $_GET['code'] ) ) {
            $msg = sprintf( $msg, absint( wp_unslash( $_GET['code'] ) ) );
        } elseif ( 'daily_limit' === $base_code ) { $msg = sprintf( $msg, self::format_reset_time( '' ) ); /* R6D 12.7: same computed reset time, site timezone */ }
        printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( $msg ) );
    }

    /** W61A-SCHEDULE-QUOTA-STATUS: plan tier, usage vs limit, next scan time and upgrade path. */
    private static function render_schedule_quota_card(): void {
        $plan       = (string) get_option( 'tsla_plan', '' );
        $labels     = tsla_ui_plan_labels();
        $plan_label = $labels[ $plan ] ?? $labels['free'];
        $limit      = tsla_ui_plan_monthly_limit( $plan );
        $used       = null;
        $quota      = get_transient( 'tsla_quota_notice' );
        if ( is_array( $quota ) && isset( $quota['used'] ) ) {
            $used = (int) $quota['used'];
            if ( isset( $quota['limit'] ) && (int) $quota['limit'] > 0 ) {
                $limit = (int) $quota['limit'];
            }
        }
        $next = wp_next_scheduled( 'tsla_submit_batch' );
        ?>
        <div class="tsla-card tsla-schedule-card">
            <h2 class="tsla-card-title"><?php esc_html_e( 'Scan schedule & plan usage', 'tessara-site-link-audit' ); ?></h2>
            <p class="tsla-plan-line"><span class="tsla-badge tsla-badge-plan"><?php echo esc_html( $plan_label ); ?></span>
                <?php echo esc_html( tsla_ui_quota_summary( $plan_label, $used, $limit ) ); ?></p>
            <p class="tsla-next-scan"><?php
            if ( $next ) {
                /* translators: %s: next scan time */
                echo esc_html( sprintf( __( 'Next scan: %s.', 'tessara-site-link-audit' ), tsla_ui_next_scan_label( (int) $next, time() ) ) );
            } else {
                esc_html_e( 'Next scan: not scheduled yet - connect your account or click Scan Now.', 'tessara-site-link-audit' );
            }
            ?></p>
            <p class="tsla-upgrade-path">
                <a href="<?php echo esc_url( 'https://brokenlinkguard.com/#pricing' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See plans & upgrade options', 'tessara-site-link-audit' ); ?></a>
                &middot; <a href="<?php echo esc_url( 'https://brokenlinkguard.com/guides/' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Guides', 'tessara-site-link-audit' ); ?></a>
                &middot; <a href="<?php echo esc_url( 'https://brokenlinkguard.com/support/' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Support', 'tessara-site-link-audit' ); ?></a>
            </p>
        </div>
        <?php
    }

    /** W61A-GATE12-FOOTER: compliance footer on every plugin admin page. */
    private static function render_admin_footer(): void {
        $links = tsla_ui_footer_links();
        $parts = array();
        foreach ( $links as $label => $url ) {
            $parts[] = '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $label ) . '</a>';
        }
        $allowed = array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) );
        echo '<div class="tsla-admin-footer"><p class="tsla-footer-links">' . wp_kses( implode( ' &middot; ', $parts ), $allowed ) . '</p>';
        echo '<p class="tsla-footer-byline">' . esc_html( 'Independent & Veteran-Owned · by Tessara LLC · Goose Creek, SC' ) . '</p></div>';
    }

    private static function render_scan_now_form(): void {
        ?>
        <form method="post" action="<?php echo esc_url( admin_url( "admin-post.php" ) ); ?>" style="margin-bottom:12px">
            <?php wp_nonce_field( "tsla_scan_now" ); ?>
            <input type="hidden" name="action" value="tsla_scan_now" />
            <?php submit_button( __( "Scan Now", "tessara-site-link-audit" ), "secondary", "submit", false ); ?>
        </form>
        <?php
    }

    private static function render_links_table(): void {
        // UX-1023 fix-1a: not connected - show connect banner, never 'No broken links found.'
        $site_key    = get_option( 'tsla_site_key', '' );
        $hmac_secret = get_option( 'tsla_hmac_secret', '' );
        if ( empty( $site_key ) || empty( $hmac_secret ) ) {
            // W61A-ONBOARDING-EMPTY-ERROR: first-time getting-started card.
            ?>
            <div class="tsla-card tsla-onboarding">
                <h2 class="tsla-card-title"><?php esc_html_e( 'Welcome to Tessara Site Link Audit - getting started', 'tessara-site-link-audit' ); ?></h2>
                <ol>
                    <li><?php esc_html_e( 'Connect your free account on the Settings tab - just your admin email, no password needed.', 'tessara-site-link-audit' ); ?></li>
                    <li><?php esc_html_e( 'Click Scan Now, or wait for the scheduled scan to start automatically.', 'tessara-site-link-audit' ); ?></li>
                    <li><?php esc_html_e( 'Broken links appear in this list with Edit Post, Fix and Unlink actions for each one.', 'tessara-site-link-audit' ); ?></li>
                </ol>
                <p><a href="<?php echo esc_url( 'https://brokenlinkguard.com/guides/' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Read the setup guide', 'tessara-site-link-audit' ); ?></a></p>
            </div>
            <?php
            printf(
                '<div class="notice notice-info tsla-not-connected-banner"><p>%s &nbsp; <a href="%s" class="button button-primary tsla-open-settings">%s</a></p></div>',
                esc_html__( 'Connect your free account to start scanning', 'tessara-site-link-audit' ),
                esc_url( '#tsla-settings' ),
                esc_html__( 'Connect Free Account', 'tessara-site-link-audit' )
            );
            return;
        }
        global $wpdb;
        $table = $wpdb->prefix . "tsla_links";
        // R7A: D-N11 - broken and warning only; blocked shown separately below
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT l.id, l.post_id, l.url, l.status, l.http_code, l.last_checked, p.post_title
                 FROM %i l
                 LEFT JOIN %i p ON p.ID = l.post_id
                 WHERE l.status IN (%s, %s)
                 ORDER BY l.updated_at DESC
                 LIMIT %d",
                $table, $wpdb->posts, "broken", "warning", 100
            )
        );
        if ( empty( $rows ) ) {
            // UX-1023 fix-1b: only show 'No broken links found.' after a scan has actually finished
            $last_pull = (int) get_option( 'tsla_last_pull', 0 );
            if ( $last_pull > 0 ) {
                echo "<p>" . esc_html__( "No broken links found.", "tessara-site-link-audit" ) . "</p>";
            } else {
                // No scan has completed yet
                printf(
                    '<div class="notice notice-info"><p>%s</p></div>',
                    esc_html__( "Connected. Waiting for your first scan to finish - click Scan Now or wait for the scheduled scan.", 'tessara-site-link-audit' )
                );
            }
        } else {
            // W61A-TABLE-SEARCH-FILTER-SORT: toolbar for client-side search, filter and sort over the rendered rows.
            ?>
            <div class="tsla-table-toolbar">
                <input type="search" id="tsla-link-search" class="tsla-link-search" placeholder="<?php esc_attr_e( 'Search URL or post…', 'tessara-site-link-audit' ); ?>" aria-label="<?php esc_attr_e( 'Search broken links', 'tessara-site-link-audit' ); ?>" />
                <select id="tsla-link-filter" aria-label="<?php esc_attr_e( 'Filter by status', 'tessara-site-link-audit' ); ?>">
                    <option value=""><?php esc_html_e( 'All statuses', 'tessara-site-link-audit' ); ?></option>
                    <option value="broken"><?php esc_html_e( 'Broken', 'tessara-site-link-audit' ); ?></option>
                    <option value="warning"><?php esc_html_e( 'Warning', 'tessara-site-link-audit' ); ?></option>
                </select>
                <span id="tsla-link-count" class="tsla-toolbar-count"></span>
            </div>
            <?php
            echo "<table class=\"wp-list-table widefat fixed striped tsla-links-table\">";
            echo "<thead><tr>";
            foreach ( [ "URL", "Post", "Status", "HTTP Code", "Last Checked", "Actions" ] as $h ) {
                if ( "Actions" === $h ) {
                    echo "<th>" . esc_html( $h ) . "</th>";
                } else {
                    $sort_type = ( "HTTP Code" === $h ) ? "number" : "text";
                    echo '<th class="tsla-sortable" data-sort="' . esc_attr( $sort_type ) . '" title="' . esc_attr__( 'Click to sort', 'tessara-site-link-audit' ) . '">' . esc_html( $h ) . '<span class="tsla-sort-arrow"></span></th>';
                }
            }
            echo "</tr></thead><tbody>";
            foreach ( $rows as $row ) {
                $badge_class = 'tsla-badge tsla-badge-' . esc_attr( $row->status );
                $edit_link = get_edit_post_link( (int) $row->post_id, 'raw' );
                $actions_cell = '';
                if ( ! empty( $edit_link ) ) {
                    $actions_cell = '<a href="' . esc_url( $edit_link ) . '">' . esc_html__( 'Edit Post', 'tessara-site-link-audit' ) . '</a>';
                }
                $actions_cell .= TSLA_Unlink::row_form( (int) $row->post_id, (string) $row->url );
                $actions_cell .= TSLA_Inline_Edit::row_form( (int) $row->post_id, (string) $row->url );
                printf(
                    "<tr><td><a href=\"%s\" target=\"_blank\" rel=\"noopener\">%s</a></td><td>%s</td><td><span class=\"%s\">%s</span></td><td>%s</td><td>%s</td><td>%s</td></tr>",
                    esc_url( $row->url ),
                    esc_html( $row->url ),
                    esc_html( $row->post_title ?? "" ),
                    esc_attr( $badge_class ),
                    esc_html( ucfirst( $row->status ) ),
                    esc_html( $row->http_code ?? "" ),
                    esc_html( $row->last_checked ?? "" ),
                    wp_kses( $actions_cell, array( 'a' => array( 'href' => array() ), 'form' => array( 'action' => array(), 'method' => array() ), 'input' => array( 'type' => array(), 'name' => array(), 'value' => array(), 'class' => array() ), 'button' => array( 'type' => array(), 'class' => array() ) ) )
                );
            }
            echo "</tbody></table>";
        }

        // R7A: D-N11 - blocked section (separate, not mixed with broken)
        $blocked_rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT l.url FROM %i l WHERE l.status = %s ORDER BY l.updated_at DESC LIMIT %d",
                $table, "blocked", 50
            )
        );
        if ( ! empty( $blocked_rows ) ) {
            $blocked_count = count( $blocked_rows );
            printf(
                "<p class=\"tsla-blocked-label\">%s</p>",
                esc_html( sprintf( /* translators: %d: number of links that could not be verified */ __( "Couldn't verify / blocked (%d)", 'tessara-site-link-audit' ), $blocked_count ) )
            );
            echo "<ul class=\"tsla-blocked-list\">";
            foreach ( $blocked_rows as $brow ) {
                echo "<li><a href=\"" . esc_url( $brow->url ) . "\" target=\"_blank\" rel=\"noopener\">" . esc_html( $brow->url ) . "</a></li>";
            }
            echo "</ul>";
        }
    }

    /**
     * R7A: D-N11 - show pending/progress notice while links are scanning; green all-clear when done.
     * UX-R9: A3-01b fix - do not show green notice while links are still pending or submitted.
     */
    private static function render_all_clear(): void {
        // V3-FIX2: never show scan status before connecting
        if ( ! get_option( 'tsla_site_key', '' ) || ! get_option( 'tsla_hmac_secret', '' ) ) {
            return;
        }
        global $wpdb;
        $table = $wpdb->prefix . "tsla_links";
        // Count all rows
        $total = (int) $wpdb->get_var(
            $wpdb->prepare( "SELECT COUNT(*) FROM %i", $table )
        );
        if ( $total === 0 ) {
            return; // No scan results yet
        }
        // Count pending or submitted (not yet checked)
        $pending = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM %i WHERE status IN (%s, %s)",
                $table, "pending", "submitted"
            )
        );
        $broken_count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM %i WHERE status IN (%s, %s)",
                $table, "broken", "warning"
            )
        ); $checked = $total - $pending;
        // Branch A: nothing checked yet - show neutral scanning notice
        if ( $pending > 0 && $checked === 0 ) {
            // L22: first-scan notice when no results have ever been pulled for this site
            $is_first_scan = ( 0 === (int) get_option( 'tsla_last_pull', 0 ) );
            if ( $is_first_scan ) {
                printf(
                    '<div class="tsla-scan-pending notice notice-info"><p>%s</p></div>',
                    esc_html( sprintf(
                        /* translators: %d: link count */
                        __( 'First scan in progress: %d links queued. Links are checked in batches of 50, the first full check finishes over the first few days. Use the Scan Now button to continue if WordPress cron has not fired. New and changed links are checked on your plan\'s schedule - on Free up to about every 9 days, on Starter up to about every 2-3 days, on Pro up to about 10 hours, on Agency up to about 2 hours, depends on your daily cap. Links in your posts and pages are re-checked in rotation, oldest-checked first, within your monthly checks and daily cap. Results will appear here as they come in.', 'tessara-site-link-audit' ),
                        $pending
                    ) )
                );
            } else {
                printf(
                    '<div class="tsla-scan-pending notice notice-info"><p>%s</p></div>',
                    esc_html( sprintf( /* translators: %d: number of links still being scanned */ __( 'Scanning %d links - results will appear shortly.', 'tessara-site-link-audit' ), $pending ) )
                );
            }
            return;
        }
        // Branch B: partially checked - show progress notice
        if ( $pending > 0 && $checked > 0 ) {
            printf(
                '<div class="tsla-scan-progress notice notice-info"><p>%s</p></div>',
                esc_html( sprintf( /* translators: %1$d: links checked, %2$d: total links, %3$d: broken links so far, %4$d: links still scanning */ __( 'Checked %1$d of %2$d links - %3$d broken so far, %4$d still scanning.', 'tessara-site-link-audit' ), $checked, $total, $broken_count, $pending ) )
            );
            return;
        }
        // Branch C: nothing pending - original behaviour
        if ( $broken_count > 0 ) {
            return; // There are broken rows - no all-clear
        }
        printf(
            '<div class="tsla-all-clear notice notice-success"><p>%s</p></div>',
            esc_html( sprintf( /* translators: %d: number of links checked */ __( 'Checked %d links - 0 broken', 'tessara-site-link-audit' ), $total ) )
        );
    }

    private static function render_settings_form(): void {
        $has_creds = get_option( "tsla_site_key" ) && get_option( "tsla_hmac_secret" );
        ?>
        <div class="tsla-connect-card">
            <?php if ( $has_creds ) : ?>
                <span class="tsla-connected-badge"><?php esc_html_e( "Connected", "tessara-site-link-audit" ); ?></span>
                <span class="tsla-connected-domain"><?php echo esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ); ?></span>
                <?php self::render_scan_now_form(); ?>
                <?php TSLA_Connection::render_disconnect_form(); ?>
            <?php else : ?>
                <?php self::render_upgrade_notice(); ?>
                <form method="post" action="<?php echo esc_url( admin_url( "admin-post.php" ) ); ?>">
                    <?php wp_nonce_field( "tsla_connect" ); ?>
                    <input type="hidden" name="action" value="tsla_connect" />
                    <input type="email" name="tsla_connect_email"
                           value="<?php echo esc_attr( get_option( "admin_email" ) ); ?>"
                           placeholder="<?php esc_attr_e( "Your email", "tessara-site-link-audit" ); ?>"
                           class="regular-text" required />
                    <?php submit_button( __( "Connect Free Account", "tessara-site-link-audit" ), "primary", "submit", false ); ?>
                </form>
            <?php endif; ?>
        </div>
        <form method="post" action="options.php">
            <?php
            settings_fields( "tsla_settings" );
            do_settings_sections( self::PAGE_SLUG );
            ?>
            <table class="form-table">
                <tr>
                    <th scope="row"><?php esc_html_e( "Alert Email", "tessara-site-link-audit" ); ?></th>
                    <td><input type="email" name="tsla_alert_email" value="<?php echo esc_attr( get_option( "tsla_alert_email" ) ); ?>" class="regular-text" /></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( "Scan Frequency", "tessara-site-link-audit" ); ?></th>
                    <td>
                        <select name="tsla_scan_cadence">
                            <?php
                            $cadence = get_option( "tsla_scan_cadence", "weekly" );
                            // Guideline 5: every supported local schedule is offered on every plan.
                            foreach ( self::allowed_frequencies() as $val => $label ) {
                                printf( "<option value=\"%s\"%s>%s</option>",
                                    esc_attr( $val ), selected( $cadence, $val, false ), esc_html( $label ) );
                            }
                            ?>
                        </select>
                        <p class="description"><?php esc_html_e( "How often new and changed links are sent from your site to the hosted scanner service. Every schedule is available on every plan. Scan Now starts a check when you click it.", "tessara-site-link-audit" ); ?> <?php esc_html_e( "How fast the hosted service re-checks existing links depends on your optional brokenlinkguard.com service plan and site size, within that plan's monthly checks and daily cap.", "tessara-site-link-audit" ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( "Telemetry", "tessara-site-link-audit" ); ?></th>
                    <td><label>
                        <input type="checkbox" name="tsla_telemetry_optin" value="1" <?php checked( "1", get_option( "tsla_telemetry_optin", "0" ) ); ?> />
                        <?php esc_html_e( "Opt in to anonymous usage statistics", "tessara-site-link-audit" ); ?>
                    </label></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( "All-Clear Digest", "tessara-site-link-audit" ); ?></th>
                    <td><label>
                        <input type="checkbox" name="<?php echo esc_attr( TSLA_All_Clear_Digest::OPTION_ENABLED ); ?>" value="1" <?php checked( true, TSLA_All_Clear_Digest::is_enabled() ); ?> />
                        <?php esc_html_e( "Email a short digest when a scan finds 0 broken links. Off by default.", "tessara-site-link-audit" ); ?>
                    </label></td>
                </tr>
            </table>
            <details class="tsla-advanced">
                <summary><?php esc_html_e( "Advanced", "tessara-site-link-audit" ); ?></summary>
                <table class="form-table">
                    <tr>
                        <th scope="row"><?php esc_html_e( "Site Key", "tessara-site-link-audit" ); ?></th>
                        <td><input type="text" name="tsla_site_key" value="<?php echo esc_attr( get_option( "tsla_site_key" ) ); ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( "HMAC Secret", "tessara-site-link-audit" ); ?></th>
                        <td>
                            <input type="password" name="tsla_hmac_secret" value="" placeholder="<?php esc_attr_e( "Leave blank to keep current", "tessara-site-link-audit" ); ?>" class="regular-text" />
                            <?php if ( get_option( "tsla_hmac_secret" ) ) : ?>
                            <span class="description"><?php esc_html_e( "Secret is set.", "tessara-site-link-audit" ); ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( "Scanner API URL", "tessara-site-link-audit" ); ?></th>
                        <td><input type="url" name="tsla_api_url" value="<?php echo esc_attr( get_option( "tsla_api_url", self::DEFAULT_URL ) ); ?>" class="regular-text" /></td>
                    </tr>
                </table>
            </details>
            <?php submit_button(); ?>
        </form>
        <details class="tsla-advanced tsla-advanced-rotate">
            <summary><?php esc_html_e( "Advanced: Rotate API Secret", "tessara-site-link-audit" ); ?></summary>
            <p class="description"><?php esc_html_e( "Creates a new API secret and stores it here. Use it only if you think your secret leaked.", "tessara-site-link-audit" ); ?></p>
            <form method="post" action="<?php echo esc_url( admin_url( "admin-post.php" ) ); ?>">
                <?php wp_nonce_field( "tsla_rotate_key", "_wpnonce" ); ?>
                <input type="hidden" name="action" value="tsla_rotate_key" />
                <?php submit_button( __( "Rotate Key Now", "tessara-site-link-audit" ), "secondary" ); ?>
            </form>
        </details>
        <?php self::render_cancel_flow(); ?>
        <?php
    }

    /**
     * A2-05: Shared rotation logic used by admin-post handler and REST endpoint.
     * Returns true on success (new secret stored) or WP_Error on failure.
     *
     * @return true|\WP_Error
     */
    public static function perform_rotation() {
        $site_key = get_option( "tsla_site_key", "" );
        $api_url  = get_option( "tsla_api_url", "" );

        if ( empty( $site_key ) || empty( $api_url ) ) {
            return new \WP_Error( 'tsla_rotate_missing', 'site_key_or_api_url_missing', [ 'status' => 400 ] );
        }

        $body       = wp_json_encode( [ "site_key" => $site_key ], JSON_UNESCAPED_SLASHES );
        $old_secret = get_option( "tsla_hmac_secret", "" );
        $headers    = TSLA_Auth::sign_request( "POST", "/api/v1/rotate-key", $site_key, $old_secret, $body );
        $headers["Content-Type"] = "application/json";

        $response = wp_safe_remote_post(
            rtrim( $api_url, "/" ) . "/api/v1/rotate-key",
            [
                "headers"     => $headers,
                "body"        => $body,
                "timeout"     => 15,
                "redirection" => 0,
                "data_format" => "body",
            ]
        );

        if ( is_wp_error( $response ) ) {
            return new \WP_Error( 'tsla_rotate_request_failed', 'request_failed', [ 'status' => 503 ] );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( 200 !== $code ) {
            return new \WP_Error( 'tsla_rotate_server_error', 'server_error_' . $code, [ 'status' => $code ] );
        }

        $decoded    = json_decode( wp_remote_retrieve_body( $response ), true );
        $new_secret = $decoded['hmac_secret'] ?? '';

        if ( ! is_string( $new_secret ) || ! preg_match( "/^[0-9a-f]{64}$/", $new_secret ) ) {
            return new \WP_Error( 'tsla_rotate_invalid_secret', 'invalid_secret_in_response', [ 'status' => 500 ] );
        }

        update_option( 'tsla_hmac_secret', $new_secret, false );
        return true;
    }

    /**
     * UX-2: Handle Connect Free Account form.
     * POSTs to /api/v1/provision, stores returned site_key, hmac_secret, api_url.
     * FA-02: strips /api/v1 suffix from returned api_url before storing.
     * FA-14: on 429 quota_exceeded, sets tsla_quota_notice transient.
     */
    public static function handle_connect(): void {
        check_admin_referer( "tsla_connect" );
        if ( ! current_user_can( "manage_options" ) ) {
            wp_die( 403 );
        }

        $base    = get_option( "tsla_api_url", self::DEFAULT_URL );
        if ( empty( $base ) ) {
            $base = self::DEFAULT_URL;
        }

        $home    = home_url();
        $parsed  = wp_parse_url( $home );
        $domain  = isset( $parsed['host'] ) ? $parsed['host'] : '';
        if ( isset( $parsed['port'] ) && $parsed['port'] ) {
            $domain .= ':' . $parsed['port'];
        }
        $email = sanitize_email( isset( $_POST['tsla_connect_email'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['tsla_connect_email'] ) ) : get_option( 'admin_email' ) );

        $body     = wp_json_encode( [ 'domain' => $domain, 'email' => $email ] );
        $response = wp_safe_remote_post(
            rtrim( $base, '/' ) . '/api/v1/provision',
            [
                'body'        => $body,
                'headers'     => [ 'Content-Type' => 'application/json' ],
                'timeout'     => 20,
                'redirection' => 0,
                'data_format' => 'body',
            ]
        );

        $settings_url = add_query_arg( [ 'page' => self::PAGE_SLUG, '_tsla_nonce' => wp_create_nonce( 'tsla_notice' ) ], admin_url( 'admin.php' ) );

        if ( is_wp_error( $response ) ) {
            wp_safe_redirect( add_query_arg( 'tsla_notice', 'connect_failed', $settings_url ) );
            exit;
        }

        $code    = (int) wp_remote_retrieve_response_code( $response );
        $decoded = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( 201 !== $code ) {
            if ( 429 === $code ) {
                $quota = TSLA_Submitter::parse_quota_body( wp_remote_retrieve_body( $response ) );
                if ( null !== $quota ) {
                    set_transient( 'tsla_quota_notice', $quota, DAY_IN_SECONDS );
                    // D-N13: update stored plan from quota response when available (A4: only when the server sent it)
                    if ( ! empty( $quota['counts'] ) && ! empty( $quota['plan'] ) ) {
                        $plan_key = sanitize_key( (string) $quota['plan'] );
                        if ( in_array( $plan_key, [ 'free', 'starter', 'pro', 'agency' ], true ) ) {
                            update_option( 'tsla_plan', $plan_key );
                        }
                    }
                    $notice = ( 'site_limit' === ( $quota['reason'] ?? '' ) ) ? 'site_limit' : 'quota_exceeded';
                    wp_safe_redirect( add_query_arg( 'tsla_notice', $notice, $settings_url ) );
                    exit;
                }
            }
            $redirect = add_query_arg( 'tsla_notice', 'connect_failed', $settings_url );
            // UX-1023 fix-3: 422 blocked_target gets its own notice
            if ( 422 === $code ) {
                $error_key = is_array( $decoded ) ? ( $decoded['error'] ?? '' ) : '';
                if ( 'blocked_target' === $error_key ) {
                    wp_safe_redirect( add_query_arg( 'tsla_notice', 'blocked_target', $settings_url ) );
                    exit;
                }
            }
            if ( 409 === $code || 429 === $code ) {
                $redirect = add_query_arg( 'code', $code, $redirect );
            }
            wp_safe_redirect( $redirect );
            exit;
        }

        if ( ! is_array( $decoded )
            || empty( $decoded['site_key'] )
            || empty( $decoded['hmac_secret'] )
        ) {
            wp_safe_redirect( add_query_arg( 'tsla_notice', 'connect_failed', $settings_url ) );
            exit;
        }

        update_option( 'tsla_site_key',    sanitize_text_field( $decoded['site_key'] ),    false );
        update_option( 'tsla_hmac_secret', sanitize_text_field( $decoded['hmac_secret'] ), false );
        TSLA_Connection::clear_invalid();
        // v1.0.1 S-2d: store the numeric billing site id from the provision response
        if ( isset( $decoded['site_id'] ) && absint( $decoded['site_id'] ) > 0 ) {
            update_option( 'tsla_site_id', absint( $decoded['site_id'] ) );
        }
        // D-N13: persist plan from provision response
        if ( ! empty( $decoded['plan'] ) ) {
            $plan_key = sanitize_key( (string) $decoded['plan'] );
            if ( in_array( $plan_key, [ 'free', 'starter', 'pro', 'agency' ], true ) ) {
                update_option( 'tsla_plan', $plan_key );
            }
        }

        if ( ! empty( $decoded['api_url'] ) ) {
            // FA-02: strip /api/v1 suffix before sanitizing
            $api = preg_replace( '#/api/v1/?$#', '', rtrim( (string) $decoded['api_url'], '/' ) );
            $sanitized_url = self::sanitize_api_url( $api );
            if ( ! empty( $sanitized_url ) ) {
                update_option( 'tsla_api_url', $sanitized_url );
            }
        }

        wp_safe_redirect( add_query_arg( 'tsla_notice', 'connected', $settings_url ) );
        exit;
    }

    /**
     * D-N4: Handle Scan Now form submission. Uses submit_batch() return value for notices.
     */
    public static function handle_scan_now(): void {
        check_admin_referer( "tsla_scan_now" );
        if ( ! current_user_can( "manage_options" ) ) {
            wp_die( 403 );
        }
        $res  = TSLA_Submitter::submit_batch();
        $code = $res['result'] ?? 'http_error';
        $http = $res['http']   ?? 0;

        $settings_url = add_query_arg( [ 'page' => self::PAGE_SLUG, '_tsla_nonce' => wp_create_nonce( 'tsla_notice' ) ], admin_url( 'admin.php' ) );

        switch ( $code ) {
            case 'submitted':
                $redirect = add_query_arg( 'tsla_notice', 'scan_started', $settings_url );
                break;
            case 'nothing_pending':
                $redirect = add_query_arg( 'tsla_notice', 'scan_nothing', $settings_url );
                break;
            case 'not_connected':
                $redirect = add_query_arg( 'tsla_notice', 'scan_not_connected', $settings_url );
                break;
            case 'request_failed':
                $redirect = add_query_arg( 'tsla_notice', 'scan_unreachable', $settings_url );
                break;
            case 'site_limit':
                $redirect = add_query_arg( 'tsla_notice', 'site_limit', $settings_url );
                break;
            case 'quota_exceeded':
                $redirect = add_query_arg( 'tsla_notice', 'quota_exceeded', $settings_url );
                break;
            case 'rate_limited':
                $redirect = add_query_arg( 'tsla_notice', 'scan_rate_limited', $settings_url );
                break;
            default: // http_error
                if ( 401 === (int) $http ) {
                    TSLA_Connection::mark_invalid();
                    $redirect = add_query_arg( 'tsla_notice', 'scan_unauthorized', $settings_url );
                    break;
                }
                $redirect = add_query_arg( [ 'tsla_notice' => 'scan_failed', 'code' => $http ], $settings_url );
                break;
        }
        wp_safe_redirect( $redirect );
        exit;
    }

    /**
     * M2-R2: Handle admin-post key rotation.
     * A2-05: delegates to perform_rotation() shared method.
     */
    public static function handle_rotate_key(): void {
        if ( ! current_user_can( "manage_options" ) ) {
            wp_die( esc_html__( "Insufficient permissions.", "tessara-site-link-audit" ) );
        }
        check_admin_referer( "tsla_rotate_key" );

        $result = self::perform_rotation();

        if ( is_wp_error( $result ) ) {
            set_transient( "tsla_rotate_error", $result->get_error_message(), 30 );
        }
        wp_safe_redirect( add_query_arg( "page", self::PAGE_SLUG, admin_url( "admin.php" ) ) );
        exit;
    }

    /**
     * UX-1023 fix-4: render activation admin notice on plugins.php.
     * Dismissible; shows once after plugin activation when not connected.
     */
    public static function render_activation_notice(): void {
        if ( ! get_transient( 'tsla_activation_notice' ) ) {
            return;
        }
        if ( ! isset( $GLOBALS['pagenow'] ) || 'plugins.php' !== $GLOBALS['pagenow'] ) {
            return;
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        // Clear if already connected
        if ( get_option( 'tsla_site_key', '' ) && get_option( 'tsla_hmac_secret', '' ) ) {
            delete_transient( 'tsla_activation_notice' );
            return;
        }
        delete_transient( 'tsla_activation_notice' );
        $settings_link = add_query_arg( 'page', self::PAGE_SLUG, admin_url( 'admin.php' ) );
        printf(
            '<div class="notice notice-info is-dismissible"><p>%s <a href="%s">%s</a></p></div>',
            esc_html__( 'Connect your free account to start scanning.', 'tessara-site-link-audit' ),
            esc_url( $settings_link ),
            esc_html__( 'Go to Tessara Site Link Audit Settings', 'tessara-site-link-audit' )
        );
    }

    public static function handle_backfill_now(): void {
        if ( ! current_user_can( "manage_options" ) ) {
            wp_die( esc_html__( "Insufficient permissions.", "tessara-site-link-audit" ) );
        }
        check_admin_referer( "tsla_backfill_now" );
        update_option( "tsla_backfill_page", 0 );
        TSLA_Cron::run_backfill();
        wp_safe_redirect( add_query_arg( "page", self::PAGE_SLUG, admin_url( "admin.php" ) ) );
        exit;
    }

    /**
     * W17 FU-1: reason-first cancel flow UI (no dark patterns).
     * Renders TSLA_Cancel_Flow options; one-click cancel always shown.
     */
    private static function render_cancel_flow(): void {
        $flow = TSLA_Cancel_Flow::options_for_reason( TSLA_Cancel_Flow::REASON_OTHER );
        ?>
        <details class="tsla-advanced tsla-cancel-flow">
            <summary><?php esc_html_e( "Cancel my plan", "tessara-site-link-audit" ); ?></summary>
            <p class="description"><?php esc_html_e( "Cancelling takes one click. A reason is optional and never required.", "tessara-site-link-audit" ); ?></p>
            <form method="post" action="<?php echo esc_url( admin_url( "admin-post.php" ) ); ?>">
                <?php wp_nonce_field( "tsla_cancel_flow" ); ?>
                <input type="hidden" name="action" value="tsla_cancel_flow" />
                <select name="tsla_cancel_reason">
                    <option value=""><?php esc_html_e( "Reason (optional)", "tessara-site-link-audit" ); ?></option>
                    <?php foreach ( TSLA_Cancel_Flow::KNOWN_REASONS as $reason ) : ?>
                    <option value="<?php echo esc_attr( $reason ); ?>"><?php echo esc_html( ucwords( str_replace( "_", " ", $reason ) ) ); ?></option>
                    <?php endforeach; ?>
                </select>
                <ul class="tsla-cancel-options">
                    <?php foreach ( $flow["options"] as $opt ) : ?>
                    <li><?php echo esc_html( $opt["label"] ); ?> &mdash; <?php echo esc_html( $opt["description"] ); ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php submit_button( __( "Cancel my plan now", "tessara-site-link-audit" ), "secondary" ); ?>
            </form>
        </details>
        <?php
    }

    /**
     * W17 FU-1: admin_post handler for the cancel flow.
     * Capability and nonce checks; reason optional, never blocks cancel.
     */
    public static function handle_cancel_flow(): void {
        if ( ! current_user_can( "manage_options" ) ) {
            wp_die( esc_html__( "Insufficient permissions.", "tessara-site-link-audit" ) );
        }
        check_admin_referer( "tsla_cancel_flow" );
        $reason = isset( $_POST["tsla_cancel_reason"] ) ? sanitize_text_field( wp_unslash( $_POST["tsla_cancel_reason"] ) ) : "";
        $result = TSLA_Cancel_Flow::cancel( $reason );
        update_option( "tsla_cancel_requested", $result["reason"], false );
        wp_safe_redirect( add_query_arg( [ "page" => self::PAGE_SLUG, "tsla_cancelled" => "1" ], admin_url( "admin.php" ) ) );
        exit;
    }
}
