# Restore: the database comes back from a copy

**When:** data is lost or was destroyed by mistake, or the disk is broken. The server itself still works. It does not: [server-dead.md](server-dead.md).
**Time:** our goal is 4 hours. Nobody has measured it on the real server yet.
**You need:** the key of the copies, which lies in `/root/dorodi-backup/pgbackrest.conf` and on paper in the safe.

The long text behind this page, with every special case: `infra/local/backup/README.md`, "Coming back".

**First think.** One patient's record looks wrong? That is no restore. A restore takes everybody back to an earlier minute. Call the developer first.

## Steps

1. **Shut the app.** Write the time down, you need it in step 6. This is `stopped at`.

   ```sh
   art down --retry=60; dc stop horizon scheduler reverb; date +%Y-%m-%dT%H:%M%:z
   ```

   You should see `maintenance mode`, and the website says that we are back soon. `/up` still answers: it only says that the program runs.
2. **Keep the old volume.** Delete nothing, however broken it looks. `dc stop postgres`
3. **Is there room?** `df -h /var/lib/docker` must show more free space than the database is big.
4. **Bring it back into a new volume.** Choose one:

   ```sh
   set -a; . /root/dorodi-backup/backup.env; set +a
   sh infra/local/backup/restore.sh dorodi_pgdata_new                               # the very last state
   sh infra/local/backup/restore.sh dorodi_pgdata_new "2027-01-15 14:05:00+06"      # one minute before the mistake
   ```

   You should see `the database lies in the volume dorodi_pgdata_new`. It never writes over a volume that is there already.
5. **Point the database at it.** In `/etc/dorodi/server.env`: `PGDATA_VOLUME=dorodi_pgdata_new`, then `dc up -d postgres`, then `dc ps postgres` until it says `healthy`.
   - The accounts and their passwords come back too, as they were then. A password of the database that was changed since: change it again.
   - The copy is older than the last release? Then `dc run --rm owner php artisan migrate --force` first. Only `owner` may change tables.
6. **Delete again what was deleted since.** With the time of step 1:

   ```sh
   art restore:replay --stopped-at=2027-01-15T14:05+06:00
   ```

   It erases people again who had been erased, signs everybody out, and **opens the app itself** when nothing is left. All good? Go to step 8.
7. **The app stays shut.** The command says why:
   - `failed`, or a gap in the list of deletions: nobody can wave this through. Call the developer. A missing file of the list comes back from the second machine.
   - `waiting`: somebody was erased, but in the copy something of theirs is still open (an order, money, a booking). **A child with something open keeps the last adult of the family waiting, and then the door stays shut.** Look at the child first. End the open thing by hand together with the developer, then run step 6 again. This is a known gap: today the program cannot do it alone.
   - Everything else an admin may take on themselves: step 6 again with `--by=<mail of an admin> --reason="..."`. It stands in the audit trail.
8. **Go through the lost time by hand.** The answer of step 6 names `copy_until`. Everything people ended between that moment and step 1 is back: shares that were taken back, consents that were withdrawn, caregivers who were removed, accounts that were locked, doctors who were suspended. The list of messages at the SMS company helps to find them. Do this **before** the doctors start again.
9. **Start the rest:** `dc up -d`, then look at the health page. Everything is green but `backups`.
10. **Make a new copy at once:** `sh infra/local/backup/nightly.sh`. Then `backups` is green too.
11. Tell the owner: from when to when data is missing, and who has to be told.

## Never

- Never open with `art up` in the place of step 6. The scheduler shuts the app again within a minute, and in that minute erased people are back.
- Never delete a file in `deletion-log/`, not even an old one. The door of the app wants all of them.

## Tried

The whole way runs on a PC in containers of its own (`infra/local/backup/try.sh`, 31 December 2026), with a broken copy, a gap in the list and a wrong key. On 1 January 2027 on a PC: step 1, and that step 6 refuses while the app is open. Not tried: `PGDATA_VOLUME` and everything under `dc`, a real size, a real broken disk.
