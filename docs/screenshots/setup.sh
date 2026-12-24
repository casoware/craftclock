#!/usr/bin/env bash
# Install the demo store. Runs inside the "setup" container.
set -euo pipefail
cd /var/www/html

wp core install --url=http://demo.example.com --title='Demo Store' \
	--admin_user=demo --admin_password=demo --admin_email=admin@example.com --skip-email
wp option update blogdescription ''
wp rewrite structure '/%postname%/'
wp plugin install woocommerce --version=11.4.1 --activate
wp transient delete _wc_activation_redirect # Otherwise the next install command ends in a redirect.
wp plugin install /dist/casoware-craftclock.zip --activate

# Save outgoing mail as HTML files instead of sending it.
mkdir -p wp-content/mu-plugins wp-content/uploads/demo-mail
cat > wp-content/mu-plugins/demo-mail.php <<'PHP'
<?php
add_filter( 'pre_wp_mail', static function ( $sent, $mail ) {
	$to = implode( ',', (array) $mail['to'] );
	file_put_contents( WP_CONTENT_DIR . "/uploads/demo-mail/$to.html", $mail['message'] );
	return true;
}, 10, 2 );
PHP

wp option update woocommerce_coming_soon no
wp option update woocommerce_onboarding_profile '{"skipped":true}' --format=json
wp option update woocommerce_show_marketplace_suggestions no
wp option update woocommerce_allow_tracking no
wp option update woocommerce_store_address '100 Example Street'
wp option update woocommerce_store_city Springfield
wp option update woocommerce_store_postcode 62701
wp option update woocommerce_default_country US:IL
wp option update woocommerce_currency USD

wc() { wp wc "$@" --user=demo; }
wc payment_gateway update cod --enabled=true
zone="$(wc shipping_zone create --name='United States' --porcelain)"
wp eval "\$z = new WC_Shipping_Zone( $zone ); \$z->add_location( 'US', 'country' ); \$z->save();"
wc shipping_zone_method create "$zone" --method_id=flat_rate --settings='{"cost":"12.00"}'

tag="$(wc product_tag create --name='Made to order' --slug=made-to-order --porcelain)"
wc product create --name='Oak Side Table' --slug=oak-side-table --regular_price=240 --tags="[{\"id\":$tag}]"
wc product create --name='Ceramic Mug' --slug=ceramic-mug --regular_price=18
wc product create --name='Linen Tea Towel' --slug=linen-tea-towel --regular_price=14

wp plugin is-active casoware-craftclock
