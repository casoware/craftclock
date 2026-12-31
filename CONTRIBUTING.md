# Contributing to Casoware CraftClock

Bug reports and pull requests are welcome. For a larger change, open an issue first so the approach can be agreed before you write it.

## Setup

There is no build step, no Composer and no npm. Clone the repository into `wp-content/plugins/casoware-craftclock` of a WordPress 7.0+ site with WooCommerce 11.3.1+ and activate the plugin.

| Path | Holds |
|---|---|
| `casoware-craftclock.php` | Header, constants, class loader, bootstrap, HPOS and Blocks compatibility declarations |
| `includes/class-plugin.php` | Cart, checkout, order, email and admin output; order snapshots; Store API data |
| `includes/class-settings.php` | Defaults, sanitizing, admin menu, settings screen, placeholder and placement resolution |
| `includes/class-blocks-integration.php` | Script and style registration for the Cart and Checkout blocks |
| `includes/class-stock.php` | Availability modes, the two counts, the allocation function, cart and hold limits, product page text |
| `includes/class-order-stock.php` | What an order promises; units taken and returned by orders |
| `includes/class-busy.php` | Exception for a stock change that is not possible right now |
| `includes/class-admin.php` | Product editor fields, bulk table, badges, per-line counts on the order screen |
| `includes/class-rest.php` | The `casoware_craftclock` REST field |
| `includes/class-adjustments.php` | The REST route for relative stock changes, and the table of their request IDs |
| `includes/class-waiting-customers.php` | Asks whether customers who wait for an item are told, before a save or in the list on the settings screen; the hooks for plugins that keep them |
| `includes/class-back-in-stock-notifier.php` | Connects Back In Stock Notifier with those hooks. All names of that plugin stay in this class. |
| `includes/class-product-page.php` | What a product and its variations are on their page, for the banner, the dropdown and the script; the status in the variation dropdown |
| `includes/class-availability-banner.php` | The shortcode `cwcc_availability_banner`, and hiding the stock text it repeats |
| `includes/class-sellable-simple.php`, `class-sellable-variation.php` | Product classes that let the classic cart sell from both counts |
| `includes/class-updater.php` | WordPress update data from this repository's latest GitHub release |
| `assets/js/blocks.js`, `assets/css/blocks.css` | The notice in the Cart and Checkout blocks |
| `assets/js/product.js` | Product page text that follows the chosen quantity |
| `assets/js/admin.js`, `assets/css/admin.css` | Product editor and admin badges |
| `assets/css/settings.css` | Settings screen, including which fields are hidden |
| `assets/js/waiting-customers.js` | The question before saving a product, refunding or cancelling an order. Loaded only when customers wait. |
| `docs/` | Documentation site (MkDocs Material); `docs/screenshots/` regenerates its images |
| `bin/build-zip.sh` | Builds the installable zip |
| `tests/` | Disposable test store in Docker and its test cases |

## Checks

CI runs these on every pull request. To run them yourself:

```bash
find . -name '*.php' -print0 | xargs -0 -n1 php -l    # on PHP 8.3 and the newest PHP
for f in assets/js/*.js; do node --check "$f" || exit 1; done
bin/build-zip.sh                                      # packages committed files; fails if the version strings differ
pip install -r docs/requirements.txt && mkdocs build --strict
tests/run.sh                                          # needs Docker; PHP_VERSION and WC_VERSION pick the versions
```

CI also runs the tests with WooCommerce 11.3.1, the minimum, and with 11.2.3, where the plugin must fall back to the product tag.

`tests/run.sh` starts a throwaway store with the working tree as the plugin, places orders through the classic checkout and the Store API, and removes the store. [tests/README.md](tests/README.md) shows how to keep the store up and add a case. The tests do not run a browser, so also look at storefront and checkout changes in one.

## Code rules

### PHP and JavaScript

- PHP 8.3 is the minimum: no syntax or functions from later versions. Declare parameter and return types, except for parameters that WooCommerce or other plugins may pass differently; check those at runtime.
- PHP lives in the `Casoware\CraftClock` namespace: `Some_Class` is `includes/class-some-class.php`, loaded on first use. WooCommerce and WordPress classes need a leading backslash. Classes are final with static methods, and hooks are registered in `init()`. Every file starts with the `ABSPATH` guard. WordPress coding style, tabs.
- The scripts ship as written, in ES5 syntax. `blocks.js` uses the `window.wp` / `window.wc` globals; a new global dependency also goes into `assets/js/blocks.asset.php`. `admin.js` and `waiting-customers.js` need jQuery, `product.js` needs nothing.
- Global names start with `cwcc_` (functions, hooks, options, transients, shortcode), `cwcc-` (script and style handles, CSS classes, element ids), `CWCC_` (constants) or `_cwcc_` (private meta).

### WooCommerce

- Read and write orders only through WooCommerce objects (`get_meta`, `update_meta_data`, `save`), never `get_post_meta` or SQL. That is what keeps High-Performance Order Storage working.
- Raw SQL is for the two product counts, so that they are read past every cache and changed atomically. The only other queries read WooCommerce's stock hold table and the units that are due for order lines, take database locks, and use the plugin's own table `cwcc_adjustments`. An adjustment changes the counts and marks its request ID as used in one statement, and an order changes the counts and what its line has taken in one statement; keep it that way.
- Change counts only inside `Stock::locked()`. It throws `Busy` when it does not get the lock, and then nothing may change. An order that could not take or return units gets a note, each line stores what is due in `_cwcc_units_due`, and the scheduled action `cwcc_finish_order_stock` does it. That action does only what the lines say, never what the order status suggests, and what is due ends in the statement that changes the counts. Every change of a line's units goes through `Order_Stock::settle()` or `take()`, which include what is due. WooCommerce changes ordinary lines without a lock, so `Order_Stock::run_woocommerce()` lets it do that under the lock of the order.
- Cover both paths for any storefront or checkout change: blocks (Store API hooks) and classic (template hooks).
- Blocks get their data from the Store API `casoware-craftclock` extension. A new field needs both `get_store_api_cart_data()` and `get_store_api_cart_schema()`, and the script must tolerate its absence.
- Refer to `Blocks_Integration` only inside the Blocks registration hooks. It implements a WooCommerce interface that does not exist when WooCommerce is off.

### Settings, escaping and text

- All settings live in one option, registered with the Settings API. A new setting needs a default in `defaults()`, a line in `sanitize_all()`, its key in the tab that shows it (`TABS`) and a field on that tab. Saving a tab changes only the settings listed for it. `get_all()` merges saved values over defaults, so older saved data must keep working.
- Sanitize on save, escape on output (`esc_html`, `esc_attr`, `esc_url`, `wp_kses_post`). Colors go through `sanitize_hex_color`, numbers through `sanitize_number` with a range. Settings text is plain text, never HTML.
- The settings screen and saving both use `Settings::CAPABILITY` (`manage_woocommerce`). Saving goes through `options.php`, which would require `manage_options` without the `option_page_capability_cwcc_settings` filter.
- User-facing strings are translatable with the `casoware-craftclock` text domain, which equals the slug.

### Behavior to preserve

- Orders are snapshots. Order pages, emails and the admin summary read the lead time from the order, never from current settings.
- Variations use their parent product's tags. A variation set to Follow product uses the product's availability.
- The plugin never changes prices, taxes, shipping or totals. It changes stock only for items set to In stock first, then made to order.
- Never sell more than both counts together hold. Items set to In stock first, then made to order always track their stock and never allow backorders. While nothing can be counted, they are not for sale.
- A variable product set to In stock first, then made to order has a pool: its own `_stock` counts units that can be made for all its variations, and is never copied or added to them. The ready units of a variation are its own `_stock`, only while it manages its stock itself. `Stock::allocate()` gives pool units to lines without ready units first. The order line keeps the product whose pool its units came from, and they return there, also after the setting or the variation is gone.
- Turning that on or off changes no number and no Manage stock of any item, except that the product starts to manage its stock. It asks and tells nobody who waits.
- With a pool, WooCommerce does not set the stock status of the variations. `Stock::update_variations()` does, after each change of the pool. The product is in stock while any variation can be bought, so its status says nothing about the pool.
- A change of a pool locks the product, and the variations of the lines too. The hold query locks the row of the pool before anything else, otherwise two checkouts for different variations block each other.
- Everything about the availability of an item depends on `Stock::is_supported()`. With an older WooCommerce only the product tag counts.
- A made-to-order unit is never shown as ready to ship.
- The banner, the stock text and the variation dropdown get their answer from the same functions in `Stock`. A stock text is hidden only while a banner on the page says the same. When in doubt, show both. “Out of stock” and backorder texts are never hidden.
- An order keeps its promise: the counts promised per line change only when someone edits the line's quantity.
- The text on a line is a promise too, unless it speaks for hidden parts. A line without counts, from before its item had them, promised all its units as its text says.
- Only a checkout that is placing an order writes a new promise. WooCommerce also updates the unpaid order of a visitor when a page with the Checkout block is only opened, see `Plugin::is_checkout_attempt()`.
- A hold says who may have units, not that they still exist. Every payment of an existing order by a shopper goes through `Order_Stock::confirm_payment()`, which checks the counts again. A payment that was already received is never refused.
- The page counts the units of the shopper's own unpaid order as theirs. When they place another order instead, `Order_Stock::release_older_order()` ends the hold of the first, so that the checkout agrees with the page.
- Units return to the count they came from. Only a restocked refund can move made-to-order units to stock, if the setting says so.
- Cart, checkout and orders allocate with one pure function, `Stock::allocate()`.
- Another plugin can hide the rows of parts and say which rows a visible row stands for. All use of that goes through `Plugin::get_shown_rows()` and is for texts only: cart and checkout rows, the paragraph about ordering separately, the details that order pages and emails print, and the names in checkout messages. That includes emails to the store: a part that such an email lists has no availability of its own there, and the admin order screen shows the units of each line that has a stored split. Allocation, holds and stored promises count every line, and the REST API, webhooks and the admin order screen show every line as it is stored.
- The text on a visible line speaks for its hidden parts, and these have none. `Plugin::store_order_texts()` alone stores it so, from what each line was promised itself, once a new order is confirmed and after each change of a line. The own promise is in `_cwcc_own_availability` and `_cwcc_own_lead_time` when the text is not it. Code that asks what a line was promised uses `Plugin::has_line_text()`, `get_line_lead_time()` and `is_line_made_to_order()`, never the text. Orders from before that have the own text on every line, and stay right.
- With the setting on Ask me, nobody who waits for an item is told without an answer, whatever changed the stock: a save, an order, an API client or a job. An answer counts for one request. What cannot ask before saving holds the message back and puts the item on the list, in that moment and not at the end of the request. An entry decides nothing: it is a question for everybody who may edit products, and of two answers only one removes it.
- Variations that share a pool come back together. `Waiting_Customers` keeps the question on each variation, marked with `pool`, and shows and answers them as one row for the product. It counts people who wait for any variation once.
- The question on the order screen never blocks, repeats or changes a refund or a cancellation. If it fails, they go on without an answer. WooCommerce sends its own request.
- An update check that fails returns quietly and is cached; it must never affect the storefront.

## Names that must not change

Existing sites store or depend on these:

| What | Name |
|---|---|
| Plugin folder and slug | `casoware-craftclock` |
| Option | `cwcc_settings`, including its keys; `cwcc_supported`; `cwcc_repair` while items are repaired |
| Product and variation meta | `_cwcc_availability` (values `ready`, `made_to_order`, `buckets`, and `shared` for a variable product with a pool, which is `buckets` everywhere else), `_cwcc_made_to_order_quantity`, `_cwcc_counted_variations` (on a product with a pool: IDs of the variations that had a count of their own when it got the pool) |
| Order meta | `_cwcc_has_made_to_order`, `_cwcc_made_to_order_label` |
| Order item meta | `Availability`, `Production Lead Time`, `_cwcc_own_availability`, `_cwcc_own_lead_time`, `_cwcc_ready_quantity`, `_cwcc_made_to_order_quantity`, `_cwcc_ready_taken`, `_cwcc_made_to_order_taken`, `_cwcc_made_to_order_from` (the product whose pool the made-to-order units came from), `_cwcc_product_id`, `_cwcc_units_due` (line ID, units the line is for and units to return for refunds, with colons between them; it counts only for the line with that ID) |
| Admin pages | `casoware`, the menu that all Casoware plugins share: each one adds it only if it is not there yet, and removes it for a user who can open none of its entries. `casoware-craftclock`, the settings screen |
| Meta for an open question | `_cwcc_waiting_question` (one row, with `since` and maybe `order`, `api` or `pool`) |
| Option with what does not work with Back In Stock Notifier | `cwcc_notifier_problem` |
| Hooks for other plugins | `cwcc_waiting_customers`, `cwcc_may_tell_waiting_customers`, `cwcc_tell_waiting_customers`, including their arguments |
| REST field | `casoware_craftclock`, including its fields |
| REST route | `wc-casoware-craftclock/v1/adjustments`, including its fields. WooCommerce accepts API keys only for namespaces that start with `wc-`. |
| Database table | `cwcc_adjustments` |
| REST error codes | `casoware_craftclock_invalid`, `casoware_craftclock_not_enough`, `casoware_craftclock_request_id_used`, `casoware_craftclock_not_found`, `casoware_craftclock_not_saved`, `casoware_craftclock_storage` |
| Error code when an order line cannot be deleted right now | `casoware_craftclock_busy` |
| Store API error code | `casoware_craftclock_availability_changed` |
| Scheduled action | `cwcc_finish_order_stock`, including its arguments |
| Store API namespace | `casoware-craftclock` |
| Shortcodes | `cwcc_lead_time`, `cwcc_availability_banner` |
| Release asset | `casoware-craftclock.zip` |
| `Update URI` header | Must equal `UPDATE_URI` in the updater |

## WordPress.org rules

- The plugin is not in the WordPress.org directory; it updates from GitHub releases. Names, `readme.txt`, escaping and translation follow the directory's rules, so keep new code within them.
- The directory does not accept plugins that update from another server. The GitHub updater is therefore one class, `includes/class-updater.php`, started by the one line marked `GITHUB UPDATER` in `casoware-craftclock.php`. A directory build leaves out that line, that file, the `Update URI` header, and the update and external-service text in `readme.txt`. Nothing else may refer to `Updater`.
- "WooCommerce" appears only as a description ("for WooCommerce") or an API name, never in the plugin's own names.

## Documentation and screenshots

`docs/assets/casoware/` and `docs/overrides/` give the site the shared Casoware look. They are the same in every Casoware plugin repository: change them only in all of them together. Values of this plugin belong in `mkdocs.yml`.

Update `docs/` together with any visible change. To regenerate the images, commit the plugin change and run:

```bash
docs/screenshots/run.sh
```

It needs Docker, about 3 GB of images and 2 GB of memory. It starts a throwaway demo store, installs the plugin, rewrites the PNG files in `docs/images/` and removes the store. `CRAFTCLOCK_DEMO_NAME` (container and network name, `craftclock-demo`) and `CRAFTCLOCK_DEMO_SUBNET` (`198.51.100.0/24`) avoid clashes on a shared host. Look at the new images before committing them. The store data is in `docs/screenshots/setup.sh`, the shots in `docs/screenshots/capture.mjs`. Use only invented names, `example.com` addresses and `555-01xx` phone numbers.

## Commits and releases

Commit subjects follow [Conventional Commits](https://www.conventionalcommits.org/) (`feat:`, `fix:`, `docs:`, `chore:`, `ci:`), because [release-please](https://github.com/googleapis/release-please) derives the next version and the changelog from them.

release-please keeps a release pull request open on `main`. Merging it creates the tag and the GitHub release; the workflow then runs the checks on the tag, builds `casoware-craftclock.zip` and attaches it. Installed copies of the plugin find the new version there.

Do not edit version numbers or `CHANGELOG.md` by hand. release-please writes the version into the lines marked `x-release-please-version` or enclosed by `x-release-please-start-version` / `x-release-please-end`. Keep the markers on their own lines in the plugin header and `readme.txt`: text after a header value becomes part of it. In `readme.txt` they end with a colon, because the WordPress.org parser stops reading headers at the first line without one.
