<?php
/**
 * Backward-compatible migration from Broken Link Guard (blg_* names)
 * to Tessara Site Link Audit (tsla_* names).
 *
 * Runs on plugins_loaded (covers in-place file updates, where the activation
 * hook never fires) and at the start of activation for the current site only.
 * It is idempotent and guarded by the tsla_migrated_from_blg option, so it
 * does real work once per site and never touches other subsites on multisite.
 *
 * While Broken Link Guard is installed (active or not), its data is only copied
 * to tsla_* names and never renamed, moved, unscheduled or deleted. The legacy
 * names are removed only when Broken Link Guard is no longer on this install.
 *
 * Only exact names Broken Link Guard actually uses (plus its dynamic blg_wlock_*
 * content locks and blg_nonce_* replay transients) are migrated or cleaned up;
 * unrelated blg_* names belonging to any other plugin are never touched.
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Known static option names used by Broken Link Guard (1.0.2.3 through 1.2.5).
 *
 * @return string[]
 */
function tsla_blg_option_names(): array {
	return array(
		'blg_site_key',
		'blg_hmac_secret',
		'blg_api_url',
		'blg_telemetry_optin',
		'blg_scan_cadence',
		'blg_alert_email',
		'blg_backfill_page',
		'blg_db_version',
		'blg_plan',
		'blg_plan_status',
		'blg_prev_cadence',
		'blg_site_id',
		'blg_last_pull',
		'blg_last_pull_id',
		'blg_conn_invalid',
		'blg_owner_id',
		'blg_ignored_links',
		'blg_audit_log',
		'blg_cancel_requested',
		'blg_cancel_at',
		'blg_cancel_reason',
		'blg_removed_urls',
		'blg_settings',
		'blg_scan_schedule',
		'blg_last_scan',
		'blg_hardening_flags',
		'blg_last_deleted_redirect',
		'blg_redirects_schema_version',
		'blg_all_clear_digest_enabled',
		'blg_all_clear_digest_unsubscribed',
		'blg_404_counter_rows',
		'blg_404_counter_rows_lock',
	);
}

/**
 * Known static transient names used by Broken Link Guard (1.0.2.3 through 1.2.5).
 *
 * @return string[]
 */
function tsla_blg_transient_names(): array {
	return array(
		'blg_quota_notice',
		'blg_rotate_error',
		'blg_plan_checked',
		'blg_plan_fail',
		'blg_cadence_notice',
		'blg_activation_notice',
		'blg_scan_lock',
		'blg_scan_results_cache',
		'blg_remote_catalog',
		'blg_404_counter_rows_queue',
	);
}

/**
 * Known post meta keys used by Broken Link Guard.
 *
 * @return string[]
 */
function tsla_blg_post_meta_keys(): array {
	return array(
		'_blg_divi_undo_snapshot',
		'_blg_content_snapshot',
		'_blg_link_backup',
	);
}

/**
 * Known user meta keys used by Broken Link Guard.
 *
 * @return string[]
 */
function tsla_blg_user_meta_keys(): array {
	return array(
		'blg_review_prompt_dismissed',
	);
}

/**
 * Known multisite network option names used by Broken Link Guard.
 *
 * @return string[]
 */
function tsla_blg_network_option_names(): array {
	return array(
		'blg_network_api_key',
	);
}

/**
 * Known WP-Cron hook names used by Broken Link Guard.
 *
 * @return string[]
 */
function tsla_blg_cron_hooks(): array {
	return array(
		'blg_submit_batch',
		'blg_backfill',
		'blg_refresh_plan',
		'blg_daily_scan_event',
		'blg_cleanup_event',
		'blg_404_daily_prune',
	);
}

/**
 * Whether an option name belongs to Broken Link Guard (static list or dynamic blg_wlock_<post_id>).
 *
 * @param string $name Option name.
 * @return bool
 */
function tsla_is_known_blg_option( string $name ): bool {
	if ( in_array( $name, tsla_blg_option_names(), true ) ) {
		return true;
	}
	return 1 === preg_match( '/^blg_wlock_[0-9]+$/', $name );
}

/**
 * Whether a transient name belongs to Broken Link Guard (static list or dynamic blg_nonce_<hex>).
 *
 * @param string $name Transient name (without _transient_ prefix).
 * @return bool
 */
function tsla_is_known_blg_transient( string $name ): bool {
	if ( in_array( $name, tsla_blg_transient_names(), true ) ) {
		return true;
	}
	return 1 === preg_match( '/^blg_nonce_[0-9a-f]{32,64}$/i', $name );
}

/**
 * Whether a wp_options.option_name row belongs to Broken Link Guard (option or transient row).
 *
 * @param string $option_name Stored wp_options.option_name.
 * @return bool
 */
function tsla_is_known_blg_option_row( string $option_name ): bool {
	foreach ( array( '_transient_timeout_', '_transient_' ) as $tp ) {
		if ( 0 === strpos( $option_name, $tp ) ) {
			return tsla_is_known_blg_transient( substr( $option_name, strlen( $tp ) ) );
		}
	}
	return tsla_is_known_blg_option( $option_name );
}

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
 * Whether plugin headers belong to Broken Link Guard or its multisite companion.
 *
 * Headers are used, not only the folder name, so a renamed folder is still found.
 *
 * @param array $data Plugin headers from get_plugins() or get_mu_plugins().
 * @return bool
 */
function tsla_is_legacy_plugin_header( array $data ): bool {
	$name   = isset( $data['Name'] ) ? trim( (string) $data['Name'] ) : '';
	$domain = isset( $data['TextDomain'] ) ? trim( (string) $data['TextDomain'] ) : '';
	return 0 === stripos( $name, 'Broken Link Guard' ) || 'broken-link-guard' === strtolower( $domain );
}

/**
 * List installed Broken Link Guard plugin files, whether or not they are active.
 *
 * On multisite the plugin files are shared by every site.
 *
 * @return string[] Plugin basenames.
 */
function tsla_get_legacy_plugin_files(): array {
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$files = array();
	foreach ( get_plugins() as $file => $data ) {
		// validate_plugin() confirms the file still exists when the list is cached.
		if ( tsla_is_legacy_plugin_header( (array) $data ) && ! is_wp_error( validate_plugin( (string) $file ) ) ) {
			$files[] = (string) $file;
		}
	}
	// The standard location counts as installed even if its headers cannot be read.
	$standard = 'broken-link-guard/broken-link-guard.php';
	if ( ! in_array( $standard, $files, true ) ) {
		$valid = validate_plugin( $standard );
		if ( ! is_wp_error( $valid ) || 'plugin_not_found' !== $valid->get_error_code() ) {
			$files[] = $standard;
		}
	}
	return $files;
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
	if ( is_plugin_active( 'broken-link-guard/broken-link-guard.php' ) ) {
		return true;
	}
	// Loaded in this request: checks a renamed folder without scanning plugin headers.
	if ( defined( 'BLG_PLUGIN_FILE' ) && is_plugin_active( plugin_basename( (string) constant( 'BLG_PLUGIN_FILE' ) ) ) ) {
		return true;
	}
	foreach ( tsla_get_legacy_plugin_files() as $file ) {
		if ( is_plugin_active( $file ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Whether Broken Link Guard is on this install: loaded, installed or active.
 *
 * While this returns true, blg_* data belongs to that plugin and must not be
 * changed or deleted. Safe to call from uninstall.php, where neither plugin is loaded.
 *
 * @param bool $all_sites Also check for an active record on every site of the current network.
 * @return bool
 */
function tsla_is_legacy_plugin_present( bool $all_sites = false ): bool {
	if ( defined( 'BLG_PLUGIN_FILE' ) || class_exists( 'BLG_Plugin', false ) || function_exists( 'blg_ms_network_api_key' ) ) {
		return true;
	}
	if ( array() !== tsla_get_legacy_plugin_files() ) {
		return true;
	}
	foreach ( get_mu_plugins() as $data ) {
		if ( tsla_is_legacy_plugin_header( (array) $data ) ) {
			return true;
		}
	}
	// Covers an active plugin whose files are briefly missing, for example during an update.
	if ( tsla_is_legacy_plugin_active_on_current_site() ) {
		return true;
	}
	if ( ! $all_sites || ! is_multisite() ) {
		return false;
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
				return true;
			}
		} finally {
			restore_current_blog();
		}
	}
	return false;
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
 * Migrate known Broken Link Guard rows of the current site.
 *
 * Copies only while Broken Link Guard is installed; moves when it is not.
 * Unrelated blg_* names are never migrated or deleted.
 */
function tsla_migrate_current_site(): void {
	global $wpdb;
	$keep_legacy = tsla_is_legacy_plugin_present();

	// Options and transients (filtered strictly against the Broken Link Guard allowlist).
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT option_name, option_value, autoload FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
			$wpdb->options,
			$wpdb->esc_like( 'blg_' ) . '%',
			$wpdb->esc_like( '_transient_blg_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_blg_' ) . '%'
		)
	);
	foreach ( (array) $rows as $row ) {
		$name = (string) $row->option_name;
		if ( ! tsla_is_known_blg_option_row( $name ) ) {
			continue;
		}
		$new = null;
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
		// The telemetry option is retired. Never copy it into this plugin.
		if ( 'blg_telemetry_optin' === $name ) {
			if ( ! $keep_legacy ) {
				delete_option( $name );
			}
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
		if ( ! $keep_legacy ) {
			delete_option( $name );
		}
	}

	// Post meta (per-blog) and user meta (standalone only). On multisite, $wpdb->usermeta
	// is shared across all subsites, so skip usermeta migration on multisite.
	$meta_targets = array(
		array(
			'table'     => $wpdb->postmeta,
			'id_column' => 'post_id',
			'keys'      => tsla_blg_post_meta_keys(),
		),
	);
	if ( ! is_multisite() ) {
		$meta_targets[] = array(
			'table'     => $wpdb->usermeta,
			'id_column' => 'user_id',
			'keys'      => tsla_blg_user_meta_keys(),
		);
	}
	foreach ( $meta_targets as $target ) {
		$table     = $target['table'];
		$id_column = $target['id_column'];
		foreach ( $target['keys'] as $key ) {
			$new = tsla_migrate_map_name( (string) $key );
			if ( null === $new ) {
				continue;
			}
			if ( $keep_legacy ) {
				// Copy, leaving the legacy rows in place. NOT EXISTS keeps a repeated run from adding duplicates.
				$wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i ( %i, meta_key, meta_value ) SELECT src.%i, %s, src.meta_value FROM %i src WHERE src.meta_key = %s AND NOT EXISTS ( SELECT 1 FROM %i dst WHERE dst.%i = src.%i AND dst.meta_key = %s )',
						$table,
						$id_column,
						$id_column,
						$new,
						$table,
						$key,
						$table,
						$id_column,
						$id_column,
						$new
					)
				);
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
		if ( $new_found !== $new_table && $keep_legacy ) {
			$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i LIKE %i', $new_table, $old_table ) );
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i SELECT * FROM %i', $new_table, $old_table ) );
		} elseif ( $new_found !== $new_table ) {
			$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $old_table, $new_table ) );
		} elseif ( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $new_table ) ) ) {
			// New table exists but is empty (fresh activation): copy legacy rows in. Drop the legacy
			// table only after a successful copy and when Broken Link Guard is not installed.
			$copied = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i SELECT * FROM %i', $new_table, $old_table ) );
			if ( false !== $copied && ! $keep_legacy ) {
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $old_table ) );
			}
		}
		// If both tables hold data, keep both; uninstall removes the legacy table only when
		// Broken Link Guard is not installed.
	}

	tsla_migrate_cron_hooks( $keep_legacy );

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
		'tsla_backfill_page'   => '0',
		'tsla_site_id'         => 0,
	);
	if ( ! array_key_exists( $name, $defaults ) ) {
		return false;
	}
	return (string) $defaults[ $name ] === (string) $value;
}

/**
 * Recreate scheduled known Broken Link Guard cron events on the current site as tsla_* hooks.
 *
 * @param bool $keep_legacy Leave the blg_* events scheduled.
 */
function tsla_migrate_cron_hooks( bool $keep_legacy ): void {
	$crons = _get_cron_array();
	if ( ! is_array( $crons ) ) {
		return;
	}
	$allowed_hooks    = tsla_blg_cron_hooks();
	$schedule_renames = array(
		'blg_six_hourly'      => 'tsla_six_hourly',
		'blg_fifteen_minutes' => 'tsla_fifteen_minutes',
	);
	foreach ( $crons as $timestamp => $hooks ) {
		if ( ! is_array( $hooks ) ) {
			continue;
		}
		foreach ( $hooks as $hook => $events ) {
			if ( ! in_array( (string) $hook, $allowed_hooks, true ) ) {
				continue;
			}
			$new_hook = tsla_migrate_map_name( (string) $hook );
			if ( null === $new_hook || ! is_array( $events ) ) {
				continue;
			}
			foreach ( $events as $event ) {
				$args     = isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array();
				$schedule = isset( $event['schedule'] ) ? $event['schedule'] : false;
				if ( is_string( $schedule ) && isset( $schedule_renames[ $schedule ] ) ) {
					$schedule = $schedule_renames[ $schedule ];
				}
				if ( ! $keep_legacy ) {
					wp_unschedule_event( (int) $timestamp, (string) $hook, $args );
				} elseif ( false !== wp_next_scheduled( $new_hook, $args ) ) {
					continue;
				}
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
 * Multisite: migrate known Broken Link Guard network options on the current network only.
 *
 * Copies only while Broken Link Guard is installed; moves when it is not.
 * Unrelated blg_* network options and site transients are never touched.
 */
function tsla_migrate_network_storage(): void {
	global $wpdb;
	if ( ! is_multisite() || empty( $wpdb->sitemeta ) ) {
		return;
	}
	// Scope every sitemeta read to the current network only. wp_sitemeta is shared by
	// all networks, so an unscoped query could read another network's legacy rows.
	$network_id  = (int) get_current_network_id();
	$keep_legacy = tsla_is_legacy_plugin_present( true );
	$missing     = new stdClass();

	foreach ( tsla_blg_network_option_names() as $key ) {
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT meta_key, meta_value FROM %i WHERE site_id = %d AND meta_key = %s LIMIT 1',
				$wpdb->sitemeta,
				$network_id,
				$key
			)
		);
		if ( ! $row ) {
			continue;
		}
		$legacy_val = maybe_unserialize( $row->meta_value );
		$new        = tsla_migrate_map_name( $key );
		if ( null === $new ) {
			continue;
		}
		// Existence uses a unique sentinel default, so a stored falsey value
		// (false, 0, '', '0') is never mistaken for a missing option, and the read
		// is scoped to the current network by get_network_option().
		$exists = get_network_option( $network_id, $new, $missing ) !== $missing;
		if ( ! $exists ) {
			add_network_option( $network_id, $new, $legacy_val );
			// Only remove the legacy row once the new option is confirmed present on
			// this network; if the write did not land, keep the legacy value.
			$exists = get_network_option( $network_id, $new, $missing ) !== $missing;
			if ( ! $exists ) {
				continue;
			}
		}
		// The new option is present on the current network (already there or just
		// migrated), so the current network's legacy row can be removed. Other
		// networks' rows are never touched. Broken Link Guard still needs its row while
		// it is installed, so keep it in that case.
		if ( ! $keep_legacy ) {
			delete_network_option( $network_id, $key );
		}
	}
}
