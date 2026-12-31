=== KairoSync for Mirakl ===
Contributors: kairostudiolab
Tags: woocommerce, marketplace, mirakl, stock sync, order sync
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
WC requires at least: 8.0
WC tested up to: 11.4
Stable tag: 0.3.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sync WooCommerce stock, prices, orders and tracking with Mirakl marketplaces (Carrefour, Leroy Merlin, Decathlon).

== Description ==

KairoSync connects your WooCommerce store with the marketplaces built on the Mirakl platform, using the official Mirakl Seller API.

**What it does**

* Sends your stock (STO01) and prices (PRI01) to the marketplace in the background, and shows the result of every import in a clear log.
* Optional per-marketplace price adjustment (for example, +12% to cover the marketplace commission).
* Imports marketplace orders (OR11) into WooCommerce (HPOS compatible) without duplicates.
* Accepts orders (OR21) manually from the order screen or automatically.
* Sends the tracking number (OR23) and confirms the shipment (OR24), manually or automatically when the order is marked Completed.
* Optional Mirakl operator presets that fill the marketplace name and a commonly used production API URL (the URL stays editable for sandbox or a different subdomain).
* "Simulate stock sync": a read-only dry-run that shows the SKUs, safety-stock quantities and prices that would be sent, without calling STO01. It also warns about empty SKUs, duplicate SKUs, grouped parents and grouped children without a SKU.
* Grouped products: the grouped parent is never sent as a Mirakl offer. Child products with a valid unique SKU are synced.
* Sync health monitor: tracks the last result, consecutive failures and error category (invalid API key, rate limit, marketplace 5xx, timeout, stalled WP-Cron). An admin notice explains the cause and how to fix it, and optional email alerts go to the site administrator.
* "Test connection and permissions" button with plain-language diagnosis of 401, 403 and 429 errors.
* Background jobs run with Action Scheduler (bundled with WooCommerce).
* Catalog reads are paginated for performance. There is no cap on marketplaces, SKUs or monthly orders.

Translations for WordPress.org installs are delivered by translate.wordpress.org. The ZIP downloaded from the author's website also includes Spanish (es_ES) and loads that bundled translation.

You need a seller account on the marketplace and an API key created in its Mirakl back office. KairoSync is an independent product and is not affiliated with, endorsed by or sponsored by Mirakl or any of the marketplaces mentioned.

== Installation ==

1. Install and activate WooCommerce.
1. Upload the plugin ZIP in Plugins > Add New > Upload, then activate it.
1. Go to WooCommerce > KairoSync, add your marketplace (base URL, API key and, if you have several shops, the shop_id).
1. Press "Test connection and permissions".
1. Make sure your products have a SKU that matches the offer SKU in the marketplace and manage stock in WooCommerce.

== Frequently Asked Questions ==

= Does it work with HPOS? =
Yes. The plugin only uses the WooCommerce order CRUD API and declares compatibility with custom order tables.

= Which products are synced? =
Published simple products and variations that have a SKU and manage stock (or are marked out of stock). Grouped parent products are skipped; their children are synced when they have a unique SKU. Duplicate SKUs are sent only once.

= Does the plugin send my API key anywhere else? =
No. The key is only sent to the marketplace URL you configure, over HTTPS.

= Does the plugin contact any server of the author? =
By default, no. It does not send telemetry. The optional external downtime monitor is off until you enable it. If you opt in, the plugin sends the site URL, plugin version, heartbeat time, the alert email you asked to verify, and the monitor site identifier, secret and request signature.

= Is there a limit on marketplaces, SKUs or orders? =
No. This plugin syncs every enabled marketplace, every eligible SKU and every new marketplace order. A separate optional add-on, "KairoSync for Mirakl Pro", distributed outside WordPress.org, maps WooCommerce carrier names to Mirakl operator codes and adds account-guardian and settlement-review dashboards. This plugin works fully without it. If that add-on is already installed, use add-on version 0.3.1 or newer with this plugin. Older add-on versions stay idle after this update; this plugin keeps syncing.

= Hooks for developers =
Filters: kairosync_admin_tabs. Actions: kairosync_render_tab_{tab}.

== Screenshots ==

1. Marketplaces tab: pick a Mirakl operator preset (Carrefour, Leroy Merlin, Decathlon and more) to fill the name and API URL, then add the key, shop_id and an optional price adjustment.
2. Test connection and permissions: plain-language diagnosis of the API key and permissions, plus "Sync stock now", "Sync prices now" and "Fetch orders now" buttons.
3. Settings tab: sync intervals, safety stock, send prices, auto-accept orders, automatic tracking, default carrier and sync-failure email alerts.
4. Diagnostics tab: simulate a stock sync and review the SKUs, quantities, prices and catalog warnings (empty or duplicate SKUs, grouped products) without writing to Mirakl.
5. Log tab: every import and order event with endpoint, reference and a readable message.
6. WooCommerce order screen: "KairoSync / Marketplace" box with carrier and tracking, and the "Send tracking and confirm shipment (Mirakl)" order action.

== External services ==

This plugin connects to the Mirakl marketplace API URL that you configure (for example https://your-marketplace.mirakl.net) to send stock and price files and to read and update orders. Data sent: SKUs, quantities, prices, order status, tracking numbers and carrier. Data received: orders including the buyer's shipping details. Each marketplace operator publishes its own seller terms and privacy policy in that operator's seller back office. Mirakl platform terms: https://mirakl.pactsafe.io/versions/67f641ab6f830fb9ecaf1e6e.pdf. Mirakl privacy policy: https://www.mirakl.com/privacy-policy/.

Optional external downtime monitor (off by default): if you enable it in Settings, the plugin contacts https://licenses.kairostudiolab.com to register the site, confirm ownership, send heartbeats and unregister when you disable, deactivate or uninstall. Data sent: site URL, plugin version, heartbeat time, the alert email you asked to verify, and the monitor site identifier, secret and request signature. The service may request https://your-site/wp-cron.php to try to recover a stalled WordPress cron. No Mirakl API keys, orders, products or customer data are sent. Terms of use: https://kairostudiolab.com/terminos. Privacy policy: https://kairostudiolab.com/privacidad.

The plugin does not send usage telemetry. The optional monitor never contacts the author's server unless you enable it in Settings. The plugin code is licensed under GPLv2 or later.

== Changelog ==

= 0.3.4 =
* The optional downtime monitor now sends only the data listed in Settings and in this readme. It stays off until you enable it.

= 0.3.3 =
* Removed the leftover usage-limit class, historical limit filters, monthly order counter, plan table and in-plugin upgrade link. Marketplaces, SKUs and orders stay unlimited.
* Review requests appear only on KairoSync screens. Sync-failure notices appear only on WooCommerce and KairoSync screens.
* The optional downtime monitor still requires an explicit opt-in and does not contact the author's server while it is off.
* WordPress.org package no longer includes bundled translations, the .pot template or the languages directory. Translations come from translate.wordpress.org. The website download still includes Spanish (es_ES).
* WordPress.org package header no longer declares Domain Path, because that folder is not shipped. The website download still declares Domain Path so the bundled Spanish translation loads.
* Sites that already use the separate Pro add-on need add-on 0.3.1 or newer with this version. Older add-on versions stay idle and show their existing notice; this plugin keeps syncing.

= 0.3.2 =
* The free plugin no longer limits marketplaces, SKUs or monthly orders. Enabled connections that were previously left unsynced run again.
* WordPress.org package: short description shortened, bundled translation files removed, and the plugin translation loader removed. Translations come from translate.wordpress.org.
* Sync health monitor per marketplace: last result, consecutive failures, HTTP category (401/403, 429, 5xx, timeout, stalled WP-Cron) and timestamps.
* Admin notice and optional wp_mail alerts (default on, recipient defaults to the site admin email, 3 consecutive failures, at most one email every 6 hours). Notices and counters reset when sync recovers.
* Grouped parents are never sent as Mirakl offers. Dry-run and diagnostics warn about empty SKUs, duplicate SKUs, skipped grouped parents and grouped children without a SKU.
* Security audit covering nonces, capabilities, prepared SQL, output escaping, secret handling and uninstall cleanup.
* Optional external downtime monitor (opt-in, off by default) so a verified email can still be sent if WordPress or WP-Cron stops completely.

= 0.3.1 =
* Optional Mirakl operator presets fill the marketplace name and a standard production API URL; the URL field remains editable.
* Diagnostics tab with a read-only "Simulate stock sync" that previews SKUs, safety stock and prices without posting to STO01.
* Discreet WordPress.org review notice after 7 days and 3 successful syncs, with "Remind me later" and "Do not show again".

= 0.3.0 =
* The free plugin contains no license or payment code and sends no data to any server of the author. Paid plans now live in the separate add-on "KairoSync for Mirakl Pro".
* Auto-accept, price adjustment per marketplace and automatic tracking are available to everyone.
* New Sync tab and hooks to add tabs (kairosync_admin_tabs).

= 0.2.0 =
* Spanish (es_ES) translation.

= 0.1.0 =
* First working skeleton: connection test, stock and price sync, order import, accept, tracking and shipment confirmation.
