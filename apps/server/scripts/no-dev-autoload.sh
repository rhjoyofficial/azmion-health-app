#!/bin/sh
# Production guard, layer (a) of plan-WP-05 decision 26 (R23): a production install (`composer install --no-dev`)
# cannot load the sample data classes, because Database\Sample is mapped in autoload-dev only.
# Builds the autoloader both ways in a scratch folder (the real vendor/ is never touched, so other containers sharing
# it keep working) and checks the map: --no-dev must lack Database\Sample and keep the seeders; dev must hold both.
set -eu
here=$(cd "$(dirname "$0")/.." && pwd)
scratch=$(mktemp -d)
trap 'rm -rf "$scratch"' EXIT
cp "$here/composer.json" "$here/composer.lock" "$scratch/"
cd "$scratch"

map() {
    COMPOSER_VENDOR_DIR="$scratch/vendor" composer dump-autoload --no-scripts --quiet "$@"
    cat "$scratch/vendor/composer/autoload_psr4.php"
}

prod=$(map --no-dev)
dev=$(map --dev)

if printf '%s' "$prod" | grep -q 'Database\\\\Sample'; then
    echo "FAIL: the --no-dev autoloader maps Database\\Sample"; exit 1
fi
printf '%s' "$prod" | grep -q 'Database\\\\Seeders' || { echo "FAIL: the --no-dev autoloader lost Database\\Seeders"; exit 1; }
printf '%s' "$dev" | grep -q 'Database\\\\Sample' || { echo "FAIL: the dev autoloader does not map Database\\Sample (check is blind)"; exit 1; }
echo "OK: composer dump-autoload --no-dev has no Database\\Sample; the dev autoloader has it."
