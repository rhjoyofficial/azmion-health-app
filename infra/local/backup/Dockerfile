# PostgreSQL with the program that makes the sealed copies (plan-WP-25 decision 1). Not the image of the shared local database: this one
# is for a database whose running log is kept, on a server or in try.sh.
FROM postgres:18.7
RUN apt-get update && apt-get install -y --no-install-recommends pgbackrest && rm -rf /var/lib/apt/lists/*
# Older ones could make weak keys without saying so (their notice of 4 October 2026).
RUN dpkg --compare-versions "$(pgbackrest version | sed 's/[^0-9.]//g')" ge 2.59.3
# The volume of the copies is made with the owner of this folder.
RUN mkdir -p /repo && chown postgres:postgres /repo && chmod 0750 /repo
