# Verify: WP-09 Admin core (settings editor, rule data, brand settings CR-12, coverage areas, CMS, roles and staff admin)

- Change folder: `sdlc/0001-health-app-build/`. Reads plan-WP-09.md (accepted in advance by delegation, 13 Dec 2026; the departures are in its sections "Departures during the build", steps 1, 4, 5 and 6).
- Branch checked: `wp/09-admin-core`, worktree `H:/WORK/AZMION/healthcare-app-wp09`. Step 6 opened this file with the round trip (below) on code head **6964e39**. Step 7 checked code head **9822a13** (the last code or test commit; this file is in the commit after it): the lead's gate gate-wave11 on 9822a13 is green, and every Proof item of the plan was run again on 9822a13 by the step 7 proof writer, each command with its literal output below.
- What step 7 added: "Checks run" (the gate on 9822a13), "Proof items from the plan" (one block per Proof bullet, in the plan's order), the three planted menu violations of decision 46 (step 4), the full PHP suite run serially once, "Gate failure and the race-test order fix", "Known limits and carried items", and the heading "Verifier rounds".
- Checked on Joy's PC on 21 Dec 2026. PHP ran only in one-off containers of this worktree (`run --rm --no-deps`, its own vendor volume `dorodi_vendor_wp09`), never in the shared `app` container. The round trip used its own scratch database. Step 7 used only the test databases the Proof bullets name (`dorodi_test_wp09_settings`, `_race`, `_access`, `_rules`, and `_content` where a bullet says plain `<run>`); the dev database (`dorodi`) and the other `dorodi_*` databases were not touched.
- `<run>` below is `sh H:/WORK/AZMION/wp09-scratch/dc.sh <db>`: the plan's `docker compose -p dorodi -f infra/local/compose.yaml -f infra/local/compose.worktree.yaml --env-file H:/WORK/AZMION/healthcare-app-2026-12-03/infra/local/.env run --rm --no-deps -T -e DB_DATABASE=<db> app` prefix, with only the database name filled in. Output files are in `H:/WORK/AZMION/wp09-scratch/out/S7P-*.txt`. Pasted output has the colour codes, the `Container ... Creating/Created` lines of docker compose and the long lines of dots taken out; nothing else is changed. Where a block needs the test names, the same command ran once more without `--compact` (with `COLUMNS` wide enough that the names are not cut), named as such.

## Checks run (literal output)

The lead's gate gate-wave11 on code head 9822a13: log `H:/WORK/AZMION/wp09-scratch/gate-wave11.log`, exit file `H:/WORK/AZMION/wp09-scratch/gate-wave11.exit`. Not run again in step 7 (the lead ran it; this table reads its numbers from the log).

| Check | Command (inside `scripts/check.ps1`) | Expected | Result in gate-wave11.log |
|---|---|---|---|
| All checks, one command | `pwsh -NoProfile -File scripts/check.ps1 -ServerPath H:/WORK/AZMION/healthcare-app-wp09 -EnvFile H:/WORK/AZMION/healthcare-app-2026-12-03/infra/local/.env -TestDatabase dorodi_test_wp09` | exit 0 | `ALL CHECKS PASSED`; exit file `GATE_EXIT=0` |
| Yardstick spec/02 | `scripts/spec-columns.py --check` | match | `161 tables, 1384 columns: apps\server\tests\Schema\spec02-columns.json matches spec/02` |
| Yardstick spec/08 | `scripts/spec-settings.py --check` | match | `196 spec rows, 209 keys: apps\server\tests\Schema\spec08-settings.json matches spec/08` |
| Yardstick spec/03 | `scripts/spec-permissions.py --check` | match | `16 modules, 172 spec rows: apps\server\tests\Schema\spec03-permissions.json matches spec/03` |
| JS format | `vp fmt --check --threads=4` | clean | `All matched files use the correct format.` `Finished in 955ms on 414 files using 4 threads.` |
| JS lint (type-aware) | `vp lint --threads=4` | clean | no finding printed, the gate went on |
| Types | `tsc --noEmit && tsc --noEmit -p tsconfig.browser.json` | clean | nothing printed, the gate went on |
| JS tests (jsdom) | `vp test run --project unit` | all pass | `Test Files  128 passed (128)`, `Tests  1131 passed (1131)`, `Duration  94.60s` |
| JS browser tests (Chromium) | `vp test run --project browser` | all pass | `Test Files  11 passed (11)`, `Tests  487 passed (487)`, `Duration  146.32s` |
| Production build | `vp build` | succeeds | `2474 modules transformed.`, `built in 47.59s` |
| PHP style | Pint `--test` | clean | `PASS ... 1281 files` |
| Static analysis | Larastan level 7 | 0 errors | `[OK] No errors` |
| No sample data in production autoload | `scripts/no-dev-autoload.sh` | OK | `OK: composer dump-autoload --no-dev has no Database\Sample; the dev autoloader has it.` |
| PHP tests, PostgreSQL 18, parallel | `php artisan test --parallel` on `dorodi_test_wp09` | all pass | **`Tests: 5932 passed (82882 assertions)`**, `Duration: 764.03s`, `Parallel: 12 processes` |
| CI (GitHub) | `ci` workflow on the PR | green | [ ] open: the PR is not opened yet (the lead's, after the verifier rounds and the rebase) |

The gate before it, gate-wave10 on f9f11c2, failed one race test; see "Gate failure and the race-test order fix (step 7)" below.

## Proof items from the plan

One block per bullet of the plan's section "Proof", in the plan's order: the command, the literal output, and what it proves. Every run is on code head 9822a13, 21 Dec 2026, in a one-off container (`<run <db>>` is defined at the top of this file). Exit code 0 for every command below unless a block says otherwise; no check failed.

### 1. All checks (the gate) and CI

Command: `pwsh -NoProfile -File scripts/check.ps1 -ServerPath H:/WORK/AZMION/healthcare-app-wp09 -EnvFile H:/WORK/AZMION/healthcare-app-2026-12-03/infra/local/.env -TestDatabase dorodi_test_wp09`, run by the lead as gate-wave11 on 9822a13 (not run again here). The lines of `gate-wave11.log` that carry a result, then the exit file `gate-wave11.exit`:

```
==> Spec yardstick spec/02 (columns)
161 tables, 1384 columns: apps\server\tests\Schema\spec02-columns.json matches spec/02
==> Spec yardstick spec/08 (settings)
196 spec rows, 209 keys: apps\server\tests\Schema\spec08-settings.json matches spec/08
==> Spec yardstick spec/03 (permissions)
16 modules, 172 spec rows: apps\server\tests\Schema\spec03-permissions.json matches spec/03
==> JS format (Vite+)
All matched files use the correct format.
Finished in 955ms on 414 files using 4 threads.
==> JS lint (Vite+, type-aware)
==> TypeScript types
==> JS tests (Vite+)
 Test Files  128 passed (128)
      Tests  1131 passed (1131)
   Duration  94.60s (import 39%, tests 27%, environment 24%, setup 8%, transform 1%)
==> JS browser tests (Vite+, Chromium)
 Test Files  11 passed (11)
      Tests  487 passed (487)
   Duration  146.32s (tests 94%, import 2%, worker 2%, setup 2%)
==> Production build
✓ 2474 modules transformed.
✓ built in 47.59s
==> PHP style (Pint)
    PASS   ......  1281 files
==> PHP static analysis (Larastan level 7)
 [OK] No errors
==> Production autoload has no sample data
OK: composer dump-autoload --no-dev has no Database\Sample; the dev autoloader has it.
==> PHP tests (Pest, parallel)
  Tests:    5932 passed (82882 assertions)
  Duration: 764.03s
  Parallel: 12 processes
ALL CHECKS PASSED

$ cat gate-wave11.exit
GATE_EXIT=0
```

Proves: every check of the gate passed on 9822a13 (`$LASTEXITCODE` written as `GATE_EXIT=0`, never read through `grep`). The whole table is in "Checks run" above.

- [ ] CI green on the PR: open, for the lead (the PR comes after the verifier rounds and the rebase onto `main`).

### 2. Settings model and behaviour (clear, cancel, the two named cancel cases, visibility, warnings)

Command: `<run dorodi_test_wp09_settings>` `php artisan test --compact tests/Feature/Core/Settings tests/Unit/Core/Settings` (`out/S7P-settings.txt`)

```
  Tests:    292 passed (39294 assertions)
  Duration: 275.70s
```

The model test and the two named cancel cases by name: the same database, `env COLUMNS=300 php artisan test tests/Feature/Core/Settings/SettingsInForceModelTest.php tests/Feature/Core/Settings/SettingsCancelTest.php tests/Feature/Core/Settings/SettingsCancelCrossCheckTest.php` (`out/S7P-settings-names.txt`):

```
   PASS  Tests\Feature\Core\Settings\SettingsInForceModelTest
  ✓ it agrees with the reference model over 500 generated sequences of set, clear, schedule and cancel  122.62s
  ✓ it by hand: schedule, cancel, set now, read after the instant gives the value set now  0.46s
  ✓ it by hand: a cancelled value never refuses a save in a cross check  0.37s

   PASS  Tests\Feature\Core\Settings\SettingsCancelTest
  ✓ it cancels a scheduled value as a fact: the value never starts and the row names what it cancels  0.36s
  ✓ it never brings a cancelled value back: schedule, cancel, set now, read after the instant (review R3)  0.34s
  ✓ it cancels a scheduled clear, so the override stays  0.34s
  ✓ it leaves a level that held only the cancelled value with nothing: cleared, the old value kept in the mirror  0.33s
  ✓ it refuses to cancel a change that has started, a cancel, and a change cancelled before; writes nothing  0.38s
  ✓ it refuses a change that becomes due while it waits: the instant has come by the time it is cancelled  0.34s
  ✓ it drops a cancelled value from valuesFrom(), so a cross check no longer refuses a save against it  0.36s
  ✓ it asks for the edit permission, then a fresh step-up, like set()  0.33s
  ✓ it dispatches SettingChanged after the commit, effective now  0.34s

   PASS  Tests\Feature\Core\Settings\SettingsCancelCrossCheckTest
  ✓ it refuses a cancel that would bring back a value a later save of the pair never met  0.45s
  ✓ it refuses the cancel of a scheduled clear that would bring back an override a later save never met  0.42s
  ✓ it checks a cancel that leaves the level holding nothing against the parent value, and lets a valid one through  0.38s

  Tests:    15 passed (37330 assertions)
  Duration: 128.41s
```

Proves: the settings suites (WP-02, WP-05 and WP-09, 292 tests) pass on the replaced read path; the in-force reader agrees with the 30-line reference model over 500 generated sequences of set, clear, schedule and cancel, and the two hand-written cases of Risks pass with their own expected numbers ("schedule, cancel, set now, read after the instant" and "a cancelled value against a cross check").

### 3. The cache, proven with real commits (decision 5b)

Command: `<run dorodi_test_wp09_race>` `php artisan test --compact tests/Feature/Schema/Concurrency --filter=CacheCommitted` (`out/S7P-cache.txt`)

```
  Tests:    3 passed (6 assertions)
  Duration: 9.37s
```

By name, the same command without `--compact` (`env COLUMNS=260`, `out/S7P-cache-names.txt`):

```
   PASS  Tests\Feature\Schema\Concurrency\AreasCacheCommittedTest
  ✓ it stores the tree and an upazila in the file cache, serves them again, and drops them when an area write commits  6.43s

   PASS  Tests\Feature\Schema\Concurrency\RuleSetCacheCommittedTest
  ✓ it stores the active version in the file cache, serves it from there, and drops it when a publish commits  1.18s

   PASS  Tests\Feature\Schema\Concurrency\SettingsCacheCommittedTest
  ✓ it stores a read in the file cache, serves it again from there, and drops it when a change commits  1.10s

  Tests:    3 passed (6 assertions)
  Duration: 9.39s
```

Proves: one committing test per group (settings, rule sets, areas) stores a read in the file cache, serves it from there (a real hit), and drops it when a write commits, so the next read has the new value.

### 4. Races, both isolation levels, real commits

Command: `<run dorodi_test_wp09_race>` `php artisan test --compact tests/Feature/Schema/Concurrency --filter=Wp09` (`out/S7P-races.txt`)

```
  Tests:    50 passed (116 assertions)
  Duration: 54.60s
```

Each race by name, the same command without `--compact` (`env COLUMNS=300`, `out/S7P-races-names.txt`):

```
   PASS  Tests\Feature\Schema\Concurrency\Wp09RaceTest
  ✓ Settings → it lets exactly one of two saves from the same page through, on a level with a row and on one without with ('READ COMMITTED') / ('global')  6.18s
  ✓ Settings → it lets exactly one of two saves from the same page through, on a level with a row and on one without with ('READ COMMITTED') / ('area')  0.83s
  ✓ Settings → it lets exactly one of two saves from the same page through, on a level with a row and on one without with ('REPEATABLE READ') / ('global')  0.88s
  ✓ Settings → it lets exactly one of two saves from the same page through, on a level with a row and on one without with ('REPEATABLE READ') / ('area')  0.84s
  ✓ Settings → it refuses the override of a target deleted first, and the delete of a target an override took first with ('READ COMMITTED') / ('area') / ('delete')  1.24s
  ✓ Settings → it refuses the override of a target deleted first, and the delete of a target an override took first with ('READ COMMITTED') / ('area') / ('save')  1.24s
  ✓ Settings → it refuses the override of a target deleted first, and the delete of a target an override took first with ('READ COMMITTED') / ('role') / ('delete')  1.22s
  ✓ Settings → it refuses the override of a target deleted first, and the delete of a target an override took first with ('READ COMMITTED') / ('role') / ('save')  1.20s
  ✓ Settings → it refuses the override of a target deleted first, and the delete of a target an override took first with ('REPEATABLE READ') / ('area') / ('delete')  1.26s
  ✓ Settings → it refuses the override of a target deleted first, and the delete of a target an override took first with ('REPEATABLE READ') / ('area') / ('save')  1.26s
  ✓ Settings → it refuses the override of a target deleted first, and the delete of a target an override took first with ('REPEATABLE READ') / ('role') / ('delete')  1.28s
  ✓ Settings → it refuses the override of a target deleted first, and the delete of a target an override took first with ('REPEATABLE READ') / ('role') / ('save')  1.25s
  ✓ Settings → it never stores the value a reader in a transaction saw under the token of a write committed meanwhile (decision 5b) with ('READ COMMITTED')  0.83s
  ✓ Settings → it never stores the value a reader in a transaction saw under the token of a write committed meanwhile (decision 5b) with ('REPEATABLE READ')  0.83s
  ✓ Access → it Access: SetStaffRoles taking ADM from the last two admins at once leaves one admin with ('READ COMMITTED')  1.33s
  ✓ Access → it Access: SetStaffRoles taking ADM from the last two admins at once leaves one admin with ('REPEATABLE READ')  1.14s
  ✓ Access → it Access: "X add OPS, remove ADM" against "Y add FIN, remove ADM" on the last two admins: one last_admin, no deadlock with ('READ COMMITTED')  1.11s
  ✓ Access → it Access: "X add OPS, remove ADM" against "Y add FIN, remove ADM" on the last two admins: one last_admin, no deadlock with ('REPEATABLE READ')  1.11s
  ✓ Access → it Access: ChangeStaffPhone on an admin against a revoke of the other admin leaves one enrolled admin with ('READ COMMITTED')  1.14s
  ✓ Access → it Access: ChangeStaffPhone on an admin against a revoke of the other admin leaves one enrolled admin with ('REPEATABLE READ')  1.13s
  ✓ Access → it Access: two saves of one role from the same page: the second is stale_write with ('READ COMMITTED')  1.06s
  ✓ Access → it Access: two saves of one role from the same page: the second is stale_write with ('REPEATABLE READ')  1.04s
  ✓ Access → it Access: two saves of one staff profile from the same page: the second is stale_write with ('READ COMMITTED')  0.99s
  ✓ Access → it Access: two saves of one staff profile from the same page: the second is stale_write with ('REPEATABLE READ')  1.00s
  ✓ Access → it Access: a custom role delete against a setting scoped to that role: one wins, never a setting naming a gone role with ('READ COMMITTED')  1.10s
  ✓ Access → it Access: a custom role delete against a setting scoped to that role: one wins, never a setting naming a gone role with ('REPEATABLE READ')  1.04s
  ✓ Rules → it alert first, publish second at READ COMMITTED: the publish waits, then both commit  0.52s
  ✓ Rules → it alert first, publish second at REPEATABLE READ: the publish waits, then gets 40001 and changes nothing  0.53s
  ✓ Rules → it publish first, alert second at READ COMMITTED: the alert waits, then is refused because its set is retired  0.51s
  ✓ Rules → it publish first, alert second at REPEATABLE READ: the alert waits, then gets 40001  0.51s
  ✓ Rules → it two alerts at once at READ COMMITTED: the second waits, then both commit  0.52s
  ✓ Rules → it two alerts at once at REPEATABLE READ: the second waits, then gets 40001 (WP-18 retries it)  0.52s
  ✓ Content → it lets exactly one of two coverage saves, or two renames, of one area from the same page through with ('READ COMMITTED') / ('coverage')  0.75s
  ✓ Content → it lets exactly one of two coverage saves, or two renames, of one area from the same page through with ('READ COMMITTED') / ('rename')  0.69s
  ✓ Content → it lets exactly one of two coverage saves, or two renames, of one area from the same page through with ('REPEATABLE READ') / ('coverage')  0.68s
  ✓ Content → it lets exactly one of two coverage saves, or two renames, of one area from the same page through with ('REPEATABLE READ') / ('rename')  0.65s
  ✓ Content → it lets a coverage save wait for, or retry after, a partner write naming that upazila; both commit with ('READ COMMITTED')  1.08s
  ✓ Content → it lets a coverage save wait for, or retry after, a partner write naming that upazila; both commit with ('REPEATABLE READ')  1.16s
  ✓ Content → it refuses the override of an area DeleteArea removed first, and the delete of an area an override took first with ('READ COMMITTED') / ('delete')  1.17s
  ✓ Content → it refuses the override of an area DeleteArea removed first, and the delete of an area an override took first with ('READ COMMITTED') / ('save')  1.16s
  ✓ Content → it refuses the override of an area DeleteArea removed first, and the delete of an area an override took first with ('REPEATABLE READ') / ('delete')  1.14s
  ✓ Content → it refuses the override of an area DeleteArea removed first, and the delete of an area an override took first with ('REPEATABLE READ') / ('save')  1.19s
  ✓ Cms → it lets exactly one of two saves of the same next version through; the other is stale_write with ('READ COMMITTED')  0.83s
  ✓ Cms → it lets exactly one of two saves of the same next version through; the other is stale_write with ('REPEATABLE READ')  0.64s
  ✓ Cms → it never lets a publish naming a picture and the delete of that picture both pass with ('READ COMMITTED') / ('publish')  1.11s
  ✓ Cms → it never lets a publish naming a picture and the delete of that picture both pass with ('READ COMMITTED') / ('delete')  1.33s
  ✓ Cms → it never lets a publish naming a picture and the delete of that picture both pass with ('REPEATABLE READ') / ('publish')  1.19s
  ✓ Cms → it never lets a publish naming a picture and the delete of that picture both pass with ('REPEATABLE READ') / ('delete')  1.37s
  ✓ Cms → it lets two order saves from the bn and the en row wait for each other: one passes, one is stale_write, no deadlock with ('READ COMMITTED')  0.72s
  ✓ Cms → it lets two order saves from the bn and the en row wait for each other: one passes, one is stale_write, no deadlock with ('REPEATABLE READ')  0.64s

  Tests:    50 passed (116 assertions)
  Duration: 54.84s
```

The plan's list, each with the test that holds it (every one at READ COMMITTED and REPEATABLE READ):

| Plan's race | Test in `Wp09RaceTest` |
|---|---|
| two admins saving one key with the same expected version: one 409 `stale_write` | Settings: "lets exactly one of two saves from the same page through" (a level with a row and one without) |
| area delete against an area-scoped setting insert (both orders) | Settings: "refuses the override of a target deleted first ..." (area, both orders); Content: "refuses the override of an area DeleteArea removed first ..." (both orders) |
| custom role delete against a role-scoped setting insert | Settings: the same test with role (both orders); Access: "a custom role delete against a setting scoped to that role" |
| critical alert insert against the publish that retires its set (both orders) | Rules: "alert first, publish second" and "publish first, alert second", each at both levels |
| two critical alert inserts at once (READ COMMITTED both pass; REPEATABLE READ one 40001) | Rules: "two alerts at once" at both levels |
| two CMS saves of the same next version: one 409 | Cms: "lets exactly one of two saves of the same next version through" |
| `SetStaffRoles` removing ADM from the last two admins at once: one admin stays | Access: "SetStaffRoles taking ADM from the last two admins at once leaves one admin" |
| "X: add OPS, remove ADM" against "Y: add FIN, remove ADM": one 409 `last_admin`, no deadlock | Access: "X add OPS, remove ADM" against "Y add FIN, remove ADM" |
| `ChangeStaffPhone` on an admin against a revoke of the other admin | Access: "ChangeStaffPhone on an admin against a revoke of the other admin leaves one enrolled admin" |
| two saves of one role, one area and one staff profile inside one second: the second 409 `stale_write` | Access: role and staff profile; Content: "two coverage saves, or two renames, of one area" |
| a settings reader in a REPEATABLE READ transaction begun before a writer's commit never caches the old value | Settings: "never stores the value a reader in a transaction saw under the token of a write committed meanwhile (decision 5b)" |
| an area coverage update against a partner write naming that upazila (waits or 40001, then the retry succeeds) | Content: "lets a coverage save wait for, or retry after, a partner write naming that upazila; both commit" |
| beyond the list | Cms: a publish naming a picture against the delete of that picture (never both), two order saves from the bn and the en row |

Proves: every race of the plan's list passes with real commits on two connections, at both isolation levels (50 cases). Since step 7 the three ordered races and the partner race start their second side on a signal, not after a fixed head start ("Gate failure and the race-test order fix" below).

### 5. Visibility walk and step-up on the editor route

Command: `<run dorodi_test_wp09_content>` `php artisan test --compact tests/Feature/Core/Settings/SettingsVisibilityTest.php tests/Feature/Core/Settings/SettingsStepUpEnforcementTest.php` (`out/S7P-visibility.txt`)

```
  Tests:    52 passed (1223 assertions)
  Duration: 46.42s
```

By name (from the named run of block 8, `out/S7P-content-names.txt`, same database):

```
   PASS  Tests\Feature\Core\Settings\SettingsVisibilityTest
  ✓ it holds the hand-written lists to the counts of decision 7 and to the catalogue file  0.73s
  ✓ it answers every definition for every sample login exactly as the hand-written table says with ('PAT')  0.90s
  ✓ it answers every definition for every sample login exactly as the hand-written table says with ('FAD')  0.94s
  ✓ it answers every definition for every sample login exactly as the hand-written table says with ('CG')  0.89s
  ✓ it answers every definition for every sample login exactly as the hand-written table says with ('DOC')  0.90s
  ✓ it answers every definition for every sample login exactly as the hand-written table says with ('DUT')  0.94s
  ✓ it answers every definition for every sample login exactly as the hand-written table says with ('SUP')  0.90s
  ✓ it answers every definition for every sample login exactly as the hand-written table says with ('HW')  1.02s
  ✓ it answers every definition for every sample login exactly as the hand-written table says with ('PU')  0.97s
  ✓ it answers every definition for every sample login exactly as the hand-written table says with ('OPS')  0.87s
  ✓ it answers every definition for every sample login exactly as the hand-written table says with ('FIN')  0.91s
  ✓ it answers every definition for every sample login exactly as the hand-written table says with ('CE')  0.89s
  ✓ it answers every definition for every sample login exactly as the hand-written table says with ('ML')  0.94s
  ✓ it answers every definition for every sample login exactly as the hand-written table says with ('ADM')  0.92s
  ✓ it answers every definition for every sample login exactly as the hand-written table says with ('APR')  0.93s
  ✓ it lists on AD-32 exactly what the table lets each settings reader see, with the right flags with ('ADM')  1.40s
  ✓ it lists on AD-32 exactly what the table lets each settings reader see, with the right flags with ('ML')  1.17s
  ✓ it lists on AD-32 exactly what the table lets each settings reader see, with the right flags with ('CE')  1.18s
  ✓ it lists on AD-32 exactly what the table lets each settings reader see, with the right flags with ('FIN')  1.19s
  ✓ it lists on AD-32 exactly what the table lets each settings reader see, with the right flags with ('APR')  1.36s
  ✓ it answers 403 on AD-32 to OPS, HW and PU, who hold no settings key with ('OPS')  0.99s
  ✓ it answers 403 on AD-32 to OPS, HW and PU, who hold no settings key with ('HW')  1.10s
  ✓ it answers 403 on AD-32 to OPS, HW and PU, who hold no settings key with ('PU')  1.07s
  ✓ it never lets a patient-side or doctor login reach /admin/settings with ('PAT')  0.92s
  ✓ it never lets a patient-side or doctor login reach /admin/settings with ('FAD')  0.89s
  ✓ it never lets a patient-side or doctor login reach /admin/settings with ('CG')  0.92s
  ✓ it never lets a patient-side or doctor login reach /admin/settings with ('DOC')  0.91s
  ✓ it never lets a patient-side or doctor login reach /admin/settings with ('DUT')  0.87s
  ✓ it never lets a patient-side or doctor login reach /admin/settings with ('SUP')  0.88s
  ✓ it answers 404 for a key the login may not see at all, and 403 where it is listed without that right  1.77s

   PASS  Tests\Feature\Core\Settings\SettingsStepUpEnforcementTest
  ✓ it refuses each of the 76 needs_step_up settings without a fresh step-up and accepts it with one  2.12s
  ✓ it asks a fresh step-up, class role, for each of the 13 sign-in limits (plan-WP-09 decision 52 a) with ('otp.valid_minutes')  0.32s
  ✓ it asks a fresh step-up, class role, for each of the 13 sign-in limits (plan-WP-09 decision 52 a) with ('otp.max_attempts')  0.32s
  ✓ it asks a fresh step-up, class role, for each of the 13 sign-in limits (plan-WP-09 decision 52 a) with ('pin.max_attempts')  0.32s
  ✓ it asks a fresh step-up, class role, for each of the 13 sign-in limits (plan-WP-09 decision 52 a) with ('pin.lock_minutes')  0.33s
  ✓ it asks a fresh step-up, class role, for each of the 13 sign-in limits (plan-WP-09 decision 52 a) with ('pin.daily_lock_attempts')  0.31s
  ✓ it asks a fresh step-up, class role, for each of the 13 sign-in limits (plan-WP-09 decision 52 a) with ('pin.resets_per_7_days')  0.34s
  ✓ it asks a fresh step-up, class role, for each of the 13 sign-in limits (plan-WP-09 decision 52 a) with ('rate_limits.otp_send')  0.32s
  ✓ it asks a fresh step-up, class role, for each of the 13 sign-in limits (plan-WP-09 decision 52 a) with ('rate_limits.otp_verify')  0.32s
  ✓ it asks a fresh step-up, class role, for each of the 13 sign-in limits (plan-WP-09 decision 52 a) with ('rate_limits.pin_verify')  0.32s
  ✓ it asks a fresh step-up, class role, for each of the 13 sign-in limits (plan-WP-09 decision 52 a) with ('rate_limits.second_step')  0.32s
  ✓ it asks a fresh step-up, class role, for each of the 13 sign-in limits (plan-WP-09 decision 52 a) with ('rate_limits.two_factor')  0.33s
  ✓ it asks a fresh step-up, class role, for each of the 13 sign-in limits (plan-WP-09 decision 52 a) with ('sessions.mobile_max_days')  0.36s
  ✓ it asks a fresh step-up, class role, for each of the 13 sign-in limits (plan-WP-09 decision 52 a) with ('sessions.mobile_idle_days')  0.33s
  ✓ it accepts each of the 139 other settings without any step-up  1.58s
  ✓ it refuses each of the 215 settings for a user lacking its edit permission, even with a fresh step-up  0.76s
  ✓ it checks the permission before the step-up: a user who may not edit is never asked to confirm it is them  0.32s
  ✓ it refuses a user whose permission is only another settings key (no catalogue key is a wildcard)  0.31s
  ✓ it lets the console write as the system actor without a user, a permission or a step-up (seeders, sample:seed, jobs)  0.35s
  ✓ it leaves the service itself unchanged by asSystem(): the next plain set() is checked again  0.32s
  ✓ it refuses asSystem() during an HTTP request, whatever the route calls (R23, through a real request)  0.31s
  ✓ it still refuses a write with nobody signed in and no asSystem()  0.30s
```

Proves: every definition of the catalogue (215) is walked for each of the 14 sample logins against the hand-written table of decision 7, and the counts per login are asserted in the test; the 76 step-up settings (the 13 sign-in limits among them, class `role`) are refused without a fresh step-up and accepted with one, the 139 others need none, and all 215 are refused to a user without the edit permission. The counts per login, read from the seeded database, are in block 13.

### 6. Roles and staff

Command: `<run dorodi_test_wp09_access>` `php artisan test --compact tests/Feature/Foundation` (`out/S7P-foundation.txt`)

```
  sign-in matrix: 160 cells in 17.2 s

  Tests:    943 passed (8610 assertions)
  Duration: 796.04s
```

Command: `python scripts/spec-permissions.py --check` (worktree root, no database)

```
16 modules, 172 spec rows: apps\server\tests\Schema\spec03-permissions.json matches spec/03
exit=0
```

Proves: the Foundation suite passes (943 tests; WP-09's files among them, group B and FIX-1: `RolePermissionsTest`, `RoleCeilingTest`, `ProtectedPermissionsTest`, `DuplicateRoleTest`, `InviteStaffTest`, `SetStaffRolesTest`, `StaffProfileTest`, `StaffBmdcTest`, `ChangeStaffPhoneTest`, `StaffDisplayNamesTest`, `AdminStaffRoutesTest`, `ActiveAdminsEnrolledTest`, `PermissionCatalogueTest`, `StaffApprovalTest`); the line `sign-in matrix: 160 cells in 17.2 s` is printed by `SignInFlowMatrixTest`. `spec-permissions.py --check` proves the yardstick of the 172 spec rows (with their letters) still equals spec/03; that ADM's grants in the database equal the matrix letters is held by `PermissionCatalogueTest` ("grants exactly the A, O, S and R letters to the system roles", "puts back a missing ADM grant on every run ...", in block 13) and read from the seeded database in block 13 (83 keys, 0 differences either way).

Group B's files by name (the bullet's items: ceiling, protected keys, ADM refused, invite without ADM, enrolled-admin count, BMDC, phone change, 404 for a patient id under `/admin/staff`, and the stale-form cases of 18 Dec 2026): `<run dorodi_test_wp09_access>` `env COLUMNS=320 php artisan test tests/Feature/Foundation/RolePermissionsTest.php tests/Feature/Foundation/RoleCeilingTest.php tests/Feature/Foundation/ProtectedPermissionsTest.php tests/Feature/Foundation/DuplicateRoleTest.php tests/Feature/Foundation/InviteStaffTest.php tests/Feature/Foundation/SetStaffRolesTest.php tests/Feature/Foundation/StaffProfileTest.php tests/Feature/Foundation/StaffBmdcTest.php tests/Feature/Foundation/ChangeStaffPhoneTest.php tests/Feature/Foundation/StaffDisplayNamesTest.php tests/Feature/Foundation/AdminStaffRoutesTest.php tests/Feature/Foundation/ActiveAdminsEnrolledTest.php` (`out/S7P-foundation-names.txt`, run after the serial suite had finished on that database):

```
   PASS  Tests\Feature\Foundation\RolePermissionsTest
  ✓ it adds and removes keys, moves the version and writes one audit row with the keys in clear  6.42s
  ✓ it writes the two keys of an alias pair together, both ways  0.77s
  ✓ it never edits the admin role (fixed by the matrix) and writes nothing  0.75s
  ✓ it refuses a key that is not in the catalogue and writes nothing  0.78s
  ✓ it treats adding a held key or removing a missing one as no change: no error, no version move, no audit row  0.78s
  ✓ it stale case 1: after another admin added a key, a save from the page opened before it is refused and writes nothing  0.77s
  ✓ it stale case 2: after the catalogue seeder added a grant for a new key, the page opened before it is stale  1.23s
  ✓ it stale case 3: a seeder run that changes no grant leaves the version, so an open form still saves  1.00s
  ✓ it flushes the permission cache after the save, so a holder of the role gets the new key at once  0.80s
  ✓ it tells every active admin after every permission-set change  0.82s
  ✓ it asks the Action for a fresh step-up and a reason, and writes nothing without them  0.80s
  ✓ it saves through PUT /admin/roles/{role}/permissions, and refuses an old page, a missing step-up and a non-admin  1.42s
  ✓ it shows AD-07: every role with a login, newest list shape, and the duplicate URL  0.92s
  ✓ it shows a role: ADM read-only, health keys outside the ceiling marked, sign-in keys protected  1.33s

   PASS  Tests\Feature\Foundation\RoleCeilingTest
  ✓ it refuses a health key whose matrix cell does not grant the role, and writes nothing with ('OPS')  0.74s
  ✓ it refuses a health key whose matrix cell does not grant the role, and writes nothing with ('FIN')  0.74s
  ✓ it refuses a health key whose matrix cell does not grant the role, and writes nothing with ('CE')  0.75s
  ✓ it refuses a health key whose matrix cell does not grant the role, and writes nothing with ('HW')  0.82s
  ✓ it refuses a health key whose matrix cell does not grant the role, and writes nothing with ('APR')  0.78s
  ✓ it adds a health key back inside the ceiling (OPS R on dependants)  0.80s
  ✓ it reads the ceiling of a custom role from the system role it goes back to  0.86s
  ✓ it adds a key that touches no health data to any role, also where the cell is N  0.76s
  ✓ it named case (plan-WP-11 9.2): the two doctor approval keys on a copy of FIN, and removed from and ticked again on a copy of OPS  0.89s
  ✓ it always lets a health key be removed  0.82s
  ✓ it answers the ceiling per role and key in RoleCeiling (the page marks the same keys)  0.75s

   PASS  Tests\Feature\Foundation\ProtectedPermissionsTest
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "PAT loses its sign-in"  0.76s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "DOC loses its app sign-in"  0.81s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "ML loses the console"  0.75s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "OPS loses the admin panel"  0.75s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "PAT gets the admin panel"  0.87s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "OPS gets the console"  0.74s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "FIN gets the patient site"  0.75s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "CE gets the role editor"  0.78s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "APR gets the role editor"  0.80s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "a copy of OPS loses the admin panel"  0.77s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "a copy of OPS gets the console"  0.84s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "a copy of FIN gets the role editor"  0.79s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "OPS loses its own menus"  0.76s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "PAT loses its own menus"  0.73s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "a copy of CE loses its own menus"  0.80s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "PAT loses consent"  0.73s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "FAD loses consent"  0.76s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "CG loses consent"  0.85s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "PAT loses data rights"  0.79s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "FAD loses data rights"  0.75s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "CG loses data rights"  0.84s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "PAT loses AI listening withdraw"  0.79s
  ✓ it refuses every protected change and writes nothing, also beside a legitimate change with dataset "FAD loses AI listening withdraw"  0.79s
  ✓ it lets the same keys change where no rule protects them with dataset "OPS gives up consent (staff, not a statutory patient right)"  0.81s
  ✓ it lets the same keys change where no rule protects them with dataset "ML gives up data rights"  0.85s
  ✓ it lets the same keys change where no rule protects them with dataset "CG gets AI listening withdraw (adding is not protected)"  0.79s

   PASS  Tests\Feature\Foundation\DuplicateRoleTest
  ✓ it copies a staff role: grants, health flag, names, the system role it goes back to, one audit row  0.80s
  ✓ it copies a custom role and keeps the system role the source goes back to  0.81s
  ✓ it never copies ADM, a patient-side role or a doctor role with ('ADM')  0.75s
  ✓ it never copies ADM, a patient-side role or a doctor role with ('PAT')  0.75s
  ✓ it never copies ADM, a patient-side role or a doctor role with ('FAD')  0.79s
  ✓ it never copies ADM, a patient-side role or a doctor role with ('CG')  0.81s
  ✓ it never copies ADM, a patient-side role or a doctor role with ('DOC')  0.74s
  ✓ it never copies ADM, a patient-side role or a doctor role with ('DUT')  0.77s
  ✓ it never copies ADM, a patient-side role or a doctor role with ('SUP')  0.77s
  ✓ it never copies ADM, a patient-side role or a doctor role with ('PU')  0.77s
  ✓ it refuses a code of the wrong shape, a code in use and a system code with ('lower')  0.78s
  ✓ it refuses a code of the wrong shape, a code in use and a system code with ('A')  0.81s
  ✓ it refuses a code of the wrong shape, a code in use and a system code with ('TOOLONGCODE')  0.78s
  ✓ it refuses a code of the wrong shape, a code in use and a system code with ('1ABC')  0.76s
  ✓ it refuses a code of the wrong shape, a code in use and a system code with ('AB-C')  0.79s
  ✓ it refuses a code of the wrong shape, a code in use and a system code with ('FINA')  0.79s
  ✓ it refuses a code of the wrong shape, a code in use and a system code with ('OPS')  0.84s
  ✓ it refuses a code of the wrong shape, a code in use and a system code with ('ADM')  0.82s
  ✓ it asks for a fresh step-up and a reason  0.79s
  ✓ it deletes a custom role that was never granted, with its grants and an audit row  0.83s
  ✓ it never deletes a system role, a role ever granted (also after the revoke) or a role a setting is scoped to  1.06s
  ✓ it duplicates and deletes through the routes, with the step-up the route asks for  1.12s

   PASS  Tests\Feature\Foundation\InviteStaffTest
  ✓ it makes the staff account, its profile, an open enrolment window and the role grants in one save  0.91s
  ✓ it sends the invite text after the save (brand name, sign-in address, no code) and tells every admin  0.82s
  ✓ it never gives ADM, or a role that holds foundation.roles.manage, at invite  0.81s
  ✓ it takes staff-kind roles only with ('PAT')  0.75s
  ✓ it takes staff-kind roles only with ('FAD')  0.80s
  ✓ it takes staff-kind roles only with ('CG')  0.73s
  ✓ it takes staff-kind roles only with ('DOC')  0.85s
  ✓ it takes staff-kind roles only with ('PU')  0.80s
  ✓ it refuses a number that already holds a staff account (409 phone_in_use), not one of a patient  0.80s
  ✓ it refuses a number that is not a Bangladesh mobile number  0.74s
  ✓ it asks for a fresh step-up and a reason  0.76s
  ✓ it invites through POST /admin/staff, refuses a number typed differently twice, and is ADM only  1.16s
  ✓ it opens a new 24 hour window for an invite that was never enrolled, and sends the text again  0.83s
  ✓ it does not reopen an account whose second step is enrolled  0.76s

   PASS  Tests\Feature\Foundation\SetStaffRolesTest
  ✓ it grants the new roles and revokes the dropped ones, with an audit row naming both and the reason  0.85s
  ✓ it refuses a save from a page whose roles changed meanwhile, and changes nothing  0.80s
  ✓ it never changes the own roles of the admin  0.83s
  ✓ it leaves the patient-side roles to WP-08 and refuses other non-staff roles with ('PAT', 'role_managed_by_accounts')  0.80s
  ✓ it leaves the patient-side roles to WP-08 and refuses other non-staff roles with ('FAD', 'role_managed_by_accounts')  0.81s
  ✓ it leaves the patient-side roles to WP-08 and refuses other non-staff roles with ('CG', 'role_managed_by_accounts')  0.76s
  ✓ it leaves the patient-side roles to WP-08 and refuses other non-staff roles with ('DOC', 'role_not_staff')  0.80s
  ✓ it leaves the patient-side roles to WP-08 and refuses other non-staff roles with ('PU', 'role_not_staff')  0.78s
  ✓ it leaves the patient-side roles to WP-08 and refuses other non-staff roles with ('NOSUCH', 'unknown_role')  0.76s
  ✓ it gives ADM only to a user whose second step is enrolled, and then tells every admin  0.88s
  ✓ it gives a role holding foundation.roles.manage only to an enrolled user  0.83s
  ✓ it never takes ADM from the last admin who can sign in (409 last_admin)  0.81s
  ✓ it asks for a fresh step-up and a reason  0.83s
  ✓ it saves through PUT /admin/staff/{user}/roles and answers an old page with stale_write  1.03s

   PASS  Tests\Feature\Foundation\StaffProfileTest
  ✓ it saves the name and title, trimmed, with the editor and an audit row with old and new name  0.76s
  ✓ it refuses a name save from a page opened before a BMDC save (whole-row version)  0.83s
  ✓ it refuses a second save from the same page inside one second (no sleep needed)  0.81s
  ✓ it gives the first profile to a staff account that has none, from a page that had no version  0.78s
  ✓ it keeps the profile to staff and partner accounts (the database refuses a patient or a doctor) with ('patient')  0.77s
  ✓ it keeps the profile to staff and partner accounts (the database refuses a patient or a doctor) with ('doctor')  0.77s
  ✓ it names the length rule (2 to 80 after trim) as a form error, through PATCH /admin/staff/{user}  1.03s

   PASS  Tests\Feature\Foundation\StaffBmdcTest
  ✓ it sets a real number outside sample mode, in upper case, with an audit row and a notice to every admin  0.93s
  ✓ it clears the number when it is sent empty  0.88s
  ✓ it never changes the own number of the admin (403 cannot_change_own_bmdc)  0.74s
  ✓ it refuses a real-looking number while sample mode is on, and for a sample user always  0.86s
  ✓ it refuses a number of the wrong shape with ('AB')  0.74s
  ✓ it refuses a number of the wrong shape with ('A_123')  0.78s
  ✓ it refuses a number of the wrong shape with ('SAMPLE ML 1')  0.78s
  ✓ it refuses a number of the wrong shape with ('AAAAAAAAAAAAAAAAAAAAA')  0.72s
  ✓ it refuses a number save from a page opened before a name save (whole-row version)  0.80s
  ✓ it asks for a fresh step-up and a reason  0.76s
  ✓ it reads the number for WP-11 as letters and digits in upper case, or null  0.83s
  ✓ it names a medical lead only with an active ML grant and a number that is not a sample number  0.84s
  ✓ it sets the number through PUT /admin/staff/{user}/bmdc, never on the own profile  1.02s

   PASS  Tests\Feature\Foundation\ChangeStaffPhoneTest
  ✓ it writes the new number, signs out every device, spends every open ticket and opens a new enrolment window  0.97s
  ✓ it writes the audit row with both numbers masked to their last three digits  0.87s
  ✓ it texts the old number and the new one after the save, and tells every admin  0.91s
  ✓ it never changes the own number of the admin (403 cannot_change_own_phone)  0.76s
  ✓ it refuses a number that holds a staff account already (409), not one of a patient, and a wrong number  0.87s
  ✓ it changes the number of an admin only with a second admin approving  0.97s
  ✓ it never leaves the company without an enrolled admin (409 last_admin)  0.88s
  ✓ it asks for a fresh step-up and a reason  0.83s
  ✓ it changes the number through POST /admin/staff/{user}/phone, typed twice  1.17s

   PASS  Tests\Feature\Foundation\StaffDisplayNamesTest
  ✓ it names a staff and a partner user from their profiles, on a page and in a trail  0.76s
  ✓ it keeps the fallback for a staff user with no profile: the masked phone on a page, the short id in a trail  0.73s
  ✓ it answers one kind each, and only for users of that kind  0.87s
  ✓ it reads the names of a whole page in one query  0.85s
  ✓ it is registered once per kind with the base tag, and a resolver of another kind tagged later still answers  0.74s
  ✓ it shows the staff name as the signed-in name on an admin page  0.84s

   PASS  Tests\Feature\Foundation\AdminStaffRoutesTest
  ✓ it answers 404 for a patient id and a doctor id on every /admin/staff/{user} route with ('GET', '')  0.71s
  ✓ it answers 404 for a patient id and a doctor id on every /admin/staff/{user} route with ('PATCH', '')  0.77s
  ✓ it answers 404 for a patient id and a doctor id on every /admin/staff/{user} route with ('PUT', '/bmdc')  0.77s
  ✓ it answers 404 for a patient id and a doctor id on every /admin/staff/{user} route with ('POST', '/phone')  0.92s
  ✓ it answers 404 for a patient id and a doctor id on every /admin/staff/{user} route with ('PUT', '/roles')  0.81s
  ✓ it answers 404 for a patient id and a doctor id on every /admin/staff/{user} route with ('POST', '/lock')  0.82s
  ✓ it answers 404 for a patient id and a doctor id on every /admin/staff/{user} route with ('POST', '/unlock')  0.76s
  ✓ it answers 404 for a patient id and a doctor id on every /admin/staff/{user} route with ('POST', '/reset-second-step')  0.75s
  ✓ it answers 404 for a patient id and a doctor id on every /admin/staff/{user} route with ('POST', '/reopen-invite')  0.76s
  ✓ it lists staff and partner accounts only, with names, masked phones, roles and the enrolment state  1.01s
  ✓ it filters the list by role, by status and by a word of the name  1.01s
  ✓ it shows the list to OPS without the invite and without the detail page, which stays ADM only  1.18s
  ✓ it refuses the list to a login without foundation.users.lock  0.83s
  ✓ it shows a staff member: profile with its version, roles with their set version, second step, the action URLs  0.81s
  ✓ it closes the own-account actions on the own page, and marks an admin target as waiting for a second admin  1.02s
  ✓ it locks and unlocks through the routes (WP-07 Actions), with a reason  1.12s
  ✓ it lets OPS lock no staff account (the WP-07 rule answers 404)  0.98s
  ✓ it resets a second step through the route; for an admin target it only asks a second admin (FIX-1)  1.12s
  ✓ it reopens an invite through the route and asks for the step-up there  1.01s
  ✓ it reads the list in a fixed number of queries, whatever the page size (no N+1)  1.15s

   PASS  Tests\Feature\Foundation\ActiveAdminsEnrolledTest
  ✓ it counts another admin whose second step is enrolled, by PIN or by authenticator  0.34s
  ✓ it does not count an admin with no second step row  0.31s
  ✓ it does not count an admin whose second step is switched off  0.30s
  ✓ it does not count an admin inside an open enrolment window (never enrolled, or just reset)  0.34s
  ✓ it does not count an admin on method pin with no PIN on file  0.30s
  ✓ it refuses to take ADM from the last admin who can sign in, while another holder has not enrolled  0.32s
  ✓ it still locks every ADM holder, enrolled or not  0.30s

  Tests:    163 passed (683 assertions)
  Duration: 139.39s
```

### 7. Rule data

Command: `<run dorodi_test_wp09_rules>` `php artisan test --compact tests/Feature/Core/RuleSets tests/Feature/Prescriptions tests/Feature/Support tests/Feature/Vault` (`out/S7P-rules.txt`)

```
  Tests:    261 passed (1216 assertions)
  Duration: 238.32s
```

Proves: the rule-set suites (WP-02 guards, WP-09 group C: authorisation, publish rules with step-up and the named-lead rule, diff, import, the five kinds) and the modules that read rule data (Prescriptions, Support, Vault) pass on the stricter guards.

### 8. Brand, areas, CMS, public reads, and the menu test

Command: `<run dorodi_test_wp09_content>` `php artisan test --compact tests/Feature/Admin` (`out/S7P-admin.txt`)

```
  Tests:    465 passed (3360 assertions)
  Duration: 615.20s
```

The menu test with the any-of rule and the "nothing after the list" rule, and the files of the 18 Dec 2026 items, by name: the same database, `env COLUMNS=320 php artisan test tests/Feature/Admin/AdminNavTest.php tests/Feature/Admin/BrandLogoTest.php tests/Feature/Admin/CmsImageTest.php tests/Feature/Admin/PublicFileTest.php tests/Feature/Admin/CmsEntryOrderTest.php tests/Feature/Core/Settings/SettingsVisibilityTest.php tests/Feature/Core/Settings/SettingsStepUpEnforcementTest.php tests/Feature/Schema/RowVersionTest.php tests/Feature/Schema/Wp09SchemaTest.php` (`out/S7P-content-names.txt`, 219 passed in all; the Admin files here, the others in blocks 5, 9 and 10):

```
   PASS  Tests\Feature\Admin\AdminNavTest
  ✓ it is plain data: strings, numbers, icon names, lists and objects  5.25s
  ✓ it refuses a registry that is code with dataset "a call"  0.23s
  ✓ it refuses a registry that is code with dataset "a member"  0.22s
  ✓ it refuses a registry that is code with dataset "a spread"  0.25s
  ✓ it refuses a registry that is code with dataset "a template string"  0.24s
  ✓ it refuses a registry that is code with dataset "a double-quoted string"  0.24s
  ✓ it refuses a registry that is code with dataset "a condition"  0.23s
  ✓ it refuses a registry that is code with dataset "a shorthand field"  0.24s
  ✓ it refuses a registry that is code with dataset "a field twice"  0.24s
  ✓ it refuses a registry that is code with dataset "an escape in a string"  0.23s
  ✓ it refuses a registry that is code with dataset "something after the tree"  0.23s
  ✓ it gives every node a key of its own, a word in both languages, and at most three levels (CR-15)  0.24s
  ✓ it has the same words in both languages, and no em dash  0.23s
  ✓ it keeps the old nav.admin words out of the nav namespace: they moved  0.24s
  ✓ it is a page with a route and keys, or a group with children: never both, never neither  0.23s
  ✓ it points every item at a page of the admin panel that exists, and asks exactly what that page asks  0.36s
  ✓ it reads both route guards and says which form it read  0.22s
  ✓ it lets an item ask what its route asks: one key with can:, an any-of list with can_any: of the same set with dataset "one key, can: with that key"  0.23s
  ✓ it lets an item ask what its route asks: one key with can:, an any-of list with can_any: of the same set with dataset "two keys, can_any: with the same two"  0.24s
  ✓ it lets an item ask what its route asks: one key with can:, an any-of list with can_any: of the same set with dataset "three keys, can_any: with the same three in another order"  0.22s
  ✓ it refuses an item that asks other than its route asks (decision 46: the two failing shapes and their neighbours) with dataset "an item with two keys on a route with a plain can:"  0.22s
  ✓ it refuses an item that asks other than its route asks (decision 46: the two failing shapes and their neighbours) with dataset "an item with two keys on a route that asks for both with can:"  0.26s
  ✓ it refuses an item that asks other than its route asks (decision 46: the two failing shapes and their neighbours) with dataset "an item with one key on a route with can_any:"  0.24s
  ✓ it refuses an item that asks other than its route asks (decision 46: the two failing shapes and their neighbours) with dataset "an item with one key on a route with can_any: of that key alone"  0.21s
  ✓ it refuses an item that asks other than its route asks (decision 46: the two failing shapes and their neighbours) with dataset "an any-of item on a can_any: route with one key more"  0.22s
  ✓ it refuses an item that asks other than its route asks (decision 46: the two failing shapes and their neighbours) with dataset "an any-of item on a can_any: route with one key less"  0.22s
  ✓ it refuses an item that asks other than its route asks (decision 46: the two failing shapes and their neighbours) with dataset "an any-of item that names one key twice"  0.24s
  ✓ it refuses an item that asks other than its route asks (decision 46: the two failing shapes and their neighbours) with dataset "a single-key item on a route with can: of another key"  0.23s
  ✓ it refuses an item that asks other than its route asks (decision 46: the two failing shapes and their neighbours) with dataset "a route with both forms"  0.23s
  ✓ it refuses an item that asks other than its route asks (decision 46: the two failing shapes and their neighbours) with dataset "a route with no guard this test can read"  0.21s
  ✓ it has nothing after the list and no second use of the name adminNav (finding E-1)  0.25s
  ✓ it refuses code after the list or a second use of the name adminNav (finding E-1) with dataset "an item pushed after the list"  0.25s
  ✓ it refuses code after the list or a second use of the name adminNav (finding E-1) with dataset "an item pushed by index after the list"  0.24s
  ✓ it refuses code after the list or a second use of the name adminNav (finding E-1) with dataset "a statement after the list that does not name it"  0.21s
  ✓ it refuses code after the list or a second use of the name adminNav (finding E-1) with dataset "a block comment after the list"  0.22s
  ✓ it refuses code after the list or a second use of the name adminNav (finding E-1) with dataset "the name used before the list"  0.23s
  ✓ it refuses code after the list or a second use of the name adminNav (finding E-1) with dataset "a default export of the list"  0.24s
  ✓ it allows white space and line comments after the list  0.25s
  ✓ it lists exactly the pages of the work packages built so far, in menu order  0.23s
  ✓ it has the first-level groups of CR-15, each ready for items  0.22s
  ✓ it has the words of the two ported items in both languages, loaded like every other namespace  0.69s
  ✓ it has the words of the WP-09 items in both languages, with the glossary words (plan-WP-09 glossary)  0.54s

   PASS  Tests\Feature\Admin\BrandLogoTest
  ✓ it stores the re-encoded PNG under brand/{id} in public-media and answers its id and a preview link  1.84s
  ✓ it refuses what is not a PNG logo of 128 to 2048 px, with the words of the reason, and stores nothing with dataset "an SVG"  0.84s
  ✓ it refuses what is not a PNG logo of 128 to 2048 px, with the words of the reason, and stores nothing with dataset "a JPEG"  0.92s
  ✓ it refuses what is not a PNG logo of 128 to 2048 px, with the words of the reason, and stores nothing with dataset "a side below 128"  0.92s
  ✓ it refuses what is not a PNG logo of 128 to 2048 px, with the words of the reason, and stores nothing with dataset "a side above 2048"  0.94s
  ✓ it refuses what is not a PNG logo of 128 to 2048 px, with the words of the reason, and stores nothing with dataset "a header that declares 30000 x 30000"  0.97s
  ✓ it refuses what is not a PNG logo of 128 to 2048 px, with the words of the reason, and stores nothing with dataset "pixel data that goes on after the picture"  0.99s
  ✓ it refuses what is not a PNG logo of 128 to 2048 px, with the words of the reason, and stores nothing with dataset "data after the end of the stream"  0.82s
  ✓ it refuses what is not a PNG logo of 128 to 2048 px, with the words of the reason, and stores nothing with dataset "above 1 MB"  0.98s
  ✓ it refuses an upload without a file  0.91s
  ✓ it asks for a fresh step-up and lets only ADM upload  0.99s
  ✓ it counts uploads against the limiter upload: the request after the last allowed one is a 429 and writes no file  1.26s

   PASS  Tests\Feature\Admin\CmsImageTest
  ✓ it stores a phone photo upright, without its EXIF and location, as a JPEG under cms/images/{id}  1.04s
  ✓ it keeps a PNG a PNG with its alpha, and makes a long side above 4096 into 4096  1.48s
  ✓ it accepts a true-colour PNG with a key colour above 4096 px and stores it at 4096 on its long side (verifier B-3)  1.59s
  ✓ it refuses what is not a picture it can keep, with the words of the reason, and stores nothing with dataset "an SVG"  0.93s
  ✓ it refuses what is not a picture it can keep, with the words of the reason, and stores nothing with dataset "a GIF"  0.93s
  ✓ it refuses what is not a picture it can keep, with the words of the reason, and stores nothing with dataset "a header that declares 30000 x 30000"  0.99s
  ✓ it refuses what is not a picture it can keep, with the words of the reason, and stores nothing with dataset "pixel data that goes on after the picture"  0.92s
  ✓ it refuses what is not a picture it can keep, with the words of the reason, and stores nothing with dataset "data after the end of the stream"  0.91s
  ✓ it refuses a file above uploads.max_original_mb  0.97s
  ✓ it refuses an upload without a file  0.92s
  ✓ it lets CE and ADM upload with no step-up, and nobody else  1.14s
  ✓ it counts uploads against the limiter upload: the request after the last allowed one is a 429 and writes no file  1.07s
  ✓ it refuses an image block that names a WP-10 copy or another cms key, at save with ('copy')  0.99s
  ✓ it refuses an image block that names a WP-10 copy or another cms key, at save with ('other key')  1.05s
  ✓ it refuses to publish a version whose image is not a live original, as image_deleted with ('copy')  1.04s
  ✓ it refuses to publish a version whose image is not a live original, as image_deleted with ('other key')  1.04s
  ✓ it refuses to publish a version whose image is not a live original, as image_deleted with ('deleted')  1.04s
  ✓ it takes a picture back with every copy: rows marked deleted, /media 404, LiveCmsImage null, an audit row with the reason  1.23s
  ✓ it refuses to take back a picture a published or a scheduled version names, with 409 image_in_use with ('published')  0.94s
  ✓ it refuses to take back a picture a published or a scheduled version names, with 409 image_in_use with ('scheduled')  0.99s
  ✓ it answers 404 for a delete of a copy, a logo, an unknown id, and needs a reason  1.10s

   PASS  Tests\Feature\Admin\PublicFileTest
  ✓ it serves a logo a brand save named for a year, immutable, with the safe headers and no cookie  0.40s
  ✓ it keeps serving a logo that a brand save named before another logo replaced it  0.42s
  ✓ it answers 404 for a logo no brand save named, a deleted one, a CMS picture, an unknown id or a text with dataset "uploaded, never saved as the brand"  0.58s
  ✓ it answers 404 for a logo no brand save named, a deleted one, a CMS picture, an unknown id or a text with dataset "named, then deleted"  0.64s
  ✓ it answers 404 for a logo no brand save named, a deleted one, a CMS picture, an unknown id or a text with dataset "a CMS original"  0.61s
  ✓ it answers 404 for a logo no brand save named, a deleted one, a CMS picture, an unknown id or a text with dataset "unknown"  0.54s
  ✓ it answers 404 for a logo no brand save named, a deleted one, a CMS picture, an unknown id or a text with dataset "a text"  0.53s
  ✓ it serves a live CMS original for a day, never immutable, with no cookie  0.36s
  ✓ it serves CMS originals only on /media: copies, other cms keys, logos, deleted rows and unknown ids are 404 with dataset "a live public-media row under cms/other/x"  0.65s
  ✓ it serves CMS originals only on /media: copies, other cms keys, logos, deleted rows and unknown ids are 404 with dataset "a WP-10 copy under cms-variants/{id}/w480"  0.78s
  ✓ it serves CMS originals only on /media: copies, other cms keys, logos, deleted rows and unknown ids are 404 with dataset "a saved logo"  0.61s
  ✓ it serves CMS originals only on /media: copies, other cms keys, logos, deleted rows and unknown ids are 404 with dataset "a deleted original"  0.60s
  ✓ it serves CMS originals only on /media: copies, other cms keys, logos, deleted rows and unknown ids are 404 with dataset "an original in another bucket"  0.58s
  ✓ it serves CMS originals only on /media: copies, other cms keys, logos, deleted rows and unknown ids are 404 with dataset "unknown"  0.55s
  ✓ it serves CMS originals only on /media: copies, other cms keys, logos, deleted rows and unknown ids are 404 with dataset "a text"  0.59s
  ✓ it registers both picture routes outside the web group on the limiter media with ('/brand/logo/0193b6f2-7c1a-700…000001')  0.27s
  ✓ it registers both picture routes outside the web group on the limiter media with ('/media/0193b6f2-7c1a-7000-800…000001')  0.29s
  ✓ it allows 1,200 picture requests a minute per IP by default, refuses request 1,201, and leaves the public reads answering  124.65s
  ✓ it counts the limiter media per IP: another address still gets its pictures  0.96s

   PASS  Tests\Feature\Admin\CmsEntryOrderTest
  ✓ it writes the number on both language rows with one audit row, for CE and ADM with dataset "CE"  1.12s
  ✓ it writes the number on both language rows with one audit row, for CE and ADM with dataset "ADM"  0.98s
  ✓ it refuses every other login with 403 with dataset "OPS"  0.75s
  ✓ it refuses every other login with 403 with dataset "ML"  0.76s
  ✓ it refuses every other login with 403 with dataset "FIN"  0.72s
  ✓ it refuses every other login with 403 with dataset "APR"  0.75s
  ✓ it refuses a stale or missing version as stale_write and changes nothing with dataset "an old version"  0.97s
  ✓ it refuses a stale or missing version as stale_write and changes nothing with dataset "no version"  0.93s
  ✓ it refuses a stale or missing version as stale_write and changes nothing with dataset "an empty version"  0.96s
  ✓ it refuses the second of two saves from one page inside one second (decision 53)  0.95s
  ✓ it refuses a number that is not an integer from 0 to 9999 with dataset "a word"  0.99s
  ✓ it refuses a number that is not an integer from 0 to 9999 with dataset "a fraction"  0.95s
  ✓ it refuses a number that is not an integer from 0 to 9999 with dataset "minus one"  0.92s
  ✓ it refuses a number that is not an integer from 0 to 9999 with dataset "ten thousand"  0.87s
  ✓ it refuses a number that is not an integer from 0 to 9999 with dataset "nothing"  0.84s
  ✓ it accepts 0 and 9999 with (0)  0.92s
  ✓ it accepts 0 and 9999 with (9999)  0.86s
  ✓ it refuses an order save from a list loaded before a publish of the entry, and passes after a reload  1.09s
  ✓ it keeps an open order field good across a saved draft (a draft writes a version row only)  1.03s
  ✓ it writes only the rows of the same kind and slug  1.03s
```

The `uploads.max_original_mb` case of the same bullet lives in `SettingCatalogueTest`: `<run dorodi_test_wp09_settings>` `env COLUMNS=300 php artisan test tests/Feature/Core/Settings/SettingCatalogueTest.php --filter="max_original_mb|215|classifies every"` (`out/S7P-settings-upload.txt`):

```
   PASS  Tests\Feature\Core\Settings\SettingCatalogueTest
  ✓ it holds 215 definitions with unique keys and every field  5.42s
  ✓ it classifies every catalogue row, and step-up is true exactly when the class is not none (verifier round 2)  0.25s
  ✓ it seeds exactly the 215 catalogue rows, step-up and its class included  0.31s
  ✓ it takes uploads.max_original_mb up to 100, not 200 (plan-WP-09 decision 52 d)  0.59s

  Tests:    4 passed (11 assertions)
  Duration: 7.13s
```

Proves: the Admin suite passes (465 tests: brand save, logo, history, app-config allow-list, area seeder that no longer overwrites, coverage and import, CMS blocks with the href cases, versions, schedule with publish-now against a due schedule, legal draft after a new version, public API, picture delete with its copies, the order number on both language rows, the 26 reserved slugs, record history, page wiring). By name: the any-of rule and its failing shapes, the E-1 rule (nothing after the list, no second use of `adminNav`), the limiter `upload` 429 on both upload routes with no `files` row, the two PNG shapes refused as `image_unreadable`, the true-colour PNG with a key colour stored at 4096, the stale order save refused as `stale_write`, `immutable` on the logo and never on `/media/{file}`, the limiter `media` with request 1,201 refused and the public reads still answering, and 100 passing where 101 is refused for `uploads.max_original_mb`. The three planted violations of decision 46 are in their own section below.

### 9. Row versions held by the database (decision 53)

Command: `<run dorodi_test_wp09_content>` `php artisan test --compact tests/Feature/Schema/RowVersionTest.php tests/Feature/Schema/Wp09SchemaTest.php` (`out/S7P-rowversion.txt`)

```
  Tests:    53 passed (318 assertions)
  Duration: 24.65s
```

`RowVersionTest` by name (from `out/S7P-content-names.txt`; the `Wp09SchemaTest` names are in block 10):

```
   PASS  Tests\Feature\Schema\RowVersionTest
  ✓ the row version trigger on areas → it moves the version when a writer changes the row and never calls touch()  0.25s
  ✓ the row version trigger on areas → it moves the version on each of two writes that set updated_at from Carbon inside one second  0.22s
  ✓ the row version trigger on areas → it moves the version on each of two Eloquent saves inside one second  0.30s
  ✓ the row version trigger on areas → it never gives a row an earlier version again, whatever a writer puts into updated_at  0.25s
  ✓ the row version trigger on areas → it leaves the version alone when an UPDATE changes nothing: the lock of check() and of a set version  0.24s
  ✓ the row version trigger on areas → it leaves a time alone that the statement itself moved forward: touch() still writes the time of the Clock  0.22s
  ✓ RowVersion, the helper a migration calls → it guards the whole row: any change moves the version, a json column included, and no change does not  0.26s
  ✓ RowVersion, the helper a migration calls → it guards only the named columns of a table that is written often for other reasons  0.26s
  ✓ RowVersion, the helper a migration calls → it can be called again (the newer call wins) and taken off  0.26s
  ✓ RowVersion, the helper a migration calls → it refuses what it cannot guard with dataset "a name that is not a plain word"  0.23s
  ✓ RowVersion, the helper a migration calls → it refuses what it cannot guard with dataset "a column that is not a plain word"  0.27s
  ✓ RowVersion, the helper a migration calls → it refuses what it cannot guard with dataset "a column the table does not have"  0.25s
  ✓ RowVersion, the helper a migration calls → it refuses what it cannot guard with dataset "a table without updated_at"  0.27s
  ✓ RowVersion, the helper a migration calls → it refuses what it cannot guard with dataset "a table that is not there"  0.23s
  ✓ the rule that fails the gate → it reads every planted ETag call with its table, and marks every call that hides its table  0.26s
  ✓ the rule that fails the gate → it has something against a table without the trigger, a trigger switched off or outrun, and a hidden table  0.25s
  ✓ the rule that fails the gate → it finds the trigger on areas, the table the base guards  0.23s
  ✓ the rule that fails the gate → it holds for app/: every table a row version is used on carries the trigger, and no call hides its table  5.61s
```

Proves: the base's gate rule holds over WP-09's code unchanged ("holds for app/: every table a row version is used on carries the trigger, and no call hides its table"); in block 10, for each of `roles`, `staff_profiles` and `cms_entries` the row version is held in the database (guards true, a write without `touch()` moves it, the no-op lock does not, no trigger after `zz_row_version`), and "says a table is guarded only while its trigger is switched on" is the switched-on condition of `RowVersion::guards()`.

### 10. Schema guards, each with a negative raw-SQL test and its allowed case

Command: `<run dorodi_test_wp09_content>` `php artisan test --compact tests/Feature/Schema/Wp09SchemaTest.php` (`out/S7P-schema.txt`)

```
  Tests:    35 passed (274 assertions)
  Duration: 15.12s
```

Each guard by name (from `out/S7P-content-names.txt`):

```
   PASS  Tests\Feature\Schema\Wp09SchemaTest
  ✓ it refuses a clear or a cancel that carries a value  0.28s
  ✓ it refuses a set of JSON null unless the definition is nullable (brand.logo_file)  0.22s
  ✓ it refuses a clear on global: global has no parent  0.25s
  ✓ it takes a clear of a bp and of a money_taka override, which the WP-02 money check refused, and still refuses a bad money set  0.32s
  ✓ it keeps action and cancels_change_id together, and action within set, clear, cancel  0.26s
  ✓ it cancels only a scheduled set or clear of the same key and scope, once  0.26s
  ✓ it holds setting_definitions.step_up_class to its list and to needs_step_up (decision 7)  0.25s
  ✓ it takes a scope target only when it exists for its scope type, on settings and on setting_changes (decision 6)  0.39s
  ✓ it refuses to delete an area or a role that a setting, a setting change or a scoped grant names (decision 6)  0.32s
  ✓ it lets a true no-op UPDATE through on an active rule set and nothing else; a retired one takes no UPDATE at all  0.23s
  ✓ it inserts a rule set only as a draft (rule_sets_insert_guard) with ('active')  0.28s
  ✓ it inserts a rule set only as a draft (rule_sets_insert_guard) with ('retired')  0.24s
  ✓ it inserts a rule set only as a draft (rule_sets_insert_guard) with ('in_review')  0.23s
  ✓ it refuses to publish an empty version of any kind, and takes one with an entry with (App\Core\RuleSets\RuleSetKind Enum (MedicineRules, 'medicine_rules'))  0.22s
  ✓ it refuses to publish an empty version of any kind, and takes one with an entry with (App\Core\RuleSets\RuleSetKind Enum (DangerSigns, 'danger_signs'))  0.25s
  ✓ it refuses to publish an empty version of any kind, and takes one with an entry with (App\Core\RuleSets\RuleSetKind Enum (CriticalValues, 'critical_values'))  0.25s
  ✓ it refuses to publish an empty version of any kind, and takes one with an entry with (App\Core\RuleSets\RuleSetKind Enum (Helplines, 'helplines'))  0.23s
  ✓ it refuses to publish an empty version of any kind, and takes one with an entry with (App\Core\RuleSets\RuleSetKind Enum (Hospitals, 'hospitals'))  0.25s
  ✓ it refuses to publish helplines without a national 999 row; a district 999 does not count  0.27s
  ✓ it never lets a draft or an in-review version carry a review or a publish (rule_sets_unreviewed_check)  0.23s
  ✓ it raises a critical alert only on a rule of the active set (critical_alerts_rule_active_guard)  0.34s
  ✓ it keeps the admin role set to the seed path: no delete, no move out or in, no insert without the flag, no truncate (decision 29)  0.26s
  ✓ it keeps health data away from a role with no_health_data, system or custom (decision 30) with ('system')  0.27s
  ✓ it keeps health data away from a role with no_health_data, system or custom (decision 30) with ('custom')  0.30s
  ✓ it ties based_on_role_id to system roles: null exactly for a system role, a system role as target, never changed (decision 55)  0.25s
  ✓ it holds the row version of roles, staff_profiles and cms_entries in the database (decision 53) with ('roles')  0.25s
  ✓ it holds the row version of roles, staff_profiles and cms_entries in the database (decision 53) with ('staff_profiles')  0.25s
  ✓ it holds the row version of roles, staff_profiles and cms_entries in the database (decision 53) with ('cms_entries')  0.29s
  ✓ it says a table is guarded only while its trigger is switched on (the test the base left open)  0.24s
  ✓ it keeps staff_profiles to staff and partner accounts, and a sample account to a SAMPLE- number  0.28s
  ✓ it holds the shapes of a staff profile: name 2 to 80 after trim, title up to 80, BMDC number  0.27s
  ✓ it schedules a CMS version only with its time and only a version of the same entry  0.29s
  ✓ it never changes a CMS version, and never deletes one an entry publishes or schedules; an entry delete takes its versions  0.26s
  ✓ it keeps cms_entries.sort between 0 and 9999, 0 by default (decision 42a)  0.25s
  ✓ it takes the six migrations down and up again: the guards go and come back, areas keeps its row version, the WP-02 bodies return  0.51s
```

Proves: each guard of the plan's list refuses its raw-SQL write and lets its allowed case through: clear and cancel rows, JSON null (allowed on `brand.logo_file`), clear on global, the `bp` and `money_taka` clears, the cancel pair and its rules, `step_up_class`, scope targets and the area and role delete guards, the rule-set no-op, insert, publish, 999, unreviewed and critical-alert guards, the ADM set on every path, `no_health_data`, `based_on_role_id`, `staff_profiles` kind and sample BMDC and shapes, the CMS pair, version freeze and delete, `cms_entries.sort` 0 to 9999, and the six planned migrations down and up. The two later WP-09 migrations have their own down-and-up tests (`009060` in `RuleSetContributorsTest`, `009100` in `StaffApprovalsMigrationTest`, departure S6-6), and all nine went down and up for real in the round trip (items 6b and 7).

### 11. Screens

Command: `cd apps/server; pnpm test` (`out/S7P-js-unit.txt`, the summary; the jsdom notices about `HTMLCanvasElement.getContext` are left out)

```
$ vp test run --project unit
 RUN  v5.1.1 H:/WORK/AZMION/healthcare-app-wp09/apps/server
 Test Files  128 passed (128)
      Tests  1131 passed (1131)
   Start at  06:07:19
   Duration  101.74s (import 39%, tests 28%, environment 24%, setup 8%, transform 1%)
```

Command: `cd apps/server; pnpm test:browser` (`out/S7P-js-browser.txt`)

```
$ vp test run --project browser

 RUN  v5.1.1 H:/WORK/AZMION/healthcare-app-wp09/apps/server

 Test Files  11 passed (11)
      Tests  487 passed (487)
   Start at  06:09:08
   Duration  169.41s (tests 94%, import 2%, setup 2%, worker 2%)
```

The journeys by name: `pnpm exec vp test run --project browser --reporter=verbose resources/js/pages/admin-journeys.browser.test.tsx resources/js/pages/admin-stale-save.browser.test.tsx` (`out/S7P-js-journeys.txt`; the long file prefix of each line shortened to `admin-journeys >` and `admin-stale-save >`):

```

 RUN  v5.1.1 H:/WORK/AZMION/healthcare-app-wp09/apps/server

 ✓ admin-journeys > 1. ADM changes a money setting and is asked for the PIN, sees the change in the history, and uses an old value again 1446ms
 ✓ admin-journeys > 2. ADM schedules a change, cancels it, makes another change; the history marks the cancelled one 1438ms
 ✓ admin-journeys > 3. ADM adds an area override and removes it 1164ms
 ✓ admin-journeys > 4. ADM changes a PIN limit and is asked for the PIN 604ms
 ✓ admin-journeys > 5. FIN sees the money settings read-only, with no Save 60ms
 ✓ admin-journeys > 6. CE sees only coverage.outside_text among the settings, and the content menu 81ms
 ✓ admin-journeys > 7. ML drafts a version, imports a medicine CSV with two bad lines, fixes it, confirms the replace, compares, and publishes with the PIN; the Sample rules badge shows 1242ms
 ✓ admin-journeys > 8. ADM saves a brand colour and the support phone; the next page load uses them, and the brand history shows the save 692ms
 ✓ admin-journeys > 9. a low-contrast colour cannot be saved 448ms
 ✓ admin-journeys > 10. ADM invites a staff member, who appears in the list with the name and "Required (role)"; the invite offers no admin role 965ms
 ✓ admin-journeys > 11. ADM ticks a permission for OPS with the PIN; a health permission outside the role ceiling cannot be ticked 666ms
 ✓ admin-journeys > 12. the ADM role shows its set read-only 60ms
 ✓ admin-journeys > 13. the CE role shows the health permissions greyed out 42ms
 ✓ admin-journeys > 14. CE writes a post with a link and a picture and schedules it 1133ms
 ✓ admin-journeys > 15. CE publishes new terms and the page shows "Legal draft" again 199ms
 ✓ admin-journeys > 16. CE gives two FAQ entries an order number and both language rows show it 422ms
 ✓ admin-journeys > 17. OPS turns a district off and its upazilas show off 537ms
 ✓ admin-stale-save > a stale role save comes back on the same page with the fresh ticks, the words, and the fresh version for the next save 1022ms

 Test Files  2 passed (2)
      Tests  18 passed (18)
   Start at  06:12:08
   Duration  70.49s (tests 76%, setup 11%, worker 8%, import 6%)
```

Proves: the jsdom suite (axe in bn and en, Light and Night) and the Chromium suite pass on 9822a13, the same numbers as the gate (1131 and 487); the 17 plan journeys and the real-browser stale save (journey 18) pass by name. Each journey's server half, the screenshot rounds beside the Figma frames (242 shots a round, rounds 1, 2 and the owner's round) and every finding with its fix are in `evidence/wp-09/screens.md` ("Journeys" table, rounds R1 and R2, the owner's round D1 to D6).

### 12. Round trip (step 6)

In the section "Round trip" below, as step 6 wrote it (unchanged): the commands, the output with the row counts, the defects it found with their red and fix commits.

### 13. Literal output pasted for the plan's list

| Item | Where |
|---|---|
| the model test summary and the two named cancel cases | block 2 |
| each race | block 4 (50 cases by name, with the plan's list) |
| the three committed cache tests | block 3 |
| the visibility walk counts per login | below (read from the seeded database) and block 5 (asserted by the test) |
| each schema guard refusing | block 10 |
| the catalogue counts: permission keys, ADM's grants against the matrix, definitions, step-up classes, both-language texts | below (tests by name, then the counts read from the seeded database); `spec-permissions.py --check` in block 6 |
| the route coverage line | below |
| the 14 sample logins' menu counts | below (the test by name, then the menus read from the seeded database) |

The catalogue, route and menu tests by name: `<run dorodi_test_wp09_content>` `env COLUMNS=320 php artisan test tests/Feature/RouteCoverageTest.php tests/Feature/Foundation/PermissionCatalogueTest.php tests/Feature/Core/Settings/SettingWordsTest.php tests/Feature/Sample/SampleDataTest.php --filter="RouteCoverage|PermissionCatalogue|SettingWords|admin menu"` (`out/S7P-catalogue-names.txt`):

```
   PASS  Tests\Feature\RouteCoverageTest
  ✓ it finds every registered route public by name or behind auth and a permission (decision 35)  5.91s
  ✓ it fails a planted route with no permission, a forbidden word and a sample reset route  0.24s
  ✓ it keeps the starter kit sign-in routes out (RT-18)  0.22s
  ✓ it puts every signed-in admin route behind the admin session chain and a named limiter (plan-WP-09 step 4)  0.23s
  ✓ it fails a planted admin route without the idle limit or a limiter  0.22s

   PASS  Tests\Feature\Foundation\PermissionCatalogueTest
  ✓ the matrix file against spec/03 section 3 → it reads all 16 module tables of spec/03 into the yardstick  0.22s
  ✓ the matrix file against spec/03 section 3 → it holds every yardstick row exactly once, in its module, with the same letters  0.25s
  ✓ the matrix file against spec/03 section 3 → it gives every row a unique dotted key, a module, 15 known letters, and a scope where O, S, R or * asks for one  0.24s
  ✓ the matrix file against spec/03 section 3 → it lists each extra key (not a spec row) with a description and the decision that adds it  0.21s
  ✓ the matrix file against spec/03 section 3 → it grants the four settings edit keys as spec/03 M11 says (plan-WP-05 decision 17)  0.26s
  ✓ the matrix file against spec/03 section 3 → it grants the three WP-09 read keys as plan-WP-09 decision 34 says, none touching health data  0.26s
  ✓ the matrix file against spec/03 section 3 → it holds every PermissionKeys constant and every settings edit permission  0.24s
  ✓ the matrix file against spec/03 section 3 → it never grants a content editor a permission that touches health data (spec/02, RL-10)  0.23s
  ✓ every key the code asks for is in the catalogue → it finds no can:, Gate::allows, ->can( or PermissionKeys:: key outside the catalogue  5.20s
  ✓ PermissionCatalogueSeeder → it writes every matrix key with its module, description and health flag  0.72s
  ✓ PermissionCatalogueSeeder → it grants exactly the A, O, S and R letters to the system roles  0.67s
  ✓ PermissionCatalogueSeeder → it never gives a content editor a health data permission in the database  0.67s
  ✓ PermissionCatalogueSeeder → it changes nothing when run a second time  1.00s
  ✓ PermissionCatalogueSeeder → it never undoes an admin change to an existing grant of a role other than ADM (R21)  0.94s
  ✓ PermissionCatalogueSeeder → it puts back a missing ADM grant on every run and moves the version of ADM only (plan-WP-09 decisions 29, 33)  0.93s
  ✓ PermissionCatalogueSeeder → it moves no role version on a run that changes no grant, and leaves the seed flag off  0.93s
  ✓ PermissionCatalogueSeeder → it gives a permission row it creates its seed grants in the same run, and moves the version of those roles only (R21)  1.00s
  ✓ PermissionCatalogueSeeder → it is part of the reference data that db:seed writes  1.34s
  ✓ words and alias pairs of the role editor (plan-WP-09 decisions 33 and 50, group B) → it names every key of the catalogue in Bangla and in English, and no key that is not in it  0.75s
  ✓ words and alias pairs of the role editor (plan-WP-09 decisions 33 and 50, group B) → it gives the two keys of each alias pair the same letters, and seeds no role one key of a pair without the other  0.76s

   PASS  Tests\Feature\Core\Settings\SettingWordsTest
  ✓ it gives every catalogue definition a label and a description in English and Bangla with ('en')  0.25s
  ✓ it gives every catalogue definition a label and a description in English and Bangla with ('bn')  0.24s
  ✓ it writes the Bangla words in Bangla, not a copy of the English  0.24s
  ✓ it names every group of the settings list in both languages with ('en')  0.22s
  ✓ it names every group of the settings list in both languages with ('bn')  0.23s
  ✓ it has the warning and toast words of the editor in both languages with ('en')  0.24s
  ✓ it has the warning and toast words of the editor in both languages with ('bn')  0.24s

   PASS  Tests\Feature\Sample\SampleDataTest
  ✓ sign-in of the sample logins (plan-WP-07 decision 41) → it shows each of the 14 logins exactly its admin menu, and the patient and doctor logins none (plan-WP-09 step 4)  6.67s

  Tests:    33 passed (1430 assertions)
  Duration: 32.56s
```

No test prints the counts themselves (they assert them), so they were read from `dorodi_test_wp09_content` after `migrate:fresh --seed` and `sample:seed` there (script `H:/WORK/AZMION/wp09-scratch/s7p_counts.sh`). The container kept its cache, queue, session, broadcast and mail local (`env CACHE_STORE=array QUEUE_CONNECTION=sync SESSION_DRIVER=array BROADCAST_CONNECTION=log MAIL_MAILER=log PULSE_ENABLED=false`, the reason of departure S6-1), and the step stops unless the database is `dorodi_test_wp09_content`. The read is `php artisan tinker --execute="require 'storage/app/private/s7p/counts.php';"` (git-ignored; SELECT queries, the two catalogue files, the lang files, the route table, `SettingDefinitionPolicy` and the real `PermissionLookup` with `Tests\Support\AdminNavTree::visibleItems()`, the reader `SampleDataTest` uses). Commands in order, then the output (`out/S7P-counts-0-which.txt` to `out/S7P-counts-3-read.txt`; the `sample:seed` table cut to its last lines):

```
<run dorodi_test_wp09_content> env CACHE_STORE=array QUEUE_CONNECTION=sync SESSION_DRIVER=array BROADCAST_CONNECTION=log MAIL_MAILER=log PULSE_ENABLED=false \
    php artisan tinker --execute="echo DB::connection()->getDatabaseName();"   (stops unless dorodi_test_wp09_content)
<run dorodi_test_wp09_content> env ... php artisan migrate:fresh --seed --force --no-interaction
<run dorodi_test_wp09_content> env ... php artisan sample:seed
<run dorodi_test_wp09_content> env ... php artisan tinker --execute="require 'storage/app/private/s7p/counts.php';"
```

```
=== 0 which database
dorodi_test_wp09_content

=== 1 migrate:fresh --seed --force --no-interaction (last lines)
  Database\Seeders\Accounts\ConsentDocumentSeeder .................... RUNNING
  Database\Seeders\Accounts\ConsentDocumentSeeder ................. 12 ms DONE

=== 2 sample:seed (last lines)
| staff_profiles          | 8    |
| token_earn_rules        | 1    |
| user_roles              | 82   |
| user_two_factor         | 14   |
| users                   | 81   |
+-------------------------+------+
Test logins: storage/app/private/sample/logins.md

=== 3 the read
database: dorodi_test_wp09_content

== permission keys
permission-matrix.php rows: 182 (spec rows 172, extra keys 10)
permissions table rows: 182
keys in the file and not in the table: 0; in the table and not in the file: 0
touches_health_data true: 56

== ADM grants against the matrix
matrix keys with A, O, S or R for ADM: 83
role_permissions rows of ADM: 83
matrix and not granted: 0; granted and not in the matrix: 0
ADM of all 182 keys: not every key
grants per role: {"ADM":83,"APR":20,"CE":22,"CG":49,"DOC":62,"DUT":63,"FAD":68,"FIN":35,"HW":37,"ML":55,"OPS":47,"PAT":67,"PU":23,"SUP":44}

== setting definitions
settings-catalogue.php rows: 215
setting_definitions rows: 215
step_up_class: {"brand":5,"money":42,"none":139,"role":28,"spec":1}
needs_step_up true: 76; class not none: 76; needs_step_up true with class none or false with a class: 0
sensitive true: 79

== both-language texts
lang/json/settings_catalogue: en 494 keys, bn 494 keys, in one and not the other 0
lang/json/permissions: en 182 keys, bn 182 keys, in one and not the other 0
definitions with a label and a description in en and bn: 215 of 215
permission keys named in en and bn: 182 of 182

== routes (as registered in this container, dev routes not opened)
routes: 279; signed-in admin routes (admin/ but not admin/sign-in): 137

== visibility walk: 215 definitions x the 14 sample logins (value, edit, history, listed)
PAT  patient  roles PAT     value   0  edit   0  history   0  listed   0
FAD  patient  roles FAD     value   0  edit   0  history   0  listed   0
CG   patient  roles CG      value   0  edit   0  history   0  listed   0
DOC  doctor   roles DOC     value   0  edit   0  history   0  listed   0
DUT  doctor   roles DUT     value   0  edit   0  history   0  listed   0
SUP  doctor   roles SUP     value   0  edit   0  history   0  listed   0
HW   staff    roles HW      value   0  edit   0  history   0  listed   0
PU   partner  roles PU      value   0  edit   0  history   0  listed   0
OPS  staff    roles OPS     value   0  edit   0  history   0  listed   0
FIN  staff    roles FIN     value  42  edit   0  history   0  listed  42
CE   staff    roles CE      value   1  edit   1  history   1  listed   1
ML   staff    roles ML      value  27  edit  27  history  25  listed  27
ADM  staff    roles ADM+ML  value 215  edit 215  history 215  listed 215
APR  staff    roles APR     value   0  edit   0  history 215  listed 215

== admin menu of the 14 sample logins (items of admin-nav.ts whose keys the login's real permissions hold)
PAT  no admin menu (a patient login never reaches /admin)
FAD  no admin menu (a patient login never reaches /admin)
CG   no admin menu (a patient login never reaches /admin)
DOC  no admin menu (a doctor login never reaches /admin)
DUT  no admin menu (a doctor login never reaches /admin)
SUP  no admin menu (a doctor login never reaches /admin)
HW    2 items: home, security
PU    2 items: home, security
OPS   9 items: home, medicine-rules, danger-signs, critical-values, staff, areas, helplines, hospitals, security
FIN   3 items: home, settings-all, security
CE   10 items: home, medicine-rules, danger-signs, critical-values, pages, blog, settings-all, helplines, hospitals, security
ML    8 items: home, medicine-rules, danger-signs, critical-values, settings-all, helplines, hospitals, security
ADM  15 items: home, medicine-rules, danger-signs, critical-values, pages, blog, settings-all, roles, staff, staff-approvals, areas, helplines, hospitals, brand, security
APR   3 items: home, settings-all, security
```

Read of the numbers:

- Permission keys: 182 in `permission-matrix.php` (172 spec rows and 10 extra keys) and 182 rows in `permissions`, the same keys both ways; 56 touch health data.
- ADM's grants: the matrix gives ADM an A, O, S or R on 83 keys; ADM holds exactly those 83 in `role_permissions` (0 missing, 0 extra), not every key (decision 29).
- Definitions: 215 in `settings-catalogue.php` and 215 rows in `setting_definitions`. Step-up classes: none 139, money 42, role 28, brand 5, spec 1 (76 with a class, and `needs_step_up` is true on exactly those 76, the 76 of block 5); 79 are sensitive.
- Both-language texts: `settings_catalogue` 494 keys in en and in bn (215 labels, 215 descriptions, 64 groups), every one of the 215 definitions with a label and a description in both; `permissions` 182 keys in both, every key of the catalogue named in both.
- Route coverage: `RouteCoverageTest` passes (every route public by name or behind auth and a permission, every signed-in admin route behind the admin session chain and a named limiter, each with its planted failure). In this container 279 routes are registered, 137 of them signed-in admin routes (the test itself also opens the dev routes, which register only on a developer PC).
- Visibility walk per login (value, edit, history, listed of 215): ADM 215, 215, 215, 215 (ADM also holds ML in the sample set); ML 27, 27, 25, 27; CE 1, 1, 1, 1; FIN 42, 0, 0, 42; APR 0, 0, 215, 215; OPS, HW, PU and the six patient and doctor logins 0, 0, 0, 0. These are the counts the test asserts (block 5).
- Menus of the 14 sample logins: ADM 15 items, CE 10, OPS 9, ML 8, FIN 3, APR 3, HW 2, PU 2; PAT, FAD, CG, DOC, DUT and SUP none (they never reach `/admin`). The same lists as `SAMPLE_DATA_MENUS`, which `SampleDataTest` holds through the real sign-in and `GET /admin`.

### 14. Fresh-context verifier rounds

In "Verifier rounds" at the end of this file (the lead fills it).

## Round trip (step 6, scratch DB `dorodi_wp09_roundtrip`, never the dev DB)

Script: `apps/server/storage/app/private/roundtrip/run.sh` (git-ignored, the WP-07 `run.sh` extended), started with `sh H:/WORK/AZMION/wp09-scratch/rt.sh sh storage/app/private/roundtrip/run.sh`. `rt.sh` is `wp09-scratch/dc.sh dorodi_wp09_roundtrip` plus a file cache, file sessions, a sync queue, log broadcast and log mail for that container only (the dev `.env` points the cache, queue and sessions at the shared Valkey: a scratch run would put scratch values in the dev cache, and the dev horizon, which reads the dev database, would run scratch jobs). The helpers beside `run.sh`: `serve.sh` (starts `php -S`), `lib.php` (the browser client), `signin14.php` (the WP-07 sign-in, unchanged), `browser.php` (item 3), `snapshot.php` (item 4), `fn.php` (items 6 and 7), `counts.php`.

How the browser path is scripted: real HTTP on `php -S` (NOT `php artisan serve`: serve strips the environment, so its child reads `.env` and the dev database; `php -S` inherits `DB_DATABASE=dorodi_wp09_roundtrip`, and Dotenv never overrides a variable that is already set). Each sign-in takes the code from the message log, then the sample PIN, as WP-07's `signin14.php`. A page's first load is HTML (the Inertia version is read from its `data-page`); every visit and write carries what Inertia sends (`X-Inertia`, `X-Inertia-Version`, `X-Requested-With`, `X-XSRF-TOKEN` from the `XSRF-TOKEN` cookie, the page as `Referer`); a write follows its 303 with a GET as XHR does; the setting and brand previews go as `kit/admin/request-json.ts` sends them; a write answered with the problem `step_up_required` is sent again after `POST /step-up {pin}`, as `kit/auth/step-up-dialog.tsx` does. Every answer is read back from the database. Phones are masked; no PIN, code, cookie or token is printed.

The commands `run.sh` runs, in order (all inside the one-off container, so every one reads `DB_DATABASE=dorodi_wp09_roundtrip`):

```
0   php artisan tinker --execute="echo DB::connection()->getDatabaseName();"   (stops unless dorodi_wp09_roundtrip)
1   php artisan migrate:fresh --seed --force --no-interaction
    php artisan sample:seed
2   php -S 127.0.0.1:8099 (public/), then php signin14.php                     (the 14 logins)
3   php -S 127.0.0.1:8099 (public/), then php browser.php                      (3a to 3e, the item 4 admin changes, 3b after its instant)
    php artisan tinker: SettingsService int(...) and brandVersion() in a fresh process
4   php snapshot.php before; php artisan db:seed --force --no-interaction; php snapshot.php after
5   echo RESET | php artisan sample:reset
6a  php fn.php; php artisan migrate:rollback --step=9 --force; php artisan migrate:status; php artisan migrate --force; php fn.php
6b  php artisan migrate:fresh --seed --force --no-interaction; php artisan sample:seed; echo RESET | php artisan sample:reset;
    php fn.php; php artisan migrate:rollback --step=9 --force; php fn.php; php artisan migrate:status
7   php artisan migrate --force; php fn.php; php artisan migrate:status; php artisan sample:seed; php -S + php signin14.php
```

`fn.php` compares `md5(pg_get_functiondef(...))` of each function now with the body the WP-02 migration writes (`2026_12_10_000500` for `core_settings_money_check()`, `2026_12_10_000600` for `core_rule_sets_guard()`: the function is created from the migration's own SQL inside a transaction that is rolled back, so the md5 is of the same `pg_get_functiondef` text), and counts the `zz_row_version` triggers on `roles`, `staff_profiles`, `cms_entries` and `areas`. `snapshot.php` prints the counts and the md5 lines of item 4. The `sample:seed` tables are cut to their last lines by `run.sh`.

Run 4 (the passing run, code head 6964e39), as printed (only the `Container ... Creating/Created` lines of docker compose and colour codes taken out; output file `wp09-scratch/out/S6-run-4.txt`):

```
=== 0 which database
DB::connection()->getDatabaseName() = dorodi_wp09_roundtrip
cache=file queue=sync session=file broadcast=log mail=log

=== 1 migrate:fresh --seed --force --no-interaction
  Database\Seeders\Accounts\ConsentDocumentSeeder .................... RUNNING  
  Database\Seeders\Accounts\ConsentDocumentSeeder ................. 12 ms DONE  

exit=0
counts (after migrate:fresh --seed, dorodi_wp09_roundtrip): users 1, roles 15, permissions 182, role_permissions 675, staff_profiles 0, setting_definitions 215, settings 0, setting_changes 0, areas 9, rule_sets 0, helplines 0, cms_entries 0, cms_entry_versions 0, message_logs 0, device_sessions 0, audit_logs 0

=== 1 sample:seed
| cms_entry_versions      | 10   |
| consent_records         | 6    |
| corporate_accounts      | 1    |
| critical_value_rules    | 3    |
| customer_types          | 2    |
| danger_signs            | 11   |
| departments             | 8    |
| doctor_credentials      | 20   |
| doctor_specialities     | 21   |
| doctors                 | 20   |
| duty_shift_members      | 2    |
| duty_shifts             | 1    |
| family_groups           | 11   |
| family_members          | 43   |
| fee_schedules           | 64   |
| files                   | 20   |
| health_video_topics     | 6    |
| helplines               | 9    |
| hospitals               | 7    |
| loyalty_tiers           | 3    |
| medicine_import_batches | 1    |
| medicine_interactions   | 20   |
| medicine_rules          | 7    |
| medicines               | 200  |
| packages                | 3    |
| partner_services        | 11   |
| partner_users           | 1    |
| partners                | 7    |
| perk_tiers              | 2    |
| persons                 | 69   |
| plans                   | 2    |
| rule_sets               | 5    |
| specialities            | 8    |
| staff_profiles          | 8    |
| token_earn_rules        | 1    |
| user_roles              | 82   |
| user_two_factor         | 14   |
| users                   | 81   |
+-------------------------+------+
Test logins: storage/app/private/sample/logins.md
exit=0

=== 2 sign in the 14 logins (real HTTP; ADM among them)
PAT  patient  +880130*****01  code-send 303  ->  /app  home 200  SIGNED IN
FAD  patient  +880130*****02  code-send 303  ->  /app  home 200  SIGNED IN
CG   patient  +880130*****03  code-send 303  ->  /app  home 200  SIGNED IN
DOC  doctor   +880130*****04  code-send 303  ->  /console  home 200  SIGNED IN
DUT  doctor   +880130*****05  code-send 303  ->  /console  home 200  SIGNED IN
SUP  doctor   +880130*****06  code-send 303  ->  /console  home 200  SIGNED IN
HW   staff    +880130*****07  code-send 303  ->  /admin  home 200  SIGNED IN
PU   partner  +880130*****08  code-send 303  ->  /admin  home 200  SIGNED IN
OPS  staff    +880130*****09  code-send 303  ->  /admin  home 200  SIGNED IN
FIN  staff    +880130*****10  code-send 303  ->  /admin  home 200  SIGNED IN
CE   staff    +880130*****11  code-send 303  ->  /admin  home 200  SIGNED IN
ML   staff    +880130*****12  code-send 303  ->  /admin  home 200  SIGNED IN
ADM  staff    +880130*****13  code-send 303  ->  /admin  home 200  SIGNED IN
APR  staff    +880130*****14  code-send 303  ->  /admin  home 200  SIGNED IN
ALL 14 SIGNED IN
counts (after the sign-ins, dorodi_wp09_roundtrip): users 82, roles 15, permissions 182, role_permissions 675, staff_profiles 8, setting_definitions 215, settings 0, setting_changes 0, areas 9, rule_sets 5, helplines 9, cms_entries 10, cms_entry_versions 10, message_logs 14, device_sessions 14, audit_logs 57

=== 3 the admin journeys through the browser path (real HTTP), each read back from the database
ADM  staff    +880130*****13  code-send 303  ->  /admin  home 200  SIGNED IN
  ok: ADM signed in by real HTTP
--- 3a ADM changes doctor_chat.fee_taka (step-up class money) and sees it in the history
  ok: definition needs step-up (money)
  preview POST http://localhost:58000/admin/settings/doctor_chat.fee_taka/preview -> 200 problems=0 warnings=0
  ok: preview answers 200 with no problems
  PUT /admin/settings/doctor_chat.fee_taka 303 -> GET /admin/settings/doctor_chat.fee_taka 200 | step_up_required (problem prop) | POST /step-up 303 -> GET /admin/settings/doctor_chat.fee_taka 200 | again: PUT /admin/settings/doctor_chat.fee_taka 303 -> GET /admin/settings/doctor_chat.fee_taka 200
  toast success: Setting saved.
  ok: the save asked for a fresh step-up first and went through after it
  DB settings doctor_chat.fee_taka global: value=150 version=1
  DB setting_changes newest: action=set old= new=150 by=Sample Admin reason="WP-09 round trip: money setting with step-up"
  ok: value 0 -> 150 stored and logged
  history page: 1 row(s), newest: {"action":"set","oldValue":null,"newValue":150,"reason":"WP-09 round trip: money setting with step-up","changedBy":"Sample Admin"}
  ok: ADM sees the change in the history
--- 3b ADM schedules booking.max_days_ahead and cancels it
  preview -> 200 problems=0
  ok: preview of the scheduled value has no problems
  PUT /admin/settings/booking.max_days_ahead 303 -> GET /admin/settings/booking.max_days_ahead 200
  toast success: Change saved for 21/12/2026 04:11.
  ok: the page lists one scheduled change (45 at Dhaka 2026-12-21 04:11:22)
  POST /admin/settings/booking.max_days_ahead/scheduled/01a29581-52fe-7fbe-bead-9d6ec3ab38c4/cancel 303 -> GET /admin/settings/booking.max_days_ahead 200
  toast success: Scheduled change cancelled.
  ok: the page lists no scheduled change after the cancel
  DB setting_changes: action=set new=45 effective_from=2026-12-20 22:11:22+00 cancels=-
  DB setting_changes: action=cancel new=null effective_from=2026-12-20 22:10:14.216874+00 cancels=the set row
  ok: one set row and one cancel row naming it
--- item 4 setup: ADM renames an upazila, switches it off, and grants OPS one more key (all through the pages)
  ok: a covered upazila with a real code (100409, Amtali)
  PATCH /admin/areas/01a2957e-b52d-78be-a536-1a60cdfab672 303 -> GET /admin/areas/01a2957e-b529-7f53-b7da-9d322f94d411/children 200
  PUT /admin/areas/coverage 303 -> GET /admin/areas/01a2957e-b529-7f53-b7da-9d322f94d411/children 200
  DB areas 100409: name_en="Amtali RT" in_coverage=false
  ok: the rename and the switch-off are stored
  ok: OPS has a key it may hold and does not
  PUT /admin/roles/01a2957e-aa3c-731f-83cf-0bd700df32a6/permissions 303 -> GET /admin/roles/01a2957e-aa3c-731f-83cf-0bd700df32a6 200  (step-up still fresh from 3a)
  ok: OPS now holds foundation.backups.read_status
--- 3c ML publishes a helplines version (draft copied from the active one, one entry, submit, publish with step-up)
ML   staff    +880130*****12  code-send 303  ->  /admin  home 200  SIGNED IN
  ok: ML signed in
  POST /admin/rule-data/helplines 303 -> GET /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535 200
  toast success: Draft started.
  ok: the draft page is open
  POST /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535/entries 303 -> GET /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535 200
  toast success: Entry added.
  POST /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535/submit 303 -> GET /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535 200
  toast success: Sent for review.
  POST /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535/publish 303 -> GET /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535 200 | step_up_required (problem prop) | POST /step-up 303 -> GET /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535 200 | again: POST /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535/publish 303 -> GET /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535 200
  toast success: Published. New records use this version from now on.
  DB rule_sets helplines v1: status=retired sample_mode=true published_by=Sample Admin
  DB rule_sets helplines v2: status=active sample_mode=true published_by=Sample Medical Lead
  DB helplines in the new version: 10 (copied 9 + 1)
  ok: the new version is active and the old one retired
  ok: publish asked ML for a fresh step-up
  ok: the new version holds the copied entries and the new line
--- 3d ADM saves the brand (support phone, with reason and step-up); brand_version moves
  preview (as the page does on load) -> 200
  PUT /admin/brand 303 -> GET /admin/brand 200  (step-up still fresh from 3a: the route checked it and let the save through)
  toast success: Brand saved. Apps, the website and new PDFs take it on their next load.
  DB settings brand.support_phone = Sample *****01; setting_changes brand.* sets = 1; SettingsService::brandVersion() = 1
  page brandVersion 0 -> 1; shared prop brand.version 0 -> 1
  GET /api/v1/meta/app-config -> 200 brand_version=1 support_phone=Sample *****01
  ok: the phone is stored and brand_version moved by one
  brand history page: 1 row(s)
--- 3e CE publishes a page (draft then publish) and the public CMS API serves it
CE   staff    +880130*****11  code-send 303  ->  /admin  home 200  SIGNED IN
  ok: CE signed in
  POST /admin/cms/pages 303 -> GET /admin/cms/entries/01a29582-912d-7ac8-8b6c-9cb5f0286d35 200
  toast success: Created. The Bangla and the English entry are drafts.
  public API before publish: GET /api/v1/cms/pages/round-trip-check?locale=en -> 404
  POST /admin/cms/entries/01a29582-912d-7ac8-8b6c-9cb5f0286d35/versions 303 -> GET /admin/cms/entries/01a29582-912d-7ac8-8b6c-9cb5f0286d35 200
  toast success: Draft saved as a new version.
  POST /admin/cms/entries/01a29582-912d-7ac8-8b6c-9cb5f0286d35/publish 303 -> GET /admin/cms/entries/01a29582-912d-7ac8-8b6c-9cb5f0286d35 200
  toast success: Published.
  DB cms_entries round-trip-check (en): status=published published version v2; versions 2
  public API after publish -> 200 ETag present title="Round trip check" blocks=2 draft=false
  ok: the page is published and served
--- 3b after the instant: waiting 0 s past the cancelled change's instant
  now (UTC) 22:11:44, instant (UTC) 22:11:22; page global value = 30, scheduled = 0
  ok: after its instant the page still shows the old value
ITEM 3 PASSED
fresh process, the setting's read path after the instant:
  SettingsService int(booking.max_days_ahead) = 30; int(doctor_chat.fee_taka) = 150; brandVersion() = 1
counts (after item 3, dorodi_wp09_roundtrip): users 82, roles 15, permissions 182, role_permissions 676, staff_profiles 8, setting_definitions 215, settings 3, setting_changes 4, areas 9, rule_sets 6, helplines 19, cms_entries 12, cms_entry_versions 13, message_logs 20, device_sessions 17, audit_logs 82

=== 4 db:seed again: coverage, area names and admin-made grants unchanged
database: dorodi_wp09_roundtrip  (before db:seed)
  areas (rows)                                 9
  areas by level                               {"country":1,"district":1,"division":1,"upazila":6}
  areas in coverage                            7
  md5(code|name_en|name_bn|in_coverage|sort)   8eac55f8a6c4e6be07bc78eaf1a922d5
  role_permissions (rows)                      676
  grants per role                              {"ADM":83,"APR":20,"CE":22,"CG":49,"DOC":62,"DUT":63,"FAD":68,"FIN":35,"HW":37,"ML":55,"OPS":48,"PAT":67,"PU":23,"SUP":44}
  md5(role code:permission key)                4ebdafd8edbd5f339ba2e03802e764f8
  permissions (rows)                           182
  admin-made area                              100409 name_en="Amtali RT" in_coverage=false
  admin-made grant                             OPS holds foundation.backups.read_status: true

  Database\Seeders\Accounts\ConsentDocumentSeeder .................... RUNNING  
  Database\Seeders\Accounts\ConsentDocumentSeeder ................. 11 ms DONE  

exit=0
database: dorodi_wp09_roundtrip  (after db:seed)
  areas (rows)                                 9
  areas by level                               {"country":1,"district":1,"division":1,"upazila":6}
  areas in coverage                            7
  md5(code|name_en|name_bn|in_coverage|sort)   8eac55f8a6c4e6be07bc78eaf1a922d5
  role_permissions (rows)                      676
  grants per role                              {"ADM":83,"APR":20,"CE":22,"CG":49,"DOC":62,"DUT":63,"FAD":68,"FIN":35,"HW":37,"ML":55,"OPS":48,"PAT":67,"PU":23,"SUP":44}
  md5(role code:permission key)                4ebdafd8edbd5f339ba2e03802e764f8
  permissions (rows)                           182
  admin-made area                              100409 name_en="Amtali RT" in_coverage=false
  admin-made grant                             OPS holds foundation.backups.read_status: true
  UNCHANGED: every line equals the line before db:seed

=== 5 sample:reset
 > 
Sample reset finished (run 01a29582-e016-726a-bc0c-3a239916472f, seed version wp09-1).
+-----------------------+------+
| Table                 | Rows |
+-----------------------+------+
| app_versions          | 4    |
| auth_events           | 16   |
| bionic_customers      | 10   |
| caregiver_links       | 2    |
| cms_entries           | 10   |
| corporate_accounts    | 1    |
| customer_types        | 2    |
| departments           | 8    |
| doctor_credentials    | 20   |
| doctor_specialities   | 21   |
| doctors               | 20   |
| duty_shift_members    | 2    |
| duty_shifts           | 1    |
| family_groups         | 11   |
| family_members        | 43   |
| fee_schedules         | 64   |
| files                 | 20   |
| health_video_topics   | 6    |
| loyalty_tiers         | 3    |
| medicine_interactions | 20   |
| medicines             | 199  |
| packages              | 3    |
| partner_services      | 11   |
| partner_users         | 1    |
| partners              | 7    |
| perk_tiers            | 2    |
| persons               | 66   |
| plans                 | 2    |
| specialities          | 8    |
| staff_profiles        | 8    |
| token_earn_rules      | 1    |
| user_roles            | 82   |
| user_two_factor       | 8    |
| users                 | 75   |
+-----------------------+------+
exit=0
counts (after sample:reset, dorodi_wp09_roundtrip): users 7, roles 15, permissions 182, role_permissions 676, staff_profiles 0, setting_definitions 215, settings 3, setting_changes 4, areas 9, rule_sets 6, helplines 19, cms_entries 2, cms_entry_versions 3, message_logs 20, device_sessions 9, audit_logs 82

=== 6a migrate:rollback --step=9 on the database item 3 used (the WP-09 migrations down)
database: dorodi_wp09_roundtrip  (before the rollback)
  core_settings_money_check() md5 now 4a0a04ebede01e7deee17d9aa10a2e1b | as WP-02 writes it 07220d4ab1147c990eb764883c337fb7 | not the WP-02 body (WP-09 body)
  core_rule_sets_guard()     md5 now 5b2be439a4142fa8dce531e5e0063522 | as WP-02 writes it 3b9d4f82dbe3757fdcfbd8feda0aa4bc | not the WP-02 body (WP-09 body)
  roles           table present, zz_row_version triggers: 1
  staff_profiles  table present, zz_row_version triggers: 1
  cms_entries     table present, zz_row_version triggers: 1
  areas           table present, zz_row_version triggers: 1
clear or cancel rows in setting_changes: 1
INFO  Rolling back migrations.  
2026_12_19_009100_create_staff_approvals_table ................ 16.13ms DONE
2026_12_18_002060_user_row_lock_without_key_lock ............... 3.70ms DONE
2026_12_16_009060_create_rule_set_contributors_table ........... 6.37ms DONE
2026_12_16_009050_add_cms_entries_sort ......................... 9.70ms DONE
2026_12_16_009040_add_cms_schedule_and_version_freeze .......... 5.28ms DONE
2026_12_16_009030_create_staff_profiles_table .................. 7.74ms DONE
2026_12_16_009020_add_role_guards .............................. 5.48ms DONE
2026_12_16_009010_add_rule_set_guards .......................... 3.84ms DONE
2026_12_16_009000_add_setting_clear_cancel_and_scope_guard ..... 8.94ms FAIL
RuntimeException 
setting_changes holds clear or cancel rows, which WP-02 would read as a set of JSON null, and the table is append-only: rebuild a local database with `php artisan migrate:fresh --seed` instead.
209▕         // setting_changes is append-only and no sample part writes it, so nothing but a rebuild removes such a row.
➜ 211▕             throw new RuntimeException('setting_changes holds clear or cancel rows, which WP-02 would read as a set of JSON null, and the table is append-only: rebuild a local database with `php artisan migrate:fresh --seed` instead.');
exit=1
6a: 009000 REFUSED AS DESIGNED (plan Rollback): its words name the rebuild
migrate:status, the WP-09 lines and their neighbours:
  2026_12_16_002100_guard_areas_row_version .......................... [1] Ran  
  2026_12_16_009000_add_setting_clear_cancel_and_scope_guard ......... [1] Ran  
  2026_12_16_009010_add_rule_set_guards .............................. Pending  
  2026_12_16_009020_add_role_guards .................................. Pending  
  2026_12_16_009030_create_staff_profiles_table ...................... Pending  
  2026_12_16_009040_add_cms_schedule_and_version_freeze .............. Pending  
  2026_12_16_009050_add_cms_entries_sort ............................. Pending  
  2026_12_16_009060_create_rule_set_contributors_table ............... Pending  
  2026_12_18_002060_user_row_lock_without_key_lock ................... Pending  
  2026_12_19_009100_create_staff_approvals_table ..................... Pending  
the migrations that went down come up again on the used database:

   INFO  Running migrations.  

  2026_12_16_009010_add_rule_set_guards .......................... 8.37ms DONE
  2026_12_16_009020_add_role_guards ............................. 20.39ms DONE
  2026_12_16_009030_create_staff_profiles_table ................. 21.99ms DONE
  2026_12_16_009040_add_cms_schedule_and_version_freeze .......... 6.34ms DONE
  2026_12_16_009050_add_cms_entries_sort ......................... 7.87ms DONE
  2026_12_16_009060_create_rule_set_contributors_table .......... 13.69ms DONE
  2026_12_18_002060_user_row_lock_without_key_lock ............... 2.60ms DONE
  2026_12_19_009100_create_staff_approvals_table ................ 17.04ms DONE

exit=0
database: dorodi_wp09_roundtrip  (after the up on the used database)
  core_settings_money_check() md5 now 4a0a04ebede01e7deee17d9aa10a2e1b | as WP-02 writes it 07220d4ab1147c990eb764883c337fb7 | not the WP-02 body (WP-09 body)
  core_rule_sets_guard()     md5 now 5b2be439a4142fa8dce531e5e0063522 | as WP-02 writes it 3b9d4f82dbe3757fdcfbd8feda0aa4bc | not the WP-02 body (WP-09 body)
  roles           table present, zz_row_version triggers: 1
  staff_profiles  table present, zz_row_version triggers: 1
  cms_entries     table present, zz_row_version triggers: 1
  areas           table present, zz_row_version triggers: 1

=== 6b as the refusal says: migrate:fresh --seed, sample:seed, sample:reset, then migrate:rollback --step=9
  Database\Seeders\Accounts\ConsentDocumentSeeder ................. 12 ms DONE  

exit=0
+-------------------------+------+
Test logins: storage/app/private/sample/logins.md
exit=0
Sample reset finished (run 01a29583-3e41-797c-b641-ddba4c77ff39, seed version wp09-1).
exit=0
database: dorodi_wp09_roundtrip  (before the rollback)
  core_settings_money_check() md5 now 4a0a04ebede01e7deee17d9aa10a2e1b | as WP-02 writes it 07220d4ab1147c990eb764883c337fb7 | not the WP-02 body (WP-09 body)
  core_rule_sets_guard()     md5 now 5b2be439a4142fa8dce531e5e0063522 | as WP-02 writes it 3b9d4f82dbe3757fdcfbd8feda0aa4bc | not the WP-02 body (WP-09 body)
  roles           table present, zz_row_version triggers: 1
  staff_profiles  table present, zz_row_version triggers: 1
  cms_entries     table present, zz_row_version triggers: 1
  areas           table present, zz_row_version triggers: 1
INFO  Rolling back migrations.  
2026_12_19_009100_create_staff_approvals_table ................ 18.95ms DONE
2026_12_18_002060_user_row_lock_without_key_lock ............... 4.03ms DONE
2026_12_16_009060_create_rule_set_contributors_table ........... 6.80ms DONE
2026_12_16_009050_add_cms_entries_sort ........................ 12.64ms DONE
2026_12_16_009040_add_cms_schedule_and_version_freeze .......... 5.81ms DONE
2026_12_16_009030_create_staff_profiles_table .................. 7.73ms DONE
2026_12_16_009020_add_role_guards .............................. 6.94ms DONE
2026_12_16_009010_add_rule_set_guards .......................... 4.45ms DONE
2026_12_16_009000_add_setting_clear_cancel_and_scope_guard ..... 9.26ms DONE
exit=0
database: dorodi_wp09_roundtrip  (after the rollback)
  core_settings_money_check() md5 now 07220d4ab1147c990eb764883c337fb7 | as WP-02 writes it 07220d4ab1147c990eb764883c337fb7 | WP-02 BODY
  core_rule_sets_guard()     md5 now 3b9d4f82dbe3757fdcfbd8feda0aa4bc | as WP-02 writes it 3b9d4f82dbe3757fdcfbd8feda0aa4bc | WP-02 BODY
  roles           table present, zz_row_version triggers: 0
  staff_profiles  table absent , zz_row_version triggers: 0
  cms_entries     table present, zz_row_version triggers: 0
  areas           table present, zz_row_version triggers: 1
migrate:status, the WP-09 lines and their neighbours:
  2026_12_16_002100_guard_areas_row_version .......................... [1] Ran  
  2026_12_16_009000_add_setting_clear_cancel_and_scope_guard ......... Pending  
  2026_12_16_009010_add_rule_set_guards .............................. Pending  
  2026_12_16_009020_add_role_guards .................................. Pending  
  2026_12_16_009030_create_staff_profiles_table ...................... Pending  
  2026_12_16_009040_add_cms_schedule_and_version_freeze .............. Pending  
  2026_12_16_009050_add_cms_entries_sort ............................. Pending  
  2026_12_16_009060_create_rule_set_contributors_table ............... Pending  
  2026_12_18_002060_user_row_lock_without_key_lock ................... Pending  
  2026_12_19_009100_create_staff_approvals_table ..................... Pending  

=== 7 migrate (the same migrations up), sample:seed, sign in again
   INFO  Running migrations.  

  2026_12_16_009000_add_setting_clear_cancel_and_scope_guard ... 172.27ms DONE
  2026_12_16_009010_add_rule_set_guards .......................... 4.58ms DONE
  2026_12_16_009020_add_role_guards ............................. 21.03ms DONE
  2026_12_16_009030_create_staff_profiles_table ................. 24.30ms DONE
  2026_12_16_009040_add_cms_schedule_and_version_freeze .......... 7.09ms DONE
  2026_12_16_009050_add_cms_entries_sort ......................... 7.87ms DONE
  2026_12_16_009060_create_rule_set_contributors_table .......... 14.37ms DONE
  2026_12_18_002060_user_row_lock_without_key_lock ............... 2.48ms DONE
  2026_12_19_009100_create_staff_approvals_table ................ 18.08ms DONE

exit=0
database: dorodi_wp09_roundtrip  (after migrate)
  core_settings_money_check() md5 now 4a0a04ebede01e7deee17d9aa10a2e1b | as WP-02 writes it 07220d4ab1147c990eb764883c337fb7 | not the WP-02 body (WP-09 body)
  core_rule_sets_guard()     md5 now 5b2be439a4142fa8dce531e5e0063522 | as WP-02 writes it 3b9d4f82dbe3757fdcfbd8feda0aa4bc | not the WP-02 body (WP-09 body)
  roles           table present, zz_row_version triggers: 1
  staff_profiles  table present, zz_row_version triggers: 1
  cms_entries     table present, zz_row_version triggers: 1
  areas           table present, zz_row_version triggers: 1
migrate:status, the WP-09 lines and their neighbours:
  2026_12_16_002100_guard_areas_row_version .......................... [1] Ran  
  2026_12_16_009000_add_setting_clear_cancel_and_scope_guard ......... [2] Ran  
  2026_12_16_009010_add_rule_set_guards .............................. [2] Ran  
  2026_12_16_009020_add_role_guards .................................. [2] Ran  
  2026_12_16_009030_create_staff_profiles_table ...................... [2] Ran  
  2026_12_16_009040_add_cms_schedule_and_version_freeze .............. [2] Ran  
  2026_12_16_009050_add_cms_entries_sort ............................. [2] Ran  
  2026_12_16_009060_create_rule_set_contributors_table ............... [2] Ran  
  2026_12_18_002060_user_row_lock_without_key_lock ................... [2] Ran  
  2026_12_19_009100_create_staff_approvals_table ..................... [2] Ran  
| token_earn_rules      | 1    |
| user_roles            | 82   |
| user_two_factor       | 10   |
| users                 | 77   |
+-----------------------+------+
Test logins: storage/app/private/sample/logins.md
exit=0
PAT  patient  +880130*****01  code-send 303  ->  /app  home 200  SIGNED IN
FAD  patient  +880130*****02  code-send 303  ->  /app  home 200  SIGNED IN
CG   patient  +880130*****03  code-send 303  ->  /app  home 200  SIGNED IN
DOC  doctor   +880130*****04  code-send 303  ->  /console  home 200  SIGNED IN
DUT  doctor   +880130*****05  code-send 303  ->  /console  home 200  SIGNED IN
SUP  doctor   +880130*****06  code-send 303  ->  /console  home 200  SIGNED IN
HW   staff    +880130*****07  code-send 303  ->  /admin  home 200  SIGNED IN
PU   partner  +880130*****08  code-send 303  ->  /admin  home 200  SIGNED IN
OPS  staff    +880130*****09  code-send 303  ->  /admin  home 200  SIGNED IN
FIN  staff    +880130*****10  code-send 303  ->  /admin  home 200  SIGNED IN
CE   staff    +880130*****11  code-send 303  ->  /admin  home 200  SIGNED IN
ML   staff    +880130*****12  code-send 303  ->  /admin  home 200  SIGNED IN
ADM  staff    +880130*****13  code-send 303  ->  /admin  home 200  SIGNED IN
APR  staff    +880130*****14  code-send 303  ->  /admin  home 200  SIGNED IN
ALL 14 SIGNED IN
counts (at the end, dorodi_wp09_roundtrip): users 82, roles 15, permissions 182, role_permissions 675, staff_profiles 8, setting_definitions 215, settings 0, setting_changes 0, areas 9, rule_sets 5, helplines 9, cms_entries 10, cms_entry_versions 10, message_logs 14, device_sessions 14, audit_logs 57

ROUND TRIP PASSED (items 1 to 7)
```

Read of the numbers:

- Item 1: `migrate:fresh --seed` leaves the reference data only (users 1 = the system actor, roles 15, permissions 182, role_permissions 675, setting_definitions 215, areas 9); `sample:seed` adds 81 users, 82 role rows, 8 staff profiles, 5 published rule sets, 10 CMS versions.
- Item 2: all 14 sample logins sign in by real HTTP (message_logs 14, device_sessions 14).
- Item 3: each journey's rows: settings 0 to 3 (the global levels of `doctor_chat.fee_taka`, `booking.max_days_ahead`, written by the schedule and again by its cancel, which leaves it cleared, and `brand.support_phone`; `brandVersion()` counts the `brand.*` set rows, it has no row of its own), setting_changes 0 to 4 (fee set, scheduled set, its cancel, brand set), rule_sets 5 to 6, helplines 9 to 19 (the new version holds 10), cms_entries 10 to 12 and cms_entry_versions 10 to 13 (CE's page in both languages, two versions of the English one), role_permissions 675 to 676 (the OPS grant). After the cancelled change's instant the page and a fresh `SettingsService` both say 30 (the catalogue default), not 45.
- Item 4: the second `db:seed` changes nothing: areas 9, in coverage 7, the area md5 and the grant md5 equal, Amtali stays "Amtali RT" and off, OPS keeps its grant.
- Item 5: `sample:reset` finishes; what stays is reference data plus what R8 keeps: users 7 (the system actor; ADM, the rule set author; PAT, FAD, CG, the consent records; ML and CE, who wrote rows that outlive the reset, defect 2 below), all locked without roles; settings 3 and setting_changes 4 (append-only), CE's CMS page (2 entries, 3 versions), ML's published helplines version. staff_profiles 8 to 0.
- Item 6a: on the used database eight migrations go down, `009000` refuses (one cancel row), and the eight come up again; the functions keep the WP-09 bodies and every trigger is there.
- Item 6b: all nine go down. `core_settings_money_check()` 4a0a04eb... to **07220d4a...** and `core_rule_sets_guard()` 5b2be439... to **3b9d4f82...**, both equal to the WP-02 bodies; `zz_row_version` triggers: roles 0, cms_entries 0, staff_profiles absent (dropped), areas 1 (the shared base `002100` stays).
- Item 7: the same nine come up (batch 2), both md5 back to the WP-09 values, every trigger back, `sample:seed` runs, all 14 sign in; the end counts equal those after item 2.

### Where the plan's words and the real commands differ

- **`--step=6` is `--step=9`.** WP-09 has eight migrations, not six: `009000` to `009050` as planned, `009060_create_rule_set_contributors_table` (group C, departure C-16) and `009100_create_staff_approvals_table` (FIX-1). WP-07's `2026_12_18_002060_user_row_lock_without_key_lock` (verifier round 4, on `main`) sorts between them, and `migrate:rollback --step` takes the newest names first. `--step=6` would take `009100, 002060, 009060, 009050, 009040, 009030` and leave `009000` to `009020` up: the two replaced functions would keep their WP-09 bodies and `roles` would keep its `zz_row_version` trigger. `--step=9` takes the eight WP-09 migrations and `002060`, and `migrate` brings the same nine back.
- **`sample:reset` before the rollback does not make the rollback possible after real use.** Item 3b writes a `cancel` row; `setting_changes` is append-only and no sample part writes it, so no reset removes that row, and `009000`'s `down()` refuses while it exists, as the plan's Rollback section wants. Item 6 is therefore two parts: 6a runs the rollback on the database item 3 used (eight migrations go down, `009000` refuses with words that name the rebuild, the eight come up again), and 6b does what the refusal says (`migrate:fresh --seed`, `sample:seed`, `sample:reset`, then `migrate:rollback --step=9`: all nine down, the function and trigger checks). Item 7 follows 6b. The plan's Rollback paragraph still says the refusal "says to run `sample:reset` or `migrate:fresh`"; the words now name `migrate:fresh --seed` only (defect 1 below), and that paragraph is the lead's to correct.
- **Sign in as ADM.** Item 2 signs in all 14 sample logins (ADM among them), as WP-07 did; item 3 signs in ADM, ML and CE again for their journeys; item 7 signs in all 14 again.
- **db:seed "coverage, names and admin-made grants unchanged".** The plan lists no admin change before the second `db:seed`, so there would be nothing admin-made to keep. Item 3 therefore also has ADM rename the upazila Amtali (`100409`, a real BBS code, the row the old seeder put back on every run), switch it off, and grant OPS one more permission, each through its page. Item 4 compares counts and an md5 of the relevant columns before and after.
- **"Schedule one and cancel it".** The change is scheduled 75 seconds ahead (the form takes seconds), cancelled at once, and read after its instant twice: the setting's page as ADM, and `SettingsService` in a fresh process.
- **Publish a rule set.** ML copies the active helplines version into a draft, adds one national line, submits, and publishes with a step-up. In sample mode one person may publish (decision 15); the new version says `sample_mode`.
- **Save the brand: the step-up.** ADM's step-up from item 3a was still fresh (10 minutes), so the brand save and the OPS grant went through the route's `step_up` check without asking again; items 3a (ADM) and 3c (ML) show the full ask-confirm-resend flow.

### Defects the round trip found (failing test first, then the fix; the red files are unchanged since their commits)

1. **The `009000` refusal sent to a command that cannot help** (run 1, item 6). After `sample:reset` had just run, `migrate:rollback` refused with "run `php artisan sample:reset` or `migrate:fresh` on a local database first". `sample:reset` never removes a clear or cancel row: `setting_changes` takes no DELETE (WP-02 `setting_changes_append_only`) and no sample part writes it. Red **4267628** (`tests/Feature/Schema/Wp09RollbackWordsTest.php`, 1 failed: the words contain `sample:reset`; output `wp09-scratch/out/S6-red-rollback-words.txt`), fix **3212aa6** (the words: "... and the table is append-only: rebuild a local database with `php artisan migrate:fresh --seed` instead."). The refusal itself is unchanged and right.
2. **`sample:reset` stopped after CE published a page** (run 3, item 5). `Sample reset failed ... violates RESTRICT setting of foreign key constraint "cms_entry_versions_edited_by_foreign"`: the reset deletes the sample logins, and a CMS version that CE wrote through the editor still names CE. R8 already keeps the author of a published rule set (locked, no roles); WP-09's screens let a sample login write three more kinds of rows that a reset never removes. Red **1e6081c** (`tests/Feature/Sample/SampleResetKeepsAuthorsTest.php`, 3 failed on `cms_entry_versions_edited_by_foreign`, `settings_updated_by_foreign`, `rule_set_contributors_user_id_foreign`; output `wp09-scratch/out/S6-red-reset-authors.txt`), fix **6964e39** (`LoginsSample::remove()` also keeps the login that wrote a CMS version, a setting change or the level it wrote, or a rule set contribution; the next seed opens it again). Not added: `staff_profiles` and `staff_approvals` authors, because only the sample ADM can write those and R8 always keeps it.

Helper defects found on the way (not code): the WP-07 `run.sh` printed `exit=$?` after a pipe (the pipe's code); an uncaught exception in a helper ended with exit 0 (Laravel's handler), so a failed item did not stop the run; two column names (`rule_sets.version_no`, the app-config `brand_version`). Each was fixed in the helper.

## Decision 46: the three planted menu violations (step 4)

Run in step 4 by the lead and kept in `H:/WORK/AZMION/wp09-scratch/out/S4-planted-1-anyof-on-can.txt`, `S4-planted-2-single-on-canany.txt` and `S4-planted-3-push-after-list.txt` (source: `H:/WORK/AZMION/wp09-scratch/PROGRESS-S4.md`, line 13: "each plant removed (git checkout), file clean"). Each file holds the planted diff of `resources/js/kit/navigation/admin-nav.ts` and the run of `AdminNavTest` on it. Pasted as kept, with the colour codes, the Container lines, the dot lines and the box-drawing rule lines taken out.

### Planted 1: an any-of item on a route with a plain `can:`

```
PLANTED 1: an any-of item (areas: admin.areas.manage OR foundation.roles.manage) on a route with a plain can: (/admin/areas, can:admin.areas.manage)
diff --git a/apps/server/resources/js/kit/navigation/admin-nav.ts b/apps/server/resources/js/kit/navigation/admin-nav.ts
index fceae6e..1523287 100644
--- a/apps/server/resources/js/kit/navigation/admin-nav.ts
+++ b/apps/server/resources/js/kit/navigation/admin-nav.ts
@@ -142,7 +142,7 @@ export const adminNav: NavNode[] = [
                 key: 'areas',
                 labelKey: 'admin_nav.areas',
                 href: '/admin/areas',
-                permissions: ['admin.areas.manage'],
+                permissions: ['admin.areas.manage', 'foundation.roles.manage'],
             },
             {
                 key: 'helplines',

   FAILED  Tests\Feature\Admin\AdminNavTest > it points every item at a page…
  settings > areas
Failed asserting that 'an item with the keys admin.areas.manage, foundation.roles.manage (any one shows it) needs a route with can_any: of exactly those keys, the route asks can: admin.areas.manage' is null.

  at tests/Feature/Admin/AdminNavTest.php:212
    208▕         foreach ($node['permissions'] as $key) {
    209▕             expect(in_array($key, $catalogue, true))->toBeTrue("{$where}: {$key} is not in the permission catalogue");
    210▕         }
    211▕         // A person who holds only one of the item's keys sees the item. The page must then let that person in.
  ➜ 212▕         expect(AdminNavRules::guardProblem($node['permissions'], AdminNavRules::routeGuard($route)))->toBeNull($where);
    213▕     }
    214▕ });
    215▕
    216▕ it('reads both route guards and says which form it read', function (): void {

  1   tests/Feature/Admin/AdminNavTest.php:212

   FAILED  Tests\Feature\Admin\AdminNavTest > it lists exactly the pages of…
  Failed asserting that two arrays are identical.
           1 => '/admin/areas',
           2 => Array &22 [
               0 => 'admin.areas.manage',
  +            1 => 'foundation.roles.manage',
           ],
       ],
       'helplines' => Array &23 [

  at tests/Feature/Admin/AdminNavTest.php:283
    279▕             $leaves[$node['key']] = [implode(' > ', $path), $node['href'], $node['permissions']];
    280▕         }
    281▕     }
    282▕
  ➜ 283▕     expect($leaves)->toBe(ADMIN_NAV_LEAVES);
    284▕ });
    285▕
    286▕ it('has the first-level groups of CR-15, each ready for items', function (): void {
    287▕     $groups = array_values(array_filter(adminNavTree(), fn (array $node): bool => array_key_exists('children', $node)));

  1   tests/Feature/Admin/AdminNavTest.php:283

  Tests:    2 failed, 40 passed (524 assertions)
  Duration: 10.93s
```

### Planted 2: a single-key item on a route with `can_any:`

```
PLANTED 2: a single-key item (settings-all: settings.edit only) on a route with can_any: (/admin/settings, can_any of six keys)
diff --git a/apps/server/resources/js/kit/navigation/admin-nav.ts b/apps/server/resources/js/kit/navigation/admin-nav.ts
index fceae6e..058759c 100644
--- a/apps/server/resources/js/kit/navigation/admin-nav.ts
+++ b/apps/server/resources/js/kit/navigation/admin-nav.ts
@@ -111,14 +111,7 @@ export const adminNav: NavNode[] = [
                 key: 'settings-all',
                 labelKey: 'admin_nav.settings_all',
                 href: '/admin/settings',
-                permissions: [
-                    'settings.edit',
-                    'settings.edit_clinical',
-                    'settings.edit_medical_lead',
-                    'settings.edit_content',
-                    'admin.settings.read_money',
-                    'admin.settings.read_history',
-                ],
+                permissions: ['settings.edit'],
             },
             {
                 key: 'roles',

   FAILED  Tests\Feature\Admin\AdminNavTest > it points every item at a page…
  settings > settings-all
Failed asserting that 'an item with one key needs a route with can:settings.edit, the route asks can_any: settings.edit, settings.edit_clinical, settings.edit_medical_lead, settings.edit_content, admin.settings.read_money, admin.settings.read_history' is null.

  at tests/Feature/Admin/AdminNavTest.php:212
    208▕         foreach ($node['permissions'] as $key) {
    209▕             expect(in_array($key, $catalogue, true))->toBeTrue("{$where}: {$key} is not in the permission catalogue");
    210▕         }
    211▕         // A person who holds only one of the item's keys sees the item. The page must then let that person in.
  ➜ 212▕         expect(AdminNavRules::guardProblem($node['permissions'], AdminNavRules::routeGuard($route)))->toBeNull($where);
    213▕     }
    214▕ });
    215▕
    216▕ it('reads both route guards and says which form it read', function (): void {

  1   tests/Feature/Admin/AdminNavTest.php:212

   FAILED  Tests\Feature\Admin\AdminNavTest > it lists exactly the pages of…
  Failed asserting that two arrays are identical.
           1 => '/admin/settings',
           2 => Array &14 [
               0 => 'settings.edit',
  -            1 => 'settings.edit_clinical',
  -            2 => 'settings.edit_medical_lead',
  -            3 => 'settings.edit_content',
  -            4 => 'admin.settings.read_money',
  -            5 => 'admin.settings.read_history',
           ],
       ],
       'roles' => Array &15 [

  at tests/Feature/Admin/AdminNavTest.php:283
    279▕             $leaves[$node['key']] = [implode(' > ', $path), $node['href'], $node['permissions']];
    280▕         }
    281▕     }
    282▕
  ➜ 283▕     expect($leaves)->toBe(ADMIN_NAV_LEAVES);
    284▕ });
    285▕
    286▕ it('has the first-level groups of CR-15, each ready for items', function (): void {
    287▕     $groups = array_values(array_filter(adminNavTree(), fn (array $node): bool => array_key_exists('children', $node)));

  1   tests/Feature/Admin/AdminNavTest.php:283

  Tests:    2 failed, 40 passed (498 assertions)
  Duration: 10.96s
```

### Planted 3: an item pushed after the list

```
PLANTED 3: an item pushed after the list
diff --git a/apps/server/resources/js/kit/navigation/admin-nav.ts b/apps/server/resources/js/kit/navigation/admin-nav.ts
index fceae6e..12c3a21 100644
--- a/apps/server/resources/js/kit/navigation/admin-nav.ts
+++ b/apps/server/resources/js/kit/navigation/admin-nav.ts
@@ -178,3 +178,9 @@ export const adminNav: NavNode[] = [
         permissions: ['accounts.security.manage_own'],
     },
 ];
+adminNav.push({
+    key: 'extra',
+    labelKey: 'admin_nav.roles',
+    href: '/admin/roles',
+    permissions: ['foundation.roles.manage'],
+});

   FAILED  Tests\Feature\Admin\AdminNavTest > it has nothing after the list…
  Failed asserting that two arrays are identical.
  -Array &0 []
  +Array &0 [
  +    0 => 'admin-nav.ts has more than white space and line comments after the closing `];` of the list: the list is the last statement of the file',
  +    1 => 'admin-nav.ts names adminNav 2 times: only its `export const adminNav` line may name it, nothing in the file changes the list after it is written',
  +]

  at tests/Feature/Admin/AdminNavTest.php:251
    247▕     'a route with no guard this test can read' => [['settings.edit'], ['form' => null, 'keys' => []]],
    248▕ ]);
    249▕
    250▕ it('has nothing after the list and no second use of the name adminNav (finding E-1)', function (): void {
  ➜ 251▕     expect(AdminNavRules::trailProblems((string) file_get_contents(base_path(ADMIN_NAV_FILE))))->toBe([]);
    252▕ });
    253▕
    254▕ it('refuses code after the list or a second use of the name adminNav (finding E-1)', function (string $tail, string $head): void {
    255▕     $source = (string) file_get_contents(base_path(ADMIN_NAV_FILE));

  1   tests/Feature/Admin/AdminNavTest.php:251

   FAILED  Tests\Feature\Admin\AdminNavTest > it allows white space and line…
  Failed asserting that two arrays are identical.
  -Array &0 []
  +Array &0 [
  +    0 => 'admin-nav.ts has more than white space and line comments after the closing `];` of the list: the list is the last statement of the file',
  +    1 => 'admin-nav.ts names adminNav 2 times: only its `export const adminNav` line may name it, nothing in the file changes the list after it is written',
  +]

  at tests/Feature/Admin/AdminNavTest.php:272
    268▕
    269▕ it('allows white space and line comments after the list', function (): void {
    270▕     $source = (string) file_get_contents(base_path(ADMIN_NAV_FILE));
    271▕
  ➜ 272▕     expect(AdminNavRules::trailProblems($source."\n// the end of the menu\n\n"))->toBe([]);
    273▕ });
    274▕
    275▕ it('lists exactly the pages of the work packages built so far, in menu order', function (): void {
    276▕     $leaves = [];

  1   tests/Feature/Admin/AdminNavTest.php:272

  Tests:    2 failed, 40 passed (543 assertions)
  Duration: 10.93s
```

### Planted 4 (step 7): an item pushed after the list with a weaker key than its route

The plan's third shape is "an item pushed after the list with a weaker key than its route". The step 4 plant above pushed an item with the same key its route asks (`/admin/roles`, `foundation.roles.manage`), so step 7 planted the exact shape once more, in the working tree only, while no other run read the tree: an item for `/admin/roles` with `accounts.security.manage_own`, a key every staff login holds. Script `H:/WORK/AZMION/wp09-scratch/s7p_plant4.sh` (it stops unless the menu file is clean, plants, runs `AdminNavTest` on `dorodi_test_wp09_content`, then `git checkout -- apps/server/resources/js/kit/navigation/admin-nav.ts` and shows `git status`). Output `out/S7P-planted-4-push-weaker-key.txt`, pasted as kept (colour codes, Container lines, dot lines and rule lines taken out):

```
PLANTED 4: an item pushed after the list with a weaker key than its route (/admin/roles asks can:foundation.roles.manage; the pushed item asks accounts.security.manage_own)
diff --git a/apps/server/resources/js/kit/navigation/admin-nav.ts b/apps/server/resources/js/kit/navigation/admin-nav.ts
index fceae6e..c571410 100644
--- a/apps/server/resources/js/kit/navigation/admin-nav.ts
+++ b/apps/server/resources/js/kit/navigation/admin-nav.ts
@@ -178,3 +178,9 @@ export const adminNav: NavNode[] = [
         permissions: ['accounts.security.manage_own'],
     },
 ];
+adminNav.push({
+    key: 'extra',
+    labelKey: 'admin_nav.roles',
+    href: '/admin/roles',
+    permissions: ['accounts.security.manage_own'],
+});

   FAILED  Tests\Feature\Admin\AdminNavTest > it has nothing after the list and no second use of the name adminNav (finding E-1)
  Failed asserting that two arrays are identical.
  -Array &0 []
  +Array &0 [
  +    0 => 'admin-nav.ts has more than white space and line comments after the closing `];` of the list: the list is the last statement of the file',
  +    1 => 'admin-nav.ts names adminNav 2 times: only its `export const adminNav` line may name it, nothing in the file changes the list after it is written',
  +]

  at tests/Feature/Admin/AdminNavTest.php:251
    247▕     'a route with no guard this test can read' => [['settings.edit'], ['form' => null, 'keys' => []]],
    248▕ ]);
    249▕
    250▕ it('has nothing after the list and no second use of the name adminNav (finding E-1)', function (): void {
  ➜ 251▕     expect(AdminNavRules::trailProblems((string) file_get_contents(base_path(ADMIN_NAV_FILE))))->toBe([]);
    252▕ });
    253▕
    254▕ it('refuses code after the list or a second use of the name adminNav (finding E-1)', function (string $tail, string $head): void {
    255▕     $source = (string) file_get_contents(base_path(ADMIN_NAV_FILE));

  1   tests/Feature/Admin/AdminNavTest.php:251

   FAILED  Tests\Feature\Admin\AdminNavTest > it allows white space and line comments after the list
  Failed asserting that two arrays are identical.
  -Array &0 []
  +Array &0 [
  +    0 => 'admin-nav.ts has more than white space and line comments after the closing `];` of the list: the list is the last statement of the file',
  +    1 => 'admin-nav.ts names adminNav 2 times: only its `export const adminNav` line may name it, nothing in the file changes the list after it is written',
  +]

  at tests/Feature/Admin/AdminNavTest.php:272
    268▕
    269▕ it('allows white space and line comments after the list', function (): void {
    270▕     $source = (string) file_get_contents(base_path(ADMIN_NAV_FILE));
    271▕
  ➜ 272▕     expect(AdminNavRules::trailProblems($source."\n// the end of the menu\n\n"))->toBe([]);
    273▕ });
    274▕
    275▕ it('lists exactly the pages of the work packages built so far, in menu order', function (): void {
    276▕     $leaves = [];

  1   tests/Feature/Admin/AdminNavTest.php:272

  Tests:    2 failed, 40 passed (543 assertions)
  Duration: 16.12s

== git checkout -- apps/server/resources/js/kit/navigation/admin-nav.ts
== git status --porcelain -- apps/server/resources/js/kit/navigation/admin-nav.ts (empty = clean)
== git status --porcelain (the whole tree; only verify-WP-09.md, which step 7 is writing, may show)
 M sdlc/0001-health-app-build/verify-WP-09.md
== git status -sb
## wp/09-admin-core...origin/wp/09-admin-core
 M sdlc/0001-health-app-build/verify-WP-09.md
```

Proves: the E-1 rule refuses the push whatever key the pushed item names (2 failed, and the run ended with exit 1, as a planted violation must; the list itself is unchanged, so the other 40 menu cases still pass); after the checkout the menu file is clean and nothing planted was committed.

## Full PHP suite, serial (step 7)

Command: `<run dorodi_test_wp09_access>` `php artisan test --compact` (no `--parallel`; `out/S7P-serial.txt`). The parallel number is the gate's ("Checks run": 5932 passed, 12 processes).

```
[ledger] raw unbalanced entry, COMMIT refused with: SQLSTATE[23514]: Check violation: 7 ERROR:  journal entry 01a295fd-a8a4-7fae-996c-175658b86104 is unbalanced: debit 500 <> credit 499
CONTEXT:  PL/pgSQL function ledger_assert_entry_balanced(uuid) line 23 at RAISE
SQL statement "SELECT ledger_assert_entry_balanced(NEW.id)"
PL/pgSQL function journal_entries_check_balanced() line 3 at PERFORM
[ledger] parallel: 6 workers, 360 entries committed, deadlocks 0, balances {"bank":521732,"clearing":204214,"wallet":674022,"revenue":410750,"coupon":358826}
  sign-in matrix: 160 cells in 17.2 s

  Tests:    5932 passed (82888 assertions)
  Duration: 3518.15s
```

The `[ledger]` lines and the sign-in matrix line are printed by passing tests (the ledger tests report the unbalanced entry the database refused and their parallel run; `SignInFlowMatrixTest` its cells); nothing failed.

Proves: the whole PHP suite passes serially as well, 5932 passed (82888 assertions) in 3518.15s, the same test count as the gate's parallel run (5932 passed): the suite passes in one process as it does split over 12. The assertion count is 82888 here against 82882 in the gate; the difference was not looked into (the tests are the same 5932, every one passed in both).

## Gate failure and the race-test order fix (step 7)

gate-wave10 on f9f11c2 (`H:/WORK/AZMION/wp09-scratch/gate-wave10.log`, exit file `GATE_EXIT=1`) failed one test of the parallel PHP run. Output kept in `H:/WORK/AZMION/wp09-scratch/out/S7-gate10-failure.txt`, pasted as kept (colour codes, dot lines and the box-drawing rule taken out):

```
   FAILED  Tests\Feature\Schema\Concurrency\Wp09RaceTest > `Cms` → it never…
  Failed asserting that two arrays are identical.
   Array &0 [
  -    0 => 'delete ok',
  -    1 => 'publish refused',
  +    0 => 'delete refused',
  +    1 => 'publish ok',
   ]

  at tests/Feature/Schema/Concurrency/Wp09RaceTest.php:1438
    1434▕             $deleted = $check->table('files')->where('id', $ids['file'])->value('deleted_at');
    1435▕             DB::purge('wp09_cms_race_check');
    1436▕
    1437▕             $expected = $first === 'publish' ? ['delete refused', 'publish ok'] : ['delete ok', 'publish refused'];
  ➜ 1438▕             expect($results)->toBe($expected)
    1439▕                 ->and($published !== null && $deleted !== null)->toBeFalse();
    1440▕         } finally {
    1441▕             CommittedChild::cleanUp($marker, $cacheDir);
    1442▕         }

  1   tests/Feature/Schema/Concurrency/Wp09RaceTest.php:1438

  Tests:    1 failed, 5931 passed (82881 assertions)
  Duration: 768.13s

  Parallel: 12 processes

FAILED: PHP tests (Pest, parallel) (exit 1)
```

What it was: in `Wp09RaceTest`, Cms, "never lets a publish naming a picture and the delete of that picture both pass", the case where the delete goes first lost its turn order under 12 processes: the publish reached its locks first, so the results came back as `delete refused, publish ok` where the test expects `delete ok, publish refused`. The rule the test is about held: exactly one of the two passed, never both. The cause was the test's start order: the side meant to go second started after a fixed head start of 150 ms (`usleep(150_000)`), which a loaded machine can lose.

The fix, in tests only (read with `git show`, not run again here):

- **937345f** (`test (step 7, flake)`): NEW `tests/Support/RaceTurn.php` (48 lines: `path()` a temp file name, `signal()` writes it, `await()` waits for it with a 10 s timeout, `cleanUp()` removes it). In `Wp09RaceTest.php` (+31 -16) the three ordered races take it: Settings "refuses the override of a target deleted first ...", Content "refuses the override of an area DeleteArea removed first ...", and Cms "never lets a publish naming a picture and the delete of that picture both pass". The side that goes first calls `RaceTurn::signal()` once its write is done inside its still-open transaction (so its locks are held from then on); the other side calls `RaceTurn::await()` instead of `usleep(150_000)`; each test removes the file in its `finally`. Every assertion unchanged, both orders, both isolation levels. Commit message: "Independent review: all four hunks CONFIRMED, cleanup order nit applied."
- **9822a13** (`test (step 7, flake, the independent reviewer's proposal)`): the Content race "lets a coverage save wait for, or retry after, a partner write naming that upazila; both commit" takes the same order (+7 -3): the partner write signals inside its open transaction and the coverage save waits for it, so the coverage save always meets the held partner lock and waits or retries as the title says. Assertions unchanged.

Runs after the fix (lead, before gate-wave11), as kept:

`H:/WORK/AZMION/wp09-scratch/out/S7-flake-parallel.txt` (the race file with `--parallel --processes=8`, three times):

```
== parallel run 1
  Tests:    50 passed (116 assertions)
  Duration: 56.79s
== parallel run 2
  Tests:    50 passed (116 assertions)
  Duration: 56.03s
== parallel run 3
  Tests:    50 passed (116 assertions)
  Duration: 55.84s
```

`H:/WORK/AZMION/wp09-scratch/out/S7-flake-serial.txt` (the three ordered tests serially, five times):

```
== filtered serial run 1
  Tests:    16 passed (32 assertions)
  Duration: 25.73s
== filtered serial run 2
  Tests:    16 passed (32 assertions)
  Duration: 25.77s
== filtered serial run 3
  Tests:    16 passed (32 assertions)
  Duration: 26.00s
== filtered serial run 4
  Tests:    16 passed (32 assertions)
  Duration: 25.61s
== filtered serial run 5
  Tests:    16 passed (32 assertions)
  Duration: 25.86s
```

Then gate-wave11 on 9822a13: green, `Tests: 5932 passed (82882 assertions)`, `Duration: 764.03s`, `Parallel: 12 processes`, `ALL CHECKS PASSED`, `GATE_EXIT=0` ("Checks run" above). In step 7 the race file passed again on `dorodi_test_wp09_race` (block 4, 50 passed) and inside the serial suite below.

## Step 7 departures (proof writer)

Logged as they were made in `H:/WORK/AZMION/wp09-scratch/PROGRESS-S7P.md`.

- S7-1: Pest's `--compact` prints only dots for passing tests, so where a block needs names, the same command ran once more without `--compact` and with `env COLUMNS=...` (the names are not cut). Each such run is named in its block, with its own output file.
- S7-2: one more planted violation ("Planted 4" above): the step 4 push used the same key as its route, the plan says a weaker key. Planted in the working tree only, while no other run read the tree, then checked out.
- S7-3: the counts of block 13 were read on `dorodi_test_wp09_content` after `migrate:fresh --seed` and `sample:seed`, as the brief says, with the cache, queue, session, broadcast and mail kept inside the container (the reason of S6-1: the dev env points them at the shared Valkey, Reverb and Mailpit). The first read stopped on a wrong column name in the read script itself (`sensitive` for `is_sensitive`); fixed in the script and read again, the output above is the second read. No app code is involved.
- S7-4: the Screens commands (`pnpm test`, `pnpm test:browser`) were run again on 9822a13, not only read from the gate, because the bullet names them; the numbers equal the gate's.
- S7-5: group B's Foundation files by name (block 6) ran after the serial suite, which used the same database `dorodi_test_wp09_access`; the two never ran at the same time.

## Known limits and carried items

From the plan's carried lists (departures steps 4 to 6) and the lead's brief for step 7. None of them blocks the merge.

- **D1** (owner's round, 21 Dec): the sidebar shows "Staff" instead of the role name; after merge, on `main`, after WP-08 and WP-09 both merge.
- **D2**: Core server words into Bangla (settings problems, CSV import, field names; departure S5-1); after merge, on `main`, one pass before launch. Carried with it: `ValueView` still shows `int_list` chips and the numbers of a named map in Latin digits in bn digit mode; they change in the D2 pass.
- **D6**: the older words ভূমিকা / কর্মী outside WP-09 to দায়িত্ব / স্টাফ (departure S5-4); after merge, on `main`, with the D2 pass.
- The kit gallery (`/dev/ui-kit`) has no `FilePicker` row (the picker of D3 is tested in the pages that use it, jsdom `pages/admin/file-fields.test.tsx`, and its focus ring was checked once in Chromium in the step 5 follow-ups).
- `FileStore::storeGenerated()` names its parameter `createdBy` but writes `uploaded_by`; rename it to `uploadedBy` after merge, so the next test writer does not make the mistake of review E, R-2 (`H:/WORK/AZMION/wp09-scratch/review-E/REPORT.md`).
- An expression index on `coalesce(live_at)` for the post list (its sort): for WP-10, or when posts reach the thousands, whichever comes first (departures step 4, "Later, not now").
- Deploy note: run `SettingDefinitionSeeder` at the WP-09 deploy (the new and changed catalogue rows, `rate_limits.media` and the changes of decision 52, reach an existing database through it).
- CI green on the PR: open (block 1).

## Verifier rounds

### Round 1 (21 Dec, head 11eedb6, code head 9822a13): NOT VERIFIED

Fresh-context verifier; full report `H:/WORK/AZMION/wp09-scratch/verify-r1/REPORT.md` (scripts in `verify-r1/scripts/`, outputs in `verify-r1/out/`). Its scratch database `dorodi_wp09_verify_r1` was dropped and the worktree was clean after it.

- **R1-H1 (HIGH):** one admin took over another admin's account alone by locking it first. "Is the target an admin" was asked as "holds ADM AND the account is active", so a locked admin counted as no admin: lock B, change B's number (no `staff_approvals` row), unlock B, and the new number's holder reached B's set-PIN gate. Run by real HTTP on the scratch database (part F of `verify-r1/out/stepup.txt`); the control run with B active made a pending approval. Breaks decision 54, the Risks line on account takeover and FIX-1. Fixed test-first: red c9e108b (`LockedAdminApprovalTest`, 10 cases: 8 failed, 2 pins passed), fix 8c79df0 (`StaffApprovals::needsSecondAdmin()` for every target check, ADM held whatever the status; `StaffApprovals::isActiveAdmin()` for the actor, the approver and the last-admin rule; the private copies removed). Departure in plan-WP-09 "Departures during the build, verifier round 1".
- **R1-L1 (LOW):** the invite sent nothing to the email given (decision 36). Built: red 99e1043 (`InviteStaffEmailTest`, 7 cases), fix 27879cc (`StaffTexts::mailAfterCommit()` through the Notifier's email channel, the SMS words exactly; `NotificationTemplateSeeder::STAFF_MAIL` adds `staff.invite`; deploy runs the seeder). One red assertion was wrong (V1F-1: `\d{4,6}` matched the port of the sign-in link, not a code); an independent reviewer CONFIRMED the change to `\d{6}` (every phone code and PIN is exactly 6 digits: `PinPolicy::LENGTH`, `OtpHasher`, the `^\d{6}$` requests; no setting changes it; a port has at most 5 digits) and it was applied alone as e141119.
- **R1-L2 (LOW):** `users.is_sample` can change under an existing staff profile, after which the `SAMPLE-` rule of the BMDC number is not held (raw SQL only; no app path writes `is_sample`). Lead's decision: carried to WP-07b (the users table).
- **Second takeover path, waiting for Joy:** decision 37 gives ADM with no second approver, so one admin can remove ADM from C, change C's number at once (C is no admin then), and give ADM back after the new holder enrols (part G of `verify-r1/out/extra.txt`). Every step leaves audit rows, an SMS to the old number and a notice to every admin. A plan-level choice, asked of Joy on 21 Dec with three options; the fix of R1-H1 keeps the target question in one method so a change is one place.
- Checked and held (the verifier's own runs): Proof bullets 2 to 10 with the same counts as above; the neighbour suites (Accounts, Sample, routes, UI 286; Schema 2198; Unit and Core 1495); the three spec yardsticks; ADM 83 grants equal the matrix; 10 logins over 32 admin pages by real HTTP; step-up refused on 15 STEP writes with none, a stale one and one from another device; raw SQL against every new guard; rollback `--step=9` and migrate again with the two replaced functions back to their WP-02 bodies (md5). The 6 more assertions of the serial run: judged not to matter (same 5932 tests; assertion totals move with branchy asserts).

Gate after round 1 (gate-wave12, code head e141119, `H:/WORK/AZMION/wp09-scratch/gate-wave12.log`):

```
161 tables, 1384 columns: apps\server\tests\Schema\spec02-columns.json matches spec/02
196 spec rows, 209 keys: apps\server\tests\Schema\spec08-settings.json matches spec/08
16 modules, 172 spec rows: apps\server\tests\Schema\spec03-permissions.json matches spec/03
 Test Files  128 passed (128)      Tests  1131 passed (1131)
 Test Files  11 passed (11)        Tests  487 passed (487)
    PASS   ........................................................ 1283 files
 [OK] No errors
  Parallel: 12 processes
  Tests:    5949 passed (83039 assertions)
  Duration: 491.10s
ALL CHECKS PASSED
GATE_EXIT=0
```

### Round 2 (21 Dec, head 1fee4d3, code head e141119): VERIFIED, two LOWs

Fresh-context verifier; full report `H:/WORK/AZMION/wp09-scratch/verify-r2/REPORT.md` (scripts in `verify-r2/scripts/`, outputs in `verify-r2/out/`). Its scratch database `dorodi_wp09_verify_r2` was dropped and the worktree was clean after it. The round 1 HIGH (R1-H1) is fixed and holds by real HTTP.

- **R2-L1 (LOW):** AD-08 offered the staff roles on a partner account, and saving one answered 500 (the `user_roles_kind_guard` trigger caught it; nothing was written). Fixed test-first: red 8366985 (`PartnerAccountRolesTest`, `show-partner-roles.test.tsx`), fix 01b4bda (`SetStaffRoles` refuses a non-staff target, 403 `role_managed_by_partners`; the page closes roles on a partner account with the reason `partner_account` and a note).
- **R2-L2 (LOW):** a settings save or preview with `scope` sent as an array answered 500 (`SettingValueRequest` cast it to a string after the `string` rule failed). Fixed test-first: red d37b345 (`SettingFieldShapeTest`), fix 805083a (scope is read only when it is a string).
- **P2, sent to Joy:** a second admin made by one admin alone (decision 37 gave ADM with no second approver) could approve that admin's own requests. Joy chose **decision B** (below).
- **The round 1 second takeover path (remove ADM, change the number, give ADM back):** Joy chose **decision A** (below).

### Owner decisions A and B, and the cooling rule (21 Dec)

- **Decision A (Joy, 21 Dec):** a phone change or second-step reset of an account that EVER held ADM (a grant row active or revoked) needs a second admin. Red 520ddda (`FormerAdminApprovalTest`, 8), fix ec656e4 (`needsSecondAdmin` = any ADM grant; `holdsAdm()` public; the admin rows are locked only when the target holds ADM now; `spend()` answers `approval_stale` only for a target that never held ADM). One existing test (StaffApprovalTest, revoke then approve) pinned the old behaviour; an independent reviewer CONFIRMED WITH CHANGE and the replacement was applied alone as b792324.
- **Decision B (Joy, 21 Dec):** a roles save that adds ADM or a role holding `foundation.roles.manage` waits for a second usable admin whenever one exists besides the actor and the target; a company with one usable admin grants alone. Red 9b65b36 (`AdminGrantApprovalTest` 13, `ApprovalStaleTest` 2, `AdminGrantSideDoorsTest` 4, `AdminGrantApprovalRaceTest` 2 x 2 isolation levels, `StaffApprovalsRoleGrantMigrationTest` 3, `roles-grant-approval.test.tsx` 6), fix eb5af2c, docs 7b810f1. New reversible migration 009110 (`role_codes`, the third action `staff_roles_admin_grant`); Rollback now `--step=9` (own batch) or `--step=10` (built in one go). Side doors: the role editor (ProtectedPermissions freezes `foundation.roles.manage`) and the invite (`role_needs_enrolment`) were already shut, pinned; the puppet path of P2 is proven shut end to end.
- **Cooling rule (lead's decision under B, after an automated security review):** the sole-admin exception rested on a count one admin can lower alone (lock the other admin, or take their ADM away, then grant alone and undo). A sole admin who did either within `auth.admin_grant_cooldown_hours` (new setting, int, default 72, 24 to 720, step-up) answers 409 `admin_grant_cooling`. Facts come only from the append-only audit trail through the new `Core\Audit\AuditActorReader`. Red 745350c (`AdminGrantCoolingTest`), fix 188601e, docs a9eefd4. Other paths that could knock out an admin were checked and found shut (an admin's second-step reset needs a second admin; ReopenInvite refuses ADM holders; DisableTwoStep is self-only; no app path closes or erases an account).
- Held test edits after B, independently reviewed (RV2B, `H:/WORK/AZMION/wp09-scratch/review-V2B/REPORT.md`): the catalogue count 76 to 77 CONFIRMED and applied as eb48996; the race-file cleanup leak (audit ids from the frozen clock sorted below the real-clock marker; also in five older race files) fixed with the reviewer's confirmed change as e828b89 (plan-WP-09 "V2B-7 outcome").

Gate after decisions A and B (gate-wave13, code head e828b89, `H:/WORK/AZMION/wp09-scratch/gate-wave13.log`):

```
161 tables, 1384 columns: apps\server\tests\Schema\spec02-columns.json matches spec/02
196 spec rows, 209 keys: apps\server\tests\Schema\spec08-settings.json matches spec/08
16 modules, 172 spec rows: apps\server\tests\Schema\spec03-permissions.json matches spec/03
 Test Files  130 passed (130)      Tests  1140 passed (1140)
 Test Files  11 passed (11)        Tests  487 passed (487)
    PASS   ........................................................ 1295 files
 [OK] No errors
  Parallel: 12 processes
  Tests:    6012 passed (83599 assertions)
  Duration: 409.05s
ALL CHECKS PASSED
GATE_EXIT=0
```

### Round 3 (21 Dec, head d5dd47c, code head e828b89): VERIFIED, two LOWs

Fresh-context verifier; full report `H:/WORK/AZMION/wp09-scratch/verify-r3/REPORT.md` (scripts in `verify-r3/scripts/`, outputs in `verify-r3/out/`). Its scratch database `dorodi_wp09_verify_r3` was dropped and the worktree was clean after it. Decisions A and B and the cooling rule held by real HTTP, raw SQL and the tests: revoke-first, lock-first and former-and-locked targets only open a request; the requester, a non-admin, no step-up, a stale step-up and a step-up from another device cannot approve a grant; the role editor, copy and invite side doors stay shut; two saves racing and two approvals racing give one grant; the cooling rule refuses after a lock or a removal of ADM and its window follows the setting at 24, 72 and 720 hours; migration 009110 holds against raw SQL and both rollback counts work.

- **R3-L1 (LOW):** a role grant request still ran after its requester was locked (the phone change and reset requests of a locked requester were refused). Fixed test-first: red eecc0ca (`LockedRequesterApprovalTest`, 7), fix 9744e31 (the approval path of a grant asks `isActiveAdmin` of the requester under its locks, before any write: 403, the request stays pending and unchanged, as the phone path), order fix 3548cda (ChangeStaffPhone asks its actor check where ResetSecondStep asked it, after `last_admin` and `phone_in_use`; departure V3F-3). Each refusal now names its action in bn and en (three `admin_access.forbidden.*_needs_active_admin` keys).
- **R3-L2 (LOW):** ReopenInvite refused only a current ADM holder, so one admin could remove ADM and then reopen a former admin's enrolment window alone. Fixed test-first: red c827316 (`ReopenInviteFormerAdminTest`, 5), fix 1483a70 (ReopenInvite asks `needsSecondAdmin()`, 409 `not_an_open_invite`, nothing written; the staff page closes the action on the same question).
- Docs 2acba18 and 28bdfe7 (plan-WP-09 "Departures during the build, verifier round 3"). Known and carried: R1-L2 and raw SQL deleting `user_roles` rows or truncating `staff_approvals` (WP-07b).

Narrow fresh-context check of the two fixes (head 28bdfe7, report `H:/WORK/AZMION/wp09-scratch/verify-r3c/REPORT.md`, scratch database `dorodi_wp09_verify_r3c` dropped): **R3-L1 CLOSED, R3-L2 CLOSED**, nothing near them broken (the five approval test files 46 passed, the race file's Access part 12, Foundation 1014, Admin 479, staff page jsdom 44; the V3F-3 race case 5 of 5). The new order reveals less than before, not more. One new LOW, words only, carried to the follow-up branch after the merge: **R3C-L1**, when the requester lost ADM (not a lock) before the approval, the refusal is still correct (403, nothing written) but shows the English-only sentence of `AccessGuard::check` instead of the new words (the phone approval showed the same sentence before; not a regression).

Gate after round 3 fixes (gate-wave14, code head 28bdfe7, `H:/WORK/AZMION/wp09-scratch/gate-wave14.log`):

```
161 tables, 1384 columns: apps\server\tests\Schema\spec02-columns.json matches spec/02
196 spec rows, 209 keys: apps\server\tests\Schema\spec08-settings.json matches spec/08
16 modules, 172 spec rows: apps\server\tests\Schema\spec03-permissions.json matches spec/03
 Test Files  130 passed (130)      Tests  1140 passed (1140)
 Test Files  11 passed (11)        Tests  487 passed (487)
    PASS   ........................................................ 1297 files
 [OK] No errors
  Parallel: 12 processes
  Tests:    6024 passed (83792 assertions)
  Duration: 410.44s
ALL CHECKS PASSED
GATE_EXIT=0
```

## After WP-09: no staff role without a phone number (30 Dec, branch `wp/foundation-staff-number`)

Where two people are needed, `users_same_person` tells by the phone number that two logins are one human. A staff login without a number was therefore never recognised.

- `GrantRole` is the only place in the code that gives a role; it refuses a staff role for a login without a number (`staff_without_number`, 422). It reads the row under the lock.
- Only `TombstoneLogin` takes a number away, and it ends every role first. `StaffNumberTest` holds it to that.
- `StaffWithoutNumberJob`, daily at 08:10: every admin gets one notice a day for each active staff login that holds a staff role and has no number, also for logins that are older than this rule.
- `users_same_person` is unchanged on purpose: a deleted payer has no number, and a refund to them must stay possible.
- **Open:** until an admin acts on the notice, such an old login keeps its rights.
- **No index of its own:** the daily question reads the table of logins once, at 08:10. With very many logins a small partial index on staff logins without a number would answer it.
- **What ran, 30 Dec, on main 3dd708b74:** roles, staff pages, notices, jobs 272 passed (`W12B-bg`), the races of the role giver 18 (`W12B-brace`), `StaffNumberTest` red before the code (`W12B-bred`, 4 of 6) and green after the last edit (`W12B-bg2`, 6), Larastan whole 0 (`W12B-bstan2`). The whole set runs on GitHub.
