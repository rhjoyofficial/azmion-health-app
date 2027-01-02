#!/bin/sh
# Two browsers in one call (plan-WP-16, step 3): serves this worktree with a database and a call server of its own, makes one consult
# that begins now, and lets apps/server/tests/site/call-journeys.mjs walk it. Needs a build (pnpm build) and a running call server:
#   CALL_ENV=<file with LIVEKIT_API_KEY, LIVEKIT_API_SECRET, LIVEKIT_URL, LIVEKIT_METRICS_URL, LIVEKIT_PUBLIC_URL> \
#   sh scripts/call-journeys.sh <env file of infra/local> <test database> <port> [time|line]
# `time` (the default): a consult booked for a time, the whole walk. `line`: "a doctor now", from the waiting page to the free seat.
# On the PC only: the build server of GitHub has no call server.
set -u
export MSYS_NO_PATHCONV=1
root=$(cd "$(dirname "$0")/.." && (pwd -W 2>/dev/null || pwd))
env_file=$1; db=$2; port=$3; way=${4:-time}; origin=http://127.0.0.1:$port
case "$db" in dorodi_test_*) ;; *) echo "REFUSED: $db is not a test database (dorodi_test_<name>): it is emptied." >&2; exit 64 ;; esac
[ -f "$root/apps/server/public/build/manifest.json" ] || { echo "REFUSED: there is no build in apps/server/public/build." >&2; exit 64; }
[ ! -f "$root/apps/server/public/hot" ] || { echo "REFUSED: apps/server/public/hot exists." >&2; exit 64; }
[ ! -f "$root/apps/server/bootstrap/cache/config.php" ] || { echo "REFUSED: a cached config ignores the database named here." >&2; exit 64; }
public=$(sed -n 's/^LIVEKIT_PUBLIC_URL=//p' "$CALL_ENV")
# The call server sends its notices to the name in its own file.
name=${CALL_APP_NAME:-dorodi-call-journeys-$$}
override=; [ -f "$root/infra/local/compose.worktree.yaml" ] && override="-f $root/infra/local/compose.worktree.yaml"

# The code does not change during a journey, as on a real server: without this every question looks at thousands of files of the PC and
# takes one to two seconds (measured 30 Dec: a bare /up 1.0 to 2.3 s), and the seconds of the journey say nothing about the call.
stop() { docker rm -f "$name" >/dev/null 2>&1; }
trap 'stop' EXIT
trap 'exit 143' TERM INT

call_settings=$(sed 's/^/-e /' "$CALL_ENV" | tr '\n' ' ')
# shellcheck disable=SC2086
docker compose -p dorodi -f "$root/infra/local/compose.yaml" $override --env-file "$env_file" run -d --rm --no-deps -T --name "$name" \
  -p "127.0.0.1:$port:8000" $call_settings \
  -e APP_ENV=local -e APP_DEBUG=false -e APP_URL="$origin" -e DB_DATABASE="$db" -e LARAVEL_STORAGE_PATH=/tmp/site \
  -e CACHE_STORE=file -e SESSION_DRIVER=file -e LOG_CHANNEL=stderr -e QUEUE_CONNECTION=sync -e BROADCAST_CONNECTION=null \
  -e MAIL_MAILER=array -e PHP_CLI_SERVER_WORKERS=6 \
  app sh -c 'mkdir -p /tmp/site/framework/cache/data /tmp/site/framework/sessions /tmp/site/framework/views /tmp/site/logs && cd public && exec timeout 1800 php -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 -d opcache.max_accelerated_files=30000 -d realpath_cache_size=16M -d realpath_cache_ttl=3600 -S 0.0.0.0:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php' >/dev/null || exit 1

tries=0
# Not "-o /dev/null": with MSYS_NO_PATHCONV that path fails on another drive than C:.
until curl -s -f "$origin/up" >/dev/null; do
  tries=$((tries + 1)); [ "$tries" -lt 60 ] || { docker logs --tail 40 "$name"; echo "the server did not answer" >&2; exit 1; }
  sleep 1
done
for what in "migrate:fresh --seed" "sample:seed"; do
  # shellcheck disable=SC2086
  docker exec "$name" php artisan $what --no-interaction > "$root/apps/server/storage/logs/call-journeys-fill.log" 2>&1 \
    || { tail -40 "$root/apps/server/storage/logs/call-journeys-fill.log"; exit 1; }
done
# The look every 15 seconds.
docker exec -d "$name" php artisan schedule:work
scene=$(docker exec "$name" php tests/site/call-scene.php video "$way") || { echo "$scene"; exit 1; }
cd "$root/apps/server" || exit 1
CALL_SCENE=$scene CALL_SHOTS=storage/call-journeys/$way CALL_HOST=${public#ws*://} SITE_ORIGIN=$origin node tests/site/call-journeys.mjs
code=$?
[ "$code" = 0 ] || docker logs --tail 60 "$name" 2>&1 | grep -v ' \[200\]\| Accepted\| Closing' | tail -40
exit "$code"
