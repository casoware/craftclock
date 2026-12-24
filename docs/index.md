# Casoware CraftClock

CraftClock marks WooCommerce products as made to order and tells shoppers how long production takes, in the cart, in checkout, on the order confirmation and in order emails.

![Block cart with one made-to-order item and one in-stock item, and the made-to-order notice in the totals column](images/cart.png)

## What it does

- **Made-to-order items by product tag.** Put one product tag on a product and the plugin treats it as made to order. Variations follow their parent product.
- **One production lead time.** Plain text such as `2-3 Weeks`, set once for the whole store.
- **A line under each cart item.** `Made to Order: 2-3 Weeks` for tagged products, and optionally `Availability: In Stock` for everything else.
- **An order-level notice.** Your title and message in the cart, checkout, order confirmation and emails, shown only when the order contains a made-to-order item. Each place can have its own text and colors, or be switched off.
- **A summary line on the admin order screen.**
- **A snapshot on every order.** The availability and lead time quoted at checkout are saved on the order. Changing the lead time later does not change what existing orders say.

It does not change prices, taxes, shipping rates, stock quantities or order totals.

## Requirements

| | Minimum |
|---|---|
| WordPress | 6.2 |
| WooCommerce | 8.0 |
| PHP | 7.4 |

Your WooCommerce version may need newer WordPress and PHP versions than these.

The plugin supports the Cart and Checkout blocks, the classic cart and checkout shortcodes, and High-Performance Order Storage (HPOS).

## Set it up

1. [Install and activate the plugin](install.md).
2. Go to **Products → Tags** and create a tag with the slug `made-to-order`.
3. Add that tag to each made-to-order product, in the **Product tags** box of the product editor. For a variable product, tag the parent product.

    ![Product tags box with the Made to order tag added](images/product-tag.png){ width="300" }

4. Go to **WooCommerce → Casoware CraftClock**, enter your **Production lead time** and save.
5. Read the [global notice](settings.md#global-notice) and change it to match how your store ships.
6. Put a made-to-order product and an in-stock product in a cart and place a test order.

## Known limits

- There is one lead time for the store. It cannot differ by product.
- An item is either made to order or in stock. The `In Stock` label is shown for every product without the tag. It does not read WooCommerce stock, so a product on backorder also shows it. Turn off [In-stock line items](settings.md#general) if that would mislead your shoppers.
- Nothing is added to product or category pages. Use the [`[cwcc_lead_time]` shortcode](settings.md#lead-time-shortcode) to show the lead time there.
- Orders created by hand in the admin or through the REST API do not pass through checkout, so they get no snapshot and no notice.
- The notice in the Cart and Checkout blocks uses a WooCommerce extension point (`ExperimentalOrderMeta`) that WooCommerce marks as experimental. A future WooCommerce release could need a plugin update.
