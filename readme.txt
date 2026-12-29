=== Casoware CraftClock ===
Contributors: casoware
Tags: woocommerce, made to order, lead time, cart, checkout
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.3
Requires Plugins: woocommerce
License: MIT
License URI: https://opensource.org/license/mit
x-release-please-start-version:
Stable tag: 1.3.0
x-release-please-end:

Made-to-order lead times for WooCommerce

== Description ==

Requires WooCommerce 11.3.1 or newer. With an older version only the product tag is used, without an availability per product.

For stores that make some products to order. Tag a product `made-to-order`, set a lead time, and shoppers see it in the cart, checkout, order confirmation and order emails. Every order keeps the lead time it was placed with.

* A line under each cart and checkout item: the lead time for made-to-order products and, optionally, an in-stock label for the others.
* A notice with your own title and message in the cart, checkout, order details and order emails, shown only when the order contains a made-to-order item. Each place can have its own text and colors, or be switched off.
* A summary line on the admin order screen.
* An availability setting for each product and variation: in stock only, made to order only, or in stock first and then made to order, with a count for each.
* For products with variations: units in stock for each variation, and one number of units that can be made, shared by all of them.
* Product page text and cart notes for items with that setting.
* The setting and the made-to-order count in the WooCommerce REST API, and a route that adds or removes units.
* The shortcode `[cwcc_lead_time]`, which prints the current lead time anywhere.
* An availability banner for product pages, the shortcode `[cwcc_availability_banner]`, which follows the chosen variation and quantity.
* The status of each choice in the variation dropdown.
* With Back In Stock Notifier: a question before customers are told that an item is back, also after refunds and cancelled orders.

Works with the Cart and Checkout blocks, the classic cart and checkout, High-Performance Order Storage and variable products. Variations follow the tag on their parent product unless they have their own setting.

It does not change prices, taxes, shipping rates or order totals. It changes stock only for items you set to "In stock first, then made to order".

Every setting is documented with screenshots at https://casoware.github.io/craftclock/.

== Installation ==

1. Download `casoware-craftclock.zip` from https://github.com/casoware/craftclock/releases/latest.
2. In WordPress, go to Plugins > Add Plugin > Upload Plugin, choose the zip, install and activate it.
3. Go to Products > Tags and create a product tag with the slug `made-to-order`. Add it to each made-to-order product.
4. Go to Casoware > CraftClock, enter the production lead time and save. Then review the text on the Notice tab.

Uploading a newer zip over an existing copy keeps the settings and the data stored on orders.

== Frequently Asked Questions ==

= What happens if no lead time is set? =

Products are still marked as made to order, without a time.

= Does changing the lead time change existing orders? =

No. The lead time is saved on the order as text at checkout. Order pages, emails and the admin summary keep showing the saved text.

= Do variations need the tag? =

No. Tag the parent product. A variation can also have its own availability, set in the variation or on the "Bulk availability" tab of the product.

= Can I sell from stock first and make more to order? =

Yes. Set the item to "In stock first, then made to order" and enter the quantity in stock and how many more can be made to order. WooCommerce stock management must be on, otherwise the item is not for sale. Backorders are not used.

For a product with variations, set the product itself that way. Its stock quantity is then how many units can be made for all variations together, and each variation can have its own units in stock.

An order with only in-stock items takes units from stock. Once the order needs anything made to order, these items are made to order too, as far as the count allows, so the units in stock stay for other shoppers.

= Can other plugins send back-in-stock mails when I only add made-to-order units? =

Yes. WooCommerce has one status, "in stock", for units on the shelf and units that can be made, and it changes when a sold-out item can be made again. With Back In Stock Notifier, CraftClock asks you before anybody is told: when you save, refund or cancel, or later in a list under Casoware > CraftClock > Restock emails. With another plugin, check its mail text or pause it before you add made-to-order units. The documentation shows developers how to connect one.

= Can Back In Stock Notifier mail without asking me? =

Yes. Set "Send as the notifier does" under Casoware > CraftClock > Restock emails.

= What happens to those items if the plugin is turned off? =

Only the units in stock can be bought, because WooCommerce does not know the made-to-order count.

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
