# Plan WP-25: keep, delete, restore, watch

**Status: ACCEPTED 29 Dec 2026 (Joy: accept plans 19, 20, 21, 22, 24 and 25 now with your recommended defaults).** The owner's word came before this text was finished; main reads it before the build starts.

Tier T2 (health data, deletion that cannot be undone, access). Written 29/12/2026 against commit `a75825170`. Local only: nothing here deploys anything. Numbers in brackets are decisions of this plan.

Sources: `requirements.md`, `build-readiness.md`, `spec/01` to `spec/06`, the code of today, the accepted plans WP-07 to WP-18 and WP-23.

## What you get

**The data can come back.** Database and files are copied every night, sealed, and the database also every few minutes. Every week the machine restores a copy by itself, counts, opens a sample of it, and shows the result. A backup that was never restored is only a hope.

**The data goes when its time is over.** One nightly job deletes what is past its years, writes down each deletion, and stops at a legal hold. What was deleted stays deleted, even after a restore.

**Somebody hears it when something stops.** Web, API, call server, AI service, database, store, queues: checked every minute, and a phone rings within 5 minutes, also when the whole server is dead.

**Misuse is seen.** Many accounts on one phone, repeated refunds, coupon tricks, floods of codes land in one list for a person to decide. A family on one phone is not in it. No rule locks anybody by itself.

### Main way first

| Part | What | Needs first |
|---|---|---|
| **25a, the main way** | backups and restore proof, the outside deletion log, monitoring with alarm, pages AD-58 and AD-59 | nothing for backups; the call to a phone needs 15b (alarm phones). Until then the alarm is a mail and a red page |
| **25b** | the nightly deletion with every rule that comes due in the first two years, the whole health record, staff and doctor logins; fraud list | 25a, 16b, 18b |
| **25c** | security headers and content policy, virus scanner, files for the real server, runbooks | 25a; the policy before the first real patient |
| **later in 25** | rules that come due after 5 and 7 years (7) | their tables |

## Requirements and where each is built

| Id | What | Part | Proof |
|---|---|---|---|
| FR-FND-06 | backup on a schedule, prove a restore | 25a | `RestoreProofTest`, a drill on real containers |
| FR-FND-07, NFR-05 | uptime watched, alarm within 5 minutes | 25a | `ServiceAlarmTest`, a drill that stops each service |
| FR-FND-09, NFR-09 | delete after the time, with a log | 25b | `RetentionTest` with a test clock |
| FR-FND-12 | fraud signals, family excluded | 25b | `FraudRulesTest` |
| FR-ACC-11 (rest) | rights of logins without a person: staff, doctors, partners | 25b | `StaffDataRightsTest` |
| BR-07 | 5 years, replay 7 days | rule by WP-16; watched here | AD-58 |
| CR-22 | virus scanner | 25c | `ScanTest` |

**Not in WP-25:** the pages for export, correction and deletion by a patient (built by WP-08); deletion of recordings (WP-16, decision 29) and of messages (WP-15a, `messages:end-old`); the deploy itself, which happens on the owner's word.

## What is there already and used again

- **Tables:** `backup_runs`, `service_checks`, `deletion_logs` (append-only), `fraud_signals`, `legal_holds`.
- **Rights:** `foundation.backups.read_status` (ADM), `foundation.service_status.read` (OPS, ADM), `foundation.fraud.work` (ADM; FIN only refund and coupon signals). One new right, a departure decided on 31 Dec: `foundation.retention.release` (ADM only, frozen both ways in `ProtectedPermissions`). A right called "read status" must not start a deletion that cannot be undone: whoever gets it later only to look could delete.
- **Data rights (WP-08):** `PersonDataMap` (every column that points at a person, with its rule), `PersonDataSection`, `UserDataSection`, `ErasureRun`, `LegalHolds`, `EraseAccount`, `HealthRecordYears`, `TombstoneLogin`.
- **Jobs with a rule of their own:** `PurgeIntakeAfterYearsJob`, `PruneAuthRecords`, `PruneExportsJob`, `PurgeDeletedVaultFilesJob`, `PruneRejectedApplicationsJob`; later `EndOldAiWords` (WP-20) and `EndOldTalks` (WP-21), which delete by themselves and get only a health line here.
- **Settings:** 35 keys `retention.*`, `fraud.max_accounts_per_device` (8), `refunds.signal_count`.
- **Health:** `HealthCheck`, `HealthReport`, `/api/v1/health` and twelve checks (database, cache, store, queue, call server, night of the money, files without a row, and so on). Nobody is told when one is red.
- **Fraud:** `RaiseFraudSignal`, `WatchRepeatedRefunds` (WP-13). **Audit:** daily seals, `audit:verify-seals`. **Alarm:** the alarm phones of WP-15b (planned, not built yet).

## Two things the spec asks for that cannot be built as written

1. **"Object lock" and "bucket versioning" do not exist in Garage,** our file store (its own compatibility page: versioning missing, object lock missing, bucket policies missing). So the write-once log of RT-34 and the versioned buckets of spec/03 8.8 need another way: decisions 3 and 5.
2. **`deletion_logs.shipped_at` can never be filled.** The table refuses every UPDATE. Tried: "append-only table deletion_logs: UPDATE refused". A table of its own says what was sent (below).

## Database first

One migration per part, numbers `025000` and up.

| Table | Change |
|---|---|
| `backup_runs` | kinds `db_full`, `db_diff`, `files_copy`, `restore_drill` (old names mapped); NEW `label`, `data_until`, `proof jsonb` (what the drill checked), `acknowledged_by`, `acknowledged_at`. Unique: one `running` row per kind |
| `deletion_shipments` NEW | `id`, `day` UNIQUE, `rows`, `last_log_id`, `sha256`, `previous_sha256`, `sent_at`, `target`. Append-only. Each day carries the hash of the day before: a missing or changed day is seen |
| `deletion_logs` | `shipped_at` is dropped (always empty). NEW index (`person_id`, `deleted_at`), (`job_run_id`) |
| `service_checks` | the fixed list of names becomes a format rule, because the modules bring checks of their own; partition by month is not needed at 30 days |
| `service_alarms` NEW | `service`, `since`, `last_seen`, `sent_at`, `ended_at`, `acknowledged_by`, `note`. Unique: one open alarm per service |
| `fraud_signals` | NEW `times`, `last_at`, `decided_note`, `quiet_until`. Unique: one open signal per (`signal`, `subject_type`, `subject_id`); index (`signal`, `created_at`) |
| `retention_runs` NEW | `rule`, `started_at`, `finished_at`, `status` (`counted`, `running`, `done`, `stopped`, `failed`), `due`, `deleted`, `files`, `held`, `reason`. Index (`rule`, `started_at`) |

**Way back:** new tables are dropped, the check lists go back only when no row uses a new name. A deletion has no way back except the backup; hence the brake (9).

### Tried on databases of my own

| Tried | Result |
|---|---|
| UPDATE of `shipped_at` | refused |
| a month of an append-only table: DELETE; detach and drop the month | refused; works, 0 rows left |
| the same signal from two sessions at once, with the unique index and `ON CONFLICT DO UPDATE` | one row |
| dump and restore of the schema with 500,001 rows in one table | 8 seconds; same count, same checksum over all ids |

Not tried: pgBackRest itself, the scanner, a restore at real size.

## Decisions

**Backups**

1. **Database: pgBackRest, 2.59.3 or newer.** Current docs: PostgreSQL 18 is supported, encryption happens on our side before anything is written, version 2.60.1 is current. Versions before 2.59.3 could create weak keys without saying so (project notice of 04/10/2026), so the image build stops below that version. Not `pg_dump` alone: with a nightly dump a crash at 23:00 loses a day of prescriptions and payments.
2. **Schedule (settings):** full copy every Sunday, difference every night, the running log of the database at the latest every 5 minutes. Goal: at most 5 minutes lost, back in 4 hours. Both are goals until the drill has measured them at real size.
3. **Files:** every night a job copies new objects to the second place. Our objects are never overwritten (each has an id of its own), so a copy that only adds is as good as versions. An object that disappeared here is removed from the second place after `backup.keep_days`. The sealed bytes are copied as they are. Not copied: `staging`, `replay-cache`, `exports`, the recorder's `intake` (plan WP-16), the cache for films (plan WP-23).
4. **Where: a second machine at another place** (default 1). pgBackRest seals on the machine where it runs, so it runs on our server and writes its sealed store there. The second machine fetches that store and the sealed files every 5 minutes with a login that can only read, keeps what it has until `backup.keep_days` even if it vanishes on our side, and lets our server in nowhere. So whoever takes over the server cannot delete the backups, and the second machine holds **no key**. Fetching while a backup is being written can give an unfinished set: it takes the finished sets first and marks a set as good only when every file of it has arrived. This way of fetching is the first thing group A tries.
5. **Keys** lie in neither copy: `APP_KEY`, the envelope keys, the key of the backup, the audit key. The owner keeps them on paper and in a password safe, at two places. **Without them every backup is worthless,** so the drill opens real files with the key set the owner has confirmed; the runbook asks for a check twice a year.
6. **The restore drill, weekly,** in a container without a network to the outside, on a database that is thrown away: restore the last copy → run no job, send no message → compare the row counts of all tables with the counts written at the moment of the copy → `audit:verify-seals` → the ledger adds up → decrypt 20 random columns and open 20 random files → write `proof` → drop everything. Any miss is an alarm. A drill older than 8 days is red. The weekly drill uses the store on our server, because only there are the keys. That the copy on the second machine also opens is proven by hand: once before launch and then every three months, with the owner's keys (line on AD-59, red when overdue).

**Deletion after the time**

7. **One engine, rules by the modules.** `Core\DataRights\RetentionRule`: `key()`, `setting()`, `due()` (a count), `sweep(ErasureRun, limit)`. Each module registers its rules. `retention:run` works nightly at 02:00 in the order files, health record, contact data, login. A test reads the settings: **every `retention.*` key has one rule, or an existing job, or a line in the list "not yet" with the first date it can come due.** Nothing of ours is older than December 2026, so no rule of 5 years comes due before December 2031 and none of 7 years before December 2033. A health line goes red one year before such a date.

   | Built in 25b | Listed as "not yet" |
   |---|---|
   | devices and sign-ins, service checks, backup runs, call quality, video events, reports of videos, fraud signals (2 years), closed accounts (+1 year), the whole health record (5 years after the last activity) | complaints, support, reviews (through `SupportRetentionDoor`), incidents, quality, perks, operations, doctors who left, data rights requests; finance, consent, audit and access logs, deletion log |

   The health record is built now although it is due late, because FR-FND-09 is a "must" and the test clock can prove it.
8. **A legal hold is asked twice:** in the list and again under the lock of the person's row, as `PurgeIntakeAfterYearsJob` does. The person's row is written without a change, so a new booking or a new hold at the same second is seen.
9. **The brake.** Each rule first counts. If more is due than `retention.brake_rows` or than `retention.brake_percent` of the table, it deletes nothing, writes `stopped`, and alarms; an admin releases that one run with PIN and reason. Shortening any `retention.*` value takes a second person, and in the night after a change the rule only counts and deletes nothing. One wrong number in a setting must never empty the vault.
10. **Append-only tables** give up their rows in one way only: audit and access logs by whole months (detach, drop), after the day seals of that month are stored for good. Tables with rows per person use a door class of their own module that sets a flag for the transaction, like WP-15 and `auth_events`; an architecture test names the few classes that may.
11. **What stays without a name:** ledger, payments, consent and audit rows keep pointing at the tombstone (spec/03 9.1). The ledger is never deleted by us; what happens after 7 years is asked of the accountant before the first date.
12. **Logins without a person** (staff, doctors, partners): `StaffDataSection` exports `staff_profiles` and `staff_approvals`, empties `new_phone_enc`, and after `retention.operations.years` replaces the name by "former member of staff". The name of a doctor on a signed prescription stays.

**Deleted stays deleted**

13. **Every night the day's deletion log goes to the second place** as one file, with ids, kind, rule and time, without personal data, chained by hash. The second machine accepts a day once and never again. That replaces the object lock.
14. **After any restore the system stays shut** (`APP` in maintenance, workers stopped, nothing sent) until `restore:replay` has run:
    1. read the outside log from the moment of the backup on;
    2. for each person who was erased since: run the erasure again (the log says who, the sections know how; the log alone does not say which columns were emptied);
    3. run the retention rules;
    4. each id in the log with method `deleted` that is here again: through the owning section's `forget(table, ids)`;
    5. compare. Any id still there keeps the door shut and is named.
15. **A restore also forgets** withdrawn consents, removed shares, locked accounts and suspended doctors of the lost minutes. All sessions and tokens are ended, and the runbook makes the admin go through those lists of the last hour with the message log of the SMS company.

**Watching**

16. **`HealthProbeJob` every minute** writes one row per service. Three misses in a row open an alarm (default; 3 minutes), one good answer a minute for 3 minutes ends it. Requirement "within 5 minutes" and spec/01 "after 5 minutes" disagree; the requirement counts.
17. **The watcher outside.** A dead server cannot call for help. The second machine asks `/up` every minute and expects a sign of life of the scheduler and of the backup. It sends the alarm by its own way (SMS and mail), with its own credentials, and says only "Dorodi web does not answer".
18. **Alarms go to the alarm phones** of WP-15b, once, then again every 30 minutes until somebody acknowledges on AD-59. At night too: a call server that is down at 03:00 is a patient without a doctor.
19. **What is red:** every `HealthCheck` of the modules, plus: age of the oldest job per queue, free room and days until the disk is full, certificate shorter than 14 days for every address ever printed on a prescription (plan WP-17, decision 31), last backup, last drill, last deletion run, last seal of the audit, clock of the server.
20. **Logs and reports of errors** hold no health data, phone or name; kept 30 days. No outside service gets them.

**Fraud**

21. **Four rules, one list, no automatic lock.**

    | Signal | When | Note |
    |---|---|---|
    | `many_accounts_one_device` | more than `fraud.max_accounts_per_device` **households** on one device | a household is a family group, or an account without one. Three adults of one family count as one |
    | `repeated_refunds` | exists (WP-13) | |
    | `coupon_abuse` | the same coupon or invite reward tried again from one device or phone inside `fraud.rewards_per_device_days` | the perk rules of WP-14 refuse it already; here a person sees the pattern |
    | `otp_flood` | more codes than `fraud.codes_per_day` for one number or network in a day | hits our SMS bill |
22. **The device mark is a hint, not proof.** It is the hash of a number our page or app keeps on the device: whoever clears the browser gets a new one, so it catches the careless and not the clever. And a health worker's phone serves a village. So: devices of staff, partners and health workers are left out, the score is low, and the text on the page says so.
23. **Deciding:** "nothing wrong" (quiet for `fraud.quiet_days`, unless the count grows by half) or "confirmed" with a note. Confirmed does nothing by itself; locking stays the existing Action with its own right. A person's own export does not show an open signal (map: "fraud review evidence").

**House rules (25c)**

24. **Content policy** on every page: own scripts only, a mark per answer for inline ones, `media-src 'self'`, the worker and `blob:` of pdf.js, the socket and the call server, no outside address. First one week in "report only", then strict. On the public site the ETag is counted before the mark goes in, else no page is ever served from a cache (plan WP-10). Also HSTS, `nosniff`, `Referrer-Policy`, camera and microphone only on call pages, `noindex` on the signed-in sides through a middleware of its own.
25. **Virus scanner** (ClamAV, own container, no network except for its updates): doctor documents and kept original PDFs. Not scanned yet = not handed out. Scanner down = files wait, nothing passes, health line red. Memory need and current version are looked up at build time.
26. **Files for the real server** in `infra/server/`: a password on the app's Valkey, encrypted disk, call traffic on port 443 sorted by name, own network and Valkey for calls, size limits in front, `RECORDINGS_WORKERS`, monthly image builds. Tried on a PC; used on a server only on the owner's word.
27. **Runbooks, one page each:** restore; lost keys; server dead; data breach (whom to tell, with a target of 72 hours as in spec/03 P9, form to be confirmed by the lawyer); bring an admin back; change the secret of the call server; old addresses on papers.

## Settings (nothing of the business in the code)

`backup.keep_days` 35 · `backup.full_weekday` Sunday · `backup.drill_weekday` Tuesday · `backup.goal_minutes_lost` 5 · `backup.hand_drill_months` 3 · `monitoring.misses` 3 · `monitoring.repeat_minutes` 30 · `monitoring.disk_days` 14 · `monitoring.certificate_days` 14 · `retention.brake_rows` 5,000 · `retention.brake_percent` 2 · `retention.service_checks.days` 30 · `fraud.codes_per_day` 20 · `fraud.quiet_days` 90. The existing `retention.*` keys get `SECOND_PERSON` for a shorter value. Addresses of the second machine, keys and passwords are environment values, never settings.

## Pages and routes: who may call each one (deny by default)

| Route | Right | |
|---|---|---|
| GET `/admin/system` (AD-59) | `foundation.service_status.read`; the backup part only with `foundation.backups.read_status` | states: all well; one red; alarm open; no data yet; last drill too old |
| POST `/admin/system/alarms/{alarm}/acknowledge` | `foundation.service_status.read` | note |
| POST `/admin/system/backups/{run}/acknowledge` | `foundation.backups.read_status` | failed ones only |
| GET `/admin/deletions` (AD-58) | `foundation.backups.read_status` | filter by kind, rule, day; ids only, no names; what is due next night |
| POST `/admin/deletions/runs/{run}/release` | `foundation.retention.release`, PIN + reason (route and Action) | a braked run; the button shows only with this right |
| GET `/admin/fraud`, `/{signal}`; POST `/{signal}/decide` (page beside AD-59, new id by the lead) | `foundation.fraud.work`; finance sees two kinds, others are 404 | names only on the detail page, opening is audited |

There is **no button** for "back up now", "restore" or "delete now". Those are commands on the server: `backup:run`, `restore:drill`, `restore:replay`, `retention:run --count`. The API gets nothing except `/health` as today.

## Locks and what happens at once

| At once | What happens |
|---|---|
| deletion and a new booking, or a new hold, of the same person | both write the person's row; the later one looks again and stops |
| deletion and the patient's own erasure | the same row; the second finds nothing |
| deletion of a file and the backup copying it | the copy may hold it until `keep_days`; the outside log names it |
| two nightly runs (server restarted) | one `running` row per rule; a run without a sign for 2 hours is ended and taken up again |
| drill while a backup runs | the drill takes the last finished one |
| two jobs raise the same signal | unique index, one row, `times` + 1 (tried) |
| two admins release the same braked run | the state changes once, the other sees 409 |

Order of locks: person, login, then the rows of the module, file rows last. Batches of 200, each its own transaction, so nobody waits long. File bytes go after the commit.

## Security

- **Who sees what:** the second machine has a login that can only read the sealed copies. The app's database user cannot detach log months; a user for upkeep can. Pages show ids, no names.
- **Limits:** `rate_limits` of the admin side; acknowledging and deciding 60 an hour.
- **Audit:** release of a braked run, change of a retention value, decision on a signal, opening a signal, acknowledgement, start and end of a restore.
- **Personal data map:** the three staff rows of WP-25 become `implemented`; `fraud_signals` gets its deletion after 2 years; new tables hold no person except `service_alarms.acknowledged_by` and `backup_runs.acknowledged_by`.
- **Export and erasure:** staff through `StaffDataSection`. An erased patient may live on in sealed backups for up to `backup.keep_days`; the answer to a deletion says so in plain words.

## Who can work at the same time

Lead first: migration, settings, `RetentionRule`, empty routes, page types.

| Group | Files |
|---|---|
| **A backups** | `infra/local/backup/*`, `infra/local/postgres/Dockerfile`, `Foundation/Actions/Backups/*`, `Console/{BackupRun,RestoreDrill,RestoreReplay}`, `deletion_shipments` |
| **B watching** | `Core/Health/*`, `Foundation/Jobs/HealthProbeJob`, `infra/server/watcher/*`, `pages/admin/system/*` |
| **C deletion** (25b) | `Core/DataRights/Retention*`, one rule class per module, `StaffDataSection`, `pages/admin/deletions/*` |
| **D fraud** (25b) | `Foundation/{Actions,Jobs}/Fraud/*`, `pages/admin/fraud/*` |
| **E house rules** (25c) | `Http/Middleware/*`, `infra/{server,local/scanner}/*`, runbooks |

**Trials of A run in a PostgreSQL container of their own.** Keeping the running log needs a restart of the database, and the shared one is in use by the owner and other groups.

## Tests that prove it

- `RestoreProofTest` + drill: fill, back up, change, restore; counts equal; a changed audit row, a missing file and a wrong key each turn the drill red.
- `ReplayTest`: back up, erase a person, restore, replay: the person is gone again; with a gap in the outside log the door stays shut.
- `RetentionTest`: for each rule a row one day before and one day after its time, with and without a hold; the settings test of (7).
- `RetentionBrakeTest`: 5 years changed to 0 deletes nothing.
- `RetentionRaceTest`: every line of "at once" with two connections.
- `ServiceAlarmTest`: 2 misses no alarm, 3 one alarm, repeated, ended. Drill: stop web, call server, database, queue one after the other and the whole set; time until the message, measured from the outside.
- `FraudRulesTest`: 3 adults of one family on one phone: nothing. 9 strangers: one signal. A health worker's phone: nothing.
- `SecurityHeadersTest`; browser run through call, vault PDF, films and payment with the strict policy.
- `ScanTest` with the harmless EICAR test file.
- Rights: every route with every role.

## When we grow

| | Now | At 10 times | At 100 times |
|---|---|---|---|
| Database copy | full weekly | the same, more workers | copy from a standby server, which also shortens the time to come back |
| Files copy | a list of new objects from the table `files`, never a listing of the bucket | the same | store with copies at two places |
| Restore drill | whole | whole, on a machine of its own | database whole, files as a sample |
| Nightly deletion | minutes | batches through the night | per rule its own worker; big tables by month |
| `service_checks` | about 30 services x 1,440 a day x 30 days = 1.3 million rows | the same | hourly sums after a week |
| `deletion_logs` | small | one row per deleted thing: watch it | by month |
| Fraud rules | one query a night over the index on the device mark | the same | only devices seen today |

## Risks

- **No second machine yet.** Until the owner has one, copies lie on the same PC in another folder. That proves the way, not the safety. No real patient before.
- **Law:** where copies of health data may lie, how long records must be kept and the rules for telling of a breach were not checked by me. A quick search confirmed neither a 72 hour rule nor rules for health data.
- **A restore at real size** has not been measured; 4 hours is a goal.
- **More work than the "M"** in `build-readiness.md`, because six plans carried things here. Hence three parts.

## Where the documents disagree

| Point | A | B | Taken |
|---|---|---|---|
| Alarm | requirement: within 5 minutes | spec/01: after 5 minutes | within (16) |
| Write-once log | spec/03 RT-34: object lock | Garage has none | second machine, hash chain (13) |
| Retention of closed chats of the helper | spec/03: 1 year | settings: 5 years when danger was seen | settings |
| Fraud page | FR-FND-12 names a queue | spec/06 has no screen id | new id by the lead |
| Doctors' data after leaving | plan WP-11 gives the sweep here | first possible December 2031 | list "not yet" with a red line a year before |

**Changes to the spec this plan carries (for the lead to number):** the columns and tables above; RT-34 without object lock; the outside watcher; the brake; a screen id for fraud; `shipped_at` dropped.

## Defaults taken (accepted by the owner in advance)

1. **Where the second copy lies:** on a second machine of ours, at another place and another company than the main server, sealed, without a key.
2. **How long copies are kept:** 35 days. So a deleted patient can live on in a sealed copy for up to 35 days, and we say so.
3. **Who is called at night:** the alarm phones of the office, at any hour, every 30 minutes until somebody answers.

All three are settings or environment values and do not stop the build. A second machine costs money: the owner chooses and buys it before launch.

## Before real people use it (does not stop the build)

- [ ] Owner: second machine; keys written down at two places; who holds the alarm phones.
- [ ] Lawyer: place of the copies, years, breach notice.
- [ ] Accountant: what happens to the books after 7 years.
- [ ] One full drill on the real server, with the owner watching.

**Not checked:** the law; pgBackRest and ClamAV were read about or named, not run; no test of the application was run for this plan.

## Review as an attacker

| # | Finding | Weight | Answer |
|---|---|---|---|
| B1 | Someone takes the server and deletes the backups as well | HIGH | 4: the second machine fetches, no way in |
| B2 | Keys are lost, all copies are worthless; or they lie beside the copies | HIGH | 5, 6: drill opens real files |
| B3 | A restore brings deleted patients back | HIGH | 13, 14: door shut until replay is clean |
| B4 | One wrong setting empties the vault at night | HIGH | 9: brake, second person, first night only counts |
| B5 | The spec's write-once store does not exist in Garage | HIGH | 3, 13 |
| B6 | Deletion while a court case or complaint runs | HIGH | 8 |
| B7 | Whole server dead, so the alarm is dead too | HIGH | 17 |
| B8 | The drill sends real SMS or starts real payments from the restored data | HIGH | 6: no network, no workers |
| B9 | Weak keys from an old pgBackRest | HIGH | 1: version checked in the build |
| B10 | A restore gives a locked account or an old share back | MEDIUM | 15 |
| B11 | Family or a health worker marked as fraud | MEDIUM | 21, 22 |
| B12 | Staff looks people up on the fraud page | MEDIUM | names only on opening, audited |
| B13 | The strict policy breaks calls or the vault on launch day | MEDIUM | 24: report only first, browser run |
| B14 | Alarms all day, nobody listens any more | MEDIUM | 3 misses, one alarm per service |
| B15 | Backup log says "ok", the file is empty | MEDIUM | counts and checksums from the drill, not from the backup job |
| B16 | Scanner down, unscanned files pass | MEDIUM | 25: they wait |
| B17 | A rule for later years is forgotten | MEDIUM | 7: test and red line a year before |

## As built, 25b, the health record, 1 Jan

- **Activity** is an entry in the record, work of a doctor, and a look by the person, the family or a doctor. A look of the office, a job, a copy and a sign-in are none. A record with something open (booking, consult, order, complaint, payment, request, hold) is never due. A chat with the AI helper keeps the record until `EndOldTalksJob` has ended that chat.
- **A child:** the years count from the 18th birthday at the earliest. An erased child keeps the day it comes of age (`persons.of_age_on`) and no birth date. `PurgeIntakeAfterYearsJob` and the rule for messages of a call are gone: one clock for the whole record.
- **The looks need the access log**, so `retention.access_logs.years` cannot be set shorter than the years of the record; such a value is refused.
- **One person, one transaction,** behind the lock of the person. It locks rows, no table. Measured on the PC of the build with 200,001 people: the count 5.6 s; the end of a record with 2,000 values and 300 papers 4.8 s, the search for it included; its 304 files 4.9 s, each in a transaction of its own after the record, behind the lock of the person, with the hold and the names asked once more.
- **The door in the database** (`health_record_may_end`): the flag of this transaction, five years written there, no hold. One class may set the flag (`DoctorDoorsTest`). Through it a signed row is deleted, or emptied whole; a signed line keeps what was signed.
- **A paper that an order names** stays as long as the order, emptied; the rule for orders takes both (in the list "not yet").
- **The check of the seals** (`prescriptions:verify`) excuses a signed paper that is gone or emptied only when the list outside is five years old, less seven days because a paper comes into a list some nights after it was signed; when a night of this rule has a line for it that fits; and when an emptied one still has the hashes of the list. It names how many ended since the last list.
- **A replay after a restore** is not stopped by the brake as long as no more is due than the log outside names; one more, and a person has to look. `ReplayTest` proves it; in `infra/local/backup/try.sh` the database is new, so every rule only counts there.
- **Not built:** a notice to the patient before the record ends. The owner is asked (first possible date December 2031).

## As built, 25b, the small rules and the logins without a person, 1 Jan

- **Who left** (staff, partners) goes `retention.operations.years` after the last role or the last place at a partner ended: the name, and with it phone, mail and PIN, in one step. `retention.accounts.years_after_close` does not apply: no account can be closed without a request of deletion (the database refuses it), and that request ends it within days. Doctors who left stay in the list "not yet"; their name on signed papers stays in any case.
- **The places at a partner** go with their login, or years after they ended when the login still works elsewhere. Not after the login: once its number is gone, nobody could find the hold by that number any more.
- **One question for every hold:** `HeldPeople`. It is yes for the person, for their login, and for a login with the same number, because a doctor, a staff member or a partner can be the patient under the hold. Who asks locks the people first, in the order of their ids. Asked for: places, devices, sign-ins and tickets, looks at recordings, signs of misuse, reports of videos, payout accounts, the logins themselves.
- **Not asked for, and why:** codes sent by SMS (a secret of minutes, kept as a hash; that one was asked for stands in the sign-ins), sessions of the web and tokens of the apps (they end with the sign-out and say nothing about the past), service checks and backup runs (no person in them), views of videos (never written with a person).
- **An incident** goes with its lines its years after it was closed, one at a time through `IncidentRetentionDoor`; one that is open, or was opened again, never. **The session of a health worker** goes the years of operations after it ended. A hold on the patient, on who reported it or on who helped keeps both.
- **A sign of misuse** goes years after it was last seen or decided, whichever is later. One that nobody has decided stays and is counted in the total (main, 1 Jan).
- **The replay after a restore** asks who waits again after the others went, as long as somebody went. So a family goes child by child and the last adult at the end, whatever order the log has. Who still waits then keeps the door shut (runbook, step 7).
- **A last notice that failed three times** for a deletion after a restore: an admin sends it again with a reason and a step-up (`deletion.resumed` in the audit). Nobody can undo such a deletion, so there is no other button.

## As built, 25a-2 (backups and the way back), 31 Dec

Runbook and proof: `infra/local/backup/README.md` and `try.sh` (its own containers on a PC, with the app's schema and sample data). Different from above, and why:

- **Settings:** `retention.backups.days` (35, never below 14) instead of `backup.keep_days`, so the rules for shorter times hold for it too; `backup.full_weekday`, `backup.drill_weekday`.
- **Commands:** the app never holds the key of the copies. A script on the server makes them and asks the app at both ends: `backup:begin`, `backup:end`, `backup:files`, `restore:check`, `restore:door`, `restore:replay`.
- **13, the list of deletions goes out every hour,** not every night, and also when nothing was deleted: else a lost file looks like a quiet hour. `deletion_shipments` has `number`, `until`, `rows`, both hashes and `timeline` (the line of the running log).
- **14, what a replay does with a line.** `tombstoned`: the module that writes such lines does it again (`Core\DataRights\ErasesAgain`: people, applications of doctors; the login is Foundation's own), only for the rules it names. A profile that moved into another account is no deletion: it is reported to be done by hand. Afterwards every buried record is looked at; one that still stands keeps the door shut, and nobody can confirm it away. `anonymised`: done again with its person or by the jobs; what has no new line in the log is counted as `emptied`. `deleted`: the jobs, then a look at every id.
- **14, `waiting`:** something of theirs is open in the copy, and nobody can close it while the app is shut. They stay switched off as before the erasure (or are switched off again when an admin opens), and the ordinary run erases them later. An admin may confirm this. An acceptance the copy does not know is given anew by that admin: the database wants somebody who said yes and at least 14 days, so the wait begins again, with one text about the new last day. That request has an origin of its own (`restore`, migration 025020): nobody asked for it, so nobody's right to ask can be lost, nobody can press Keep or take it back, a sign-in answers as for a deleted account, and nobody has to be left in the family. A request that was open in the copy is closed for it. One that was accepted in the copy already gets this origin too (audit `deletion.restored`, once) and keeps its days. **An application** goes again whatever its review status: from `applied` and `under_review` it is sent back to the applicant first, in the same transaction, because the database erases none that is with the reviewers.
- **14, what stays keeps what hangs on it.** The night buries many applications in one run. When one of them is held or breaks, its login, its papers and its files stay with it (`ErasesAgain::hangsOn()`), and all others of that run go. No line that says "gone" is written for anything that still stands. Before any file goes the legal hold is asked.
- **The files of `deletion-log/` are never removed.** The door wants every one from number 1 on.
- **Until when is everything known?** Only the list outside answers that. The audit trail does not count: we write in it ourselves, also after the restore. How far the copy reaches is kept by the first replay and never moved.
- **The door** shuts for a gap, for a last file that is not ours, for a line it does not know, and for a database on a new line of its running log (every restore begins one), also when nothing outside is newer. A place that cannot be reached shuts nothing, is red, and lets no server start.
- **Who is told:** every active admin by a notice, at once, then once a day, and once when it is well again. Not the alarm phones: they stay for danger to a patient.
- **Not here, for group B:** `acknowledged_by`, `service_alarms`, the page AD-59, free room, the check that somebody restored by hand every three months.
- **Known limits:** public pictures and films of the health videos lie open in the copies, as they do on the site. On a PC the health line "backups" is red, because the development database keeps no running log. The door also shuts after a promotion or an upgrade of the database by hand; `restore:replay` settles it.

## As built, 25h (hardening of the database), 2 Jan

A security review asked what somebody can do who holds the account of the app (`infra/server/postgres/runtime-account.sql`). Four ways led around a lock; each has its test in `SmallAccountSchemaTest`, and the whole was tried once on an empty database made by the files of `infra/server/postgres`, signed in with the password of that account.

- **A table of one's own in front of ours.** With an empty temporary table `roles` the guard of the admin role let every right go. Each function that reads a table now has its fixed place to look (`025050`). Cost of a message 118.6 to 125.3 microseconds, of an entry in the books with two lines 255.8 to 256.8; the audit log has no trigger when it is written.
- **Doors by a setting.** Thirty guards open for sample people or the seeder when a session says so. They ask `owner_door_open()` now, which wants an owner of the table twice, as the account at work and as the one that signed in: a deletion that runs on into another table is done by the database as the owner (`025051`).
- **The words of other sessions.** `pg_read_all_stats` is gone. `writers_now()` gives one number (`025052`).
- **Tables that only seeders change:** `App\Core\Database\RuntimeAccount` has the list; the small account may only read them (`025053`).
- **The lists of seals** have a disk of their own, `seal_lists`: any S3 store with object lock. A list gets mode COMPLIANCE and the years of the audit log. What counts is the answer of the store: the deletion of the new list must be refused and its day must be kept, else the list is not written down as written. Tried on a PC against SeaweedFS 4.60 with a lock: neither the key of the app nor that of its keeper could delete a list, shorten its day or ask for a way round. Our own Garage takes the day without a word and lets the list go; both show in the health page as `the store does not lock`. Somebody with the key can still put a new version in front of a list: the locked one stays below it, and `prescriptions:verify` finds the difference.
- **current_schema()** is `pg_catalog` in a function with a fixed place. The one guard that asked it (`payments_assert_can_go_back`, before a rollback over money) says `public` now, and a test keeps the word out of later functions.
- **Known rest.** Nobody deletes the locked lists after their years; a rule of the store may do it. The doors that the app itself goes through stay open for its account: `person_erase`, `doctor_erase`, `doctor_left`, and the `*_retention` ones. The guards behind the retention doors ask for the age of the row and for a legal hold themselves; those of a doctor for the one doctor that is named and for `erased` or `left`; that of a person for the one person that is named, and it lets nothing but the reason of an intervention be emptied. Whoever holds the account can also write everything that the app writes.

**Gate:** accepted (status line). Main reads the plan, then 25a can start with the backups at once; FR-FND-07 is proven only when 15b is merged.
