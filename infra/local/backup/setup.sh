#!/bin/sh
# Once, after the database was started with its running log kept (README.md): makes the store and shows that the log arrives there.
. "$(dirname "$0")/common.sh"
in_db pgbackrest --stanza=dorodi stanza-create && in_db pgbackrest --stanza=dorodi check && say 'the running log arrives in the store'
