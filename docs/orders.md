# Orders and stored data

## Admin order screen

![Admin order screen with the line Made to Order 2-3 Weeks in the order details](images/admin-order.png)

Orders with made-to-order items show one summary line in the order details. [Its text can be changed or switched off](settings.md#admin-order-screen).

The `Availability` and `Production Lead Time` item fields are hidden from the items table on this screen to keep it readable. They are still stored on the order.

Lines of items with their own [availability](availability.md) show how many units were promised from stock and how many made to order:

![Order screen of 6 Wall Shelves with In stock 1 and Made to order 5 under the item name](images/admin-order-split.png)

For items set to In stock first, then made to order, order notes also list both counts whenever units are taken or returned.

If the units cannot be taken or returned at that moment, for example because the database is too busy, the order gets a note such as `Stock not taken yet: Oak Side Table.` The plugin tries again every minute, whatever happens to the order in the meantime: units that you refund and restock before that, or cancel, are not taken. Nobody else can buy the units until then. When it has worked, the usual note with both counts follows. If the note says that this could not be stored for later either, check the stock of the items yourself.

An order line or an order whose units cannot be returned at that moment cannot be deleted. You get a message: try again a little later.

## What is saved at checkout

| Where | Field | Value |
|---|---|---|
| Each order item, except [hidden parts](#items-with-hidden-parts) | `Availability` | The made-to-order label, the in-stock value, or both with counts, such as `1 In Stock, 5 Made to Order` |
| Made-to-order items, when a lead time is set | `Production Lead Time` | The lead time as text |
| Items with their own availability | `_cwcc_ready_quantity`, `_cwcc_made_to_order_quantity` | Units promised from stock and made to order |
| Items set to In stock first, then made to order, once stock is taken | `_cwcc_ready_taken`, `_cwcc_made_to_order_taken` | Units the line holds from each count. Bookkeeping: do not edit. |
| Items that share [one number of units that can be made](availability.md#one-number-for-all-variations) | `_cwcc_made_to_order_from` | The product whose number the made-to-order units came from. Bookkeeping: do not edit. |
| Items with their own availability | `_cwcc_product_id` | The product or variation that these values are about. Bookkeeping: do not edit. |
| Items whose units could not be taken or returned at once | `_cwcc_units_due` | What still has to be done, `-` when it is done. Bookkeeping: do not edit. |
| [Hidden parts, and items that speak for one](#items-with-hidden-parts) | `_cwcc_own_availability`, `_cwcc_own_lead_time` | What this line itself was promised. Bookkeeping: do not edit. |
| The order | `_cwcc_has_made_to_order` | `yes` or `no` |
| Orders with made-to-order units of items with their own availability | `_cwcc_made_to_order_label` | The made-to-order label at that time |

These are copies. After the order is placed:

- changing the lead time, the labels, a product's tags or its availability does not change them;
- order pages, emails and the admin summary keep quoting the saved lead time;
- deleting a product for good does not change them either. A refund or a cancellation returns no units then, because there is no item to return them to;
- if an unpaid order is paid later and something in it has to be made by now, the payment page names those items and asks once to confirm. Only they get the current lead time. If the order quotes two lead times then, its notice shows both. If there are [too few units](availability.md#holding-stock), the order cannot be paid;
- if a payment fails and the customer places the order again on the checkout page, WooCommerce uses the same order, and it gets the availability and lead time that the page shows by then;
- editing the quantity of a line with its own availability on the order screen updates that line's counts and text;
- putting another product or variation on a line, for example through the REST API, returns the units to the old item, takes new ones, and updates the line's counts and text;
- the wording, colors and on/off switches of the notices always come from the current settings, also for old orders. Only the made-to-order label is kept, for orders that have `_cwcc_made_to_order_label`.

### Items with hidden parts

Another plugin can sell an item with [parts in rows of their own](storefront.md#items-with-parts-in-rows-of-their-own) and hide these rows. The order then has a line for the item and one for each part, and packing slips, exports and other systems find the same text on them that the customer sees:

- The line of the item has `Availability` and `Production Lead Time` for itself and its hidden parts. If a part is made to order, so is the item.
- The lines of the hidden parts have neither.

What each of these lines was promised itself stays on it in `_cwcc_own_availability` and `_cwcc_own_lead_time`, wherever that is not what `Availability` says. Units are counted by that. When you change or delete the line of a part, the line of the item follows.

Orders that were placed with version 1.3.0 or older have `Availability` on every line. They show the same as before, and get the new form when they are paid, or when something in them is edited or deleted.

## REST API and webhooks

The item fields are normal WooCommerce order item meta, so they are included in REST API order responses and order webhooks:

```json
"meta_data": [
  { "key": "Availability", "value": "Made to Order" },
  { "key": "Production Lead Time", "value": "2-3 Weeks" }
]
```

See [REST API](rest-api.md#order-lines) for the counts and for reading and writing product availability.

## Orders without saved data

Orders placed before the plugin was installed have none of these fields and show no notice.

The same is true for items that only follow the tag in orders created in the admin or through the REST API. Items with their own availability get the fields when WooCommerce takes stock for such an order (processing, on hold or completed, with stock management on), and the order shows the notice if any unit is made to order.

## Known limits

These cases are rare. The order note says what happened when the plugin can tell.

- A payment that has already been received cannot be refused, for example from a payment provider's own page or when you set an order to paid yourself. If the units are gone by then, the count goes below 0 and the order note says how many units are missing.
- When an order is cancelled or one of its items is changed at the very moment it is paid, a count can be off by the units of that order. Correct it by hand.
- If a variation that shares [one number of units that can be made](availability.md#one-number-for-all-variations) is deleted for good, units in open orders that were made to order still go back to that number. Its units from the shelf do not go back, and the order note says so.
- Setting the stock with bulk edit writes the number you enter, even if a unit was sold just before.
- If another plugin makes a copy of an order that has already taken its units, cancelling the copy adds units that were never taken.
- An item without its own setting that gets the product tag while an order for it is unpaid stays "In Stock" on that order.
- For items with their own availability setting, an unpaid order does not reserve a unit that you take out of the count by hand. Leave the unit in the count until the order is paid, otherwise the payment is refused.
