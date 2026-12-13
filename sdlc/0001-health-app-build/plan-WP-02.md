# Plan: WP-02 Core kit (`app/Core`)

- Change id: 0001-health-app-build, work package WP-02 (reads build-readiness.md accepted 9 Dec 2026; spec.md accepted 6 Dec 2026; CR-15 merged 9 Dec)
- Status: ACCEPTED 12 Dec 2026 (Joy: "resume the BioHealth work, accept plan, proceed"). BUILT 12 Dec on `wp/02-core-kit`; departures below
- Branch: `wp/02-core-kit`, cut from `main` at 24e02a7 (all earlier PRs merged)
- Size: L (about three to four days). Needs nothing from Joy except "accept plan" and the merge: no accounts, no keys

## What you get at the end (plain words)

The shared toolbox every later part of the app is built with, so no module writes its own version of money, time, settings, audit or files. Each tool is built once, tested hard (money and audit rules get the strictest tests), and checked by architecture rules so later code cannot go around it. Nothing visible on screen yet: this is the foundation under every screen.

## Requirements and layers

- Delivers the server global components of spec/01 section 6.1 and build-readiness section 7: Money, SettingsService, RuleSetService, AuditLogger, AccessLogger, BasePolicy, HasPublicUuid, Paginated + list query, Idempotency middleware, FileStore, LedgerPoster, StateMachine, Notifier, SampleMode, Clock, DhakaTime/DateFormat.
- Requirement ids served (the kit part; each module finishes its own FR later): FR-FND-01 (deny by default), FR-FND-02 (audit every write), FR-FND-10 (files by bucket + key, never a URL), FR-FND-11 (sample mode), FR-PAY-08 (one rounding rule), FR-ADM-02 (settings), FR-ADM-03 (rule set versions), FR-NTF-01 to 03 (notification rows and templates), NFR-09 (append-only audit), NFR-11 (a test per money rule), BR-12 (digits), RT-01 / RT-02 (balanced ledger), RT-07 / RT-14 (sample commands), RT-11 (no raw personal values in audit), RT-19 (row hash + daily seal).
- Layers touched: server Core (`app/Core`), database (the tables these tools own), architecture tests. No module, screen or API endpoint yet: the kit has no routes.
- Global components reused: WP-01's health checks, check script and CI. Everything else is created here.

## Decisions taken in this plan (yours to overrule at "accept plan")

1. **Each tool is built together with the tables it owns** (exactly as spec/02 defines them): `audit_logs`, `audit_seals`, `access_logs`, `idempotency_keys`, `files`, `setting_definitions`, `settings`, `setting_changes`, `rule_sets`, `ledger_accounts`, `journal_entries`, `journal_lines`, `ledger_balances`, `notification_templates`, `notifications`, `sample_data_runs`. A tool cannot be proven without its table, and building the table twice is waste. WP-03, WP-04 and WP-05 then skip these 16 tables (their plans will say so). Why not leave all tables to WP-03 to WP-05: the kit would be tested against fake storage, and the real schema would arrive untested by its only writer.
2. **`users` gets its UUIDv7 key now** (spec/02 section 1: one uuid key everywhere). Today it is the starter kit's number key; every kit table points at users by uuid (`audit_logs.actor_user_id`, `settings.updated_by`, `idempotency_keys.user_id`). Only the key changes here (plus the three kit tables that point at users: sessions, passkeys, personal access tokens). The rest of the users columns come in WP-03. The kit migrations are edited in place because no database outside this PC has run them.
3. **Foreign keys to tables that do not exist yet** (`persons`, `doctors`, ...) are left out now and added by the WP that creates the target table (for example `files.owner_person_id` gets its FK in WP-03). Every such column is listed in `app/Core/README.md` under "FKs added later", and WP-03's plan reads that list.
4. **BasePolicy helpers that need module data** (`actingFor()`, `hasConsultWith()`, `hasShare()`, `isEmergencyAccess()`) are built against small contracts that answer "no" until the owning module (WP-08, WP-12, WP-16) plugs in the real answer. Deny by default holds from day one.
5. **Append-only tables**: a database trigger refuses UPDATE and DELETE on `audit_logs`, `access_logs`, `audit_seals`, `setting_changes`, `journal_entries`, `journal_lines`, for every database user. The separate restricted database user (INSERT and SELECT only) is a deploy job (deploy WP), written there.
6. **Notification delivery**: the Notifier writes the row and queues one job per channel. Channels sit behind one interface; in this WP the drivers are `in_app` (the row itself) and a `log` driver for push, SMS and email (visible in the log and Mailpit for email). Real SMS and push providers come with their WPs.
7. **Settings the kit reads** (`system.sample_mode`, `lang.digits`, retention keys for its own tables) get their definitions seeded now with the spec/08 defaults; the other definitions arrive in WP-05.

## Files that change (all NEW unless marked)

Server code, `apps/server/app/Core/`:
- `Money/Money.php` (whole taka, `int` only, add, subtract, multiply by basis points with half-up rounding, `split(total, feeBp)` returning fee and remainder that always add up, never negative unless asked), `Money/MoneyFormat.php` ("1,250৳", Latin digits by default, Bangla digits when `lang.digits` = bangla; "BDT" only for prose and export headers)
- `Time/Clock.php` (contract), `Time/SystemClock.php`, `Time/TestClock.php` (set and move time in tests), `Time/DhakaTime.php` + `Time/DateFormat.php` (UTC stored, Asia/Dhaka shown, DD/MM/YYYY, digits by setting)
- `Ids/HasPublicUuid.php` (UUIDv7 key, route binding only through scoped queries)
- `Settings/SettingsService.php` (typed `get(key, scope)` with fallback doctor > speciality > global, cached in Valkey with a version key bumped on every change, validation against `setting_definitions`, `set()` writes `settings` + `setting_changes` + audit in one transaction, `effective_from` respected through Clock), `Settings/SettingType.php`, `Settings/InvalidSettingValue.php`
- `RuleSets/RuleSetService.php` (active version of a kind, `pin()` returns the id a record stores)
- `Audit/AuditLogger.php` (`audit(action, subject, before, after, reason)`; names of changed fields; personal and health fields stored only as an HMAC with a key separate from the app key; adds actor, role, acting-for, device, request id, ip; computes `row_hash`), `Audit/SealAuditDay.php` job (daily seal chained to the previous day), `Audit/VerifyAuditSeals.php` command (proves no row was changed or removed), `Audit/AccessLogger.php`
- `Auth/BasePolicy.php` + `Auth/Contracts/{ActingForResolver,ConsultAccessResolver,ShareResolver,EmergencyAccessResolver}.php` + deny-all defaults
- `Http/Paginated.php` (envelope `{data, meta, links}`), `Http/ListQuery.php` (filters, sort whitelist, cursor on `(created_at, id)` or page/size for admin tables, max page size)
- `Http/Middleware/Idempotency.php` (`Idempotency-Key` header: same key and same body returns the first answer; same key with a different body is refused 422; a request still running is refused 409; keys expire after 48 h)
- `Files/FileStore.php` (bucket by purpose, type and size check, SHA-256, envelope encryption for sensitive buckets with the data key wrapped by the app key, short-lived signed links, `files` row; recordings stream-only flag), `Files/Bucket.php`
- `Ledger/LedgerPoster.php` (one balanced entry per call inside one transaction, refuses unbalanced or mixed-book entries before the database does, locks balance rows in account-id order, updates `ledger_balances`), `Ledger/Book.php`, `Ledger/JournalLine.php`, `Ledger/UnbalancedEntry.php`
- `State/HasStateMachine.php` (allowed transitions per model, refused transitions throw, a history row per change)
- `Notify/Notifier.php`, `Notify/TemplateRenderer.php` (key + locale + version, `{{placeholder}}` filled, missing placeholder refused), `Notify/Channel.php` contract, `Notify/Channels/{InAppChannel,LogChannel}.php`, `Notify/DeliverNotification.php` job
- `Sample/SampleMode.php` + commands `sample:seed` and `sample:reset` (refuse unless `APP_ENV` is local or testing AND `system.sample_mode` is on; write `sample_data_runs`; the seed content itself is WP-05)
- `Database/Partitions.php` + command `core:partitions` (creates the monthly partitions of `audit_logs`, `access_logs`, `notifications` three months ahead; scheduled monthly)
- Models for the kit tables under `app/Core/*/Models/`
- `app/Core/README.md` (MODIFIED: one line per tool, how to use it, and the "FKs added later" list)

Database, `apps/server/database/`:
- `migrations/0001_01_01_000000_create_users_table.php` (MODIFIED: uuid key; sessions `user_id` uuid), `2024_01_01_000000_create_passkeys_table.php` (MODIFIED: uuid FK), `2026_12_09_074925_create_personal_access_tokens_table.php` (MODIFIED: uuid morphs)
- `migrations/2026_12_10_*_create_core_*` (NEW, one per tool group: audit, access, idempotency, files, settings, rule sets, ledger, notifications, sample runs), each reversible, with the CHECK lists, indexes and partitioning of spec/02, plus the append-only and balance triggers
- `seeders/CoreSeeder.php` (chart of accounts from spec/02 section 9, the kit's setting definitions, two notification templates for tests)

Config and tooling:
- `config/core.php` (audit HMAC key from env, idempotency hours, max page size, file buckets map), `.env.example` + `scripts/setup-local.ps1` (MODIFIED: `AUDIT_HMAC_KEY` generated like the other secrets), `routes/console.php` (MODIFIED: schedule seal + partitions)
- `app/Models/User.php` (MODIFIED: `HasUuids`)

Tests, `apps/server/tests/`:
- `Unit/Core/` per tool, `Feature/Core/` for the database parts (triggers, partitions, ledger balance, idempotency over HTTP with a test route), `Architecture/RulesTest.php` (MODIFIED: new rules below)

Docs: `CLAUDE.md` (MODIFIED: "use the kit" lines), `sdlc/0001-health-app-build/verify-WP-02.md`.

## Architecture rules added (they fail the build, proven by a planted violation)

- Only `App\Core\Time` may call `now()`, `Carbon::now()`, `time()` or `date()` in `app/`; everything else asks the Clock.
- No `float` or `round()` in `App\Core\Money`, `App\Core\Ledger`, and later in every module's money code.
- Only `App\Core\Ledger` may write the ledger tables; only `App\Core\Audit` may write `audit_logs`.
- Every `App\Core` class is final or an interface; strict types everywhere in `app/`.
- Rules from WP-01 stay (no debug calls, `env()` only in config, Core never uses Modules).

## Order of work

1. Users to UUIDv7 (decision 2). Proof: all 80 existing tests still pass, sign-up and log-in work in the browser.
2. Clock, DhakaTime, DateFormat, Money, MoneyFormat (no database). Money tests cover every rounding case, splits that must add up, and formatting in both digit styles.
3. Settings tables + SettingsService + kit setting definitions. Tests: fallback order, typed values, invalid value refused, change history, cache cleared on change, a future `effective_from` not used before its time (test clock).
4. Audit tables + AuditLogger + seal job + verify command + append-only trigger. Tests: personal values never stored raw, update and delete refused by the database, a changed or removed row makes the seal check fail.
5. Access log + AccessLogger.
6. Idempotency table + middleware (same key, different body, running request, expiry).
7. Files table + FileStore against Garage (envelope encryption round trip, wrong type and oversize refused, signed link expires).
8. Ledger tables + chart of accounts + LedgerPoster. Tests: unbalanced entry refused by the app AND by the database trigger, mixed books refused, balances correct after many entries, two postings at once do not deadlock or lose money (parallel test).
9. Rule sets, StateMachine, BasePolicy, Paginated + ListQuery.
10. Notifications tables + Notifier + channels + partitions command.
11. SampleMode + sample commands + `sample_data_runs`.
12. Architecture rules, each proven by a planted violation that fails and is removed.
13. `check.ps1` green, CI green, verify-WP-02.md with outputs, fresh verifier subagent, PR.

## Risks

- **Riskiest: the ledger.** A money bug here repeats in every payment later. Defence: balance enforced twice (app and database trigger at commit), integers only, a test for every posting rule the kit itself owns, and a parallel-posting test. Option rejected: a ledger package (none supports two books with a database-level balance check and our chart; spec/02 RT-01).
- Users key change breaks the starter kit's sign-in, passkeys or API tokens. Defence: the 80 existing tests plus a browser sign-up and log-in check before step 2.
- Partitioned tables in PostgreSQL 18 need the partition key in the primary key and a partition for every month written. Defence: `core:partitions` runs in the migration for the current and next three months, and a test writes on a month boundary.
- Settings cache serving an old value after a change. Defence: version key bumped in the same transaction, test reads after write.
- Scope creep into modules (for example writing booking rules into the kit). Defence: the kit holds no business rule of any module; the architecture rule "Core never uses Modules" stays.

## Proof

- `pwsh scripts/check.ps1` exit 0 (style, Larastan level 7, all tests on PostgreSQL, JS checks, build), CI green.
- Literal test output for: money rounding and split, ledger unbalanced refused by the database, append-only refused by the database, seal check failing after a tampered row, idempotency replay, file encryption round trip, settings fallback and effective date.
- Each new architecture rule shown failing on a planted violation, then passing.
- `php artisan migrate:fresh --seed` then `migrate:rollback` to zero and back up again, on the local database only (proves every migration reverses).
- Browser: sign-up and log-in still work after the users key change.
- Fresh-context verifier subagent against this plan; its report pasted in verify-WP-02.md.

## Rollback

Close the PR without merging; `main` stays at 24e02a7. Locally: `php artisan migrate:fresh` on the previous branch rebuilds the database (local only; no other database has these tables).

## Departures during the build (12 Dec 2026)

How it was built: the lead did step 1 and a shared skeleton (Clock/TestClock, CoreServiceProvider, `config/core.php`, one `core_refuse_change()` append-only function in migration 000010, CoreSeeder hub, fixed AuditLogger signature), then parallel agents built one tool group each on its own test database (`-e DB_DATABASE=biohealth_test_<group>`), the lead reviewed, reran and committed each group, then wrote step 12 and ran step 13.

1. **Step 1:** besides the three migrations, `ProfileValidationRules` and the TS `User.id` type take a string id (the 80 tests caught it).
2. **Money:** `split` is a method on the total (`$total->split($bp)`) returning a `MoneySplit`; a signed result is `difference(): int`. ASSUMPTIONS for Joy: international digit grouping "1,250,000৳" (not lakh "12,50,000৳"); clock shown 12 h with am/pm.
3. **Audit:** the seal day is a Dhaka calendar day (spec/01 section 7, 00:10 Dhaka); `audit:verify-seals` also scheduled daily 00:40 (spec/03 8.7); partitions from `core.partitions.first_month` (2026-12) to now + 3 months, NO default partition (a row for a month without a partition is refused); TRUNCATE refused on the parent tables; `SealAuditDay` on the `default` queue (Horizon runs only `default` today); `core:partitions` monthly (spec/01 says daily; safe either way).
4. **Settings:** `int_list` added to the type CHECK (spec/08 uses it, spec/02 lists it not); the value in force is read from `setting_changes` (newest passed `effective_from`); fallback follows spec/08's full order doctor > speciality > area > role > global; `rule_sets` RT-14 CHECK also requires `published_by IS NOT NULL`; published versions frozen except active to retired.
5. **Kit:** list envelope `{data, meta: {limit, has_more, next_cursor}, links: {next}}` (spec/01 6.1) while spec/05 1.5 writes `{data, next_cursor, has_more}`: spec/05 text to align; `limit` default 20 (spec/05); status changed outside `transitionTo()` is refused, not only detected; own keyset paging instead of Laravel `cursorPaginate` (keeps microseconds); BasePolicy is the one abstract Core class.
6. **Ledger:** account book/code/type/owner frozen; the database stamps `created_at`; lines only in the transaction that created their entry; `BalanceAudit` added; account 1100 may always go negative (a trigger cannot know "during refunds before settlement"); 2400 and 4130 seeded switched off (C-22); NO unique key on a posting's source yet: modules guard against double posting (lock own row, check `journal_entry_id`). ASSUMPTION for the accountant: token-book types T1000 expense, T2000 liability, T3000/T3100 revenue.
7. **Idempotency:** a reused key with a different body is 409 `idempotency_key_reused` (spec/05 1.4 and 1.6), not 422 as this plan said; missing or non-uuid key 400; expiry from the setting `api.idempotency_hours` (default 24, spec/08) instead of this plan's 48 h; only answers below 400 are stored (errors release the key); replay is equal JSON, not identical bytes.
8. **Files:** links are signed app routes for every bucket (no presigned S3 links), the module owns the route; `store()` for uploads, `storeGenerated()` for server-made files; encryption per spec/01 9.1 (envelope only for vault and exports; the lead's brief first said envelope for clinical-docs and recordings too, corrected); bucket `health-videos` added (spec/01 9.1 has it, spec/02 `files.bucket` CHECK did not); not built here: antivirus queue, image re-encode, EXIF strip (upload WP); an object stored inside a transaction that later rolls back stays as an orphan until a sweep job (later WP).
9. **Notifications:** column `notifications.delivered_channels text[]` added (spec/02 only had `push_status`; needed for "run twice, send once"); published templates frozen; seeded templates use the nil uuid as `edited_by` until a system user exists (WP-03).
10. **Sample:** `sample:reset` asks the operator to type RESET (spec/05 M01); status CHECK on `sample_data_runs`.
11. **Architecture:** strict types now required in ALL of `app/` (16 starter-kit files updated); ledger models may also be used by `Database\Seeders\Core`; time and float rules read the source with PHP's tokenizer (`tests/Architecture/Support/SourceScan.php`).
12. **Seeder:** `DatabaseSeeder` runs `CoreSeeder` first.
13. **Spec fixes to carry at the next gate (CR list):** spec/05 1.5 envelope text; spec/02 `files.bucket` CHECK + `health-videos`; spec/02 `notifications.delivered_channels`; spec/02 `setting_definitions.type` + `int_list`. spec/05 1.6: errors (4xx/5xx/exception) are not stored for replay; the key is released and the retry runs (departure 7), safe only under the IDEM handler contract (one transaction, commit on success only) plus the business uniqueness rule; spec/02 `idempotency_keys.lock_token`.
14. **For WP-03:** `User` uses Laravel `Notifiable`, whose `notifications()` relation points at our differently shaped table: remove it there. Nothing sets `AuditContext::setActorRole` yet, so `AccessLogger` refuses until auth roles exist (WP-03/04).
15. **Verifier fixes (12 Dec):** every time column is `timestamptz(6)` (Laravel's `timestampTz()` default is precision 0, which broke idempotency and delayed settings changed "now"), the starter-kit columns too (users, password_reset_tokens, failed_jobs, passkeys, personal_access_tokens), enforced by `SchemaConventionsTest`; `idempotency_keys.lock_token uuid NULL` added (not in spec/02): complete and release match this random token instead of a time value; TRUNCATE refused on journal_entries, journal_lines, ledger_balances, setting_changes and the `notifications` parent, and on every partition the Partitions tool makes (statement triggers are not cloned); the ledger tests clean up with `session_replication_role = replica` on their own connection; `MoneySplit` is built only by `MoneySplit::of($total, $fee)`; the time rule also catches `new DateTime()` / `new Carbon('now')` / `Carbon::parse('now')` / `date_create()`, the money rule also `/`, `**` and `pow()`. Departure 7 kept (errors release the key) but made safe by contract: an IDEM handler does all writes in one transaction that commits only on success and never answers 4xx/5xx after committing (middleware comment, README, test).
16. **Verifier round 2 notes for the payments WP (not fixed here, by design):** if `complete()` fails after the handler committed, or a handler runs longer than `core.idempotency.lock_seconds` (120), a retry can run the handler again. The guard for money is therefore the business uniqueness rule (spec/05 1.6: one payment per gateway transaction id, one booking per slot), which the payments and bookings WPs must enforce with a UNIQUE constraint, not idempotency alone.
