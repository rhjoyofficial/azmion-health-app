#!/bin/sh
# After a loss: brings the database back into a NEW volume (README.md, "Coming back"). It never touches the volume of the old database, so
# nothing is lost by trying; the person at the keyboard points the database at the new volume afterwards. The app stays shut until
# `restore:replay` has deleted again what was deleted since.
# usage: restore.sh <name of the new volume> ["2027-01-15 14:05:00+06"]   without a time: to the very end of the log
. "$(dirname "$0")/common.sh"
[ -n "${1:-}" ] || { say 'say the name of the new volume' >&2; exit 1; }
if [ -n "${2:-}" ]; then restore_into "$1" --type=time --target="$2" --target-action=promote; else restore_into "$1"; fi || exit 1
say "the database lies in the volume $1. Next: README.md, \"Coming back\", step 4"
