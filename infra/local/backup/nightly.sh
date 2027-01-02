#!/bin/sh
# Every night, started by the machine and not by the app: the copy of the database, and on its day the restore that proves it (plan-WP-25
# decisions 1, 2 and 6). The app says what to do and writes down what became of it; it never sees the key.
. "$(dirname "$0")/common.sh"
here=$(dirname "$0")

run=$(app backup:begin database) || { say 'the app did not start a run' >&2; exit 1; }
id=$(value "$run" id)
case $(value "$run" kind) in db_full) type=full ;; db_diff) type=diff ;; *) say 'the app gave no kind' >&2; exit 1 ;; esac

if ! in_db pgbackrest --stanza=dorodi --type="$type" --repo1-retention-full="$(value "$run" expire_days)" backup; then
    app backup:end "$id" --failed=copy_failed
    exit 1
fi
info=$(in_db pgbackrest --stanza=dorodi --output=json info)
label=$(printf '%s' "$info" | grep -o '"label":"[^"]*"' | tail -1 | cut -d'"' -f4)
size=$(printf '%s' "$info" | grep -o '"repository":{[^}]*}' | tail -1 | sed -n 's/.*"delta":\([0-9]*\).*/\1/p')
[ -n "$label" ] || { app backup:end "$id" --failed=no_label; exit 1; }
# Here the app counts its tables at one place of the log; `check` then waits until the log has arrived in the store up to there.
app backup:end "$id" --label="$label" --size="${size:-0}" || exit 1
in_db pgbackrest --stanza=dorodi check || { say 'the running log does not arrive in the store' >&2; exit 1; }
say "$type copy $label"

exec sh "$here/drill.sh"
