<?php
/**
 * Uninstall Tessara Site Link Audit.
 * Removes all plugin options, cron events, transients, post/user meta and plugin tables,
 * including legacy blg_* names left behind by Broken Link Guard (in case the
 * migration to tsla_* names never ran). Handles multisite by looping every site.
 *
 * The legacy blg_* names are removed only when Broken Link Guard is not on this
 * install. While it is installed, active or not, all blg_* data belongs to it and
 * is left untouched.
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The plugin is not loaded during uninstall, so load the Broken Link Guard detection here.
require_once __DIR__ . '/includes/tsla-migrate.php';

/**
 * Remove this plugin's data for the current site.
 *
 * @param string[] $prefixes Data prefixes to remove. 'blg_' is passed only when Broken
 *                           Link Guard is not installed or active on this network.
 */
function tsla_uninstall_current_site( array $prefixes ): void {
	global $wpdb;

	$options = array(
		'site_key', 'hmac_secret', 'api_url', 'telemetry_optin', 'scan_cadence',
		'alert_email', 'backfill_page', 'db_version', 'plan', 'prev_cadence',
		'site_id', 'last_pull', 'last_pull_id', 'conn_invalid', 'owner_id',
		'ignored_links', 'audit_log', 'cancel_requested', 'settings',
		'scan_schedule', 'last_scan', 'hardening_flags', 'last_deleted_redirect',
		'redirects_schema_version', 'all_clear_digest_enabled',
		'all_clear_digest_unsubscribed', '404_counter_rows', '404_counter_rows_lock',
		'migrated_from_blg',
	);
	$transients = array(
		'quota_notice', 'rotate_error', 'plan_checked', 'plan_fail', 'cadence_notice',
		'activation_notice', 'scan_lock', 'scan_results_cache', 'remote_catalog',
		'404_counter_rows_queue',
	);
	$cron_hooks = array(
		'submit_batch', 'backfill', 'refresh_plan', 'daily_scan_event',
		'cleanup_event', '404_daily_prune',
	);

	foreach ( $prefixes as $prefix ) {
		foreach ( $options as $name ) {
			delete_option( $prefix . $name );
		}
		foreach ( $transients as $name ) {
			delete_transient( $prefix . $name );
		}
		foreach ( $cron_hooks as $hook ) {
			wp_clear_scheduled_hook( $prefix . $hook );
		}

		// Catch-all: remaining options, and transients including dynamic
		// *_nonce_* replay keys and *_wlock_* content locks.
		$like_plain = $wpdb->esc_like( $prefix ) . '%';
		$like_meta  = $wpdb->esc_like( '_' . $prefix ) . '%';
		$names      = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$like_plain,
				$like_meta,
				$wpdb->esc_like( '_transient_' . $prefix ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%',
				$wpdb->esc_like( '_transient__' . $prefix ) . '%',
				$wpdb->esc_like( '_transient_timeout__' . $prefix ) . '%'
			)
		);
		foreach ( (array) $names as $option_name ) {
			delete_option( (string) $option_name );
		}

		delete_post_meta_by_key( '_' . $prefix . 'divi_undo_snapshot' );
		delete_post_meta_by_key( '_' . $prefix . 'content_snapshot' );
		delete_metadata( 'user', 0, $prefix . 'review_prompt_dismissed', '', true );

		foreach ( array( 'links', 'redirects', 'scans', 'scan_urls', 'findings' ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $prefix . $suffix ) );
		}
	}
}

/**
 * Remove network-wide plugin data (multisite).
 *
 * @param string[] $prefixes Data prefixes to remove. 'blg_' is passed only when Broken
 *                           Link Guard is not installed or active on this network.
 */
function tsla_uninstall_network( array $prefixes ): void {
	global $wpdb;
	if ( empty( $wpdb->sitemeta ) ) {
		return;
	}
	$network_id = (int) get_current_network_id();
	foreach ( $prefixes as $prefix ) {
		delete_network_option( $network_id, $prefix . 'network_api_key' );
		// Only list this network's rows; wp_sitemeta is shared by all networks.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT meta_key FROM %i WHERE site_id = %d AND ( meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s )',
				$wpdb->sitemeta,
				$network_id,
				$wpdb->esc_like( $prefix ) . '%',
				$wpdb->esc_like( '_site_transient_' . $prefix ) . '%',
				$wpdb->esc_like( '_site_transient_timeout_' . $prefix ) . '%'
			)
		);
		foreach ( (array) $names as $meta_key ) {
			delete_network_option( $network_id, (string) $meta_key );
		}
	}
}

// Always remove the current tsla_ names. Add the legacy blg_ names only when Broken Link
// Guard is not installed or active anywhere on this network. Decided once, before any
// cleanup, because user meta and network options are shared by every site.
$tsla_prefixes = array( 'tsla_' );
if ( ! tsla_is_legacy_plugin_present( true ) ) {
	$tsla_prefixes[] = 'blg_';
}

if ( is_multisite() ) {
	// Current network only: get_sites() otherwise returns every network's sites.
	$tsla_site_ids = get_sites(
		array(
			'fields'     => 'ids',
			'number'     => 0,
			'network_id' => get_current_network_id(),
		)
	);
	foreach ( (array) $tsla_site_ids as $tsla_site_id ) {
		switch_to_blog( (int) $tsla_site_id );
		try {
			tsla_uninstall_current_site( $tsla_prefixes );
		} finally {
			restore_current_blog();
		}
	}
	tsla_uninstall_network( $tsla_prefixes );
} else {
	tsla_uninstall_current_site( $tsla_prefixes );
}
