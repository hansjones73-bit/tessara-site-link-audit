<?php
/**
 * Plugin Name: Tessara Site Link Audit
 * Plugin URI:  https://brokenlinkguard.com/wordpress-broken-link-checker/
 * Description: Broken-link monitoring for WordPress. Link checks run on our servers; the plugin only does light local work.
 * Version:     1.2.2
 * Author:      Tessara LLC
 * Author URI:  https://tessarallc.com/
 * License:     GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 * Domain Path: /languages
 * Requires at least: 6.4
 * Requires PHP: 8.0
 */

defined( 'ABSPATH' ) || exit;

define( 'TSLA_VERSION',      '1.2.2' );
define( 'TSLA_PLUGIN_FILE',  __FILE__ );
define( 'TSLA_PLUGIN_DIR',   plugin_dir_path( __FILE__ ) );
define( 'TSLA_PLUGIN_URL',   plugin_dir_url( __FILE__ ) );
define( 'TSLA_MIN_WP',       '6.4' );
define( 'TSLA_MIN_PHP',      '8.0' );

function tsla_autoload( string $class ): void {
    $map = [
        'TSLA_Plugin'    => 'class-tsla-plugin',
        'TSLA_Extractor' => 'includes/class-tsla-extractor',
        'TSLA_Submitter' => 'includes/class-tsla-submitter',
        'TSLA_Cron'      => 'includes/class-tsla-cron',
        'TSLA_Admin'     => 'includes/class-tsla-admin',
        'TSLA_Content_Writer' => 'includes/class-tsla-content-writer',
        'TSLA_Unlink' => 'includes/class-tsla-unlink',
        'TSLA_Inline_Edit' => 'includes/class-tsla-inline-edit',
        'TSLA_Auth'      => 'includes/class-tsla-auth',
        'TSLA_Rest'      => 'includes/class-tsla-rest',
        'TSLA_Billing'   => 'includes/class-tsla-billing',
        'TSLA_Connection' => 'includes/class-tsla-connection',
        'TSLA_Menu_Icon' => 'includes/class-tsla-menu-icon',
        'TSLA_Full_CSV_Export' => 'includes/class-tsla-full-csv-export',
        'TSLA_Bulk_Ignore' => 'includes/class-tsla-bulk-ignore',
        'TSLA_Hardening' => 'includes/class-tsla-hardening',
        'TSLA_Elementor' => 'includes/class-tsla-elementor',
        'TSLA_Divi' => 'includes/class-tsla-divi',
        'TSLA_All_Clear_Digest' => 'includes/class-tsla-all-clear-digest',
        'TSLA_Cancel_Flow' => 'includes/class-tsla-cancel-flow',
        'TSLA_Redirects' => 'includes/class-tsla-redirects',
        'TSLA_WooCommerce' => 'includes/class-tsla-woocommerce',
    ];
    if ( isset( $map[ $class ] ) ) {
        require_once TSLA_PLUGIN_DIR . $map[ $class ] . '.php';
    }
}
spl_autoload_register( 'tsla_autoload' );

// Backward-compatible migration of legacy blg_* data (Broken Link Guard <= 1.2.1).
require_once TSLA_PLUGIN_DIR . 'includes/tsla-migrate.php';

register_activation_hook( __FILE__, [ 'TSLA_Plugin', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'TSLA_Plugin', 'deactivate' ] );

if ( function_exists( 'wp_initialize_site' ) ) {
    add_action( 'wp_initialize_site', [ 'TSLA_Plugin', 'on_initialize_site' ], 10, 2 );
} else {
    add_action( 'wpmu_new_blog', [ 'TSLA_Plugin', 'on_initialize_site' ], 10, 1 );
}

add_action( 'plugins_loaded', function (): void {
    tsla_maybe_migrate_from_blg();
    if ( version_compare( PHP_VERSION, TSLA_MIN_PHP, '<' ) ) {
        add_action( 'admin_notices', function (): void {
            $msg = sprintf( /* translators: %s: minimum PHP version */ __( 'Tessara Site Link Audit requires PHP %s or higher.', 'tessara-site-link-audit' ), TSLA_MIN_PHP );
            echo '<div class="notice notice-error"><p>' . esc_html( $msg ) . '</p></div>';
        } );
        return;
    }
    if ( version_compare( get_bloginfo( 'version' ), TSLA_MIN_WP, '<' ) ) {
        add_action( 'admin_notices', function (): void {
            $msg = sprintf( /* translators: %s: minimum WordPress version */ __( 'Tessara Site Link Audit requires WordPress %s or higher.', 'tessara-site-link-audit' ), TSLA_MIN_WP );
            echo '<div class="notice notice-error"><p>' . esc_html( $msg ) . '</p></div>';
        } );
        return;
    }
    TSLA_Plugin::get_instance()->init();
    // v1.2 modules: each registered exactly once.
    TSLA_Full_CSV_Export::register();
    ( new TSLA_Bulk_Ignore() )->register();
    ( new TSLA_Elementor() )->register();
    class_exists( 'TSLA_Divi' ); // TSLA_Divi self-registers its hooks at load time; never call its init here.
    TSLA_Redirects::maybe_upgrade();
    ( new TSLA_Redirects() )->register();
    ( new TSLA_WooCommerce() )->register();
} );

class TSLA_Plugin {
    private static ?TSLA_Plugin $instance = null;

    public static function get_instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function init(): void {
        TSLA_Extractor::init();
        TSLA_Submitter::init();
        TSLA_Cron::init();
        TSLA_Admin::init();
        TSLA_Unlink::init();
        TSLA_Inline_Edit::init();
        TSLA_Rest::init();
        TSLA_Billing::init();
        TSLA_Menu_Icon::init();
        TSLA_Connection::init();
    }

    /**
     * Create or update the links table for the current blog using exact dbDelta() syntax.
     *
     * @return array dbDelta() changeset.
     */
    public static function install_links_table(): array {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $table_links     = $wpdb->prefix . 'tsla_links';
        // dbDelta() needs 'CREATE TABLE <name> (' with no IF NOT EXISTS, one field per line,
        // two spaces after PRIMARY KEY, and named KEY definitions.
        $sql  = "CREATE TABLE {$table_links} (
";
        $sql .= "id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
";
        $sql .= "post_id BIGINT(20) UNSIGNED NOT NULL,
";
        $sql .= "url TEXT NOT NULL,
";
        $sql .= "status VARCHAR(32) NOT NULL DEFAULT 'pending',
";
        $sql .= "http_code SMALLINT(6) DEFAULT NULL,
";
        $sql .= "final_url TEXT DEFAULT NULL,
";
        $sql .= "last_checked DATETIME DEFAULT NULL,
";
        $sql .= "created_at DATETIME NOT NULL,
";
        $sql .= "updated_at DATETIME NOT NULL,
";
        $sql .= "PRIMARY KEY  (id),
";
        $sql .= "KEY post_id (post_id),
";
        $sql .= "KEY status_updated (status,updated_at)
";
        $sql .= ") {$charset_collate};";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        return dbDelta( $sql );
    }

    /**
     * Activate plugin tables, default options, and cron hooks for the current blog only.
     */
    public static function activate_site(): void {
        // Move legacy blg_* data for the current site first so activation defaults never shadow it.
        tsla_maybe_migrate_from_blg();
        TSLA_Redirects::install();
        update_option( TSLA_Redirects::SCHEMA_OPTION, TSLA_Redirects::SCHEMA_VERSION, false );
        self::install_links_table();

        // Add sensitive options with autoload disabled (security).
        add_option( 'tsla_site_key',    '', '', false );
        add_option( 'tsla_hmac_secret', '', '', false );
        add_option( 'tsla_api_url',     'https://api.brokenlinkguard.com' );
        add_option( 'tsla_scan_cadence', 'weekly' );
        add_option( 'tsla_telemetry_optin', '0' );
        add_option( 'tsla_alert_email', get_option( 'admin_email' ) );
        add_option( 'tsla_backfill_page', '0' );
        add_option( 'tsla_site_id', 0 );
        update_option( 'tsla_db_version', TSLA_VERSION );

        // UX-1023 fix-4: set activation notice transient
        set_transient( 'tsla_activation_notice', '1', HOUR_IN_SECONDS );

        // Schedule cron events via TSLA_Cron::activate().
        // This registers the tsla_fifteen_minutes schedule first, then wp_schedule_event.
        TSLA_Cron::activate();
        TSLA_Billing::activate();
    }

    public static function activate( $network_wide = false ): void {
        // Refuse activation gracefully (explain, then stop) when PHP or WordPress is too old.
        $tsla_problem = '';
        if ( version_compare( PHP_VERSION, TSLA_MIN_PHP, '<' ) ) {
            $tsla_problem = sprintf( /* translators: 1: minimum PHP version, 2: current PHP version */ __( 'Tessara Site Link Audit requires PHP %1$s or higher. This site runs PHP %2$s.', 'tessara-site-link-audit' ), TSLA_MIN_PHP, PHP_VERSION );
        } elseif ( version_compare( get_bloginfo( 'version' ), TSLA_MIN_WP, '<' ) ) {
            $tsla_problem = sprintf( /* translators: 1: minimum WordPress version, 2: current WordPress version */ __( 'Tessara Site Link Audit requires WordPress %1$s or higher. This site runs WordPress %2$s.', 'tessara-site-link-audit' ), TSLA_MIN_WP, get_bloginfo( 'version' ) );
        }
        if ( '' !== $tsla_problem ) {
            deactivate_plugins( plugin_basename( TSLA_PLUGIN_FILE ) );
            wp_die( esc_html( $tsla_problem ), esc_html__( 'Plugin activation failed', 'tessara-site-link-audit' ), array( 'back_link' => true ) );
        }

        if ( is_multisite() && $network_wide ) {
            // Current network only: get_sites() otherwise returns every network's sites.
            $site_ids = get_sites(
                array(
                    'fields'     => 'ids',
                    'number'     => 0,
                    'network_id' => get_current_network_id(),
                )
            );
            foreach ( (array) $site_ids as $site_id ) {
                switch_to_blog( (int) $site_id );
                try {
                    self::activate_site();
                } finally {
                    restore_current_blog();
                }
            }
            tsla_maybe_migrate_network_storage();
            return;
        }

        self::activate_site();
    }

    /**
     * Provision tables and options for a newly created subsite when network-activated.
     *
     * @param WP_Site|int $new_site New site object (wp_initialize_site) or blog ID (wpmu_new_blog).
     * @param array       $args     Optional site initialization arguments.
     */
    public static function on_initialize_site( $new_site, array $args = array() ): void {
        if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if ( ! is_plugin_active_for_network( plugin_basename( TSLA_PLUGIN_FILE ) ) ) {
            return;
        }
        $blog_id = ( $new_site instanceof WP_Site ) ? (int) $new_site->blog_id : (int) $new_site;
        if ( $blog_id <= 0 ) {
            return;
        }
        switch_to_blog( $blog_id );
        try {
            self::activate_site();
        } finally {
            restore_current_blog();
        }
    }

    /**
     * Clear scheduled cron hooks for the current blog only.
     */
    public static function deactivate_site(): void {
        wp_clear_scheduled_hook( 'tsla_submit_batch' );
        wp_clear_scheduled_hook( 'tsla_backfill' );
        wp_clear_scheduled_hook( 'tsla_refresh_plan' );
        // Legacy cron hooks from Broken Link Guard <= 1.2.1, only when legacy plugin is not active here.
        if ( ! tsla_is_legacy_plugin_active_on_current_site() ) {
            wp_clear_scheduled_hook( 'blg_submit_batch' );
            wp_clear_scheduled_hook( 'blg_backfill' );
            wp_clear_scheduled_hook( 'blg_refresh_plan' );
        }
    }

    public static function deactivate( $network_wide = false ): void {
        if ( is_multisite() && $network_wide ) {
            // Current network only: get_sites() otherwise returns every network's sites.
            $site_ids = get_sites(
                array(
                    'fields'     => 'ids',
                    'number'     => 0,
                    'network_id' => get_current_network_id(),
                )
            );
            foreach ( (array) $site_ids as $site_id ) {
                switch_to_blog( (int) $site_id );
                try {
                    self::deactivate_site();
                } finally {
                    restore_current_blog();
                }
            }
            return;
        }

        self::deactivate_site();
    }
}
