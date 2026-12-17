# Verify: WP-07 Sign-in and security (codes, PIN, two-step, sessions, tokens, permissions, sign-up consent, phone move, notices)

- Change folder: `sdlc/0001-health-app-build/`. Reads plan-WP-07.md: accepted plan at 4d748b2; the owner decisions O1 to O3 were recorded at the start of the build; the departures are in "Departures during the build" (B1 to B11, B-A1 to B-A5, B-B1 to B-B5, D1, C1 to C13, B-L1 to B-L6).
- Branch checked: `wp/07-sign-in-security`, worktree `H:/WORK/AZMION/healthcare-app-wp07`. The gate ran on code head **eeb2681**. This file is in the commit after it. Not pushed; the PR to `main` comes after the verifier.
- Checked on Joy's PC on 14 Dec 2026. PHP ran only in one-off containers of this worktree (`run --rm --no-deps`, its own vendor volume `dorodi_vendor_wp07`, test DBs `dorodi_test_wp07*`), never in the shared `app` container.
- Built by the lead and five parallel groups: A codes, B factors, D permissions, E screens, C flows. Then two step-4 builders worked alongside the lead: pages and log scan, then screenshots. The lead reviewed every group's report and resolved the shared files.

## Checks run (literal output)

| Check | Command | Expected | Result |
|---|---|---|---|
| All checks, one command | `pwsh -NoProfile -File scripts/check.ps1 -ServerPath H:/WORK/AZMION/healthcare-app-wp07 -EnvFile H:/WORK/AZMION/healthcare-app-2026-12-03/infra/local/.env -TestDatabase dorodi_test_wp07` | exit 0 | `ALL CHECKS PASSED`, `GATE_EXIT=0` (on eeb2681) |
| Yardstick spec/02 | `scripts/spec-columns.py --check` | match | `161 tables, 1384 columns: ... spec02-columns.json matches spec/02` |
| Yardstick spec/08 | `scripts/spec-settings.py --check` | match | `196 spec rows, 209 keys: ... spec08-settings.json matches spec/08` |
| Yardstick spec/03 (new in WP-07, also in CI) | `scripts/spec-permissions.py --check` | match | `16 modules, 172 spec rows: ... spec03-permissions.json matches spec/03` |
| JS format | `pnpm check:fmt` | clean | `Finished in 1140ms on 286 files using 4 threads.` |
| JS lint, types | `pnpm check:lint`, `pnpm types:check` | clean | exit 0 |
| JS tests (jsdom) | `pnpm test` | all pass | `Test Files 67 passed (67)`, `Tests 645 passed (645)` |
| JS browser tests (Chromium) | `pnpm test:browser` | all pass | `Test Files 7 passed (7)`, `Tests 222 passed (222)` |
| Production build | `pnpm build` | succeeds | exit 0 |
| PHP style | `vendor/bin/pint --test` | clean | `PASS ... 948 files` |
| Static analysis | Larastan level 7 | 0 errors | `[OK] No errors` |
| No sample data in production autoload | `scripts/no-dev-autoload.sh` | OK | `OK: composer dump-autoload --no-dev has no Database\Sample; the dev autoloader has it.` |
| PHP tests, PostgreSQL 18, parallel | `php artisan test --parallel` | all pass | **`Tests: 3993 passed (31410 assertions)`** (WP-06 ended at 2,210) |
| CI (GitHub) | `ci` workflow on the PR | green | CI_RESULT |

Earlier gate points on the way (literal summary lines):

- Step 0 (WP-06 head e60fe9b merged in a193358): `3246 passed, 1 failed`. The failure was `SettingsReadInCodeTest`, because WP-06 now reads 8 keys; fixed in cc9720c.
- After wave 1 (A, B, D, E): `Tests: 3790 passed (29471 assertions)`, 411.5 s.
- After group C, on `dorodi_test_wp07_race`: `Tests: 3950 passed (30616 assertions)`.
- After the step-4 builders: `1 failed, 3991 passed (31383 assertions)`. The failure was the enrol-gate bug the page wiring test found, fixed in 9d380fd (B-L5).

## Proof items from the plan

- **Sign-in matrix** (`SignInFlowMatrixTest`, decision 26, R10, R11): 23 tests, 160 role x surface x two-step x device cells through the real routes, web and API, in about 11 s.
- **Races on two real connections at READ COMMITTED and REPEATABLE READ:**
  - `FactorsRaceTest` 14: PIN lock count, TOTP step replay, recovery code used once, two-step disable vs role grant.
  - The code and ticket races in group A's files: code consumed once, attempts never past the limit, ticket consumed once.
  - `FlowsRaceTest` 8. It found a real bug: two admins locking each other at once left no active admin. Fixed (C4): `LockAccount` takes the row locks of every ADM in id order.
- **Step-up inside SettingsService** (decision 31): `SettingsStepUpEnforcementTest` 9 tests with 1051 assertions: 62 step-up rows, 151 others, 213 total. A web request calling `asSystem()` throws.
- **Permissions:** `PermissionCatalogueTest` 15, `PermissionGateTest` 36, `RouteCoverageTest` 3 (every route has its middleware; the public list names `gates/set-pin` and `gates/consent`), log allow-list 13.
- **Page wiring** (step 4, `AuthPagesWiringTest`, 23 tests): every WP-07 Inertia page through its real route. It checks the component name, that the page file exists, and that the prop keys, nested keys included, equal `resources/js/types/auth-pages.d.ts`.
- **Log scan** (decision 40, `LogScanTest`, 6 tests): the real journeys run on the real file channel. They cover web code + PIN on each surface, a wrong code, a wrong PIN, forgot-PIN, step-up, the phone move and its freeze link, sign-out, API sign-in on both apps, and the token used and then refused after logout. No phone in any written form, PIN, code, ticket, bearer token or trust token appears in the log. A planted ticket was caught. Expected refusals are never reported (B-L6).
- **Architecture** (`RulesTest`, R9, R10):
  - Only `SignInFlow` signs in and issues tokens. `StepUp` may regenerate the session and `SignOut` signs out.
  - No `Hash::make`, `password_hash`, `bcrypt` or `crypt` outside `PinHasher` and the sample data.
  - Foundation never uses Accounts.
  - Each rule was proven by a planted violation that made it fail, then removed.
- **Dev code screen never in production:**
  - `MessageLogRouteTest`: 404 with env production, with sample mode off, and when the controller lock fails.
  - `SmsSenderTest`: the production binding answers 503 `sms_unavailable` and writes no row.
- **Security review findings 1 to 5:** each was fixed test-first: a failing-test commit, then a fix commit that touches no test file.
  - Findings 1 to 3 (B-A2 to B-A4; B-A5 per-IP members): cross-surface code use, and the ticket and phone limiter keys.
  - Finding 4 (B-L1): one typed, fail-closed read of `rate_limits.*`; `SecondStepLimitTest` 11.
  - Finding 5 (B-L2): `FreshnessFailClosedTest` 7.
    - A token issued idle-window+1 day ago and never used is refused and deleted. One just inside the window passes.
    - A token is refused when it has no readable time or no `expires_at`.
    - The step-up window, the web idle limit and the set-PIN window already failed closed on a null time; each now has a test.
- **R7 notice** (B-L4, `EnrolWindowNoticeTest` 5): every use of an admin-opened window tells every active admin. No window means no notice; a rollback means no notice.
- **Sample logins** (decision 41, B-L3, `SampleDataTest` 26): all 14 logins sign in through the real web flow. They reset after signing in, seed again, and sign in again.

## Round trip (step 6, scratch DB `dorodi_wp07_roundtrip`, never the dev DB)

Script: `apps/server/storage/app/private/roundtrip/run.sh` (git-ignored). Each sign-in is real HTTP on `php -S` (code from the message log, then the sample PIN). Phones are masked; the PIN and the codes are never printed.

```
=== 1 migrate:fresh --seed            exit=0
=== 2 sample:seed
=== 3 sign in the 14 logins (real HTTP)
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
scratch DB dorodi_wp07_roundtrip: message_logs 14, device_sessions 14
=== 4 sample:reset
=== 5 migrate:rollback --step=6
  2026_12_15_002050_add_otp_codes_audience ....................... 7.38ms DONE
  2026_12_15_002040_create_two_step_role_guard ................... 6.05ms DONE
  2026_12_15_002030_create_auth_events_table .................... 11.03ms DONE
  2026_12_15_002020_create_auth_tickets_table ................... 12.92ms DONE
  2026_12_15_002010_add_sign_in_security_columns ................ 10.74ms DONE
  2026_12_15_002000_remove_starter_sign_in ...................... 22.48ms DONE
=== 6 migrate                          (the same six, DONE)
=== 7 sample:seed
=== 8 sign in the 14 logins again      ALL 14 SIGNED IN
```

The plan says `--step=5`. There are six WP-07 migrations, because group A added `002050_add_otp_codes_audience` for finding 1.

## UI

Screenshots: `evidence/wp-07/*.png`, 124 shots at 1440 and 360, in bn and en, Light. They sit beside the Figma frames in `evidence/wp-07/figma/` (24 PNGs, `frames.md`). Two rounds; findings and fixes are in `evidence/wp-07/screens.md`. Round 2 fixed:
- the code-step button says Verify
- field-level errors for a wrong code or PIN
- the second-step header (phone code checked, step 2 of 2, plus "required by your role" on admin)
- an outlined Sign out in the session warning
- no avatar initial from a masked phone
- the authenticator key wraps at 360

Figma faults not copied:
- no 360 frame, no Night frame, no bn/en pair
- the WB-15 consent line is cut off
- the lock minutes differ between screens (15 vs 30; the page shows the server's minutes)
- a 4-digit patient PIN, against decision 10's 6 digits

For Joy's eye:
- Figma's photo split layout (no photos in the repo)
- its implied-consent terms line (left out on purpose)
- DC-32's draft notice
- the AD-03 tiles and menu (WP-09)

## Problems found and fixed during the build (beyond the findings above)

- The 2-admin lock race (C4).
- The enrol gate lost its ticket once an authenticator enrolment started (B-L5).
- Sample patients stopped at the consent gate, and `sample:reset` failed once a sample login had signed in (B-L3).
- Wrong codes and PINs were logged as ERROR with stack traces (B-L6).
- The R7 admin notice was missing (B-L4).
- The API device list test reused a cached guard (B-L2).

## Carried forward

- R17 consequence: a user with two-step off and no active role is refused at commit. WP-08's account closure must turn two-step on first.
- `GET /api/v1/admin/message-log` goes to WP-15; the real SMS gateway is its own WP.
- R9 is narrower as built: Accounts imports `SignInFlow`, `AuthPages`, controllers and Support classes. The test bans only Foundation jobs, listeners, policies and middleware.
- Round 2, N9, for the WP-25 runbook: when the owner's freeze link locked the ONLY active admin (audit action `account.last_admin_frozen`, one critical log line with the user id), nobody inside the app can unlock it. The way back is an operator step on the server: unlock that account, or give ADM to a second verified person. No command for it exists yet; WP-25 writes and tests the step.
- Round 2, B-N2H, for WP-25: `APP_URL` must be the public https address. Every other public name, and the name a health probe or load balancer calls, goes into `TRUSTED_HOSTS` (comma separated, exact names). Outside `local` and the tests a call under any other Host header is answered 400, also `/up`; a probe by IP address must send the public Host or the IP must be listed. The proxy must still overwrite `X-Forwarded-Host` (verifier round 2).
- Round 2, for the verifier of round 3 and anyone who serves the app with `APP_ENV=production` on a local port: add `-e APP_URL=http://127.0.0.1:<port>` or `-e TRUSTED_HOSTS=127.0.0.1`, or every page answers 400.

## Verifier subagent (fresh context)

Round 1 (head 1cd6a84): NOT VERIFIED. It found no BLOCKER and no HIGH, and everything it attacked over HTTP held. Every finding was fixed test-first: a failing-test commit, then a fix commit that touches no test file. Each is recorded as a departure, B-V1 to B-V6.

Round 2 (head d91c3c4): NOT VERIFIED. No BLOCKER, no HIGH; three MEDIUM, ten LOW, four points outside the plan. Fixed test-first in "Round 2 fixes (17 Dec)" below, departures B-N1 to B-N12, B-N2H, B-X1, B-X2.

## Round 1 fixes (14 Dec)

| Finding | Test commit(s) | Fix commit(s) | Departure |
|---|---|---|---|
| MEDIUM 1, decision 27: the session and XSRF cookies lacked Secure in production. `secure` now defaults to true outside local/testing, `SESSION_ENCRYPT` defaults to true, and `.env.example` updated. The test checks Secure on both cookies, HttpOnly on the session cookie, and SameSite=Lax on both | f316c97 | 1ae2d73 | B-V1 |
| LOW 2, R18: trusted proxies. Only the proxies listed in `TRUSTED_PROXIES` are trusted (comma list or CIDR; empty trusts none). Headers: X-Forwarded-For, Proto, Host. The tests cover an empty list, a listed proxy whose client IP reaches the rate limits and `auth_events.ip`, and an unlisted source that is ignored. **WP-25 sets the real list for the server.** | 1684497 | f98238b | B-V2 |
| LOW 3: the `{years}` placeholder. The browser's `t()` fills `{word}`, and about 90 values use that style, so the strings keep `{word}`. A new `Core\Ui\Words` fills `{word}` on the server, and a test refuses `__()`/`trans()` with a replacement array. The sign-up page now also checks the minimum age (prop `ownAccountAge`) | bc527f4 | 3f233d5 | B-V3 |
| LOW 4, decision 14: after a recovery-code sign-in, the next signed-in page shows the kit Banner "set up your authenticator again", in bn and en. The prop is `notices.recoveryCodeUsed`, not `flash`, because `flash` is reserved for Inertia (R2). It stays in the session until shown | 3fe5507, fa2dcb5, 70c7530 | b22d3e4 | B-V4 |
| LOW 5, spec/03 5.2 and 6.2: the PIN-lock and new-sign-in notices also go by SMS, through the sample-safe sender (the message log in dev). The SMS carries no device name, because the person signing in types it | ee7b1ee, 7c7c126 | bf40e32 | B-V5 |
| RevokeRole had no last-admin guard. It now refuses to remove the last active admin with 409 `last_admin`, serialised by the same ADM row locks in id order as LockAccount (shared `Support\ActiveAdmins`). The two-connection race test at READ COMMITTED and REPEATABLE READ was green 3 runs in a row | e987b83 | e5f6a29, 252b647 | B-V6 |
| Owner decision: the Figma photo panel on the WB-14, DC-01 and AD-01 sign-in pages (also on the DC-01 and AD-01 second steps), from 1024 px, hidden below. AVIF/WebP with explicit size, loaded lazily; first load is 612,640 of 680,000 bytes; at 360 the photo is never requested (browser test). Panel text and credit in bn and en; AA contrast through a new scrim token `surface-scrim-photo`. Evidence and screens.md refreshed (F9) | a3603f8 | 54add98, 8ed52dc, 8b4495f | screens.md F9 |

Gate after round 1, on code head **252b647**, tree clean:

```
161 tables, 1384 columns: apps\server\tests\Schema\spec02-columns.json matches spec/02
196 spec rows, 209 keys: apps\server\tests\Schema\spec08-settings.json matches spec/08
16 modules, 172 spec rows: apps\server\tests\Schema\spec03-permissions.json matches spec/03
Finished in 1075ms on 290 files using 4 threads.
 Test Files  69 passed (69)      Tests  668 passed (668)
 Test Files  7 passed (7)        Tests  223 passed (223)
    PASS   ......................................................... 958 files
 [OK] No errors
  Tests:    4030 passed (31545 assertions)
ALL CHECKS PASSED
GATE_EXIT=0
```

Open from round 1, for Joy:
- Figma names no photographer, only "Unsplash / Pexels", and only AD-01 has a credit line, so all three panels use that line. The licence needs his check.
- WB-16 (the patient PIN step) has a photo in Figma but was not in the decision, so it stays a centred card.
- The panel is an equal half of the screen; Figma's widths differ per frame.
- On AD-01 the logo shows twice at 1440 (header and panel).

## Round 2 fixes (17 Dec)

Verifier round 2 (head d91c3c4): NOT VERIFIED. No BLOCKER and no HIGH; three MEDIUM (N1 to N3), ten LOW (N4 to N13) and four points seen outside the plan. Its report: `H:/WORK/AZMION/wp07-scratch/verify-r2/REPORT.md`. Before the first fix `origin/main` (916b825: WP-04, the rename, WP-05, WP-06) was merged in as a merge commit, 1156ad6; one conflict, `tests/Feature/Core/Settings/SettingsReadInCodeTest.php`, kept the WP-07 side; the gate on the merge was green (exit 0: 4031 PHP, 668 JS, 226 browser).

Every finding below was reproduced first, then fixed test-first: a commit with the failing test, then a fix commit that leaves that test file unchanged. Each build choice is a departure in plan-WP-07.md (B-N1 to B-N12, B-N2H, B-X1, B-X2). The raw outputs are kept in `H:/WORK/AZMION/wp07-scratch/fix-r2/out/` (`<finding>-failing.txt`, `<finding>-passing.txt`). Where the rule was not followed to the letter it is said in the finding.

### N1 MEDIUM: forgot PIN told a registered number from an unregistered one
- Test `7989d89` (`ForgotPinEnumerationTest`), fix `a7b3ef7`, departure B-N1. The patient side now writes a `pin_reset` code row for every number, so a wrong code counts down and locks the same way whether the number has an account or not. One assertion of the existing `CodeRequestTest` changed with the fix (it asserted the old "no row for an unknown number"). The failing-test commit was amended once before any push (test defects: cold settings queries, a header that stayed between calls).
```
before:  -                'triesLeft' => 4,
         +                'triesLeft' => null,
         Tests:    2 failed, 1 passed (8 assertions)
after:   Tests:    76 passed (581 assertions)
```

### N2 MEDIUM: the freeze link in the SMS came from the Host header
- Link helper: test `266b3af` (`FreezeLinkAddressTest`, `OutboundLinksTest` with a planted violation), fix `ee338f7`, departure B-N2. One helper, `App\Core\Http\PublicUrl`, builds every link that leaves in a message from the configured public address (`APP_URL`), fails closed when that is missing or not https outside local and the tests, and a source scan refuses `url()`, `route()`, `URL::` and the request host anywhere under `app/` outside it. Repair `9ced544`: the scan test found its root with `base_path()`, which fails when the architecture tests run before an app is booted; it now finds it from its own file. That is a change to a test file after its fix commit.
```
before:  the scan named exactly: app/Modules/Accounts/Actions/ConfirmPhoneChange.php:133 url()
         Tests:    27 failed, 1 passed (38 assertions)
after:   Tests:    53 passed (371 assertions)
```
- The wider host question, decided: trusted hosts are ON. Tests `9405c51` and `c7fc60a` (`TrustedHostsTest`), fix `5f541c1`, departure B-N2H. Outside a developer PC and the tests the server answers only for the host of `APP_URL` and the hosts listed in the new `TRUSTED_HOSTS`, exact names, fail closed. The second test commit corrects the first before any fix: the framework refuses an unknown host with 400, not 404 as the first version assumed (docs used: Laravel 13.x through Context7 and the vendor source of `Illuminate\Http\Middleware\TrustHosts` in the container).
```
before:  Failed asserting that 200 is identical to 400.   (a page under Host: evil.example, production mode)
         Failed asserting that 302 is identical to 400.   (a guest redirect under evil.example)
         Tests:    6 failed, 7 passed (16 assertions)
after:   Tests:    431 passed (6132 assertions)   (with the production-mode neighbours, Ui, Health, Architecture)
```

### N3 MEDIUM: the re-consent gate missed signed-in routes
- Test `d183602` (`ConsentGateRoutesTest`), fix `8c35a57`, OpenAPI note `f3f5ad3`, departure B-N3. The test walks the REAL route list: every route a signed-in patient can reach, web and API, must carry `consent-current` unless it is in the one explicit open list in that test. Open on purpose: the renew page and its post, sign-out, the keep-alive, step-up, and the device list with its sign-out actions (web and API).
```
before:  +    'GET api/v1/me/permissions'
         +    'GET api/v1/me/two-factor'
         +    'POST api/v1/admin/users/{user}/lock'
         Tests:    12 failed, 7 passed (119 assertions)
after:   Tests:    19 passed (212 assertions)
```

### N4 LOW: a malformed bearer token answered 500
- Test `7af9617` (`MalformedBearerTest`), fix `9764d33`, departure B-N4. Sanctum now uses our `AccessToken` model, which checks the shape of the token text before the table is asked.
```
before:  Failed asserting that 500 is identical to 401.
         SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type bigint: "x"
         Tests:    46 failed, 7 passed (186 assertions)
after:   Tests:    89 passed (609 assertions)
```

### N5 LOW: `SESSION_ENCRYPT=` (empty) turned encryption off
- Test `a9b9c4e` (`SessionEncryptDefaultTest`), fix `a0fc7f7`, departure B-N5. Only a real `false` turns it off.
```
before:  Failed asserting that '' is identical to true.
         Tests:    5 failed, 5 passed (25 assertions)
after:   Tests:    16 passed (65 assertions)
```

### N6 LOW: API titles and validation ignored `Accept-Language` (decision 42)
- Test `d78e3c1` (`ApiLanguageTest`), fix `5dd03c5`, departure B-N6. On `/api/v1` the language follows `Accept-Language` among the enabled languages (q-values, region tags, `q=0`, `*`, a size limit); the web keeps the page language. The shared `tests/TestCase.php` changed with the fix: a test call no longer sends Symfony's default `Accept-Language: en-us,en;q=0.5` unless the test sets one.
```
before:  Tests:    21 failed, 49 passed (463 assertions)   (the API answered Bangla whatever the header)
after:   Tests:    70 passed (523 assertions)
         wide run (Foundation, Accounts, Core/Http, Health, ErrorPagesTest, RouteCoverageTest): 957 passed, 8 failed;
         the 8 were the trusted-hosts and channel tests of the next two items, written and not yet fixed.
```

### N7 LOW: API refusals were not problem+json, and a 404 named a model class
- Test `0f4c519` (`ApiErrorContractTest`), fix `600b0f1`, departure B-N7. One table (`App\Core\Http\ApiProblems`) turns every framework error under `/api/v1` into problem+json with a stable code and a bn/en title; a 404 says nothing about classes or ids. Line 79 of the existing `ErrorPagesTest` changed with the fix, on purpose (it asserted the old shape).
```
before:  Tests:    53 failed, 3 passed (536 assertions)
after:   Tests:    332 passed (4757 assertions)
```

### N8 LOW: the recovery-code banner was spent by a page that does not draw it
- Test `e5ff542` (`RecoveryCodeNoticeKeptTest`), fix `d4d1dc5`, departure B-N8. The notice stays in the session until one of the six pages that draw the banner was served.
```
before:  Tests:    7 failed, 4 passed (101 assertions)
after:   Tests:    46 passed (265 assertions)
```

### N9 LOW (owner decision): the freeze link and the only active admin
- Test `9cdd331` (`FreezeLastAdminTest`), fix `d05433d`, departure B-N9. Built as decided: the link from the SMS always freezes, also the only active admin. It stops the phone move, ends every session, writes the audit rows (`account.last_admin_frozen` when no active admin is left), raises a critical log line and tells the other admins. The test states this behaviour on purpose.
```
before:  Failed asserting that 0 is identical to 1.
         Tests:    5 failed, 1 passed (31 assertions)
after:   Tests:    244 passed (1305 assertions)
```

### N10 LOW: the two phone-move codes were checked one after the other
- Test `5c7b688` (`PhoneMoveCodesTogetherTest`), fix `c906953`, departure B-N10. Both codes are checked together and spent only when both are right; a typo in one no longer burns the other, and the page always offers a way on.
```
before:  Tests:    9 failed (66 assertions)
after:   Tests:    254 passed (2119 assertions)
```

### N11 LOW: a refused purpose answered 202
- Test `205f81d` (`CodePurposeRefusedTest`), fix `4e0b053`, departure B-N11.
```
before:  Failed asserting that 202 is identical to 422.
         Tests:    11 failed, 8 passed (35 assertions)
after:   Tests:    118 passed (686 assertions)
```

### N12 LOW (documents)
- `afe10f2`: the Proof line of plan-WP-07.md names the folder (departure B-N12). The command and its literal output on this branch:
```
php artisan test --compact tests/Feature/Schema/Concurrency --filter=SignIn

  ..................................

  Tests:    34 passed (117 assertions)
  Duration: 25.68s
```
- This section and the gate block below bring this file up to the new head.

### N13 LOW: a JS unit test depended on the speed of the PC
- One commit, `1c39660` (no separate failing-test commit: the fix IS a change to the test file, `kit-root-fallback.test.tsx`, which now imports the module up front instead of paying its first load inside the timed test). Proof with the test timeout forced down to 500 ms:
```
before:  TestTimeoutError: Test timed out in 500ms.
          Test Files  1 failed (1)
               Tests  1 failed | 4 passed (5)
after:    Test Files  1 passed (1)
               Tests  5 passed (5)
```

### Seen outside the plan
- (a) SMS to the new number after a phone move: test `e95d225` (`PhoneMoveNoticesTest`), fix `006dd78`, departure B-X1. Both numbers now get the SMS, bn and en.
```
before:  Failed asserting that actual size 0 matches expected size 1.
         Tests:    3 failed, 1 passed (9 assertions)
after:   Tests:    62 passed (509 assertions)
```
- (b) The starter channel in `routes/channels.php`: test `0937346` (`BroadcastChannelsTest`), fix `ed17b56`, departure B-X2. Removed; the test proves nothing broadcasts and no page subscribes.
```
before:  +    0 => 'App.Models.User.{id}'
         Tests:    2 failed, 1 passed (3 assertions)
after:   in the 431 passed above
```
- (c) The stray folder `apps/server/C:/Users/media/AppData/Local/Temp/v`: it was empty and untracked; removed with `rmdir`. Nothing to commit.
- (d) No absolute lifetime for a web session: NOT built. It is the open question below.

### Decisions taken in this round (Joy can overrule each)
- N9: the freeze link works for the only active admin too (his decision, built as written). The way back is an operator step on the server, see "Carried forward".
- The host question: trusted hosts are built and on (B-N2H). Reason: small (one class, one config key, one line in `bootstrap/app.php`), the framework's own mechanism, off on a developer PC and in the tests, and it closes the whole class of "an address built from the caller's Host header", not only the freeze link. Cost: WP-25 must set `APP_URL` and `TRUSTED_HOSTS` right, or the server answers 400 to everybody.
- N3: step-up and the device list (with "sign out this device" and "sign out the others") stay open while the consent is due. Reason: a person must always be able to see and end their own sessions, and step-up grants nothing by itself. The verifier expected these behind the gate too. To close them, take the lines out of `CONSENT_GATE_OPEN` in `ConsentGateRoutesTest` and add `consent-current` to the routes.
- OPEN QUESTION for Joy, not built: should a web session have an absolute lifetime? Today a browser that stays active never has to sign in again (the app token ends after `sessions.mobile_max_days`: 90 days for a patient, 30 for a doctor). Recommended default: yes, as two settings, staff 12 hours and patient web 30 days, checked in the same place as the idle limit. Reason: a stolen session cookie that is kept active would otherwise work for ever, and staff sessions open health data. It needs two new rows in spec/08, so it is a spec change and a small work package of its own, not a fix.

### The new tests once more, serially
Every test file added or changed in round 2 (17 files) plus `SignInOpenApiTest`, one process, no `--parallel`, on f3f5ad3:
```
  Tests:    359 passed (5484 assertions)
  Duration: 227.61s
EXIT=0
```

### Gate on the new head

One full gate, on head **085ef27** (the code head is ed17b56; the two commits after it change only `openapi.yaml`'s description and this file), tree clean, exit code read from `$LASTEXITCODE`. It passed on the first run; no step was rerun and none timed out. The only commit after 085ef27 pastes this block.

```
161 tables, 1384 columns: apps\server\tests\Schema\spec02-columns.json matches spec/02
196 spec rows, 209 keys: apps\server\tests\Schema\spec08-settings.json matches spec/08
16 modules, 172 spec rows: apps\server\tests\Schema\spec03-permissions.json matches spec/03
Finished in 985ms on 290 files using 4 threads.
 Test Files  69 passed (69)
      Tests  668 passed (668)
 Test Files  7 passed (7)
      Tests  226 passed (226)
    PASS   ......................................................... 982 files
 [OK] No errors
  Tests:    4335 passed (36750 assertions)
  Duration: 557.07s
ALL CHECKS PASSED
GATE_EXIT=0
```

Test counts, before (the merge commit 1156ad6) and after: PHP 4031 to 4335, JS unit 668 to 668, browser 226 to 226. The three spec yardsticks did not move.

## Not checked

- The CI run on GitHub (CI_RESULT above).
- Joy's own browser pass on the sign-in pages.
- A Night-theme screenshot round (Figma has no Night frames).
- A real SMS gateway (K6: none in this build; code requests answer 503 outside local).
- The physical step-up and timeout dialogs on a phone.
- One incident outside the build, plainly: during the first round-trip attempt, `php artisan serve` stripped the container's `-e` overrides. Its child process read `apps/server/.env`, which points at the dev DB `dorodi` and the redis queue. The dev `dorodi-horizon-1` worker (main checkout) failed 10 queued `DeliverCode` jobs for the sample-block numbers, and that left 10 rows in `dorodi.failed_jobs` (ids 1 to 10; the table was empty before). No other `dorodi` table got a row (otp_codes, message_logs, audit_logs, device_sessions and notifications counted 0 new). The rows were not deleted, because the brief forbids touching `dorodi` data. Owner cleanup: `php artisan queue:flush` in the main checkout. The harness now uses `php -S`, which inherits the scratch environment; a dry run proved that before the real run. The trap is recorded in the build brief and the lessons file.
- Round 2 (17 Dec): the verifier's HTTP scripts (`verify-r2/php/`) were NOT run again against a served app. Every round 2 fix is proven by feature tests through the HTTP kernel; the round 3 verifier repeats the attacks over real HTTP.
- Round 2: trusted hosts were seen acting only in tests that switch the environment to production, never in a real production container. `X-Forwarded-Host` from a listed proxy against the trusted names is not tested.
- Round 2, N8: a prefetch of one of the six banner pages would spend the notice (no page prefetches them today; not tested).
- Round 2: the new Bangla texts (the freeze notice to the admins, the SMS to the new number, the seven API error titles, "the move ran out of time") were written by the build and are not yet read by Joy.
- Round 2: no new browser journey was added; the round 2 behaviour is server-side. CI on GitHub: still no PR.
