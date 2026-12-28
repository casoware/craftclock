# Casoware CraftClock

CraftClock marks WooCommerce products as made to order and tells shoppers how long production takes, in the cart, in checkout, on the order confirmation and in order emails.

![Block cart with one made-to-order item and one in-stock item, and the made-to-order notice in the totals column](images/cart.png)

## What it does

- **Made-to-order items by product tag.** Put one product tag on a product and the plugin treats it as made to order. Variations follow their parent product.
- **[Availability per product and variation](availability.md).** Override the tag: in stock only, made to order only, or in stock first and then made to order, with a count for each.
- **One production lead time.** Plain text such as `2-3 Weeks`, set once for the whole store.
- **A line under each cart item.** `Made to Order: 2-3 Weeks` for made-to-order items, and optionally `Availability: In Stock` for everything else.
- **An order-level notice.** Your title and message in the cart, checkout, order confirmation and emails, shown only when the order contains a made-to-order item. Each place can have its own text and colors, or be switched off.
- **A summary line on the admin order screen.**
- **A question before [restock emails](restock-emails.md).** With Back In Stock Notifier, no customer is told that an item is back before you say so.
- **A snapshot on every order.** The availability and lead time quoted at checkout are saved on the order. Changing the lead time later does not change what existing orders say.

It does not change prices, taxes, shipping rates or order totals. It changes stock only for items set to [In stock first, then made to order](availability.md#in-stock-first-then-made-to-order).

## Requirements

| | Minimum |
|---|---|
| WordPress | 7.0 |
| WooCommerce | 11.3.1 |
| PHP | 8.3 |

Older WooCommerce versions can sell more than is in stock when several shoppers check out at once, so with them the plugin [uses only the product tag](availability.md#with-an-older-woocommerce). Your WooCommerce version may need newer WordPress and PHP versions than these.

The plugin supports the Cart and Checkout blocks, the classic cart and checkout shortcodes, and High-Performance Order Storage (HPOS).

## Set it up

1. [Install and activate the plugin](install.md).
2. Go to **Products → Tags** and create a tag with the slug `made-to-order`.
3. Add that tag to each made-to-order product, in the **Product tags** box of the product editor. For a variable product, tag the parent product. Products or variations that need something else get their own [availability](availability.md).

    ![Product tags box with the Made to order tag added](images/product-tag.png){ width="300" }

4. Go to **Casoware → CraftClock**, enter your **Production lead time** and save.
5. Read the [notice](settings.md#notice) and change it to match how your store ships.
6. Put a made-to-order product and an in-stock product in a cart and place a test order.

## Known limits

- There is one lead time for the store. It cannot differ by product.
- The `In Stock` label on cart lines and orders does not read WooCommerce stock, so a product on backorder also shows it. Turn off [In-stock line items](settings.md#general) if that would mislead your shoppers. To sell from stock first and then make to order, use [that availability](availability.md), not backorders.
- Category pages get no text, and neither do product pages of items in stock that only follow the tag. Put the [availability banner](storefront.md#availability-banner) on product pages, or use the [`[cwcc_lead_time]` shortcode](settings.md#lead-time-shortcode) to show the lead time anywhere.
- Orders created in the admin or through the REST API do not pass through checkout. Items that follow the tag get no saved lead time and no notice there. Items with their own availability do, once WooCommerce takes their stock.
- If another plugin replaces WooCommerce's product type for an item that sells in stock first, the classic **Add to cart** button may offer only the units in stock.
- The notice in the Cart and Checkout blocks uses a WooCommerce extension point (`ExperimentalOrderMeta`) that WooCommerce marks as experimental. A future WooCommerce release could need a plugin update.
