# Plan: WP-24 Operations, finance and reports: dashboard, work desk, reports with files, incidents, audit log, health worker

- Change id: 0001-health-app-build, WP-24, tier T2 (reads build-readiness.md line 114; requirements.md FR-ADM-01, 08, 10, FR-BKG-14, BR-14, NFR-01, 02, 09; spec/01 to 08, RL-06, 11, 12, 14, 16, FL-35, 37; plan-WP-06 to 09, 12, 13, 15 to 19; the code at a75825170)
- Status: **ACCEPTED 29 Dec 2026** (Joy: accept plans 19, 20, 21, 22, 24 and 25 now with your recommended defaults). Given before this text was finished; main reads it before the build starts. Reviewed once by its own writer as an attacker (table at the end)
- Size: build-readiness says M. Here it is M to L, so **three pull requests**, main way first:
  - **24a, what is going on:** dashboard, one work desk, numbers of each day, four reports with files, reminder for the payout batch. Needs WP-13c and 15b; the numbers of calls need 16a, those of prescriptions 17a
  - **24b, incidents and the audit log:** the clinical incident log to its end, who did what, who looked at recordings. Needs WP-19c (its form) or builds that form itself
  - **24c, health worker:** look up by phone, code, register, book and join for a patient. Needs WP-12b and 16a. **It depends on nothing of 24a and 24b,** so it can be built beside them
- Code paths are under `apps/server` unless they say otherwise

## What you get at the end (plain words)

**The first page of the admin panel tells you how today goes.** Consults done and coming, how long people wait, money in and money back, complaints, and what is late. Each number opens the list it was counted from. Everybody sees only the tiles of their own work.

**One desk for what waits.** A single list of "somebody must do something": a complaint near its date, a consult without a signature, a refund that did not go out, a batch of doctors' money that is due, an emergency access nobody has looked at. Late ones on top. It only points; the work is done on the page that exists already.

**Four reports: consults, money, doctors, complaints.** Pick days, field, doctor, area. See the table, download it for Excel. The sum in the file is the sum on the page, always.

**Your approver sees sums, never people.** When a number is so small that one could guess who it is, "under 5" stands there.

**Incidents.** When something went wrong with a patient's care, anybody of the staff can report it. The medical lead looks into it, writes the cause and what was done, and closes it. Every step stays.

**Who did what.** A page over all changes: who, when, what. Nobody can change or delete it, you neither.

**Health worker.** Somebody who helps people without a phone or without practice. They type the exact number of the patient and learn only "found" and the first letters of the name. A code goes to the patient's phone. Only when the patient reads it out, the worker may book, fill the form, let the patient pay and join the call, for this one patient, for some hours at most. There is no list of patients and no search.

## What can be changed without a rebuild

- In settings: how small a number must be to be hidden, when a batch is due, hours of a health worker's session, attempts, when a thing on the desk is late, how long files stay
- In roles: who sees which tile, report or log
- By a small change of code, not of the database: a new report, a new tile, a new kind of work on the desk (each is one class in a list)

## Requirements and where each is built

| Requirement | Part | Where |
|---|---|---|
| FR-ADM-01 dashboard AD-04, approver AD-05; numbers match the data | 24a | decisions 1 to 5 |
| FR-ADM-08 reports and files AD-55; file matches the screen | 24a | 6 to 12 |
| payout batch reminder (`payouts.schedule`) | 24a | 13 |
| nicer list for the bank (carried from WP-13 l.407) | 24a | 14 |
| FR-ADM-10 incident log AD-29 | 24b | 15 to 17 |
| FR-FND-02, NFR-09 audit log AD-56 | 24b | 18 |
| monthly list of staff who looked at recordings (from WP-16) | 24b | 19 |
| FR-BKG-14 health worker AD-64 to 66 | 24c | 20 to 27 |

**Not here:** payouts, bank comparison, dues (WP-13, working pages exist); support tasks and complaints (WP-15); quality review and recording requests (WP-16); emergency access review (WP-19); partner portal (WP-22); company numbers for investors, forecasts, a report builder (nobody asked).

## What stands today and is used again

| What | Where | For us |
|---|---|---|
| `daily_metrics` (key day, metric, dimension), `doctor_daily_stats` | WP-05; no model, upsert by a job | filled for the first time (doctor half by WP-19) |
| `incidents`, `incident_events` (append only) | WP-05. `incidents` has **no guard of its own** today | first use; guard is added |
| `assist_sessions`, one open for each worker and person | `2026_12_12_000410` | first use; no guard but three checks today |
| `export_jobs` with kind `admin_report`, `PruneExportsJob`, `retention.exports.days`, limiter `exports` | Foundation, Accounts | the way for files. `Accounts\Support\ExportJobs` serves "my data" only and stays as it is |
| `audit_logs` (parts by month; indexes by actor, by subject, by time), `AuditTrailReader`, `access_logs` | `Core/Audit` | audit page |
| `Assist`, a value nobody can make | `Booking/Support/Assist.php` | opened in 24c |
| Code purposes `assist_session`, `consent_proof`; limiter `hw_lookup`; `hw.assist_session_hours` | Foundation, settings | 24c |
| `StatTile`, `DataTable` with `exportHref`, `StateBlock`, admin home with tiles | `resources/js/kit`, `pages/admin/home` | every page |
| `TokenSums` (14), `ComplaintBecameIncident` (15), `UnsignedPrescriptions`, `NotOpenedYet` (17), `RecordingBasis` (16), `ReportIncident`, `DailyStatsJob` (19) | promised in those plans | used by name; may differ when they land |

`Payments\Support\Postings` only writes: plan-WP-13 l.775 promises readers there, there are none at a75825170. So 24a adds one reader, `Payments\Contracts\MoneyFigures`, **inside Payments**; nobody else reads ledger lines.

## Database first

All files sort after WP-19; every `down()` complete; `timestampTz(6)`; functions `CREATE OR REPLACE`.

| Migration | What | Guard |
|---|---|---|
| `024005_report_indexes` (24a) | `consults (ended_at)` WHERE `ended_at` IS NOT NULL; `complaints (created_at)`; `bookings (cancelled_at)` WHERE NOT NULL; `refunds (created_at)` | made CONCURRENTLY outside a transaction when the table is not empty |
| `024010_extend_export_jobs` (24a) | `format` text NULL CHECK (`csv`, `xlsx`); `as_of` timestamptz NULL; `failed_reason` text NULL; UNIQUE (`requested_by`, `params_hash`) WHERE status IN ('queued','running') and kind = `admin_report`, with NEW `params_hash` | an `admin_report` has no `person_id`, a format and a hash |
| `024015_guard_incidents` (24b) | `duty_shift_id` FK NULL, `complaint_id` FK NULL UNIQUE, `emergency_access_id` FK NULL UNIQUE; sequence for the number `IN-2027-000123`; `row_version` guard as other tables; index (`created_at` DESC, `id` DESC) | number, reporter, links, first words never change; the way is `reported`, `investigating`, `action_taken`, `closed`; back only `closed` to `investigating`; closed needs cause and action; no delete, no truncate; **each change of status without its row in `incident_events` in the same transaction is refused** (deferred check) |
| `024020_guard_assist_sessions` (24c) | `phone_hash` NOT NULL, `code_id` FK otp_codes NULL, `closed_by` text CHECK (`worker`, `patient`, `consult`, `time`, `newer`); UNIQUE (`person_id`) WHERE open; index (`health_worker_user_id`, `created_at` DESC); index (`expires_at`) WHERE open | worker, person, times and way of opening never change; `closed` and `expired` are final; one code opens one session (UNIQUE `code_id`) |

**No table of "reports".** A report is a class with a name, a right, filters, columns and one query. Its rows live where they always lived.

### Real queries and their index

| Query | Index |
|---|---|
| Dashboard, past days | key of `daily_metrics` (day first) |
| Dashboard, today | `bookings_office_index`, `consults_live_index`, new `consults (ended_at)`: only one day each |
| Money of a time | `journal_entries (occurred_at)`: exists; joined to lines by the entry |
| Audit page | by actor, by subject: exist; only a time: the parts by month and `audit_logs_occurred_at_brin` |
| Incidents, open and bad first | `incidents_status_severity_index`: exists |
| Open session of this worker | `assist_sessions_open_index`: exists |

**The way back.** 024015 and 024020: `down()` takes guards and columns away; it refuses when an incident is tied to a complaint, and names it. The others lose nothing.

## Decisions: what is going on (24a)

1. **What a number means is written once,** in `Admin/Metrics`: one class for each number with its name, unit, day it counts for, query, and a sentence in both languages that stands behind the small "i" on the tile. The dashboard, the report and the nightly job use the same class. So two pages cannot disagree.
2. **Which day a thing belongs to:** a consult to the Dhaka day it ended; a booking to the day of its time; money to the day it moved in the ledger; a complaint to the day it came. A refund next week therefore does not change last week's money.
3. **Money has four numbers, never one word "revenue":** paid by patients, given back, the part of the doctors, our part. All from `MoneyFigures` (accounts of plan-WP-13 decision 17), whole taka on the tile, exact in the report. Money of tokens and coupons stands apart (`TokenSums`).
4. **Past from the table, today live.** `DailyMetricsJob` at 01:30 Dhaka writes the last 3 days anew in one transaction for each day: upsert, and lines that no longer exist are removed. The tile of today asks the real tables, kept for 60 seconds in the cache, thrown away by nothing but time; "as of 14:05" stands there. An administrator can have a day counted again (audit).
5. **Tiles by right, not by role name** (`admin.dashboard.read` S, spec/03): operations: consults, waiting, tasks, complaints. Finance: money, batch, differences. Medical lead: consults, incidents, emergency access, without names. Admin all. Approver: sums with 9, no list behind a tile. **The desk** (`ReadDesk`) asks each module's own reader for "how many, oldest since when, address of the page"; a module that is not there yet gives nothing. One slow or broken reader leaves its line with "cannot be read now", the rest stands. 20 kinds at most, each a count with an index and an end of 1,000 ("more than 1,000").
6. **Reports:** `consults` (day, field, mode, kind, done, no-show by whom, wait, length, cancelled and by whom), `money` (the four numbers by day and field, refunds by reason, dues, open wallet money, tokens), `doctors` (name, consults, wait, no-shows, stars when switched on, share, paid out), `complaints` (topic, open, closed in time, days needed). For finance also `payouts` (batches, items, state).
7. **Who may run which** (`admin.reports.run`): operations: consults, complaints; finance: money, payouts, doctors with money; medical lead: consults, doctors without money, complaints by topic; admin all; approver: consults, money, doctors, complaints as sums. Asked at the page, at the order of the file, **in the job, and at the download**: a role taken away meanwhile gets no file.
8. **Page and file are one query.** The page shows the sums and the first 50 rows; the file is written from the same class with the same filter. Both run at one moment (`REPEATABLE READ, READ ONLY`) and write that moment down ("as of"). The last row of the file is the sum; the job compares it with a sum asked from the database on its own; when they differ the job fails and says so. Nothing wrong leaves the house.
9. **Small numbers.** For approver and medical lead a count from 1 to 4 (`reports.min_cell_size` 5) reads "under 5", and the money, time or stars that belong to it are left empty. **When only one part of a sum is hidden, the next smallest is hidden too,** or one takes the sum minus the rest. The approver picks whole months and the fields of the list, no single day, no doctor with fewer than 5, so that two reports laid on top of each other tell nothing new. Hidden cells are hidden in the class, before page or file get the number.
10. **No patient in a file (Default 1).** Rows carry booking or payment number, day, field, doctor, amount. No name, no phone, no birth date, no reason of a visit, no word of a complaint. Who must know who it is opens the booking in the panel, where it is logged.
11. **Files.** `export_jobs` row, then `MakeReportFileJob` on a NEW queue `reports` with one worker of its own (the queue of the "my data" exports, `config/horizon.php` l.258, stays free for patients): rows in pieces of 1,000 by key, written straight to a file, never all in memory; at most 200,000 rows, above that "choose fewer days". CSV as UTF-8 with BOM (Excel shows Bangla), XLSX by **OpenSpout 5** (new package; streams row by row, needs `ext-zip`, which our image has; PHP 8.5 is supported: context7, 29 Dec). **A text that starts with `=`, `+`, `-`, `@`, tab or line end gets `'` in front** (plan-WP-09 R28), and OpenSpout gets text cells only, formulas switched off (`detectFormulas: false`). Amounts are real numbers. The same order twice gives the running one. A file waits `retention.exports.days`, sealed, with a signed address of 5 minutes, only for who ordered it; each download is in the audit. The file name says report and days, no person.
12. **The export button of other admin lists** (plan-WP-06 decision 24, `exportHref`) gets the same way: a list that wants it gives a report class. First: payments, refunds, bookings, complaints, doctors. Not: patients, staff phones, access logs.
13. **Payout reminder.** `PayoutDueJob` at 09:00 Dhaka: is today a day of the plan (`payouts.schedule`, `payouts.run_weekday`: weekly; every second week counted from the first run; monthly = the first such weekday) and do approved withdrawals stand outside a batch? Then one notice to finance (once for each day by its key) and a line on the desk until a batch exists. It makes no batch and pays nothing.
14. **List for the bank:** the approved batch as XLSX and CSV: number, name of the account, bank, branch or bKash number, amount, reference, sum. Whole account numbers need the right of WP-13 (`doctors.bank_details.read`) and a fresh second step; the file is sent straight and never kept; audit row with batch and number of lines. No format of a certain bank is invented: when your bank gives one, it is one class.

## Decisions: incidents and the audit log (24b)

15. **Three ways in, one Action** (`ReportIncident`, WP-19 decision 26): the form in console and admin panel (every staff role by `admin.incidents.report`, the health worker too); `ComplaintBecameIncident` from WP-15 (one for each complaint); an emergency access that needs a follow-up. Kind and how bad are chosen from a list in code; the words are sealed. The reporter gets the number and may read their own report, not the inquiry.
16. **The way:** `reported`, `investigating` (needs a person), `action_taken`, `closed` (needs cause and action). Medical lead and admin all; the supervisor those of their own shift (letter S), cannot close. "Severe" and "death" tell admin and medical lead at once, in the app and by SMS without details ("an incident waits, open the panel"), and stand on the desk until somebody has it. Who served the consult can read what is asked of them but is never the one who investigates it. Reporter and closer the same: allowed with a mark (Default 3).
17. **What may be opened with it:** the investigator of an open incident may hear or see the recording of **that** consult: 24b binds `RecordingBasis` for incidents (WP-16), with a line in the access log. Record and prescriptions of the patient: no, an incident is not a door to the whole record.
18. **Audit log AD-56.** Filters: time (needed, at most 31 days at once), who, kind of action, thing with its id. 50 rows by cursor, newest first. Before and after come through `AuditTrailReader`'s rules: only fields marked as open, the rest "changed". **It is not a door to patients:** a filter by person is not offered; rows of health things show kind and id only. The medical lead (letter R) gives a reason and sees clinical things only. **Looking is logged too:** one audit row for each search with its filter. No file of the audit log.
19. **Who looked at recordings:** by month, staff member, how often, on which basis, how many without a decision afterwards. Admin and medical lead. From WP-16's own rows.

## Decisions: health worker (24c)

20. **The way in** is `/hw` in the admin surface, phone width first, only for who holds `accounts.assist.lookup_phone`; for a pure health worker the menu shows nothing else.
21. **Look-up.** One whole number, POST, never in an address. Answer: `match` yes or no, and the first letters of the holder's name. The same answer time for both; a locked, closed or switched-off account answers "no". `hw_lookup`: 20 an hour for each worker, 3 a day for each number, whoever asks. Each one is in the access log. No list of recent numbers.
22. **The code opens the session, nothing else.** `assist_session` code to the number, bound to worker and number. The SMS says who asks and "give it only to the person next to you" (a stranger on the phone must not get it out of somebody). After the code the worker picks the holder or a child of that family; adults with their own account need their own phone. `OpenAssistSession` makes the row in the transaction that uses up the code. One patient has one open session: a newer one ends the older one. The patient's devices get "NAME helps you now" with "end" (NEW notice; SMS when there is no app). It ends: by either side, when the consult closes, after `hw.assist_session_hours` (job each 5 minutes; the read asks the time itself).
23. **What the session may:** NEW fifth basis `assisted` in `PersonAccess`, the one class that decides: scopes `bookings` and `payments`, and name, age, sex of `profile`; read fresh at each request, so an ended session ends at the next click. No papers, no prescriptions, no older consults, no sharing, no family changes, no data export. Every Action that must be the patient's own (consents, PIN, phone, wallet money out, deletion) already asks for own or family and refuses this basis; one test walks through all of them.
24. **Booking** goes through the Actions of WP-12: danger questions first, time, form, basket. `Assist` gets its only maker, `Assist::proven(AssistSession)`; `bookings.assisted_by_user_id` is written; doctor and patient see "with the help of NAME". The booking belongs to the patient's login. For a consult on another day a new code is needed that day: the session is long over.
25. **Consent for the consult** by `consent_proof`: a second code, read out after the text was read aloud, method `patient_otp`, given by the patient's login, the worker in the audit. Never a tick by the worker. Else the doctor asks aloud (WP-16 decision 24).
26. **Paying (Default 2):** only through the page of the bank or bKash. Wallet, tokens and "pay later" of the patient are not offered here: a helper must not spend what is stored. The worker's screen never shows a card field of ours; there is none.
27. **Register a new patient:** `sign_up` code read back; the texts of the consents stand there in the chosen language with two ticks, which the patient makes; stored with the worker's device and context `signup`. PIN later on the own phone by a reset code. The number already has an account: no second login; the owner's code, then the person is added to that family (RT-43), by WP-08's Action with its age rules. Joining the call: role `health_worker`, WP-16's rule 7. AD-66 lists the own sessions: open ones with name, closed ones with day, state and first letters only.

## Settings (nothing of the business in the code)

Used: `reports.min_cell_size`, `payouts.schedule`, `payouts.run_weekday`, `hw.assist_session_hours`, `rate_limits.hw_lookup`, `rate_limits.exports`, `retention.*`. **NEW:** `reports.max_rows` (200,000), `reports.max_days` (366), `desk.late_hours` (24, for kinds without a date of their own), `incidents.tell_at_once` (severe, death), `hw.allow_wallet` (no). Words in both languages.

## Routes: who may call each one

Admin: `auth, device-session, surface:admin, idle`, then the right, then the policy. Everything else is refused.

| Route | Right and scope | Limit | Log |
|---|---|---|---|
| GET `/admin` | `admin.dashboard.read`; tiles by right | api | |
| POST `/admin/metrics/{day}/again` | same, admin only | api | audit |
| GET `/admin/reports`, `/admin/reports/{report}` | `admin.reports.run`, reports of 7 | api | |
| POST `/admin/exports` | same; idempotency key | `exports` | audit |
| GET `/admin/exports`, `/admin/exports/{job}/file` (signed) | who ordered it, right still there | api | audit |
| GET `/admin/money/batches/{run}/bank-list` | `payments.payout_runs.approve` or `payments.payout_items.mark_paid`, with `doctors.bank_details.read`; second step | `exports` | audit |
| GET, POST `/admin/incidents`; GET `/{incident}` | read: `admin.incidents.investigate`, SUP own shift; new: `admin.incidents.report` | api; `booking_write` | access |
| POST `/{incident}/take`, `/note`, `/action`, `/close`, `/again` | `admin.incidents.investigate`; close and again: ML, ADM; ETag | api | audit |
| GET `/admin/audit` | `foundation.audit.read`; ML with a reason | api | audit |
| GET `/admin/recording-views` | `foundation.audit.read` | api | |
| GET `/hw`, POST `/hw/lookup`, `/hw/sessions`, `/hw/sessions/verify` | `accounts.assist.lookup_phone` | `hw_lookup`, `otp_send`, `otp_verify` | access, audit |
| POST `/hw/patients`, `/verify` | `accounts.assist.register_patient` | `otp_send`, `otp_verify` | audit |
| `/hw/sessions/{session}/...`: book, form, basket, consent, join, end | own open session; the right of each step (letters S) | as in WP-12, 13, 16 | access |
| POST P`/assist/{session}/end` (patient) | own or family | api | audit |

API twins of spec/05 l.233 to 240 and 427 to 457: the Actions are ready, routes come with WP-31 or when a phone app needs them.

## Pages and their states

| Page | States |
|---|---|
| AD-04 home and desk, AD-05 approver | loading, first day without numbers, full, one tile not readable, nothing waits |
| AD-55 reports and files | empty time, full, "under 5", too many rows, file: ordered, being made, ready, failed, over |
| AD-29 list and one incident; form | empty, full, stale, closed, wrong input, not mine (404) |
| AD-56 audit; recording views | time missing, empty, full, reason asked |
| AD-64 to 66 | number wrong, not found, found, code wrong, code too old, session open with a clock, ended by the patient, too many tries |
| WB "somebody helps you now" | open, ended |

Tables and numbers first; at most two simple charts on the home page (consults and money by day), with the same numbers as a table beneath for a screen reader. Each state is a sample in the browser test, light and dark, 360 and 1440, Bangla and English.

## Two at once

Lock order of plan-WP-12; an assist session is locked after the login and before slots. Reports lock nothing.

| Who against whom | What happens |
|---|---|
| Nightly job twice, or with "count again" | one lock for each day (`pg_advisory_xact_lock`), upsert: same result |
| The same file ordered twice | UNIQUE on the running order: the second gets the first |
| The role is taken away while the file is made | asked again at the end and at the download |
| Two take one incident | ETag; the second sees the name |
| A complaint becomes an incident twice | UNIQUE `complaint_id`: same number |
| Batch made while the reminder runs | the reminder reads again right before the notice; one too many does no harm |
| The patient ends while the worker books | booking asks the session under its lock: refused, nothing half done; a booking already paid stays the patient's |
| Two workers, one patient | the newer ends the older (UNIQUE for each person) |
| One code used twice | used up in the same transaction; UNIQUE `code_id` |
| The consult closes while the worker is in the call | the event `ConsultClosed` ends the session; WP-16 takes the person out |

## Safety

- **Who:** deny by default; three doors for a file (order, job, download); 404 for a session, file or incident of somebody else
- **What comes in:** days and filters only from lists; report name from a fixed list; numbers in E.164; words up to 5,000 letters; no HTML
- **Audit:** order and download of a file, each search of the audit log, each step of an incident without its words, each look-up, each session
- **Personal data map:** `assist_sessions.person_id` and `incidents.person_id` become `implemented` (export: none, with the reasons that stand there; kept for `retention.operations.years` and `retention.incidents.years`). `export_jobs` of reports hold no person. New columns get their rows. The person sees each look-up and session under "who opened my record"
- **Erasing:** words of an incident stay for their time, the link to the login goes; a report made earlier is gone after `retention.exports.days`; `daily_metrics` holds no person

## When we grow

| | 10 times | 100 times |
|---|---|---|
| Dashboard | past days are ready numbers: same speed | same |
| `DailyMetricsJob`, 3 days | seconds | some minutes on a read copy of the database; the class of a number does not change |
| Money report over a year | from `journal_entries` by time, some 100,000 lines: 1 to 2 seconds expected, not measured | needs sums of the day for each account: a table filled by the same job; place is prepared by decision 1 |
| Files | own queue, 200,000 rows about a minute expected | second worker |
| Audit page | parts by month | same; search over all time stays forbidden |

## Order of work and who has which files

1. **24a.** Lead: 024005, 024010, `MoneyFigures`, the shape of a number and of a report, small cells with their tests red first, words, settings. Then at the same time: **A** home and desk (`Admin/{Metrics,Desk}`, `pages/admin/home`), **B** reports (`Admin/Reports`, `pages/admin/reports`), **C** files (`MakeReportFileJob`, writer, `pages/admin/exports`, bank list, reminder). Databases `dorodi_test_wp24a`, `_a`, `_b`, `_c`
2. **24b.** Lead: 024015. **D** incidents (`Admin/Actions/Incidents`, `pages/admin/incidents`, console form if WP-19c is not there), **E** audit and recording views (`pages/admin/audit`). Databases `_d`, `_e`
3. **24c,** beside 24a when a hand is free. Lead: 024020, the fifth basis in `PersonAccess` with a check of every scope, `Assist::proven`. **F** look-up, code, session, register (`Booking/Actions/Assist`, `pages/admin/hw`), **G** booking, consent, paying, joining inside a session. Databases `dorodi_test_wp24c`, `_f`, `_g`, `_race`

**If the date is near, later in the same package, in this order:** list for the bank, recording views, charts, export button of the other lists, 24c (FR-BKG-14 is a "should"). **Never cut:** dashboard, four reports with files, incidents, audit log.

## Proof

| What | How |
|---|---|
| Numbers match the data | a month of sample data; each number is counted a second time by a plain query written by somebody else |
| File matches the page | all reports x roles x three filters: sum of the rows = last row = page; CSV and XLSX read back |
| Money report = ledger | our part + doctors + given back = paid, for each day of the sample, also with pass, due, goodwill |
| Small cells | tables with one, two and all small cells; a test tries to work out the hidden ones from sums and neighbours |
| A cell `=HYPERLINK(...)`, `+88017...`, `@x` | text in both formats, opened with a reader |
| Who sees what | every role x every route; right taken away between order and download |
| Incident | each step, each forbidden step, straight on the database too |
| Health worker without, with, with an ended session | every route of the patient's side with this login; each Action that needs the patient's own act refuses |
| Races of the table | two real connections, 200 turns: code, two workers, ending against booking |
| Look-up says nothing | same body and time for unknown, locked, switched off |
| Full way | browser at 360: look up, code, book, consent code, pay with the stand-in of the bank, join, close; then the same worker sees nothing any more |
| Speed | home under 300 ms, report of 31 days under 1 s, file of 100,000 rows under 128 MB of memory |

Local gate of the repo, nothing on GitHub. After each part a verifier who did not build it.

## Where the documents disagree, and what this plan follows

- plan-WP-07 l.239 gives the codes of the health worker to WP-12; plan-WP-12 CR-12-11 and the data map give them to WP-24: **WP-24**
- The rights table lets a health worker read prescriptions and papers and add papers (letter S). RL-06 counts up booking, form, basket, paying and joining: **RL-06, the smaller one**
- plan-WP-13 l.757 names "payout runs, recon queues" for WP-24 by build-readiness: built in 13c; here report, reminder, list
- spec/02 names the number `revenue_taka`: replaced by four (decision 3)

**Spec changes:** CR-24-01 four numbers of money. CR-24-02 second small cell hidden. CR-24-03 new columns and guards of 024010 to 024020. CR-24-04 fifth basis `assisted`. CR-24-05 five settings. CR-24-06 package `openspout/openspout`.

## Defaults taken (accepted in advance)

1. **Names of patients in downloaded files.** A file leaves our house and lies on a laptop. **Default: none, only numbers of bookings and payments.** If your accountant needs names, that is a decision with a lawyer first.
2. **How a patient pays when a health worker helps.** **Default: only through the bank or bKash page; no cash in the worker's hand, no use of the patient's wallet.** Cash would need receipts, limits and a cash book, and it invites theft. The wallet is a setting (`hw.allow_wallet`), cash is not built.
3. **You report and close an incident alone,** because today you are admin and medical lead in one. **Default: allowed, with the mark "reported and closed by the same person" in list and report.** With a second qualified person the mark can become a ban.

## Not checked

No test ran. On an own scratch database (schema with the tables of 13b, empty, rolled back) only the new indexes on `assist_sessions`, `export_jobs`, `consults` and the link of an incident to a complaint were made without an error; the new guards are not written yet, so not tried. Speeds under "When we grow" are expected, not measured. Read at a75825170; doors of WP-13c, 14, 15b, 16, 17, 19 are taken from their plans. OpenSpout from its documents, not installed.

## Attack on this plan (own review, folded in)

| # | How it breaks | How bad | Folded where |
|---|---|---|---|
| B1 | Approver sees "Rangpur, skin, 1 consult" and knows who | HIGH | 9 |
| B2 | One hidden cell is worked out from the sum | HIGH | 9: second cell; test that tries it |
| B3 | Two reports with days that differ by one give the hidden number | HIGH | 9: approver only whole months |
| B4 | A patient named `=cmd...` opens a program on finance's laptop | HIGH | 11, 10 |
| B5 | A right is taken away, the file from yesterday still opens | HIGH | 7: asked four times |
| B6 | Health worker rings numbers, talks codes out of old people, reads or books in their name | HIGH | 21, 22: words of the SMS, notice with "end", limits, access log; session shows no record |
| B7 | Worker pays with the patient's wallet or takes cash | HIGH | 26, Default 2 |
| B8 | The fifth basis opens more than meant, because older code asks "any basis" | HIGH | 23: `anyBasis()` and `standsBy()` are looked at one by one; test over all scopes and routes |
| B9 | Look-up tells who is a customer of a health app | MED | 21: allowed by the spec (RL-06), limits by number whoever asks, logged, person sees it |
| B10 | Yesterday's number changes silently and nobody trusts the page | MED | 2, 4: day rule, last 3 days, "as of" |
| B11 | Report and dashboard count differently | HIGH | 1: one class for each number |
| B12 | "Revenue" of 600 where 480 belongs to the doctor | HIGH | 3 |
| B13 | A long report holds up payments or offers to doctors | HIGH | 11: own queue; reads only, no locks |
| B14 | Doctor investigates the own mistake | HIGH | 16 |
| B15 | Incident as a back door to a record or any recording | HIGH | 17: that consult only, no record |
| B16 | Audit page as a search engine for patients | HIGH | 18: no filter by person, looking is logged |
| B17 | One broken module empties the whole home page | MED | 5: each line alone |
| B18 | Bank list with all account numbers lies in a download folder of ours | HIGH | 14: sent straight, never kept, second step |
| B19 | Patient's phone is held by the worker, who reads the code alone | MED | cannot be stopped by software; both names stand in the log, the office sees sessions by worker in the desk; for the training of workers |
| B20 | Session of a consult next week: the worker expects to join and is locked out | LOW | 24: new code that day, said on the page |
| B21 | A report over midnight or in the wrong time zone | MED | 2: Dhaka day by `DhakaTime`, tests at 23:59 and 00:01 |

## Departures while building (24a)

| # | What the plan said | What was built, and why |
|---|---|---|
| D1 | 024005 makes an index on `consults (ended_at)` | It stands since 2026_12_30 (`consults_ended_index`). The complaints got none either: the planner took it for their lists, which are read newest first, and those became slower. 024005 makes the other two. Files are `2026_12_31_024005` and `_024010` |
| D2 | The shapes live in `Admin/Metrics` and `Admin/Reports` | `App\Core\Reports`: the build forbids Admin to use Support, Vault and Prescriptions, and each module must be able to give a report of its own (decision 12) |
| D3 | Money has four numbers | Two more, because the books know them by now: the part of the **partners** (WP-22), and what patients **newly owe**. "Paid" is only money that was really paid; a difference kept as a due is not. For every day: paid + owed = back + doctors + partners + ours. Beside them, in no sum: the fee of the payment company and what the bank paid to doctors |
| D4 | `MoneyFigures` reads ledger lines | The build lets only `Core/Ledger` name its tables: new reader `MovesInTime` there, one query for any time. A correction counts as the entry it takes back, with the other sign |
| D5 | (brief) money as integer paisa | Whole taka as integers, as the books, the prices and every page hold it (owner, 27 Dec). Paisa exist only in the files of the bank |
| D6 | "under 5" stands in a small cell, the next smallest is hidden too | All hidden cells carry the same mark. Two marks would tell which one is small. More go when needed: two cells of 1 each, or five of 1 each, still tell themselves; when no second cell exists the sum is hidden too. Over several months a cell is hidden when it is hidden in one of them. Doctors are hidden together with their field, and the second one is taken from the same field |
| D7 | Whole months for the approver | Whole months that are **over**: a running month asked today and tomorrow would tell the one consult between |
| D8 | `admin.reports.run` opens page and file | NEW right `admin.reports.export` for the file, with the same roles; it needs `admin.reports.run` too. Main's word of 31 Dec: an export is a right of its own |
| D9 | 024010: a CHECK for person, format and hash | Also: `failed_reason` is a short code and only stands on a failed one; who asked and what was asked never change (trigger) |
| D10 | Five new settings | Three here: `reports.max_rows`, `reports.max_days`, `desk.late_hours`. The other two belong to 24b and 24c |
| D11 | `daily_metrics` holds numbers by role and part | Only the total of each day. The reports ask the real tables, so a report and its list can never say two things, and a mistake in the night count changes no report |
| D12 | The medical lead sees reports with small cells hidden | The same sight as the approver: sums of whole months that are over. A day with six consults and a day with seven tell one person. On the first page the medical lead still sees today, without small numbers |
| D13 | Sums can be narrowed like rows | By speciality (complaints: by topic) only. The same table once for all and once for video would tell what is hidden for audio |
| D14 | Four reports | Seven pages: refunds by reason is one of its own (`refunds`), and the doctors stand twice, with money (`doctors`) and without (`doctors_work`, medical lead). Each says on its own who sees it |
| D15 | Money open now (dues, wallets, tokens) in the money report | On the page as "open at this moment", in no file: it belongs to no days, so a file of January would hold the number of today |
| D16 | Payout report from the ledger | The batches hold what finance agreed to, by the day of the batch. What the bank paid, on the day it paid, stands in the money report from the books |
| D17 | Work desk: about 15 lines | 22 kinds, each from the module that owns the work, each with its way to the list. Consults a doctor has not finished have no page in the admin panel: the line says to phone the doctor |
| D18 | The file is made on a normal queue and opened by one address | Queue `report-files` with a worker of its own, so a year of money never stands before the own data of a patient. The button asks again whether the right still holds and leads to a signed address of some minutes; that address asks too |
| D19 | A tile opens the list or the report behind it | The complaints tile opens none: that report shows only what the own list shows, and the number counts all. The approver gets no way to a day |
| D20 | A plan day reminds of what is agreed to | The desk line also stands after the day, until the batch is made, and then only for withdrawals agreed to by the end of that day. Every second week is counted from the week of the first batch that was not cancelled |
| D21 | GET for the list for the bank | POST: each time writes an audit row, and an address with whole account numbers behind it should not stand in the history of a browser. The file is in the answer itself (JSON) and is kept nowhere. It holds the lines that are still to be paid, not the paid ones: whoever sends the list twice pays nobody twice. The rights are those of one account number today (mark as paid, read bank details): who only approves compares the name and the last four digits, as WP-13c decided |
| D22 | Charts on the first page, an export button on other lists | Not in 24a: the plan names both among the things that may come later. The numbers stand as tiles with the day before beside them |
| D23 | (nothing) A process that is killed while it writes a table | Main's word, 31 Dec. The CSV for the bank is written in memory alone; an XLSX and the files of the reports need a folder. All of them stand in one, `framework/cache/sheets`, and what is older than an hour goes: every hour, and before each list for the bank |
| D24 | (nothing) A call after an alert that was not held | Main's word, 1 Jan. Its booking ends as cancelled by the doctor, but it is no cancellation: a column of its own in the report of the consults, and in no number about a doctor. The patient's side reads on its pages and in the copy of the data that the doctor tried to reach them and nobody is to blame, with the ways that exist: book a consult, emergency help. Only for whoever may read the value (`AlertDoor`, bound by Vault): a caregiver with the bookings alone, one from whom the value is hidden, and whoever was only shown the bookings read "The call did not take place" |

## Departures while building (24b, incidents)

- **I1** A supervisor works at `/console/incidents`: their login is the one of a doctor, and the admin panel takes staff only. The same pages in the other frame, as the complaints do it.
- **I2** An own case is not in the list and answers 404, as with the complaints. Nobody learns there that something was reported about them.
- **I3** Whoever hands a complaint over chooses the kind and how bad it was and writes at least 20 letters. The plan named no value, and a program should not guess how bad something was. The words of the complaint are not copied: not everybody who looks into incidents may read complaints.
- **I4** The incident of a complaint is written in the transaction of the hand-over, no longer after it: both or none.
- **I5** `incident_events.seq`: the order of the lines, since two can have one time.
- **I6** The line of a finding keeps cause and action too, so the first finding is still there when an incident is opened again.
- **I7** Only the person who has it writes the finding. From a colleague only the medical lead or an admin takes it; a supervisor sees the name.
- **I8** The recording opens for the one who has it, no longer for each medical lead and admin while it is open.
- **I9** Free words have no rows of their own in the personal data map, as with the complaints: they stay with their row, and `ErasureTest` names each of them.
- **I10** How bad it was may turn out worse, never less bad (main's word, 1 Jan): a patient can die days later, and nobody would be told. Whoever has it or a lead says so with 20 letters or more. The line keeps the word before, the alarm rings the first time only, a closed one is opened again first, and of a patient whose data is deleted nothing is raised. The reporter goes on reading the word they gave.
- **I11** The medical lead comes from an open quality review to the form of that booking, with a reason, as WP-19 decision 20 asks. Not from an incident.
- **I12** What is asked of the doctor of the consult has no page: whoever looks into it asks them in person (main's word, 1 Jan).

## Gate

- [x] The owner's word: accepted in advance with the defaults, 29 Dec 2026
- [ ] Main has read this plan; three pull requests; 24c beside the others
- [ ] Before real patients: lawyer reads the two sign-up consents on a worker's screen and Default 1; the medical lead looks at kinds and degrees of incidents
