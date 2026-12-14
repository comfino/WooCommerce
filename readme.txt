=== ComfinoPay Payment Gateway ===
Contributors: comfino
Donate link: https://comfino.pl/
Tags: comfinopay, woocommerce, gateway, payment, bank
WC tested up to: 11.3.0
WC requires at least: 5.0
Stable tag: 4.5.0
Tested up to: 7.2
Requires at least: 5.0
Requires PHP: 7.1
License: GPLv3
License URI: http://www.gnu.org/licenses/gpl-3.0.html

ComfinoPay is an innovative payment method for customers of e-commerce stores! These are installment payments, deferred (buy now, pay later) and more.

== Description ==

ComfinoPay is an innovative payment method for customers of e-commerce stores! These are installment payments, deferred (buy now, pay later) and more.

= Why ComfinoPay? =
* Payment Marketplace, thanks to which your customers will be able to choose the most convenient and safe installment payment.
* Fast and secure verification process.
* Possibility to conduct advertising campaigns with the largest financial institutions in Poland.
* You will reach new customers.

== External services ==

This plugin is an interface to the ComfinoPay payment service, operated by ComfinoPay Sp. z o.o. (Warsaw, Poland). A ComfinoPay merchant account and API key are required. The plugin makes no request to ComfinoPay before an API key is entered in the plugin settings.

The plugin connects to:

* ComfinoPay API: `api-ecommerce.comfino.pl` (`api-ecommerce.craty.pl` in sandbox mode). Every request carries the shop's API key and a User-Agent with the plugin, WordPress, WooCommerce and PHP versions and the shop domain.
* ComfinoPay SDK: `sdk.comfino.pl` (`sdk.craty.pl` in sandbox mode). The customer's browser loads the payment form (paywall) and product widget scripts from it.

What is sent, and when:

* Payment: when a customer places an order with ComfinoPay, the plugin sends the order data needed to apply for financing: order number and total, cart items (name, quantity, price, category, image), delivery cost, and the customer's first and last name, e-mail address, phone number, IP address, tax ID (if given), billing and shipping address and whether the customer is logged in. The customer is then redirected to ComfinoPay to complete the application.
* Checkout and product pages: the paywall on the checkout page and the product widget (if enabled) are loaded from the ComfinoPay SDK and send the cart or product value to ComfinoPay to show the available offers. A functional cookie (`comfino_checkout_track_id`) links the payment form to the created order. Shopper journey analytics is off by default.
* Configuration: in the plugin settings, the API key is verified and the shop's available financial products and widget settings are fetched.
* Shop environment report: after the settings are saved and after a plugin update, the plugin sends a technical report used for support: plugin, WordPress, WooCommerce and PHP versions, active theme, checkout type (blocks or shortcode), HPOS status, whether WP-Cron is switched off, whether Action Scheduler is available and whether the request queue drain is scheduled, the names of installed plugins known to affect checkout, order numbering, caching or product options, and the address of a sample product page. It contains no customer data.
* Order cancellations: when an order paid with ComfinoPay is cancelled in the shop, the plugin asks ComfinoPay to cancel the financing application (order number only). If ComfinoPay cannot be reached, the cancellation is stored in the shop's database and sent again automatically (by a scheduled task every few minutes, after the next status update from ComfinoPay, or on a signed call to `/wp-json/comfino/processqueue`); a cancellation that still cannot be sent after 30 days is removed.
* Error reports: errors in communication with ComfinoPay and PHP errors in the plugin's own code are reported with technical details (error message, stack trace, API request and response). Personal data (names, e-mail addresses, phone numbers, addresses, tax IDs, IP addresses) and credentials are removed before sending. A report that ComfinoPay does not take at once is stored in the shop's database and sent again in the same way as an order cancellation. Orders submitted without the financing offer selected by the customer are reported as one daily summary (a count and the checkout type, no order or customer data).
* Payment window outages: when customers' browsers cannot load the ComfinoPay scripts, the plugin tells ComfinoPay which file failed, since when and how many times, at most once every 10 minutes, and once more when the scripts load again. No customer data is sent.
* New release check: at most once a day, after a shop manager opens the WordPress admin panel, the plugin asks ComfinoPay in the background for the latest plugin release to show an information notice. With the check it sends a short usage summary of that notice: the installed version, on which days the notice of a release was shown, whether its release notes were opened or it was closed, and when the plugin was updated (dates and counts only, no data about the shop's staff). The check is skipped when automatic updates are enabled for the plugin, and can be turned off with the `COMFINO_DISABLE_RELEASE_CHECK` constant or the `comfino_release_check_enabled` filter.
* Plugin removal: when the plugin is deleted, ComfinoPay is notified so that the shop's integration can be closed.
* Requests from ComfinoPay: ComfinoPay sends order status notifications to the shop and, for technical support, can read and change the plugin's presentation and diagnostic settings (never the API keys) and ask the shop to send its waiting cancellations and error reports. These requests are signed with the shop's API key and rejected when the signature is invalid. Every remote settings change is recorded on the Plugin diagnostics tab.
* Saving shopping cart (optional, off by default): when enabled, it is subject to its own regulations: https://cdn.comfino.pl/regulamin/Regulamin-Ratowanie-Koszyka.pdf

ComfinoPay terms of service: https://comfino.pl/regulamin/
ComfinoPay privacy policy: https://comfino.pl/polityka-prywatnosci-dla-kontrahentow/

== Changelog ==

4.5.0
Added
 * Order cancellations and error reports are retried automatically when ComfinoPay is temporarily unreachable. They wait in a new database table and are sent by a scheduled task every few minutes, after the next status update from ComfinoPay, or on a signed call to `/wp-json/comfino/processqueue` (for example from a system cron). A cancellation that still cannot be sent after 30 days is removed.
 * Waiting order cancellations and error reports are also sent on an ordinary visit to the shop once ComfinoPay answers again (the queue is checked at most once a minute), so they are sent even where WP-Cron is switched off and no system cron calls the plugin.
 * The shop environment report says whether WP-Cron is switched off, whether Action Scheduler is available and whether the request queue drain is scheduled.
 * The Plugin diagnostics tab shows the connection to ComfinoPay, the waiting cancellations and error reports, whether all plugin files come from the same release, the state of the new release check, the settings changed remotely by ComfinoPay (with the old and new values), rejected signed requests and orders submitted without the selected financing offer. An admin notice appears while order cancellations are on hold.
 * ComfinoPay stays available as a simple payment method when the shopper's browser cannot load the payment window from the ComfinoPay servers: the order is sent with the default financing offer and gets a private note. The shop tells ComfinoPay about such an outage, and about its end, at most once every few minutes, not for every shopper.
 * The paywall statistics switch is back in the payment settings, with a new option that shows shoppers a ComfinoPay checkbox to allow or refuse the shopper journey statistics themselves, for shops without their own cookie consent banner.
 * The promotion line under the product page widget follows the value of the shopper's cart.
 * Plugin logs also appear in WooCommerce > Status > Logs.
 * Added an "External services" section to this readme.

Changed
 * WooCommerce 5.0 or newer is required. Shops on older WooCommerce versions stay on 4.4.x.
 * API key fields are masked: a saved key is never shown, only its last four characters. Leaving a field empty keeps the saved key, and a new key is checked with ComfinoPay before it is saved. The test environment key can be removed with its "Remove saved key" checkbox.
 * The checkout payment label shows the names of all selected financing offers, separated by commas (no longer limited to two).
 * Before an order is marked as paid, its amount is checked; a mismatch leaves the order status unchanged and adds a private note.
 * A financing offer that does not fit the order is replaced with the default offer before the order is sent, and the change is noted on the order.
 * Item prices sent with an order match the prices charged for each cart line, and status updates from ComfinoPay are answered with the order's own cart and totals.
 * The ComfinoPay payment option is hidden for a few minutes while ComfinoPay does not answer, and comes back on its own.
 * Product pages can be served from a page cache: the values that belong to one shopper (price, cart, statistics identifiers) are loaded from `/wp-json/comfino/widgetsession` instead of being part of the page.
 * The new release notice points to the WordPress updates screen and the plugin's changelog on WordPress.org instead of GitHub.
 * The new release check was reworked: it runs in the background at most once a day per site, backs off after failures, keeps working on sites that lose transients, and can be turned off with the `COMFINO_DISABLE_RELEASE_CHECK` constant or the `comfino_release_check_enabled` filter. With the check the plugin sends a short usage summary of the update notice (on which days it was shown, whether its release notes were opened or it was closed, when the plugin was updated; dates and counts only). The notice is shown only to shop managers on the Dashboard, Plugins, Updates and WooCommerce settings screens, until it is closed.
 * The plugin no longer contacts ComfinoPay before an API key is entered.
 * Financing offer, widget type and creditor lists are refreshed at slightly different times in each shop, and storefront pages no longer fetch them to build the settings form.
 * The default payment texts from before the ComfinoPay rebrand are updated to ComfinoPay; a text you wrote yourself is kept.

Security
 * Removed the public `comfino_csp_script_nonce` filter and the `scriptNonce` key of the WooCommerce Blocks payment method data: the ComfinoPay scripts never used the nonce. Shops with a Content Security Policy allow the ComfinoPay hosts instead (see the documentation).
 * The plugin version is no longer revealed to requests that fail authorization.
 * Messages from ComfinoPay shown at checkout are escaped, and a failed payment call shows only predefined messages.
 * The order key of a "Pay for order" link is no longer written to the plugin logs.
 * The ComfinoPay checkout scripts are loaded with `crossorigin="anonymous"`.

Fixed
 * Paying for an existing order (the "Pay" link) uses that order's amount and products, not the current cart.
 * Uninstalling works when WooCommerce is inactive or already deleted: ComfinoPay is still notified and the settings are removed.
 * Plugin files from different releases (an interrupted upload) no longer break the shop pages: an admin notice asks to upload the plugin again.
 * An error on every REST request when another plugin passes an unexpected value to `rest_pre_serve_request`, and an error on pages where the database version cannot be read.
 * Error report codes are no longer cut by ComfinoPay, and the time in error reports is no longer masked.
 * An uncaught error on requests carrying a numeric server variable name ("strncmp(): Argument #2 must be of type string, int given" in the bundled HTTP request library).

Upgrade notes
 * No CDN, page cache or server rule may cache `/wp-json/comfino/widgetsession`, `/wp-json/comfino/sdkstatus` or `/wp-json/comfino/processqueue` (`/?rest_route=/comfino/...` on shops without pretty permalinks). The plugin sends them with `Cache-Control: no-store`.
 * If your shop used the `comfino_csp_script_nonce` filter, remove it: it is no longer called.

4.4.2
 * Direct redirect mode state is now sent with the order, so ComfinoPay can report it reliably.
 * Error-logging token refresh no longer repeats on every request after a failed or short-lived token claim.
 * Product types, widget types and creditors are cached for 1 hour when the API gives no cache lifetime.
 * Stronger masking of credentials and personal data (authorization headers, tokens, NIP, city) in logs and diagnostics.
 * Outbound request queue handles storage and reporting failures without losing or repeating requests.

4.4.1
 * Minor fixes and improvements.

4.4.0
 * Comfino is now ComfinoPay: names and messages use the new brand. Your settings, orders and integration are unchanged.
 * The ComfinoPay payment method at checkout can now show the current shop promotion and its amount.
 * Orders cancelled or rejected by ComfinoPay no longer send an unnecessary cancellation request back (all site languages).
 * Checkout no longer fails when a cart contains a deleted product or when ComfinoPay is temporarily unreachable.
 * The financing option used for an order now always matches what the customer selected, even with custom checkout templates.
 * Fixed an error on product pages: a product without a price (for example a variable product whose price is not set) no longer causes a fatal "Unsupported operand types: string * int" error when the product widget is displayed.
 * Customer data is now removed more thoroughly from error reports and logs sent to ComfinoPay (e-mail, phone, names, address, tax ID and IP address).
 * Error logs are now rotated automatically, so they no longer grow without limit, and logs and cached data are removed when the plugin is uninstalled.
 * Connection and response timeouts for ComfinoPay requests are now kept within safe limits.
 * The shop's server address is no longer included in the plugin configuration data or in error reports.
 * Custom CSS addresses are checked more strictly.
 * Fewer and more accurate error reports are sent to ComfinoPay.
 * Error details in the logs and error reports stay short and readable even when the ComfinoPay service answers with a whole web page.
 * Improved handling of API errors and error reporting.

4.3.3
 * Minor fixes and improvements.

4.3.2
 * Security: the address a customer is sent to after placing an order is now verified to be a genuine ComfinoPay payment address before the customer is redirected there. If it is not, the payment is stopped with an error message, and the cart and stock are left untouched so the customer can try again or pay another way.
 * Security: hardened the verification of requests coming from ComfinoPay. Requests are now rejected when the store has no matching payment key saved, and the test environment key is accepted only while test mode is switched on.

4.3.1
 * Multisite: network activation is now refused with a clear message, and installations that are already network activated show a warning in the admin. ComfinoPay only configures the site it is activated from, so it must be activated individually on each site in a network.
 * Added shop environment metadata to diagnostic reports sent to ComfinoPay, improving support and troubleshooting.
 * Improved billing/shipping address fallback handling for shops using third-party checkout plugins that delay saving address fields on the order (e.g., FunnelKit Checkout).
 * Randomized (jittered) the daily GitHub version check interval and added a short-lived lock to prevent duplicate/bursted checks under concurrent admin requests.
 * Added an option to disable the custom payment method text and instead select up to two financial product types whose names are shown in the checkout payment method label.
 * Added per-product-type cart value limits: admins can now define a minimum and maximum cart value for each financial product type separately (in addition to the global minimum cart amount), with a new management UI in the sale settings.

4.3.0
 * Paywall frontend migrated to V3 API and new frontend ComfinoPay SDK — faster loading, improved stability.
 * Fixed: paywall invisible when Cloudflare RocketLoader is active (added data-cfasync="false" to prevent async script deferral).
 * Fixed: paywall invisible or broken with JS optimization plugins (PhastPress, Autoptimize, WP Rocket) that bundle or defer scripts.
 * Fixed: paywall rendered inside hidden Elementor builder wrapper instead of the visible checkout — only the first visible paywall container is now used.
 * Fixed: paywall invisible or malfunctioning when Google Consent Management Platform (Google CMP) is active.
 * Fixed: paywall loan amount now updates correctly when cart items or shipping costs change.
 * Added support for strict Content Security Policy environments: shops using a nonce-based CSP can now propagate the nonce to the dynamically injected SDK script via the comfino_csp_script_nonce WordPress filter.
 * Added per-product-type installment term limits (allowedProductsConfig): admins can now restrict available installment terms per financial product type in the sale settings. Limits are enforced on both the paywall (financial products listing) and order creation.
 * Added direct redirect mode: when enabled, the full paywall offer browser is skipped and the customer is redirected straight to the ComfinoPay payment gateway with the default financial product.
 * Added a custom paywall CSS style option: admins can inject a custom CSS file into the paywall iframe (only URLs within the store domain are accepted).
 * Added a custom payment method text option, and centralized default logo handling for the ComfinoPay payment method.
 * Added a widget price attribute setting to fix cases where the installment widget showed a stale or incorrect price on pages that render the price asynchronously.
 * Improved delivery/shipping tax handling in cart calculations for more accurate offer amounts.
 * Payment tracking is now more reliable across the checkout flow (tracking ID kept consistent from cart to order), improving diagnostics when investigating payment issues.
 * Enhanced error logging sent to ComfinoPay with more context (severity level, error category, shop environment details), speeding up support and troubleshooting.
 * Improved compatibility with WooCommerce Blocks checkout and block-based themes.
 * Added product-level exclusion: admins can now exclude specific products by ID from ComfinoPay availability, in addition to existing category-based filtering.
