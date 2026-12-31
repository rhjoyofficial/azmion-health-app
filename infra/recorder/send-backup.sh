#!/bin/sh
# send-backup.sh: stands beside each recorder (plan-WP-16 decision 27). When the store did not answer, the recorder leaves the clear file of a
# piece in /backup. Every minute this puts what lies there into the store under the same name, and deletes it only after the store said yes.
# Its key can only write. Our server finds the file by its name (BringBackupInJob); a file that is sent twice is sealed once.
# It runs only in its own container, where /backup is a volume it shares with the recorder and nothing else of the machine is seen.
# From the environment: STORE_URL, STORE_BUCKET, STORE_REGION, STORE_KEY, STORE_SECRET. `once` as argument: one round, for tests.
set -u
# The recorder is another user and must be able to write into the fresh volume.
chmod 0777 /backup

send() {
    # The key goes in through stdin: arguments can be read in the list of processes.
    printf 'user = "%s:%s"\n' "$STORE_KEY" "$STORE_SECRET" | curl -K - -fsS -o /dev/null --connect-timeout 5 --max-time 300 \
        --aws-sigv4 "aws:amz:$STORE_REGION:s3" -T "$1" "$STORE_URL/$STORE_BUCKET/${1#/backup/}"
}

round() {
    # A minute old: the recorder is still writing into a younger one. Only pieces, by the name our server gave them.
    find /backup/pieces -type f -mmin +"${WAIT_MINUTES:-1}" 2>/dev/null | while IFS= read -r file; do
        if send "$file"; then
            echo "sent ${file#/backup/}"
            unlink "$file"
        else
            echo "not sent, stays here: ${file#/backup/}" >&2
        fi
    done
    date +%s > /tmp/last-round
}

if [ "${1:-}" = once ]; then
    round
    exit 0
fi
while true; do
    round
    sleep 60 &
    wait $!
done
