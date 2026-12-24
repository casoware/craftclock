=== Casoware CraftClock ===
Contributors: casoware
Tags: woocommerce, made to order, lead time, cart, checkout
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.3
Requires Plugins: woocommerce
License: MIT
License URI: https://opensource.org/license/mit
x-release-please-start-version:
Stable tag: 1.0.0
x-release-please-end:

Made-to-order lead times for WooCommerce

== Description ==

For stores that make some products to order. Tag a product `made-to-order`, set a lead time, and shoppers see it in the cart, checkout, order confirmation and order emails. Every order keeps the lead time it was placed with.

* A line under each cart and checkout item: the lead time for made-to-order products and, optionally, an in-stock label for the others.
* A notice with your own title and message in the cart, checkout, order details and order emails, shown only when the order contains a made-to-order item. Each place can have its own text and colors, or be switched off.
* A summary line on the admin order screen.
* The shortcode `[cwcc_lead_time]`, which prints the current lead time anywhere.

Works with the Cart and Checkout blocks, the classic cart and checkout, High-Performance Order Storage and variable products. Variations follow the tag on their parent product.

It does not change prices, taxes, shipping rates, stock quantities or order totals.

Every setting is documented with screenshots at https://casoware.github.io/craftclock/.

== Installation ==

1. Download `casoware-craftclock.zip` from https://github.com/casoware/craftclock/releases/latest.
2. In WordPress, go to Plugins > Add Plugin > Upload Plugin, choose the zip, install and activate it.
3. Go to Products > Tags and create a product tag with the slug `made-to-order`. Add it to each made-to-order product.
4. Go to WooCommerce > Casoware CraftClock, enter the production lead time and review the notice text.

Uploading a newer zip over an existing copy keeps the settings and the data stored on orders.

== Frequently Asked Questions ==

= What happens if no lead time is set? =

Products are still marked as made to order, without a time.

= Does changing the lead time change existing orders? =

No. The lead time is saved on the order as text at checkout. Order pages, emails and the admin summary keep showing the saved text.

= Do variations need the tag? =

No. Tag the parent product.

= Can shop managers change the settings? =

Yes. Anyone with the `manage_woocommerce` capability can open and save them.

= Where do updates come from? =

From the stable releases at https://github.com/casoware/craftclock/releases, through the normal WordPress update screens. See External services.

== External services ==

To find new versions, the plugin asks the GitHub API (api.github.com) for its latest release when WordPress checks for plugin updates or shows this plugin's details, at most about once an hour. The request contains the plugin name and version. It contains no site address and no shop, order or customer data. When you install an update, WordPress itself downloads the zip from GitHub and sends its usual user agent, which includes the site address.

GitHub terms of service: https://docs.github.com/site-policy/github-terms/github-terms-of-service
GitHub privacy statement: https://docs.github.com/site-policy/privacy-policies/github-general-privacy-statement

== Changelog ==

Release notes for every version: https://github.com/casoware/craftclock/releases
