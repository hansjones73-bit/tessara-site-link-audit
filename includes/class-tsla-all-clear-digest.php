<?php
/**
 * TSLA_All_Clear_Digest - Optional "All-Clear" digest email mode.
 *
 * Toggleable per site/account, OFF by default. When enabled and a scan
 * found 0 broken links, sends a concise digest summarising the result.
 * Returns null (skips send) when disabled, when broken links were found,
 * when the recipient unsubscribed, or when the rate-limit window has not
 * elapsed since the last sent digest.
 *
 * @package TessaraSiteLinkAudit
 * @since   1.3.0
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( 'ABSPATH' ) || exit;

class TSLA_All_Clear_Digest {

	const OPTION_ENABLED = 'tsla_all_clear_digest_enabled';
	const OPTION_UNSUB = 'tsla_all_clear_digest_unsubscribed';
	const RATE_LIMIT_SECONDS = 86400;

	public static function is_enabled() {
		return '1' === get_option( self::OPTION_ENABLED, '0' );
	}

	public static function set_enabled( bool $enabled ) {
		update_option( self::OPTION_ENABLED, $enabled ? '1' : '0', false );
	}

	public static function is_unsubscribed( string $email ) {
		$list = (array) get_option( self::OPTION_UNSUB, array() );
		return in_array( strtolower( trim( $email ) ), array_map( 'strtolower', $list ), true );
	}

	public static function unsubscribe( string $email ) {
		$list   = (array) get_option( self::OPTION_UNSUB, array() );
		$normal = strtolower( trim( $email ) );
		if ( ! in_array( $normal, array_map( 'strtolower', $list ), true ) ) {
			$list[] = $normal;
			update_option( self::OPTION_UNSUB, $list, false );
		}
	}

	public static function build(
		string $email,
		int $broken_count,
		int $pages_scanned,
		int $now,
		int $last_sent = 0
	) {
		if ( ! self::is_enabled() ) {
			return null;
		}
		if ( $broken_count > 0 ) {
			return null;
		}
		if ( self::is_unsubscribed( $email ) ) {
			return null;
		}
		if ( $last_sent > 0 && ( $now - $last_sent ) < self::RATE_LIMIT_SECONDS ) {
			return null;
		}
		return sprintf(
			'0 broken links found across %d pages. Your site is in great shape!',
			(int) $pages_scanned
		);
	}
}
