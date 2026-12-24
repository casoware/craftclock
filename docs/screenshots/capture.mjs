// Take the screenshots used in the docs. Runs inside the "capture" container.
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
	const right = Math.min(1280, Math.max(...boxes.map((b) => b.x + b.width)) + pad);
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

const settings = `${base}/wp-admin/admin.php?page=casoware-craftclock`;
const field = (path) => admin.locator(`[name="cwcc_settings${path}"]`);
const saveSettings = async () => {
	await admin.click('#submit');
	await admin.waitForURL('**settings-updated=true**');
	await admin.goto(settings);
};
await admin.goto(settings);
await admin.addStyleTag({ content: '#wpadminbar,.notice,#wpfooter{display:none!important}' });
await field('[lead_time]').fill('2-3 Weeks');
await saveSettings();
const plain = () =>
	admin.addStyleTag({ content: '#wpadminbar,.notice,#wpfooter,.woocommerce-layout__header{display:none!important}' });
await plain();

// The menu entry and the screen title side by side, with the rest of the admin menu hidden.
const others = await admin.addStyleTag({
	content: '#adminmenu > li:not(.toplevel_page_woocommerce),#adminmenuback{display:none!important}',
});
await shoot(admin, 'settings-menu', [admin.locator('li.toplevel_page_woocommerce'), admin.locator('.wrap h1')], 8);
await others.evaluate((tag) => tag.remove());

const heading = (text) => admin.locator('.wrap h2, .wrap h3').filter({ hasText: new RegExp(`^${text}$`) });
const after = (text, selector) => heading(text).locator(`xpath=following-sibling::${selector}`);
await shoot(admin, 'settings-status', [admin.locator('.wrap h1'), after('Setup status', 'p[1]')]);
await shoot(admin, 'settings-general', [heading('General'), after('General', 'table[1]')]);
await shoot(admin, 'settings-global-notice', [heading('Global notice'), after('Global notice', 'table[1]')]);
await shoot(admin, 'settings-global-formatting', [heading('Global formatting'), after('Global formatting', 'table[1]')]);
await shoot(admin, 'settings-admin-summary', [
	heading('WooCommerce admin order screen'),
	after('WooCommerce admin order screen', 'table[1]'),
]);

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
await openCheckout();
await shop.fill('#email', 'alex@example.com');
await shop.fill('#shipping-first_name', 'Alex');
await shop.fill('#shipping-last_name', 'Example');
await shop.fill('#shipping-address_1', '200 Sample Avenue');
await shop.fill('#shipping-city', 'Springfield');
await shop.selectOption('#shipping-state', 'IL');
await shop.fill('#shipping-postcode', '62701');
await shop.fill('#shipping-phone', '217-555-0100');
await shop.locator('#shipping-phone').blur();
await shop.waitForTimeout(2500);
await shop.waitForLoadState('networkidle');
await shoot(shop, 'checkout', [shop.locator('.wp-block-woocommerce-checkout')]);

// A placement override: change Checkout only, look, then put it back.
const area = '[areas][checkout]';
await admin.goto(settings);
await plain();
await admin.check(`[name="cwcc_settings${area}[mode]"][value="custom"]`);
await field(`${area}[title]`).fill('Built for you in {lead_time}');
await field(`${area}[text]`).fill('We email you when production starts and again when your order ships.');
await admin.check(`[name="cwcc_settings${area}[style_mode]"][value="custom"]`);
await field(`${area}[style][background_color]`).fill('#fff4e0');
await field(`${area}[style][accent_color]`).fill('#e08a00');
await field(`${area}[style][border_radius]`).fill('6');
await field(`${area}[style][border_radius]`).blur();
await shoot(admin, 'settings-placement', [heading('Checkout'), after('Checkout', 'table[2]')]);
await saveSettings();
await openCheckout();
await shoot(shop, 'checkout-override', [shop.locator('.cwcc-order-notice').first()], 24);
await admin.check(`[name="cwcc_settings${area}[mode]"][value="global"]`);
await admin.check(`[name="cwcc_settings${area}[style_mode]"][value="global"]`);
await saveSettings();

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

await browser.close();
