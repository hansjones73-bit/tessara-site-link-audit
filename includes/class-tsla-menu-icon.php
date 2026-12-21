<?php
/**
 * Admin menu icon size on every admin screen.
 *
 * The menu icon is a 1024x1024 image and WordPress does not size image menu icons, so the
 * size has to be set on every admin screen, not only on this plugin's own pages.
 *
 * @package TessaraSiteLinkAudit
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tessara-site-link-audit
 */

defined( 'ABSPATH' ) || exit;

final class TSLA_Menu_Icon {

	const CSS = '#adminmenu .toplevel_page_tessara-site-link-audit .wp-menu-image img{width:20px;height:20px;padding-top:7px;box-sizing:content-box}';

	public static function init(): void {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	public static function enqueue(): void {
		wp_register_style( 'tsla-menu-icon', false, array(), TSLA_VERSION );
		wp_enqueue_style( 'tsla-menu-icon' );
		wp_add_inline_style( 'tsla-menu-icon', self::CSS );
	}
}
