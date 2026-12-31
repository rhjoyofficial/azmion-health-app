#!/bin/sh
# The whole way on this PC, with the app's own schema and sample data: copy, restore, look, and coming back after a loss (plan-WP-25). It also
# spoils one thing after the other and expects each to be seen. Everything runs in containers, volumes and a network of its own that carry the
# name dorodi-try or dorodi-drill; nothing else is touched, and all of it is thrown away at the end. The key is made for this run only.
# usage: sh infra/local/backup/try.sh <volume with vendor>     KEEP=1 leaves the containers for a look
set -u
export MSYS_NO_PATHCONV=1
here=$(cd "$(dirname "$0")" && (pwd -W 2>/dev/null || pwd)); server=$(cd "$here/../../../apps/server" && (pwd -W 2>/dev/null || pwd))
vendor=${1:?volume with vendor}
T=dorodi-try; bad=0
V="$T-data $T-store $T-conf $T-otherconf $T-files $T-storage $T-back"
ok() { echo "ok      $1"; }
no() { echo "NOT OK  $1"; bad=$((bad + 1)); }
expect() { if [ "$2" = "$3" ]; then ok "$1"; else no "$1: expected [$3], found [$2]"; fi; }
clean() { docker rm -f $T-db $T-db-back dorodi-drill dorodi-drill-check >/dev/null 2>&1; for v in $V dorodi-drill; do docker volume rm "$v" >/dev/null 2>&1; done; docker network rm $T dorodi-drill >/dev/null 2>&1; }
finish() { [ -n "${KEEP:-}" ] || clean; echo "$bad not ok"; exit "$bad"; }
trap finish INT TERM
clean

docker build -q -t dorodi-postgres-backup:18.7 "$here" >/dev/null || exit 1
docker network create --internal $T >/dev/null
for v in $V; do [ "$v" = $T-back ] || docker volume create "$v" >/dev/null; done
word() { head -c 36 /dev/urandom | base64 | tr -d '/+=\n'; }
for conf in $T-conf $T-otherconf; do
    sed "s/PUT-THE-WORD-HERE/$(word)/" "$here/pgbackrest.conf.example" | docker run --rm -i --network none --user root -v "$conf:/conf" dorodi-postgres-backup:18.7 \
        sh -c 'cat > /conf/pgbackrest.conf && chown -R postgres /conf && chmod 400 /conf/pgbackrest.conf'
done
DB_PASSWORD=$(word); export DB_PASSWORD
start_db() { # <name> <volume> <options...>
    n=$1; vol=$2; shift 2
    docker run -d --name "$n" --network $T --network-alias db -v "$vol:/var/lib/postgresql" -v $T-store:/repo -v $T-conf:/etc/pgbackrest:ro -v "$here/../postgres/init.sql:/docker-entrypoint-initdb.d/01-init.sql:ro" \
        -e POSTGRES_USER=dorodi -e POSTGRES_PASSWORD="$DB_PASSWORD" -e POSTGRES_DB=dorodi dorodi-postgres-backup:18.7 postgres -c max_locks_per_transaction=256 -c log_error_verbosity=terse "$@" >/dev/null
    i=0
    until docker exec "$n" psql -h 127.0.0.1 -U dorodi -d dorodi -Atc 'SELECT NOT pg_is_in_recovery()' 2>/dev/null | grep -q t; do i=$((i + 1)); [ $i -lt 120 ] || { docker logs "$n" 2>&1 | tail -5; exit 1; }; sleep 1; done
}
disks=''; for b in VAULT CLINICAL_DOCS RECORDINGS REPLAY_CACHE STAGING EXPORTS PUBLIC_MEDIA BACKUPS HEALTH_VIDEOS INTAKE; do disks="$disks -e FILES_DISK_$b=local"; done
APP_ARGS="-v $server:/var/www/server -v $vendor:/var/www/server/vendor -v $T-storage:/var/www/server/storage -e DB_PASSWORD -e CACHE_STORE=array -e SESSION_DRIVER=array -e QUEUE_CONNECTION=null -e MAIL_MAILER=array -e BROADCAST_CONNECTION=null -e LOG_CHANNEL=stderr $disks"
BACKUP_DB=$T-db BACKUP_IMAGE=dorodi-postgres-backup:18.7 BACKUP_STORE=$T-store BACKUP_CONF=$T-conf BACKUP_FILES=$T-files
BACKUP_APP="docker run --rm --network $T $APP_ARGS -v $T-files:/copies -e BACKUP_ROOT=/copies -e DB_HOST=db -e DB_PORT=5432 -e DB_DATABASE=dorodi dorodi-php:8.5.13 php artisan"
BACKUP_CHECK_ARGS="$APP_ARGS dorodi-php:8.5.13 php artisan"
export BACKUP_DB BACKUP_IMAGE BACKUP_STORE BACKUP_CONF BACKUP_FILES BACKUP_APP BACKUP_CHECK_ARGS
app() { $BACKUP_APP "$@"; }
q() { docker exec "$BACKUP_DB" psql -U dorodi -d dorodi -Atc "$1"; }
last() { q "SELECT status || coalesce(' ' || error, '') || coalesce(' ' || (proof->'problems')::text, '') FROM backup_runs WHERE kind = '$1' ORDER BY started_at DESC LIMIT 1"; }
# The restore has its day; for the next one here the book forgets the last.
drill_again() { q "DELETE FROM backup_runs WHERE kind = 'restore_drill'" >/dev/null; sh "$here/drill.sh"; }

docker run --rm -v $T-storage:/s dorodi-php:8.5.13 sh -c 'mkdir -p /s/app/private /s/app/public /s/framework/cache/data /s/framework/sessions /s/framework/views /s/logs'
start_db $T-db $T-data -c archive_mode=on -c "archive_command=pgbackrest --stanza=dorodi archive-push %p" -c archive_timeout=300
app migrate --force --seed -q || no 'schema and seed'
app sample:seed >/dev/null || no 'sample data'
echo "tables $(q "SELECT count(*) FROM pg_class WHERE relkind IN ('r','p') AND NOT relispartition AND relnamespace = 'public'::regnamespace"), people $(q 'SELECT count(*) FROM persons'), files $(q 'SELECT count(*) FROM files WHERE deleted_at IS NULL')"

sh "$here/setup.sh" || { no 'the store'; finish; }
app backup:files >/dev/null || no 'the copy of the files'
app tinker --execute 'app()->call([new App\Modules\Foundation\Jobs\ShipDeletionLogJob, "handle"]);' >/dev/null

# Somebody writes all the time while the copy is made and counted.
( while docker exec $T-db psql -U dorodi -d dorodi -qAtc "INSERT INTO service_checks (service, checked_at, ok) SELECT 'web', now(), true FROM generate_series(1, 20)" >/dev/null 2>&1; do sleep 0.3; done ) &
writer=$!
sh "$here/nightly.sh"; expect 'the nightly copy and its restore, while others write' "$?" 0
[ "$bad" = 0 ] || finish
kill $writer 2>/dev/null
expect 'the book says so' "$(last db_full), $(last restore_drill)" 'ok, ok []'
echo "proof   $(q "SELECT proof FROM backup_runs WHERE kind = 'restore_drill' ORDER BY started_at DESC LIMIT 1")"
expect 'nothing of the drill is left' "$(docker ps -aq --filter name=dorodi-drill | wc -l | tr -d ' ')$(docker volume ls -q | grep -c '^dorodi-drill$')" 00

word_of_a_table=$(q "SELECT display_name FROM persons WHERE length(display_name) > 8 LIMIT 1")
expect 'no name of a person in the store' "$(docker exec -u root -e W="$word_of_a_table" $T-db sh -c 'grep -rlF "$W" /repo | wc -l' | tr -d ' ')" 0

(BACKUP_CONF=$T-otherconf; export BACKUP_CONF; drill_again) >/dev/null 2>&1; expect 'another key opens nothing' "$(last restore_drill)" 'failed restore_failed'
(BACKUP_CHECK_ARGS="$APP_ARGS -e APP_KEY=base64:$(head -c 32 /dev/urandom | base64) dorodi-php:8.5.13 php artisan"; export BACKUP_CHECK_ARGS; drill_again) >/dev/null 2>&1
case $(last restore_drill) in *'"columns"'*) ok 'another APP_KEY is seen' ;; *) no "another APP_KEY is seen: $(last restore_drill)" ;; esac

one=$(q "SELECT 'files/' || bucket || '/' || object_key FROM files WHERE deleted_at IS NULL AND bucket IN ('vault','clinical-docs','public-media') LIMIT 1")
if [ -n "$one" ]; then
    docker run --rm -v $T-files:/copies dorodi-postgres-backup:18.7 sh -c "mv '/copies/$one' /copies/aside"
    drill_again >/dev/null 2>&1; expect 'a missing file is seen' "$(last restore_drill)" 'failed drill_found_problems {"files_missing": 1}'
    docker run --rm -v $T-files:/copies dorodi-postgres-backup:18.7 sh -c "mv /copies/aside '/copies/$one'"
else no 'no file in the sample data'; fi

sh "$here/restore.sh" $T-data >/dev/null 2>&1; expect 'a restore never goes over a volume that is there' "$?" 1

# The loss: two people are erased after the copy, and then the database is gone with its last minutes. The second one has an order that runs in the
# copy and ended before the erasure, so nobody can erase them again at once (README, "Coming back", step 7).
# The first one is somebody of whom the app itself says that nothing is open: no order, no booking, no money.
person=$(app tinker --execute "foreach (App\\Modules\\Accounts\\Models\\Person::query()->whereNull('erased_at')->whereIn('user_id', App\\Models\\User::query()->where('account_kind', 'patient')->select('id'))->orderBy('id')->get() as \$one) { if (app(App\\Modules\\Accounts\\Support\\DeletionChecks::class)->openThingsOf(\$one) === []) { print('nothing-open='.\$one->id.PHP_EOL); break; } }" | sed -n 's/.*nothing-open=\([0-9a-f-]*\).*/\1/p' | head -1)
[ -n "$person" ] || no 'somebody with nothing open'
waits=$(q "SELECT o.person_id FROM service_orders o JOIN persons p ON p.id = o.person_id WHERE o.status IN ('requested','accepted','scheduled','in_progress') AND p.erased_at IS NULL AND p.user_id IS NOT NULL AND p.id <> '$person' ORDER BY o.id LIMIT 1")
[ -n "$waits" ] || no 'somebody with an order that runs'
line_was=$(q 'SELECT left(pg_walfile_name(pg_current_wal_lsn()), 8)')
before=$(q 'SELECT now()'); sleep 2; stopped=$(date -u +%Y-%m-%dT%H:%M+00:00)
app tinker --execute "app(App\\Modules\\Accounts\\Actions\\DataRights\\EraseAgain::class)->eraseAgain('$person', new App\\Core\\DataRights\\ErasureRun('data_rights', 'data_rights.deletion_request', 'try', (string) Str::uuid7()), null)->isBuried() or print('not buried'); app()->call([new App\\Modules\\Foundation\\Jobs\\ShipDeletionLogJob, 'handle']);" | tail -15
expect 'the person is erased' "$(q "SELECT erased_at IS NOT NULL FROM persons WHERE id = '$person'")" t
q "INSERT INTO service_checks (service, checked_at, ok) VALUES ('web', now(), true)" >/dev/null
docker exec -u postgres $T-db pgbackrest --stanza=dorodi check
docker rm -f $T-db >/dev/null; ok 'the database is lost'
# The list outside also names the second one. Their order ended first, which this script leaves out: a line of the list is all the replay reads.
app tinker --execute "\$log = app(App\\Modules\\Foundation\\Backups\\OutsideLog::class); \$n = max(\$log->numbers()); \$last = \$log->read(\$n); \$log->write(\$n + 1, now()->toImmutable(), \$last['sha256'], [['id' => (string) Str::uuid7(), 'type' => 'persons', 'record' => '$waits', 'person' => '$waits', 'method' => 'tombstoned', 'trigger' => 'data_rights', 'rule' => 'data_rights.deletion_request', 'value' => '1', 'files' => 0, 'run' => (string) Str::uuid7(), 'at' => now()->utc()->format('Y-m-d\\TH:i:s.u\\Z')]]);" | tail -5
sh "$here/restore.sh" $T-back "$before" || no 'the restore'
start_db $T-db-back $T-back -c archive_mode=off
BACKUP_DB=$T-db-back
line_is=$(q 'SELECT left(pg_walfile_name(pg_current_wal_lsn()), 8)')
[ -n "$line_is" ] && [ "$line_is" != "$line_was" ] && ok "a new line of the running log ($line_was, $line_is)" || no "a new line of the running log ($line_was, $line_is)"
expect 'the erased person is back' "$(q "SELECT erased_at IS NULL FROM persons WHERE id = '$person'")" t
case $(app restore:door 2>&1) in *'came back from a copy'*) ok 'the app shuts itself' ;; *) no 'the app shuts itself' ;; esac
app restore:replay --stopped-at="$stopped" | tail -20
expect 'the person is gone again' "$(q "SELECT erased_at IS NOT NULL FROM persons WHERE id = '$person'")" t
echo "replay  $(last restore_replay)"
expect 'who has an order that runs is named, and nobody else is left standing' "$(q "SELECT (proof->'failed')::text || jsonb_array_length(proof->'waiting') || (proof->'waiting'->>0 LIKE 'persons $waits: %live_order%') FROM backup_runs WHERE kind = 'restore_replay' ORDER BY started_at DESC LIMIT 1")" '[]1true'
app tinker --execute "App\\Modules\\Foundation\\Support\\SecurityNotices::activeAdmins()[0]->forceFill(['email' => 'try@example.test'])->save();" | tail -3
app restore:replay --stopped-at="$stopped" --by=try@example.test --reason='Their order still runs' | tail -4
expect 'an admin opens, and that person is switched off' "$(q "SELECT r.status || ' ' || u.status FROM persons p JOIN users u ON u.id = p.user_id JOIN data_rights_requests r ON r.person_id = p.id AND r.type = 'deletion' AND r.closed_at IS NULL WHERE p.id = '$waits'") $(last restore_replay)" 'switched_off closed ok'
finish
