<?php
/**
 * Bulk fix + ignore reasons admin wiring. TSLA v1.2 real wiring pass
 * plus v1.2 close-out (TSLA-V12-CLOSE-PLUGIN-1-V2).
 *
 * Changes from base (TSLA-V12-WIRE-PLUGIN-1-V2):
 * - Nonce check BEFORE capability check.
 * - Payload includes owner_id, site_id, actor_user_id.
 * - Real tsla_apply_bulk_action listener registered here that updates the
 *   tsla_links table through $wpdb.
 * - Listener verifies owner_id/site_id/actor_user_id; returns strict boolean
 *   true only on success.
 * - Admin handler redirects to tsla_bulk_done only when result === true.
 *
 * Close-out changes (W4/W5):
 * - No plan gate in the admin handler or the listener (removed in 1.2.2, Guideline 5); previously a free,
 *   missing or unknown plan performs zero DB mutations, the listener result is
 *   not true, and the admin handler redirects to tsla_bulk_error (W4). Now available on every plan.
 * - Status writes use ONLY statuses the plugin really uses
 *   (pending, submitted, broken, warning, ok, skipped) (W5).
 * - The ignore decision is persisted durably in the tsla_ignored_links option,
 *   keyed by link id, with reason_code and reason_note; it is re-applied after
 *   every scan result pull (update/add of tsla_last_pull) so an ignored link
 *   stays out of the broken list (W5).
 * - An audit entry (actor_user_id, action, link ids, reason, timestamp) is
 *   appended to the tsla_audit_log option for every applied bulk action (W5).
 * - Fail closed on 0 matched rows: when no link row matched the given ids the
 *   listener returns false and the admin handler redirects to tsla_bulk_error (W5).
 * - owner_id: the payload owner_id is compared with the stored owner
 *   (absint(get_option('tsla_owner_id', 0))) and a mismatch is refused even for
 *   actors with manage_options; when tsla_owner_id is not stored, the current
 *   actor check applies instead. The site_id check is kept (W5).
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( 'ABSPATH' ) || exit;

class TSLA_Bulk_Ignore {

	const MAX_BATCH_SIZE      = 200;
	const MAX_REASON_NOTE_LEN = 240;
	const MAX_AUDIT_ENTRIES   = 500;
	const NONCE_ACTION        = 'tsla_bulk_ignore_action';
	const NONCE_FIELD         = 'tsla_bulk_ignore_nonce';

	/** @var string[] */
	protected $allowed_actions = array( 'ignore', 'unignore', 'acknowledge', 'mark_fixed' );

	/** @var string[] */
	protected $allowed_reasons = array(
		'false_positive',
		'intentional_redirect',
		'geo_restricted',
		'auth_walled',
		'temporary_maintenance',
		'other',
	);

	/**
	 * W5: map each bulk action to a status value the plugin REALLY uses.
	 * Real status set: pending, submitted, broken, warning, ok, skipped.
	 * - ignore / acknowledge -> 'skipped' (excluded from the broken list and
	 *   from re-submission, same as scan-level skips).
	 * - unignore -> 'pending' (re-queued for the next scan).
	 * - mark_fixed -> 'ok'.
	 *
	 * @var string[]
	 */
	protected $action_status_map = array(
		'ignore'      => 'skipped',
		'unignore'    => 'pending',
		'acknowledge' => 'skipped',
		'mark_fixed'  => 'ok',
	);

	/**
	 * Handle the admin-post bulk request.
	 * NONCE check FIRST, then capability check (SPEC req 4 / B21).
	 */
	public function handle_bulk_request() {
		// NONCE BEFORE CAPABILITY.
		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to perform bulk link actions.', 'tessara-site-link-audit' ), 403 );
		}

		$action = isset( $_POST['tsla_action'] )
			? sanitize_key( wp_unslash( $_POST['tsla_action'] ) )
			: '';
		if ( ! in_array( $action, $this->allowed_actions, true ) ) {
			wp_die( esc_html__( 'Unknown bulk action.', 'tessara-site-link-audit' ), 400 );
		}

		$reason_code = isset( $_POST['tsla_reason_code'] )
			? sanitize_key( wp_unslash( $_POST['tsla_reason_code'] ) )
			: '';
		if ( 'ignore' === $action && ! in_array( $reason_code, $this->allowed_reasons, true ) ) {
			wp_die( esc_html__( 'Unknown ignore reason.', 'tessara-site-link-audit' ), 400 );
		}

		$reason_note = isset( $_POST['tsla_reason_note'] )
			? sanitize_text_field( wp_unslash( $_POST['tsla_reason_note'] ) )
			: '';
		if ( strlen( $reason_note ) > self::MAX_REASON_NOTE_LEN ) {
			wp_die( esc_html__( 'Reason note is too long.', 'tessara-site-link-audit' ), 400 );
		}
		if ( 'ignore' === $action && 'other' === $reason_code && '' === trim( $reason_note ) ) {
			wp_die( esc_html__( 'A note is required for the Other reason.', 'tessara-site-link-audit' ), 400 );
		}

		$raw_ids  = isset( $_POST['tsla_link_ids'] ) && is_array( $_POST['tsla_link_ids'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['tsla_link_ids'] ) )
			: array();
		$link_ids = array();
		foreach ( $raw_ids as $raw_id ) {
			$clean = sanitize_text_field( $raw_id );
			if ( '' !== $clean && ! in_array( $clean, $link_ids, true ) ) {
				$link_ids[] = $clean;
			}
		}
		if ( empty( $link_ids ) || count( $link_ids ) > self::MAX_BATCH_SIZE ) {
			wp_die( esc_html__( 'Select between 1 and 200 links.', 'tessara-site-link-audit' ), 400 );
		}

		// Build payload with owner_id, site_id, actor_user_id (SPEC req 4).
		$stored_site_id = absint( get_option( 'tsla_site_id', 0 ) );
		$actor_user_id  = get_current_user_id();
		// owner_id: for single-site, the site's registered admin user id.
		$owner_id = absint( get_option( 'tsla_owner_id', $actor_user_id ) );

		$result = apply_filters(
			'tsla_apply_bulk_action',
			null,
			array(
				'action'        => $action,
				'link_ids'      => $link_ids,
				'reason_code'   => $reason_code,
				'reason_note'   => $reason_note,
				'owner_id'      => $owner_id,
				'site_id'       => $stored_site_id,
				'actor_user_id' => $actor_user_id,
			)
		);

		// Fail-closed: redirect to done only on strict true; otherwise tsla_bulk_error
		// (covers W5: zero matched rows => listener returns false => error).
		if ( true === $result ) {
			wp_safe_redirect( add_query_arg( 'tsla_bulk_done', rawurlencode( $action ), admin_url( 'admin.php?page=tessara-site-link-audit' ) ) );
		} else {
			wp_safe_redirect( add_query_arg( 'tsla_bulk_error', rawurlencode( $action ), admin_url( 'admin.php?page=tessara-site-link-audit' ) ) );
		}
		exit;
	}

	public function register() {
		add_action( 'admin_post_tsla_bulk_ignore', array( $this, 'handle_bulk_request' ) );
		// Real listener for tsla_apply_bulk_action filter.
		add_filter( 'tsla_apply_bulk_action', array( $this, 'apply_bulk_action_listener' ), 10, 2 );
		// W5 durability: scan result pulls (TSLA_Submitter::pull_results) update
		// tsla_links rows by url and then advance the tsla_last_pull cursor via
		// update_option()/add_option(). Hooking those option events re-applies
		// the stored ignore decisions right after every pull, so an ignored
		// link never re-enters the broken list.
		add_action( 'update_option_tsla_last_pull', array( $this, 'reapply_ignored_links' ), 10, 0 );
		add_action( 'add_option_tsla_last_pull', array( $this, 'reapply_ignored_links' ), 10, 0 );
	}


	/**
	 * Real tsla_apply_bulk_action listener.
	 *
	 * Applies the bulk action to the tsla_links table scoped by site, verifies
	 * owner/site/actor, persists the ignore decision + reason durably,
	 * writes an audit entry, and returns strict boolean true only when at
	 * least one link row actually matched (W4/W5).
	 *
	 * Unknown reason codes coming through the filter are NOT rejected here
	 * (the admin handler validates reasons for its own form); they are
	 * sanitized and recorded as given.
	 *
	 * @param mixed $current  Current filter value (null from base).
	 * @param array $payload  Action payload with keys: action, link_ids,
	 *                        reason_code, reason_note, owner_id, site_id, actor_user_id.
	 * @return bool           True on success; false otherwise.
	 */
	public function apply_bulk_action_listener( $current, $payload ) {
		global $wpdb;

		if ( ! is_array( $payload ) ) {
			return false;
		}

		$action        = isset( $payload['action'] ) ? (string) $payload['action'] : '';
		$link_ids      = isset( $payload['link_ids'] ) && is_array( $payload['link_ids'] )
			? $payload['link_ids'] : array();
		$owner_id      = isset( $payload['owner_id'] ) ? absint( $payload['owner_id'] ) : 0;
		$site_id       = isset( $payload['site_id'] ) ? absint( $payload['site_id'] ) : 0;
		$actor_user_id = isset( $payload['actor_user_id'] ) ? absint( $payload['actor_user_id'] ) : 0;

		if ( ! in_array( $action, $this->allowed_actions, true )
			|| empty( $link_ids )
			|| count( $link_ids ) > self::MAX_BATCH_SIZE ) {
			return false;
		}

		// Site check (kept, W5): payload site must equal the stored site.
		$stored_site_id = absint( get_option( 'tsla_site_id', 0 ) );
		if ( $site_id !== $stored_site_id ) {
			return false;
		}

		// W5 owner check: compare the payload owner_id with the stored owner and
		// refuse a mismatch even when the actor has manage_options. When
		// tsla_owner_id is not stored, fall back to the current actor check.
		$stored_owner_id = absint( get_option( 'tsla_owner_id', 0 ) );
		if ( $stored_owner_id > 0 && $owner_id !== $stored_owner_id ) {
			return false;
		}
		if ( $actor_user_id !== $stored_owner_id && ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		// W5: only statuses the plugin really uses.
		if ( ! isset( $this->action_status_map[ $action ] ) ) {
			return false;
		}
		$new_status = $this->action_status_map[ $action ];

		// Sanitize link_ids to unique positive integers.
		$int_ids = array_values( array_unique( array_filter( array_map( 'absint', $link_ids ) ) ) );
		if ( empty( $int_ids ) ) {
			return false;
		}

		$table   = $wpdb->prefix . 'tsla_links';
		$now     = gmdate( 'Y-m-d H:i:s' );
		$matched = 0;
		foreach ( $int_ids as $link_id ) {
			$rows = $wpdb->update(
				$table,
				array(
					'status'     => $new_status,
					'updated_at' => $now,
				),
				array( 'id' => $link_id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
			if ( false !== $rows ) {
				$matched += (int) $rows;
			}
		}

		// W5 fail-closed: no matched link row => false (never true for unknown ids).
		if ( $matched < 1 ) {
			return false;
		}

		$reason_code = isset( $payload['reason_code'] ) ? sanitize_key( $payload['reason_code'] ) : '';
		$reason_note = isset( $payload['reason_note'] )
			? substr( sanitize_text_field( (string) $payload['reason_note'] ), 0, self::MAX_REASON_NOTE_LEN )
			: '';

		// W5: persist the ignore decision durably, keyed by link id, with the
		// reason. reapply_ignored_links() re-applies it after every result pull.
		$decisions = get_option( 'tsla_ignored_links', array() );
		if ( ! is_array( $decisions ) ) {
			$decisions = array();
		}
		if ( 'ignore' === $action ) {
			foreach ( $int_ids as $link_id ) {
				$decisions[ $link_id ] = array(
					'reason_code'   => $reason_code,
					'reason_note'   => $reason_note,
					'actor_user_id' => $actor_user_id,
					'ignored_at'    => $now,
				);
			}
			update_option( 'tsla_ignored_links', $decisions, false );
		} elseif ( 'unignore' === $action ) {
			$changed = false;
			foreach ( $int_ids as $link_id ) {
				if ( isset( $decisions[ $link_id ] ) ) {
					unset( $decisions[ $link_id ] );
					$changed = true;
				}
			}
			if ( $changed ) {
				update_option( 'tsla_ignored_links', $decisions, false );
			}
		}

		// W5: audit log entry for EVERY applied bulk action.
		$audit = get_option( 'tsla_audit_log', array() );
		if ( ! is_array( $audit ) ) {
			$audit = array();
		}
		$audit[] = array(
			'actor_user_id' => $actor_user_id,
			'action'        => $action,
			'link_ids'      => $int_ids,
			'reason_code'   => $reason_code,
			'reason_note'   => $reason_note,
			'matched_rows'  => $matched,
			'timestamp'     => $now,
		);
		if ( count( $audit ) > self::MAX_AUDIT_ENTRIES ) {
			$audit = array_slice( $audit, -self::MAX_AUDIT_ENTRIES );
		}
		update_option( 'tsla_audit_log', $audit, false );

		return true;
	}

	/**
	 * W5 durability: re-apply the stored ignore decisions after a scan result
	 * pull. pull_results() overwrites tsla_links.status by url from the API
	 * payload, so without this a broken link that the admin ignored would
	 * reappear in the broken list. The stored decision (tsla_ignored_links)
	 * is what keeps it out: every id in it is forced back to 'skipped'.
	 */
	public function reapply_ignored_links() {
		global $wpdb;

		$decisions = get_option( 'tsla_ignored_links', array() );
		if ( ! is_array( $decisions ) || empty( $decisions ) ) {
			return;
		}
		$table = $wpdb->prefix . 'tsla_links';
		$now   = gmdate( 'Y-m-d H:i:s' );
		foreach ( array_keys( $decisions ) as $link_id ) {
			$link_id = absint( $link_id );
			if ( ! $link_id ) {
				continue;
			}
			$wpdb->update(
				$table,
				array(
					'status'     => 'skipped',
					'updated_at' => $now,
				),
				array( 'id' => $link_id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
		}
	}

	/**
	 * Render the reason selector options, escaped.
	 */
	public function render_reason_options( $selected = '' ) {
		$selected = sanitize_key( $selected );
		foreach ( $this->allowed_reasons as $reason ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $reason ),
				selected( $selected, $reason, false ),
				esc_html( ucwords( str_replace( '_', ' ', $reason ) ) )
			);
		}
	}
}
