# Plan: WP-03 Schema part 1 (M01 Foundation, M02 Accounts, M03 Doctors, M04 Booking)

- Change id: 0001-health-app-build, work package WP-03 (reads build-readiness.md accepted 9 Dec 2026, section 5 row WP-03; spec.md accepted 6 Dec 2026; spec/02 sections 1 to 5; plan-WP-02 departures 3, 9, 13, 14, 16; `app/Core/README.md` "FKs added later")
- Status: ACCEPTED 12 Dec 2026, 20:43 Dhaka (Joy: "accept plan"). Building on `wp/03-schema-part-1`
- Branch: `wp/03-schema-part-1`, cut from `wp/02-core-kit` at 5bdbec7 (WP-02 PR #5 is verified but not merged yet). The PR targets `wp/02-core-kit` until #5 is merged, then it is retargeted to `main` (same as CR-15 / PR #4 on 9 Dec). If #5 changes in review, this branch is rebased on it.
- Size: L (about three days). Needs nothing from Joy except "accept plan" and the merges: no accounts, no keys

## What you get at the end (plain words)

The first half of the real database: every table that holds logins, roles, patients, families, consent, doctors, schedules, slots and bookings, built exactly as the accepted spec says, with the database itself refusing bad data (double-booked slots, a family left with children and no adult, a changed consent text, an edited log row). Each table gets a plain model class so later work packages can use it. Nothing new on screen: sign-up and log-in keep working as today.

## Requirements and layers

- Delivers spec/02 sections 2 to 5: 48 new tables + the full `users` table + the view `consent_current`.
  - M01 (13 new; the other 6 M01 tables came with the WP-02 kit): roles, permissions, role_permissions, user_roles, user_two_factor, otp_codes, device_sessions, emergency_accesses, deletion_logs, backup_runs, service_checks, fraud_signals, export_jobs; `users` gets its spec columns.
  - M02 (13): persons, person_identities, person_allergies, person_conditions, family_groups, family_members, caregiver_links, access_grants, privacy_rules, consent_documents, consent_records, phone_change_requests, data_rights_requests.
  - M03 (12): doctors, doctor_qualifications, doctor_credentials, doctor_approval_reviews, departments, specialities, doctor_specialities, schedule_templates, schedule_exceptions, slots, duty_shifts, duty_shift_members.
  - M04 (10): bookings, booking_status_history, queue_entries, assist_sessions, intake_form_templates, intake_forms, voice_notes, danger_sign_checks, referrals, no_show_records.
- Requirement ids served (the data part; each feature WP finishes its own FR): FR-FND-01, 04, 05, 06, 07, 09, 11, 12, 14; FR-ACC-03 to 08, 10 to 18; FR-DOC-01 to 08; FR-BKG-01 to 04, 07 to 09, 11 to 14; BR-03, BR-12; NFR-09 (append-only); RT-03, 04, 06, 08, 09, 11, 17, 18, 27, 30, 31, 40, 42, 43, 50 (each RT rule that spec/02 turns into a constraint).
- Layers touched: database (migrations, constraints, triggers, indexes), Domain models only (`app/Modules/{Foundation,Accounts,Doctors,Booking}/Models`), factories, one small Core addition (blind index), tests. No Action, controller, route or screen.
- Global components reused: `HasPublicUuid`, `core_refuse_change()` (append-only), `Clock`, `SchemaConventionsTest`, `AuditContext`, check script and CI from WP-01/02. New shared pieces built once here: `Core\Crypto\BlindIndex`, `Core\Database\Casts\PgArray`.

## Decisions Joy handed to me on 12 Dec ("take the best software end decision, proceed that way")

1. **Digit grouping: a setting, default lakh.** New setting `lang.number_grouping` (enum `lakh` | `international`, default `lakh`, effect now, admin may change). Screens show "12,50,000৳". Why: Bangladeshi patients, banks and accountants read lakh grouping, and BR-08 says business display rules are settings, so a later change needs no code. Exports stay plain integers without separators, so a spreadsheet never misreads them. `MoneyFormat` (WP-02) reads the setting; tests cover both styles and both digit sets. Not in spec/08 yet: listed under spec changes below.
2. **Clock: 12 h with am/pm**, as already built in WP-02 (`DateFormat::TIME = 'g:i a'`). No change.
3. **Departure 7 of WP-02 confirmed:** a failed request releases its idempotency key and the retry runs again (it is not replayed). Money and bookings are protected by business uniqueness in the database, not by the key alone: this WP adds the booking guard (one live booking per slot, below); the WP-04 plan adds one payment per gateway transaction id and one refund per payment and reason.
4. **Token-book account types (C-22)** stay as the WP-02 assumption (T1000 expense, T2000 liability, T3000/T3100 revenue). They only matter when real token money moves (WP-14) and need the accountant's eye before WP-13; not blocking.

## Decisions taken in this plan (yours to overrule at "accept plan")

1. **Foreign keys to tables built later** (consults, checkouts, refunds, critical alerts, areas, AI drafts, entitlement usages) are plain `uuid` columns now; the WP that creates the target adds the FK. Each one is listed in `app/Core/README.md` "FKs added later" and in a test that fails if a listed FK is still missing once its target table exists. List: `persons.upazila_id`, `bookings.upazila_id` -> areas (WP-05); `person_conditions.consult_id`, `consent_records.consult_id`, `bookings.parent_consult_id`, `referrals.from_consult_id`, `assist_sessions.consult_id` -> consults (WP-04); `bookings.checkout_id` -> checkouts (WP-04); `bookings.critical_alert_id` -> critical_alerts (WP-04); `queue_entries.refund_id`, `no_show_records.refund_id` -> refunds (WP-04); `bookings.entitlement_usage_id` -> entitlement_usages (WP-05); `voice_notes.summary_draft_id` -> ai_drafts (WP-05). Polymorphic columns get no FK by design (the Action checks them): `user_roles.scope_id`, `access_grants.grantee_id`, `privacy_rules.item_id`, `consent_records.target_id`, `emergency_accesses.context_id`, `fraud_signals.subject_id`.
2. **The WP-02 "FKs added later" items:** `files.owner_person_id` -> persons and `access_logs.person_id` -> persons are added now, and `access_logs.emergency_access_id` -> emergency_accesses. `access_logs.user_id` stays WITHOUT a FK, like `audit_logs.actor_user_id`: a FK there needs an extra index on the biggest append-only table only to make user deletes slower, and users are never deleted (they become tombstones, RT-11).
3. **Roles get two columns spec/02 lacks:** `code` (PAT, FAD, DEP, CG, DOC, DUT, SUP, HW, PU, OPS, FIN, CE, ML, ADM, APR, from spec/03 section 2; settings such as `two_step.roles_may_disable` store these codes) and `account_kind` (which login kind may hold the role). Without them the "role must match the account kind" rule of spec/02 `users` cannot be checked by the database. The 15 system roles are seeded now (RoleSeeder); the permission catalogue and the matrix are seeded in WP-07, where they are enforced.
4. **Database guards that need only data are triggers now:** role kind matches account kind (`user_roles`); a `persons.user_id` must be a patient account and a `doctors.user_id` a doctor account (spec says so in words, not as a constraint); the last-adult rule (`family_members`); a published consent text is frozen (`consent_documents`); a duty shift may not overlap the doctor's held or booked slot (`duty_shift_members`); append-only on `deletion_logs`, `doctor_approval_reviews`, `booking_status_history`, `consent_records`; `emergency_accesses` refuses DELETE and any UPDATE except the review columns and `patient_notified_at`, each set once.
5. **Not a trigger: "granting a role outside the may-disable list turns two-step back on".** Spec/02 puts it in a trigger that also writes an audit row; a trigger cannot write a valid audit row (only `AuditLogger` writes `audit_logs`, an architecture rule, and its personal-value HMAC key is kept out of the database). It moves to the GrantRole Action in WP-07, in the same transaction, with a test. Recorded as a spec change.
6. **The starter kit's sign-in columns stay until WP-07** (`name`, `password`, `remember_token`, `email_verified_at`, `two_factor_secret`, `two_factor_recovery_codes`, `two_factor_confirmed_at`, table `password_reset_tokens`), so sign-up and log-in keep working until the phone code + PIN sign-in replaces them. They are nullable where the spec allows no value, listed in `app/Modules/Foundation/README.md` under "Removed in WP-07", and a test fails if any of them still exists once WP-07's sign-in routes exist. The spec's "no password column" (RT-18) is met at the end of WP-07, not here. Registration sets `account_kind = 'patient'`.
7. **A system user** (fixed id, kind `staff`, status `locked`, email `system@biohealth.invalid`, no phone, no PIN, no roles) is seeded, so rows written by jobs have a real author. The two seeded notification templates move from the nil uuid to it (WP-02 departure 9).
8. **Models: one plain model per table** in its module's `Models` folder (final, `HasPublicUuid`, casts, relations inside the same module only). Cross-module links stay uuid attributes, because the module rule says a module never uses another module's models. No business method in a model. Factories in `database/factories`, one per table, `is_sample = true`, sample BMDC numbers `SAMPLE-...`.
9. **Blind index** `Core\Crypto\BlindIndex::of(purpose, value)`: HMAC-SHA256 with its own key `BLIND_INDEX_KEY` (not the app key, not the audit key), with the purpose mixed in so a phone hash never equals a NID hash of the same digits. Used for `users.phone_hash`, `otp_codes.phone_hash`, `person_identities.nid_hash`, `phone_change_requests.*_phone_hash`. Callers pass an already normalised value (E.164 phone); phone normalising is WP-07. Key rotation means re-hashing every row: a later ops task, recorded in README.
10. **No row level security in this WP.** spec/01 F8 records the PostgreSQL feature, but spec/02 and spec/03 name no RLS policy; access control is the deny-by-default Policy layer plus the restricted database user at deploy. If a later spec change asks for RLS, it is its own CR.
11. **Booking numbers** (`BK-2026-000123`): the column and its UNIQUE are built now; the generator (a PostgreSQL sequence, Dhaka calendar year in the prefix, gaps allowed) comes with the booking Action in WP-12.
12. **Extensions** `citext`, `btree_gist` and `pg_trgm` are created by the first WP-03 migration (local and CI run as the database owner); the deploy WP grants them on the server.

## Files that change (all NEW unless marked)

Database, `apps/server/database/migrations/` (one per group, each reversible, dated 2026_12_12_*):
- `000010_create_extensions` (citext, btree_gist, pg_trgm)
- `000100_complete_users_table` (a new ALTER migration, not an in-place edit: the WP-02 migrations are in review and CI has run them. Spec columns, CHECKs, partial UNIQUEs, email to citext, starter `email` UNIQUE replaced by `(email, account_kind)`)
- `000110_create_roles_tables` (roles, permissions, role_permissions, user_roles + kind trigger), `000120_create_two_factor_and_otp_tables`, `000130_create_device_sessions_table` (+ `personal_access_tokens.device_session_id` FK CASCADE, MODIFIED by ALTER), `000140_create_foundation_ops_tables` (emergency_accesses, deletion_logs, backup_runs, service_checks, fraud_signals, export_jobs)
- `000200_create_persons_tables` (persons, person_identities, person_allergies, person_conditions + kind trigger), `000210_create_family_tables` (family_groups, family_members + last-adult trigger, caregiver_links), `000220_create_access_tables` (access_grants, privacy_rules), `000230_create_consent_tables` (consent_documents + freeze trigger, consent_records, view `consent_current`), `000240_create_account_request_tables` (phone_change_requests, data_rights_requests)
- `000300_create_doctor_tables` (doctors + kind trigger, qualifications, credentials, approval reviews), `000310_create_speciality_tables` (departments, specialities, doctor_specialities), `000320_create_schedule_tables` (schedule_templates, schedule_exceptions, slots with the generated `during` range and the EXCLUDE guard), `000330_create_roster_tables` (duty_shifts, duty_shift_members + overlap trigger)
- `000400_create_booking_tables` (bookings, then `slots.booking_id` FK, booking_status_history, queue_entries), `000410_create_booking_detail_tables` (assist_sessions, intake_form_templates, intake_forms, voice_notes, danger_sign_checks, referrals, no_show_records)
- `000500_add_kit_foreign_keys` (decision 2)
- Seeders: `Foundation/RoleSeeder.php`, `Foundation/SystemUserSeeder.php`; `DatabaseSeeder.php` and `Core/NotificationTemplateSeeder.php` (MODIFIED); `Core/SettingDefinitionSeeder.php` (MODIFIED: `lang.number_grouping`)
- Factories: one per new model, `UserFactory.php` (MODIFIED: kind, phone via BlindIndex)

Server code, `apps/server/app/`:
- `Core/Crypto/BlindIndex.php`, `Core/Database/Casts/PgArray.php` (text[] and uuid[] to PHP arrays and back), `Core/Money/MoneyFormat.php` (MODIFIED: grouping by setting), `Core/README.md` (MODIFIED: new tools, FK list updated)
- `Modules/Foundation/Models/*`, `Modules/Accounts/Models/*`, `Modules/Doctors/Models/*`, `Modules/Booking/Models/*` (48 models), `Modules/Foundation/README.md` ("Removed in WP-07" list)
- `Models/User.php` (MODIFIED: spec casts; Laravel `Notifiable` removed because its `notifications()` relation points at our differently shaped table, WP-02 departure 14). It stays in `App\Models` for now: Fortify, `config/auth.php` and the starter tests point at it, and it moves to `Modules/Accounts/Models` together with the sign-in rewrite in WP-07 (one move, one breakage window)
- `Actions/Fortify/CreateNewUser.php` (MODIFIED: `account_kind = 'patient'`)

Config and tooling: `config/core.php` (MODIFIED: `blind_index_key`), `.env.example`, `scripts/setup-local.ps1`, `phpunit.xml`, CI env (MODIFIED: `BLIND_INDEX_KEY`); `scripts/spec-columns.py` (reads spec/02 sections 2 to 5 and writes `tests/Schema/spec02-m01-m04.json`, the column list a test compares with the real database).

Tests, `apps/server/tests/`:
- `Schema/SpecColumnsTest.php` (every spec table and column exists with the spec type and nullability; known departures listed in one allow-list with the departure number)
- `Schema/SchemaConventionsTest.php` (MODIFIED, runs over EVERY table, so WP-04 and WP-05 inherit it): uuid key with `uuidv7()` default (join tables excepted by name); every FK column is the leading column of an index; every `*_taka` is bigint with a `>= 0` CHECK unless listed as a signed balance; no float, real or numeric column anywhere; every `status` / `kind` / `type` text column has a CHECK; `*_enc` is text, `*_hash` is bytea; tables that hold people, doctors or partners have `is_sample`
- `Feature/Schema/{Foundation,Accounts,Doctors,Booking}*Test.php`: each CHECK refuses one bad value (data-driven), each partial UNIQUE, each trigger (both the refused and the allowed case), FK RESTRICT on a person with records, tombstone CHECKs, append-only refused for UPDATE, DELETE and TRUNCATE
- `Feature/Schema/ConcurrencyTest.php` (real commits on two connections, like the WP-02 ledger test): two holds on one open slot, exactly one wins; two live bookings on one slot, exactly one survives; two overlapping slots for one doctor refused by the EXCLUDE guard
- `Feature/Schema/IndexUseTest.php`: EXPLAIN with `enable_seqscan = off` proves an index serves each "Q:" query of spec/02 for these tables (latest OTP code, my bookings, doctor today queue, next open slot, next patient in the instant queue, consent current state, devices list, review queue)
- `Unit/Core/BlindIndexTest.php`, `Unit/Core/PgArrayTest.php`, `Unit/Core/MoneyFormatTest.php` (MODIFIED: lakh and international, Latin and Bangla digits)
- `Feature/Accounts/EncryptionTest.php`: `phone_enc` is ciphertext in the database and plain through the model; lookup by blind index finds the account; same phone with another account kind allowed, same kind refused
- `Architecture/RulesTest.php` (MODIFIED): models in `app/Modules/*/Models` are final; a module's model never imports another module's model; only `Core\Crypto` calls `hash_hmac` for blind indexes

Docs: `CLAUDE.md` (MODIFIED only if a new trap comes up), `sdlc/0001-health-app-build/verify-WP-03.md`.

## Order of work

1. Extensions, `BlindIndex`, `PgArray`, `BLIND_INDEX_KEY` in env, setup script, phpunit and CI. Tests first.
2. `lang.number_grouping` setting + `MoneyFormat` change (decision J1). Tests first.
3. `scripts/spec-columns.py` + `SpecColumnsTest` + the extended `SchemaConventionsTest`, committed failing (they list the 48 missing tables). These two tests are the yardstick for steps 4 to 8.
4. M01: users ALTER, roles group + RoleSeeder, two-factor and OTP, device sessions + token column, ops tables; system user. Proof: starter-kit tests still green, sign-up and log-in in the browser still work.
5. M02: persons, family (last-adult trigger), access, consent (freeze trigger, `consent_current` view), requests.
6. M03: doctors (kind trigger), specialities, schedules and slots (EXCLUDE), roster (overlap trigger).
7. M04: bookings (+ `slots.booking_id` FK, partial UNIQUE on slot), history, queue, details.
8. Kit FKs (decision 2) and the "FKs added later" test.
9. Models, casts, factories for all 48 tables; encryption and blind index tests; `IndexUseTest`; `ConcurrencyTest`.
10. Architecture rules, each proven by a planted violation that fails and is removed.
11. `php artisan migrate:fresh --seed`, then `migrate:rollback` to zero, then migrate and seed again, on the local database only.
12. `pwsh scripts/check.ps1` green, CI green, verify-WP-03.md with the outputs, fresh verifier subagent against this plan, PR (no AI line).

Agents: steps 5, 6 and 7 can run as three parallel agents after step 4, each on its own test database (`-e DB_DATABASE=biohealth_test_<group>`), no commits by agents; the lead reviews, reruns and commits each group in order (M02, M03, M04), as in WP-02.

## Risks

- **Riskiest: the double-booking guards** (EXCLUDE on slots, partial UNIQUE on bookings, the conditional hold UPDATE). A gap here becomes two patients in one slot. Defence: the guard lives in the database, proven by the two-connection `ConcurrencyTest`, not by a single-session test that RefreshDatabase would fool (CLAUDE.md trap: deferred triggers never fire without a commit). Option rejected: an app-level lock only (Valkey lock): it fails open when the cache is down.
- **The users change breaks the starter kit's sign-in.** Defence: decision 6 keeps its columns; the 1,002 existing tests and a browser sign-up and log-in run after step 4.
- **Triggers on hot paths slow the booking path.** The overlap and kind triggers each do one indexed lookup. Defence: `IndexUseTest` covers the lookups; WP-12 measures booking time under load.
- **Spec column drift** (a column missed or typed differently across 48 tables). Defence: `SpecColumnsTest` compares the live database with the spec text itself, with every departure named.
- **Circular FK** `slots.booking_id` <-> `bookings.slot_id`: slots are created first, bookings next, then the slots FK is added in the bookings migration; the rollback drops it first. Proven by step 11.
- **Stacked branch:** if PR #5 changes in review, WP-03 is rebased on it before its own PR.

## Proof

- `pwsh scripts/check.ps1` exit 0 (Pint, Larastan level 7, all tests on PostgreSQL, JS checks, build); CI green.
- `SpecColumnsTest`: 48 tables + users, every spec column present; allow-list = only the departures named in this plan.
- Literal test output for: two parallel holds on one slot (one wins), overlapping slots refused, last-adult rule, consent text frozen after publish, role kind mismatch refused, append-only refused, tombstone CHECKs, FK RESTRICT, blind index lookup, phone ciphertext in the database.
- Each new architecture rule shown failing on a planted violation, then passing.
- `migrate:fresh --seed` -> rollback to zero -> migrate + seed again, all clean.
- Browser: sign-up and log-in still work after step 4.
- Fresh-context verifier subagent against this plan; its report pasted in verify-WP-03.md.

## Rollback

Close the PR without merging; `wp/02-core-kit` and `main` are untouched. Locally: `php artisan migrate:fresh` on the previous branch rebuilds the database (local only; no other database has these tables).

## Spec changes this plan carries (CR list for the next gate)

spec/02: `roles.code` + `roles.account_kind` (decision 3); kind triggers on `persons.user_id` and `doctors.user_id` (decision 4); the two-step-on-role-grant rule moves from a trigger to the GrantRole Action (decision 5); starter sign-in columns live until WP-07 (decision 6); the system user (decision 7). spec/08: new setting `lang.number_grouping` (decision J1). Added during the build: `consent_current` per purpose (departure 4), the wider consent freeze (5), the last-adult trigger shape (6), the FKs spec/02 omits (9), guard 2 status list (15), the slot and booking agreement (16, 22, 25, 26), the role kind freeze (18), role restore checked (23), consent never stored retired (24).

## Departures during the build (lead decisions, 12 Dec 2026)

1. **System user and the 15 system roles are inserted by migrations** (000105, 000110), not seeders: tests run migrations, never seeders, and both are structural (FKs and triggers depend on them). `NotificationTemplate::SEEDED_BY` now points at the system user instead of the nil uuid.
2. **Two Core pieces not in the file list:** `Core/Database/Casts/Bytea` (PDO cannot bind raw bytes safely; written as `\x` hex like WP-02's StoredFile) and the `Core/Database/ModuleRecord` trait (uuid key, microsecond times, deny-by-default `scopeVisibleTo()`), used by every module model and enforced by an architecture rule.
3. **`SchemaConventionsTest` stays at its WP-02 path** (`tests/Feature/Core/Database/`), extended with the WP-03 rules; the `is_sample` rule is enforced through `SpecColumnsTest` (the spec text names which tables carry it).
4. **`consent_current` keeps one current row per person, key AND purpose** (RT-42). As spec/02 words it (`DISTINCT ON (person_id, key)`), a withdrawal of `ai_listening` alone would read as the whole document withdrawn. Spec change, CR list below.
5. **Consent freeze is wider than asked:** besides the 7 named columns, `is_required`, `signup_tick`, `published_at` and `published_by` are frozen once published (they are part of what the person agreed to); published cannot go back to draft, retired cannot be republished, and a published or retired text cannot be deleted ("never deleted (evidence)").
6. **Last-adult rule is an AFTER constraint trigger** (INSERT, UPDATE, DELETE; DEFERRABLE INITIALLY IMMEDIATE), not "BEFORE UPDATE OF left_at": a constraint trigger cannot be BEFORE, and checking the group's state after the change also covers deleting, demoting or moving the adult row. It locks the group row (`FOR NO KEY UPDATE`) so two adults leaving at once cannot both pass; that race has no two-connection test yet (WP-08 Actions plan).
7. **Extra guard triggers:** `users_person_kind_guard` (a login with a persons row stays a patient), a doctor's login cannot change `account_kind`, and moving a duty shift's times re-checks the RT-27 overlap.
8. **Extra CHECKs** (pair rules, non-negative counts, `valid_until > valid_from`, purpose lists, hash lengths, `review_pair` on emergency_accesses), each named `<table>_..._check`, each tested; the full list is in each migration's header.
9. **FKs spec/02 omits:** `consent_records.given_by_user_id` -> users RESTRICT; `consent_documents.published_by` -> users SET NULL; `doctors.approved_by` and `doctor_credentials.verified_by` -> users SET NULL (migration 000500). `consent_records.device_session_id` has NO FK on purpose (device sessions are pruned, consent records kept for years).
10. **Extra indexes:** full `bookings(slot_id)` next to the guard-2 partial UNIQUE (the slot prune job's RESTRICT check must find cancelled bookings too); full `family_members(person_id)` and `caregiver_links(person_id)` for the persons RESTRICT check. The "Q: family list" index is not duplicated: the partial unique `family_members_active_unique` serves it.
11. **`emergency_accesses.reviewed_by` SET NULL is in effect refused:** the review-only trigger refuses a value-to-NULL change. Accepted: users are tombstoned, never deleted.
12. **TRUNCATE on an append-only table that another table references** (consent_records, emergency_accesses) is refused by PostgreSQL's FK rule before the trigger; `TRUNCATE ... CASCADE` reaches the append-only trigger. Both are tested.
13. **WP-02 tests touched:** AccessLoggerTest, AppendOnlyTest and FileStoreTest now create real persons (and an emergency access), because `files.owner_person_id` and `access_logs.person_id` are real FKs since 000500.
14. **Formatting:** `scripts/spec-columns.py` writes 4-space JSON so `vp fmt` (scripts/check.ps1) accepts the regenerated yardstick.

From verifier round 1 (tests first, 1e6e716):

15. **Guard 2 covers every status that holds a slot:** the partial UNIQUE is now `WHERE status IN ('pending_payment','confirmed','in_queue','assigned','in_call','completed')`. spec/02 listed four, so a slotted booking in `assigned` or `in_queue` could sit next to a confirmed one. Spec change.
16. **Slot and booking always agree** (triggers `bookings_slot_guard`, `slots_booking_guard`): a booking with a slot names that slot's doctor; a live booking never sits on a void slot; a slot carrying a live booking cannot be voided; `slots.booking_id` only names a booking of that same slot. The booking side locks the slot row FOR SHARE, so a void in flight is waited for. Spec change.
17. **Last-adult rule holds at every isolation level:** the trigger now makes a no-op UPDATE of the group row instead of only locking it. At READ COMMITTED the second leaver waits and then sees the first leave; at REPEATABLE READ it gets a serialization error. Proven by a two-connection race at both levels.
18. **Role kind is frozen while held:** `roles_kind_change_guard` refuses changing `account_kind` or `has_login` of a role with active holders; `user_roles_kind_guard` reads the role and user rows FOR SHARE.
19. **Consent and emergency gaps closed:** a draft cannot go straight to retired; a published text cannot change its id; an emergency access stored as reviewed must name its reviewer (`emergency_accesses_reviewer_check`).
20. **IndexUseTest accepts either of two spec indexes** that serve "roles at login" (`user_roles_user_active_index`, `user_roles_active_unique`); which one the planner picks depends on table statistics. It failed in a serial full run.
21. **Plan file list vs build:** 47 module models, not 48 (`role_permissions` is a pure pivot reached through `belongsToMany`, no model or factory); `DoctorSpeciality` is a Pivot without ModuleRecord (documented arch-rule exception); the planned `tests/Feature/Accounts/EncryptionTest.php` lives in `FoundationSchemaTest` (phone ciphertext, blind index lookup); the CI env change for `BLIND_INDEX_KEY` was not needed (phpunit.xml supplies the test key); `notification_templates.edited_by` -> users is in migration 000500 with the departure-9 FKs.

From verifier round 2 (tests first, f610cf1):

22. **The slot side of the agreement:** a slot carrying a live booking cannot be voided, given another doctor or moved in time; a booking must start when its slot starts; a booking cannot leave a slot whose `booking_id` still names it. The booking trigger now makes a no-op UPDATE of the slot row (not only FOR SHARE), so a concurrent void at REPEATABLE READ gets a serialization error. Together with item 25 the agreement holds from both sides and on every write path.
23. **Restoring a revoked role is checked again:** `user_roles_kind_guard` also fires on `revoked_at` and skips only revoked rows.
24. **A consent text is never stored as retired** (INSERT branch of the freeze trigger).

From verifier round 3 (tests first, dad0488):

25. **`slots.booking_id` is a two-column FK** `(booking_id, id) -> bookings (id, slot_id) ON DELETE SET NULL (booking_id)`, with `bookings_id_slot_unique UNIQUE (id, slot_id)`. The trigger check covered UPDATE only and raced (plain reads); the FK refuses a mismatch on INSERT too, and PostgreSQL's FK locking serialises a slot and its booking changing at once (two-connection race, both orders). The triggers stay for clearer messages.
26. **A slot cannot be reopened under a live booking** (it would be offered as free). The hold-release job (WP-12) must expire the unpaid booking before it reopens the slot. This is the SLOT side only: from the booking side a live booking can still be written onto an `open` slot (insert, revive, move); see the carried item.

### Carried to later plans (found in this build, not fixed here)
- **A live booking on an `open` slot, from the booking side** (verifier round 4, MEDIUM, lead decision: carried): inserting, reviving or moving a live booking onto a slot that is `open` (not `held`) is accepted. Never a double booking (guard 2 refuses a second live booking on that slot), but the slot is shown free and the next hold fails at the booking insert. Not closed in the schema because the test fixtures (factories and the raw-SQL race tests) book open slots on purpose; the WP-12 booking and payment Actions must book only a slot their own transaction holds, and WP-12 may add the booking-side refusal together with a held-slot default in the factories.
- **One lock order for slot and booking writes (WP-12):** a writer that updates the slot first and then the booking (expiry job) racing one that updates the booking first (payment confirm; the booking trigger touches the slot row) deadlocks; PostgreSQL aborts one, data stays consistent. The WP-12 Actions take the slot row first, always.
- **Rolling back 000400 on a database holding data** leaves `slots.booking_id` values that the re-run cannot re-key; the plan's rollback is `migrate:fresh` (local only), so a down-then-up with data needs `UPDATE slots SET booking_id = NULL` first.
- **User kind change racing a role grant or restore at REPEATABLE READ** (verifier round 3; the mirror of the role-side item below, likely also `users_person_kind_guard` and the doctor kind lock): the account Actions (WP-07) run at READ COMMITTED, where the FOR SHARE reads hold.
- **One doctor, two live bookings through a slotless booking:** a `follow_up`, `referral` or `report_followup` booking with a doctor and no slot is not covered by the slot guards. The WP-12 booking Action must check the doctor's time, or the spec must require a slot for those kinds.
- **Role kind change racing a grant at REPEATABLE READ** (verifier round 2): the grant reads the role FOR SHARE; a concurrent kind change at REPEATABLE READ can pass. A no-op UPDATE of the role row on every grant would serialise all grants of PAT, so it is not done; the role admin Action (WP-07) runs at READ COMMITTED and changes kinds only of roles nobody holds.
- **An emergency access can be reviewed by its own opener:** the review Action (WP-07/08) must refuse `reviewed_by = user_id`.
- **RT-27 reverse gap (WP-11/12):** the duty guard stops a shift over a held or booked slot, but an open slot inside a duty window can still be held later; the slot-hold Action (or a reverse trigger on slots) must refuse it.
- **Guard 2 covers slot bookings only:** instant bookings (`in_queue`, `assigned`, no slot) are guarded by `queue_entries.booking_id UNIQUE` and the queue Actions (WP-12).
- No CHECK that a `booked` slot has a `booking_id`, that `expires_on >= issued_on`, or on `rate_setting_key` (WP-11 change request if wanted).
- `voice_notes.summary_draft_id` gets FK ai_drafts SET NULL in WP-05; `bookings.cancelled_by` and `booking_status_history.changed_by` stay without an FK (spec names none).
- WP-07: the role-grant two-step rule (decision 5), the starter columns to drop (`app/Modules/Foundation/README.md`).
- **Family groups (spec decision, WP-08):** deleting a group CASCADEs its members, so a dependant can end with no family; a child row can be relabelled `adult` and the last real adult can then leave. Both need a rule in the family Actions (or a spec change to RESTRICT).
- **FKs served only by partial indexes** (12 columns, e.g. `family_members.family_group_id`, `device_sessions.user_id`, `slots.doctor_id`): a parent delete scans the child table. Parents are mostly never deleted (users, doctors tombstone); revisit if a delete path appears.
- The extensions (citext, btree_gist, pg_trgm) stay after a full reset by design (migration header).

## Gate

- [x] Accepted by Joy on 12 Dec 2026, 20:43 Dhaka (chat). His words: "accept plan" (after "take the best software end decision, proceed that way" for decisions J1 to J4)
