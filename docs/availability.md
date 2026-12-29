# Availability per product

Every product and variation has an **Availability** setting. You can leave it alone: an item then follows the made-to-order tag, as described in [Overview](index.md#set-it-up). Set it when variations of one product differ, or when you have some units on the shelf and can make more.

This needs WooCommerce 11.3.1 or newer. See [With an older WooCommerce](#with-an-older-woocommerce).

## The four choices

| Choice | What it means |
|---|---|
| **Follow product** (variations) or **Follow the made-to-order tag** (products) | The default. A variation uses its product's choice. A product uses the tag. |
| **In stock only** | Never made to order, also when the product has the tag. |
| **Made to order only** | Always made to order, also without the tag. |
| **In stock first, then made to order** | You give two numbers: how many are on the shelf, and how many more you can make. On a [variable product](#one-number-for-all-variations) the second number is shared by its variations. |

Most items need one of the middle two. With them, WooCommerce's own stock settings decide whether the item can be bought, and the plugin does not change its stock.

The editor shows only the numbers that a choice uses:

| Choice | Numbers |
|---|---|
| **In stock only** | WooCommerce's stock fields, as always. |
| **Made to order only**, with **Stock management** on | One: **Can be made to order**. It counts down with each sale, and the item is out of stock at 0. |
| **Made to order only**, with **Stock management** off | None. There is no limit. |
| **In stock first, then made to order** | Two: **Quantity in stock (ready to ship)** and **Can be made to order**. |

While only the tag decides, WooCommerce's fields stay as they are. For a product with the tag, its stock quantity is the number of units that can be made.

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

If one number says how many you can make, whichever variation is ordered, use [one number for all variations](#one-number-for-all-variations). Otherwise:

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
| **In stock first, then made to order** | In stock while they have units of their own, then made to order from [one number for all](#one-number-for-all-variations). The variations are not offered this choice themselves. |

### One number for all variations

A belt comes in three sizes. You have a few of them in stock, and material for 20 more belts of any size.

1. On the product's **Inventory** tab, set **Availability** to **In stock first, then made to order**. Its quantity is now called **Units that can be made, for all variations**. Enter 20. If the product had a quantity already, it stays as it is. Press **Update** before you turn on **Manage stock?** for a size, so that units of earlier orders go back to the number they came from.
2. Leave the variations on **Follow product**. For a size with units in stock, turn on **Manage stock?** and enter how many, or type the number in the **In stock** column of the [Bulk availability](#many-variations) tab. Leave the others alone.

![Inventory tab of a Leather Belt: Availability In stock first, then made to order, Units that can be made, for all variations 20](images/product-shared-quantity.png)

| Size | In stock | Can be made | A shopper who buys 1 gets | A shopper who buys 5 gets |
|---|---|---|---|---|
| S | 3 | 20, shared | 1 from stock | 5 made to order |
| M | none | 20, shared | 1 made to order | 5 made to order |
| L | 1 | 20, shared | 1 from stock | 5 made to order |

![Bulk availability table of the Leather Belt: 3 in stock for S, none for M, 1 for L, and 20 that can be made in each row as plain text](images/bulk-availability-shared.png)

- Each size sells its own units in stock first. After that, or without any, it sells units that can be made. Those count down in the one number of the product.
- All sizes together never sell more than that number, also in one cart, at the same moment or in unpaid orders.
- When the number is 0 or below, sizes with units in stock stay for sale, and the others are out of stock. The product is in stock as long as one size can be bought.
- When an order is cancelled, each unit goes back to the number it came from.
- When an order [has to be made anyway](#how-an-order-is-allocated), the units in stock stay there as far as the shared number allows. If that is too small for the whole cart, sizes without units in stock get it first.
- WooCommerce's emails about low stock and no stock for the product are about the shared number. No email says that a size is sold out as long as it can be made.
- Backorders are not used.

A size with a choice of its own is different: **In stock only** sells its own units, and **Made to order only** with **Manage stock?** on has its own number. **Made to order only** without a number of its own uses the shared one, and so does **In stock only**, as with WooCommerce itself.

**In stock first, then made to order** is not offered for a size here, because the number that can be made is the product's. A size that has it already, for example from before the product shared its number, keeps it: it sells from two numbers of its own and never uses the shared one. The editor says so at that size. To change it, press **Use the shared number** there, then **Update**. The size is then on **Follow product**, and its number in stock stays.

If your product already has the number of units you can make as its stock quantity, changing the choice is the whole changeover. No number changes, not one below 0 either, and nobody is told that something is back.

Three things to look at before: a variation on **Follow product** with a number of its own sells that number as units in stock from then on, whatever it counted before. A variation set to **In stock first, then made to order** keeps its own two numbers until you change it. And backorders are turned off for the product.

### Which quantity counts

With **Stock management** on, the product has a quantity too. It is one number that several variations share. It is never added to a variation's own number.

| The variation | Counts |
|---|---|
| **In stock first, then made to order** | Its own two numbers |
| **Follow product**, and the product is set to **In stock first, then made to order** | Its own quantity with **Manage stock?** on, and then the product's |
| Any other choice, **Manage stock?** on | Its own quantity |
| Any other choice, **Manage stock?** off, and **Stock management** on for the product | The product's quantity, together with all other variations like it |
| Any other choice, both off | Nothing. There is no limit. |

What a quantity stands for depends on the variation: units on the shelf with **In stock only**, units that can be made with **Made to order only**. With **Follow product**, it depends on what the variation follows.

A line below the product's quantity says how many variations share it, as of the last save. Two setups cause trouble:

- **Variations that share the quantity are partly in stock and partly made to order.** One number then counts units on the shelf and units to be made. The editor warns about this. Turn on **Manage stock?** on those variations.
- **The product's quantity is used up**, with another choice than **In stock first, then made to order** on the product (at or below WooCommerce's **Out of stock threshold**). The shop then lists the whole product as out of stock, or on backorder if backorders are allowed there, although variations with their own units can still be bought. Enter a new quantity, or turn off **Stock management** on the product if no variation needs it. If the product has "in stock first" variations, the Inventory, Variations and Bulk availability tabs and the products list warn about this.

## How an order is allocated

An order ships as a whole, so the store looks at the whole cart. One of these is enough to make the order made to order:

- it holds a made-to-order item: one set to **Made to order only**, or one that follows the tag and has it;
- it holds an "in stock first" item in a larger quantity than is on the shelf. Two lines of the same item count together, and units [held](#holding-stock) for unpaid orders are not on the shelf.

Then:

1. If neither is the case, all units come from the shelf.
2. If the order is made to order, all its "in stock first" items are made to order, as far as their **Can be made to order** numbers allow. The shelf units stay for the next shopper who wants only items in stock.
3. If that number is too small, the rest comes from the shelf. An item with 0 that can be made therefore stays in stock.
4. **In stock only** items never switch. They ship with the rest.

A Wall Shelf with 2 in stock and 5 that can be made:

| Cart | The item is | Left in stock / can be made |
|---|---|---|
| 1 item | 1 from the shelf | 1 / 5 |
| 1 item and a made-to-order table | 1 made to order | 2 / 4 |
| 3 items | 3 made to order | 2 / 2 |
| 6 items | 5 made to order, 1 from the shelf | 1 / 0 |
| 8 items | Cannot be added. 7 is the most. | 2 / 5 |

When the table is removed from the cart, the item comes from the shelf again.

If you ship a made-to-order unit from the shelf after all, lower **Quantity in stock** and raise **Can be made to order** by hand.

## What shoppers see

The examples use a lead time of `2-3 Weeks`. All wording [can be changed](settings.md#availability).

### Product page

Items with their own availability and items with the made-to-order tag get a text here. It shows no count of the units on the shelf. The [availability banner](storefront.md#availability-banner) can take its place, and works for all products.

![Product page of a Wall Shelf, 60 cm, quantity 1, with the text In Stock](images/product-in-stock.png){ width="600" }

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

![Cart with a made-to-order table and a Wall Shelf that was switched to made to order, with its note and the extra paragraph in the notice](images/cart-switched.png)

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

![Bulk availability table with five widths of the Wall Shelf: three with both numbers, one with only Can be made, one without a limit](images/bulk-availability.png)

- A row has a number only where its choice uses one: **In stock** for units on the shelf, **Can be made** for units with the lead time. **No limit** means that nothing is counted.
- Edit single rows, or enter values in the top row and press **Apply** to fill all rows that use them.
- Tick rows to fill only those. Shift-click ticks a range.
- Press **Update** on the product to save. Only what you changed is saved.
- With [one number for all variations](#one-number-for-all-variations), a row shows that number under **Can be made** as plain text. Change it on the **Inventory** tab. A number under **In stock** turns on **Manage stock?** for that variation, and an empty field turns it off. **In stock first, then made to order** is offered only in rows that have it already.
- If a sale or another person changed a value since the table was loaded, it is not overwritten. A message names it.

To set **Availability** for many products at once, use **Bulk actions → Edit** in the products list. It changes no quantity.

In WooCommerce's own quick edit, bulk edit and reports, the stock quantity is the number on the shelf. For **Made to order only** items, and for products with [one number for all variations](#one-number-for-all-variations), it is the number that can be made. If units of an item with two numbers were sold since you opened the form or quick edit, a number you typed is not saved, and a message tells you the current one.

## Badges

The **Products** list shows a badge in the Stock column for items that can be made to order. Other items stay as WooCommerce shows them.

| Item | Badge |
|---|---|
| In stock first, then made to order | `4 in stock · 6 can be made`. A variable product shows the totals of its "in stock first" variations. With one number for all variations, the first is the sum of their own units, and the second is that number. |
| Made to order only, or with the made-to-order tag | `Made to order · 8 can be made`, or `Made to order` without a limit |
| Variable product with some variations set to made to order only | `Made to order: 2 of 5 variations`, if none sells from stock first |

![Products list with the badges 4 in stock, 6 can be made, Made to order, and Made to order, 8 can be made](images/products-list.png)

In the editor, the row of each variation has a badge with its choice.

## Orders

The numbers go down when WooCommerce takes stock for an order: when it is paid, or set to processing, on hold or completed. The order screen shows how many units of each line were promised from the shelf and made to order, and an order note lists both numbers before and after.

![Order screen of 6 Wall Shelves: In stock 1, Made to order 5](images/admin-order-split.png)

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

If your store uses Back In Stock Notifier, you are asked before customers who wait for a sold-out item are told that it is back, whether the units are in stock or can only be made. See [Restock emails](restock-emails.md).

## Things to check

!!! warning "Back-in-stock mails"
    WooCommerce has one status, "in stock", for units on the shelf and units that can be made. When you raise **Can be made to order** on an item that was sold out, its status changes to in stock. A plugin that mails everyone who asked to be told when the item is back acts on that change, although nothing is on the shelf. With [Back In Stock Notifier](restock-emails.md) you are asked first. With any other plugin that is not [connected](restock-emails.md#connect-another-plugin), check its mail text or pause it before you add made-to-order units.

- WooCommerce's **Out of stock threshold** applies to an "in stock first" item only when **Can be made to order** is 0.
- WooCommerce's "out of stock" email is sent when both numbers are used up. The "low stock" email still follows the number on the shelf.
- With [one number for all variations](#one-number-for-all-variations), a unit that an order takes for a deleted variation can only go back to the shared number. Units on the shelf of that variation are not counted any more.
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
