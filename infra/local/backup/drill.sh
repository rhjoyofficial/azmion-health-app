#!/bin/sh
# Restores the last copy into a database of its own and lets the app look at it (plan-WP-25 decision 6). Nothing of it can reach the living
# database, the internet or a queue: a volume and a network of its own, no way out, and the restored database stays read-only. It is thrown
# away at the end, whatever happened. Without `backup:begin drill` saying so it does nothing: it has its day.
. "$(dirname "$0")/common.sh"
name=dorodi-drill
[ "$BACKUP_DB" != "$name" ] || { say 'the living database must not be called like the drill' >&2; exit 1; }

drill=$(app backup:begin drill) || exit 1
[ -n "$drill" ] || { say 'no restore today'; exit 0; }
id=$(value "$drill" id); label=$(value "$drill" label); lsn=$(value "$drill" lsn)

# Only what carries exactly these names, which nothing else here uses.
clean() { docker rm -f "$name" "$name-check" >/dev/null 2>&1; docker volume rm "$name" >/dev/null 2>&1; docker network rm "$name" >/dev/null 2>&1; }
failed() { app backup:end "$id" --failed="$1"; clean; exit 1; }
trap 'failed was_stopped' INT TERM HUP
clean
begun=$(date +%s)

restore_into "$name" --set="$label" --type=lsn --target="$lsn" || failed restore_failed
docker network create --internal "$name" >/dev/null || failed no_network
# archive_mode off: a restored copy must never write into the store of the living one.
docker run -d --name "$name" --network "$name" -v "$name:/var/lib/postgresql" -v "$BACKUP_STORE:/repo:ro" -v "$BACKUP_CONF:/etc/pgbackrest:ro" \
    "$BACKUP_IMAGE" postgres -c cluster_name=dorodi-drill -c archive_mode=off -c hot_standby=on -c max_locks_per_transaction=256 -c max_connections="${BACKUP_MAX_CONNECTIONS:-100}" \
    -c log_error_verbosity=terse -c log_parameter_max_length=0 -c log_parameter_max_length_on_error=0 >/dev/null || failed no_start

# It plays the log back to the place where the tables were counted, and stops there.
until [ "$(docker exec -u postgres "$name" psql -U "$BACKUP_DB_USER" -d "$BACKUP_DB_NAME" -Atc "SELECT pg_get_wal_replay_pause_state() = 'paused'" 2>/dev/null)" = t ]; do
    [ "$(docker inspect -f '{{.State.Running}}' "$name" 2>/dev/null)" = true ] || failed log_ends_too_early
    [ $(($(date +%s) - begun)) -lt $((${BACKUP_DRILL_MINUTES:-240} * 60)) ] || failed took_too_long
    sleep 2
done
back=$(($(date +%s) - begun))

# shellcheck disable=SC2086 # the arguments are meant to be split
proof=$(docker run --rm --name "$name-check" --network "$name" -v "$BACKUP_FILES:/copies:ro" -e BACKUP_ROOT=/copies -e DB_HOST="$name" -e DB_PORT=5432 -e DB_DATABASE="$BACKUP_DB_NAME" \
    -e CACHE_STORE=array -e SESSION_DRIVER=array -e QUEUE_CONNECTION=null -e MAIL_MAILER=array -e BROADCAST_CONNECTION=null $BACKUP_CHECK_ARGS restore:check "$drill" | tail -1)
case $proof in
    '{"problems"'*) app backup:end "$id" --proof="{\"seconds\":$back,${proof#\{}" || failed proof_refused ;;
    *) failed check_broke ;;
esac
clean
case $proof in '{"problems":[]'*) say "restored $label in $back seconds, all of it is there" ;; *) say "restored $label, and something is wrong: $proof" >&2; exit 1 ;; esac
