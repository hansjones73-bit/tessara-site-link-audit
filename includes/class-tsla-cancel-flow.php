<?php
/**
 * TSLA_Cancel_Flow - Reason-first cancel flow with no dark patterns.
 *
 * Presents a transparent, non-coercive cancel experience:
 * - Captures an optional structured cancel reason.
 * - Offers a pause or plan step-down option based on reason (non-coercive).
 * - ALWAYS keeps immediate one-click cancellation available.
 * - No dark patterns: cancel_now is always present and requires_reason is always false.
 *
 * @package TessaraSiteLinkAudit
 * @since   1.3.0
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( 'ABSPATH' ) || exit;

class TSLA_Cancel_Flow {

	/** Known cancel reasons. */
	const REASON_TOO_EXPENSIVE   = 'too_expensive';
	const REASON_NOT_USING       = 'not_using';
	const REASON_MISSING_FEATURE = 'missing_feature';
	const REASON_SWITCHING       = 'switching';
	const REASON_OTHER           = 'other';

	/** Valid reason codes. */
	const KNOWN_REASONS = array(
		self::REASON_TOO_EXPENSIVE,
		self::REASON_NOT_USING,
		self::REASON_MISSING_FEATURE,
		self::REASON_SWITCHING,
		self::REASON_OTHER,
	);

	/**
	 * Normalise a cancel reason string to a known code.
	 *
	 * Returns one of the REASON_* constants, or 'other' for unknown inputs.
	 *
	 * @param string $reason Raw reason from UI.
	 * @return string
	 */
	public static function normalize_reason( string $reason ): string {
		$r = strtolower( trim( $reason ) );
		return in_array( $r, self::KNOWN_REASONS, true ) ? $r : self::REASON_OTHER;
	}

	/**
	 * Return non-coercive pause/step-down options appropriate for the given reason.
	 *
	 * Always includes cancel_now so the user can cancel immediately.
	 * No scare-copy, guilt-tripping, or hidden cancel buttons.
	 *
	 * @param string $reason Normalised reason code.
	 * @return array {
	 *     @type bool   cancel_now_available Whether one-click cancel is available (always true).
	 *     @type bool   requires_reason      Whether a reason is required to proceed (always false).
	 *     @type array  options              Presented options (always includes cancel_now).
	 * }
	 */
	public static function options_for_reason( string $reason ): array {
		$options = array();

		switch ( $reason ) {
			case self::REASON_TOO_EXPENSIVE:
				$options[] = array(
					'id'          => 'pause_1_month',
					'label'       => 'Pause your plan for 1 month',
					'description' => 'Your account pauses; re-enable any time.',
				);
				$options[] = array(
					'id'          => 'downgrade_free',
					'label'       => 'Switch to Free',
					'description' => 'Keep scanning with up to 5,000 link checks/month, with checks up to weekly, at no cost.',
				);
				break;

			case self::REASON_NOT_USING:
				$options[] = array(
					'id'          => 'pause_3_months',
					'label'       => 'Pause for 3 months',
					'description' => 'Your plan resumes automatically after 3 months.',
				);
				break;

			case self::REASON_MISSING_FEATURE:
				$options[] = array(
					'id'          => 'submit_feedback',
					'label'       => 'Tell us what you need',
					'description' => 'Share your feature request; we read every one.',
				);
				break;

			default:
				// No specific step-down for other reasons - still offer cancel_now.
				break;
		}

		// Always append the immediate one-click cancel option.
		$options[] = array(
			'id'          => 'cancel_now',
			'label'       => 'Cancel my plan',
			'description' => __( 'Renewal stops. You keep your paid plan until the end of the billing period you paid for, unless the billing service ends it now.', 'tessara-site-link-audit' ),
		);

		return array(
			'cancel_now_available' => true,
			'requires_reason'      => false,
			'options'              => $options,
		);
	}

	/**
	 * Request cancellation from the billing service.
	 *
	 * Reason is optional and never blocks cancellation.
	 *
	 * @param string $reason Optional cancel reason.
	 * @return array { cancelled: bool, reason: string, code: string }
	 */
	public static function cancel( string $reason = '' ): array {
		$normalized = '' === trim( $reason ) ? '' : self::normalize_reason( $reason );
		$result     = TSLA_Billing::cancel_plan_now( $normalized );
		$code       = isset( $result['code'] ) ? (string) $result['code'] : 'failed';
		$confirmed  = isset( $result['ok'] ) && true === $result['ok'] && in_array( $code, array( 'scheduled', 'canceled' ), true );
		return array(
			'cancelled' => $confirmed,
			'reason'    => $normalized,
			'code'      => $code,
		);
	}
}
