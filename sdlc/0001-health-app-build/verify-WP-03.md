# Verify: WP-03 Schema part 1 (M01 Foundation, M02 Accounts, M03 Doctors, M04 Booking)

- Change folder: `sdlc/0001-health-app-build/` · reads plan-WP-03.md accepted 12 Dec 2026, 20:43 Dhaka (Joy: "accept plan")
- Branch checked: `wp/03-schema-part-1` (stacked on `wp/02-core-kit` 5bdbec7) at dad0488 (round 3 failing tests) + the round 3 fix (code; final sha in the PR) · PR: opened after the verifier, base `wp/02-core-kit`
- Checked on Joy's PC, 12 Dec 2026, evening Dhaka. Departures from the plan: plan-WP-03.md, section "Departures during the build" (26 items + carried notes).

## Checks run

| Check | Command | Expected | Result |
|---|---|---|---|
| All checks, one command | `pwsh scripts/check.ps1` | exit 0 | exit 0, "ALL CHECKS PASSED" (first at ff84355; again after each verifier round) |
| JS lint + format | `pnpm check` (Vite+) | clean | clean (first run found the generated `tests/Schema/spec02-columns.json` in 2-space style; generator now writes 4-space) |
| TypeScript | `pnpm types:check` | 0 errors | 0 errors |
| Build | `pnpm build` | succeeds | `built in 11.94s` |
| PHP style | `vendor/bin/pint --test` | clean | PASS, 411 files (first run: 2 style issues in two committed files, fixed) |
| Static analysis | `vendor/bin/phpstan analyse` (Larastan level 7) | 0 errors | `[OK] No errors` |
| Tests on PostgreSQL 18 | `php artisan test --parallel` | all pass | **1,327 passed (19,542 assertions)** in parallel AND in a serial full run (WP-02 ended at 1,002; round 1 found a serial-only failure) |
| CI (GitHub) | `ci` workflow on the PR | green | runs when the PR opens (the workflow triggers on pull_request only); result added there |

Per file (DB `biohealth_test_lead`):

| File | Result |
|---|---|
| `tests/Feature/Schema/FoundationSchemaTest.php` | 33 passed (107 assertions) |
| `tests/Feature/Schema/AccountsSchemaTest.php` | 101 passed (260 assertions) |
| `tests/Feature/Schema/DoctorsSchemaTest.php` | 56 passed (158 assertions) |
| `tests/Feature/Schema/BookingSchemaTest.php` | 79 passed (193 assertions) |
| `tests/Feature/Schema/SpecColumnsTest.php` | 4 passed: 49 spec tables, 407 columns, no extra column, allow-list = D3 + D6 only |
| `tests/Feature/Schema/PendingForeignKeysTest.php` | 1 passed (13 pending columns plain indexed uuid; fails once a target exists without its FK) |
| `tests/Feature/Schema/ConcurrencyTest.php` | 9 passed (24 assertions): the 4 guard races, the last-adult race at READ COMMITTED and REPEATABLE READ, void-vs-booking at REPEATABLE READ, and slot-vs-booking pointer races in both orders |
| `tests/Feature/Schema/IndexUseTest.php` | 10 passed |
| `SchemaConventionsTest` + `tests/Unit/Core/Crypto` | 12 passed (19 assertions) |

## Proof items from the plan

1. **Spec columns:** `SpecColumnsTest` parses spec/02 itself (`scripts/spec-columns.py` -> 49 tables, 407 columns) and compares the live schema: every column present with its type and NULL rule; departures named = `users` starter columns (D6) and `roles.code`, `roles.account_kind` (D3).
2. **Two parallel holds on one slot, one wins** (two real committing connections, B with `lock_timeout = 300ms`): while A holds, B's identical conditional UPDATE waits (`lock timeout`); after A commits, B updates 0 rows; slot `held`. Same shape for two live bookings on one slot (B refused by `bookings_one_live_per_slot_unique`), overlapping slots (`slots_doctor_overlap_excl`), and a duty shift against an in-flight hold (`duty shift overlaps held or booked slot`, RT-27).
   **Planted:** the three guards taken out of the migrations (UNIQUE -> plain index, `&&` -> `=`, duty trigger moved to another column): `Tests: 3 failed, 1 passed (4 assertions)`; restored: `Tests: 4 passed (11 assertions)`. The hold test stays green by design (its guard is the row lock of the conditional UPDATE, not the schema).
3. **Last-adult rule, consent frozen after publish, role kind mismatch, append-only, tombstone CHECKs, FK RESTRICT:** each refused by the database with its own message, tested in the four module files above (`schemaRefuses()` runs the write in a savepoint and expects the message), for example "role X needs a Y account, user is Z", "its text is frozen; publish a new version", "append-only table consent_records: TRUNCATE refused", the `users_erased_*` CHECKs.
4. **Blind index and phone ciphertext:** `BlindIndex::of()` HMAC-SHA256 with `BLIND_INDEX_KEY` (refused when empty, short or an unknown purpose); `UserFactory::withPhone()` stores `phone_enc` (Laravel encrypted, raw phone absent from the row) and `phone_hash` (32 bytes), found again by `Bytea::literal(BlindIndex::of(...))`.
5. **Architecture rules catch problems** (planted files in `app/Modules/Planted`, then removed): `Tests: 3 failed, 17 passed` with
   - `App\Modules\Planted\Models\NoRecordTrait: does not use ModuleRecord`, `NotFinal: not final`, `NotFinal: does not use ModuleRecord`
   - `Expecting 'App\Modules\Accounts\Models\Person' not to be used on 'App\Modules\Planted\CrossModule'.`
   - `app/Modules/Planted/CrossModule.php:18 hash_hmac()`
   After removal: architecture suite green (part of the full suite, now 1,327).
6. **Index use:** with `SET LOCAL enable_seqscan = off`, each hot query plans on its own index: latest OTP code `otp_codes_lookup_index`, roles at login `user_roles_user_active_index`, devices `device_sessions_user_active_index`, emergency review queue `emergency_accesses_review_queue_index`, consent current state `consent_records_current_index`, next open slot `slots_open_index`, first free duty doctor, my bookings `bookings_person_index`, doctor today queue `bookings_doctor_queue_index`, instant queue `queue_entries_waiting_index`.
7. **Migrations reverse** (scratch DB): `migrate:fresh --seed` clean; `migrate:reset` leaves 1 table (`migrations`); `migrate --seed` again: 87 tables, 15 roles, system user `019b1000-0000-7000-8000-000000000001` present. Each module agent also ran fresh -> rollback of its own migrations -> migrate, clean.
8. **Browser:** sign-up, email verification through the signed link, log out, log in on the WP-03 database (`evidence/wp-03/browser-check-2026-12-12.md`).

## Problems found and fixed during the build

1. Python on Windows wrote CRLF into 7 files; fixed, lesson in memory (`newline="\n"`).
2. Spec parser bugs (apostrophe in a note, `uuid[]`, "IS NOT NULL" inside notes, composite PK) fixed and the output checked by hand.
3. `users.created_at/updated_at` were nullable from the starter kit; now NOT NULL DEFAULT now().
4. The new kit FKs broke 34 WP-02 tests that used made-up person ids; those tests now create real persons.
5. Two AccountsSchemaTest truncate tests failed once other tables referenced the table (FK rule first); both cases now tested.
6. Pint and `vp fmt` issues caught by `scripts/check.ps1`, fixed.

## UI
None in this WP. Sign-in screens checked only for the users table change (item 8).

## Verifier subagent (fresh context)

- **Round 1 at 4385811: NOT VERIFIED.** Its own runs matched every claimed number (check.ps1 exit 0, 1,301 parallel, per-file counts, yardstick byte-identical), the race tests judged real (two committing connections), about 25 tables checked by hand against spec/02, and many raw-SQL attacks refused. Findings:
  - M1: `IndexUseTest` failed in a serial full run (`1 failed, 1300 passed`): two spec indexes serve "roles at login" and the planner picks either. Fixed in the test (departure 20).
  - M2: guard 2 had side doors (raw SQL, rolled back): a second slotted booking in `assigned` / `in_queue`; a confirmed booking on a void slot; a booking whose doctor is not the slot's doctor; a slot pointing at another slot's booking. Fixed in the schema (departures 15, 16).
  - M3: last-adult rule broken at REPEATABLE READ (both leaves committed in a two-session race). Fixed (departure 17).
  - LOW: role kind changeable while held (fixed, 18); draft -> retired, published id change, reviewed emergency without reviewer (fixed, 19); family group cascade and child relabel, partial-index FKs, extensions after reset, file-list differences (recorded: departure 21 and "Carried to later plans").
  - Tests first: 1e6e716 committed the 13 failing tests (`13 failed, 267 passed` on the Schema folder; the family race failed only at REPEATABLE READ, `Expecting null not to be null`); the fixes made them pass without editing them (one fix also had to leave a missing booking id to the FK, which an older test expects).
- **Round 2 at 9ffc6bc (code = 5d15c34): NOT VERIFIED.** All round 1 findings re-checked and holding (serial and parallel 1,314; every round 1 side door refused; last-adult race refused at READ COMMITTED, REPEATABLE READ and SERIALIZABLE; tests of 1e6e716 unchanged by the fix except IndexUseTest). New findings:
  - M1: changing a booked slot's doctor (or its times) was unchecked; the doctor's time then took a second confirmed booking at 11:00. Fixed: `slots_booking_guard` also watches doctor_id, starts_at, ends_at (departure 22).
  - LOW: void at REPEATABLE READ missed a just-committed booking (fixed: the booking side makes a no-op UPDATE of the slot row, departure 22); moving a booking off a slot that still names it (fixed, 22); a booking start that differs from its slot start (fixed, 22); restoring a revoked role skipped the kind check (fixed, 23); a consent text inserted as retired (fixed, 24); role kind change racing a grant at REPEATABLE READ and an emergency access reviewed by its own opener (carried, see the plan).
  - Tests first: f610cf1 committed 8 failing tests (`8 failed, 281 passed` on the Schema folder, each "QueryException not thrown" or, for the race, `Expecting null not to be null`); the fixes made them pass unchanged. After the fix: serial and parallel `1323 passed (19532 assertions)`, check.ps1 exit 0, migrations fresh -> reset (1 table) -> migrate 87 tables.
- **Round 3 at c8f09c8: NOT VERIFIED, but no double booking found** under any raw-SQL sequence, at READ COMMITTED or REPEATABLE READ, or in two-session races (hold flow without deadlock; ConcurrencyTest still proves its claims; all round 2 fixes hold; serial and parallel 1,323; check.ps1 exit 0; f610cf1 tests unchanged). Blocking: `slots.booking_id` could name another slot's booking through an INSERT (the trigger watched UPDATE only) and through a two-session race in either order at READ COMMITTED. Fixed with a two-column FK (departure 25). Also: a slot reopened under a live booking (fixed, 26); user kind vs grant at REPEATABLE READ and a slotless booking giving a doctor two live bookings (carried).
  - Tests first: dad0488 committed 4 failing tests (`4 failed`: 2 "QueryException not thrown", 2 races `Expecting null not to be null`); the fix made them pass unchanged. After: serial and parallel `1327 passed (19542 assertions)`, check.ps1 exit 0, migrations fresh -> reset (1 table) -> migrate 87 tables.
- **Round 4 at 4271eaf (also valid for 5ab6115, docs only): VERIFIED.** The two-column FK refuses every mismatch, with the triggers disabled too; races in both orders at READ COMMITTED, REPEATABLE READ, mixed and SERIALIZABLE always end with slot and booking agreeing; the hold flow, hold release, the pass-to-another-doctor sequence (spec/02) and RESTRICT all still work. Attacker pass on double booking (two inserts, two revivals, unvoid vs overlap, void vs book, move vs book, doctor change vs book, two holds) at both levels: none found, `overlapping_live_pairs = 0`. dad0488 tests unchanged; serial and parallel `1327 passed (19542 assertions)`; check.ps1 exit 0; migrations fresh -> reset (1 table) -> migrate (87 tables, 15 roles, system user).
  - MEDIUM left to the lead: a live booking can be written onto an `open` slot from the booking side (never a double booking). Lead decision: carried to WP-12 with the reason (plan, "Carried to later plans"). LOW for later plans: one lock order for slot and booking writes (a deadlock aborts one writer, data consistent); rolling back 000400 with data needs the pointers cleared first.

## Not checked
- CI on GitHub until the PR opens.
- Load: booking time under load is WP-12.
