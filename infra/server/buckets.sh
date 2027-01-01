#!/bin/sh
# Makes the buckets of the file store and the recorder's own key, which can write into one of them and read nothing. Once on a new server, after
# `dc up -d garage`; again at any time, it changes nothing that is there. It prints no secret.
#   sh infra/server/buckets.sh [/etc/dorodi/server.env] [dorodi]
set -eu
env=${1:-/etc/dorodi/server.env}; project=${2:-dorodi}
box=$project-garage-1
value() { sed -n "s/^$1=//p" "$env" | tail -1; }
garage() { docker exec "$box" /garage "$@" 2>/dev/null; }

app=$(value S3_ACCESS_KEY); key=$(value RECORDER_S3_KEY); intake=$(value RECORDER_BUCKET)
[ -n "$app" ] && [ -n "$key" ] && [ -n "$intake" ] || { echo "a key or the bucket of the recorder is missing in $env" >&2; exit 1; }
there=$(garage bucket list) || { echo "$box does not answer" >&2; exit 1; }
for name in vault clinical-docs recordings replay-cache staging exports public-media backups health-videos intake; do
    printf '%s\n' "$there" | grep -qw -- "dorodi-$name" || { garage bucket create "dorodi-$name" >/dev/null; echo "made dorodi-$name"; }
    garage bucket allow --read --write --owner "dorodi-$name" --key "$app" >/dev/null || { echo "no right for dorodi-$name" >&2; exit 1; }
done
garage key info "$key" >/dev/null || garage key import --yes -n recorder "$key" "$(value RECORDER_S3_SECRET)" >/dev/null
garage bucket allow --write "$intake" --key "$key" >/dev/null || { echo "no right for the recorder" >&2; exit 1; }
echo "ten buckets are there; the recorder may write into $intake"
