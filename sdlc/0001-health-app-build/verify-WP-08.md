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
