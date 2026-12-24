# Settings

All settings are on one screen: **WooCommerce → Casoware CraftClock**. It is also linked as **Settings** under the plugin's name on the Plugins screen. Administrators and shop managers can open and save it (the `manage_woocommerce` capability). Nothing applies until you press **Save Changes**.

![WooCommerce admin menu with the Casoware CraftClock entry selected, next to the title of its settings screen](images/settings-menu.png)

## Setup status

![Setup status list: WooCommerce available, product tag found, current lead time 2-3 Weeks](images/settings-status.png)

| Line | Meaning |
|---|---|
| WooCommerce | Whether WooCommerce is active. |
| Made-to-order product tag | The tag slug the plugin looks for, and whether a product tag with that slug exists. `not found yet` means no product is made to order until you create the tag or correct the slug, unless its [Availability](availability.md) says so. |
| Current lead time | The saved lead time, or `not set`. |

## General

![General settings: tag slug, production lead time, made-to-order label, in-stock line items, availability label and in-stock value](images/settings-general.png)

| Setting | Default | What it does |
|---|---|---|
| Made-to-order tag slug | `made-to-order` | The slug (not the name) of the product tag that marks a product as made to order. Left empty, no product is made to order by tag. |
| Production lead time | empty | Plain text shown to shoppers, for example `2-3 Weeks`. Left empty, products are still marked as made to order, without a time. |
| Made-to-order label | `Made to Order` | The wording shown on items. Also fills the `{made_to_order_label}` placeholder. |
| In-stock line items | on | Shows an availability line under items that are not made to order, in the cart and checkout. |
| Availability field label | `Availability` | The left-hand side of `Availability: In Stock`. |
| In-stock field value | `In Stock` | The right-hand side of `Availability: In Stock`. |

What an item that follows the tag shows in the cart and checkout:

| Product | Lead time set | Line under the item |
|---|---|---|
| Has the tag | yes | `Made to Order: 2-3 Weeks` |
| Has the tag | no | `Availability: Made to Order` |
| No tag | either | `Availability: In Stock`, or nothing when **In-stock line items** is off |

For items with their own availability, see [what shoppers see](availability.md#what-shoppers-see).

### Lead time shortcode

`[cwcc_lead_time]` prints the current lead time as plain text. Use it in pages, product descriptions or any block that runs shortcodes, for example: `Made in our workshop in [cwcc_lead_time].` It prints nothing when no lead time is set.

## Items with their own availability

These apply only to products and variations whose [Availability](availability.md) is set, on the item or on its product. The plugin's other texts stay as they are.

![Settings for items with their own availability: the product page texts, the two notes, the added notice paragraph and refunded made-to-order units](images/settings-availability.png)

| Setting | Default | What it does |
|---|---|---|
| Product page: in stock | `{in_stock_value}` | Text on the product page while units are in stock, and for In stock only items. It replaces WooCommerce's stock text, such as "2 in stock". Left empty, WooCommerce's text is shown. Items on backorder keep WooCommerce's text. |
| Product page: made to order | `{made_to_order_label}{lead_time_suffix}` | Text on the product page when the item is made to order. Left empty, nothing is shown. |
| Note: more than are in stock | `Only {ready_quantity} available to ship immediately` | Shown on the product page as soon as the chosen quantity is more than the units in stock, and as a note on the cart and checkout line. Left empty, no note. |
| Note: other items are made to order | `Made to order because this order contains other made-to-order items` | Note on a cart or checkout line that would have come from stock on its own. Left empty, no note. |
| Added to the cart and checkout notice | `In-stock items on this order ship together with the made-to-order items once those are finished. To get them sooner, please place a separate order for them.` | Extra paragraph under the notice message when something in the cart could ship sooner in its own order. Not on order pages or in emails. Left empty, nothing is added. |
| Refunded made-to-order units | Can be made to order again | Where made-to-order units go on a refund with **Restock refunded items**: back to **Can be made to order**, or **Are ready to ship** (added to the stock quantity). Cancelled orders always return units to where they came from. |

The placeholders `{in_stock_value}`, `{made_to_order_label}`, `{lead_time}` and `{lead_time_suffix}` work in these texts. `{ready_quantity}` works only in **Note: more than are in stock**; elsewhere it shows 0.

## Global notice

![Global notice settings: title with placeholders and message text](images/settings-global-notice.png)

The title and message of the order-level notice. The notice appears only when the cart or order contains at least one made-to-order item, and every placement uses this text unless you override it below. Line breaks in the message are kept. HTML is removed when you save.

The default message says that shipping times start after production and that all items ship together. **Change it if your store ships differently.**

Placeholders work in every title and message:

| Placeholder | Becomes |
|---|---|
| `{lead_time}` | The lead time, for example `2-3 Weeks`. |
| `{lead_time_suffix}` | A colon, a space and the lead time (`: 2-3 Weeks`), or nothing when there is no lead time. |
| `{made_to_order_label}` | The made-to-order label from **General**. |

The default title, `{made_to_order_label}{lead_time_suffix}`, therefore reads `Made to Order: 2-3 Weeks`, or just `Made to Order` when no lead time is set.

In the cart and checkout the placeholders use the current lead time. On order pages and in emails they use the lead time saved with that order.

## Global formatting

![Global formatting settings: colors, accent width, radius, padding, margin and typography](images/settings-global-formatting.png)

| Setting | Default | Range |
|---|---|---|
| Background, Accent, Text | `#eef5e4`, `#7bb861`, `#000000` | any color |
| Accent width (the bar on the left) | 5 px | 0 to 20 |
| Border radius | 0 px | 0 to 50 |
| Padding, vertical and horizontal | 14 px, 18 px | 0 to 100 |
| Margin, top and bottom | 12 px, 0 px | 0 to 100 |
| Font size, relative to the surrounding text | 0.95 em | 0.5 to 3 |
| Line height | 1.45 | 1 to 3 |

The form does not accept numbers outside the range.

## Placement overrides

The notice has four placements, each with its own controls:

| Placement | Where the notice appears |
|---|---|
| Cart | The totals column of the Cart block, or above the totals in the classic cart. |
| Checkout | The order summary of the Checkout block, or above the payment methods in the classic checkout. |
| Customer order details / confirmation | Below the order table on the order-received page and in **My account → Orders**. |
| WooCommerce emails | Below the order table in order emails, including the new-order email the store receives. |

![Checkout placement set to custom content and custom formatting](images/settings-placement.png)

| Setting | Options |
|---|---|
| Content | **Use global** shows the global title and message. **Custom** uses the two fields below it. **Don't show here** hides the notice in this placement only. |
| Custom title, Custom message | Used only with **Custom**. Placeholders work here too. If both are empty, no notice is shown. |
| Formatting | **Use global formatting**, or **Custom formatting** to use this placement's own color, spacing and type controls. |

Content and formatting are independent: a placement can keep the global text with its own colors. Switching back to global keeps the custom values saved for later.

With the settings above, checkout shows:

![The made-to-order notice in checkout with a custom title, message and orange colors](images/checkout-override.png)

Plain-text emails contain the title and message without formatting.

## WooCommerce admin order screen

![Admin summary settings: on/off checkbox and summary text](images/settings-admin-summary.png)

| Setting | Default | What it does |
|---|---|---|
| Admin summary | on | Shows one line on the admin screen of orders that contain made-to-order items. See [the order screen](orders.md#admin-order-screen). |
| Admin summary text | `{made_to_order_label}{lead_time_suffix}` | The wording of that line. Takes the same placeholders, with the lead time saved on the order. |
