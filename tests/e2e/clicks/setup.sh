#!/usr/bin/env bash
# Throwaway WordPress + MySQL 8.4 for the Clicks end-to-end test.
#
#   tests/e2e/clicks/setup.sh <scratch-dir> [port]
#
# Builds <scratch-dir>/wp (WP core copied from a Local site, never its
# wp-config), starts mysqld on <scratch-dir>/m.sock with no networking,
# installs WordPress, symlinks this repo in as the plugin and seeds the
# fixtures (seed.php). Touches no Local site's database. Serve <scratch-dir>/wp
# with `php -S 127.0.0.1:<port>` (a launch.json entry), then run checks.sh and
# browser.mjs; teardown.sh stops mysqld and deletes the scratch dir.
set -euo pipefail

E="${1:?usage: setup.sh <scratch-dir> [port]}"
PORT="${2:-8812}"
HERE="$(cd "$(dirname "$0")" && pwd)"
REPO="$(cd "$HERE/../../.." && pwd)"
CORE_SRC="${PA_E2E_CORE_SRC:-/Users/ted/Local Sites/sleeksearch-test/app/public}"
MYSQL_BIN="/Applications/Local.app/Contents/Resources/extraResources/lightning-services/mysql-8.4.0+2/bin/darwin-arm64/bin"
PHP="${PA_E2E_PHP:-/opt/homebrew/bin/php}"
WPCLI="/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar"

# shellcheck source=guard.sh
. "$HERE/guard.sh"
E="${E%/}"
pa_e2e_guard "$E" || exit 1
[ ${#E} -le 90 ] || { echo "scratch path too long for the mysqld socket (${#E} > 90)" >&2; exit 1; }
[ -e "$E/wp" ] && { echo "$E/wp exists — run teardown.sh first" >&2; exit 1; }

# display_errors=stderr: newer PHPs print WP-CLI's own deprecations, which
# must not land in captured stdout (fixtures.json, the DB_HOST check).
wp() { "$PHP" -d memory_limit=512M -d display_errors=stderr "$WPCLI" --path="$E/wp" "$@"; }

mkdir -p "$E/wp" "$E/data"

# 1. Core, minus content and — critically — the source site's wp-config.php.
rsync -a --exclude wp-content --exclude '*.sql' --exclude '*.txt' \
	--exclude wp-config.php --exclude local-xdebuginfo.php "$CORE_SRC/" "$E/wp/"
mkdir -p "$E/wp/wp-content/plugins" "$E/wp/wp-content/themes" "$E/wp/wp-content/mu-plugins" "$E/wp/wp-content/uploads"
cp -R "$CORE_SRC/wp-content/themes/generatepress" "$CORE_SRC/wp-content/themes/twentytwentyfive" "$E/wp/wp-content/themes/"
ln -s "$REPO" "$E/wp/wp-content/plugins/precision-analytics"
cp "$HERE/fixtures/"*.php "$E/wp/wp-content/mu-plugins/"

# 2. wp-config BEFORE any wp command.
LOGIN_TOKEN="$(openssl rand -hex 16)"
printf '%s' "$LOGIN_TOKEN" > "$E/login-token"
cat > "$E/wp/wp-config.php" <<PHP
<?php
define( 'DB_NAME', 'wp' );
define( 'DB_USER', 'root' );
define( 'DB_PASSWORD', '' );
define( 'DB_HOST', 'localhost:$E/m.sock' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
\$table_prefix = 'wp_';
foreach ( [ 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ] as \$k ) {
	define( \$k, 'pa-e2e-' . \$k );
}
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'DISABLE_WP_CRON', true );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', '$E/debug.log' );
define( 'WP_DEBUG_DISPLAY', false );
define( 'PA_E2E_LOGIN_TOKEN', '$LOGIN_TOKEN' );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
PHP

# 3. MySQL 8.4, socket only.
"$MYSQL_BIN/mysqld" --no-defaults --initialize-insecure --datadir="$E/data" --log-error="$E/mysqld-init.log"
nohup "$MYSQL_BIN/mysqld" --no-defaults --datadir="$E/data" --socket="$E/m.sock" --skip-networking --mysqlx=OFF \
	--pid-file="$E/mysqld.pid" --log-error="$E/mysqld.log" >/dev/null 2>&1 &
for _ in $(seq 1 60); do [ -S "$E/m.sock" ] && break; sleep 0.5; done
[ -S "$E/m.sock" ] || { echo "mysqld did not start; see $E/mysqld.log" >&2; exit 1; }
"$MYSQL_BIN/mysql" --no-defaults -S "$E/m.sock" -uroot -e 'CREATE DATABASE wp CHARACTER SET utf8mb4'

# Sanity: WP-CLI must be talking to the scratch socket, nothing else.
DBH="$(wp config get DB_HOST 2>/dev/null || true)"
[ "$DBH" = "localhost:$E/m.sock" ] || { echo "DB_HOST sanity check failed: '$DBH'" >&2; exit 1; }

# 4. WordPress.
wp core install --url="http://127.0.0.1:$PORT" --title="PA Clicks E2E" --admin_user=admin \
	--admin_password="$(openssl rand -hex 12)" --admin_email=admin@example.test --skip-email >/dev/null
wp rewrite structure '/%year%/%monthnum%/%postname%/' >/dev/null
wp theme activate generatepress >/dev/null
wp plugin activate precision-analytics >/dev/null

# 5. Users, posts, settings.
wp eval-file "$HERE/seed.php" > "$E/fixtures.json"
echo "ready: http://127.0.0.1:$PORT  fixtures: $E/fixtures.json"
cat "$E/fixtures.json"
