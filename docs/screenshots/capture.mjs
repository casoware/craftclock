// Take the screenshots used in the docs. Runs inside the "capture" container.
import { writeFileSync } from 'node:fs';
import { chromium } from 'playwright';
import sharp from 'sharp';

const base = 'http://demo.example.com';
const browser = await chromium.launch();
const context = (options = {}) =>
	browser.newContext({ viewport: { width: 1280, height: 900 }, colorScheme: 'light', ...options });

const save = async (name, buffer) => {
	await sharp(buffer).png({ palette: true, quality: 90, effort: 10 }).toFile(`/images/${name}.png`);
	console.log(name);
};

// One image covering all given locators, plus padding.
const shoot = async (page, name, locators, pad = 16) => {
	await page.evaluate(() => window.scrollTo(0, 0));
	await page.waitForTimeout(400);
	const boxes = [];
	for (const locator of locators) boxes.push(await locator.boundingBox());
	const x = Math.max(0, Math.min(...boxes.map((b) => b.x)) - pad);
	const y = Math.max(0, Math.min(...boxes.map((b) => b.y)) - pad);
	const right = Math.min(page.viewportSize().width, Math.max(...boxes.map((b) => b.x + b.width)) + pad);
	const bottom = Math.max(...boxes.map((b) => b.y + b.height)) + pad;
	await save(name, await page.screenshot({ fullPage: true, clip: { x, y, width: right - x, height: bottom - y } }));
};

// Settings screen.
const admin = await (await context()).newPage();
await admin.goto(`${base}/wp-login.php`);
await admin.fill('#user_login', 'demo');
await admin.fill('#user_pass', 'demo');
await admin.click('#wp-submit');
await admin.waitForURL('**/wp-admin/**');

const field = (path) => admin.locator(`[name="cwcc_settings${path}"]`);
const plain = () =>
	admin.addStyleTag({ content: '#wpadminbar,.notice,#wpfooter,.woocommerce-layout__header{display:none!important}' });
const openTab = async (tab) => {
	await admin.goto(`${base}/wp-admin/admin.php?page=casoware-craftclock&tab=${tab}`);
	await plain();
};
const saveTab = async () => {
	await admin.click('#submit');
	await admin.waitForURL('**settings-updated=true**');
	await plain();
};
const form = admin.locator('.cwcc-settings form');
const tabs = admin.locator('.cwcc-settings .nav-tab-wrapper');

await openTab('general');
await field('[lead_time]').fill('2-3 Weeks');
await saveTab();
await openTab('general');

// The menu entry and the top of the screen side by side, with the rest of the admin menu hidden.
const others = await admin.addStyleTag({
	content: '#adminmenu > li:not(.wp-has-current-submenu),#adminmenuback{display:none!important}',
});
await shoot(admin, 'settings-menu', [admin.locator('#adminmenu li.wp-has-current-submenu'), admin.locator('.wrap h1'), tabs.locator('a').last()], 8);
await others.evaluate((tag) => tag.remove());

for (const tab of ['general', 'availability', 'product', 'notice', 'placements']) {
	await openTab(tab);
	await shoot(admin, `settings-${tab}`, [tabs.locator('a').first(), form.locator('table').last(), form.locator('table').first()]);
}

// Product tag.
await admin.goto(`${base}/wp-admin/edit.php?post_type=product&s=Oak`);
await admin.locator('#the-list tr a.row-title').first().click();
await admin.waitForSelector('#tagsdiv-product_tag');
await plain();
await shoot(admin, 'product-tag', [admin.locator('#tagsdiv-product_tag')], 8);

// Shopper: cart, checkout, confirmation.
const shop = await (await context()).newPage();
for (const slug of ['oak-side-table', 'ceramic-mug']) {
	await shop.goto(`${base}/product/${slug}/`);
	await shop.click('button.single_add_to_cart_button');
	await shop.waitForLoadState('networkidle');
}
await shop.goto(`${base}/cart/`);
await shop.waitForSelector('.cwcc-order-notice');
await shop.getByText('Availability: In Stock').first().waitFor();
await shop.waitForLoadState('networkidle');
await shop.waitForTimeout(1000);
await shoot(shop, 'cart', [shop.locator('.wp-block-woocommerce-cart')]);

const openCheckout = async () => {
	await shop.goto(`${base}/checkout/`);
	await shop.waitForSelector('.cwcc-order-notice');
	await shop.waitForLoadState('networkidle');
};
const fillAddress = async (page, email, name) => {
	await page.fill('#email', email);
	await page.fill('#shipping-first_name', name);
	await page.fill('#shipping-last_name', 'Example');
	await page.fill('#shipping-address_1', '200 Sample Avenue');
	await page.fill('#shipping-city', 'Springfield');
	await page.selectOption('#shipping-state', 'IL');
	await page.fill('#shipping-postcode', '62701');
	await page.fill('#shipping-phone', '217-555-0100');
	await page.locator('#shipping-phone').blur();
	await page.waitForTimeout(2500);
	await page.waitForLoadState('networkidle');
};
await openCheckout();
await fillAddress(shop, 'alex@example.com', 'Alex');
await shoot(shop, 'checkout', [shop.locator('.wp-block-woocommerce-checkout')]);

// A placement override: change Checkout only, look, then put it back.
const area = '[areas][checkout]';
const checkout = admin.locator('section[aria-labelledby="cwcc-checkout"]');
await openTab('placements');
await admin.check(`[name="cwcc_settings${area}[mode]"][value="custom"]`);
await field(`${area}[title]`).fill('Built for you in {lead_time}');
await field(`${area}[text]`).fill('We email you when production starts and again when your order ships.');
await admin.check(`[name="cwcc_settings${area}[style_mode]"][value="custom"]`);
await field(`${area}[style][background_color]`).fill('#fff4e0');
await field(`${area}[style][accent_color]`).fill('#e08a00');
await field(`${area}[style][border_radius]`).fill('6');
await field(`${area}[style][border_radius]`).blur();
await shoot(admin, 'settings-placement', [checkout.locator('h2'), checkout.locator('table')]);
await saveTab();
await openCheckout();
await shoot(shop, 'checkout-override', [shop.locator('.cwcc-order-notice').first()], 24);
await admin.check(`[name="cwcc_settings${area}[mode]"][value="global"]`);
await admin.check(`[name="cwcc_settings${area}[style_mode]"][value="global"]`);
await saveTab();

await openCheckout();
await shop.click('.wc-block-components-checkout-place-order-button');
await shop.waitForURL('**/order-received/**');
await shop.waitForLoadState('networkidle');
await shoot(shop, 'order-confirmation', [shop.locator('main')]);
const orderId = new URL(shop.url()).pathname.match(/order-received\/(\d+)/)[1];

// Admin order screen.
await admin.goto(`${base}/wp-admin/admin.php?page=wc-orders&action=edit&id=${orderId}`);
await plain();
await shoot(admin, 'admin-order', [admin.locator('#woocommerce-order-data'), admin.locator('#woocommerce-order-items')], 8);

// Customer email, as saved by the mail catcher that setup.sh installs.
const mail = await (await context({ viewport: { width: 760, height: 900 } })).newPage();
await mail.goto(`${base}/wp-content/uploads/demo-mail/alex@example.com.html`);
await save('email', await mail.screenshot({ fullPage: true }));

// Availability per product: the list, the editor, then what shoppers see.
// A tall window, so that nothing the admin keeps at the bottom of the window crosses these pictures.
await admin.setViewportSize({ width: 1280, height: 2600 });
await admin.goto(`${base}/wp-admin/edit.php?post_type=product&orderby=title&order=asc`);
await plain();
await admin.addStyleTag({
	content: '.column-thumb,.column-sku,.column-product_cat,.column-product_tag,.column-taxonomy-product_brand,.column-featured,.column-date{display:none!important}',
});
await shoot(admin, 'products-list', [admin.locator('table.wp-list-table')], 1);

const edit = async (title, tab) => {
	await admin.goto(`${base}/wp-admin/edit.php?post_type=product&s=${encodeURIComponent(title)}`);
	await admin.locator('#the-list tr a.row-title').first().click();
	await admin.waitForSelector('#woocommerce-product-data');
	await admin.waitForLoadState('networkidle');
	await plain();
	await admin.locator(`#woocommerce-product-data .${tab} a`).click();
	await admin.waitForTimeout(500);
};
const productData = admin.locator('#woocommerce-product-data');

await edit('Walnut Serving Board', 'inventory_options');
await shoot(admin, 'product-inventory', [productData], 8);

await edit('Brass Wall Hook', 'inventory_options');
await shoot(admin, 'product-made-to-order', [productData], 8);

await edit('Leather Belt', 'inventory_options');
await shoot(admin, 'product-shared-quantity', [productData], 8);

await edit('Wall Shelf', 'variations_options');
const variation = admin.locator('.woocommerce_variation').filter({ has: admin.locator('select option[selected][value="60 cm"]') });
await variation.locator('h3').click({ position: { x: 5, y: 5 } });
await variation.locator('.cwcc-variation-mode').waitFor();
// WooCommerce's box can be scrolled from code, and the click did: the rows above would be under its title.
await variation.evaluate((element) => {
	for (let parent = element; parent; parent = parent.parentElement) parent.scrollTop = 0;
});
await admin.mouse.move(0, 0);
await shoot(
	admin,
	'variation-fields',
	[admin.locator('.woocommerce_variation h3').first(), variation.locator('.cwcc-summary-line')],
	4
);

// Wide enough for all columns of the table.
await admin.setViewportSize({ width: 1600, height: 2600 });

writeFileSync('/site/wp-content/uploads/demo-waiting', '');
await edit('Wall Shelf', 'cwcc_bulk_tab');
await admin.locator('.cwcc-row').first().waitFor();
await admin.waitForLoadState('networkidle');
await admin.mouse.move(0, 0);
await shoot(admin, 'bulk-availability', [productData], 8);

await edit('Leather Belt', 'cwcc_bulk_tab');
await admin.locator('.cwcc-row').first().waitFor();
await admin.waitForLoadState('networkidle');
await admin.mouse.move(0, 0);
await shoot(admin, 'bulk-availability-shared', [productData], 8);
await edit('Wall Shelf', 'cwcc_bulk_tab');
await admin.locator('.cwcc-row').first().waitFor();
await admin.waitForLoadState('networkidle');

// More units for 80 cm and 100 cm, which customers wait for. The question is cancelled, so nothing is saved.
await admin.setViewportSize({ width: 1280, height: 900 });
await admin.locator('.cwcc-row').nth(2).locator('[data-field="stock"]').fill('6');
await admin.locator('.cwcc-row').nth(3).locator('[data-field="stock"]').fill('12');
await admin.click('#publish');
const question = admin.locator('.cwcc-dialog');
await question.waitFor();
await admin.mouse.move(0, 0);
await shoot(admin, 'waiting-customers', [question], 24);
await question.getByRole('button', { name: 'Cancel' }).click();
admin.once('dialog', (leave) => leave.accept());
await admin.setViewportSize({ width: 1280, height: 2600 });

// Product page, before and after the quantity passes what is in stock.
const buyer = await (await context()).newPage();
await buyer.goto(`${base}/product/wall-shelf/`);
await buyer.waitForLoadState('networkidle');
const summary = buyer.locator('.wp-block-column').filter({ has: buyer.locator('form.cart, form.wc-block-add-to-cart-with-options') }).last();
await summary.getByText('In Stock', { exact: true }).waitFor();
const details = [summary.locator('h1'), summary.getByText('Category:')];
await shoot(buyer, 'product-in-stock', details);
await buyer.fill('input[name="quantity"]', '3');
await buyer.locator('input[name="quantity"]').blur();
await summary.getByText('Only 2 available to ship immediately').waitFor();
await buyer.mouse.move(0, 0);
await shoot(buyer, 'product-more-than-stock', details);

// The availability banner, before anything is chosen and for a width that is made to order.
const setExcerpt = (excerpt) =>
	admin.evaluate(async (text) => {
		const send = (path, options = {}) =>
			fetch(`/wp-json/wc/v3/products${path}`, {
				...options,
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': window.wpApiSettings.nonce },
			}).then((response) => response.json());
		const [shelf] = await send('?slug=wall-shelf');
		await send(`/${shelf.id}`, { method: 'PUT', body: JSON.stringify({ short_description: text }) });
	}, excerpt);
await setExcerpt('[cwcc_availability_banner]');
await buyer.goto(`${base}/product/wall-shelf/`);
await buyer.waitForLoadState('networkidle');
await buyer.click('.reset_variations');
await summary.getByText('Some options ship immediately').waitFor();
await buyer.mouse.move(0, 0);
await buyer.waitForTimeout(500);
await shoot(buyer, 'product-banner', details);
await buyer.selectOption('select#width', '80 cm');
await summary.getByText('Current Production Lead Time').waitFor();
await buyer.waitForTimeout(1000);
await shoot(buyer, 'product-banner-made-to-order', details);
await setExcerpt('');

// A made-to-order table switches the shelf, which is in stock, to made to order.
const addToCart = async (page, slug, quantity = 1) => {
	await page.goto(`${base}/product/${slug}/`);
	await page.waitForLoadState('networkidle');
	if (quantity > 1) await page.fill('input[name="quantity"]', String(quantity));
	await page.click('button.single_add_to_cart_button');
	await page.waitForLoadState('networkidle');
};
const mixed = await (await context()).newPage();
await addToCart(mixed, 'oak-side-table');
await addToCart(mixed, 'wall-shelf');
await mixed.goto(`${base}/cart/`);
await mixed.getByText('Made to order because this order contains').first().waitFor();
await mixed.waitForSelector('.cwcc-order-notice');
await mixed.waitForLoadState('networkidle');
await mixed.waitForTimeout(1000);
await shoot(mixed, 'cart-switched', [mixed.locator('.wp-block-woocommerce-cart')]);

// Last, because it takes stock: more shelves than are in stock, and what the order screen says about them.
const big = await (await context()).newPage();
await addToCart(big, 'wall-shelf', 6);
await big.goto(`${base}/checkout/`);
await big.waitForSelector('.cwcc-order-notice');
await big.waitForLoadState('networkidle');
await fillAddress(big, 'sam@example.com', 'Sam');
await big.click('.wc-block-components-checkout-place-order-button');
await big.waitForURL('**/order-received/**');
const splitId = new URL(big.url()).pathname.match(/order-received\/(\d+)/)[1];
await admin.goto(`${base}/wp-admin/admin.php?page=wc-orders&action=edit&id=${splitId}`);
await admin.waitForLoadState('networkidle');
await plain();
// Leave out the boxes this is not about, and the line with the customer's IP address.
await admin.addStyleTag({
	content:
		'.woocommerce-order-data__meta,#woocommerce-order-actions,#woocommerce-order-source-data,#woocommerce-customer-history,#order_custom,#postcustom,#woocommerce-order-downloads,#woocommerce-order-notes .add_note{display:none!important}',
});
await shoot(
	admin,
	'admin-order-split',
	['#woocommerce-order-data', '#woocommerce-order-items', '#woocommerce-order-notes'].map((id) => admin.locator(id)),
	8
);

// The list of restock emails that are held back. Units that another program adds put both widths on it.
await edit('Wall Shelf', 'inventory_options');
await admin.evaluate(async () => {
	const send = (path, options = {}) =>
		fetch(`/wp-json/wc/v3/products${path}`, {
			...options,
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': window.wpApiSettings.nonce },
		}).then((response) => response.json());
	const [shelf] = await send('?slug=wall-shelf');
	for (const variation of await send(`/${shelf.id}/variations`)) {
		const units = { 'SHELF-80cm': 6, 'SHELF-100cm': 12 }[variation.sku];
		if (units) await send(`/${shelf.id}/variations/${variation.id}`, { method: 'PUT', body: JSON.stringify({ stock_quantity: units }) });
	}
});
await openTab('restock');
await shoot(admin, 'settings-restock', [tabs.locator('a').first(), tabs.locator('a').last(), admin.locator('.cwcc-waiting'), admin.locator('.cwcc-settings form').last()]);

await browser.close();
