# REST API

To read and write availability from another system, use the WooCommerce REST API (`wc/v3`). CraftClock adds one field, `casoware_craftclock`, to products and variations, and one endpoint that [adds or removes units](#adjust). It needs WooCommerce 11.3.1 or newer.

## The two numbers

An item set to [In stock first, then made to order](availability.md) has the API value `buckets` and two counts:

| Count | Field | Meaning |
|---|---|---|
| Ready to ship | `stock_quantity` (WooCommerce) | Units on the shelf |
| Made to order | `casoware_craftclock.made_to_order_quantity` | Units that can still be sold with the lead time |

Only `buckets` items have the second count. For all others `made_to_order_quantity` is `null`:

| `availability` | `stock_quantity`, if `manage_stock` is on | `made_to_order_quantity` |
|---|---|---|
| `buckets` | Units on the shelf | A number |
| `ready` | Units on the shelf | `null` |
| `buckets` on a variable product | Units that can be **made**, for [all its variations](#one-number-for-all-variations) | `null` |
| `made_to_order` | Units that can still be **made**. Nothing is on a shelf. Without managed stock there is no limit. | `null` |
| `follow` | As for the product's own setting. If that is `follow` too, the tag decides: units that can be made with the tag, units on the shelf without it. | `null` |

A variation with a `pool` also sells the units of its product, see below.

Before restocking an item, read `resolved_availability` and `pool` to find out what its counts mean, even when `state` is `out_of_stock`.

For a `buckets` item, both at 0 means out of stock. The store lowers the counts when WooCommerce takes stock for an order, and returns units on cancellation or a restocked refund. [How an order is allocated](availability.md#how-an-order-is-allocated) decides which count they come from. Backorders are not used.

## One number for all variations

A variable product set to `buckets` shares [one number of units that can be made](availability.md#one-number-for-all-variations) between its variations. That number is the `stock_quantity` of the product. The product and every variation that sells from it have `pool`:

```json
{
  "id": 123,
  "manage_stock": true,
  "stock_quantity": 3,
  "casoware_craftclock": {
    "availability": "follow",
    "made_to_order_quantity": null,
    "pool": { "product_id": 120, "quantity": 20 },
    "state": "ready_to_ship",
    "warning": null,
    "waiting_customers": null,
    "resolved_availability": "buckets"
  }
}
```

- `pool.product_id` is the product to read, write or [adjust](#adjust) for that number. `pool.quantity` is its `stock_quantity`, which can be below 0. `pool` is `null` for all other items, and read only.
- `stock_quantity` of a variation that manages its own stock counts its units on the shelf. They are sold first. A variation that does not manage its own stock has none, and WooCommerce shows it the number of the product as its `stock_quantity`: do not add that up.
- To switch a product over, send `{ "casoware_craftclock": { "availability": "buckets" } }` for the product. A product that manages its stock keeps its number, whatever it is, and nothing changes on its variations. To count units on the shelf of a variation, send `manage_stock: true` and its `stock_quantity`.
- Do not send a `made_to_order_quantity` for the product: it is refused. The switch works whatever its variations are set to.
- A variation of such a product cannot be set to `buckets`: the request is refused with status 400 and `casoware_craftclock_invalid`. Set `follow` to use the shared number. A variation that is `buckets` already keeps its two counts and has no `pool`. You can send its `buckets` back unchanged, also with a new `made_to_order_quantity`.

## Read

```text
GET /wp-json/wc/v3/products/{product_id}/variations?per_page=100
```

```json
{
  "id": 123,
  "sku": "SHELF-60cm",
  "manage_stock": true,
  "stock_quantity": 2,
  "stock_status": "instock",
  "casoware_craftclock": {
    "availability": "buckets",
    "made_to_order_quantity": 5,
    "pool": null,
    "state": "ready_to_ship",
    "warning": null,
    "waiting_customers": null,
    "resolved_availability": "buckets"
  }
}
```

`availability` is the item's own setting:

| Value | In the admin |
|---|---|
| `follow` | Follow product, or Follow the made-to-order tag |
| `ready` | In stock only |
| `made_to_order` | Made to order only |
| `buckets` | In stock first, then made to order |

`resolved_availability` is read only. It gives the setting that applies after following the product and its tag. Its values are `ready`, `made_to_order` and `buckets`. The current quantities do not affect it. For example, a sold-out variation that follows a product set to **Made to order only** has `availability: "follow"`, `resolved_availability: "made_to_order"` and `state: "out_of_stock"`. Raising its own `stock_quantity` allows more units to be made. A product with a shared pool and the variations that follow it resolve to `buckets`.

`state` is read only: `ready_to_ship`, `made_to_order` or `out_of_stock`. It says what a shopper who buys the item on its own gets now, after following the product and its tag. It has no useful meaning on a variable product itself.

`warning` is read only: a text, or `null`. A variation set to `buckets` has a text when its product tracks stock for the whole product and that stock is used up. The shop then lists the whole product as out of stock (or on backorder), whatever its variations have. A write still succeeds. To fix it, send `manage_stock: false` for the product.

`stock_status` is `instock` while either count is above 0, so do not read it as "on the shelf".

!!! note "Units held by unpaid orders"
    `stock_quantity`, `made_to_order_quantity` and `state` do not subtract units that unpaid orders [hold](availability.md#holding-stock). With one unit on the shelf that is held, `state` is still `ready_to_ship`, although the next shopper gets a made-to-order unit or none. Read `state` as what the counts say, not as a promise to the next shopper.

## Write

| What | Request |
|---|---|
| One variation | `PUT /wp-json/wc/v3/products/{product_id}/variations/{id}` |
| Several variations | `POST /wp-json/wc/v3/products/{product_id}/variations/batch` |
| One or several simple products | `PUT /wp-json/wc/v3/products/{id}`, `POST /wp-json/wc/v3/products/batch` |

```json
{
  "update": [
    { "id": 123, "stock_quantity": 4, "casoware_craftclock": { "availability": "buckets", "made_to_order_quantity": 10 } },
    { "id": 124, "casoware_craftclock": { "made_to_order_quantity": 0 } },
    { "id": 125, "casoware_craftclock": { "availability": "follow" } }
  ]
}
```

- Send only what changes. Values you leave out stay as they are.
- `resolved_availability`, `pool`, `state`, `warning` and `waiting_customers` are ignored on write, so you can send back a value you read.
- Setting `buckets` turns on `manage_stock` and turns off backorders for the item.
- An item that did not manage its own stock starts with 0 in stock when you set `buckets`, unless the same request has a `stock_quantity`. This is also so if it showed a product-level number before.
- Send `made_to_order_quantity` as a number only for an item that is `buckets`, or becomes so in the same request. `null` changes nothing, so you can send back what you read.
- Changing away from `buckets` keeps `manage_stock` on and keeps `stock_quantity`. When you change to `made_to_order`, that number starts to count units that can be made, so send the right one in the same request.
- The made-to-order count reads as `null` after such a change, but it is kept. If you set `buckets` again without a number, it is back, and the response shows it.
- `manage_stock` must stay `true` for a `buckets` item. To turn it off, set another `availability` in the same request. While the store's stock management is off, WooCommerce reads it as `false`, and sending that back is accepted.
- On an item that does not manage stock, WooCommerce ignores `stock_quantity`. A variation can show `manage_stock` as `"parent"`.
- Counts are absolute values. A sale between your read and your write is overwritten. Write them after a stock count, right after a fresh read, and not on a timer. When you know how many units came or went, [adjust](#adjust) the counts instead.

## Waiting customers

With Back In Stock Notifier, or another [connected plugin](restock-emails.md#connect-another-plugin), you decide about [restock emails](restock-emails.md) here, too:

| Field in `casoware_craftclock` | Meaning |
|---|---|
| `waiting_customers` | Read only. How many customers wait to hear that they can buy the item. For a product with [one number for all variations](#one-number-for-all-variations), the customers of all variations that sell from it. `null` when no plugin counts them. |
| `tell_waiting_customers` | Only in a request, and it counts for that request only. `true`: tell them, if the item can be bought. `false`: do not tell them, and ask nobody; they keep waiting. |

If a request leaves out `tell_waiting_customers` and `stock_status` changes from `outofstock` to `instock`, also when you only added made-to-order units, nobody is told. The item goes on [the list](restock-emails.md#the-list) in the admin, where a person decides. With the setting **Send as the notifier does** they are told instead.

To let a person decide in your own system, write with `false` first and ask if `waiting_customers` in the response is above 0. After a yes, send `true` on its own:

```json
{ "casoware_craftclock": { "tell_waiting_customers": true } }
```

[Adjustments](#adjust) have both fields, too.

- A plugin that is not connected cannot be held back: it acts on every change to `instock`.
- `false` does not take an item off the list that is on it because of an earlier change.
- Units added to an item that is still `instock` put it on the list only in requests without a **WooCommerce API key**: from a phone app, with an application password, or with the login of a browser.
- `true` on a variable product also reaches the variations that use the product's own stock. Variations with their own stock need their own `true`. With [one number for all variations](#one-number-for-all-variations) it reaches every variation that sells from it while that number is above 0.
- Requests for orders have no `tell_waiting_customers`. If a cancelled or refunded order brings a sold-out item back, the item goes on the list.

## Adjust

To add or remove units, send the difference. The store applies it to the counts as they are at that moment, so no sale is overwritten and you do not have to read first.

| Use | When |
|---|---|
| Adjust | You know the change: units were built, arrived, broke or moved from one count to the other |
| [Write](#write) | You know the total: a stock count, or a new limit for units you can make |

```text
POST /wp-json/wc-casoware-craftclock/v1/adjustments
```

Three units were built. They are on the shelf now and can no longer be made:

```json
{
  "adjustments": [
    { "id": 123, "stock_quantity": 3, "made_to_order_quantity": -3, "request_id": "build-884-1" }
  ]
}
```

```json
{
  "adjustments": [
    {
      "id": 123,
      "request_id": "build-884-1",
      "stock_quantity": 5,
      "made_to_order_quantity": 2,
      "state": "ready_to_ship",
      "stock_status": "instock",
      "waiting_customers": null,
      "repeated": false
    }
  ]
}
```

| Field | Meaning |
|---|---|
| `id` | A simple product, a variation, or a variable product that manages its own stock |
| `stock_quantity` | Units to add, or to remove with a minus sign. For any item that manages its own stock. With [one number for all variations](#one-number-for-all-variations), the product has the units that can be made, and a variation those on its shelf. |
| `made_to_order_quantity` | The same for units that can be made. Only for `buckets` items with a count of their own, not for a variable product or a variation with a `pool`. |
| `request_id` | Required. Your own ID for this change: 1 to 100 letters, digits and `-` `_` `.` `:`. Upper and lower case are different. |
| `allow_negative` | `true` lets `stock_quantity` go below 0. The made-to-order count never does. |
| `tell_waiting_customers` | `true` or `false`, for customers who [wait for the item](#waiting-customers) |

- At least one of the two numbers must be other than 0. A request can have up to 100 adjustments.
- Each adjustment is applied completely or not at all. One that fails does not stop the others.
- The response has one result for each adjustment, in the same order, with the counts **after** the change. `made_to_order_quantity` is `null` for items that are not `buckets`.
- Units held by unpaid orders are not subtracted, here as in the [counts](#read) you read.
- Adjustments can take units that were promised to unpaid orders. Such an order keeps its text and takes what is left in either count when it is paid; if nothing is left, `stock_quantity` goes below 0.
- An absolute [write](#write) at the same moment as an adjustment can overwrite it in one of the two counts only, so do not use both for the same item at the same time.

### Send it again

If you get no answer, or an answer you cannot use, send the same adjustment with the same `request_id`. It never changes the counts twice, also when both requests arrive at the same moment.

- A repeat gets the first answer with `"repeated": true`. Its counts are those after the first request, not today's.
- The same `request_id` with another item, number, `allow_negative` or `tell_waiting_customers` is an error, and nothing changes.
- A repeat never tells waiting customers again. If the first request broke off after it had started to tell them, those who still wait are not told, and the item goes on the list in the admin.
- An adjustment that was refused does not use up its `request_id`.
- The store remembers a `request_id` for 30 days. After that it counts as new.

So use one `request_id` for one event in your system, such as a build or a delivery line, and never make up a new one for a retry.

### Errors of adjustments

The answer is HTTP 200 also when adjustments fail, so check every result for an `error` object:

```json
{
  "id": 123,
  "request_id": "build-885-1",
  "error": {
    "code": "casoware_craftclock_not_enough",
    "message": "Not enough units. stock_quantity is 5 and made_to_order_quantity is 2. Nothing was changed.",
    "data": { "status": 400, "stock_quantity": 5, "made_to_order_quantity": 2 }
  }
}
```

| `code` | `status` | Reason |
|---|---|---|
| `casoware_craftclock_not_enough` | 400 | A count would go below 0. `data` has the current counts. |
| `casoware_craftclock_invalid` | 400 | A field is missing or wrong, the item does not manage its own stock (for example a variation that uses its product's), or it has no made-to-order count. For a variation, the message names the product that has the number. |
| `casoware_craftclock_request_id_used` | 409 | The `request_id` belongs to another adjustment |
| `casoware_craftclock_not_found` | 404 | There is no such product |
| `woocommerce_rest_cannot_edit` | 403 | The user cannot edit this product |
| `casoware_craftclock_not_saved` | 503 | The database was too busy or reported an error. Send the same adjustment again, with the same `request_id`. |

The whole request fails, and nothing changes, with HTTP 400 when `adjustments` is missing, empty, too long or not a list of objects, or when WooCommerce is off or older than 11.3.1. It fails with 401 or 403 without [permission](#permission), and with 500 and the code `casoware_craftclock_storage` when the database refuses the plugin's table.

## Errors

A value that is not allowed gives the error code `casoware_craftclock_invalid` and leaves the item unchanged. These are not allowed:

- `casoware_craftclock` that is not an object, or a key in it that does not exist;
- an `availability` other than the four values;
- a `made_to_order_quantity` that is negative or a fraction;
- a number as `made_to_order_quantity` for an item that is not `buckets` and does not become so in the request;
- `buckets` for a variation of a product with [one shared number](#one-number-for-all-variations), unless it is `buckets` already;
- a `tell_waiting_customers` that is not `true` or `false`;
- a `made_to_order_quantity` on a variable product itself. Send its `stock_quantity` instead;
- `manage_stock` as `false` or `"parent"` on an item that is, or becomes, `buckets`;
- any change of `availability` or `made_to_order_quantity` with a WooCommerce older than 11.3.1. Reading still works: `availability` and the count are what is stored, `resolved_availability` and `state` follow the tag, because [only that is used](availability.md#with-an-older-woocommerce).

A single request answers with HTTP 400. A batch answers with HTTP 200 even when items fail, so check every item for an `error` object:

```json
{
  "update": [
    {
      "id": 124,
      "error": {
        "code": "casoware_craftclock_invalid",
        "message": "made_to_order_quantity must be a whole number, 0 or more.",
        "data": { "status": 400 }
      }
    }
  ]
}
```

## Permission

WooCommerce's usual rules apply. To write, you need a REST API key with **Read/Write** access that belongs to a user who can edit products, for example a shop manager. A read-only key or no key gets 401 on a write, a customer's key gets 403. Adjustments need the same permission, for each item.

## Webhooks

The WooCommerce **Product updated** webhook fires for REST writes, adjustments, admin edits and stock that orders take or return, and its payload has `casoware_craftclock`. For a variation, the payload `id` is the variation and `parent_id` the product.

- Your own writes and adjustments fire it too. A repeated adjustment does not. Compare values before you write back, or two systems will keep answering each other.
- Deliveries are queued and can arrive late or out of order. Treat the payload as the current state, not as one change.

## Order lines

Lines of items that have their own availability carry these in `line_items[].meta_data`:

| Key | Meaning |
|---|---|
| `_cwcc_ready_quantity` | Units promised from the shelf |
| `_cwcc_made_to_order_quantity` | Units promised as made to order. For a `buckets` item they came from the made-to-order count, even if there were units on the shelf. If you ship them from the shelf, [adjust](#adjust) `stock_quantity` down and `made_to_order_quantity` up by that number. With a `pool`, adjust `stock_quantity` of the variation down and of the product up. |
| `Availability`, `Production Lead Time` | The text the shopper was shown, for example `1 In Stock, 5 Made to Order`. The line of an item also speaks for its [hidden parts](orders.md#items-with-hidden-parts), and the lines of these have none. |

- The first two are whole numbers, sent as strings such as `"5"`, that add up to the quantity of the line. They change only when someone edits that quantity. Refunds do not change them, so subtract refunds yourself.
- Lines without them are ordinary items. There, `Availability` equals the made-to-order label if the product, or a hidden part of it, is made to order.
- The order meta `_cwcc_has_made_to_order` is `yes` or `no`.
- An order created through the REST API gets these keys when WooCommerce takes its stock (status `processing`, `on-hold` or `completed`), not when it is created.
- `_cwcc_ready_taken`, `_cwcc_made_to_order_taken`, `_cwcc_made_to_order_from`, `_cwcc_product_id`, `_cwcc_units_due`, `_cwcc_own_availability` and `_cwcc_own_lead_time` are the plugin's own bookkeeping. Do not write any `_cwcc_` key on orders.
