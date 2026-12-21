<?php
/**
 * Backward-compatible migration from Broken Link Guard 1.2.1 (blg_* names)
 * to Tessara Site Link Audit (tsla_* names).
 *
 * Runs on plugins_loaded (covers in-place file updates, where the activation
 * hook never fires) and at the start of activation. It is idempotent and
 * guarded by the tsla_migrated_from_blg option, so it does real work once.
 *
 * What moves:
 * - options blg_*            -> tsla_*   (single site and, per subsite, multisite)
 * - transients blg_*         -> tsla_*   (including dynamic blg_nonce_* / 404 queue)
 * - site options/transients  -> tsla_*   (network-wide, e.g. blg_network_api_key)
 * - post meta _blg_*         -> _tsla_*
 * - user meta blg_*          -> tsla_*
 * - tables {prefix}blg_links / {prefix}blg_redirects -> {prefix}tsla_*
 * - cron hooks blg_*         -> tsla_*   (same time, args and recurrence)
 * - stored cadence value blg_six_hourly -> tsla_six_hourly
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
 * Run the migration once per site (and once per network on multisite).
 */
function tsla_maybe_migrate_from_blg(): void {
	if ( '1' === (string) get_option( 'tsla_migrated_from_blg', '' ) ) {
		return;
	}
	if ( is_multisite() ) {
		$site_ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
		foreach ( (array) $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			try {
				tsla_migrate_current_site();
			} finally {
				restore_current_blog();
			}
		}
		tsla_migrate_network_storage();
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

	// Post meta and user meta.
	foreach ( array( $wpdb->postmeta, $wpdb->usermeta ) as $table ) {
		$keys = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i WHERE %i LIKE %s OR %i LIKE %s', 'meta_key', $table, 'meta_key', $wpdb->esc_like( '_blg_' ) . '%', 'meta_key', $wpdb->esc_like( 'blg_' ) . '%' ) );
		foreach ( (array) $keys as $key ) {
			$new = tsla_migrate_map_name( (string) $key );
			if ( null === $new ) {
				continue;
			}
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %s WHERE %i = %s', $table, 'meta_key', $new, 'meta_key', $key ) );
		}
	}

	// Custom tables.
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
		'tsla_site_key'       => '',
		'tsla_hmac_secret'    => '',
		'tsla_api_url'        => 'https://api.brokenlinkguard.com',
		'tsla_scan_cadence'   => 'weekly',
		'tsla_telemetry_optin' => '0',
		'tsla_backfill_page'  => '0',
		'tsla_site_id'        => '0',
	);
	if ( ! array_key_exists( $name, $defaults ) ) {
		return false === $value || '' === $value || null === $value;
	}
	return (string) $value === $defaults[ $name ];
}

/**
 * Move scheduled legacy cron events to the new hook names, keeping time,
 * arguments and recurrence (renaming a stored blg_* recurrence too).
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
 * Multisite: move network-wide legacy site options and site transients.
 */
function tsla_migrate_network_storage(): void {
	global $wpdb;
	if ( empty( $wpdb->sitemeta ) ) {
		return;
	}
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT meta_key, meta_value FROM %i WHERE meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s',
			$wpdb->sitemeta,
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
		$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT meta_id FROM %i WHERE meta_key = %s LIMIT 1', $wpdb->sitemeta, $new ) );
		if ( null === $exists ) {
			add_site_option( $new, maybe_unserialize( $row->meta_value ) );
		}
		delete_site_option( $key );
	}
}
