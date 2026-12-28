# Restock emails

[Back In Stock Notifier for WooCommerce](https://wordpress.org/plugins/back-in-stock-notifier-for-woocommerce/) keeps a list of customers who want to hear when a sold-out item is back, and mails them as soon as it is. While that plugin is active, CraftClock asks you before every such email. There is nothing to install or connect.

An email cannot be taken back, and an item can come back without you thinking of the people who wait: with a refund, a cancelled order, a corrected number, or units that can only be made to order.

Tested with Back In Stock Notifier 7.5.10 and 7.6.1. The **Restock emails** tab shows the version you have. A newer one keeps working if it still has the hooks that CraftClock uses. If it does not, a red notice in the admin says so.

## When you are asked

Four places ask before they save, if customers wait for an item and it can be bought afterwards:

- the product editor, with its variation panels and the **Bulk availability** tab: when the save makes an item available, raises one of its two numbers, or changes it from **On backorder** to **In stock**;
- a refund with **Restock refunded items**, when the item is sold out now;
- an order that you set to **Cancelled** on its own screen, when the item is sold out now.

![Question before saving: two variations with the number of customers who wait for each, and the buttons Save and tell them, Save, don't tell them, and Cancel](images/waiting-customers.png)

- **Save and tell them** tells the customers of all items in the question.
- **Save, don't tell them** counts for this save only. The customers keep waiting, and the next units ask again.
- **Cancel** saves nothing. For orders the button is **Go back**: the order stays as it is, and nothing is refunded.

Variations that sell [one number of units that can be made](availability.md#one-number-for-all-variations) come back together when that number does. You are asked once, about the product, with the number of customers who wait for all these variations. A yes tells each of them once. The same is true for the list below. When only the units on the shelf of one variation arrive, you are asked about that variation.

The question never holds up a refund. If it cannot be shown, the refund goes on and the item waits on the list.

If somebody bought the item while you had the product open, WooCommerce may refuse your new quantity. Nobody is told then, even after **Save and tell them**. A message above the product says so. Check the quantity and save again.

## The list

Everything else cannot ask first: quick and bulk edits, imports, a phone app, orders cancelled from the list of orders or by WooCommerce itself, and other systems that use the [REST API](rest-api.md#waiting-customers). Their emails are held back, and the item goes on the list under **Casoware → CraftClock → Restock emails**. A number next to **CraftClock** in the menu shows how many items wait for an answer.

![Restock emails tab: two variations with the number of customers waiting, what each offers now, since when, and the buttons Tell them now and Not yet](images/settings-restock.png)

- **Tell them now** checks again that the item can be bought, and tells the customers once, however often you click.
- **Not yet** takes the item off the list. The customers keep waiting, and the next units ask again.

There is one list for the store. Everybody who may edit products and open the CraftClock settings sees it, and one answer is enough. **Since** also shows the order or **API** if that is what brought the units back. An item leaves the list when it is sold out again or nobody waits any more.

## The setting

| Setting | Default | What it does |
|---|---|---|
| Before customers are told that an item is back | Ask me | **Ask me**: as described above. **Send as the notifier does**: no questions, no list, and Back In Stock Notifier mails by itself whenever a sold-out item becomes available. |

If you change to **Send as the notifier does**, emails that are held back at that moment are not sent. Answer the list first.

## Settings of Back In Stock Notifier

**Queue Recovery needs two settings.** Set both before you tell anybody. If an item sells out again before the emails were sent, those customers are stuck in the queue otherwise: they are not told, and you are not asked about them again.

1. **Auto-retry Stuck Emails**: on.
2. **Status After All Retries Fail**: **Subscribed (retry on next restock)**. The default drops these customers for good.

| Other setting | With CraftClock |
|---|---|
| Minimum quantity | Counts only with **Send as the notifier does**, and only units in stock. With **Ask me** you are asked with every quantity. |
| Any variation | Customers who wait for any variation are counted with each one. Leave the extra check for a sold-out product off: with it, Back In Stock Notifier does not mail while another variation is in stock. |
| Keep subscribers | Leave it off. With it, customers get an email every time the item returns. |
| Fair Sending | A yes tells as many customers as there are units in stock. The others keep waiting, and the next units ask again. |
| Recurring stock check | Works. What it finds goes on the list. |

The email text says “back in stock” by default. Change it if you also sell items that can only be made to order, for example to “can be ordered again”.

## Limits

- Emails that you have approved are in the queue of Back In Stock Notifier and cannot be stopped any more. Its Queue Recovery retries them without a new question.
- Emails that somebody sends by hand from its list of subscribers go out as always.
- WooCommerce's own back in stock notifications are not held back. Keep them off (**WooCommerce → Settings → Advanced → Features**).
- A change written straight into the database sends no email and asks no question.
- While CraftClock is off, Back In Stock Notifier decides alone. When CraftClock is turned on again and that makes items available, they go on the list.
- If a refund, a cancelled order or another system adds units to an item that is still for sale, no email would go out, and you are not asked.
- While a question is open, anybody can buy the item. The customers who wait do not know of it yet, and with few units it can be gone before you answer.
- If an item was made available while its product was not public, it goes on the list when the product is published.
- Customers who wait for a product bundle are not counted with the items in it. If such an item returns and nobody waits for the item itself, they are told without a question as soon as the bundle can be bought again. If somebody waits for the item too, your answer for the item is also the answer for them.
- Customers who signed up for a variable product as a whole are counted and told only with **Any variation**.

## If you used the add-on

Earlier the plugin **Casoware Restock Notices** made this connection. CraftClock does its work now, also while it is still active, and a notice says that you can delete it. It kept no answers, so nothing is lost.

## Connect another plugin

For developers. CraftClock keeps no list of customers and sends nothing. Another plugin that does, or a small one between the two, needs these hooks. The question, the list and the setting then work the same.

| Hook | Use |
|---|---|
| Filter `cwcc_waiting_customers` `( int $count, int $product_id )` | Add the number of customers who wait for this product or variation. Without a function on this filter, all of this is off. |
| Filter `cwcc_may_tell_waiting_customers` `( bool $may, int $product_id )` | Ask it before you tell anybody because of a change of stock. It gives `true` after a yes, and `false` after a no and while the question is open: the item is on the list then. With **Send as the notifier does** it gives the value you passed, unless an API client sent an answer. |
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
