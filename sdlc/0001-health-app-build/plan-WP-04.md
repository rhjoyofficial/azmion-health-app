# Plan: WP-04 Schema part 2 (M05 Calls, M06 Prescriptions, M07 Vault, M08 Payments, M09 Notifications and support)

- Change id: 0001-health-app-build, work package WP-04 (reads build-readiness.md accepted 9 Dec 2026, section 5 row WP-04; spec.md accepted 6 Dec 2026; spec/02 sections 1 and 6 to 10; plan-WP-03 decisions 1 and J3 and its "Carried to later plans"; `app/Core/README.md` "FKs added later")
- Status: ACCEPTED 13 Dec 2026, 09:40 Dhaka by delegation (see Gate). Building on `wp/04-schema-part-2`
- Branch: `wp/04-schema-part-2`, cut from `main` at 68928d2 (WP-01 to WP-03 merged)
- Size: L. Needs nothing from Joy: no accounts, no keys

## What you get at the end (plain words)

The second half of the clinical and money database: consults and calls, recordings, prescriptions with their versions and medicines, the health record vault with lab values and critical alerts, every payment table (checkouts, payments, refunds, dues, invoices, payouts, settlement files) and the notification, complaint, support and review tables. As in WP-03 the database itself refuses bad data: a signed prescription cannot be edited, a refund can never return more money than was paid, a payout can never pay a different amount or doctor than the approved request, two prices for the same service at the same time are refused, a published rule list cannot change. Every posting row of the accepted ledger table (spec/02 section 9) is posted by a test through the WP-02 ledger engine (lead RT-01: before any checkout code). Nothing new on screen.

## Requirements and layers

- Delivers spec/02 sections 6 to 10: 56 new tables + 1 counter table (decision 9). The 6 kit tables of these sections (`ledger_accounts`, `journal_entries`, `journal_lines`, `ledger_balances`, `notification_templates`, `notifications`) came with WP-02 and are not rebuilt.
  - M05 Calls (13): consults, consult_checklist_items, call_sessions, call_participants, call_invites, call_drops, call_quality_stats (PARTITIONED), call_messages, recording_mode_rules, recordings, recording_tracks, recording_access_logs, recording_replays.
  - M06 Prescriptions (12): prescriptions, prescription_versions, prescription_items, prescription_tests, prescription_warnings, prescription_shares, follow_up_plans, medication_reminders, medicines, medicine_import_batches, medicine_interactions, medicine_rules.
  - M07 Vault (6): vault_items, upload_sessions, timeline_entries, observations, critical_value_rules, critical_alerts.
  - M08 Payments (14 + 1): fee_schedules, checkouts, checkout_lines, payments, payment_events, refunds, patient_dues, invoices, invoice_lines, withdrawal_requests, payout_runs, payout_items, settlement_imports, settlement_rows; + `invoice_number_counters`.
  - M09 Notifications and support (11): scheduled_notifications, message_logs (PARTITIONED), complaints, complaint_events, support_threads, support_messages, support_tasks, reviews, helplines, hospitals, danger_signs.
- Requirement ids served (the data part; each feature WP finishes its FR): FR-CALL-01 to 11; FR-RX-01 to 14; FR-VLT-01 to 09; FR-PAY-01 to 12; FR-NTF-01 to 08; FR-ADM-03; FR-DPT-03, 09; FR-BKG-06, 11; BR-05, 07, 08, 10, 13; NFR-09, NFR-11; RT-01, 02, 09, 10, 20, 24, 25, 28, 29, 31, 32, 33, 35, 41, 45, 53 (each RT rule spec/02 turns into a constraint).
- Layers touched: database (migrations, constraints, triggers, indexes), Domain models only (`app/Modules/{Calls,Prescriptions,Vault,Payments,Support}/Models`; `scheduled_notifications` and `message_logs` in `app/Core/Notify/Models`, decision 10), factories, tests. No Action, controller, route or screen.
- Global components reused: `ModuleRecord`, `HasPublicUuid`, `Bytea`, `PgArray`, `core_refuse_change()` (append-only), `Partitions` (+ `config/core.php`), `LedgerPoster` + `ChartOfAccounts`, `SchemaConventionsTest`, `SpecColumnsTest` + `scripts/spec-columns.py`, `PendingForeignKeysTest`, the WP-03 race helpers (`raceConnection`, `raceTry`), check script and CI. New shared piece: one trigger function `core_rule_entry_guard()` for the five rule-data tables (decision 6).

## Decisions taken in this plan (Joy delegated them on 13 Dec; each is listed again at the gate)

1. **Foreign keys to WP-05 tables are plain `uuid` now**, listed in `app/Core/README.md` and in `PendingForeignKeysTest` (it fails once a target exists without its FK): `prescription_versions.ai_draft_id` -> ai_drafts; `prescription_shares.partner_id`, `hospitals.partner_id` -> partners; `prescription_shares.service_order_id`, `vault_items.service_order_id` -> service_orders; `critical_alerts.doctor_chat_id` -> doctor_chats; `checkouts.loyalty_tier_id` -> loyalty_tiers; `patient_dues.booking_intervention_id` -> booking_interventions; `helplines.area_id`, `hospitals.upazila_id` -> areas.
2. **The WP-03 pending FKs to WP-04 tables are added now** (consults x5, checkouts x1, critical_alerts x1, refunds x2), and the list in README and `PendingForeignKeysTest` shrinks to the WP-05 ones.
3. **Every user reference gets a FK to `users`** (RESTRICT when NOT NULL, SET NULL when nullable), also where spec/02 names none (`decided_by`, `approved_by`, `requested_by`, `moderated_by`, `resolved_by`, `imported_by`, `created_by`, `paused_by`, `assigned_to`, `by_user_id`, `sender_user_id`, ...). Exceptions by design: `recording_access_logs.user_id` and `recording_access_logs.recording_id` (an audit log that outlives what it records, like `access_logs`), the partitioned `call_quality_stats` and `message_logs`, and polymorphic columns (`checkouts.purpose_id`, `checkout_lines.payee_id`, `timeline_entries.ref_id`, `scheduled_notifications.ref_id`, `recording_access_logs.basis_id`). `scheduled_notifications.notification_id` has no FK: `notifications` is partitioned and its key is `(id, created_at)`.
4. **Records that belong together are tied by composite FKs, not triggers** (WP-03 lesson: a pointer between two tables = composite FK):
   - a consult names its booking's patient: `(booking_id, person_id) -> bookings (id, person_id)`; and its doctor: `(booking_id, doctor_id) -> bookings (id, doctor_id) ON UPDATE CASCADE DEFERRABLE INITIALLY DEFERRED`, so a pass to another doctor (booking moves) carries the consult with it in the same transaction;
   - a prescription names its consult's patient and doctor: `(consult_id, person_id)` and `(consult_id, doctor_id) -> consults`;
   - `prescriptions.current_version_id` is a version of that same prescription: `(current_version_id, id) -> prescription_versions (id, prescription_id) DEFERRABLE INITIALLY DEFERRED`;
   - a refund's payment belongs to the refund's checkout: `(payment_id, checkout_id) -> payments (id, checkout_id)`; same for an invoice's payment and refund;
   - a payout item pays exactly its request: `(withdrawal_request_id, doctor_id, amount_taka) -> withdrawal_requests (id, doctor_id, amount_taka)`; the request's back pointer `(payout_item_id, id) -> payout_items (id, withdrawal_request_id)`.
   Each needs a UNIQUE on the target column set (`bookings (id, person_id)`, `bookings (id, doctor_id)` and so on): small extra indexes, listed in the migration headers.
5. **`consults.doctor_id` may be NULL while an instant booking waits** (spec conflict: the consult is created WITH the booking, RT-31, but an instant booking has no doctor until one is assigned): `CHECK (doctor_id IS NOT NULL OR status IN ('pending_payment','waiting','cancelled'))`. Spec change.
6. **Rule-data rows are frozen once their rule set leaves draft** (`medicine_rules` says so; `critical_value_rules`, `helplines`, `hospitals` and `danger_signs` are rule data of the same rule sets, spec/08 section 3.2, so the same rule applies). One shared trigger `core_rule_entry_guard()` refuses INSERT, UPDATE and DELETE unless the rule set is `draft`, and refuses an entry whose rule set is of another kind (a danger sign inside a medicine list). It reads the rule set row FOR SHARE: the status change is itself a write on that row, so the lock decides the order at every isolation level (proven by a two-connection race at READ COMMITTED and REPEATABLE READ).
7. **Signed prescriptions are immutable** exactly as spec/02 says (BEFORE UPDATE/DELETE on versions; children refuse writes when the parent version is signed), plus: a signed version must carry `signed_by_doctor_id`, `signature_method`, `content_hash` (32 bytes) and `signed_device_session_id` (CHECK), and the signing doctor is the prescription's doctor (trigger). Version numbers are dense per prescription is NOT enforced (the Action does it).
8. **Money guards in the database** (beyond the spec CHECKs, which are all built):
   - refunds never exceed the money paid: a constraint trigger on `refunds` sums the live refunds (`requested`, `approved`, `initiated`, `succeeded`) of the checkout and refuses if the sum passes `checkouts.money_paid_taka`; it makes a no-op UPDATE of the checkout row so two refunds at once serialise (WP-03 lesson: a lock-only guard fails at REPEATABLE READ). Two-connection race test at both levels;
   - one payment per gateway transaction (`payments.tran_id UNIQUE`, spec) and, as promised in plan-WP-03 J3, one live refund per checkout and automatic reason: `UNIQUE (checkout_id, reason_code) WHERE status NOT IN ('failed','rejected') AND reason_code NOT IN ('complaint','admin')` (a rule-made refund retried by a job cannot run twice; human refunds may repeat and are two-person approved above the threshold);
   - one open withdrawal per doctor (spec partial UNIQUE), two people on a payout run (spec CHECK), no two prices at once (spec EXCLUDE on `fee_schedules`);
   - `checkouts` total, token and refund CHECKs exactly as spec/02.
9. **Gap-free invoice numbers need a counter row** (spec/02 `invoices`: "a counter row locked at issue") that spec/02 never defines: new table `invoice_number_counters (kind, year, last_no)`, primary key `(kind, year)`, no uuid (listed as a keyed table in `SchemaConventionsTest`). The issuing Action (WP-13) locks the row. Spec change.
10. **Module homes:** M05 `Calls`, M06 `Prescriptions`, M07 `Vault`, M08 `Payments`, M09 `Support`. `scheduled_notifications` and `message_logs` belong to the Notify tool (`app/Core/Notify/Models`), which already owns templates and notifications and will write the SMS log; the log channel is wired to `message_logs` in WP-15, not here.
11. **Numeric columns that are not money are allowed by name** (spec/02 asks for them): `prescription_items.dose_morning/noon/night` numeric(3,1), `observations.value_num/ref_low/ref_high` and `critical_value_rules.low_critical/high_critical` numeric(14,4), `hospitals.lat/lng` numeric(9,6). `SchemaConventionsTest` keeps refusing numeric everywhere else and refuses numeric on any `*_taka` column.
12. **`call_invites.code_hash` is `bytea`** (spec says text): the convention says every `*_hash` is bytea, and a SHA-256 of the invite code is 32 raw bytes. Spec change.
13. **Partitioned tables** `call_quality_stats` (on `minute`) and `message_logs` (on `created_at`) join `config/core.php` partitions; the migration makes the months from `first_month`, the `core:partitions` job keeps three months ready (WP-02 tool, test extended).
14. **Number generators** (`RX-`, `CMP-`, `RCT-`/`INV-`/`CRN-`) and the QR token come with their Actions (WP-17, WP-15, WP-13); the columns and UNIQUEs are built now.
15. **No seeding in this WP** beyond what tests need: medicines, interactions, rule data, fee schedules and sample people come with the WP-05 sample data seeders.

## Files that change (all NEW unless marked)

Database, `apps/server/database/migrations/` (dated 2026_12_13_*; each reversible):
- `000600_create_consult_tables` (consults, consult_checklist_items; bookings gets `UNIQUE (id, person_id)` and `UNIQUE (id, doctor_id)`), `000610_create_call_tables` (call_sessions, call_participants, call_invites, call_drops, call_quality_stats partitioned, call_messages append-only), `000620_create_recording_tables` (recording_mode_rules, recordings, recording_tracks, recording_access_logs append-only, recording_replays)
- `000700_create_medicine_tables` (medicine_import_batches, medicines with trigram indexes, medicine_interactions, medicine_rules + `core_rule_entry_guard()`), `000710_create_prescription_tables` (prescriptions, prescription_versions + immutability triggers, the deferred current-version FK, items, tests, warnings), `000720_create_prescription_follow_tables` (prescription_shares, follow_up_plans, medication_reminders)
- `000800_create_vault_tables` (vault_items, upload_sessions, timeline_entries), `000810_create_observation_tables` (observations, critical_value_rules, critical_alerts)
- `000900_create_fee_and_checkout_tables` (fee_schedules with EXCLUDE, checkouts, checkout_lines), `000910_create_payment_tables` (payments, payment_events append-only, refunds + sum guard, patient_dues), `000920_create_invoice_tables` (invoice_number_counters, invoices, invoice_lines), `000930_create_payout_tables` (withdrawal_requests, payout_runs, payout_items + mutual composite FK, settlement_imports, settlement_rows)
- `001000_create_notification_schedule_tables` (scheduled_notifications, message_logs partitioned), `001010_create_support_tables` (complaints, complaint_events, support_threads, support_messages, support_tasks, reviews), `001020_create_emergency_rule_tables` (helplines, hospitals, danger_signs)
- `001100_add_wp04_cross_foreign_keys` (FKs between the five groups, for example `call_drops.refund_id`, `call_drops.support_task_id`, `vault_items.prescription_version_id`, `prescription_items.prior_evidence_vault_item_id`, `critical_alerts.followup_booking_id`, and the WP-03 pending FKs of decision 2)
- Factories: one per model.

Server code, `apps/server/app/`:
- `Modules/{Calls,Prescriptions,Vault,Payments,Support}/Models/*` (one plain final model per table, `ModuleRecord`, casts incl. `encrypted` for every `*_enc`, `Bytea` for every `*_hash`, `PgArray` for arrays, relations inside the module only), `Core/Notify/Models/{ScheduledNotification,MessageLog}.php`, each module a short `README.md`.
- `Core/README.md` (MODIFIED: FK lists), `config/core.php` (MODIFIED: partitions).

Tooling: `scripts/spec-columns.py` (MODIFIED only if a spec line in sections 6 to 10 needs a new reading rule), `tests/Schema/spec02-columns.json` (regenerated for sections 2 to 10).

Tests, `apps/server/tests/`:
- `Feature/Core/Database/SchemaConventionsTest.php` (MODIFIED: numeric allow-list, keyed-table list), `Feature/Schema/SpecColumnsTest.php` (yardstick now sections 2 to 10; allow-list grows only by the departures named here), `Feature/Schema/PendingForeignKeysTest.php` (MODIFIED)
- `Feature/Schema/{Calls,Prescriptions,Vault,Payments,Support}SchemaTest.php`: each CHECK refuses one bad value (data-driven), each partial UNIQUE, each trigger (refused and allowed case), each composite FK (mismatch refused), append-only refused for UPDATE, DELETE and TRUNCATE, FK RESTRICT on a parent with children
- `Feature/Core/Ledger/PostingRulesTest.php`: every row of the spec/02 posting table (1, 1t, 2, 2s, 3, 4, 5, 6, 6t, 7, 7t, 8, 9, 10, 11, 12, 13t, 14t, 15, 16, 17, 18a to 18e) posted through `LedgerPoster` with the spec amounts; balances after the example basket match the spec; row 8 leaves `2110` at -231 and the engine allows it; the balance trigger refuses each row with one line changed by 1 taka
- `Feature/Schema/ConcurrencyTest.php` (MODIFIED): two refunds at once on one checkout that together pass the money paid, exactly one survives (READ COMMITTED and REPEATABLE READ); two open withdrawals for one doctor, one survives; rule entry insert racing the rule set going to review (both orders, both levels); two current versions pointed at once
- `Feature/Schema/IndexUseTest.php` (MODIFIED): EXPLAIN with `enable_seqscan = off` for every "Q:" query of sections 6 to 10 (doctor's past consults, patient's consults, live ops board, recording mode lookup, recording retention sweep, my prescriptions, medicine search as the doctor types (trigram), vault list, timeline page, one value over time, duty doctor alert list, escalation job, fee lookup, checkout of a booking, payment timeout job, refund queue, open dues at quote, finance dues list, recon queue, reminder dispatch job, SMS log lookup, complaints queue, my complaints, support inbox, review approval queue, emergency hospital list)
- `Feature/Core/Database/PartitionsTest.php` (MODIFIED: the two new partitioned tables)
- `Architecture/RulesTest.php` (MODIFIED only if needed: the new modules fall under the existing model rules)

Docs: `sdlc/0001-health-app-build/verify-WP-04.md`, `CLAUDE.md` (only if a new trap comes up), the Bangla journey document (new WP-04 section).

## Order of work

1. Regenerate the yardstick for sections 2 to 10; `SpecColumnsTest` and the extended `SchemaConventionsTest` committed failing (they list the 56 missing tables). Posting-rules test committed (it needs only the WP-02 engine; it may pass at once, which is itself the proof RT-01 asks for).
2. Four groups built in parallel by agents, each on its own test database, each with its migrations, models, factories and schema test; no agent commits: (A) M05 + M07, (B) M06, (C) M08, (D) M09. Columns that point into another WP-04 group are plain `uuid` in the group migration; their FKs come in step 3.
3. Lead: review and commit each group in order (M05, M06, M07, M08, M09), then `001100` cross FKs, `PendingForeignKeysTest`, README.
4. Lead: `ConcurrencyTest` additions, `IndexUseTest` additions, partitions test.
5. `migrate:fresh --seed`, `migrate:reset` to zero, migrate and seed again (local database only).
6. `pwsh scripts/check.ps1` green, serial and parallel test runs, CI green, verify-WP-04.md with the outputs, fresh-context verifier rounds until VERIFIED (failing tests committed first, never edited by the fix), PR to `main` (no AI line).

## Risks

- **Riskiest: the money guards** (refund sum, payout item = request, checkout arithmetic). A gap here pays out money twice or refunds more than was paid. Defence: the guards live in the database, proven by two-connection races that really commit at both isolation levels, plus the full posting table through the engine.
- **Signed prescription edited** (legal record). Defence: triggers on the version and on every child table, each tested for UPDATE, DELETE and child INSERT after signing.
- **Composite FKs on the hot `bookings` table** add two indexes. Defence: they are narrow (two uuids); WP-12 measures the booking path.
- **The doctor cascade (decision 4)** moves the consult when the booking moves; a cascade into a table with its own triggers can surprise. Defence: a test passes a booking to another doctor and reads both rows back; the consult has no trigger on `doctor_id`.
- **Spec column drift across 56 tables.** Defence: `SpecColumnsTest` against the spec text, every departure named.
- **Parallel agents on one working tree.** Defence: each group owns its own files and database; shared files (yardstick, conventions test, README, config) are changed by the lead only.

## Proof

- `pwsh scripts/check.ps1` exit 0; full suite serial and parallel; CI green on the PR.
- `SpecColumnsTest`: every spec table of sections 2 to 10 present with spec types; allow-list = only the departures named in this plan.
- Literal output of: the posting table test, the refund sum race (both levels), the payout composite FK, signed prescription refusals, rule entry freeze race, `fee_schedules` overlap refused, the consult following its booking to another doctor.
- `migrate:fresh --seed` -> reset to zero -> migrate + seed again, all clean.
- Fresh-context verifier subagent rounds against this plan until VERIFIED; reports pasted in verify-WP-04.md.

## Rollback

Close the PR without merging; `main` is untouched. Locally: `php artisan migrate:fresh` on `main` rebuilds the database (local only).

## Spec changes this plan carries (CR list for the next gate)

spec/02: nullable `consults.doctor_id` while waiting (decision 5); composite FKs and their UNIQUEs (4); rule-entry freeze for all five rule-data tables and kind check (6); signed-version CHECKs and signer = prescription doctor (7); refund sum guard and one live rule refund per reason (8); `invoice_number_counters` (9); `call_invites.code_hash` bytea (12); FKs to users spec/02 omits (3).

## Departures during the build

(none yet)

## Gate

- [x] Accepted by delegation on 13 Dec 2026, 09:40 Dhaka. Joy's words (chat, 13 Dec): "complete all the works as a owner and take decision with all roles necessary and always verify yourself okay proceed". Read as: plans are accepted in advance for the work packages that follow, with the owner role taken by the lead. In place of Joy's read, a fresh-context reviewer attacks this plan before the build; its findings and the changes they caused are listed below. Joy can overrule any decision at any time; nothing reaches `main` without a merge.
- Plan review (fresh context): pending.
