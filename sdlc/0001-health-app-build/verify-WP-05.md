# Verify: WP-05 Schema part 3 (M10 to M16, the settings catalogue, sample data)

- Change folder: `sdlc/0001-health-app-build/` · reads plan-WP-05.md, accepted in advance by delegation (Joy, 13 Dec 2026: "complete all the works as a owner and take decision with all roles necessary and always verify yourself"); a fresh-context plan reviewer stood in for his read, R1 to R25 folded in before the build.
- Branch checked: `wp/05-schema-part-3`, stacked on the WP-04 / rename branches (PR #7, PR #8); local only, not pushed yet. Head at the time of the first checks: bb7a96c; verifier round 1 fixes on top (see the verifier section).
- Checked on Joy's PC, 13 Dec 2026. Departures from the plan: plan-WP-05.md "Departures during the build" (76 items, none rejected) and "Carried to later plans".

## Checks run

| Check | Command | Expected | Result |
|---|---|---|---|
| All checks, one command | `pwsh -NoProfile -File scripts/check.ps1` | exit 0 | exit 0, `ALL CHECKS PASSED` on bb7a96c, again on a2db95a after verifier round 1, and on e6e74f5 after round 2 |
| Spec yardsticks (R12) | `python scripts/spec-columns.py --check`, `python scripts/spec-settings.py --check` | match | `161 tables, 1384 columns: ... spec02-columns.json matches spec/02`; `196 spec rows, 209 keys: ... spec08-settings.json matches spec/08` |
| JS format, lint, types, build | `pnpm check:fmt`, `pnpm check:lint`, `pnpm types:check`, `pnpm build` | clean | `Finished in 791ms on 86 files using 4 threads`; 0 warnings; types pass; `built in 13.94s` |
| PHP style | `vendor/bin/pint --test` | clean | `PASS ... 719 files` |
| Static analysis | Larastan level 7 (now also over `database/sample`) | 0 errors | `[OK] No errors` |
| Production autoload (R23) | `sh scripts/no-dev-autoload.sh` (in `check.ps1` and CI) | no sample class in a `--no-dev` install | `OK: composer dump-autoload --no-dev has no Database\Sample; the dev autoloader has it.` |
| Tests on PostgreSQL 18, parallel | `php artisan test --parallel` | all pass | **3,063 passed (24,561 assertions)** on bb7a96c; **3,072 passed (24,614 assertions)** on a2db95a after verifier round 1; **3,090 passed (24,666 assertions)** on e6e74f5 after round 2 (WP-04 ended at 2,082) |
| Migrations reverse + sample round trip | step 7 below, on the local dev database `dorodi` | clean | 66 migrations each way; after `migrate:reset` only the `migrations` table, 0 migrations, 0 functions |
| CI (GitHub) | `ci` workflow on the PR | green | PR #9, run 49153554978: all steps passed, PHP `3090 passed (24666 assertions)` in 97.55 s |

### Test files (serial, `dorodi_test_lead`)

| File | Result |
|---|---|
| `tests/Feature/Sample/SampleDataTest.php` | 24 passed (278 assertions) |
| `tests/Feature/Core/Sample` | 12 passed (65 assertions) |
| `tests/Feature/Core/Settings` | 91 passed (380 assertions) |
| `tests/Feature/Schema/DoctorPortalSchemaTest.php` | 145 passed (363 assertions) |
| `tests/Feature/Schema/AdminSchemaTest.php` | 66 passed (178 assertions) |
| `tests/Feature/Schema/AISchemaTest.php` | 91 passed (219 assertions) |
| `tests/Feature/Schema/ServicesSchemaTest.php` | 161 passed (563 assertions) |
| `tests/Feature/Schema/PerksSchemaTest.php` | 135 passed (358 assertions) |
| `tests/Feature/Schema/PerksConcurrencyTest.php` | 16 passed (60 assertions) |
| `tests/Feature/Schema/TokenBookTest.php` | 41 passed (106 assertions) |
| `tests/Feature/Schema/EducationSchemaTest.php` | 125 passed (330 assertions) |
| `tests/Feature/Schema/CrossForeignKeysTest.php` | 25 passed (48 assertions) |
| `tests/Feature/Schema/ForeignKeyCoverageTest.php` | 1 passed (R14: every uuid `_id`/`_ids`/`_by` column has a FK or a listed reason) |
| `tests/Feature/Schema/PendingForeignKeysTest.php` | 1 passed (the list is empty) |
| `tests/Feature/Schema/SpecColumnsTest.php` | 4 passed (161 tables; allow-list = the plan's departures) |
| `tests/Feature/Schema/ConcurrencyTest.php` | 53 passed (221 assertions) |
| `tests/Feature/Schema/IndexUseTest.php` | 78 passed (37 new: every "Q:" of spec/02 sections 11 to 17) |
| `tests/Feature/Core/Database/PartitionsTest.php` | 20 passed (74 assertions) |
| `tests/Feature/Schema/PaymentsSchemaTest.php` | 247 passed (715 assertions) |
| `tests/Architecture` | 32 passed (48 assertions) |

## Step 7: the round trip on the local dev database `dorodi`

Commands from the repo root through `docker compose -f infra/local/compose.yaml exec -T app php artisan ...`; row counts from one SQL query after each step.

```
$ php artisan migrate:fresh --seed --force
  2026_12_14_001900_add_wp05_cross_foreign_keys ................. 35.84ms DONE
  Database\Seeders\CoreSeeder .................................... 167 ms DONE
  Database\Seeders\Admin\AreaSeeder ............................... 26 ms DONE
exit 0
counts after fresh: users=1 sample_users=0 logins_with_pin=0 persons=0 doctors=0 specialities=0 fee_schedules=0 partners=0 medicines=0 rule_sets=0 active_rule_sets=0 areas=9 settings=210 tables=212 migrations=66

$ php artisan sample:seed
Sample seed finished (run 01a2701a-74e0-7fe7-9471-55ba4b76e116, seed version wp05-1).
  (table of rows written, among them) doctors 20, persons 69, users 81, user_roles 82, user_two_factor 14,
  medicines 200, medicine_interactions 20, rule_sets 5, fee_schedules 64, partners 7, family_groups 11
Test logins: storage/app/private/sample/logins.md
exit 0
counts after seed: users=82 sample_users=81 logins_with_pin=14 persons=69 doctors=20 specialities=8 fee_schedules=64 partners=7 medicines=200 rule_sets=5 active_rule_sets=5 areas=9 settings=210 tables=212 migrations=66

$ php artisan sample:seed   (second run)
Sample seed finished (run 01a2701a-ae3f-79e7-bfcb-cb3e45672cd7, seed version wp05-1).
No sample data is registered yet: nothing was written.      <- misleading wording, fixed in bb7a96c (see below)
exit 0
counts after second seed: users=82 sample_users=81 logins_with_pin=14 persons=69 doctors=20 specialities=8 fee_schedules=64 partners=7 medicines=200 rule_sets=5 active_rule_sets=5 areas=9 settings=210 tables=212 migrations=66

$ echo RESET | php artisan sample:reset
Sample reset finished (run 01a2701a-ccb5-7978-a771-02a433229ed1, seed version wp05-1).
  (rows removed, among them) users 80, persons 69, doctors 20, medicines 199, user_two_factor 13
exit 0
counts after reset: users=2 sample_users=1 logins_with_pin=1 persons=0 doctors=0 specialities=0 fee_schedules=0 partners=0 medicines=1 rule_sets=5 active_rule_sets=5 areas=9 settings=210 tables=212 migrations=66
   (R8: kept the 5 published rule sets, their author the sample ADM, locked, and the one medicine a rule pins)

$ php artisan migrate:reset --force
  0001_01_01_000000_create_users_table .......................... 10.04ms DONE
exit 0
after reset: tables=1 (migrations) migrations=0 functions=0

$ php artisan migrate --seed --force
  Database\Seeders\Admin\AreaSeeder ............................... 28 ms DONE
exit 0
counts after migrate --seed: users=1 sample_users=0 ... areas=9 settings=210 tables=212 migrations=66

$ php artisan sample:seed
Sample seed finished (run 01a2701b-1d4c-7c8f-b708-390cc1ba0065, seed version wp05-1).
exit 0
counts after seed: users=82 sample_users=81 logins_with_pin=14 persons=69 doctors=20 specialities=8 fee_schedules=64 partners=7 medicines=200 rule_sets=5 active_rule_sets=5 areas=9 settings=210 tables=212 migrations=66

$ php artisan sample:seed   (again, after the wording fix)
No row was written or removed: no sample part is registered, or the sample set is already in place.
exit 0
counts: (unchanged, as above)
```

The 14 logins (from the logins file; the PIN and password columns are left out here on purpose):

| Role | Kind | Phone | Email |
|---|---|---|---|
| PAT | patient | +8801300000001 | pat@sample.dorodi.invalid |
| FAD | patient | +8801300000002 | fad@sample.dorodi.invalid |
| CG | patient | +8801300000003 | cg@sample.dorodi.invalid |
| DOC | doctor | +8801300000004 | doc@sample.dorodi.invalid |
| DUT | doctor | +8801300000005 | dut@sample.dorodi.invalid |
| SUP | doctor | +8801300000006 | sup@sample.dorodi.invalid |
| HW | staff | +8801300000007 | hw@sample.dorodi.invalid |
| PU | partner | +8801300000008 | pu@sample.dorodi.invalid |
| OPS | staff | +8801300000009 | ops@sample.dorodi.invalid |
| FIN | staff | +8801300000010 | fin@sample.dorodi.invalid |
| CE | staff | +8801300000011 | ce@sample.dorodi.invalid |
| ML | staff | +8801300000012 | ml@sample.dorodi.invalid |
| ADM | staff (also ML) | +8801300000013 | adm@sample.dorodi.invalid |
| APR | staff | +8801300000014 | apr@sample.dorodi.invalid |

DEP has no login: the child "Sample DEP (child)" in "Sample family" (PAT holder, FAD adult). `git check-ignore -v apps/server/storage/app/private/sample/logins.md` answers `storage/app/private/.gitignore:1:*`.

## Proof items from the plan

1. **Spec columns:** 161 tables, 1,384 columns read from spec/02 sections 2 to 17; `SpecColumnsTest` 4 passed; the allow-list names only the plan's departures (for example `token_lots.expired_tokens` and `expired_at`, departure 35).
2. **Settings catalogue:** 196 spec rows, 210 definitions (14 `rate_limits.*` counted as definitions); `tests/Feature/Core/Settings` 91 passed; 22 save checks registered (19 Core, `AdapterIsActiveVendor`, `LowDataBelowStandard` through the AI and Education providers, and the Contrast check).
3. **Token book (decision 6, R1, departure 51):** `TokenBookTest` 41 passed, among them `is refused at commit (SET CONSTRAINTS)` and `is refused on a committing connection, the old entry made in an earlier transaction` (attack a), `refuses a 20 taka token discount with 0 tokens spent` (attack c), `refuses on a committing connection a paid checkout that spent tokens with no redeem entry`, and the security-review block (re-issue only on a succeeded refund, total re-issue within `tokens_spent`, a refund with re-issued tokens never becomes rejected or failed).
4. **Races, both isolation levels, really committing:** `PerksConcurrencyTest` 16 passed: `spends the tokens of one lot once (relative update)`, `(stale absolute update): the totals refuse the lost update`, `lets an expiry and a spend of one lot never both happen (both orders)`, `never lets a coupon pass max_uses`, `never lets one payer pass max_uses_per_user`, `never lets the refunds of one checkout release more token discount than it had`, `never lets two refunds of one checkout re-issue more tokens than it spent`. `ServicesSchemaTest`: `keeps the live usages of a package benefit within the bought count when two usages race`, and the plan member race. `ConcurrencyTest` WP-05: `keeps one pending patient decision per booking when two dearer passes race (decision 11)`. `EducationSchemaTest`: a video publish against its rendition leaving `ready`.
5. **Composite FK mismatches (decision 5, 001900):** `CrossForeignKeysTest` 25 passed: each of the 15 FKs by name and action, 6 mismatch refusals (usage of another booking, due of another intervention, share of another patient's order, vault item of another person's order, draft of another consult, helper message of another chat), the pharmacy-only share partner, and the loyalty tier rules.
6. **A signed SOAP note refuses UPDATE (decision 12):** `DoctorPortalSchemaTest`: `freezes a signed note: every column refused` (10 columns), `is created unsigned, so every signature goes through the signing update`, `never deletes a signed note, and TRUNCATE is refused`.
7. **A video is refused `published` while a rendition is not ready (decision 13):** `EducationSchemaTest`: `refuses to publish unless both renditions are ready`, `checks the renditions again on the way from review to published`, `guards the renditions of a published video: no delete, never leaves ready, no new file (R24)`.
8. **Index use:** with `SET LOCAL enable_seqscan = off` after ANALYZE, all 37 new queries plan on a serving index; where several serve, each is accepted with the reason in the test (departure 57).
9. **Perks data direction (decision 28):** a planted `App\Modules\Perks\Probe\PlantedViolation` using `App\Modules\Vault\Models\VaultItem` failed the rule (`Expecting 'App\Modules\Perks' not to use 'App\Modules\Vault'.`), then was deleted; the rule passes.
10. **Sample data (decisions 21 to 27):** `SampleDataTest` 24 passed: db:seed creates no login (only the system actor) and the 9 Barguna areas; each of the 14 roles has exactly one PIN-holding sample login of the right kind with two-step on (ADM also ML); fixed phones through the blind index; the hashes verify the env secrets; the dependant has no login and sits next to an active adult; DOC, DUT, SUP approved and bookable, DUT and SUP on the instant GP shift covering the seed time; PU manages the sample lab with its scoped role; the logins file has 14 rows and only its path is recorded; the rest of the set (20 doctors over 8 specialities, 2 credentials inside the warning window, 53 patients, catalogues, 7 partners, 10 Bionic customers, 200 medicines, 20 interactions, one active sample version per rule kind by the ADM, 999 present, 6 upazilas with a hospital); a second seed adds no row; reset keeps only reference data and the R8 rows; a reseed adds no rule set and opens the ADM again.
11. **Four production guards (decision 26):** (a) `scripts/no-dev-autoload.sh` above; (b) `SampleDataServiceProvider::partsFor()` returns nothing for `production` and `staging`, the six parts in order for `local` and `testing`; (c) `sample:seed` refused with `APP_ENV is production` and with `system.sample_mode is off`, nothing written; (d) each of the six parts refuses `seed()` itself with sample mode off. Missing or malformed `SAMPLE_LOGIN_PIN` / `SAMPLE_LOGIN_PASSWORD` fail the run (`SAMPLE_LOGIN_...`), every part rolled back, the run recorded as failed.

## Problems found and fixed during the build

1. Security review of 001710 (two token-minting holes): failing tests first (8574180), then the fix (6c88d2d, departure 51).
2. Five group tests still expected unjoined columns or a plain TRUNCATE after 001900; caught by `check.ps1`, fixed with real rows (b7f900a).
3. Two README tables failed the JS formatter (`vp fmt`); formatted (a9cf106).
4. An idempotent second `sample:seed` printed "No sample data is registered yet"; reworded (bb7a96c).
5. The R23 proof first ran blind: without `vendor/composer/installed.json`, `composer dump-autoload` kept the last install's dev mode; the script now passes `--dev` explicitly and fails if the dev map lacks `Database\Sample`.
6. Two lookups in the failing `SampleDataTest` were wrong (numeric array keys, a raw bytea bound as text); corrected before the build commit (departure 65).

## UI
None in this WP (schema, settings and sample data only).

## Verifier subagent (fresh context)

**Round 1** (fresh context, on 9757e02): **no HIGH**. Held, reproduced by the verifier: everything listed above, including 13 mutation checks (planted breaks the tests caught). Findings:
- MEDIUM 1: step-up covered only part of spec/08 section 0 ("money settings and role-related settings need a fresh second step"): `noshow.patient_fee_kept_bp`, `payments.gateway_fee_on_refund`, `payouts.schedule`, `payouts.earnings_hold_days`, `payouts.bank_change_cooloff_hours`, `refunds.destination`, `loyalty.enabled`, `perks.enabled` and others had none; the test pinned an incomplete pattern list. Owner decision: widen R10 to the spec rule.
- LOW 2: `migrate:reset` with sample data in place fails half way in the WP-03 users `down()`; the plan did not say to run `sample:reset` first.
- LOW 3: `token_lots_guard` let `remaining` go down after `expires_at`.
- LOW 4: no upper bound on the tokens a lot earns (carry to WP-14).
- LOW 5: the loyalty discount was bounded by the tier cap only, not by `discount_bp` x subtotal, and an inactive or out-of-window tier was accepted.

Fix: failing tests first (dcbc5df: 9 fail; fixtures that spent a lot past its expiry or gave a discount above `discount_bp` were made legal in the same commit and pass before and after), then 99573a6 (plan departures 66 to 70); the test files are byte-identical between the two commits (`git diff --quiet dcbc5df -- apps/server/tests`). The dev round trip then showed the new rollback guard also counted the system actor (removed by its own migration first) and refused even after `sample:reset`: failing test f937827, fix a2db95a, tests unchanged.
- MEDIUM 1: 20 more step-up rows (49 in all; `select count(*) from setting_definitions where needs_step_up` = 49 on the dev database); `SettingCatalogueTest` pins the rule with an explicit swept list, a not-money list with reasons, and a sweep over the money sections, `bp` / `money_taka` types and role scope.
- LOW 2: 001900 `down()` refuses first. Dev database, sample data in place: `migrate:reset` -> `2026_12_14_001900_add_wp05_cross_foreign_keys ... FAIL` / `migrate:reset: 67 users have no name, password or email, so 2026_12_12_000100 cannot put the users table back in its starter shape; on a local database run php artisan sample:reset first`, nothing dropped (tables=212, migrations=66); after `sample:reset`, `migrate:reset` clean to `tables=1 migrations=0 functions=0`, then `migrate --seed` and `sample:seed` give the same counts as before.
- LOW 3: `refuses spending a lot once its expiry time has come` (past, exactly now, future accepted, expiry stamp accepted); races: `never spends a lot past its expiry, so the expiry takes all of it (both orders)` and `lets a spend that began before the expiry time win over the expiry job, whose stale read is refused (LOW 3 boundary)`, both isolation levels.
- LOW 4: carried to WP-14 by name.
- LOW 5: `bounds the discount by discount_bp x subtotal, rounded half up` (17 of 16.65 accepted, 18 refused; 3 of 2.5 accepted, 4 refused), `checks the bound again when the subtotal or the discount changes`, `takes only an active tier inside its validity window [valid_from, valid_to) at checkout`.
- After the fixes: `check.ps1` ALL CHECKS PASSED, **3,072 passed (24,614 assertions)** (on a2db95a).

**Round 2** (fresh context, on 246cb0f): **NOT VERIFIED** on one MEDIUM. Every round-1 fix confirmed with real SQL, the expiry races included. Findings:
- MEDIUM A: `followup.report_window_days` and `queue.instant.max_wait_minutes` decide whether a fee is kept or refunded but had no step-up; `booking.reschedule_min_hours` borderline; the sweep covered only five sections. Owner decision: every catalogue row states its classification and the test requires it for all 210.
- LOW B: `reversed_at` could be set on a redemption whose checkout was already paid with no refund, freeing the coupon's place (two discounted checkouts).
- LOW C: the `areas_served` guard read areas without a write; a concurrent area DELETE left a dangling element at both isolation levels.
- Also: give back a test that a partly spent lot expires (lost in dcbc5df).

Fix: failing tests first (ec3e4d7: 18 fail; four earlier tests that reversed a use on an open checkout now cancel it first, and the partly-spent expiry test passes as given-back coverage), then e6e74f5, which touches no test file (`git diff --quiet ec3e4d7 -- apps/server/tests`). Plan departures 71 to 74.
- MEDIUM A: `step_up_class` on all 210 rows (money 42, role 9, brand 5, spec 1, none 153); `needs_step_up` = class is not none; 57 step-up rows (`select count(*) from setting_definitions where needs_step_up` = 57 on the dev database). Added: the three fee windows (`booking.reschedule_min_hours` decided money: its spec row is "reschedule/cancel windows" and it is also the cancel window) and five role powers (`hw.assist_session_hours`, `access.emergency_minutes`, `access.consult_window_days`, `caregiver.may_share_recordings`, `videos.doctor_needs_approval`); six more rows named as neither, with reasons. Tests: `classifies every catalogue row, and step-up is true exactly when the class is not none`, `sweeps the whole catalogue for money and role settings`.
- LOW B: `reverses a use only once its checkout is cancelled or expired` (open, awaiting_payment, paid refused; cancelled, expired accepted), `keeps the place of a use on a paid checkout` (the repro: reversal refused, a second use `is used up`), `refuses a checkout with a reversed use becoming paid or free`; race `never both reverses a coupon use and settles its checkout (both orders)`, both levels. The refund-tied return of a paid checkout's coupon is carried to WP-14.
- LOW C: race `never leaves a partner serving a deleted area (both orders)`, both levels: the second writer waits and loses; no dangling element.
- Coverage: `expires a partly spent lot: a spend before expires_at, then the expiry takes exactly what is left` (committing connection).
- Dev round trip again on the fixed migrations: `migrate:fresh --seed`, `sample:seed` twice, `sample:reset`, `migrate:reset` (`tables=1 migrations=0 functions=0`), `migrate --seed`, `sample:seed`: all exit 0, counts as before.
- After the fixes: `check.ps1` ALL CHECKS PASSED, **3,090 passed (24,666 assertions)** (on e6e74f5).

**Round 3** (fresh context, on 9000319): **VERIFIED**. Two LOWs, settled by owner decisions:
- LOW 1: the role rule ("what a role may do, or for how long, in another person's record") was not applied to every row it fits. Fix: failing test 9a3703d (3 fail), then af0b74c (no test file touched): `rx.sign_session_max_hours`, `recordings.patient_replay_days`, `accounts.own_account_age`, `access.emergency_notify_patient`, `access.emergency_review_days` are class role (62 step-up rows: money 42, role 14, brand 5, spec 1, none 148); the sweep words gain record, access, family, caregiver, dependant, replay, session; `ai.adapter.*` and `doctors.approval_checklist` stay none, each named with its reason (plan departure 75).
- LOW 2: the areas no-op UPDATE serialises partner writes in one upazila. Carried by name to the partner Actions (WP-22): retry on SQLSTATE 40001, wait under READ COMMITTED (departure 76).
- After: `check.ps1` ALL CHECKS PASSED, **3,090 passed (24,666 assertions)** (on af0b74c).

## Not checked
- CI on GitHub: green on PR #9 (run 49153554978).
- 16 Dec: a later CI run on 58e343c (a documentation commit) went red once. Cause: the reschedule factory picked a random time for the new slot, which could overlap another slot of the same doctor. Failing test 1c6b1d1, fix f938570 (the new slot is placed a day after the doctor's last slot; no test file changed by the fix). `check.ps1` ALL CHECKS PASSED, **3,091 passed (24,668 assertions)** on f938570; CI green on PR #9, run 49785892870, `3091 passed (24668 assertions)`.
- The Bangla journey document's WP-05 section (plan "Docs" list): not written in this step.
- Production PostgreSQL settings (no production database yet).
- The Actions that will use these tables and the sample parts of later WPs; the carried items list what they must do.
