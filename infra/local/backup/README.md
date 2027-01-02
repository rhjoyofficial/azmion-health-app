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
7. **It stays shut?** It prints what is left.
   - `failed`: somebody who was erased and still stands here, and nobody knows why. Nobody can wave this through. The log of the app says what broke; a developer repairs it, then run the command again. (Has operations opened the deletion for them, then another admin than that one has to confirm.)
   - A gap in the list of deletions: the same. Bring the missing file back from the second place, then run it again.
   - `waiting`: somebody who was erased, and in the copy something of theirs is still open: an order that runs, money on its way, a booking. When an admin opens the app they are switched off, as before their erasure, and nobody sees them. The ordinary run erases them when that thing has ended. Look at them the next days: `/admin/data-requests`. A family that was erased goes child by child and the last adult at the end, whatever order the log has. So `last_adult` or `family_without_holder` here means that one of the others still waits: look at that one first. The word of an admin is not enough while the child of a last adult waits: nobody can be switched off before their child, so `failed` names the adult and the door stays shut. End the open thing of the child by hand, together with a developer, and run the replay again. Who was switched off in the copy already waits on with the days that were set. For somebody whose acceptance is not in the copy the wait begins anew, because the system gives nobody less than 14 days, and they get one text with the new last day. In both cases there is one text before the end, no sign-in, and nobody can keep the record or take the acceptance back.
   - `by_hand`: a profile that had moved into another account (`accounts.own_account_move`). It is no deletion. The move has to be made again; until then the family sees the record once more.
   - `emptied`: rows whose words were taken out after the copy and are here again, for example of a doctor who left. Do the step again (mark the doctor as left).
   - `held`, `left`, `broken`, `unknown_from`: a legal hold, rows that a job takes tonight, a job that broke, and the time nobody knows about.

   All but `failed` and a gap an admin may take on themselves: `--by=<mail of an admin> --reason="..."`. It stands in the audit trail.
8. **Go through the lost time by hand,** from `copy_until` to `stopped_at` in the answer of the command. Everything people ended in that time is back: a share that was taken back is open again, a consent that was withdrawn counts again, a caregiver who was removed can read again, a locked account or a suspended doctor is active again. With the running log these are at most 5 minutes; without it, it is everything since the copy, and **this list is not known to anybody**: say so to the admin who opens. The messages the SMS company sent help to find some of them.
9. Start the workers and the scheduler, look at the health page, and have the next copy made at once: `sh nightly.sh`.

If somebody forgets step 6, the app shuts itself. `restore:door` looks every minute, and knows two cases:

- **Shut, and every admin gets the notice:** the database goes on with a new line of its running log (it came back from a copy), the list outside knows deletions this database has never heard of, a file of the list is missing between others, or our last file is not as we wrote it.
  The database also goes on with a new line of its log when somebody promotes a second one or upgrades it by hand. Then the app shuts too, although nothing is lost; `restore:replay` settles it in a moment.
- **Not shut, but red on the health page and the same notice:** the place outside cannot be reached, or its folder is empty. A disk that is away for a moment must not close a clinic that works. But no server starts on it: `restore:door --start` says no then.

**Nothing ever removes a file of `deletion-log/`,** not after 35 days and not later: the door wants each of them, from number 1 on. They are small, one an hour, without a name in them. Whoever clears that folder shuts the app.

The notice by mail waits for the workers, and they stand still while the app is shut. So the watcher outside (below) is the one who really tells.

## For the owner, before real patients

- [ ] A second machine at another place and another company. It fetches the store and the folder of the copies every few minutes with a login that can only read. Without it, a dead or stolen server takes the copies with it.
- [ ] Build the image (`docker build -t dorodi-postgres-backup:18.7 infra/local/backup`), write `pgbackrest.conf` and `backup.env` into a folder that only root can open, start the database with `archive_mode=on`, `archive_command=pgbackrest --stanza=dorodi archive-push %p`, `archive_timeout=300`, then `setup.sh` once.
- [ ] Give the app its folder of the copies (`BACKUP_ROOT`) on a volume of its own.
- [ ] Start `nightly.sh` every night with the timer of the machine, at a quiet hour. It reads its environment from `backup.env`.
- [ ] Let `php artisan restore:door --start` run before a web server or a worker starts; exit code 1 means it must not start.
- [ ] Keys written down at two places (see "The key").
- [ ] A watcher outside that asks `/up` every minute and calls by its own way.
- [ ] Once before launch, and then every three months: bring a copy from the second machine back by hand, with the keys from paper.
- [ ] One restore on the real server at real size, with a clock beside it. "Back in 4 hours" is a goal until then.

## For the lawyer

- A deleted patient stays in sealed copies for up to 35 days. The answer to a deletion and the privacy text have to say so.
- Where may the copies lie?

## Try it on a PC

`sh infra/local/backup/try.sh <volume with vendor>` runs the whole way in containers of its own, spoils one thing after the other, and throws everything away. It needs about 3 GB of memory and some minutes.
