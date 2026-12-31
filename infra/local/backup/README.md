# Backups: how they are made, how we know they work, how we come back

Plan: `sdlc/0001-health-app-build/plan-WP-25.md`, decisions 1 to 6 and 13 to 15. So far everything here has run only on a PC, in containers of its own (`try.sh`). On the real server nothing of it runs yet; the steps for that are under "For the owner".

## What is copied

| What | When | By whom | Where |
|---|---|---|---|
| Database, whole or what changed | every night, whole once a week (`backup.full_weekday`) | pgBackRest in the container of the database, started by `nightly.sh` | store, sealed before it is written |
| Running log of the database | at the latest every 5 minutes when something was written | the database itself | the same store, sealed |
| Files (vault, papers, recordings, pictures, health videos) | every hour, only new ones | `backup:files` | folder of the copies, as they lie in our file store. Vault, papers and recordings are sealed there already; public pictures and health videos are open, as on the website |
| The list of what was deleted | every hour | `ShipDeletionLogJob` | folder of the copies, ids and times only |

Copies are kept `retention.backups.days` (35, never more). pgBackRest keeps one whole copy longer than it is told, so it is told 8 days less. Two things only take copies away: pgBackRest itself after those days, and `backup:files` for a file that was deleted that long ago. No other command here removes a copy.

## How we know that they work

Once a week (`backup.drill_weekday`) `drill.sh` restores the last copy into a new database that nobody can reach, compares the number of rows of every table with what was counted at the source, checks the audit seals and the ledger, opens 20 sealed columns and 20 copied files, and throws all of it away. The result stands in `backup_runs`. A copy that nobody has restored is not a backup.

The health line `backups` is red when the copy of the database is older than 26 hours or failed, the running log does not arrive, the files or the list of deletions are older than 3 hours, or the last restore is older than 8 days or found something. Every active admin gets a notice at once, then once a day, and one when it is well again.

**What nobody notices from inside:** when the whole app or the whole server is down, it cannot call for help. That takes a watcher on another machine.

## The key

One word in `pgbackrest.conf` seals the copies and opens them.

- **Without it every copy is worthless.** The same is true for `APP_KEY`, `AUDIT_HMAC_KEY`, `BLIND_INDEX_KEY`, `PIN_PEPPER_KEY` and the seal of the prescriptions: they open the columns and the files inside the copy.
- The owner keeps all of them on paper and in a password safe, at two places, and looks twice a year whether they can still be read.
- They never stand in git, in a log, in the settings, in the database, in the store of the copies or on the second machine.
- **The limit, in plain words:** pgBackRest seals with the same word that opens. So the word also lies on the server, in a file that only root and the database can read; the app cannot. Whoever becomes root on the server can read the copies there. The copies on the second machine are safe from them, because that machine fetches them itself and lets our server in nowhere.

## Coming back

Take your time with step 1. Nothing here writes over the old database.

1. **Shut the app:** `php artisan down`, stop the workers and the scheduler. Write down when the lost system took its last request. Not known exactly: the later time.
2. **Do not delete the old volume,** even when it looks broken.
3. **Bring the database back into a new volume:** `sh restore.sh dorodi_pgdata_new` for the very last state, or `sh restore.sh dorodi_pgdata_new "2027-01-15 14:05:00+06"` for the state at that time (somebody deleted something by mistake).
4. **Point the database at the new volume** and start only the database.
5. **Files:** if the file store is lost too, copy `files/<bucket>/` from the copies back into the buckets, as they are.
6. **Delete again what was deleted since:** `php artisan restore:replay --stopped-at=2027-01-15T14:05+06:00`. It erases people again who were erased after the copy, signs everybody out, and opens the app itself when nothing is left.
7. **It stays shut?** It prints what is left. A gap in the list of deletions, or a person who could not be erased, cannot be waved through. An hour that nobody knows about, a row that is still there or a person under a legal hold can: `--by=<mail of an admin> --reason="..."`, and it stands in the audit trail.
8. **Go through the lost time by hand:** who withdrew a consent, ended a share, locked an account; which doctor was suspended. The list of sent messages of the SMS company helps.
9. Start the workers and the scheduler, look at the health page, and have the next copy made at once: `sh nightly.sh`.

If somebody forgets step 6, the app shuts itself: `restore:door` looks every minute whether the list outside knows deletions that this database has never heard of.

## For the owner, before real patients

- [ ] A second machine at another place and another company. It fetches the store and the folder of the copies every few minutes with a login that can only read. Without it, a dead or stolen server takes the copies with it.
- [ ] Build the image (`docker build -t dorodi-postgres-backup:18.7 infra/local/backup`), write `pgbackrest.conf` and `backup.env` into a folder that only root can open, start the database with `archive_mode=on`, `archive_command=pgbackrest --stanza=dorodi archive-push %p`, `archive_timeout=300`, then `setup.sh` once.
- [ ] Give the app its folder of the copies (`BACKUP_ROOT`) on a volume of its own.
- [ ] Start `nightly.sh` every night with the timer of the machine, at a quiet hour. It reads its environment from `backup.env`.
- [ ] Let `php artisan restore:door` run before a web server or a worker starts; exit code 1 means it must not start.
- [ ] Keys written down at two places (see "The key").
- [ ] A watcher outside that asks `/up` every minute and calls by its own way.
- [ ] Once before launch, and then every three months: bring a copy from the second machine back by hand, with the keys from paper.
- [ ] One restore on the real server at real size, with a clock beside it. "Back in 4 hours" is a goal until then.

## For the lawyer

- A deleted patient stays in sealed copies for up to 35 days. The answer to a deletion and the privacy text have to say so.
- Where may the copies lie?

## Try it on a PC

`sh infra/local/backup/try.sh <volume with vendor>` runs the whole way in containers of its own, spoils one thing after the other, and throws everything away. It needs about 3 GB of memory and some minutes.
