# Verify: WP-03 Schema part 1 (M01 Foundation, M02 Accounts, M03 Doctors, M04 Booking)

- Change folder: `sdlc/0001-health-app-build/` · reads plan-WP-03.md accepted 12 Dec 2026, 20:43 Dhaka (Joy: "accept plan")
- Branch checked: `wp/03-schema-part-1` (stacked on `wp/02-core-kit` 5bdbec7) at ff84355 (code) · PR: opened after the verifier, base `wp/02-core-kit`
- Checked on Joy's PC, 12 Dec 2026, evening Dhaka. Departures from the plan: plan-WP-03.md, section "Departures during the build" (14 items + carried notes).

## Checks run

| Check | Command | Expected | Result |
|---|---|---|---|
| All checks, one command | `pwsh scripts/check.ps1` | exit 0 | exit 0, "ALL CHECKS PASSED" at ff84355 |
| JS lint + format | `pnpm check` (Vite+) | clean | clean (first run found the generated `tests/Schema/spec02-columns.json` in 2-space style; generator now writes 4-space) |
| TypeScript | `pnpm types:check` | 0 errors | 0 errors |
| Build | `pnpm build` | succeeds | `built in 11.94s` |
| PHP style | `vendor/bin/pint --test` | clean | PASS, 411 files (first run: 2 style issues in two committed files, fixed) |
| Static analysis | `vendor/bin/phpstan analyse` (Larastan level 7) | 0 errors | `[OK] No errors` |
| Tests on PostgreSQL 18 | `php artisan test --parallel` | all pass | **1,301 passed (19,480 assertions)** (WP-02 ended at 1,002) |
| CI (GitHub) | `ci` workflow on the PR | green | runs when the PR opens (the workflow triggers on pull_request only); result added there |

Per file (DB `biohealth_test_lead`):

| File | Result |
|---|---|
| `tests/Feature/Schema/FoundationSchemaTest.php` | 31 passed (100 assertions) |
| `tests/Feature/Schema/AccountsSchemaTest.php` | 97 passed (252 assertions) |
| `tests/Feature/Schema/DoctorsSchemaTest.php` | 56 passed (158 assertions) |
| `tests/Feature/Schema/BookingSchemaTest.php` | 64 passed (159 assertions) |
| `tests/Feature/Schema/SpecColumnsTest.php` | 4 passed: 49 spec tables, 407 columns, no extra column, allow-list = D3 + D6 only |
| `tests/Feature/Schema/PendingForeignKeysTest.php` | 1 passed (13 pending columns plain indexed uuid; fails once a target exists without its FK) |
| `tests/Feature/Schema/ConcurrencyTest.php` | 4 passed (11 assertions) |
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
   After removal: architecture suite green (part of the 1,301).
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

(added below after the run)

## Not checked
- CI on GitHub until the PR opens.
- The last-adult rule under two real connections (row lock is in place; the test comes with the family Actions, WP-08).
- Load: booking time under load is WP-12.
