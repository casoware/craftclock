# Orders and stored data

## Admin order screen

![Admin order screen with the line Made to Order 2-3 Weeks in the order details](images/admin-order.png)

Orders with made-to-order items show one summary line in the order details. [Its text can be changed or switched off](settings.md#woocommerce-admin-order-screen).

The `Availability` and `Production Lead Time` item fields are hidden from the items table on this screen to keep it readable. They are still stored on the order.

## What is saved at checkout

| Where | Field | Value |
|---|---|---|
| Each order item | `Availability` | The made-to-order label or the in-stock value |
| Made-to-order items, when a lead time is set | `Production Lead Time` | The lead time as text |
| The order | `_cwcc_has_made_to_order` | `yes` or `no` |

These are copies. After the order is placed:

- changing the lead time, the labels or a product's tags does not change them;
- order pages, emails and the admin summary keep quoting the saved lead time;
- the wording, colors and on/off switches of the notices always come from the current settings, also for old orders.

## REST API and webhooks

The item fields are normal WooCommerce order item meta, so they are included in REST API order responses and order webhooks:

```json
"meta_data": [
  { "key": "Availability", "value": "Made to Order" },
  { "key": "Production Lead Time", "value": "2-3 Weeks" }
]
```

## Orders without saved data

Orders placed before the plugin was installed, and orders created in the admin or through the REST API, have none of these fields and show no notice.
