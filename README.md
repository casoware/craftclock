# Casoware CraftClock

Made-to-order lead times for WooCommerce. Tag a product `made-to-order`, set a lead time, and shoppers see it in the cart, checkout, order confirmation and order emails. Every order keeps the lead time it was placed with.

A product or variation can also be set to in stock only, made to order only, or in stock first and then made to order, with a count of units on the shelf and a count that can still be made.

![Block cart with a made-to-order item, an in-stock item and the made-to-order notice](docs/images/cart.png)

**[Documentation](https://casoware.github.io/craftclock/)**: [install and update](https://casoware.github.io/craftclock/install/), [availability per product](https://casoware.github.io/craftclock/availability/), [every setting](https://casoware.github.io/craftclock/settings/), [what shoppers see](https://casoware.github.io/craftclock/storefront/), [stored order data](https://casoware.github.io/craftclock/orders/), [REST API](https://casoware.github.io/craftclock/rest-api/).

## Install

Download `casoware-craftclock.zip` from the [latest release](https://github.com/casoware/craftclock/releases/latest) and upload it under **Plugins → Add Plugin → Upload Plugin**. Settings are under **WooCommerce → Casoware CraftClock**. Later versions arrive as normal WordPress plugin updates.

Requires WordPress 7.0, WooCommerce 11.3.1 and PHP 8.3 or newer. Works with the Cart and Checkout blocks, the classic shortcodes and High-Performance Order Storage.

## Development

There is no build step. [CONTRIBUTING.md](CONTRIBUTING.md) has the setup, checks, code rules and release process.

## License

[MIT](LICENSE)
