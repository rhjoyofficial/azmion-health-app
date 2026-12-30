#!/bin/sh
# The journeys of a prescription (plan-WP-17, step 3): serves this worktree with a database of its own, makes two consults whose call is
# over, and lets apps/server/tests/site/rx-journeys.mjs walk them. Needs a build (pnpm build):
#   sh scripts/rx-journeys.sh <env file of infra/local> <test database> <port>
set -u
export MSYS_NO_PATHCONV=1
root=$(cd "$(dirname "$0")/.." && (pwd -W 2>/dev/null || pwd))
env_file=$1; db=$2; port=$3; origin=http://127.0.0.1:$port
case "$db" in dorodi_test_*) ;; *) echo "REFUSED: $db is not a test database (dorodi_test_<name>): it is emptied." >&2; exit 64 ;; esac
[ -f "$root/apps/server/public/build/manifest.json" ] || { echo "REFUSED: there is no build in apps/server/public/build." >&2; exit 64; }
[ ! -f "$root/apps/server/public/hot" ] || { echo "REFUSED: apps/server/public/hot exists." >&2; exit 64; }
[ ! -f "$root/apps/server/bootstrap/cache/config.php" ] || { echo "REFUSED: a cached config ignores the database named here." >&2; exit 64; }
name=dorodi-rx-journeys-$$
override=; [ -f "$root/infra/local/compose.worktree.yaml" ] && override="-f $root/infra/local/compose.worktree.yaml"

stop() { docker rm -f "$name" >/dev/null 2>&1; }
trap 'stop' EXIT
trap 'exit 143' TERM INT

# shellcheck disable=SC2086
docker compose -p dorodi -f "$root/infra/local/compose.yaml" $override --env-file "$env_file" run -d --rm --no-deps -T --name "$name" \
  -p "127.0.0.1:$port:8000" \
  -e APP_ENV=local -e APP_DEBUG=false -e APP_URL="$origin" -e DB_DATABASE="$db" -e LARAVEL_STORAGE_PATH=/tmp/site \
  -e CACHE_STORE=file -e SESSION_DRIVER=file -e LOG_CHANNEL=stderr -e QUEUE_CONNECTION=sync -e BROADCAST_CONNECTION=null \
  -e MAIL_MAILER=array -e PHP_CLI_SERVER_WORKERS=6 \
  app sh -c 'mkdir -p /tmp/site/framework/cache/data /tmp/site/framework/sessions /tmp/site/framework/views /tmp/site/logs && cd public && exec timeout 900 php -d opcache.enable_cli=1 -S 0.0.0.0:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php' >/dev/null || exit 1

tries=0
until curl -s -o /dev/null -f "$origin/up"; do
  tries=$((tries + 1)); [ "$tries" -lt 60 ] || { docker logs --tail 40 "$name"; echo "the server did not answer" >&2; exit 1; }
  sleep 1
done
for what in "migrate:fresh --seed" "sample:seed"; do
  # shellcheck disable=SC2086
  docker exec "$name" php artisan $what --no-interaction > "$root/apps/server/storage/logs/rx-journeys-fill.log" 2>&1 \
    || { tail -40 "$root/apps/server/storage/logs/rx-journeys-fill.log"; exit 1; }
done
scene=$(docker exec "$name" php tests/site/rx-scene.php) || { echo "$scene"; exit 1; }
cd "$root/apps/server" || exit 1
RX_SCENE=$scene SITE_ORIGIN=$origin node tests/site/rx-journeys.mjs
code=$?
[ "$code" = 0 ] || docker logs --tail 60 "$name" 2>&1 | grep -v ' \[200\]\| Accepted\| Closing' | tail -40
exit "$code"
