# Read by the scripts beside it. What they work on comes from the environment (backup.env.example), nothing of it is a secret.
set -u
: "${BACKUP_DB:?name of the container of the database}"
: "${BACKUP_IMAGE:?image of the database, see Dockerfile}"
: "${BACKUP_STORE:?volume or folder of the sealed copies}"
: "${BACKUP_CONF:?volume or folder with pgbackrest.conf, only root can open it}"
: "${BACKUP_FILES:?volume or folder of the copied files}"
: "${BACKUP_APP:?command that runs artisan of the living app}"
: "${BACKUP_CHECK_ARGS:?arguments of docker run for the container of the app that looks at a restored copy: --env-file, image, artisan}"
BACKUP_DB_USER=${BACKUP_DB_USER:-dorodi}
BACKUP_DB_NAME=${BACKUP_DB_NAME:-dorodi}
# Git Bash on Windows would turn /repo into a folder of the PC.
export MSYS_NO_PATHCONV=1
PGDATA_IN=/var/lib/postgresql/18/docker

say() { echo "$(date -u +%Y-%m-%dT%H:%M:%SZ) $*"; }
app() { $BACKUP_APP "$@"; }
# One value out of a line of JSON that our own command printed.
value() { printf '%s' "$1" | sed -n "s/.*\"$2\":\"\{0,1\}\([^\",}]*\)\"\{0,1\}.*/\1/p"; }
in_db() { docker exec -u postgres "$BACKUP_DB" "$@"; }

# restore_into <new volume> <options of pgbackrest restore...>: never into a volume that is there already, so never over a living database.
restore_into() {
    into=$1; shift
    if docker volume inspect "$into" >/dev/null 2>&1; then
        say "the volume $into is there already: a restore only goes into a new one" >&2
        return 1
    fi
    docker volume create "$into" >/dev/null || return 1
    docker run --rm --network none --user root -v "$into:/var/lib/postgresql" "$BACKUP_IMAGE" \
        sh -c "mkdir -p $PGDATA_IN && chown -R postgres:postgres /var/lib/postgresql && chmod 700 $PGDATA_IN" || return 1
    # The store is only read. The program wants a place for its lock, and /tmp of a container that ends is enough.
    docker run --rm --network none --user postgres -v "$into:/var/lib/postgresql" -v "$BACKUP_STORE:/repo:ro" -v "$BACKUP_CONF:/etc/pgbackrest:ro" \
        "$BACKUP_IMAGE" pgbackrest --stanza=dorodi --lock-path=/tmp "$@" restore
}
