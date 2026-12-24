# What shoppers see

The examples use an Oak Side Table with the `made-to-order` tag, a Ceramic Mug without it, and a lead time of `2-3 Weeks`. All other settings are at their defaults.

## Cart

![Block cart: Made to Order 2-3 Weeks under the table, Availability In Stock under the mug, notice in the totals column](images/cart.png)

Each item gets its availability line. The notice sits in the totals column, above the checkout button. A cart with no made-to-order item shows no notice.

## Checkout

![Block checkout with the availability lines and the notice in the order summary](images/checkout.png)

The same lines and notice appear in the order summary.

## Order confirmation

![Order received page with availability and lead time under each item and the notice below the order table](images/order-confirmation.png)

Each item lists the `Availability` saved with the order, and made-to-order items also list `Production Lead Time`. The notice follows the order table. The same content appears when a customer opens the order in **My account → Orders**.

## Order email

![Order email with availability and lead time under each item and the notice below the order table](images/email.png)

WooCommerce order emails carry the same item details and notice.

!!! note
    The item details on the confirmation and in emails are ordinary order item data. They appear for every item in the order, also when **In-stock line items** is off, because that setting covers only the cart and checkout.
