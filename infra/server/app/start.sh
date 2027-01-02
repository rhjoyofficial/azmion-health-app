#!/bin/sh
# Starts one part of the app: start.sh web | horizon | scheduler | reverb | watch
# First it makes the quick copies of the settings and the routes of this version, then it asks the door (infra/local/backup/README.md):
# a database that came back from a copy serves nobody before `restore:replay` is through. Until then this container waits, and
# `docker exec ... php artisan` works in it. `dc run --rm app php artisan ...` does not come through here.
set -eu
part=${1:?which part}
cd /var/www/server
mkdir -p /run/dorodi/views
for what in config route event view; do php artisan "$what:cache" -q; done

# The watch over the services (runbooks/watch.md): a look every minute, each one a program of its own, so nothing of an old look is left. It
# does not wait at the door below: a database that is away is just what it has to tell. While the app is shut it looks at nothing.
# A look that is not through after 50 seconds hangs on a database that took the question and is silent.
if [ "$part" = watch ]; then
    trap 'exit 0' TERM INT
    while :; do
        sleep 60 &
        code=0
        timeout -k 5 50 php artisan services:watch -q || code=$?
        [ "$code" -ne 124 ] && [ "$code" -ne 137 ] || timeout -k 5 50 php artisan services:watch --stuck -q || true
        wait
    done
fi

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
