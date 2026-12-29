# Settings

The settings are under **Casoware → CraftClock** in the admin menu. **Settings** under the plugin's name on the Plugins screen opens them too. Administrators and shop managers can open and save them (the `manage_woocommerce` capability).

![Admin menu with the CraftClock entry under Casoware selected, next to the title and the tabs of its settings screen](images/settings-menu.png)

| Tab | Holds |
|---|---|
| [General](#general) | Product tag, lead time, and the words shown on items |
| [Availability](#availability) | Texts and refunds for items with their own availability |
| [Product page](#product-page) | The availability banner and the variation dropdown |
| [Notice](#notice) | Title, message and look of the made-to-order notice |
| [Placements](#placements) | Where the notice appears, and what differs there |
| [Restock emails](restock-emails.md) | Items whose customers wait for your answer, and whether you are asked. Only while Back In Stock Notifier is active. |

**Save Changes** saves the tab you are on. Save before you go to another tab.

## General

![General settings: tag slug, production lead time, made-to-order label, in-stock line items, availability label and in-stock value](images/settings-general.png)

| Setting | Default | What it does |
|---|---|---|
| Made-to-order tag slug | `made-to-order` | The slug (not the name) of the product tag that marks a product as made to order. A line below the field says so when no product tag has this slug. Left empty, no product is made to order by tag. |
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

To say on product pages whether the product is made to order at all, use the [availability banner](storefront.md#availability-banner).

## Availability

These apply only to products and variations whose [Availability](availability.md) is set, on the item or on its product. The plugin's other texts stay as they are.

![Availability tab: the product page texts, the two notes, the added notice paragraph and refunded made-to-order units](images/settings-availability.png)

| Setting | Default | What it does |
|---|---|---|
| Product page: in stock | `{in_stock_value}` | Text on the product page while units are in stock, and for In stock only items. It replaces WooCommerce's stock text, such as "2 in stock". Left empty, WooCommerce's text is shown. Items on backorder keep WooCommerce's text. |
| Product page: made to order | `{made_to_order_label}{lead_time_suffix}` | Text on the product page when the item is made to order. Left empty, nothing is shown. |
| Note: more than are in stock | `Only {ready_quantity} available to ship immediately` | Shown on the product page as soon as the chosen quantity is more than the units in stock, and as a note on the cart and checkout line. Left empty, no note. |
| Note: other items are made to order | `Made to order because this order contains other made-to-order items` | Note on a cart or checkout line that would have come from stock on its own. Left empty, no note. |
| Added to the cart and checkout notice | `In-stock items on this order ship together with the made-to-order items once those are finished. To get them sooner, please place a separate order for them.` | Extra paragraph under the notice message when something in the cart could ship sooner in its own order. Not on order pages or in emails. Left empty, nothing is added. |
| Refunded made-to-order units | Can be made to order again | Where made-to-order units go on a refund with **Restock refunded items**: back to **Can be made to order**, or **Are ready to ship** (added to the stock quantity). Cancelled orders always return units to where they came from. |

The placeholders `{in_stock_value}`, `{made_to_order_label}`, `{lead_time}` and `{lead_time_suffix}` work in these texts. `{ready_quantity}` works only in **Note: more than are in stock**; elsewhere it shows 0.

## Product page

![Product page tab: icon and text for each state of the banner, its formatting, and the switches for the stock text and the variation dropdown](images/settings-product.png)

These are for the [availability banner](storefront.md#availability-banner), which appears where you put the shortcode `[cwcc_availability_banner]`, and for the [variation dropdown](storefront.md#variation-dropdown).

| Setting | Default | What it does |
|---|---|---|
| In stock | 🚚 `This item is in stock for immediate shipment.` | Icon and text while the chosen item is in stock. |
| Made to order | ⏱️ `This item is made to order.` | Icon and text while it is made to order. When more units are chosen than are in stock, **Note: more than are in stock** from the [Availability](#availability) tab follows. |
| Made to order: second line | `Current Production Lead Time: {lead_time}` | Left out while no lead time is set. |
| Variations differ | 📦 `Some options ship immediately. Make a selection below.` | Icon and text before a variation is chosen, when some are in stock and some are made to order. |
| Out of stock | 🚫 `This item is currently unavailable.` | Icon and text while the chosen item is sold out, and before a choice when every variation is. WooCommerce's “Out of stock” stays. |
| Formatting | Own | **Use global** gives the banner the look of the [notice](#formatting). **Own** has the same fields. The defaults differ from those of the notice only in padding (5 px) and margin (5 px and 15 px). |
| Stock text | on | Hides the text under the price where a banner says in stock or made to order. “Out of stock” and backorder texts always stay, and so does the text on product pages without a banner. |
| Status | on | Adds the status to the choices of the variation dropdown when the variations differ. It uses **In-stock field value** and **Made-to-order label** from the [General](#general) tab, and WooCommerce's “Out of stock”. |

A state whose text is empty has no banner. An empty icon leaves only the text. You can change all of these texts. The placeholders `{in_stock_value}`, `{made_to_order_label}`, `{lead_time}` and `{lead_time_suffix}` work in all of them.

## Notice

![Notice tab: title with placeholders, message, colors, border, padding, margin and typography](images/settings-notice.png)

The title and message of the order-level notice. The notice appears only when the cart or order contains at least one made-to-order item. Every placement uses this text and look unless you give it [its own](#placements). Line breaks in the message are kept. HTML is removed when you save.

The default message says that shipping times start after production and that all items ship together. **Change it if your store ships differently.**

Placeholders work in every title and message:

| Placeholder | Becomes |
|---|---|
| `{lead_time}` | The lead time, for example `2-3 Weeks`. |
| `{lead_time_suffix}` | A colon, a space and the lead time (`: 2-3 Weeks`), or nothing when there is no lead time. |
| `{made_to_order_label}` | The made-to-order label from **General**. |

The default title, `{made_to_order_label}{lead_time_suffix}`, therefore reads `Made to Order: 2-3 Weeks`, or just `Made to Order` when no lead time is set.

In the cart and checkout the placeholders use the current lead time. On order pages and in emails they use the lead time saved with that order.

### Formatting

| Setting | Default | Range |
|---|---|---|
| Background, Accent, Text | `#eef5e4`, `#7bb861`, `#000000` | any color |
| Accent width (the bar on the left) | 5 px | 0 to 20 |
| Border radius | 0 px | 0 to 50 |
| Padding, vertical and horizontal | 14 px, 18 px | 0 to 100 |
| Margin, top and bottom | 12 px, 0 px | 0 to 100 |
| Font size, relative to the surrounding text | 0.95 em | 0.5 to 3 |
| Line height | 1.45 | 1 to 3 |

A number outside the range is saved as the nearest one inside it.

## Placements

![Placements tab: Cart, Checkout, Order page and Emails, each with Content and Formatting, and the summary on the admin order screen](images/settings-placements.png)

The notice has four placements:

| Placement | Where the notice appears |
|---|---|
| Cart | The totals column of the Cart block, or above the totals in the classic cart. |
| Checkout | The order summary of the Checkout block, or above the payment methods in the classic checkout. |
| Order page | Below the order table on the order-received page and in **My account → Orders**. |
| Emails | Below the order table in order emails, including the new-order email the store receives. Plain-text emails contain the title and message without formatting. |

Each one has two choices, and shows more fields only when a choice needs them:

| Setting | Options |
|---|---|
| Content | **Use global** shows the title and message of the [Notice](#notice) tab. **Own** opens a title and a message for this placement. Placeholders work there too. If both are empty, no notice is shown. **Don't show here** hides the notice in this placement only. |
| Formatting | **Use global**, or **Own** for colors, spacing and type of this placement. |

The choices are independent: a placement can keep the global text with its own colors. What you entered under **Own** is kept when you switch back to global.

![Checkout placement with its own content and its own formatting](images/settings-placement.png)

With the settings above, checkout shows:

![The made-to-order notice in checkout with a custom title, message and orange colors](images/checkout-override.png)

### Admin order screen

| Setting | Default | What it does |
|---|---|---|
| Summary | on | Shows one line on the admin screen of orders that contain made-to-order items. See [the order screen](orders.md#admin-order-screen). |
| Summary text | `{made_to_order_label}{lead_time_suffix}` | The wording of that line. Takes the same placeholders, with the lead time saved on the order. |
