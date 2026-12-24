#!/usr/bin/env bash
# Install the test store. Runs inside the "cli" container.
set -euo pipefail
cd /var/www/html
tests=wp-content/plugins/casoware-craftclock/tests

wp core install --url=http://store.example.com --title='Test Store' \
	--admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email
wp rewrite structure '/%postname%/'
wp plugin install woocommerce --version="$WC_VERSION" --activate
wp transient delete _wc_activation_redirect # Otherwise the next command ends in a redirect.
wp plugin activate casoware-craftclock

mkdir -p wp-content/mu-plugins
cp "$tests/mu-plugin.php" wp-content/mu-plugins/craftclock-test.php

wp eval-file "$tests/seed.php"
