#!/usr/bin/env bash
# Serves the app on the CI runner and walks the public website in a real browser (plan-WP-10 decision 42, part S):
# the same journeys as the last step of scripts/check.ps1 (scripts/site-journeys.ps1), with PHP on the runner itself.
# Needs, from the workflow: the production build, Playwright's Chromium, PostgreSQL, the DB_*, AWS_* and PIN_PEPPER_KEY
# values and the test buckets of scripts/ci-garage.sh. The server and everything it started end with this script.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/../apps/server"

port=8010
origin="http://127.0.0.1:${port}"
router="$PWD/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php"
log="$PWD/storage/site-journeys/server.log"

refuse() { echo "REFUSED: $1" >&2; exit 1; }
# migrate:fresh empties a database and a cached config would ignore the name set below.
[ ! -e bootstrap/cache/config.php ] || refuse 'bootstrap/cache/config.php exists: run `php artisan config:clear` first.'
[ ! -e public/hot ] || refuse 'public/hot exists: the pages would ask a Vite dev server for their scripts.'
[ -f public/build/manifest.json ] || refuse 'there is no build in public/build.'
if (exec 3<>"/dev/tcp/127.0.0.1/${port}") 2>/dev/null; then refuse "port ${port} is in use by another program, which is left alone."; fi

# The same settings as scripts/site-journeys.ps1. The three keys and the PIN are CI-only values, not secrets.
export APP_ENV=local APP_DEBUG=false APP_URL="$origin" DB_DATABASE=dorodi_site PHP_CLI_SERVER_WORKERS=4
# The journeys walk with the policy that stops (Core PagePolicy), so a page that needs more goes red here and not at a patient.
export PAGE_POLICY=strict
export CACHE_STORE=file SESSION_DRIVER=file LOG_CHANNEL=stderr QUEUE_CONNECTION=sync BROADCAST_CONNECTION=null MAIL_MAILER=array
export AUDIT_HMAC_KEY=ci-only-audit-hmac-key-not-a-secret BLIND_INDEX_KEY=ci-only-blind-index-key-not-a-secret SAMPLE_LOGIN_PIN=274913
for bucket in vault clinical-docs recordings replay-cache staging exports public-media backups health-videos intake; do
  variable="FILES_BUCKET_${bucket^^}"
  export "${variable//-/_}=dorodi-test-${bucket}"
done

# Every child gets a process group of its own (setsid), so a stop reaches what the child started too: the workers of
# PHP's server, the browser under pnpm. And it is waited for in the background, so a stop is not held up by it.
server=
job=
stop() {
  code=$?
  trap - EXIT
  trap '' INT TERM
  for group in $job $server; do kill -TERM -- "-$group" 2>/dev/null || true; done
  wait || true
  exit "$code"
}
trap stop EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
run() {
  setsid "$@" &
  job=$!
  local code=0
  wait "$job" || code=$?
  job=
  return "$code"
}

mkdir -p "$(dirname "$log")"
(cd public && exec setsid php -S "127.0.0.1:${port}" "$router") >"$log" 2>&1 &
server=$!

for try in $(seq 1 60); do
  if curl -fsS -o /dev/null --max-time 10 "$origin/up" 2>/dev/null; then break; fi
  if [ "$try" = 60 ] || ! kill -0 "$server" 2>/dev/null; then
    echo 'FAILED: the server did not answer /up. Its last lines:' >&2
    tail -n 40 "$log" >&2
    exit 1
  fi
  sleep 1
done

run php artisan migrate:fresh --seed --no-interaction
run php artisan sample:seed --no-interaction
run php tests/site/test-clip.php
SITE_ORIGIN="$origin" run pnpm test:site || {
  echo 'The last lines of the server:' >&2
  tail -n 40 "$log" >&2
  exit 1
}
