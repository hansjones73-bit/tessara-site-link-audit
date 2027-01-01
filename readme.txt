=== Tessara Site Link Audit: Broken Links & Dead Link Finder ===
Contributors: brokenlinkguard
Donate link: https://brokenlinkguard.com/
Tags: broken links, dead links, 404 errors, link monitoring
Requires at least: 6.4
Tested up to: 7.2
Stable tag: 1.2.10
Requires PHP: 8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find broken links, dead links and 404s in WordPress. Link checks run on our servers, with email alerts and fixes from the Broken Links tab.

== Description ==

by [Tessara](https://tessarallc.com/)

Tessara Site Link Audit scans your WordPress posts, pages, and custom post types for broken links, so you can fix them before your visitors notice. Links that return 404 or 410, dead domains, redirect loops, and redirects that end on a 4xx, 5xx or unreachable page are reported as broken. A redirect that ends on a working 2xx page is OK and is not counted as a broken link. Link checks are an off-site cloud scan: they run on the servers of the hosted brokenlinkguard.com service, not on your site.

**Features:**

* Automated background scanning, so you don't have to check links by hand
* Broken Links tab in your WordPress admin with one-click Edit Post links
* Automatic email alerts when new dead links are found
* Every local WP-Cron scan schedule (every 15 minutes, hourly, every 6 hours, daily, weekly) is available on every plan
* Per-link Replace URL and Remove link (keeps the text), with Undo. Administrators can also change the status of links in batches of up to 200: ignore (a reason is required), unignore, acknowledge and mark as fixed; these bulk actions do not edit your content
* Works with the standard links saved by some page builders: reads recognized Elementor link fields and edits recognized Elementor and Divi links, with Undo; Elementor and Divi layouts may need manual edits
* Full link-history CSV export
* No ads, no telemetry, no external calls before opt-in

= Optional hosted service plans =

The plugin's local settings and features work without any plan. Off-site link checking requires connecting the plugin to the hosted brokenlinkguard.com service (operated by Tessara LLC). Paid plans are optional external hosted-service features only, such as more monthly link checks on the service, faster re-checks of existing links by the service, and support for more connected sites. They never unlock or restrict any feature that runs inside your WordPress site.

* Free: $0/month; checks up to weekly; up to 5,000 link checks per month; dashboard scans of up to 500 links; site crawls of up to 25 pages at depth 2
* Starter: $9/month; checks up to daily; up to 300,000 link checks per month; dashboard scans of up to 10,000 links; site crawls of up to 250 pages at depth 3
* Pro: $25/month; checks up to every 6 hours; up to 750,000 link checks per month; dashboard scans of up to 10,000 links; site crawls of up to 500 pages at depth 4
* Agency: $45/month; unlimited sites; checks up to hourly; up to 1,000,000 link checks per month; dashboard scans of up to 10,000 links; site crawls of up to 1,000 pages at depth 5

The scan and crawl numbers above are for scans you start from the brokenlinkguard.com dashboard. Links sent by this plugin are counted another way. The plugin sends them in batches of up to 50, and they count toward your monthly checks and daily cap. The service accepts up to 500 links in one request, on every plan.

Slack notifications and webhooks are available on the hosted service with Starter and above. SSL, mixed content and parked domain checks are available on the hosted service with Pro and Agency. These are optional hosted service features only.

Links in your posts and pages are re-checked in rotation, oldest-checked first, within your monthly checks and daily cap. Websites without a separate subscription share the account allowance. A website with its own subscription has its own allowance, except on Agency, where all sites share one allowance. Each plan's schedule is the fastest it runs. The service keeps a quarter of the daily cap and a tenth of the monthly checks for new links, so automatic re-checks can hold the full schedule for up to about 840 links on Free, 7,200 on Starter, 4,500 on Pro and 1,000 on Agency, counted across the sites that share an allowance. Above that, links are re-checked less often. You can trigger a scan of the next batch at any time with the Scan Now button.

= Hosted Service Re-check Cadence =

These intervals describe how often the hosted brokenlinkguard.com service re-checks existing links. They are not the local WP-Cron scan schedule, which you choose in Settings.

* Free: checks up to weekly (up to 5,000 checks/month)
* Starter: checks up to daily (up to 300,000 checks/month)
* Pro: checks up to every 6 hours (up to 750,000 checks/month)
* Agency: checks up to hourly (up to 1,000,000 checks/month)

For example, an Agency account includes unlimited sites sharing 1,000,000 link checks per month: 1,000 links on one site can be checked hourly, using at most 744,000 checks in a 31 day month.

== Installation ==

1. Upload the `tessara-site-link-audit` folder to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to **Tessara Site Link Audit** in your admin menu.
4. Click **Connect Free Account** and enter your email to get started.
5. Click **Scan Now** to start your first scan.

== Frequently Asked Questions ==

= How often does it scan? =

Your site sends new and changed links to the hosted service on the local WP-Cron scan schedule you choose in Settings: every 15 minutes, hourly, every 6 hours, daily or weekly. Every schedule is available on every plan. How often the hosted service re-checks existing links depends on the optional service plan: Free up to weekly, Starter up to daily, Pro up to every 6 hours and Agency up to hourly, within your monthly allowance and daily cap. Larger sites are re-checked less often. You can trigger a scan of the next batch at any time with the Scan Now button.

= Does scanning slow down my site? =

This is an off-site cloud scan: link checks run on our servers; the plugin collects and stores links locally. It finds links when you save a post, keeps results in its own database table, and sends link URLs to our servers and fetches results in small batches through WP-Cron.

= What counts as a broken link? =

Links that return HTTP 404 or 410, or domains that no longer resolve, are flagged as broken after repeated checks. Server errors and timeouts are rechecked instead of being reported right away. A redirect that ends on a working 2xx page reports OK and is not counted as a broken link. A redirect loop, a redirect chain of more than 10 hops, or a redirect that ends on a 4xx, 5xx or unreachable target counts as broken. Other 4xx codes such as 400, 401, 405 and 406 show as warnings. Links that return 403 or 429, or a Cloudflare challenge page served with an error status, are marked "couldn't verify". A Cloudflare challenge page served with a success code (200 or 202) can show as working.

= Can I scan only certain post types? =

The plugin scans all published posts, pages, and registered public custom post types.

= How do I cancel? =

Open the plugin's Settings tab, expand "Cancel my plan" and click "Cancel my plan now". The plugin confirms the cancellation with the billing service. Renewal stops and your paid plan stays active until the end of the billing period you paid for. You can also use Manage billing or email support@tessarallc.com.

= What personal data does the plugin collect? =

After you connect, the plugin sends your site domain, the email address you enter at Connect, the Alert Email from Settings, the link URLs in your published content and, if you pick one, a cancel reason. The External services section lists every field and when it is sent. Our Privacy Policy is at https://brokenlinkguard.com/privacy.

= How do I rotate my site key? =

You can rotate your site key from the **Advanced** settings tab. Click **Rotate Key** to generate a new HMAC secret. The plugin automatically uses the new key for all future requests.

= Is there a free plan? =

Yes. The hosted service's Free plan is $0/month and includes up to 5,000 monthly checks (depends on your daily cap), with checks of existing links up to weekly. Dashboard scans check up to 500 links, and site crawls cover up to 25 pages at depth 2. No credit card required. Every local plugin feature and every local WP-Cron scan schedule works without a paid plan.

== Screenshots ==

1. The Broken Links tab lists broken and warning links with the post, status, HTTP code and last check time. Each row has Replace URL and Remove link buttons.
2. After a link is replaced, an Undo button appears in the notice and under Recent link changes.
3. The Bulk link status form with two links selected, the Ignore action and a reason chosen.
4. The Settings tab on a connected site, with the alert email and scan frequency.
5. The Settings tab before connecting, with an email field and the Connect Free Account button.

== Changelog ==

= 1.2.10 =
* Renamed the plugin listing for search, updated tags and the short description, and added screenshots.

= 1.2.9 =
* Readme: the External services section now lists every field the plugin sends and when it is sent. This includes the alert email, the email entered at Connect and the cancel reason. What the plugin sends has not changed.
* Readme: the plan list now says that its link and page numbers are for dashboard scans, and how links sent by this plugin are counted.
* Readme: replaced two tags that are the names of other plugins.
* The security token on the Replace URL, Remove link and Undo forms is now sanitized before it is checked.

= 1.2.8 =
* Added a card on the plugin page that asks administrators once for a WordPress.org review. It can appear 3 days after install, once the first scan has finished and its results have been viewed. Either button closes it for good.
* The review card stores its state on your site only. It sends nothing to our servers.
* Corrected the check schedule wording. Plan schedules are the fastest rate, and larger sites are re-checked less often within the daily cap.

= 1.2.7 =
* Updated per-link editing and undo, with security and cleanup fixes.
* No longer creates the unused telemetry option on activation; deletes any leftover copy on upgrade, activation or uninstall.
* Added Acknowledge to the bulk status actions in Link tools and corrected the readme description of link editing, bulk actions and page builders.
* Updated the hosted service plan details, link and page limits, and check schedules.

= 1.2.5 =
* Removed unused Telemetry and All-Clear Digest checkboxes from Settings so every control matches active plugin behavior.
* Full link-history CSV export now falls back to exporting the local link table cleanly when the hosted export route returns 404.
* Remove link now unwraps recognized HTML anchor tags in Divi content instead of leaving empty href attributes, and undo snapshots are preserved when a replace or unlink matches zero links; other Divi layouts may need manual edits.

= 1.2.4 =
* Only published posts are scanned for links. Private, draft, pending, scheduled and other unpublished posts are skipped, and links from unpublished posts are not sent for checking.
* Users without permission to cancel the plan now get a clear permission error (HTTP 403) saying the plan was not cancelled, and no cancellation request is sent. Cancellation is shown only after the billing service confirms it.

= 1.2.3 =
* Added Link tools to the admin screen: per-link Replace URL and Remove link with Undo, bulk actions to ignore, unignore, acknowledge and mark as fixed in batches of up to 200, full link-history CSV export, extraction of recognized Elementor links, and replacement, removal and undo of recognized Divi links. Elementor and Divi layouts may need manual edits.
* "Cancel my plan now" sends a signed cancellation request to the billing service and shows success only after the service confirms it.
* Removed jQuery from the admin script and made billing labels translatable (includes the staged r12 changes).

= 1.2.2 =
* Renamed the plugin to Tessara Site Link Audit (slug tessara-site-link-audit); all plugin functions, classes, options, hooks and handles now use the tsla_ / TSLA_ prefix, with automatic migration of data from Broken Link Guard 1.2.1.
* Guideline 5: removed plan-based limits on the local WP-Cron scan frequency and on bulk status actions (ignore, unignore, acknowledge and mark as fixed), actions on recognized Divi links, scanning recognized Elementor links and CSV export. Paid brokenlinkguard.com plans are optional hosted-service features only.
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
* Per-link Replace URL and Remove link (keeps the text), with Undo. Administrators can also change the status of links in batches of up to 200: ignore (a reason is required), unignore, acknowledge and mark as fixed; these bulk actions do not edit your content.
* Added extraction of recognized Elementor link and text fields and an admin-only AJAX scan; Elementor layouts may need manual edits.
* Added URL replacement, link removal and undo snapshots for recognized Divi links; Divi layouts may need manual edits.
* Hardening: new plugin options are written with autoload disabled; uninstall now removes all tsla_* options, transients, cron hooks and plugin tables.

= 1.0.2.4 =
* The Connect Free Account button now opens the Settings tab directly.
* The First scan in progress message is hidden until you connect your account.
* Connecting a fresh site to the Free plan no longer shows a Plan changed to free notice.

For full version history see changelog.txt.

== Upgrade Notice ==

= 1.2.0 =
CSV export, per-link Replace URL and Remove link with Undo, bulk actions to ignore, unignore, acknowledge and mark as fixed in batches of up to 200, and handling of recognized Elementor and Divi links were added in 1.2.0 as local plugin features. Elementor and Divi layouts may need manual edits.

== External services ==

This plugin connects to the Broken Link Guard API at https://api.brokenlinkguard.com, run by Tessara LLC. The service checks your links off-site and handles the optional paid plans. Nothing is sent to it until an administrator connects the site. If you move from the older Broken Link Guard plugin, its existing connection is kept.

What is sent, and when:

* **Connect Free Account:** your site domain (with the port, if there is one) and the email address in the Connect form. The form starts with your WordPress admin email and you can change it.
* **Each scan:** up to 50 link, image and embedded frame URLs from your published content, and the Alert Email from Settings. The Alert Email starts as your WordPress admin email. URLs are sent as they appear in your content, including anything after a question mark. A scan runs on the schedule you choose in Settings, when you click Scan Now, and again after 60 seconds while links are still waiting.
* **Fetching results:** the time and ID of the last result received. This follows every scan, even when there are no new links to send.
* **Plan check:** your site ID. This runs once a day, when an administrator opens the plugin page, and when an upgrade finds that a plan is already active. If the plugin has no site ID yet, it first asks for one with your site key.
* **Upgrade:** the name of the plan you chose. **Manage billing:** no extra data.
* **Cancel my plan now:** the cancel reason, if you picked one, and a note that the paid plan may run to the end of the billing period.
* **Export full history (CSV):** your site ID.
* **Rotate Key:** your site key.

Every request after Connect is signed. It carries your site key or site ID, the time, a one-time code and a signature. The secret used to sign is not sent. WordPress adds its version number and your site address to every request, and the service sees the IP address of your web server.

The service can also send signed requests to your site, to deliver a link result or to confirm that the site is yours. For the second one, the plugin replies with a code made from your secret.

* Service: https://brokenlinkguard.com
* Terms of Service: https://brokenlinkguard.com/terms
* Privacy Policy: https://brokenlinkguard.com/privacy

**Stripe:** Upgrade and Manage billing send your browser to a payment page at checkout.stripe.com or billing.stripe.com. This happens only after you click. The plugin itself sends nothing to Stripe.

* Terms: https://stripe.com/legal
* Privacy Policy: https://stripe.com/privacy
