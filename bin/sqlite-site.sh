#!/usr/bin/env bash
#
# Build a WordPress that needs no Docker: SQLite for the database, `php -S` for
# the server. It is the site the browser tests run against where wp-env cannot,
# and it carries a PHPUnit config for the PHP suite as well.
#
# Usage: bin/sqlite-site.sh <7.2|6.8> <port> [directory]
#
# The WordPress version is whatever tests/e2e/wp-env/<version>.json names as
# "core", so both kinds of test site are moved to a new release in one place.
#
# The directory (default: $TMPDIR/pattern-builder-sites/<checkout>-<version>)
# is rebuilt from scratch and ends up holding:
#   wp/                   WordPress, this checkout linked in as the plugin, the
#                         browser tests' helper linked in as a must-use plugin,
#                         the other plugins that file lists, and a COPY of
#                         dev-assets/themes/simple-theme as the active theme.
#                         Log in as admin / password.
#   serve.sh              Serves it at http://localhost:<port>.
#   wp-tests-config.php   For the PHP suite, on a database of its own.
#   run-phpunit.sh        Runs the PHP suite against this WordPress.
#
# Downloads are kept in $PB_SITE_CACHE (default: ~/.cache/pattern-builder-sites).
set -euo pipefail

SQLITE_ZIP=https://downloads.wordpress.org/plugin/sqlite-database-integration.3.1.3.zip

if [ $# -lt 2 ]; then
	sed -n '3,8p' "$0" | sed 's/^# \{0,1\}//' >&2
	exit 1
fi

ROOT="$(cd "$(dirname "$0")/.." && pwd -P)"
VERSION="$1"
PORT="$2"
ENV_FILE="$ROOT/tests/e2e/wp-env/$VERSION.json"

if [ ! -f "$ENV_FILE" ]; then
	echo "No tests/e2e/wp-env/$VERSION.json: the version is one of the files in that directory." >&2
	exit 1
fi

CORE_ZIP="$(php -r 'echo json_decode( file_get_contents( $argv[1] ), true )["core"];' "$ENV_FILE")"
# The plugins that file installs from a URL, which is every one but this checkout.
PLUGIN_ZIPS="$(php -r 'echo implode( "\n", preg_grep( "#^https?://#", json_decode( file_get_contents( $argv[1] ), true )["plugins"] ) );' "$ENV_FILE")"
SITE="${3:-${TMPDIR:-/tmp}/pattern-builder-sites/$(basename "$ROOT")-$VERSION}"
CACHE="${PB_SITE_CACHE:-$HOME/.cache/pattern-builder-sites}"
WP="$SITE/wp"

# Prints the cached copy of a download, fetching it the first time.
fetch() {
	local file
	file="$CACHE/$(basename "$1")"
	if [ ! -s "$file" ]; then
		mkdir -p "$CACHE"
		curl --fail --silent --show-error --location "$1" --output "$file.part"
		mv "$file.part" "$file"
	fi
	echo "$file"
}

rm -rf "$SITE"
mkdir -p "$SITE"
SITE="$(cd "$SITE" && pwd -P)"
WP="$SITE/wp"

unzip -q "$(fetch "$CORE_ZIP")" -d "$SITE"
mv "$SITE/wordpress" "$WP"
unzip -q "$(fetch "$SQLITE_ZIP")" -d "$WP/wp-content/plugins"
ACTIVE="'pattern-builder'"
for zip in $PLUGIN_ZIPS; do
	file="$(fetch "$zip")"
	unzip -q "$file" -d "$WP/wp-content/plugins"
	ACTIVE="$ACTIVE, '$(unzip -Z1 "$file" | sed -n '1s#/.*##p')'"
done

ln -s "$ROOT" "$WP/wp-content/plugins/pattern-builder"
ln -s "$ROOT/tests/e2e/mu-plugins" "$WP/wp-content/mu-plugins"
mkdir -p "$WP/wp-content/e2e-fixtures" "$WP/wp-content/database" "$SITE/testdb"
# The fixture is linked; the helper copies it into themes/, which is what the site runs on.
ln -s "$ROOT/dev-assets/themes/simple-theme" "$WP/wp-content/e2e-fixtures/simple-theme"

sed -e "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$WP/wp-content/plugins/sqlite-database-integration#" \
	-e "s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#" \
	"$WP/wp-content/plugins/sqlite-database-integration/db.copy" > "$WP/wp-content/db.php"

cat > "$WP/wp-config.php" <<PHP
<?php
define( 'DB_NAME', 'wp' );
define( 'DB_USER', '' );
define( 'DB_PASSWORD', '' );
define( 'DB_HOST', '' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'DB_DIR', '$WP/wp-content/database/' );
define( 'DB_FILE', 'site.sqlite' );
define( 'WP_HOME', 'http://localhost:$PORT' );
define( 'WP_SITEURL', 'http://localhost:$PORT' );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_DEVELOPMENT_MODE', 'all' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as \$key ) {
	define( \$key, 'pattern-builder-site-' . \$key );
}
\$table_prefix = 'wp_';
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
PHP

cat > "$SITE/install.php" <<PHP
<?php
define( 'WP_INSTALLING', true );
\$_SERVER['HTTP_HOST'] = 'localhost:$PORT';
require '$WP/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
wp_install( 'Pattern Builder', 'admin', 'admin@example.com', true, '', 'password' );
require_once ABSPATH . 'wp-admin/includes/plugin.php';
\$active = array();
foreach ( array_keys( get_plugins() ) as \$plugin ) {
	if ( in_array( dirname( \$plugin ), array( $ACTIVE ), true ) ) {
		\$active[] = \$plugin;
	}
}
update_option( 'active_plugins', \$active );
update_option( 'permalink_structure', '/%postname%/' );
\$reset = TwentyBellows\PatternBuilder\E2E\reset_site();
if ( is_wp_error( \$reset ) ) {
	fwrite( STDERR, \$reset->get_error_message() . "\n" );
	exit( 1 );
}
echo 'WordPress ', get_bloginfo( 'version' ), "\n";
PHP
php "$SITE/install.php"

cat > "$SITE/wp-tests-config.php" <<PHP
<?php
define( 'ABSPATH', '$WP/' );
define( 'WP_DEFAULT_THEME', 'default' );
define( 'WP_DEBUG', true );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'DB_NAME', 'wptests' );
define( 'DB_USER', '' );
define( 'DB_PASSWORD', '' );
define( 'DB_HOST', '' );
define( 'DB_CHARSET', 'utf8' );
define( 'DB_COLLATE', '' );
define( 'DB_DIR', '$SITE/testdb/' );
define( 'DB_FILE', 'tests.sqlite' );
foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as \$key ) {
	define( \$key, 'pattern-builder-tests-' . \$key );
}
\$table_prefix = 'wptests_';
define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Blog' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );
PHP

cat > "$SITE/run-phpunit.sh" <<SH
#!/usr/bin/env bash
# Runs the PHP suite against this WordPress. Arguments go to phpunit.
cd "$ROOT" && WP_TESTS_DIR="$ROOT/vendor/wp-phpunit/wp-phpunit" \\
	WP_PHPUNIT__TESTS_CONFIG="$SITE/wp-tests-config.php" \\
	exec vendor/bin/phpunit "\$@"
SH

cat > "$SITE/serve.sh" <<SH
#!/usr/bin/env bash
# Serves the site at http://localhost:$PORT (admin / password). The editor asks
# for several things at once, and one worker would answer them one at a time.
cd "$WP" && PHP_CLI_SERVER_WORKERS=\${PHP_CLI_SERVER_WORKERS:-4} exec php -S localhost:$PORT -t "$WP"
SH
chmod +x "$SITE/run-phpunit.sh" "$SITE/serve.sh"

cat <<TXT

Site:     $SITE
Serve:    $SITE/serve.sh
Tests:    WP_BASE_URL=http://localhost:$PORT npm run test:e2e
PHP:      $SITE/run-phpunit.sh
TXT
