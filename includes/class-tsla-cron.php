<?php
/**
 * TSLA_Cron - WP-Cron integration for Tessara Site Link Audit.
 * M2-R5: wp_schedule_event recurrence is "daily", not "tsla_backfill".
 * FA-08: recurrence() reads tsla_scan_cadence (hourly/daily/weekly); schedule_submit()
 *        and maybe_reschedule() keep the event in sync with the saved cadence.
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */
defined( "ABSPATH" ) || exit;

class TSLA_Cron {

    public static function init(): void {
        add_filter( "cron_schedules", [ __CLASS__, "add_schedules" ] );
        add_action( "tsla_submit_batch", [ "TSLA_Submitter", "submit_batch" ] );
        add_action( "tsla_backfill",    [ __CLASS__, "run_backfill" ] );
        // FA-08: reschedule when the cadence option is saved
        add_action( 'update_option_tsla_scan_cadence', [ __CLASS__, 'schedule_submit' ], 10, 0 );
        add_action( 'add_option_tsla_scan_cadence',    [ __CLASS__, 'schedule_submit' ], 10, 0 );
        add_action( 'admin_init',                      [ __CLASS__, 'maybe_reschedule' ] );
    }

    /**
     * FA-08: Return the validated scan recurrence name.
     * Reads tsla_scan_cadence; any supported schedule is honoured regardless of plan; default "daily".
     *
     * @return string
     */
    public static function recurrence(): string {
        $v = get_option( 'tsla_scan_cadence', "daily" );
        return is_string( $v ) && array_key_exists( $v, TSLA_Admin::allowed_frequencies() ) ? $v : "daily";
    }

    /**
     * FA-08: (Re)schedule tsla_submit_batch with the current recurrence.
     * Clears any existing event first so the interval is always fresh.
     */
    public static function schedule_submit(): void {
        wp_clear_scheduled_hook( 'tsla_submit_batch' );
        wp_schedule_event( time() + 60, self::recurrence(), 'tsla_submit_batch' );
    }

    /**
     * FA-08: Heal a stale or missing schedule (called on admin_init).
     * If the scheduled recurrence does not match tsla_scan_cadence, reschedule.
     */
    public static function maybe_reschedule(): void {
        if ( wp_get_schedule( 'tsla_submit_batch' ) !== self::recurrence() ) {
            self::schedule_submit();
        }
    }

    /**
     * Schedule cron events on plugin activation.
     * FA-08: uses self::schedule_submit() so recurrence follows tsla_scan_cadence.
     * M2-R5: backfill uses "daily" recurrence, never "tsla_backfill".
     */
    public static function activate(): void {
        add_filter( "cron_schedules", [ __CLASS__, "add_schedules" ] );

        self::schedule_submit();

        if ( ! wp_next_scheduled( "tsla_backfill" ) ) {
            wp_schedule_event( time() + 300, 'daily', 'tsla_backfill' );
        }
    }

    public static function add_schedules( array $schedules ): array {
        if ( ! isset( $schedules["tsla_six_hourly"] ) ) {
            $schedules["tsla_six_hourly"] = [
                "interval" => 21600,
                // Translate only from init on. cron_schedules can be read earlier (for example when
                // another plugin reads the schedules on plugins_loaded), and loading translations then logs a notice.
                "display"  => did_action( 'init' ) ? __( "Up to every 6 hours", "tessara-site-link-audit" ) : "Up to every 6 hours",
            ];
        }
        if ( ! isset( $schedules["tsla_fifteen_minutes"] ) ) {
            $schedules["tsla_fifteen_minutes"] = [
                "interval" => 900,
                "display"  => did_action( 'init' ) ? __( "Every 15 minutes", "tessara-site-link-audit" ) : "Every 15 minutes",
            ];
        }
        return $schedules;
    }

    public static function run_backfill(): void {
        $page     = (int) get_option( "tsla_backfill_page", 0 );
        $per_page = 20;

        $posts = new WP_Query( [
            // L14 K3: include all public CPTs so backfill covers custom content types too
            "post_type"      => array_values( get_post_types( [ 'public' => true ], 'names' ) ),
            "post_status"    => "publish",
            "posts_per_page" => $per_page,
            "offset"         => $page * $per_page,
            "fields"         => "ids",
            "orderby"        => "ID",
            "order"          => "ASC",
            "no_found_rows"  => true,
        ] );

        if ( empty( $posts->posts ) ) {
            update_option( "tsla_backfill_page", 0 );
            return;
        }

        foreach ( $posts->posts as $post_id ) {
            $post = get_post( $post_id );
            if ( $post instanceof \WP_Post ) {
                TSLA_Extractor::on_save_post( $post_id, $post );
            }
        }
        update_option( "tsla_backfill_page", $page + 1 );
    }
}
