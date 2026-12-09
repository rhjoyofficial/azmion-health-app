# Plan: WP-02 Core kit (`app/Core`)

- Change id: 0001-health-app-build, work package WP-02 (reads build-readiness.md accepted 9 Dec 2026; spec.md accepted 6 Dec 2026; CR-15 merged 9 Dec)
- Status: DRAFT, waits for Joy's "accept plan"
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
