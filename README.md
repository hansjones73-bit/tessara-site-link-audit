# Tessara Site Link Audit

Find broken and dead links on your WordPress site, with optional off-site scanning by the hosted brokenlinkguard.com service, and fix them.

by [Tessara](https://tessarallc.com/)

**Current version: 1.2.9**, available on WordPress.org: https://wordpress.org/plugins/tessara-site-link-audit/

Tessara Site Link Audit scans your WordPress posts, pages, and custom post types for broken links, so you can fix them before your visitors notice. Links that return 404 or 410, dead domains, redirect loops, and redirects that end on a 4xx, 5xx or unreachable page are reported as broken. A redirect that ends on a working 2xx page is OK and is not counted as a broken link. Link checks are an off-site cloud scan: they run on the servers of the hosted brokenlinkguard.com service, not on your site.

## Requirements

- WordPress 6.4 or later (tested up to 7.2)
- PHP 8.0 or later

## Installation

Install from WordPress.org: https://wordpress.org/plugins/tessara-site-link-audit/ (or search for "Tessara Site Link Audit" under **Plugins > Add New Plugin** in WordPress).

To install manually:

1. Upload the `tessara-site-link-audit` folder to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to **Tessara Site Link Audit** in your admin menu.
4. Click **Connect Free Account** and enter your email to get started.
5. Click **Scan Now** to start your first scan.

## Features

- Automated background scanning, so you don't have to check links by hand
- Broken Links tab in your WordPress admin, with an Edit Post link for each broken link
- Automatic email alerts when new dead links are found
- Every local WP-Cron scan schedule (every 15 minutes, hourly, every 6 hours, daily, weekly) is available on every plan
- Per-link Replace URL and Remove link (keeps the text), with Undo. Administrators can also change the status of links in batches of up to 200: ignore (a reason is required), unignore, acknowledge and mark as fixed; these bulk actions do not edit your content
- Works with the standard links saved by some page builders: reads recognized Elementor link fields and edits recognized Elementor and Divi links, with Undo; Elementor and Divi layouts may need manual edits
- Full link-history CSV export
- No ads, no telemetry, no external calls before opt-in

## Optional hosted service plans

The plugin's local settings and features work without any plan. Off-site link checking requires connecting the plugin to the hosted brokenlinkguard.com service (operated by Tessara LLC). Paid plans are optional external hosted-service features only, such as more monthly link checks on the service, faster re-checks of existing links by the service, and support for more connected sites. They never turn on or limit any feature that runs inside your WordPress site.

For current plan details, see the plugin page on WordPress.org: https://wordpress.org/plugins/tessara-site-link-audit/

## External services and privacy

This plugin sends link URLs from your site to the Broken Link Guard hosted service API (brokenlinkguard.com, operated by Tessara LLC) for off-site cloud scan checking. Connecting is optional for the plugin's local settings; off-site link checks and the optional paid hosted-service plans are provided by this external service. When you click Connect Free Account, the plugin sends your site's domain and the email in the Connect form (it starts as your admin email). Each batch of links it sends also includes your alert email, if you set one. Upgrading or canceling a paid plan from the plugin sends the plan you chose or the cancel reason you pick. WordPress adds its version and your site address to every request, and the service sees your web server's IP address. The plugin does not contact any third-party services directly. All link checking is performed by Broken Link Guard servers.

- Service: Broken Link Guard API (hosted service at brokenlinkguard.com)
- URL: https://api.brokenlinkguard.com
- Privacy Policy: https://brokenlinkguard.com/privacy
- Terms of Service: https://brokenlinkguard.com/terms

## Changelog

See the **Changelog** section of the plugin's [readme.txt](https://plugins.svn.wordpress.org/tessara-site-link-audit/tags/1.2.9/readme.txt) or the plugin page on WordPress.org. For full version history see [changelog.txt](https://plugins.svn.wordpress.org/tessara-site-link-audit/tags/1.2.9/changelog.txt).

## License

GPLv2 or later: https://www.gnu.org/licenses/gpl-2.0.html
