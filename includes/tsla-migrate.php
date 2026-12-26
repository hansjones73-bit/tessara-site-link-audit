<?php
/**
 * Backward-compatible migration from Broken Link Guard 1.2.1 (blg_* names)
 * to Tessara Site Link Audit (tsla_* names).
 *
 * Runs on plugins_loaded (covers in-place file updates, where the activation
 * hook never fires) and at the start of activation for the current site only.
 * It is idempotent and guarded by the tsla_migrated_from_blg option, so it
 * does real work once per site and never touches other subsites on multisite.
 *
 * What moves (current site only):
 * - options blg_*            -> tsla_*
 * - transients blg_*         -> tsla_*   (including dynamic blg_nonce_* / 404 queue)
 * - post meta _blg_*         -> _tsla_*
 * - user meta blg_*          -> tsla_*   (standalone installs only; skipped on multisite)
 * - tables {prefix}blg_links / {prefix}blg_redirects -> {prefix}tsla_*
 * - cron hooks blg_*         -> tsla_*   (same time, args and recurrence)
 * - stored cadence value blg_six_hourly -> tsla_six_hourly
 * - site options/transients  -> tsla_*   (explicit network activation only, when legacy plugin is inactive network-wide)
 *
 * The legacy "blg" strings in this file are the OLD names being migrated.
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Map one legacy name to its new name, or return null when it is not legacy.
 *
 * @param string $name Stored name.
 * @return string|null
 */
function tsla_migrate_map_name( string $name ): ?string {
	if ( 0 === strpos( $name, 'blg_' ) ) {
		return 'tsla_' . substr( $name, 4 );
	}
	if ( 0 === strpos( $name, '_blg_' ) ) {
		return '_tsla_' . substr( $name, 5 );
	}
	return null;
}

/**
 * Whether the legacy Broken Link Guard plugin is active on the current blog.
 *
 * @return bool
 */
function tsla_is_legacy_plugin_active_on_current_site(): bool {
	if ( ! function_exists( 'is_plugin_active' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	return is_plugin_active( 'broken-link-guard/broken-link-guard.php' );
}

/**
 * Run the migration once for the current site only.
 *
 * Never iterates across multisite subsites, and skips migration if the legacy
 * plugin is still active on the current site.
 */
function tsla_maybe_migrate_from_blg(): void {
	if ( '1' === (string) get_option( 'tsla_migrated_from_blg', '' ) ) {
		return;
	}
	if ( tsla_is_legacy_plugin_active_on_current_site() ) {
		return;
	}
	tsla_migrate_current_site();
}

/**
 * Move every legacy row of the current site.
 */
function tsla_migrate_current_site(): void {
	global $wpdb;

	// Options and transients (transients are options named _transient_* / _transient_timeout_*).
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT option_name, option_value, autoload FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
			$wpdb->options,
			$wpdb->esc_like( 'blg_' ) . '%',
			$wpdb->esc_like( '_blg_' ) . '%',
			$wpdb->esc_like( '_transient_blg_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_blg_' ) . '%',
			$wpdb->esc_like( '_transient__blg_' ) . '%',
			$wpdb->esc_like( '_transient_timeout__blg_' ) . '%'
		)
	);
	foreach ( (array) $rows as $row ) {
		$name = (string) $row->option_name;
		$new  = null;
		foreach ( array( '_transient_timeout_', '_transient_' ) as $tp ) {
			if ( 0 === strpos( $name, $tp ) ) {
				$mapped = tsla_migrate_map_name( substr( $name, strlen( $tp ) ) );
				$new    = null === $mapped ? null : $tp . $mapped;
				break;
			}
		}
		if ( null === $new && 0 !== strpos( $name, '_transient' ) ) {
			$new = tsla_migrate_map_name( $name );
		}
		if ( null === $new ) {
			continue;
		}
		$value = maybe_unserialize( $row->option_value );
		if ( 'tsla_scan_cadence' === $new && 'blg_six_hourly' === $value ) {
			$value = 'tsla_six_hourly';
		}
		if ( 'tsla_prev_cadence' === $new && 'blg_six_hourly' === $value ) {
			$value = 'tsla_six_hourly';
		}
		$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT option_id FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $new ) );
		if ( null === $existing ) {
			$autoload = in_array( (string) $row->autoload, array( 'yes', 'on', 'auto-on', 'auto' ), true ) ? 'yes' : 'no';
			add_option( $new, $value, '', $autoload );
		} elseif ( tsla_migrate_new_is_default( $new, get_option( $new ) ) && ! tsla_migrate_new_is_default( $new, $value ) ) {
			// Activation of the renamed plugin may already have written an empty/default
			// value; keep the real legacy value in that case.
			update_option( $new, $value );
		}
		delete_option( $name );
	}

	// Post meta (per-blog). On multisite, $wpdb->usermeta is shared across all subsites,
	// so skip usermeta migration on multisite to avoid modifying users on subsites still
	// running the legacy plugin.
	$meta_tables = array( $wpdb->postmeta );
	if ( ! is_multisite() ) {
		$meta_tables[] = $wpdb->usermeta;
	}
	foreach ( $meta_tables as $table ) {
		$keys = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i WHERE %i LIKE %s OR %i LIKE %s', 'meta_key', $table, 'meta_key', $wpdb->esc_like( '_blg_' ) . '%', 'meta_key', $wpdb->esc_like( 'blg_' ) . '%' ) );
		foreach ( (array) $keys as $key ) {
			$new = tsla_migrate_map_name( (string) $key );
			if ( null === $new ) {
				continue;
			}
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %s WHERE %i = %s', $table, 'meta_key', $new, 'meta_key', $key ) );
		}
	}

	// Custom tables (per-blog $wpdb->prefix).
	foreach ( array( 'links', 'redirects' ) as $suffix ) {
		$old_table = $wpdb->prefix . 'blg_' . $suffix;
		$new_table = $wpdb->prefix . 'tsla_' . $suffix;
		$old_found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old_table ) ) );
		if ( $old_found !== $old_table ) {
			continue;
		}
		$new_found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $new_table ) ) );
		if ( $new_found !== $new_table ) {
			$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $old_table, $new_table ) );
		} elseif ( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $new_table ) ) ) {
			// New table exists but is empty (fresh activation): move legacy rows in, then drop legacy.
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i SELECT * FROM %i', $new_table, $old_table ) );
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $old_table ) );
		}
		// If both tables hold data, keep both; uninstall removes the legacy table.
	}

	tsla_migrate_cron_hooks();

	update_option( 'tsla_migrated_from_blg', '1', false );
}

/**
 * Whether a value equals the default written by activation for that option.
 *
 * @param string $name  New option name.
 * @param mixed  $value Stored value.
 */
function tsla_migrate_new_is_default( string $name, $value ): bool {
	$defaults = array(
		'tsla_site_key'        => '',
		'tsla_hmac_secret'     => '',
		'tsla_api_url'         => 'https://api.brokenlinkguard.com',
		'tsla_scan_cadence'    => 'weekly',
		'tsla_telemetry_optin' => '0',
		'tsla_backfill_page'   => '0',
		'tsla_site_id'         => 0,
	);
	if ( ! array_key_exists( $name, $defaults ) ) {
		return false;
	}
	return (string) $defaults[ $name ] === (string) $value;
}

/**
 * Move scheduled blg_* cron events on the current site to tsla_* hooks.
 */
function tsla_migrate_cron_hooks(): void {
	$crons = _get_cron_array();
	if ( ! is_array( $crons ) ) {
		return;
	}
	foreach ( $crons as $timestamp => $hooks ) {
		if ( ! is_array( $hooks ) ) {
			continue;
		}
		foreach ( $hooks as $hook => $events ) {
			$new_hook = tsla_migrate_map_name( (string) $hook );
			if ( null === $new_hook || ! is_array( $events ) ) {
				continue;
			}
			foreach ( $events as $event ) {
				$args     = isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array();
				$schedule = isset( $event['schedule'] ) ? $event['schedule'] : false;
				if ( is_string( $schedule ) && null !== tsla_migrate_map_name( $schedule ) ) {
					$schedule = tsla_migrate_map_name( $schedule );
				}
				wp_unschedule_event( (int) $timestamp, (string) $hook, $args );
				if ( $schedule ) {
					wp_schedule_event( (int) $timestamp, $schedule, $new_hook, $args );
				} else {
					wp_schedule_single_event( (int) $timestamp, $new_hook, $args );
				}
			}
		}
	}
}

/**
 * Multisite network-activation helper: migrate network-wide legacy site options
 * only when the legacy plugin is not active on any site in the network.
 */
function tsla_maybe_migrate_network_storage(): void {
	if ( ! is_multisite() ) {
		return;
	}
	if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( is_plugin_active_for_network( 'broken-link-guard/broken-link-guard.php' ) ) {
		return;
	}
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
			if ( tsla_is_legacy_plugin_active_on_current_site() ) {
				return;
			}
		} finally {
			restore_current_blog();
		}
	}
	tsla_migrate_network_storage();
}

/**
 * Multisite: move network-wide legacy site options and site transients.
 */
function tsla_migrate_network_storage(): void {
	global $wpdb;
	if ( empty( $wpdb->sitemeta ) ) {
		return;
	}
	// Scope every sitemeta read to the current network only. wp_sitemeta is shared by
	// all networks, so an unscoped query could read another network's legacy rows.
	$network_id = (int) get_current_network_id();
	$missing    = new stdClass();
	$rows       = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT meta_key, meta_value FROM %i WHERE site_id = %d AND ( meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s )',
			$wpdb->sitemeta,
			$network_id,
			$wpdb->esc_like( 'blg_' ) . '%',
			$wpdb->esc_like( '_site_transient_blg_' ) . '%',
			$wpdb->esc_like( '_site_transient_timeout_blg_' ) . '%'
		)
	);
	foreach ( (array) $rows as $row ) {
		$key = (string) $row->meta_key;
		$new = null;
		foreach ( array( '_site_transient_timeout_', '_site_transient_' ) as $tp ) {
			if ( 0 === strpos( $key, $tp ) ) {
				$mapped = tsla_migrate_map_name( substr( $key, strlen( $tp ) ) );
				$new    = null === $mapped ? null : $tp . $mapped;
				break;
			}
		}
		if ( null === $new && 0 !== strpos( $key, '_site_transient' ) ) {
			$new = tsla_migrate_map_name( $key );
		}
		if ( null === $new ) {
			continue;
		}
		// Existence uses a unique sentinel default, so a stored falsey value
		// (false, 0, '', '0') is never mistaken for a missing option, and the read
		// is scoped to the current network by get_network_option().
		$exists = get_network_option( $network_id, $new, $missing ) !== $missing;
		if ( ! $exists ) {
			add_network_option( $network_id, $new, maybe_unserialize( $row->meta_value ) );
			// Only remove the legacy row once the new option is confirmed present on
			// this network; if the write did not land, keep the legacy value.
			$exists = get_network_option( $network_id, $new, $missing ) !== $missing;
			if ( ! $exists ) {
				continue;
			}
		}
		// The new option is present on the current network (already there or just
		// migrated), so the current network's legacy row can be removed. Other
		// networks' rows are never touched.
		delete_network_option( $network_id, $key );
	}
}
