# Tests

A disposable store in Docker: MariaDB, WordPress, a pinned WooCommerce and the working tree mounted read-only as the plugin. No Composer, npm or PHPUnit.

```bash
tests/run.sh                        # start a store, run every case, remove the store
KEEP=1 tests/run.sh                 # the same, but leave the store up
tests/run.sh up                     # start a store and keep it, without running cases
tests/run.sh test stock             # re-run the cases whose name contains "stock" (all cases without a name)
tests/run.sh down                   # remove the store
```

The case `back-in-stock-notifier` needs the real plugin, which is not part of this repository. Unpack it and give its folder: `NOTIFIER=/path/to/back-in-stock-notifier-for-woocommerce tests/run.sh test back-in-stock-notifier`, on a store that is up. Without `NOTIFIER` the case is skipped, and a line says so. Run it before you say that a new version of that plugin works.

Environment: `PHP_VERSION` (`8.3`), `WC_VERSION` (`11.4.1`), `CRAFTCLOCK_TEST_NAME` (container, project and network name, `craftclock-test`) and `CRAFTCLOCK_TEST_SUBNET` (`198.51.100.0/24`). Give `test` and `down` the same name and subnet as the run that started the store.

## Adding a case

Add `cases/<name>.php`. It is plain PHP inside WordPress with WooCommerce loaded, so there is nothing to include or register:

```php
<?php
defined( 'ABSPATH' ) || exit;

$product = simple_product( array( 'tagged' => true, 'manage_stock' => true, 'stock_quantity' => 2 ) );
$shopper = new Shopper();
$shopper->add( $product );
$order = Shopper::order_from( $shopper->checkout() );

check( 'order is flagged', 'yes', $order->get_meta( '_cwcc_has_made_to_order' ) );
check( 'one is left', 1, reload_product( $product )->get_stock_quantity() );
```

`helpers.php` has the assertion and fixtures, `http.php` the shoppers: Store API and classic checkout, and `Shopper::checkout_together()` for simultaneous orders.

Cases named `bucket-*`, `admin-*` and `rest-*`, and `last-units`, need the WooCommerce version that availability per item needs. With an older one they are skipped, and `old-woocommerce*` cases run instead: `WC_VERSION=11.2.3 tests/run.sh`.

`tag-same-as-1.0.0` compares a store that only uses the tag with release 1.0.0, which `run.sh` takes from the Git history.

Each case starts with the baseline plugin settings (lead time `2-3 Weeks`) and no captured mail. The database is shared by all cases and kept between re-runs, so create the products a case changes. After an HTTP request, read objects with `reload_product()` or `reload_order()`.

Nothing runs in the background: WP-Cron and the runner of Action Scheduler are off. A case that needs a scheduled action runs it itself.

A run also fails when `debug.log` holds a PHP error from the plugin or the tests.
