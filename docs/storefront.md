# What shoppers see

The examples use an Oak Side Table with the `made-to-order` tag, a Ceramic Mug without it, and a lead time of `2-3 Weeks`. All other settings are at their defaults. Items with their own [availability](availability.md) also get a text on the product page and can add notes to cart lines.

## Product page

### Availability banner

The shortcode `[cwcc_availability_banner]` prints a box that says whether the product is in stock, made to order or sold out. Put it in the short description of a product. It replaces a text you would otherwise type and keep up to date yourself.

![Product page of a Wall Shelf without a chosen width. The banner says: Some options ship immediately, make a selection below](images/product-banner.png){ width="600" }

| The product is | The banner says |
|---|---|
| In stock | 🚚 This item is in stock for immediate shipment. |
| Made to order | ⏱️ This item is made to order. Current Production Lead Time: 2-3 Weeks |
| Variable, some variations in stock and some made to order, none chosen | 📦 Some options ship immediately. Make a selection below. |
| Sold out. For a variable product before a choice: every variation for sale is sold out, or the product is and has no variation to choose | 🚫 This item is currently unavailable. |
| On backorder, not purchasable (for example without a price), grouped or external | No banner. The text of WooCommerce stays. |

All texts, icons and colors [can be changed](settings.md#product-page).

It works for products that follow the made-to-order tag and for those with their own [availability](availability.md). When a shopper chooses a variation, the banner says what that variation is. Sold-out variations do not change what it says before a choice, as long as another can be bought. When the quantity is more than what is in stock, it changes to made to order and says how many ship immediately.

![The same page with a width that is made to order. The banner gives the lead time, and the dropdown says 80 cm · Made to Order](images/product-banner-made-to-order.png){ width="600" }

- The stock text under the price would repeat the banner, so it is hidden there. “Out of stock” and backorder texts always stay. [A setting](settings.md#product-page) shows both.
- The shortcode also runs inside other shortcodes. In a list of products it says what each product is before anything is chosen.
- In a block theme, the excerpt block runs this shortcode, but no others.

### Variation dropdown

When the variations of a product differ, each choice says what it is, for one unit: `40 cm · In Stock`, `80 cm · Made to Order`, `100 cm · Out of stock`. With several dropdowns, such as color and width, the status is in the first one whose choice alone decides. If only the combination decides, there is none. The names in the cart, in orders and in emails stay as they are.

The **Add to Cart + Options** block shows its choices without the status, and themes that replace the dropdown with buttons or swatches may not show it.

### Cached pages

The status in each dropdown choice, the banner and the text for more units than are in stock are written into the page when it is made, like WooCommerce's own stock text and variation data. If a page cache serves the page, all of them are as old as the page.

With more variations than WooCommerce puts into the page (30 by default), it asks the store for the chosen variation. The stock text and the banner for that variation are then current. The statuses in the dropdown and the text for more units than are in stock stay as old as the page.

Cart and checkout always use the current stock, so an old page never sells units that are not there.

Let the cache clear a product's page when its stock changes, or leave product pages out of the cache. You can also turn the statuses in the dropdown off under [Settings, tab Product page](settings.md#product-page).

## Cart

![Block cart: Made to Order 2-3 Weeks under the table, Availability In Stock under the mug, notice in the totals column](images/cart.png)

Each item gets its availability line. The notice sits in the totals column, above the checkout button. A cart with no made-to-order item shows no notice.

## Cart with items in stock first

A Wall Shelf set to [In stock first, then made to order](availability.md) is made to order when the order has to be made anyway. Its line says why, and the notice says how to get it sooner.

![Cart with a made-to-order table and a switched Wall Shelf, with a note under the shelf and an extra paragraph in the notice](images/cart-switched.png)

The same lines, note and paragraph appear in checkout. The paragraph is not repeated on order pages or in emails. See [what shoppers see](availability.md#what-shoppers-see) for the product page and the other cases.

## Items with parts in rows of their own

Another plugin can sell an item together with parts that are cart and order lines of their own, and hide the rows of these parts. The visible row then speaks for all of them, in the cart, at checkout, on order pages and in emails:

- `Made to Order` with the lead time if any unit of the item or of its parts is made to order. Otherwise `In Stock`.
- A note about a part starts with the name of that part, such as `Walnut Top: Only 1 available to ship immediately`.
- The reason "this order contains other made-to-order items" is given only if there is one outside of the item and its parts.
- The notice suggests a separate order only if a whole visible row, with all its parts, could ship sooner that way.
- If checkout stops because of a part, the message names the item and then the part, such as `Oak Side Table (Walnut Top)`.

Emails to the store, such as the one about a new order, follow the same rules. Where such an email lists the parts, they have no availability of their own: the line of the item speaks for them.

Only the display changes. Units are counted and [stored](orders.md#what-is-saved-at-checkout) for each line, and the REST API and webhooks show every line with its own availability. The [admin order screen](orders.md#admin-order-screen) shows the units of each line that has its own [availability](availability.md): how many were promised from stock and how many made to order.

For developers: a plugin that hides rows of parts can say which rows a visible row stands for. CraftClock asks each time it shows a row.

## Checkout

![Block checkout with the availability lines and the notice in the order summary](images/checkout.png)

The same lines and notice appear in the order summary.

## Order confirmation

![Order received page with availability and lead time under each item and the notice below the order table](images/order-confirmation.png)

Each item lists the `Availability` saved with the order, and items with made-to-order units also list `Production Lead Time`. A line with some of each says how many, such as `1 In Stock, 5 Made to Order`. The notice follows the order table. The same content appears when a customer opens the order in **My account → Orders**.

## Order email

![Order email with availability and lead time under each item and the notice below the order table](images/email.png)

WooCommerce order emails carry the same item details and notice.

!!! note
    The item details on the confirmation and in emails are ordinary order item data. They appear for every item in the order, also when **In-stock line items** is off, because that setting covers only the cart and checkout.
