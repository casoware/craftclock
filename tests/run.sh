#!/usr/bin/env bash
# Run the tests in a disposable store. See README.md.
# Usage: tests/run.sh               start a store, run every case, remove the store
#        tests/run.sh up            start a store and keep it
#        tests/run.sh test [name]   run cases (whose name contains "name") on a kept store
#        tests/run.sh down          remove a kept store
# With NOTIFIER=<unpacked folder of Back In Stock Notifier>, the case back-in-stock-notifier runs, too.
set -euo pipefail
[[ -z "${NOTIFIER:-}" ]] || NOTIFIER="$(cd "$NOTIFIER" && pwd)"
cd "$(dirname "$0")"

export CRAFTCLOCK_TEST_NAME="${CRAFTCLOCK_TEST_NAME:-craftclock-test}"
plugin=wp-content/plugins/casoware-craftclock
release_1_0_0=85bbbb248b044d096d548c02e7e23883498dfc84

dc() { docker compose --project-name "$CRAFTCLOCK_TEST_NAME" "$@"; }
in_cli() { dc exec -T cli "$@" </dev/null; }
down() { dc down --volumes --remove-orphans; }

up() {
	down
	dc up --detach --wait cli
	# Docker creates the parents of the plugin mount as root.
	dc exec -T --user root cli chown 33:33 wp-content wp-content/plugins </dev/null
	in_cli bash "$plugin/tests/setup.sh"

	# For the case that compares a store without the newer settings with release 1.0.0. A shallow clone may not have it.
	git cat-file -e "$release_1_0_0" 2>/dev/null || git fetch --quiet --depth=1 origin "$release_1_0_0"
	git -C .. archive --prefix=craftclock-1.0.0/ "$release_1_0_0" casoware-craftclock.php includes assets | dc exec -T cli tar -x -C wp-content/plugins
}

# The other cases have a stand-in for it. Mail stays in the store, and requests to other sites are blocked.
add_notifier() {
	tar -c -C "$(dirname "$NOTIFIER")" "$(basename "$NOTIFIER")" | dc exec -T cli tar -x -C wp-content/plugins
	in_cli wp config set WP_HTTP_BLOCK_EXTERNAL true --raw
	in_cli wp config set WP_ACCESSIBLE_HOSTS store.example.com
	in_cli wp plugin activate back-in-stock-notifier-for-woocommerce
}
remove_notifier() {
	in_cli wp plugin deactivate back-in-stock-notifier-for-woocommerce
	in_cli wp config delete WP_HTTP_BLOCK_EXTERNAL
	in_cli wp config delete WP_ACCESSIBLE_HOSTS
}

run_cases() {
	local passed=0 failed=0 cases=0 skipped=0 file name output p f
	in_cli sh -c ': > wp-content/debug.log'
	for file in cases/*"${1:-}"*.php; do
		[[ -e "$file" ]] || { echo "No case matches '${1:-}'." >&2; return 1; }
		name="$(basename "$file" .php)"
		if [[ "$name" == back-in-stock-notifier ]]; then
			[[ -n "${NOTIFIER:-}" ]] || { echo "SKIP $name (NOTIFIER is not set)"; continue; }
			add_notifier >/dev/null
		fi
		output="$(in_cli wp eval-file "$plugin/tests/run-case.php" "$name" 2>&1)" || true
		[[ "$name" != back-in-stock-notifier ]] || remove_notifier >/dev/null
		if grep -q '^@@ skip$' <<<"$output"; then
			((skipped += 1))
			continue
		fi
		read -r p f < <(sed -n 's/^@@ //p' <<<"$output" | tail -n 1) || { p=0 f=1; }
		if ((f)); then
			echo "FAIL $name ($p passed, $f failed)"
		else
			echo "PASS $name ($p checks)"
		fi
		# Failed checks, and anything the case printed itself.
		sed -e '/^@@ /d' -e '/^$/d' <<<"$output"
		((passed += p, failed += f, cases += 1))
	done

	# PHP errors raised by the plugin or its tests, in web requests and on the command line.
	if output="$(in_cli grep -E "PHP [A-Za-z ]+:.*$plugin/" wp-content/debug.log)"; then
		echo 'FAIL PHP errors in debug.log'
		sort <<<"$output" | head -n 20
		((failed += 1))
	fi

	echo "$cases cases: $passed checks passed, $failed failed$( ((skipped == 0)) || echo ", $skipped cases skipped for this WooCommerce version")"
	((failed == 0))
}

case "${1:-all}" in
	all)
		[[ -n "${KEEP:-}" ]] || trap 'down >/dev/null 2>&1' EXIT
		up
		run_cases
		;;
	up) up ;;
	test)
		[[ -n "$(dc ps --quiet --status running cli)" ]] || { echo 'No store is up. Start one with: tests/run.sh up' >&2; exit 1; }
		run_cases "${2:-}"
		;;
	down) down ;;
	*)
		echo 'Usage: tests/run.sh [up | test [name] | down]' >&2
		exit 2
		;;
esac
