# Verify: WP-08 Accounts (family, caregivers, sharing, consent texts, data rights, legal holds, number moves)

- Change folder: `sdlc/0001-health-app-build/`. Reads plan-WP-08.md (refreshed against main a04e5b0 in e0a49f1).
- Branch checked: `wp/08-accounts`, worktree `H:/WORK/AZMION/healthcare-app-wp08`. This file is opened by the lead at the end of step 1, part one (the lead's session W8S1); it holds only what steps 0 and 1 prove so far. Later steps add their blocks, the Proof items and the verifier rounds.
- Checked on Joy's PC on 21 Dec 2026. PHP ran only in one-off containers of this worktree (`run --rm --no-deps`, its own vendor volume `dorodi_vendor_wp08`), never in the shared `app` container, and only on the `dorodi_test_wp08*` databases created in step 0.
- `<run <db>>` below is `sh H:/WORK/AZMION/wp08-scratch/dc8.sh <db>`: the plan's `docker compose -p dorodi -f infra/local/compose.yaml -f infra/local/compose.worktree.yaml --env-file H:/WORK/AZMION/healthcare-app-2026-12-03/infra/local/.env run --rm --no-deps -T -e DB_DATABASE=<db> app` prefix, with only the database name filled in. Output files are in `H:/WORK/AZMION/wp08-scratch/out/`.

## Checks run (literal output)

Step 0 gate (gate-w8-0) on branch head **e0a49f1** (plan refresh on main a04e5b0, no WP-08 code yet): log `H:/WORK/AZMION/wp08-scratch/gate-w8-0.log`, exit file `H:/WORK/AZMION/wp08-scratch/gate-w8-0.exit`.

| Check | Command (inside `scripts/check.ps1`) | Expected | Result in gate-w8-0.log |
|---|---|---|---|
| All checks, one command | `pwsh -NoProfile -File scripts/check.ps1 -ServerPath H:/WORK/AZMION/healthcare-app-wp08 -EnvFile H:/WORK/AZMION/healthcare-app-2026-12-03/infra/local/.env -TestDatabase dorodi_test_wp08` | exit 0 | `ALL CHECKS PASSED`; exit file `GATE_EXIT=0` |
| Yardstick spec/02 | `scripts/spec-columns.py --check` | match | `161 tables, 1384 columns: apps\server\tests\Schema\spec02-columns.json matches spec/02` |
| Yardstick spec/08 | `scripts/spec-settings.py --check` | match | `196 spec rows, 209 keys: apps\server\tests\Schema\spec08-settings.json matches spec/08` |
| Yardstick spec/03 | `scripts/spec-permissions.py --check` | match | `16 modules, 172 spec rows: apps\server\tests\Schema\spec03-permissions.json matches spec/03` |
| JS format | `vp fmt --check --threads=4` | clean | `All matched files use the correct format.` `Finished in 1613ms on 416 files using 4 threads.` |
| JS lint (type-aware) | `vp lint --threads=4` | clean | no finding printed, the gate went on |
| Types | `tsc --noEmit && tsc --noEmit -p tsconfig.browser.json` | clean | nothing printed, the gate went on |
| JS tests (jsdom) | `vp test run --project unit` | all pass | `Test Files  130 passed (130)`, `Tests  1140 passed (1140)`, `Duration  92.20s` |
| JS browser tests (Chromium) | `vp test run --project browser` | all pass | `Test Files  11 passed (11)`, `Tests  487 passed (487)`, `Duration  134.20s` |
| Production build | `vp build` | succeeds | `2474 modules transformed.`, `built in 43.27s` |
| PHP style | Pint `--test` | clean | `PASS ... 1297 files` |
| Static analysis | Larastan level 7 | 0 errors | `[OK] No errors` |
| No sample data in production autoload | `scripts/no-dev-autoload.sh` | OK | `OK: composer dump-autoload --no-dev has no Database\Sample; the dev autoloader has it.` |
| PHP tests, PostgreSQL 18, parallel | `php artisan test --parallel` on `dorodi_test_wp08` | all pass | **`Tests: 6024 passed (83792 assertions)`**, `Duration: 507.40s`, `Parallel: 12 processes` |
| PHP tests again, untouched tree | `<run dorodi_test_wp08> php artisan test --parallel` (W8S1 rerun; a WP-08 migration file sat in the tree for part of the gate's PHP step) | all pass | `Tests: 6024 passed (83792 assertions)`, `Duration: 404.08s`, exit file `PHP_EXIT=0` (`gate-w8-0-php-rerun.log`) |

End of the lead's session W8S1, code head **7e161d7** (step 1, part one). Every gate step run once by hand (`out/W8S1-final-js.txt`, `out/W8S1-green-1-suite.txt`); the JS steps on the host in `apps/server`, the PHP steps in one-off containers:

| Check | Command | Expected | Result on 7e161d7 |
|---|---|---|---|
| JS format | `pnpm check:fmt` | clean | `All matched files use the correct format.` `Finished in 1152ms on 416 files using 4 threads.` exit 0 |
| JS lint (type-aware) | `pnpm check:lint` | clean | exit 0, no finding |
| Types | `pnpm types:check` | clean | exit 0, nothing printed |
| JS tests (jsdom) | `pnpm test` | all pass | `Test Files  130 passed (130)`, `Tests  1140 passed (1140)`, `Duration  72.34s` |
| JS browser tests (Chromium) | `pnpm test:browser` | all pass | `Test Files  11 passed (11)`, `Tests  487 passed (487)`, `Duration  111.52s` |
| PHP style | `<run dorodi_test_wp08> vendor/bin/pint --test` | clean | `PASS ... 1307 files` |
| Static analysis | `<run dorodi_test_wp08> vendor/bin/phpstan analyse` | 0 errors | `[OK] No errors` |
| PHP tests, parallel | `<run dorodi_test_wp08> php artisan test --parallel --processes=4` | all pass | **`Tests: 29 failed, 6146 passed (83977 assertions)`**, `Duration: 672.56s`; the 29 are existing tests that decisions 12 and 25 refuse (step 1 section below) |
| Production build, spec yardsticks, no-dev autoload | in `scripts/check.ps1` only | | not run again in W8S1 (the full gate runs only in step 0, as the brief says) |

## Step 0 (literal output)

### Merge base

Command: `git merge-base --is-ancestor a04e5b0 HEAD; echo exit=$?` on e0a49f1.

```
exit=0
```

main a04e5b0 is inside the branch.

### Vendor folder of this worktree

Command: `<run dorodi_test_wp08> composer install` (exit 0, `out/W8S0-composer.txt`), then `ls vendor/laravel` before and after (same list both times):

```
agent-detector chisel framework horizon pail pao pint prompts reverb sail sanctum sentinel serializable-closure tinker wayfinder
```

No `fortify`, no `passkeys`: the volume `dorodi_vendor_wp08` matches main's lock file.

### Wayfinder

Command: `<run dorodi_test_wp08> php artisan wayfinder:generate --with-form` (exit 0, `out/W8S0-wayfinder.txt`):

```
[Wayfinder] Generated actions in /var/www/server/resources/js/actions
[Wayfinder] Generated routes in /var/www/server/resources/js/routes
```

`git status --short` was empty afterwards (the generated files match the committed ones).

### Test databases

Seven databases created for this work package (none existed before): `dorodi_test_wp08`, `dorodi_test_wp08_people`, `dorodi_test_wp08_access`, `dorodi_test_wp08_consent`, `dorodi_test_wp08_rights`, `dorodi_test_wp08_flows`, `dorodi_test_wp08_race`. The dev database `dorodi`, `dorodi_test` and `dorodi_test_wp09*` were not touched.

## Step 1, part one: the nine migrations (literal output)

Red commit **3bf90e7** (tests only, pushed alone): `AccountsSchemaTest` gains the WP-08 cases, `AccountsRaceTest` the schema half of the races, `SpecColumnsTest` names the new columns as departures. Run with the nine migrations out of the tree (main's schema):

```
<run dorodi_test_wp08> php artisan test tests/Feature/Schema/AccountsSchemaTest.php tests/Feature/Schema/SpecColumnsTest.php
Tests:    97 failed, 123 passed (354 assertions)
Duration: 38.30s
<run dorodi_test_wp08_race> php artisan test tests/Feature/Schema/Concurrency/AccountsRaceTest.php
Tests:    32 failed, 4 passed (53 assertions)
Duration: 12.97s
```

Every red case failed on a missing table, column or guard (`out/W8S1-red-1-schema.txt`, `out/W8S1-red-1-race.txt`). The WP-08 cases that pass at red are the ones that check the main behaviour stays (allowed data-rights moves, the ten main code purposes, a new request after a closed one, the no-op lock); the four race passes are the last-adult race (WP-03 guard, both levels) and two REPEATABLE READ cases lost on the WP-03 group lock.

Code commit **7e161d7** (pushed): migrations `2026_12_22_003000` to `003080`, the factories (a group points at its holder row; a grant's source follows its grantee; each factory consent record gets a published text of its own key) and both samples (the group's holder member row). Same commands:

```
<run dorodi_test_wp08> php artisan test tests/Feature/Schema/AccountsSchemaTest.php tests/Feature/Schema/SpecColumnsTest.php
Tests:    2 failed, 218 passed (540 assertions)
Duration: 39.00s
<run dorodi_test_wp08_race> php artisan test tests/Feature/Schema/Concurrency/AccountsRaceTest.php
Tests:    36 passed (86 assertions)
Duration: 15.51s
```

After the race run, `family_groups`, `family_members`, `account_invitations`, `access_grants`, `data_rights_requests`, `legal_holds`, `phone_change_requests`, `persons` and `consults` hold 0 rows on `dorodi_test_wp08_race` (the cleanup leaves nothing).

Whole PHP suite on 7e161d7, `<run dorodi_test_wp08> php artisan test --parallel --processes=4` (`out/W8S1-green-1-suite.txt`, exit file `PHP_EXIT=2`):

```
Tests:    29 failed, 6146 passed (83977 assertions)
Duration: 672.56s
Parallel: 4 processes
```

The 29 failures are all existing tests that write what decisions 12 and 25 now refuse; they are not edited (the build rule), and each needs a test change:

| Existing test | Refused by | Change it needs |
|---|---|---|
| `AccountsSchemaTest` "lets a whole group go at once (members cascade with it)" | `family_members_family_group_id_foreign` is RESTRICT (decision 12) | expect the refusal of that FK instead of the cascade |
| `ConcurrencyTest` "keeps an adult in the family when the last two adults leave at the same moment" (both levels) | `family_groups.holder_member_id` NOT NULL; a holder needs a login (decision 12) | give the race holder a login and insert the group and its holder row with `holder_member_id` in one committed transaction |
| `AccountsSchemaTest` "consent_current view: shows the latest record per person and key" | `consent_documents_published_key_unique` (decision 25) | retire terms v1 before publishing v2 |
| `tests/Support/AccountsFlowsFixtures::publishNewVersion()`, used by 25 tests (`ConsentGateRoutesTest` 16, `ReConsentTest` 7, `TicketNumberBindingTest` 1, `AuthPagesWiringTest` 1) | `consent_documents_published_key_unique` (decision 25) | set the older published rows of the key to `retired` before inserting the new version, as `PublishConsentText` does |

Pint (`--test`) and Larastan on the 15 code files of 7e161d7: `PASS ... 15 files`, `[OK] No errors`. On the three test files: Pint clean; Larastan reports only Pest's dynamic `$this->a` style properties, as it does on the house race files (`ConcurrencyTest`, `Wp09RaceTest`).

Departures of this part (also in the lead's progress file):

- W8S1-1: `family_members_role_guard` is an AFTER trigger whose name sorts after `family_members_last_adult_guard` (the plan said BEFORE), so a demotion or move that would also strand a dependant keeps its last-adult message; the refusals are the same.
- W8S1-2: `account_invitations.invite_code_hash` is `bytea` (32 raw bytes, CHECK), not text: `SchemaConventionsTest` types every `*_hash` column bytea except its password-hash list, which is an existing test.
- W8S1-3: `family_groups_holder_check` leaves a pointer to a row outside the group to the FK `family_groups_holder_member_foreign` (both deferred, same moment), so that case is refused under the FK's name.
- W8S1-4: `AccountsRaceTest` copies the body of `raceCleanupSince` as `accountsRaceCleanup` (that helper lives in `ConcurrencyTest.php`, which a parallel process may not have loaded) and uses one process: B takes its snapshot, A writes and commits, then B writes.

Left of step 1 (the next session): `PersonAccess` and the other access pieces with `PersonAccessMatrixTest` and `PatientRoleSyncTest` red first; `tests/Support/ActingFor.php`; `GrantAccess` / `RevokeAccess`; the Core `DataRights` contracts, registry, `person-data-map.php` and `PersonDataMapTest`; `InviteCodeMac`; the ten settings, four limiters and two permission keys; the consent document seeds; the Foundation edits; `RequireIfMatch`; the `AreaTree` move of the two sign-up reads; the empty Action, controller and page files, `types/accounts-pages.d.ts`, the lang skeletons; model casts for the new columns.

## Step 1, the rest (lead, session W8S2)

Each pair: the failing tests committed and pushed alone, then the code with those test files unchanged. Red outputs in `H:/WORK/AZMION/wp08-scratch/out/W8S2-red-*.txt`, green in `W8S2-green-*.txt`.

| Item | Red (tests only) | Code | Green |
|---|---|---|---|
| Ten settings, four limiters, two permission keys | 9d46b69, f3078c7 (SettingCatalogueTest 23 to 24) | fed5c86 | their tests green |
| PersonAccess, Scope, PersonBasis, LegalHolds, SensitiveAction, SyncPatientSideRoles, the two resolver bindings (`scoped()`) | 2dc342b (55 failed, 3 passed) | 4abe288 | 58 passed |
| tests/Support/ActingFor.php, GrantAccess, RevokeAccess | 4596317 (9 failed, 3 passed) | e207dfd, dd61431 (Larastan) | 10 passed, 2 failed: the red test bug below |
| Core DataRights contracts, registry, person-data-map.php (109 rows, all implemented false) | 5ed1774 (fatal at load) | 46f8c8e | 28 passed |
| Core\Crypto\InviteCodeMac | 999395e | 157d467, Pest.php cda2443 | 13 passed |
| Foundation edits: CodePurpose phone_move_new, TicketKind MoveObjection and PhoneMove, the serverPurpose argument, DeliverCode arm, SecurityNotices erased rule, TombstoneLogin | 38267d0 | b55974c | 126 passed; Foundation 1044 passed; Schema 2356 passed |
| RequireIfMatch and its alias; ConsentPages and SignUpDetailsRequest through AreaTree; the two ARCH_AREAS_READ_EXCEPTIONS lines deleted | 862b682 (6 failed) | b8dc3c2 | 75 passed (RegisterPatientTest unchanged) |
| Consent document seeds, AccountInvitation and PhoneChangeEvidence with factories, casts of the new columns | 1b74210 (11 failed) | 7142bfd | 11 passed |
| Factory states for the new columns; accounts_errors complete; accounts skeleton | 6c262ef (4 failed) | 9808030 | 15 passed |
| Empty Action, controller and page files (55, 18, 26), one owner each | none (no behaviour) | 0e171f0 | Pint, Larastan, fmt, lint, types clean |

Red test with a bug, not edited (the build rule): `tests/Feature/Accounts/SharingTest.php` calls `TestClock::advance()` with an int, and it takes `DateInterval|string`. The change it needs: line 61 `advance(2 * 86400)` to `advance('2 days')`; lines 103 and 107 `advance(60)` to `advance('60 seconds')`. With that change in a scratch copy: 8 passed.

Existing test that the resolver bindings change, not edited: `tests/Unit/Core/Auth/BasePolicyTest.php` "binds a deny-all answer for every resolver until a module plugs in" expects `NobodyActsFor` and `NoShares` (lines 40 and 42) and now gets `PersonAccess`, because WP-08 plugs in the real resolvers. The change it needs: expect `PersonAccess` for both, or reword the case to "a module's binding replaces the deny-all default".

Gate on dd61431 (every step of scripts/check.ps1, run one by one; outputs `out/W8S2-gate-*.txt`):

```
spec-columns --check: 161 tables, 1384 columns match spec/02 (exit 0)
spec-settings --check: 196 spec rows, 209 keys match spec/08 (exit 0)
spec-permissions --check: 16 modules, 172 spec rows match spec/03 (exit 0)
check:fmt: All matched files use the correct format, 446 files (exit 0)
check:lint: exit 0
types:check: exit 0
vitest unit: Test Files 130 passed, Tests 1144 passed (exit 0)
test:browser: Test Files 11 passed, Tests 487 passed (exit 0)
build: exit 0
Pint --test: PASS 1429 files
Larastan level 7: no errors (one error found and fixed in dd61431)
no-dev-autoload: OK (exit 0)
<run dorodi_test_wp08> php artisan test --parallel --processes=4 (on 9808030 plus the empty files; dd61431 is a type-only change)
Tests:    3 failed, 6327 passed (84830 assertions)
Duration: 1007.98s
```

The 3 failures are the two SharingTest cases of the red test bug and the BasePolicyTest case, both described above; neither is edited.

Left of step 1: `types/accounts-pages.d.ts` (the props contract of the 17 patient and website pages). The plan names the pages and their routes but no props, so the contract is a design piece read from spec/06 (PA-84 to PA-98, WB-17, WB-27) before group E starts.

Departures W8S2-1 to W8S2-15 are in `H:/WORK/AZMION/wp08-scratch/PROGRESS-W8S2.md`; the ones that change a plan line: W8S2-1 (FamilyGroupFactory kept: 13 calls in 7 files add their holder through `FamilyMemberFactory::holder()`), W8S2-11 (the exception lines went in the red commit, just before the move), W8S2-14 (the cooloff_active title over the API falls back to the code until auth_errors has the key), W8S2-15 (no empty Api controllers: the plan does not name them).

## Step 1, the last two pieces (lead, session W8S3)

Log: `H:/WORK/AZMION/wp08-scratch/PROGRESS-W8S3.md`. Outputs: `H:/WORK/AZMION/wp08-scratch/out/W8S3-*.txt`.

### Piece 1: the cooloff_active words (W8S2-14 closed)

Lead's decision of 22 Dec 2026: `SensitiveAction` throws Foundation's `AuthProblem('cooloff_active')`, whose API title reads `auth_errors` only, so the API answered with the bare code. One key `auth_errors.cooloff_active` now holds the words in bn and en, with the meaning of `accounts_errors.cooloff_active` (the English is the same text; the Bangla says রিসেট for "reset", the word `auth_errors` and the glossary use, where `accounts_errors` says বদলানো). `AuthProblem` is unchanged; `auth_errors` joins the Foundation edit list for this key only (one line in the plan's section "Changes after WP-09 merged (21 Dec 2026)").

| Item | Red (tests only) | Code | Green |
|---|---|---|---|
| `auth_errors.cooloff_active` in bn and en | fe362f9 (5 failed, 4 passed: the API title was `cooloff_active`; the page key was missing) | see the pair line in PROGRESS-W8S3 | StepUpListTest 9 passed; with LangPlaceholdersTest, TranslationsTest, ApiErrorContractTest, ApiLanguageTest, StepUpTest: 155 passed (3554 assertions) |

### Piece 2: the page props contract

`resources/js/types/accounts-pages.d.ts` (NEW): 17 page types, one per patient and website page of Files, Web, and 38 shared types; `AccountsPageComponents` maps the 17 component names. `types/admin-pages.d.ts` (MODIFIED): 9 WP-08 admin page types with 16 shared types, 9 rows in `AdminPageComponents`, and `RecordHistoryPageProps.subject.type` gains `data_request` and `account` (Interfaces 7); no other existing type changed. `tests/Support/AccountsPagesContract.php` (NEW) reads accounts-pages.d.ts, auth-pages.d.ts and kit/data/list-query.ts, as AdminPagesContract does for its files. Each undecided prop is the smallest shape, marked `ASSUMPTION` in the file (14 lines in accounts-pages.d.ts, 9 in admin-pages.d.ts).

| Item | Red (tests only) | Code | Green |
|---|---|---|---|
| The contract and its reader | 0197aa3 (6 failed: the reader class missing, the 9 admin pages and the 2 history types absent) | 830fcc3 | AccountsPagesContractTest 6 passed (104 assertions); a misspelt type name fails the name walk (checked by hand, then put back); `tsc --noEmit --skipLibCheck false`: 0 errors (the repo's tsconfig skips `.d.ts` files) |

Existing test that now fails, not edited: `AdminPagesWiringTest` "reads every page type of the contract and rejects a missing, an extra or a nested key" (line 62) compares `AdminPageComponents` with its own list of the 17 WP-09 pages. The change it needs: add the 9 WP-08 pages to that list when the step-4 wiring test visits them, or take them out of the comparison until then.

Gate steps after 830fcc3 (W8S3):

| Check | Command | Result |
|---|---|---|
| JS format | `pnpm check:fmt` | `All matched files use the correct format.` `Finished in 1229ms on 448 files using 4 threads.` exit 0 |
| JS lint | `pnpm check:lint` | exit 0, no finding |
| Types | `pnpm run types:check` | exit 0, nothing printed |
| JS tests (jsdom) | `pnpm test` | `Test Files  131 passed (131)`, `Tests  1147 passed (1147)`, `Duration  103.26s` |
| JS browser tests | `pnpm test:browser` | `Test Files  11 passed (11)`, `Tests  487 passed (487)`, `Duration  130.94s` |
| PHP style | `<run dorodi_test_wp08> vendor/bin/pint --test` | `PASS ... 1433 files` |
| Static analysis | `<run dorodi_test_wp08> vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | `[OK] No errors` |
| PHP tests, parallel | `<run dorodi_test_wp08> php artisan test --parallel --processes=4` | **`Tests: 1 failed, 6358 passed (85280 assertions)`**, `Duration: 793.11s`, `Parallel: 4 processes`; the 1 is `AdminPagesWiringTest` above |
| Build, spec yardsticks, no-dev autoload | in `scripts/check.ps1` only | not run in W8S3 |

### After review RW8S3: the contract and plan fixes (W8S4, 22 Dec 2026)

The review of the page props contract (`H:/WORK/AZMION/wp08-scratch/review-W8S3/REPORT.md`, section "Item C") found six scope leaks (L1 to L6), four other points and four of the 23 `ASSUMPTION` lines to change. The lead's decisions on them are one block in the plan's section "Changes after WP-09 merged (21 Dec 2026)". Each finding was read again on the files first; all held. Types and plan text only: no PHP, no page code, no test file changed. What they ask of the code is built and proven by groups A, C and D and in step 4; nothing of it runs yet.

Outputs: `H:/WORK/AZMION/wp08-scratch/out/W8S4-*.txt`.

| Check | Command | Result |
|---|---|---|
| Types | `pnpm run types:check` | exit 0, nothing printed |
| The `.d.ts` files themselves | `pnpm exec tsc --noEmit --skipLibCheck false` | exit 0, 0 errors |
| Format of the two type files | `pnpm exec vp fmt --check` on both | `All matched files use the correct format.` exit 0 |
| The contract tests | `<run dorodi_test_wp08> php artisan test --compact tests/Feature/Accounts/AccountsPagesContractTest.php tests/Feature/Admin/AdminPagesWiringTest.php` | `Tests: 15 passed (216 assertions)`, exit 0 |
| The whole PHP and JS suites | none | not run in W8S4 (types and text only) |

## Step 2, group A `people` (session W8A, 22 Dec 2026)

Decisions 5 to 7, 9 to 16, 21, 22, 48 and 49. Each pair: the failing tests committed and pushed alone, then the code with those files unchanged. Red outputs in `H:/WORK/AZMION/wp08-scratch/out/W8A-red-*.txt`.

| Tests | Red | Code |
|---|---|---|
| ProfileTest, ProfileFieldAccessTest | e0f0995, 44e06ac | e7af4b6 |
| IdentityTest | d1e2533 | a111105 |
| AllergyConditionTest | 8b0d0cd | b3e751a |
| PreferencesTest | 314b0fe | a972093 |
| FamilyGroupTest | bf2f254 | fbbc720 |
| DependantTest | 3b4cfba | 3840e49 |
| RemovedDependantTest | e6dd96f | 38fffa7 |
| InvitationTest, InvitationCodeTest | 2eabeb0, 23b3724 | b5f837a |
| FamilyLeaveTest, HolderTransferTest | b271f62, 732dfa4 | c6da6c0 |
| CaregiverLinkTest | a6fec2a | b6fde11 |
| CaregiverExpiryTest | 7171a3f | 26456f6 |
| UiPreferencesTest | 7538c46 | ac53ae2 |
| AccountsRaceTest, the behaviour half | 0c93b63, never red: written after the Actions, green at the first valid run | none needed |

Gate (every step of scripts/check.ps1, one by one; outputs `out/W8A-gate-*.txt`):

```
spec-columns, spec-settings, spec-permissions --check: exit 0
check:fmt: All matched files use the correct format, 448 files (exit 0)
check:lint: exit 0
types:check: exit 0
vitest unit: Test Files 131 passed, Tests 1147 passed (exit 0)
test:browser: Test Files 11 passed, Tests 487 passed (exit 0)
build: exit 0
Pint --test: PASS 1490 files
Larastan level 7: no errors
no-dev-autoload: OK (exit 0)
<run dorodi_test_wp08> php artisan test --parallel --processes=4 (on 0c93b63 plus the test edit of 4d91bc3)
Tests:    13 failed, 6701 passed (87519 assertions)
Duration: 1200.01s
```

After that run one test case was added (3c18616, passed on its own); no app code changed.

The 13 failures are red cases of group A that are wrong as committed. They are not edited (the build rule); each has a correct case beside it that passes. The change each one needs:

| Case | Change |
|---|---|
| ProfileTest "takes any upazila, outside coverage too" | line 167: no seeded upazila is out of coverage; take `AccountsFlowsFixtures::upazila()` and set its `in_coverage` to false first |
| AllergyConditionTest "keeps the rows of a doctor read-only", conditions x put and delete (2) | line 133: drop the random `consult_id` (foreign key) |
| FamilyGroupTest "reads the family page with the same number of queries" | open the page once before each count (permission cache) |
| DependantTest "opens the add form of a group" | line 82: `toBe(18)` to `toBe(16)`, the default of `accounts.own_account_age` |
| DependantTest "asks for the declaration at the own-account age" | lines 167 and 168: the years 2009 to 2011 |
| InvitationTest "joins the family on accept" and "tells the inviter of a decline" (2), InvitationCodeTest "ends the invitation after otp.max_attempts" | lines 324, 375 and 107: `notifications` has no `body`; read `PeopleFixtures::notice(key)->body_enc` |
| CaregiverLinkTest "offers and takes recordings only while the setting is on" | line 110: the system may not set a setting after a request; set it before the first one |
| CaregiverLinkTest "does not open a link whose basis is gone", the inviter no longer manages | line 252: add a second adult first; the database refuses a dependant without an adult |
| CaregiverExpiryTest "repairs a side role" (2) | line 145: drop `granted_at`; `user_roles` has no such column |

Departures W8A-1 to W8A-26 are in `H:/WORK/AZMION/wp08-scratch/PROGRESS-W8A.md`.

### Step 2, group A: fix round after RW8A-SEC (session W8AF, 22 Dec 2026)

The security review `H:/WORK/AZMION/wp08-scratch/review-W8A-sec/REPORT.md` on dba96aa, with the lead's decisions in plan-WP-08.md ("22 Dec 2026, lead's decisions after review RW8A-SEC"). Each pair: the failing tests committed and pushed alone, then the code with the tests unchanged. New cases are in new files (`tests/Feature/Accounts/SecurityRound*Test.php`) and at the end of `AccountsRaceTest`.

| Decision | Tests | Red | Code |
|---|---|---|---|
| M4 | SecurityRoundSessionTest | 08c764a | 0aa5152 |
| L1, L2, L3 | SecurityRoundRolesTest, AccountsRaceTest | 6ed42e6 | 1069753 |
| M3, W8A-23, L5 | SecurityRoundRolesTest | 870df26 | c1d9bfa |
| M2, L4, L14 | SecurityRoundInvitationTest | 43ed40e | 58bc13b |
| L6 | AccountsRaceTest | 20dcdb0, test corrected in 858e645 | 1ee45f2 |
| M1 | SecurityRoundProfileTest | 4857b26 | 1cd381d |
| L8, L9, L15 | SecurityRoundCodeTest | ed32552 | efaa6c3 |
| L7, L10, L12, L13, L16, W8A-8 | SecurityRoundRecordTest | 9c6d9b6 | 4d49bb0 |
| the refused callers without a test | SecurityRoundRefusedTest, added cases, green at the first run | 99ffd32 | none needed |
| L11 | not built: a named item for group F in the plan | | |

L6 was not a clean red and green: the first red (20dcdb0) failed for a wrong reason in two of the three Actions (the forked child had no permission), and the code was pushed before that was seen. The test was corrected afterwards (858e645); then the old Actions were put back in the tree and it failed on all three for the right reason (6 failed, 6 passed, `out/W8AF-red-L6.txt`), and with 1ee45f2 it passed (12 passed).

The 13 failing cases of the table above were corrected by the independent reviewer (0d944eb, merged in 7d1852d).

Cases that a decision made wrong are not edited here. The hunks, each with its reason, are in `H:/WORK/AZMION/wp08-scratch/review-W8AF/proposed.diff` for an independent reviewer: CaregiverLinkTest (M2: `versions` in the form and the second consent row; W8A-23: the path), CaregiverExpiryTest (M2: `versions`), DependantTest (L10: a reason from the list), ProfileTest (W8A-8: the percentage computed now; M1: a managed child was given the birth date of an adult).

Runs (code of 99ffd32, the last commit that changes the app or a test; outputs `out/W8AF-*.txt`):

```
<dorodi_test_wp08_people> php artisan test --compact tests/Feature/Accounts tests/Feature/Ui tests/Unit/Accounts tests/Architecture tests/Feature/Core/Settings tests/Feature/RouteCoverageTest.php
Tests:    41 failed, 982 passed (45455 assertions)      all 41 are cases the proposed diff corrects:
          CaregiverLinkTest 37, ProfileTest 2, CaregiverExpiryTest 1, DependantTest 1
<dorodi_test_wp08_people> those four files with proposed.diff applied, then reverted
Tests:    128 passed (744 assertions)
<dorodi_test_wp08_race> php artisan test --compact tests/Feature/Schema/Concurrency/AccountsRaceTest.php
Tests:    76 passed (208 assertions)
Pint --test on the 52 PHP files of the round: PASS
Larastan level 7, all configured paths: No errors
check:fmt 448 files, check:lint, types:check: exit 0
```

LangPlaceholdersTest ran inside tests/Feature/Ui. Not run here: the whole suite, vitest, the browser tests and the build (the lead's gate).

## Steps 2 to 7 (24 Dec 2026)

Everything above is the state of its day (steps 0, 1 and group A). The same holds for the texts of the parts in `evidence/wp-08/parts/`: where one of them says "not run" or "open", this section is the later word.

| Part | What it built | Its own proof |
|---|---|---|
| A, rounds 1 and 2 | people, families, invitations, caregivers | above, and `parts/a-round-2.md` |
| B | sharing, hidden items, access log | `parts/b-sharing.md` |
| C | consent texts, consent log, renewal | `parts/c-consent.md` |
| D1 | export, correction, deletion, legal holds | `parts/d1-data-rights.md` |
| D2 | number moves by support | `parts/d2-number-moves.md` |
| E1, rounds 1 and 2 | patient pages | `parts/e1-patient-pages.md`, `parts/e1-round-2.md` |
| E2, rounds 1 and 2 | staff pages | `parts/e2-staff-pages.md`, `parts/e2-round-2.md` |
| F0 to F4 | the 60 days of CR-28: switched off, the wait, the end, the own account, the pages | `parts/f0-switched-off.md`, `f1-wait.md`, `f2-end.md`, `f3-own-account.md`, `f4-pages.md` |

### The whole suite

Run on 24 Dec in parts, each on its own database, on commit bab79119 (`evidence/wp-08/outputs/full-round.txt`): **9469 passed, 3 skipped, 0 failed**. The commits after it are named under "Repairs after the second walk"; for them the tests they touch were run again, and the whole suite runs in CI on the pull request.

| Part | What is in it | Exit | Last line |
|---|---|---|---|
| acc1 | part of the split below | exit 0 | 385 passed (3186 assertions) |
| acc0 | part of the split below | exit 0 | 369 passed (2665 assertions) |
| acc2 | part of the split below | exit 0 | 3 skipped, 484 passed (3750 assertions) |
| acc3 | part of the split below | exit 0 | 552 passed (3836 assertions) |
| acc5 | part of the split below | exit 0 | 254 passed (4279 assertions) |
| arch | tests/Architecture | exit 0 | 70 passed (1276 assertions) |
| acc4 | part of the split below | exit 0 | 421 passed (3482 assertions) |
| admin | tests/Feature/Admin | exit 0 | 491 passed (3761 assertions) |
| found1 | part of the split below | exit 0 | 545 passed (3989 assertions) |
| core0 | part of the split below | exit 0 | 421 passed (1963 assertions) |
| core1 | part of the split below | exit 0 | 622 passed (41462 assertions) |
| sch1 | part of the split below | exit 0 | 974 passed (2670 assertions) |
| found0 | part of the split below | exit 0 | 537 passed (5978 assertions) |
| con0 | part of the split below | exit 0 | 338 passed (1024 assertions) |
| con1 | part of the split below | exit 0 | 266 passed (884 assertions) |
| sch0 | part of the split below | exit 0 | 1306 passed (3733 assertions) |
| rest | the other Feature folders, tests/Unit, tests/Schema | exit 0 | 1434 passed (20609 assertions) |

acc0 to acc5 split tests/Feature/Accounts, found0 and found1 tests/Feature/Foundation, core0 and core1 tests/Feature/Core, sch0 and sch1 tests/Feature/Schema, con0 and con1 its Concurrency folder (the races, both isolation levels, real commits).

| Check | Result |
|---|---|
| Browser tests, Chromium (`vp test run --project browser`) | 15 files, 620 passed |
| Page and unit tests (`vp test run --project unit`) | 2634 passed |
| Types, lint, format | exit 0 each |
| Pint, Larastan level 7 | clean, no errors |
| Spec yardsticks | columns 161 tables and 1384 columns, settings 196 rows and 209 keys, permissions 16 modules and 172 rows: all match |

### Round trip (step 6)

`evidence/wp-08/outputs/round-trip.txt`, on a scratch database with sample rows. `migrate:rollback --step=11` gives a schema equal to main's, line for line (7105 lines); `migrate` again gives the new one (7345 lines) with no difference; the row counts before and after are the same; the sample seeds again; the partial rollback of ten and the way up again end in the same schema. `sample:reset` was not run by hand, because it asks a person to type RESET; its own tests cover it.

### Walks by a fresh checker on a production build

| Walk | Verdict | What came of it |
|---|---|---|
| 1, 24 Dec, commit ec68dd5c (`evidence/wp-08/final-walk-1.md`) | partial: journeys 1, 2 and most of 3 and 4; no blocker, no leak, no server error | findings 1 to 4 repaired, plan text "the four repairs after the final walk" |
| Journeys 5, 6, 7 (the lead's session, same day) | held: consents with withdraw and renew, export, correction, deletion with the staff side, number move | no new finding above LOW |
| 2, 24 Dec, commit 1c892808 (`evidence/wp-08/final-walk-2.md`) | NOT VERIFIED: the four repairs hold, the end of journey 3 failed | the six findings below, repaired, one of them narrowed |
| 3, 24 Dec, commit 0c833dc3 (`evidence/wp-08/final-walk-3.md`) | VERIFIED: the six findings hold in Bangla and English, and so do a stranger's valid form and a caregiver with the profile right; no server error | one LOW: the staff consent log still named a giver for a consent nobody gave; repaired after the merge, consent-log.test |

### Repairs after the second walk

| Finding | Red | Code | How it is held |
|---|---|---|---|
| 1 HIGH: the young person could not stay in the family. The query builder drops the microseconds of a Carbon value, so the two equal times met only on a full second, where the test clock always stands | 2b18e10f | c90d35c1 | OwnAccountStayTest with a clock between two seconds |
| 2: "Too many wrong PINs" after a number move by support | 8fc1031c | 64730ee5 | StepUpListTest |
| 3: an old tab on an allergy or condition that is gone ended in a bare 404. The record of a removed child keeps its 404 on purpose: a form answers there exactly as for a stranger, and ProfileTest and PickedPersonTest hold that | 2b18e10f and e3bf42e8, narrowed in 209f2290 | c90d35c1 and 28c1f1e2 | OldTabTest |
| 4: the sender was told to ask for an invitation | 8fc1031c | 64730ee5 | StepUpListTest |
| 5: "1440 minutes" | 8fc1031c | 64730ee5 | StepUpListTest, code-step.test |
| 6: a consent nobody gave named a giver | 2b18e10f | c90d35c1 | consent-row.test |

The first red of finding 3 failed in six cases for a wrong reason (the test removed the child by the wrong id); e3bf42e8 corrects the test, and without the code all ten cases then failed with 404 in place of 303.

One older test changed with finding 3, confirmed by the lead: AllergyConditionTest asked for a 404 when the own person id came with a stranger's row id. The answer is now the own record with one sentence, and the test asks for more than before: the answer is the same as for an id nobody has, and the stranger's row is unchanged.

Search for more of the kind of finding 1: the Accounts tests ran once with a test clock that never stands on a full second (a local change of TestClock, taken back): 2442 passed, 23 failed. Eight are finding 1 itself. The other fifteen are tests of the exact second in which something ends (a link or an invitation is then open for less than one second longer) or compare a full second with a fraction. In the code, `StayOffer` was the only place that looks for an equal stored time.

### Not proven here

- Real SMS delivery: no SMS service is connected yet.
- A native read of the Bangla texts, the legal texts among them (marked as draft on the page).
- The mobile app's API was not walked by hand (its tests are in the suite); no screen reader was used (axe runs in the page tests).
- In-app notices are stored, but no page shows them before WP-15.
- A deploy must run `db:seed`: two message templates are new.

Pictures with sample people only: `evidence/wp-08/screens/`.
