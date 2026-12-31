<?php
/**
 * Tessara Site Link Audit - pure UI helper functions (Wave 61 lane A).
 *
 * These helpers contain no WordPress calls so they can be linted and unit
 * tested with `php -n` (see tests/test-ui-helpers.php). Callers escape all
 * output with the usual esc_* functions.
 *
 * @package tessara-site-link-audit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'tsla_ui_plan_labels' ) ) {

	/**
	 * Display labels for each plan tier.
	 *
	 * @return array<string,string>
	 */
	function tsla_ui_plan_labels(): array {
		return array(
			'free'    => 'Free',
			'starter' => 'Starter',
			'pro'     => 'Pro',
			'agency'  => 'Agency',
		);
	}

	/**
	 * Known monthly check limits per plan. 0 means "shown from server data
	 * only" - never invent a number the API did not send.
	 *
	 * @param string $plan Plan slug.
	 * @return int
	 */
	function tsla_ui_plan_monthly_limit( string $plan ): int {
		$limits = array(
			'starter' => 300000,
			'agency'  => 1000000,
		);
		return $limits[ $plan ] ?? 0;
	}

	/**
	 * One-line usage summary, e.g. "Starter plan: 1,234 of 300,000 checks used this month."
	 *
	 * @param string   $plan_label Display label.
	 * @param int|null $used       Checks used, or null when unknown.
	 * @param int      $limit      Monthly limit, 0 when unknown.
	 * @return string
	 */
	function tsla_ui_quota_summary( string $plan_label, ?int $used, int $limit ): string {
		if ( null !== $used && $limit > 0 ) {
			return sprintf( '%s plan: %s of %s checks used this month.', $plan_label, number_format( $used ), number_format( $limit ) );
		}
		if ( $limit > 0 ) {
			return sprintf( '%s plan: %s link checks per month. Usage details appear after your next scan.', $plan_label, number_format( $limit ) );
		}
		return sprintf( '%s plan. Usage and quota details appear here after your next scan.', $plan_label );
	}

	/**
	 * Human label for the next scheduled scan.
	 *
	 * @param int $next_ts Unix timestamp of the next scan (UTC).
	 * @param int $now_ts  Current Unix timestamp.
	 * @return string e.g. "2026-12-20 14:05 UTC (in 32 min)" or "due now".
	 */
	function tsla_ui_next_scan_label( int $next_ts, int $now_ts ): string {
		if ( $next_ts <= $now_ts ) {
			return 'due now';
		}
		$delta = $next_ts - $now_ts;
		if ( $delta < 3600 ) {
			$rel = sprintf( 'in %d min', (int) ceil( $delta / 60 ) );
		} elseif ( $delta < 86400 ) {
			$rel = sprintf( 'in about %d h', (int) round( $delta / 3600 ) );
		} else {
			$rel = sprintf( 'in about %d days', (int) round( $delta / 86400 ) );
		}
		return gmdate( 'Y-m-d H:i', $next_ts ) . ' UTC (' . $rel . ')';
	}

	/**
	 * Gate #12 footer links plus Guides, in display order.
	 *
	 * @return array<string,string> label => url.
	 */
	function tsla_ui_footer_links(): array {
		return array(
			'Guides'        => 'https://brokenlinkguard.com/guides/',
			'Support'       => 'https://brokenlinkguard.com/support/',
			'Privacy'       => 'https://brokenlinkguard.com/privacy.html',
			'Terms'         => 'https://brokenlinkguard.com/terms.html',
			'Refund Policy' => 'https://brokenlinkguard.com/refund.html',
		);
	}
}
