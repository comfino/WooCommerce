## PLUGIN DOWNLOAD

Download the latest version of the plugin from the website: https://github.com/comfino/WooCommerce/releases or https://wordpress.org/plugins/comfino-payment-gateway

## INSTALLATION

On-line version of the documentation: https://comfino.pl/plugins/WooCommerce/en

Go to the `"Plugins"` tab, then click the `"Add Plugin -> Upload plugin"` button. Select the appropriate module file. The plugin will install automatically.

<img src="images/en/installation-1.png" alt="Installation" width="1000">
<img src="images/en/installation-2.png" alt="Installation" width="1000">

## CONFIGURATION

The configuration parameters of the module are grouped by categories corresponding to the tabs of the configuration panel: `"Payment settings"`, `"Sale settings"`, `"Widget settings"`, `"Abandoned cart settings"`, `"Developer settings"`.
The last tab `"Plugin diagnostics"` does not contain any parameters to be set and has an information-diagnostic function. It contains, among other things, a local error log and a list of the plugin's internal operations recorded in debug mode (debug mode log), additionally includes plugin installation, update and uninstallation logs.

Before using ComfinoPay payments, the module must be configured. You can do this by clicking `"Settings"` in the module info panel.

The most important field that must be filled in is the "Production Environment API Key" field from the `"Payment settings"` tab.
In the `"Developer settings"` tab, there is a second key field - `"Test environment API key"`.

Configuration parameter fields:

**PAYMENT SETTINGS**

* **Enable/Disable** — activity status of the ComfinoPay module (visibility on the list of payment methods in the basket)
* **Production environment API key** — a unique access key that allows the module to communicate with the ComfinoPay API (you will receive it from a ComfinoPay representative)
* **Custom payment label** — switch enabling a custom payment label text; when disabled, the checkout item label is built from the payment label product types selected instead
* **Payment text** — label displayed for ComfinoPay in the checkout payment method list (used only when the custom payment label is enabled)
* **Payment label product types** — financial product types whose names are shown in the checkout payment method label when the custom payment label is disabled; the names of all selected types are shown, separated by commas
* **Minimal amount in cart** — amount above which the ComfinoPay payment and widget will be displayed
* **Cart value limits per financial product type** — optional minimum/maximum cart value limits for each financial product type, applied on top of the global minimal cart amount
* **Order number** — Use customer-visible order reference instead of numeric order ID for ComfinoPay API integration. New orders only.

The saved API keys are never displayed. Below each key field you see the last four characters of the saved key. Leave the field empty to keep the saved key, or enter a new key to replace it: a new key is checked with ComfinoPay before it is saved, and an invalid key is not saved. The test environment key (in the `"DEVELOPER SETTINGS"` tab) can be removed with the "Remove saved key" checkbox.

**Paywall settings**
* **Direct redirect mode** — Do not display the ComfinoPay paywall. Disables the automatic display of the paywall on the payment summary, allowing you to proceed to the application without having to select one of ComfinoPay's financial products.
* **Paywall statistics** — lets the ComfinoPay product widget and the paywall in the checkout report their views and shopper interactions (e.g. offer and installment changes) to ComfinoPay. These statistics help optimize the widget and the paywall and thus increase sales. Linking product page visits with the checkout additionally requires the shopper's consent to analytics cookies in your shop. Off by default; only the shop administrator can turn it on
* **Statistics consent for shoppers** — shows a ComfinoPay checkbox next to the widget and the ComfinoPay payment option, with which shoppers allow or refuse the shopper journey statistics themselves; the decision is kept in the shopper's browser for 12 months and can be changed at any time. Works only with paywall statistics on. Leave it off when your shop has its own cookie consent banner that passes the decision to ComfinoPay (e.g. through the WP Consent API): its answer always takes precedence and hides the checkbox
* **Custom paywall CSS style** — Link to a CSS file with styles that override the paywall's appearance (only absolute addresses from the store's domain are accepted).

<img src="images/en/configuration1.png" alt="Configuration" width="1000">

**SALE SETTINGS**

**Rules for the availability of financial products**

The financial product availability rules section allows you to narrow down the available terms for each type of financial product, corresponding to the available financing methods for purchases under your ComfinoPay contract. For each type, you can specify a minimum and maximum repayment term, and specify specific terms (separated by commas). To avoid applying any restrictions to a given product type, simply leave the fields blank. All restrictions are cumulative: if "Specific terms" are set, only those specific terms are offered; "Min/Max" values further narrow them. Restrictions are applied to both the paywall and the application.

<img src="images/en/configuration2a.png" alt="Configuration" width="1000">

**Product categories**

The tab contains settings related to sales management.

Financial product availability rules (product category filters) enable ComfinoPay payments to be assigned to specific product categories. Category filters are divided into sections corresponding to available methods of financing purchases under the contract concluded with ComfinoPay. Moreover, managing the availability of ComfinoPay payments is only possible for the following types of financial products: "Zero percent installments", "Pay later", "Installments for companies", "Deferred payments for companies", "Divide into 3", "Leasing". If the concluded contract does not include one or all of these items, the tab will contain a list of trees limited to this one financing method or it will contain a list of trees for other types of products from the contract, if the contract does not include the "Zero percent installments", "Pay later", "Installments for companies", "Deferred payments for companies", "Divide into 3" and "Leasing" products.

By default, ComfinoPay payments are available unconditionally for all product types. To disable ComfinoPay for selected product types, uncheck the appropriate categories in the category tree for each type of financial offer and click "Save".

**Filter by product ID**

The product ID filter lets you exclude ComfinoPay payments for specific products, regardless of their category. In the text field, enter the product IDs separated by commas (e.g. `15, 17`) and click "Save". This is a single shared list that applies to all financial product types.

If the customer's cart contains any of the listed products, all ComfinoPay payments will be hidden, both at checkout (paywall) and in the promotional widget on the product page. Leaving the field empty means the filter is inactive and no product is excluded based on it.

The product ID filter works independently of the product category filters.

<img src="images/en/configuration2b.png" alt="Configuration" width="1000">

**WIDGET SETTINGS**

**Basic Settings**

* **Widget enable** — promotional widget activation/deactivation switch on the product page
* **Widget type** — way of presenting the widget [`Standard widget`, `Classic widget`, `Blank widget`]
* **Offer types** — types of financing offers promoted [`Zero percent installments`, `Convenient installments`, `Pay later`, `Installments for companies`, `Deferred payments for companies`, `Leasing`]
* **Show logos** — switch enabling to display the logo of each available financial provider
* **Disable banner** — do not embed the installment banner on the product page (standalone calculator mode); the ComfinoPay calculator overlay can still be opened from your own button/link using the trigger element selector
* **Calculator trigger element selector** — selector of the element (e.g. a button or link) whose click opens the ComfinoPay calculator overlay when the banner is disabled

The availability of offer types on the list depends on the individual contract and may differ from that described in the documentation.

<img src="images/en/configuration3a.png" alt="Configuration" width="1000">

**Advanced settings**

* **Widget price element selector** — HTML document element containing the price of the product
* **Widget price element attribute** — attribute of the price element holding the numeric price value; when set, the widget reads the price from this attribute instead of parsing the element text, which avoids a race with asynchronous price rendering
* **Widget anchor element selector** — widget container element (widget is embedded in it)
* **Price change detection — container selector** — HTML document element containing a price element directly or indirectly used to track price changes and recalculate offers
* **Price change detection — container hierarchy level** — DOM hierarchy level used to track price changes and recalculate offers
* **Embedding method** — how the widget is oriented relative to the container element [`INSERT_INTO_FIRST`, `INSERT_INTO_LAST`, `INSERT_BEFORE`, `INSERT_AFTER`]
* **Custom banner CSS style** — Link to a CSS file with styles overriding the banner's appearance (only absolute addresses from the store's domain are accepted)
* **Custom calculator CSS style** — Link to a CSS file with styles overriding the calculator's appearance (only absolute addresses from the store's domain are accepted)

Detailed information on the operation of the widget and its configuration options can be found in a separate [ComfinoPay widget documentation](https://comfino.pl/widgets/comfino-woocommerce/en).

<img src="images/en/configuration3b.png" alt="Configuration" width="1000">

**ABANDONED CART SETTINGS**

<img src="images/en/configuration4.png" alt="Configuration" width="1000">

The "Abandoned cart rescue" feature allows you to minimize the problem of abandoned carts. When a customer adds products to the cart but abandons it, also due to an unsuccessful payment, they will automatically receive a reminder email with a direct link to the payment. This service allows you to effectively recover potential transactions and increase order conversions.

**DEVELOPER SETTINGS**

* **Test environment** — developer mode activation/deactivation switch
* **Test environment API key** — a unique access key enabling the module to communicate with the ComfinoPay test API
* **Debug mode** — debug mode activation/deactivation switch
* **Service mode** — service mode activation/deactivation switch

Debug mode is useful in case of problems with ComfinoPay payment availability. In this mode module logs details of internal process responsible for displaying of ComfinoPay payment option at the payment methods list. It is recommended to use this option together with activating the second option `"Service mode"` to minimize the saved logs.

Debug mode is useful in case of problems with ComfinoPay payment availability. In this mode module logs details of internal process responsible for displaying of ComfinoPay payment option at the payment methods list.

<img src="images/en/configuration5.png" alt="Configuration" width="1000">

**Note**

Before launching payments on the production store, disable developer mode to block the use of the ComfinoPay payment test environment.

**PLUGIN DIAGNOSTICS**

The tab contains technical information about the plugin and the environment (plugin version, store version, PHP and web server version, etc.).\

<img src="images/en/configuration6a.png" alt="Configuration" width="1000">

It also contains a list of recent errors with a preview of the local error log and a list of the plugin's internal operations recorded in debug mode (debug mode log).
There is also an option to clear the error log as well as the list of internal operations in debug mode.

<img src="images/en/configuration6b.png" alt="Configuration" width="1000">

The state section below the technical information shows:
* **Connection and request queue** — the last successful connection to ComfinoPay, failed connections in a row, the order cancellations and error reports waiting to be sent, the next scheduled sending and the result of the last one. If ComfinoPay does not answer several times in a row, the ComfinoPay payment option is hidden from the checkout for a few minutes and comes back on its own. If waiting cancellations are on hold because ComfinoPay rejected the API key, check the key in the payment settings; a notice about it is also shown on the WordPress dashboard and the WooCommerce orders screen until the cancellations are sent.
* **Plugin files** — whether all plugin files come from the same release. If they do not (for example after an interrupted upload), upload the plugin package again.
* **New release check** — when the plugin last asked ComfinoPay for a new release, when it asks next and how many checks in a row failed.
* **Rejected signed requests** — how many requests with an invalid or missing signature the plugin rejected, when the last one came and for which address. A few rejections can follow an API key change; many of them may mean that someone is sending forged requests to the shop.
* **Orders submitted without the selected financing offer** — orders sent with the default financing offer because the customer's selection did not reach the shop (for example with a custom checkout template) or the payment window could not be loaded.
* **Remote configuration changes** — the last 50 settings changes made by ComfinoPay (for technical support), newest first, with the old and the new value.

The **Plugin reset** section allows you to restore the module to its initial configuration without losing any data or individual business settings.\
The reset operation performs the following actions:
* Adds missing configuration options – supplements the configuration with missing settings while retaining existing values.
* Clears the module cache – clears the cache, eliminating issues resulting from outdated data.

**Note**: Resetting the plugin does not delete existing configuration or data (e.g., settings).

To perform a reset, click the "Reset plugin" button.

<img src="images/en/configuration6b1.png" alt="Configuration" width="1000">
<img src="images/en/configuration6b2.png" alt="Configuration" width="1000">

This tab also contains a record of operations performed during module installation, update and uninstallation.

**When to view logs:**

Installation log:
* **After initial plugin installation – verifying correct configuration**

Update log:
* **After updating the plugin to a newer version**
* **When unexpected errors occur after updating**

Uninstallation log:
* **After uninstallation – verifying that the process completed correctly**

<img src="images/en/configuration6c.png" alt="Configuration" width="1000">

Information about developer mode activity is displayed in the tabs `"PAYMENT SETTINGS"` and `"PLUGIN DIAGNOSTICS"`.
In this mode, the plugin uses the key from the `"DEVELOPER SETTINGS"` tab to communicate with the ComfinoPay test API. You will also receive a test environment key from a ComfinoPay representative.


## REMARKS

* The ComfinoPay payment module requires you to set the customer's phone number as required in the process of entering the customer's contact details. The phone number is used to send codes and inform the customer about the status of the transaction, at a later stage of ComfinoPay payment processing. In case of absence of a telephone number, the ComfinoPay payment transaction will end with an error displayed on the store's website.
* The module notification system requires the availability of the HTTP "PUT" method. The module receives information about changes in the status of ComfinoPay transactions and changes the internal order status in WooCommerce accordingly. In case of problems with notifications, check the web server settings in your hosting panel.
* Customer and order data required by the ComfinoPay module:
    * Customer:
        * first name - 2-63 characters
        * last name - 2-63 characters
        * email address - valid e-mail address
        * valid Polish mobile phone number (expected format: xxxxxxxxx, xxx xxx xxx, +48 xxxxxxxxx).
    * Cart:
        * total amount
        * list of products
            * name
            * quantity
            * price
    * Address:
        * street
        * building number
        * apartment number
        * postal code
        * city
        * country code
* Order cancellations are sent to ComfinoPay at once. If ComfinoPay cannot be reached, the cancellation waits in the shop's database and is sent again automatically: by a scheduled task every few minutes (WooCommerce Action Scheduler, which runs on WP-Cron, so it needs visits to the shop), on an ordinary visit to the shop once ComfinoPay answers again (the plugin looks at the queue at most once a minute, so it also works where WP-Cron is switched off), after the next status update from ComfinoPay, or on a call to `/wp-json/comfino/processqueue`. Error reports for ComfinoPay wait and are sent in the same way. A cancellation that still cannot be sent after 30 days is removed. On a shop with little traffic, call the address from a system cron, for example every 5 minutes. The call is a `POST` with the JSON body `{"timestamp": <current Unix time>}`, signed in the `CR-HMAC-Signature` header with HMAC-SHA3-256 of the body, keyed with the API key the plugin uses (the test environment key in test mode), written as 64 lowercase hex characters; the timestamp must be within 5 minutes of the shop's clock:

```sh
BODY="{\"timestamp\":$(date +%s)}"
SIGNATURE=$(printf '%s' "$BODY" | openssl dgst -sha3-256 -hmac "$COMFINO_API_KEY" | sed 's/^.* //')
curl -s -X POST -H 'Content-Type: application/json' -H "CR-HMAC-Signature: $SIGNATURE" \
    --data "$BODY" https://your-shop.example/wp-json/comfino/processqueue
```

* The ComfinoPay payment window and widget are loaded from the ComfinoPay servers. If a customer's browser cannot load them (for example during an outage), ComfinoPay stays available as a simple payment method: the order is sent with the default financing offer, the customer chooses the financing on the ComfinoPay website, and the order gets a private note explaining it. Other payment methods are not affected. The shop tells ComfinoPay about such an outage at most once every few minutes, not for every customer.
* Once a day the plugin asks ComfinoPay whether a new plugin version is available. With that request it also tells ComfinoPay how the update notice was used: on which days it was shown, whether its release notes were opened or the notice was closed, and when the plugin was updated. Only dates and counts are sent, no data about your staff. The check can be turned off with the `COMFINO_DISABLE_RELEASE_CHECK` constant (in `wp-config.php`) or the `comfino_release_check_enabled` filter.
* If your shop sends a Content Security Policy (CSP) header, allow the ComfinoPay hosts: `script-src`, `connect-src` and `img-src` must include `https://sdk.comfino.pl`, and `frame-src`, `connect-src` and `img-src` must include `https://api-ecommerce.comfino.pl` (the API host also serves the payment method logo). In the test environment use `https://sdk.craty.pl` and `https://api-ecommerce.craty.pl` instead. The ComfinoPay scripts need no CSP nonce: the `comfino_csp_script_nonce` filter was removed in 4.5.0.
* Security model: scripts on the shop pages (themes, other plugins, tag managers) run with the same rights as the ComfinoPay scripts, so add only scripts you trust. The plugin does not rely on what the browser sends: the order amount, the products and the selected financing offer are checked on the server before the order is sent to ComfinoPay, and the amount is checked again before an order is marked as paid.
* Product pages may be served from a page cache (WP Rocket, W3 Total Cache, LiteSpeed Cache, Cloudflare and others): the ComfinoPay widget reads the shopper's own values (price, cart, statistics identifiers) from `/wp-json/comfino/widgetsession` (`/?rest_route=/comfino/widgetsession` without pretty permalinks). No cache, CDN or server rule may cache this address, nor `/wp-json/comfino/sdkstatus` and `/wp-json/comfino/processqueue`; the plugin sends them with `Cache-Control: no-store`.
* The plugin protects its log and cache directory (`wp-content/plugins/comfino-payment-gateway/var/`) with `.htaccess` files, which only Apache reads. On Nginx, deny access to that directory yourself, for example:

```nginx
location ~* /wp-content/plugins/comfino-payment-gateway/var/ {
    deny all;
    return 404;
}
```

## SAMPLE CART VIEW WITH A LIST OF PAYMENT METHODS

<img src="images/en/cart_payment_view_folded.png" alt="Cart" width="760">

<img src="images/en/cart_payment_view_unfolded.png" alt="Cart" width="760">

## COMFINOPAY PROCESS FLOW

<img src="images/comfino-flow.png" alt="Flow" width="1000">
