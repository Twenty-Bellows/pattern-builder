#!/usr/bin/env bash
#
# Build a WordPress that needs no Docker: SQLite for the database, `php -S` for
# the server. It is the site the browser tests run against where wp-env cannot,
# and it carries a PHPUnit config for the PHP suite as well.
#
# Usage: bin/sqlite-site.sh <7.2|6.8> <port> [directory]
#
# The WordPress version, the other plugins and the wp-config constants are
# whatever tests/e2e/wp-env/<version>.json names as "core", "plugins" and
# "config", so both kinds of test site are moved to a new release in one place.
#
# The directory (default: $TMPDIR/pattern-builder-sites/<checkout>-<version>)
# is rebuilt from scratch and ends up holding:
#   wp/                   WordPress, this checkout linked in as the plugin, the
#                         browser tests' helper linked in as a must-use plugin,
#                         the other plugins that file lists, and a COPY of
#                         tests/e2e/fixtures/simple-theme as the active theme.
#                         Log in as admin / password.
#   serve.sh              Serves it at http://localhost:<port>.
#   wp-tests-config.php   For the PHP suite, on a database of its own.
#   run-phpunit.sh        Runs the PHP suite against this WordPress.
#
# Rebuilding deletes the directory first, so the script only ever takes a new
# directory, an empty one, or one it built before and marked.
#
# Downloads are kept in $PB_SITE_CACHE (default: ~/.cache/pattern-builder-sites).
set -euo pipefail

SQLITE_ZIP=https://downloads.wordpress.org/plugin/sqlite-database-integration.3.1.3.zip
MARKER=.pattern-builder-site

fail() {
	echo "sqlite-site: $1" >&2
	exit 1
}

if [ $# -lt 2 ]; then
	sed -n '3,8p' "$0" | sed 's/^# \{0,1\}//' >&2
	exit 1
fi

ROOT="$(cd "$(dirname "$0")/.." && pwd -P)"
VERSION="$1"
PORT="$2"
ENV_FILE="$ROOT/tests/e2e/wp-env/$VERSION.json"

[ -f "$ENV_FILE" ] || fail "no tests/e2e/wp-env/$VERSION.json: the version is one of the files in that directory."
case "$PORT" in
	'' | *[!0-9]*) fail "the port has to be a number, and \"$PORT\" is not." ;;
esac
if [ "${#PORT}" -gt 5 ] || [ "$PORT" -lt 1 ] || [ "$PORT" -gt 65535 ]; then
	fail "the port has to be between 1 and 65535."
fi

SITE="$(realpath -m -- "${3:-${TMPDIR:-/tmp}/pattern-builder-sites/$(basename "$ROOT")-$VERSION}")"
CACHE="${PB_SITE_CACHE:-$HOME/.cache/pattern-builder-sites}"

# The directory is about to be deleted. So: nothing that holds this checkout or
# the home directory, and nothing with contents this script did not put there.
[ "$SITE" != / ] || fail "the site cannot be the root directory."
case "$ROOT/" in
	"$SITE/"*) fail "$SITE holds this checkout; the site goes in a directory of its own." ;;
esac
case "$(realpath -m -- "$HOME")/" in
	"$SITE/"*) fail "$SITE holds the home directory; the site goes in a directory of its own." ;;
esac
if [ -e "$SITE" ] && [ ! -d "$SITE" ]; then
	fail "$SITE is not a directory."
fi
if [ -d "$SITE" ] && [ ! -f "$SITE/$MARKER" ] && [ -n "$(ls -A "$SITE")" ]; then
	fail "$SITE is not empty and this script did not build it (it has no $MARKER). Give a new or an empty directory."
fi

CORE_ZIP="$(php -r 'echo json_decode( file_get_contents( $argv[1] ), true )["core"];' "$ENV_FILE")"
# The plugins that file installs from a URL, which is every one but this checkout.
PLUGIN_ZIPS="$(php -r 'echo implode( "\n", preg_grep( "#^https?://#", json_decode( file_get_contents( $argv[1] ), true )["plugins"] ) );' "$ENV_FILE")"
# Its wp-config constants, as PHP.
CONSTANTS="$(php -r 'foreach ( json_decode( file_get_contents( $argv[1] ), true )["config"] as $name => $value ) { echo "define( ", var_export( $name, true ), ", ", var_export( $value, true ), " );\n"; }' "$ENV_FILE")"

# Prints the cached copy of a download, fetching it the first time. A download
# is only kept once it is a whole zip.
fetch() {
	local file
	file="$CACHE/$(basename "$1")"
	if [ ! -s "$file" ]; then
		mkdir -p "$CACHE" || return 1
		if ! curl --fail --silent --show-error --location "$1" --output "$file.part"; then
			rm -f -- "$file.part"
			echo "sqlite-site: could not download $1" >&2
			return 1
		fi
		if ! unzip -tq "$file.part" > /dev/null 2>&1; then
			rm -f -- "$file.part"
			echo "sqlite-site: $1 did not arrive as a whole zip" >&2
			return 1
		fi
		mv -- "$file.part" "$file" || return 1
	fi
	echo "$file"
}

# `set -e` does not reach inside a command substitution, so each one is checked,
# and every download is in hand before the old site is deleted.
CORE_FILE="$(fetch "$CORE_ZIP")" || exit 1
SQLITE_FILE="$(fetch "$SQLITE_ZIP")" || exit 1
PLUGIN_FILES=''
for zip in $PLUGIN_ZIPS; do
	file="$(fetch "$zip")" || exit 1
	PLUGIN_FILES="$PLUGIN_FILES $file"
done

if [ -d "$SITE" ]; then
	rm -rf -- "$SITE"
fi
mkdir -p "$SITE"
touch "$SITE/$MARKER"
WP="$SITE/wp"

unzip -q "$CORE_FILE" -d "$SITE"
mv "$SITE/wordpress" "$WP"
unzip -q "$SQLITE_FILE" -d "$WP/wp-content/plugins"
ACTIVE="'pattern-builder'"
for file in $PLUGIN_FILES; do
	unzip -q "$file" -d "$WP/wp-content/plugins"
	ACTIVE="$ACTIVE, '$(unzip -Z1 "$file" | sed -n '1s#/.*##p')'"
done

ln -s "$ROOT" "$WP/wp-content/plugins/pattern-builder"
ln -s "$ROOT/tests/e2e/mu-plugins" "$WP/wp-content/mu-plugins"
mkdir -p "$WP/wp-content/e2e-fixtures" "$WP/wp-content/database" "$SITE/testdb"
# The fixture is linked; the helper copies it into themes/, which is what the site runs on.
ln -s "$ROOT/tests/e2e/fixtures/simple-theme" "$WP/wp-content/e2e-fixtures/simple-theme"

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
define( 'AUTOMATIC_UPDATER_DISABLED', true );
// From tests/e2e/wp-env/$VERSION.json.
$CONSTANTS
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
// Before WordPress 7.0 core caches whether the theme has a theme.json unless this covers themes.
define( 'WP_DEVELOPMENT_MODE', 'all' );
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
