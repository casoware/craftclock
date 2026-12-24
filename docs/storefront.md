# What shoppers see

The examples use an Oak Side Table with the `made-to-order` tag, a Ceramic Mug without it, and a lead time of `2-3 Weeks`. All other settings are at their defaults. Items with their own [availability](availability.md) also get a text on the product page and can add notes to cart lines.

## Cart

![Block cart: Made to Order 2-3 Weeks under the table, Availability In Stock under the mug, notice in the totals column](images/cart.png)

Each item gets its availability line. The notice sits in the totals column, above the checkout button. A cart with no made-to-order item shows no notice.

## Cart with items in stock first

A Patch Cable set to [In stock first, then made to order](availability.md) is made to order when the order has to be made anyway. Its line says why, and the notice says how to get it sooner.

![Cart with a made-to-order table and a switched Patch Cable, with a note under the cable and an extra paragraph in the notice](images/cart-switched.png)

The same lines, note and paragraph appear in checkout. The paragraph is not repeated on order pages or in emails. See [what shoppers see](availability.md#what-shoppers-see) for the product page and the other cases.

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
