# Verify: WP-04 Schema part 2 (M05 Calls, M06 Prescriptions, M07 Vault, M08 Payments, M09 Notifications + Support)

- Change folder: `sdlc/0001-health-app-build/` · reads plan-WP-04.md, accepted in advance by delegation (Joy, 13 Dec 2026: "complete all the works as a owner and take decision ... always verify yourself"; a fresh-context plan reviewer stood in for his read, R1 to R11 folded in before the build)
- Branch checked: `wp/04-schema-part-2-final` (from main 68928d2), pushed to origin; PR to `main` opened after the verifier. (The first push, `wp/04-schema-part-2`, carried an early journey-doc commit with wording that does not belong in an office repo; the branch was rebuilt with one clean doc commit and pushed under the new name, since a force-push was refused. The old branch is never merged.)
- Checked on Joy's PC, 13 Dec 2026, after the 11:01 power cut (Docker and PostgreSQL restarted clean, repo `git fsck` clean). Departures from the plan: plan-WP-04.md "Departures during the build" (24 items) and "Carried to later plans".

## Checks run

| Check | Command | Expected | Result |
|---|---|---|---|
| All checks, one command | `pwsh scripts/check.ps1` | exit 0 | exit 0, "ALL CHECKS PASSED", twice in a row (the second run drops and rebuilds every test database) |
| JS format | `pnpm check:fmt` (`vp fmt --check --threads=4`) | clean | `Finished in 804ms on 80 files using 4 threads` |
| JS lint, type-aware | `pnpm check:lint` (`vp lint --threads=4`) | 0 warnings | `Found 0 warnings and 0 errors. Finished in 787ms on 64 files with 111 rules using 4 threads.` |
| TypeScript + build | `pnpm types:check`, `pnpm build` | succeed | succeed |
| PHP style | `vendor/bin/pint --test` | clean | PASS, 547 files |
| Static analysis | Larastan level 7 | 0 errors | `[OK] No errors` |
| Tests on PostgreSQL 18, parallel | `php artisan test --parallel` | all pass | **2,050 passed (21,561 assertions)** (WP-03 ended at 1,327) |
| Tests, serial | `php artisan test` | all pass | **2,050 passed (21,561 assertions)**, 409 s, exit 0 |
| Migrations reverse | `migrate:fresh --seed`, `migrate:reset`, `migrate --seed` | clean | 53 migrations each way, 0 pending; after reset only the `migrations` table, no function of ours, no other object (the 4 extensions stay by design, WP-03 decision 12) |
| CI (GitHub) | `ci` workflow on the PR | green | CI on PR #7 (run 49097857308, head 5353dba): **pass**, 2,082 passed (21,642 assertions), the same count as local. Recorded on the stacked rename branch so PR #7 needs no extra run. |

Per file (DB `dorodi_test_proof`):

| File | Result |
|---|---|
| `tests/Feature/Schema/CallsSchemaTest.php` | 92 passed (235 assertions) |
| `tests/Feature/Schema/PrescriptionsSchemaTest.php` | 141 passed (392 assertions) |
| `tests/Feature/Schema/VaultSchemaTest.php` | 69 passed (186 assertions) |
| `tests/Feature/Schema/PaymentsSchemaTest.php` | 222 passed (646 assertions) |
| `tests/Feature/Schema/SupportSchemaTest.php` | 108 passed (290 assertions) |
| `tests/Feature/Schema/BookingSchemaTest.php` | 80 passed (199 assertions) (WP-03 file, now proves the joined FKs) |
| `tests/Feature/Schema/SpecColumnsTest.php` | 4 passed: 105 spec tables, 922 columns, allow-list = the plan's named changes only |
| `tests/Feature/Schema/PendingForeignKeysTest.php` | 1 passed (only WP-05 targets left) |
| `tests/Feature/Schema/ConcurrencyTest.php` | 51 passed (213 assertions), 11 new WP-04 races |
| `tests/Feature/Schema/IndexUseTest.php` | 45 passed (36 new: every "Q:" of spec/02 sections 6 to 10) |
| `tests/Feature/Core/Database/PartitionsTest.php` | 18 passed (68 assertions) |
| `tests/Feature/Core/Database/ByteaCastTest.php` | 3 passed (8 assertions) |
| `tests/Feature/Core/Database/SchemaConventionsTest.php` | 7 passed |
| `tests/Feature/Core/Ledger/PostingRulesTest.php` | 27 passed (342 assertions) |

## Proof items from the plan

1. **Spec columns:** `scripts/spec-columns.py` reads spec/02 sections 2 to 10: 105 tables, 922 columns (the 49 WP-03 tables unchanged); `SpecColumnsTest` compares the live schema; named changes only: `call_invites.code_hash` bytea (D12), nullable `consults.doctor_id` (D5), `refunds.cause_ref` (R7), plus the WP-03 ones.
2. **Posting table** (WP-02 test, R11): `PostingRulesTest` 27 passed, for example `it posts every spec/02 posting row balanced and accepted by the database with dataset "row 1 checkout settled"` ... `"row 6 full refund, earning pending"`.
3. **Refund sum guard** (decision 8, R1), literal lines:
   - `refunds never return more than was paid -> it refuses a new refund that takes the live refunds past the money paid`
   - `... it refuses lowering money_paid_taka or wallet_used_taka below the live refunds (checkout side)`
   - `... it refuses cash back past the payment it comes from`; `... it refuses putting more back in the wallet than the wallet paid`
   - Races at READ COMMITTED and REPEATABLE READ: `WP-04 -> it keeps the live refunds of a checkout within the money paid` (both levels), `it never ends with live refunds above the money paid when a...` (4 cases, both orders), `it keeps the live cash refunds of one payment within its amount` (both levels): all pass.
4. **Payouts pay only approved requests** (R2): `payout runs and items -> it refuses an item for a request that is not approved` (requested, rejected, cancelled), `it refuses an item whose amount or doctor differs from its request (composite FK)`, `it pays an item only once its run is approved`, `it checks the run total against its items at commit`, `it needs two people and a paid time on a run`; races: one open withdrawal per doctor (both levels), never a pending item on a rejected request (4 cases), run total = item sum at commit.
5. **Signed prescription refusals** (decision 7, R3): 76 tests, for example `it lets only the prescription's own doctor sign`, `it signs only against the rule set active at that moment`, `it refuses changing any content of a signed version` (15 columns), `it refuses TRUNCATE of versions and of every child table`, `it refuses inserting into a version that is not a draft` (3 tables x 3 statuses); races: `it never adds a medicine to a version after it was signed` (4 cases), `it never signs a version on a medicine rule set retired before` (4 cases).
6. **Rule entry freeze race** (decision 6, R8): `it never commits a rule entry inside a set that left draft` for `medicine_rules` and `danger_signs`, both orders, both levels (8 cases). At REPEATABLE READ the late side loses with a serialization error, at READ COMMITTED it waits and sees the new state.
7. **`fee_schedules` overlap:** `it refuses two prices for the same thing at the same time (EXCLUDE) and allows back-to-back periods`; `it lets a doctor override sit over the speciality price, but not two overrides of one doctor at once`.
8. **Consult follows its booking** (decision 4, R4): `it follows its booking to another doctor while the consult waits (R4: both rows read back)`, `it also follows while the consult is still unpaid`, `it keeps NULL when an instant booking gets its first doctor`, `it refuses changing the doctor of a started consult directly`; race `it never changes the doctor of a consult that already started` (4 cases).
9. **The race tests can fail** (planted on the test DB only, then restored by `migrate:fresh`): a lock-only refund guard made the REPEATABLE READ refund races fail; FOR SHARE rule-entry and child guards made "entry first" at REPEATABLE READ and all 4 item-vs-sign cases fail.
10. **Index use:** with `SET LOCAL enable_seqscan = off`, all 36 new queries plan on a serving index; no query lacked one. Where two indexes serve one query both are accepted, with the reason in the test.
11. **Format and lint fail when they should** (the new check commands): a planted unformatted file: `Format issues found in above 1 files`, exit 1; a planted unused variable plus an unawaited promise: `warning eslint(no-unused-vars)` and `warning typescript(no-floating-promises)`, exit 1 (warnings denied, type-aware rules on). Probe files deleted.

## Problems found and fixed during the build

1. The plan reviewer's 2 BLOCKER and 4 HIGH items (refund sum bypasses, payouts without approval, signed-prescription side doors, consult doctor change after start, double posting, checkout arithmetic) were folded into the plan before any code.
2. Spec parser: four reading rules (numeric/char/time[], body-sentence APPEND-ONLY, complaint_events nullability, a note inside the payments column list that hid 10 columns).
3. Five spec CHECKs let NULL through (plan departures 13 and 17); made NULL-safe (spec change recorded).
4. 11 WP-03 tests and factories used made-up ids in columns that now have FKs; they now create real parents, and three of them now prove the FK refuses a made-up id.
5. Core Bytea cast returned empty bytes on a second read: failing test first, then the fix.
6. `vp check` exit 5 on Windows (thread crash on exit): reproduced 5 of 50, fixed by 4 threads, 0 of 80 after.
7. Parallel `migrate:fresh` ran out of PostgreSQL lock slots after the schema doubled: local `max_locks_per_transaction` 256.
8. Pint import order in five edited files (caught by `check.ps1`).

## UI
None in this WP (schema only).

## Verifier subagent (fresh context)

**Round 1** (fresh context, on 73649f3): **NOT VERIFIED**. Gate green (2,050), but raw-SQL attacks found:
- HIGH 1: a checkout could be created or moved straight to `partially_refunded`/`refunded`, skipping the R6 settle check (no payments, open dues left).
- HIGH 2: a payout item could be paid on a `failed` request, and the doctor could then open a new request (double pay path).
- MEDIUM 1: a second plain paid payment, deleting a paid payment, deleting dues: all committed on settled checkouts.
- MEDIUM 2: a started consult could be moved back to `waiting`, its doctor swapped through the booking, then restarted.
- MEDIUM 3: `journal_entries_one_per_source` and `patient_dues_booking_person_foreign` enforced but untested.
- LOW: refund inserted directly as `succeeded`; app role is a superuser table owner (carried to the infra WP); placeholders in this file.
Holding (reproduced by the verifier): the refund cap on every write path, payouts in a draft run or approved by the maker, every signed-prescription side door (UPDATE, DELETE, moves, TRUNCATE incl. CASCADE), rule-entry freeze and kind change, NULL-safety of every multi-column CHECK, spec fidelity of 25 tables.
Fix: failing tests committed first (ddbb72d: 16 fail, 3 cover guards that hold), then the fix d826138 (plan departures 25 to 31). The round-1 test block is byte-identical in both commits (sha256 89d1eeca...). After the fix: round-1 tests 19 passed; `tests/Feature/Schema` 1,021 passed; migrate fresh / reset (1 table, 0 functions left) / migrate clean; `check.ps1` ALL CHECKS PASSED, **2,068 passed (21,608 assertions)**.

**Round 2** (fresh context, on 500ee60): **NOT VERIFIED**. Every round-1 attack now refused (re-run by raw SQL); the legitimate lifecycles run end to end (refunds full and partial, late double IPN, payout item out of a draft run, consult walk incl. interrupted, instant consult first doctor); concurrency: two payments on two checkouts both commit, two plain payments on one checkout one wins at both levels; NULL handling of every new trigger safe; round-1 tests confirmed committed first and unedited.
- HIGH 1: refunding a late duplicate payment used up the checkout's refund room, so the refund the patient was owed was refused (charged 1,000, only 500 could come back).
- LOW: free checkout not fully frozen; payment insertable as `refunded`; lock order payment-then-checkout can deadlock with a checkout-first Action (carried to WP-13); no TRUNCATE guard on payout tables; settlement RESTRICT proof lost in d826138; IndexUseTest flaky (1 in 5).
Fix: failing tests first (6571b20: 10 fail, 1 restores the RESTRICT proof), then d8a5f74 (plan departures 33 to 35). Round-2 test block identical before and after (sha256 c5f0457a...). IndexUseTest flake: cause reproduced in psql (PostgreSQL 18 skip scan on `bookings_id_doctor_unique`), fixed by ANALYZE inside the test. After the fix: migrate fresh / reset (1 table, 0 functions) / migrate clean; `check.ps1` ALL CHECKS PASSED, **2,080 passed (21,639 assertions)**; `tests/Feature/Schema` 1,033 passed in 4 consecutive runs (it had failed 1 in 5 before).

**Round 3** (fresh context, on fcf66c8): **VERIFIED**. Round-2 attacks refused or accepted as designed (late duplicate refunded in full then the original in full, both orders, and 1 taka more refused; free checkout fully frozen; payment never born refunded; TRUNCATE refused on all 5 payout tables; settlement RESTRICT); no side door around the new refund cap on a paid checkout (NULL handling, flag frozen once paid, refunds moved between payments re-checked); round-1 sample held; round-2 tests committed first and unedited; tests/Feature/Schema 1,033 passed twice (IndexUseTest held); gate ALL CHECKS PASSED 2,080; migrate fresh / reset / migrate clean.
- LOW 1 (fixed anyway): on a not-yet-paid checkout, a wallet refund naming a pending payment, then flipping that payment to late_after_hold, took the refund out of the checkout cap (given back 100 against 50 paid in money plus 50 wallet). Failing test first, then the fix (plan departure 36): the flag is frozen while a live refund names the payment, under the checkout row lock.
- After the fix: migrate fresh / reset (1 table, 0 functions) / migrate clean; `check.ps1` ALL CHECKS PASSED, **2,082 passed (21,642 assertions)**.

## Not checked
- Production PostgreSQL settings (no production database yet; carried to the infra WP).
- The Actions that will use these tables (later WPs); the carried items list what they must do.
