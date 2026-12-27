# Availability per product

Every product and variation has an **Availability** setting. You can leave it alone: an item then follows the made-to-order tag, as described in [Overview](index.md#set-it-up). Set it when variations of one product differ, or when you have some units on the shelf and can make more.

This needs WooCommerce 11.3.1 or newer. See [With an older WooCommerce](#with-an-older-woocommerce).

## The four choices

| Choice | What it means |
|---|---|
| **Follow product** (variations) or **Follow the made-to-order tag** (products) | The default. A variation uses its product's choice. A product uses the tag. |
| **In stock only** | Never made to order, also when the product has the tag. |
| **Made to order only** | Always made to order, also without the tag. |
| **In stock first, then made to order** | You give two numbers: how many are on the shelf, and how many more you can make. For simple products and variations, not for a [variable product](#variable-products) itself. |

Most items need one of the middle two. With them, WooCommerce's own stock settings decide whether the item can be bought, and the plugin does not change its stock.

The editor shows only the numbers that a choice uses:

| Choice | Numbers |
|---|---|
| **In stock only** | WooCommerce's stock fields, as always. |
| **Made to order only**, with **Stock management** on | One: **Can be made to order**. It counts down with each sale, and the item is out of stock at 0. |
| **Made to order only**, with **Stock management** off | None. There is no limit. |
| **In stock first, then made to order** | Two: **Quantity in stock (ready to ship)** and **Can be made to order**. |

While only the tag decides, WooCommerce's fields stay as they are.

## Made to order only

![Inventory tab of a Brass Wall Hook: Availability Made to order only, Can be made to order 8](images/product-made-to-order.png)

**Can be made to order** is WooCommerce's stock quantity under another name, because nothing of this item is on a shelf. To sell without a limit, turn off **Stock management** (**Manage stock?** on a variation).

!!! warning "Changing between the choices"
    WooCommerce has one stock quantity, and it keeps its value when you change the choice. If you change **In stock first, then made to order** to **Made to order only**, the 4 that were on the shelf become 4 that can be made. The other way round, 4 that can be made become 4 that are ready to ship. A note beside the number says so when it happens: check the number before you save.

    The second number of **In stock first, then made to order** is not used by the other choices. It is kept, and is there again when you change back.

## In stock first, then made to order

| Field | Meaning |
|---|---|
| **Quantity in stock (ready to ship)** | WooCommerce's stock quantity: the units on your shelf. |
| **Can be made to order** | How many more you can sell with the lead time. It counts down with each sale. Empty means 0. |

The item is out of stock when both numbers are 0. Backorders are never used, and the item always tracks its stock: the plugin keeps backorders off and **Manage stock** on, also when quick edit, a bulk action or an import says otherwise.

**WooCommerce's stock management must be on**, under **WooCommerce → Settings → Products → Inventory**. An item that did not count its own stock before starts with 0 in stock. With the store's stock management off, nothing can be counted, so the item is not for sale.

## Variable products

Recommended setup:

1. On the product's **Inventory** tab, set **Availability** to the choice that most variations have, and leave **Stock management** off.
2. Put the numbers on the variations: **Manage stock?** and a quantity, or **In stock first, then made to order** with its two numbers.
3. Give the variations that differ a choice of their own. The [Bulk availability](#many-variations) tab does this for many at once.

### The product's choice

It is only the default for variations set to **Follow product**. A variation with a choice of its own ignores it.

| On the product | Variations that follow it are |
|---|---|
| **Follow the made-to-order tag** | Made to order if the product has the tag, otherwise in stock |
| **In stock only** | In stock, also with the tag |
| **Made to order only** | Made to order, also without the tag |

### Which quantity counts

With **Stock management** on, the product has a quantity too. It is one number that several variations share. It is never added to a variation's own number.

| The variation | Counts |
|---|---|
| **In stock first, then made to order** | Its own two numbers |
| Any other choice, **Manage stock?** on | Its own quantity |
| Any other choice, **Manage stock?** off, and **Stock management** on for the product | The product's quantity, together with all other variations like it |
| Any other choice, both off | Nothing. There is no limit. |

What a quantity stands for depends on the variation: units on the shelf with **In stock only**, units that can be made with **Made to order only**. With **Follow product**, it depends on what the variation follows.

A line below the product's quantity says how many variations share it, as of the last save. Two setups cause trouble:

- **Variations that share the quantity are partly in stock and partly made to order.** One number then counts units on the shelf and units to be made. The editor warns about this. Turn on **Manage stock?** on those variations.
- **The product's quantity is used up** (at or below WooCommerce's **Out of stock threshold**). The shop then lists the whole product as out of stock, or on backorder if backorders are allowed there, although variations with their own units can still be bought. Enter a new quantity, or turn off **Stock management** on the product if no variation needs it. If the product has "in stock first" variations, the Inventory, Variations and Bulk availability tabs and the products list warn about this.

## How an order is allocated

An order ships as a whole, so the store looks at the whole cart. One of these is enough to make the order made to order:

- it holds a made-to-order item: one set to **Made to order only**, or one that follows the tag and has it;
- it holds an "in stock first" item in a larger quantity than is on the shelf. Two lines of the same item count together, and units [held](#holding-stock) for unpaid orders are not on the shelf.

Then:

1. If neither is the case, all units come from the shelf.
2. If the order is made to order, all its "in stock first" items are made to order, as far as their **Can be made to order** numbers allow. The shelf units stay for the next shopper who wants only items in stock.
3. If that number is too small, the rest comes from the shelf. An item with 0 that can be made therefore stays in stock.
4. **In stock only** items never switch. They ship with the rest.

A Patch Cable with 2 in stock and 5 that can be made:

| Cart | The cable is | Left in stock / can be made |
|---|---|---|
| 1 cable | 1 from the shelf | 1 / 5 |
| 1 cable and a made-to-order table | 1 made to order | 2 / 4 |
| 3 cables | 3 made to order | 2 / 2 |
| 6 cables | 5 made to order, 1 from the shelf | 1 / 0 |
| 8 cables | Cannot be added. 7 is the most. | 2 / 5 |

When the table is removed from the cart, the cable comes from the shelf again.

If you ship a made-to-order unit from the shelf after all, lower **Quantity in stock** and raise **Can be made to order** by hand.

## What shoppers see

The examples use a lead time of `2-3 Weeks`. All wording [can be changed](settings.md#availability).

### Product page

Only items with their own availability get a text here. It shows no count of the units on the shelf. The [availability banner](storefront.md#availability-banner) can take its place, and works for all products.

![Product page of a Patch Cable, 2 m, quantity 1, with the text In Stock](images/product-in-stock.png){ width="600" }

When the chosen quantity is more than the shelf holds, the text changes at once. In a grouped product, each row follows its own quantity.

![The same product page with quantity 3: Made to Order 2-3 Weeks, Only 2 available to ship immediately](images/product-more-than-stock.png){ width="600" }

The product page does not know what else is in the cart.

### Cart and checkout

| The line is | Under the item |
|---|---|
| From the shelf | `Availability: In Stock`, unless [In-stock line items](settings.md#general) is off |
| Made to order | `Made to Order: 2-3 Weeks` |
| More than the shelf holds | `Made to Order: 2-3 Weeks` and `Note: Only 2 available to ship immediately` |
| Switched because of another item | `Made to Order: 2-3 Weeks` and `Note: Made to order because this order contains other made-to-order items` |
| Some of each | `In Stock: 1` and `Made to Order: 5 (2-3 Weeks)` |

When something in the cart could ship sooner in an order of its own, the made-to-order notice gets one more paragraph saying so.

![Cart with a made-to-order table and a Patch Cable that was switched to made to order, with its note and the extra paragraph in the notice](images/cart-switched.png)

If stock changes before the shopper places the order, and more of it would now be made than the shopper saw, checkout stops with "Availability has changed", names the items and asks to place the order again. It does the same with "The production lead time has changed" when you change the lead time in that moment and something in the order has to be made. What counts is what that checkout page showed, so other open tabs and devices do not matter.

These are not stopped:

- wallet buttons and apps that order without the checkout page;
- a classic theme whose own `review-order.php` leaves out the hook `woocommerce_review_order_after_cart_contents`;
- an item that gets the made-to-order tag while a checkout page is open, in a store where no item has its own availability.

The order, its confirmation and its emails still say what is made to order.

While more can be made, WooCommerce's "left in stock" badge is not shown for the item.

## Edit the numbers

Under the fields, **Shoppers see** tells you what a shopper gets with what you have entered.

### Simple product

Open the product and go to **Product data → Inventory**.

![Inventory tab with Availability, Quantity in stock (ready to ship), Can be made to order and the Shoppers see line](images/product-inventory.png)

### One variation

Go to **Product data → Variations** and open the variation.

![Open variation with Availability, the two quantities and the Shoppers see line](images/variation-fields.png)

### Many variations

The **Bulk availability** tab of a variable product lists every variation with its choice and the numbers it uses.

![Bulk availability table with five lengths of the Patch Cable: three with both numbers, one with only Can be made, one without a limit](images/bulk-availability.png)

- A row has a number only where its choice uses one: **In stock** for units on the shelf, **Can be made** for units with the lead time. **No limit** means that nothing is counted.
- Edit single rows, or enter values in the top row and press **Apply** to fill all rows that use them.
- Tick rows to fill only those. Shift-click ticks a range.
- Press **Update** on the product to save. Only what you changed is saved.
- If a sale or another person changed a value since the table was loaded, it is not overwritten. A message names it.

In WooCommerce's own quick edit, bulk edit and reports, the stock quantity is the number on the shelf. For **Made to order only** items it is the number that can be made. If units of an item with two numbers were sold since you opened the form or quick edit, a number you typed is not saved, and a message tells you the current one.

## Badges

The **Products** list shows a badge in the Stock column for items that can be made to order. Other items stay as WooCommerce shows them.

| Item | Badge |
|---|---|
| In stock first, then made to order | `4 in stock · 6 can be made`. A variable product shows the totals of its "in stock first" variations. |
| Made to order only | `Made to order · 8 can be made`, or `Made to order` without a limit |
| Variable product with some variations set to made to order only | `Made to order: 2 of 5 variations`, if none sells from stock first |

![Products list with the badges 4 in stock, 6 can be made and Made to order, 8 can be made](images/products-list.png)

In the editor, the row of each variation has a badge with its choice.

## Orders

The numbers go down when WooCommerce takes stock for an order: when it is paid, or set to processing, on hold or completed. The order screen shows how many units of each line were promised from the shelf and made to order, and an order note lists both numbers before and after.

![Order screen of 6 Patch Cables: In stock 1, Made to order 5](images/admin-order-split.png)

| What happens | Effect on the numbers |
|---|---|
| The order is cancelled, fails or is set back to pending | Each unit goes back to the number it came from. |
| Refund with **Restock refunded items** | Made-to-order units go back first, to **Can be made to order** ([or to the shelf](settings.md#availability)), then shelf units. |
| You raise a quantity on the order screen | Made-to-order units are used first if the order already has some, otherwise shelf units. |
| You lower a quantity or remove a line | Made-to-order units go back first. |
| You change a quantity while the order holds no stock, for example an unpaid order | Neither number changes. What the line says is decided again with the rules above. |

An order added in the admin or through the REST API has no checkout. The same rules apply when WooCommerce takes its stock, and the result is saved on the order then.

## Holding stock

WooCommerce's **Hold stock (minutes)** setting covers both numbers: units in an unpaid order are set aside for it. If you empty that field, WooCommerce holds nothing, and two shoppers can both buy the last unit.

When a customer leaves the payment and then orders again with another cart or another shipping method, the new order gets the units that the first one held, if it contains an item with its own availability.

You can still correct the numbers of an item while an unpaid order waits. When the customer pays that order, the numbers are checked again:

- The promised units are there: the payment goes on.
- There are enough units, but not as promised, for example none in stock and one that can be made: the payment stops once, names the items and shows their new availability. The next try goes through.
- There are too few units: the payment stops, names the item, and the order stays unpaid. Its units are not set aside any more, so another order can have them.

A payment that your store has already received cannot be stopped, see [Limits](#limits).

## Limits

- Both numbers count whole units.
- If your store receives a payment, or you change the status of an order yourself, when the promised units in stock are gone, the order takes made-to-order units instead, and an order note says so. If those are used up too, stock goes below zero, and the note says how many units are missing.
- With WooCommerce's newer add-to-cart block, a simple product with one unit or none in stock has no quantity field on its product page. Shoppers can raise the quantity in the cart.

## Customers who are waiting

Some stores have a plugin that keeps a list of customers who want to hear when a sold-out item is back. If that plugin is [connected to CraftClock](#connect-another-plugin), you decide with every save whether they are told. Without such a plugin nothing changes in your store.

![Question before saving: two variations with the number of customers who wait for each, and the buttons Save and tell them, Save, don't tell them, and Cancel](images/waiting-customers.png)

You are asked when customers wait for an item, it can be bought after the save, and the save made it available or raised one of its two numbers. Changing an item without a count from **On backorder** to **In stock** also asks.

- **Save and tell them** tells the customers of all items in the list.
- **Save, don't tell them** counts for this save only. The customers stay on the list, and the next save that adds units asks again.
- **Cancel** saves nothing.

Quick edit, bulk edit, the bulk actions for variations, the product import and a **phone app** cannot ask before they save. They tell nobody, and a notice in the admin asks you afterwards:

- **Tell them now** tells them. If the item is sold out again by then, or nobody is waiting any more, nobody is told.
- **Not now** keeps them on the list, and you are asked again with the next units.

The notice waits until you answer. It belongs to the user who saved the item, and other users do not see it. It appears on the admin pages of WordPress and the products list, but not on **WooCommerce > Home** and in **Analytics**, which hide notices. When a scheduled product goes live, its author is asked. If the author may not edit it, everyone who can edit products is asked. They are also asked when CraftClock is turned on again and that makes items available. This happens a few items at a time with the next page views, and an item is not sold until its turn. If several variations in a question have the same name, their ID is added.

If somebody bought the item while you had the page open, WooCommerce may refuse your new quantity. Nobody is told then, even after **Save and tell them**. A message above the product says so. Check the quantity and save again.

You are not asked when units come back from a cancelled or refunded order, or when a system with a WooCommerce API key changes the numbers. The customers are then told whenever a sold-out item becomes available, as the other plugin does by itself. Such a system can [decide this too](rest-api.md#waiting-customers).

### Connect another plugin

For developers. CraftClock keeps no list of customers and sends nothing. The plugin that does, or a small one between the two, needs these hooks:

| Hook | Use |
|---|---|
| Filter `cwcc_waiting_customers` `( int $count, int $product_id )` | Add the number of customers who wait for this product or variation. Without a function on this filter, all of this is off. |
| Filter `cwcc_may_tell_waiting_customers` `( bool $may, int $product_id )` | Ask it before you tell anybody because of a change of stock. It gives `false` after a no and while a merchant still has to answer, `true` after a yes, and otherwise the value you passed. |
| Action `cwcc_tell_waiting_customers` `( int $product_id )` | Tell them now. Runs after a yes when the stock status did not change, so that nothing else would tell them. |

```php
add_filter( 'cwcc_waiting_customers', fn( $count, $id ) => $count + my_count_waiting( $id ), 10, 2 );
add_action( 'cwcc_tell_waiting_customers', 'my_send_mails' );

foreach ( array( 'product', 'variation' ) as $type ) {
	add_action(
		"woocommerce_{$type}_set_stock_status",
		function ( $id, $status ) {
			if ( 'instock' === $status && apply_filters( 'cwcc_may_tell_waiting_customers', true, $id ) ) {
				my_send_mails( $id );
			}
		},
		20,
		2
	);
}
```

- WooCommerce's stock status actions always run, whatever the answer is. Ask the filter during the action, not in a later job.
- Count only customers you would tell, so that the number is right and the question ends once they were told.
- The filter is called often. Answer it from memory, or with a fast query.
- `cwcc_may_tell_waiting_customers` returns what you passed when CraftClock is off, so your code needs no check for it.

## Things to check

!!! warning "Back-in-stock mails"
    WooCommerce has one status, "in stock", for units on the shelf and units that can be made. When you raise **Can be made to order** on an item that was sold out, its status changes to in stock. A plugin that mails everyone who asked to be told when the item is back acts on that change, although nothing is on the shelf. If the plugin is [connected to CraftClock](#connect-another-plugin), you are [asked first](#customers-who-are-waiting). If not, check its mail text or pause it before you add made-to-order units.

- WooCommerce's **Out of stock threshold** applies to an "in stock first" item only when **Can be made to order** is 0.
- WooCommerce's "out of stock" email is sent when both numbers are used up. The "low stock" email still follows the number on the shelf.
- If another plugin replaces WooCommerce's product type for an item, the classic **Add to cart** button may offer only the shelf units.

## With an older WooCommerce

Older versions than 11.3.1 cannot keep the two numbers from being oversold. With one of them the plugin uses only the made-to-order tag. There are no availability fields, badges or product page texts, and a notice on the Plugins, Products and settings screens says so.

Your choices and numbers are kept for when you update WooCommerce. Until then, "in stock first" items sell like any other item, from the stock quantity alone. Orders you already have keep what they say, and units they took still go back to the number they came from.

## If you turn the plugin off

WooCommerce knows only the number on the shelf, so only those units can be bought. An item with 0 on the shelf can still be listed as in stock until you save it, but it cannot be bought. Both numbers are kept for when you turn the plugin on again.

While it is off, cancelling or restocking an order adds all of its units to the stock quantity, also those that were made to order. Raising a quantity takes the extra units from the stock quantity.

When you turn it on again:

- Items that were marked out of stock although some can be made are for sale again, and backorders are off again for "in stock first" items.
- Units that went back to stock in the meantime are not returned a second time. They stay in **Quantity in stock**: move the ones that still have to be made to **Can be made to order**.
- An order line whose item or quantity was changed shows no availability until you edit and save the items of the order, or its stock is taken. On an unpaid order, the payment page asks the customer once to confirm if units have to be made.
