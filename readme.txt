=== WooCommerce Tax (formerly WooCommerce Shipping & Tax) ===
Contributors: woocommerce, automattic, woothemes, allendav, kellychoffman, jkudish, jeffstieler, nabsul, robobot3000, danreylop, mikeyarce, shaunkuschel, orangesareorange, pauldechov, dappermountain, radogeorgiev, bor0, royho, cshultz88, bartoszbudzanowski, harriswong, ferdev, superdav42
Tags: tax, sales tax, us sales tax, woocommerce
Requires PHP: 7.4
Requires at least: 7.1
Requires Plugins: woocommerce
Tested up to: 7.2
WC requires at least: 11.2
WC tested up to: 11.4
Stable tag: 3.7.8
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Automated sales tax for stores in the United States: collect accurate sales tax at checkout.

== Description ==

Attention: Shipping features have moved to a new dedicated plugin. Download WooCommerce Shipping.

Enable automated taxes
That's it! Once you update your tax settings, your store will collect sales tax at checkout based on the store address in your WooCommerce Settings.

Eliminate the need to even think about sales taxes for your store
Automatically calculate how much sales tax to collect on WooCommerce orders — by state, county and city — at checkout. WooCommerce Tax is designed for stores based in the United States.

== Installation ==

This section describes how to install the plugin and get it working.

1. Install and activate WooCommerce if you haven't already done so
2. Upload the plugin files to the `/wp-content/plugins/woocommerce-tax` directory, or install the plugin through the WordPress plugins screen directly.
3. Activate the plugin through the 'Plugins' screen in WordPress
4. Install, activate and connect to your WordPress.com account if you haven't already done so
5. Enable automated taxes from WooCommerce > Settings > Tax (make sure "enable taxes" is checked in General settings first)

== Frequently Asked Questions ==

= Why is a WordPress.com account connection required? =

A WordPress.com connection is required to securely access our tax APIs, and to avoid API abuse.

= This works with WooCommerce, right? =

Yep! We follow the L-2 policy, meaning if the latest version of WooCommerce is 8.7, we support back to WooCommerce version 8.5.

= Does WooCommerce Tax work outside the United States? =

WooCommerce Tax is designed for stores based in the United States. Stores in Canada, Australia, the United Kingdom and the EU can still turn on automated taxes. But the tax service behind it no longer officially supports these countries, so some rates can be wrong and may not be fixed. If your store is outside the US, check your rates, or use a tax solution made for your country.

= Are there Terms of Service? =

Absolutely! You can read our Terms of Service [here](https://wordpress.com/tos).

== External services ==

This plugin relies on the following external services:

1. WordPress.com connection:
   - Description: The plugin makes requests to our own endpoints at WordPress.com (proxied via https://api.woocommerce.com) to fetch automated tax calculations.
   - Website: https://wordpress.com/
   - Terms of Service: https://wordpress.com/tos/
   - Privacy Policy: https://automattic.com/privacy/

2. Usage Tracking:
   - Description: The plugin will send usage statistics to our own service, after the user has accepted our Terms of Service.
   - Script: https://stats.wp.com/w.js
   - Terms of Service: https://wordpress.com/tos/
   - Privacy Policy: https://automattic.com/privacy/

== Screenshots ==

1. Enabling automated taxes
2. Checking on the health of WooCommerce Tax

== Changelog ==

= 3.7.9 - 2026-xx-xx =
* Add   - wc_services_validate_customer_tax_address filter, to look up tax at the customer's address as typed.
* Add   - A fourth argument to the woocommerce_services_override_tax_rate filter with the address sent to the tax service; the third still holds the address as typed.
* Add   - Warn on the Tax settings screen when a tax class name's TaxJar product tax code isn't on TaxJar's list or isn't at the end of the name.
* Add   - Warn on the Tax settings screen about saved tax rates for a whole state that an earlier tax lookup may have given one town's rate.
* Add   - wc_services_save_tax_rates_by_tax_area filter, off by default, to save one set of tax rates per county and city instead of per postcode, with tools to merge the rates saved before.
* Fix   - Look up the tax at the address TaxJar's address check knows, with its full ZIP+4; the order keeps the address as typed.
* Fix   - Ask the tax service again for an order not yet paid or shipped after a failed lookup or an edit that changes its tax.
* Fix   - Keep each rate's tax class, and every rate past the first 10,000, in the CSV backup of the tax rates.
* Fix   - Remove $0 tax lines from older subscriptions before their next renewal, so renewal orders no longer copy them.
* Fix   - Take only the tax the order was charged off a discount fee that is not taxable, the same in the cart, at checkout, on Recalculate and through the REST API.
* Fix   - Keep an unpaid order's tax when Recalculate is pressed while the tax service does not answer.
* Fix   - Recalculate taxes each line in its product's current tax class on an order not yet paid or shipped, unless the line was given another class on purpose.
* Fix   - Stop a line whose tax class changed without a tax recalculation from lending its old rates to its new class.
* Fix   - Keep the tax an order was charged when it is edited after a refund, also when it has no payment date.
* Fix   - Back up and clear the store's tax rates when the tax task, the REST API or the old setup wizard turns automated taxes on, as the settings page does.
* Fix   - Keep your own state-wide tax rates from adding to an address's saved rates after the one-time correction of rates saved before 3.7.8 deletes one in an order with an exempt item.
* Fix   - Ask the tax service again before an order is paid through the Store API in a batch request or on its route without a version, when the order's last tax lookup failed.
* Fix   - Only reuse a shipping service the same carrier offers for the current package, and clear the old error when retrying a label purchase.
* Fix   - Charge the rate the woocommerce_services_override_tax_rate filter returns in place of the tax service's rates, not on top of them, the same at checkout, on Recalculate and through the REST API.
* Fix   - Tax an order picked up at a Block checkout pickup location at that location, not at the store.
* Fix   - Keep an unpaid order's tax when the tax service refuses a Recalculate, or when a line, fee or coupon is changed on the order screen and the store has no saved tax rates for it.
* Fix   - Tax a line added or changed after Save at its own tax class's rates only, when the order's recorded rates are used.
* Fix   - Stop an order placed while the tax service does not answer from paying an address's tax twice after an update to 3.7.8, where an older version saved the address's rates under other names.
* Fix   - Keep a tax rate whose Shipping box is unticked off the shipping of orders created or edited through the REST API, as at checkout.
* Fix   - Orders with a taxable product that are created or edited through the REST API now get the same shipping tax as at checkout when it comes from the store's tax rates, such as for shipping within Florida.
* Fix   - Add an order note and a place in the admin notice for a subscription that gets no tax at checkout because the tax service does not answer.
* Tweak - Refresh connection notices and open policy links in new tabs.

= 3.7.8 - 2026-12-10 =
* Add   - woocommerce_services_cart_tax_lookup_failed action, fired when a cart's tax lookup gets no answer.
* Add   - A hint next to Recalculate on a paid order, saying its tax stays as charged.
* Fix   - Tell the merchant, with an order note and an admin notice, when an order gets no tax because the tax service did not answer.
* Fix   - Tax shipping as the tax service answered for the order, even where a tax rate's Shipping box is ticked; an unticked box still keeps that rate off shipping.
* Fix   - Keep the tax of a paid or shipped order when the order is edited, and add a note on what changed.
* Fix   - Stop the cart showing tax for an earlier address or shipping method when the checkout sends several changes at once.
* Fix   - Send TaxJar product tax codes that contain a letter, such as 81162000A0000 for SaaS.
* Fix   - Tax local pickup orders at the store address when Recalculate is pressed.
* Fix   - Stop adding $0 tax lines for taxes that did not apply, such as "City Tax 0%".
* Fix   - Take only the tax the order was charged off a discount added as a negative fee.
* Fix   - Save each tax rate under its own tax's name, so a tax is not charged twice from the saved rates.
* Fix   - Stop an exempt order from saving 0% tax rates for its address.
* Fix   - Correct, once per address, saved tax rates that hold another tax's rate, which could charge a tax twice.
* Fix   - Stop a fatal error on the shipping carriers REST endpoint on stores that still use shipping labels.
* Fix   - Security update.
* Fix   - Stop a fatal error on the cart and checkout pages with WooCommerce 11.4.
* Fix   - Stop autoloading the saved service data (about 70 KB) on every request.
* Fix   - Saving some shipping label settings, as the mobile apps do, no longer resets the others.
* Fix   - Show an error when activating a WooCommerce.com subscription fails, instead of reporting success.
* Fix   - Log the error message when the Store API schema cannot be loaded, instead of an empty value.
* Fix   - Write each WooCommerce Tax log entry on one line and shorten very long ones.
* Fix   - Try to connect to WordPress.com again each time Connect is clicked, instead of repeating an old error.
* Fix   - Use the store's street for the tax estimate WooCommerce 11.4 shows before the shopper enters an address.
* Tweak - WordPress 7.2 Compatibility.
* Tweak - WooCommerce 11.4 Compatibility.
* Tweak - Say that WooCommerce Tax is designed for US stores, with a note for stores outside the US.
* Tweak - Update the Jetpack Connection package to 9.19.0.
* Dev   - Update JavaScript dependencies and build tooling to address security advisories.

= 3.7.7 - 2026-11-17 =
* Add   - wc_services_cart_tax_lookup_timeout filter to change how long cart and checkout steps wait for a tax lookup.
* Fix   - Stop a down or slow tax service from holding up each checkout step for a minute. Steps now wait 10 seconds, and placing the order still waits up to 60.
* Fix   - Stop orders taking minutes to open on stores with shipping labels when the tax service is slow or down.
* Fix   - Security update.

= 3.7.6 - 2026-11-11 =
* Fix   - Update an editable order's tax when a REST API or WooCommerce app edit changes only a line's tax class or a fee's tax status.
* Fix   - Stop charging item tax on "Shipping only" products in orders placed through the checkout block.
* Fix   - Stop charging shipping on a synced subscription's sign-up order when its tax was not looked up, so it is not paid twice.
* Fix   - Tax a WooCommerce Subscriptions renewal by its own price, not the sign-up order's.
* Fix   - Keep the highest tax rate when lines in one checkout get different rates for the same address.
* Tweak - WooCommerce 11.3 Compatibility.

= 3.7.5 - 2026-11-03 =
* Fix   - Stop taxing an item at another item's rate on orders that include a WooCommerce Subscriptions product, so the order charges the tax the checkout showed.
* Fix   - When the tax service is down or slow, ask it once per page request instead of again each time the cart total updates, so checkout and phone order screens wait less during an outage.
* Fix   - Charge shipping tax on a rate a lookup saves in place of a town's 0% "Manual Rate Nullified (Automated Taxes)" rate.
* Fix   - Keep saved tax rate names in the site's language when an admin who uses another language recalculates an order.
* Fix   - Write one order note, not two or three, when a REST API or WooCommerce app edit updates an order's tax.
* Fix   - Save the tax rates looked up for an order item under the item's own tax class, not its product's current one.

= 3.7.4 - 2026-10-26 =
* Add   - woocommerce_services_calculate_admin_ajax_cart_tax filter, so phone and manual order plugins get automated tax for carts built in the dashboard.
* Fix   - Save a product variation's tax rates under its own tax class when Recalculate is pressed, not the main product's.
* Fix   - Remove a town's saved tax rates that the tax service no longer returns, such as after a special district tax ends.
* Fix   - Stop tax lookups from overwriting a tax rate you set up for a list of ZIP codes, a ZIP code pattern or a whole city.
* Fix   - Remove a town's 0% "Manual Rate Nullified (Automated Taxes)" rate once the state-wide rate beside it is deleted or moved.
* Fix   - Keep an item the tax service answered as tax-free at $0 tax when a REST API or WooCommerce app edit changes its quantity or price.
* Fix   - Take a removed item's tax off the order when it is removed through some REST API routes, custom code or WooCommerce Subscriptions' My Account.
* Fix   - Look up tax again when a REST API or WooCommerce app edit switches an order between local pickup and delivery.
* Fix   - Stop a negative fee, such as a discount added as a fee, from adding a second tax rate to items added to the order later through the REST API or the WooCommerce app.
* Dev   - Apply the woocommerce_order_get_tax_location filter when looking up tax for orders edited through the REST API, as WooCommerce does.

= 3.7.3 - 2026-10-14 =
* Fix   - Stop charging tax on an item the tax service answered as tax-exempt when another item in its tax class is taxed.

= 3.7.2 - 2026-10-08 =
* Fix   - Improve handling of shipping features on tax-only stores.
* Fix   - Improve reliability during plugin updates.
* Tweak - Changing shipping label account settings, including the selected credit card, now requires the Manage WooCommerce capability.

= 3.7.1 - 2026-10-07 =
* Add   - Check a US store address when it changes, and show an admin notice when its state or ZIP code looks wrong or is missing.
* Fix   - Stop the classic checkout from jumping to the top of the page when an invalid ZIP code is entered.
* Fix   - Stop a missing or badly formatted store ZIP code from blocking checkout; an admin notice asks you to fix it.
* Fix   - Send the street with the address when Recalculate is pressed on an order that has no shipping address.
* Fix   - Stop automated tax lookups from overwriting a tax rate you set up for a whole state with no ZIP code or city, which could leave in-person and mobile app orders with no tax.
* Fix   - Recalculating an order in the admin now charges the tax rates returned by the tax service, as checkout does. Other tax rates you set up for the same address are no longer added on top.
* Fix   - Update an order's tax when its items, quantities, fees, shipping or coupons change through the REST API or the WooCommerce app.
* Fix   - Stop putting tax back on an order that was made VAT exempt after it was placed.
* Fix   - Look up the tax for the new address when an order's address changes through the REST API or the WooCommerce app. If the tax service cannot answer, the order keeps its tax and a note says so.
* Fix   - Calculate tax with WooCommerce Tax for orders created through the REST API, the WooCommerce app or point of sale, instead of using whatever tax rates happened to be stored for that area.
* Fix   - Keep the TaxJar product tax code on Recalculate for tax classes whose name has more than one word, such as "Reduced rate 12345".
* Fix   - Unslash and sanitize request values in the label reports, settings, migration survey and tracking code, and stop using print_r in log messages.
* Fix   - Require a nonce on the setup banner's Terms of Service and dismiss links, so they cannot be triggered by loading a crafted URL.
* Fix   - Stop Recalculate and saving an order's items from logging a PHP notice per item and saving a tax line with no name.
* Fix   - Stop REST requests the site would refuse from writing to the WooCommerce Tax log.
* Fix   - Prevent a fatal error in the tax calculation when custom code creates the TaxJar integration without a store notices notifier.
* Fix   - Prevent a rare fatal error when WooCommerce Tax registers its Store API data on incomplete WooCommerce installations.
* Fix   - Stop store admins other than the Jetpack connection owner from accepting the WooCommerce Tax Terms of Service through the REST API or the banner shown after connecting.
* Fix   - Check that the order exists and owns the shipping label before buying a label, getting rates, checking its status or refunding it.
* Tweak - Block direct access to the remaining class files and declare the license in the plugin header.
* Tweak - Include composer.json in the plugin package.
* Tweak - Bind the service IDs in the enabled services query with prepare() instead of escaping them by hand.
* Tweak - WooCommerce 11.2 Compatibility.

= 3.7.0 - 2026-09-22 =
* Fix   - Prevent a fatal error that stopped WooCommerce Tax from being deactivated while WooCommerce was inactive.
* Tweak - Update the bundled JavaScript libraries.
* Tweak - Build the plugin's JavaScript on Node.js 24 and drop the wp-calypso submodule, keeping vendored copies of the modules it provided.
* Tweak - Load every translatable string from the plugin's own text domain and add translator notes to strings with placeholders.

= 3.6.16 - 2026-09-16 =
* Tweak - Update the Jetpack Connection package to 9.1.2.

= 3.6.15 - 2026-09-07 =
* Add   - Prompt merchants to finish signing in to WordPress.com when the site is connected but no account is linked to it, so the missing step is named instead of hidden.
* Fix   - Write the tax rate backup file as proper CSV, so commas, quotes and apostrophes are kept and no cell runs as a formula.
* Fix   - Security update.
* Tweak - Stop looking up the legacy DHL live rates inbox note on admin AJAX requests, which cannot display it.
* Tweak - Update the bundled qs JavaScript library to a version that resolves a reported security advisory (CVE-2025-15284).

= 3.6.14 - 2026-09-03 =
* Fix   - Prevent a fatal error at checkout when a cart line's price is not numeric.
* Tweak - Limit the WordPress.com connection banner to the Tax settings and Plugins pages, so it no longer appears on unrelated admin screens.
* Tweak - Stop registering a redundant copy of the continents REST endpoint on requests that cannot reach it.
* Tweak - WooCommerce 11.1 Compatibility.

= 3.6.13 - 2026-08-24 =
* Tweak - WordPress 7.1 Compatibility.

= 3.6.12 - 2026-08-10 =
* Fix   - Restore tax rate lookups for local pickup orders, which could return no rates at all.
* Fix   - Preserve apostrophes in city and street when taxes are recalculated from the order edit screen.
* Fix   - Prevent a fatal error during cart and checkout tax calculation when a customization supplies an invalid store address.
* Fix   - Send the same values for empty address fields whether taxes are calculated at checkout or from the order edit screen.
* Fix   - Ignore array-valued address fields when taxes are recalculated from the order edit screen.
* Fix   - Prevent tax calculation from failing when the store address postcode holds more than one comma-separated value.
* Fix   - Accept lower-case country and state codes from the woocommerce_taxjar_nexus_address filter.
* Fix   - Fall back to the store address when a custom nexus address is incomplete instead of abandoning the calculation.
* Fix   - Prevent unbounded growth of WooCommerce tax rate rows when the customer state contains a character WooCommerce strips before storing it, such as a period or an accented letter.
* Fix   - Restore tax rates on the price display, shipping tax and coupon paths for addresses whose state was stored in a normalized form.
* Fix   - Calculate tax correctly for carts mixing taxable and non-taxable products, so a non-taxable product no longer resets the standard tax rate to zero.
* Tweak - Centralize TaxJar address handling in an internal value object. No change to tax calculation.
* Tweak - Store tax rate rows against the postcode the rate was quoted for when the address postcode holds more than one comma-separated value.
* Tweak - Reduce redundant TaxJar API calls by matching cached tax responses across the cart and order paths and ignoring irrelevant formatting differences.

= 3.6.11 - 2026-08-05 =
* Fix   - Prevent a fatal error during cart and checkout tax calculation when TaxJar returns an incomplete tax response.
* Fix   - React 19 compatibility for store notices on the block cart and checkout.

= 3.6.10 - 2026-07-27 =
* Tweak - WooCommerce 11.0 Compatibility.

= 3.6.9 - 2026-07-20 =
* Fix   - Prevent a rare fatal error when the WooCommerce Store API cannot be initialized on incomplete installations.

= 3.6.8 - 2026-07-15 =
* Fix   - TaxJar tax lines wiped when REST API order update includes address change.
* Fix   - Prevent fatal error on sites running WooCommerce versions without StoreApi support.
* Fix   - Prevent unbounded growth of WooCommerce tax rate rows when checkout city contains a semicolon.

= 3.6.7 - 2026-07-06 =
* Fix   - Prevent fatal error on Atomic sites caused by incorrect path resolution when loading the API client class.

= 3.6.6 - 2026-06-22 =
* Tweak - WooCommerce 10.9 Compatibility.

= 3.6.5 - 2026-06-08 =
* Fix   - Prevent PHP "undefined variable" warning when WooCommerce Helper authentication data is unavailable.

= 3.6.4 - 2026-06-01 =
* Dev   - Update JS dependencies.

= 3.6.3 - 2026-05-20 =
* Tweak - WordPress 7.0 Compatibility.

= 3.6.2 - 2026-05-18 =
* Tweak - WooCommerce 10.8 Compatibility.

= 3.6.1 - 2026-04-20 =
* Fix   - Prevent informational tax logs from being written to debug.log when debug logging is disabled.

= 3.6.0 - 2026-04-13 =
* Add   - Prevent unauthenticated downloads of tax rate backup CSV files.
* Tweak - WooCommerce 10.7 Compatibility.

= 3.5.2 - 2026-04-06 =
* Fix   - Correct nexus address handling for stores in CO, AZ, and OH (US) and QC (CA).

= 3.5.1 - 2026-03-10 =
* Fix   - Fix plugin translation files located in i18n/languages folder.
* Tweak - Unify tax rate naming, use full jurisdictions for all tax rates.
* Tweak - WooCommerce 10.6 Compatibility.

= 3.5.0 - 2026-02-23 =
* Add   - Add informational banner for non-connection-owner administrators when WooCommerce Tax Terms of Service have not been accepted, displaying the Jetpack connection owner's name.
* Fix   - Fix missing Sift tracker script by inlining it instead of loading a non-distributed file.
* Fix   - Fix zip file structure in GitHub workflow build process.
* Fix   - Update Docker Compose version to 2.24.0 in E2E Tests GitHub workflow.

= 3.4.1 - 2026-02-09 =
* Add   - Itemized tax calculation for mixed carts with per-item tax locations.

= 3.4.0 - 2026-02-03 =
* Add   - Optimize Woo Tax API calls by restricting same-state tax checks.
* Add   - Country validation for TaxJar requests.
* Add   - Add woocommerce_tax_line_item_location filter for per-item tax location override.
* Fix   - Prevent admin slowdown by making Sift configuration non-blocking.
* Fix   - Prevent opted_out tracks event from being sent when user never opted in.
* Tweak - WooCommerce 10.5 Compatibility.

= 3.3.1 - 2026-01-12 =
* Fix   - Normalize state and country codes to uppercase in TaxJar integration.

= 3.3.0 - 2025-12-11 =
* Add   - Add default nexus address.
* Add   - Add woocommerce_taxjar_nexus_address filter.
* Add   - Jurisdiction information to generated US tax rate names to improve tax analytics accuracy.
* Tweak - Change default Retail Delivery Fee for Colorado to 28c.
* Tweak - WordPress 6.9 and WooCommerce 10.4 Compatibility.

[See changelog for all versions](https://raw.githubusercontent.com/Automattic/woocommerce-services/trunk/changelog.txt)
