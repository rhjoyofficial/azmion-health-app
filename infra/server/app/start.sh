#!/bin/sh
# Starts one part of the app: start.sh web | horizon | scheduler | reverb
# First it makes the quick copies of the settings and the routes of this version, then it asks the door (infra/local/backup/README.md):
# a database that came back from a copy serves nobody before `restore:replay` is through. Until then this container waits, and
# `docker exec ... php artisan` works in it. `dc run --rm app php artisan ...` does not come through here.
set -eu
part=${1:?which part}
cd /var/www/server
mkdir -p /run/dorodi/views
for what in config route event view; do php artisan "$what:cache" -q; done

told=
until php artisan restore:door --start; do
    [ -n "$told" ] || echo "start.sh: the door is shut or the database is away, $part waits (runbooks/restore.md)" >&2
    told=1
    sleep 10
done

case "$part" in
    web) exec docker-php-entrypoint apache2-foreground ;;
    horizon) exec php artisan horizon ;;
    # Starts `schedule:run` in every minute.
    scheduler) exec php artisan schedule:work ;;
    reverb) exec php artisan reverb:start --host=0.0.0.0 --port=8080 ;;
    *) echo "start.sh: no part called $part" >&2; exit 64 ;;
esac
