=== Tessara Site Link Audit ===
Contributors: brokenlinkguard
Donate link: https://brokenlinkguard.com/
Tags: broken link checker, broken links, link checker, dead links, seo
Requires at least: 6.4
Tested up to: 7.2
Stable tag: 1.2.2
Requires PHP: 8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find broken and dead links on your WordPress site, with optional off-site scanning by the hosted brokenlinkguard.com service, and fix them.

== Description ==

by [Tessara](https://tessarallc.com/)

Tessara Site Link Audit scans your WordPress posts, pages, and custom post types for broken links, so you can fix them before your visitors notice. Links that return 404 or 410, dead domains, redirect loops, and redirects that end on a 4xx, 5xx or unreachable page are reported as broken. A redirect that ends on a working 2xx page is OK and is not counted as a broken link. Link checks are an off-site cloud scan: they run on the servers of the hosted brokenlinkguard.com service, not on your site.

**Features:**

* Automated background scanning - no manual broken link checker needed
* Broken Links tab in your WordPress admin with one-click Edit Post links
* Automatic email alerts when new dead links are found
* Every local WP-Cron scan schedule (every 15 minutes, hourly, every 6 hours, daily, weekly) is available on every plan
* Bulk fix and ignore with required ignore reasons; batches capped at 200 links
* Elementor builder link extraction and Divi builder URL replace, unlink and undo
* Full link-history CSV export
* No ads, no telemetry, no external calls before opt-in

= Optional hosted service plans =

The plugin's local settings and features work without any plan. Off-site link checking requires connecting the plugin to the hosted brokenlinkguard.com service (operated by Tessara LLC). Paid plans are optional external hosted-service features only, such as more monthly link checks on the service, faster re-checks of existing links by the service, and support for more connected sites. They never unlock or restrict any feature that runs inside your WordPress site.

* Free: $0/month, up to 2,500 link checks per month; the service re-checks existing links up to about every 9 days
* Starter: $9/month; the service re-checks up to about every 2-3 days
* Pro: $25/month; the service re-checks up to about 10 hours
* Agency: $45/month, unlimited sites, 250,000 link checks per month cap; the service re-checks up to about 2 hours

Links in your posts and pages are re-checked in rotation, oldest-checked first, within your monthly checks and daily cap. The allowance is pooled per account, so more sites or links mean slower re-checks. You can trigger a scan of the next batch at any time with the Scan Now button.

= Hosted Service Re-check Cadence =

These intervals describe how often the hosted brokenlinkguard.com service re-checks existing links. They are not the local WP-Cron scan schedule, which you choose in Settings.

* Free: up to about every 9 days (up to 2,500 checks/month)
* Starter: up to about every 2-3 days
* Pro: up to about 10 hours
* Agency: up to about 2 hours

For example, an Agency account includes unlimited sites under a 250,000 link checks per month cap: 25,000 links across your sites are re-checked in rotation about every 4.1 days.

== Installation ==

1. Upload the `tessara-site-link-audit` folder to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to **Tessara Site Link Audit** in your admin menu.
4. Click **Connect Free Account** and enter your email to get started.
5. Click **Scan Now** to start your first scan. Your first full check finishes over the first few days.

== Frequently Asked Questions ==

= How often does it scan? =

Your site sends new and changed links to the hosted service on the local WP-Cron scan schedule you choose in Settings: every 15 minutes, hourly, every 6 hours, daily or weekly. Every schedule is available on every plan. How often the hosted service re-checks existing links depends on the optional service plan: Free up to about every 9 days, Starter up to about every 2-3 days, Pro up to about 10 hours and Agency up to about 2 hours, within your monthly allowance and daily cap. You can trigger a scan of the next batch at any time with the Scan Now button.

= Does scanning slow down my site? =

Only lightly. This is an off-site cloud scan: link checks run on our servers; the plugin only does light local work. It finds links when you save a post, keeps results in its own database table, and sends link URLs to our servers and fetches results in small batches through WP-Cron.

= What counts as a broken link? =

Links that return HTTP 404 or 410, or domains that no longer resolve, are flagged as broken after repeated checks. Server errors and timeouts are rechecked instead of being reported right away. A redirect that ends on a working 2xx page reports OK and is not counted as a broken link. A redirect loop, a redirect chain of more than 10 hops, or a redirect that ends on a 4xx, 5xx or unreachable target counts as broken. Other 4xx codes such as 400, 401, 405 and 406 show as warnings. Links that return 403 or 429, or a Cloudflare challenge page served with an error status, are marked "couldn't verify". A Cloudflare challenge page served with a success code (200 or 202) can show as working.

= Can I scan only certain post types? =

The plugin scans all published posts, pages, and registered public custom post types. Per-post-type filtering is on the roadmap for a future version.

= How do I cancel? =

Cancel by emailing support@brokenlinkguard.com.

= What personal data does the plugin collect? =

We use the URLs from your site to perform link checks. We store your site domain and email for account management. See our Privacy Policy at https://brokenlinkguard.com/privacy for details.

= How do I rotate my site key? =

You can rotate your site key from the **Advanced** settings tab. Click **Rotate Key** to generate a new HMAC secret. The plugin automatically uses the new key for all future requests.

= Is there a free plan? =

Yes. The hosted service's Free plan is $0/month and re-checks existing links up to about every 9 days, with up to 2,500 monthly checks (depends on your daily cap). No credit card required. Every local plugin feature and every local WP-Cron scan schedule works without a paid plan.

== Verification ==

Tessara Site Link Audit has been verified on a Docker-based staging environment running WordPress 7.2 with WP-CLI and PHPUnit. Plugin activation, settings and scan flows are covered by automated tests before each release.

== Screenshots ==

== Changelog ==

= 1.2.2 =
* Renamed the plugin to Tessara Site Link Audit (slug tessara-site-link-audit); all plugin functions, classes, options, hooks and handles now use the tsla_ / TSLA_ prefix, with automatic migration of data from Broken Link Guard 1.2.1.
* Guideline 5: removed plan-based limits on the local WP-Cron scan frequency and on bulk fix/ignore, Divi actions, the Elementor scan and CSV export. Paid brokenlinkguard.com plans are optional hosted-service features only.
* Readme: description and FAQ now agree that a redirect ending on a working 2xx page is OK, while redirect loops and redirects ending on 4xx, 5xx or unreachable targets are broken.
* Coexistence: while Broken Link Guard is installed, migration only copies its data, and deactivating or uninstalling this plugin leaves that data and its scheduled events in place.

= 1.2.1 =
* Responsive admin layout for 390px-wide screens.
* Release package excludes the tests/ directory.
* Admin UI refresh: emerald and slate design matching the Tessara Site Link Audit dashboard, Inter font stack with system fallbacks, card layout.
* Getting-started onboarding card, clearer empty states and error copy.
* Search, status filter and column sorting on the broken-links table.
* Scan schedule and plan usage card: tier name, usage vs limit, next scan time and upgrade path.
* Compliance footer with Privacy, Terms, Refund Policy, Support and Guides links on every plugin admin page.


= 1.2.0 =
* Full link-history CSV export (admin-post handler with capability and nonce checks).
* Bulk fix and ignore with required ignore reasons; batches capped at 200 links.
* Elementor builder link extraction and admin-only AJAX scan.
* Divi builder safe URL replace, unlink and undo snapshots.
* Hardening: new plugin options are written with autoload disabled; uninstall now removes all tsla_* options, transients, cron hooks and plugin tables.

= 1.0.2.4 =
* The Connect Free Account button now opens the Settings tab directly.
* The First scan in progress message is hidden until you connect your account.
* Connecting a fresh site to the Free plan no longer shows a Plan changed to free notice.

For full version history see changelog.txt.

== Upgrade Notice ==

= 1.2.0 =
CSV export, bulk fix/ignore, and Elementor/Divi support are local plugin features added in 1.2.0.

== External services ==

This plugin sends link URLs from your site to the Broken Link Guard hosted service API
(brokenlinkguard.com, operated by Tessara LLC) for off-site cloud scan checking. Connecting is optional for the plugin's local settings; off-site link checks and the optional paid hosted-service plans are provided by this external service. No personal data beyond
your site domain and admin email is transmitted. The plugin does not contact any
third-party services directly. All link checking is performed by Broken Link Guard
servers.

- Service: Broken Link Guard API (hosted service at brokenlinkguard.com)
- URL: https://api.brokenlinkguard.com
- Privacy Policy: https://brokenlinkguard.com/privacy
- Terms of Service: https://brokenlinkguard.com/terms
