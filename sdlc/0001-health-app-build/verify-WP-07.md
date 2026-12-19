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
- Round 3: R3-L4 (web addresses answer a hand-made JSON call in the framework's words, a model class name in a 404) and R3-L8 (the problem body against spec/05 1.4: no `request_id`, 422 for malformed JSON) are open and owned by no work package yet; the lead names the owner. R3-L5, R3-L6 and R3-L7 are accepted, see "Round 3 fix (18 Dec)".

## Verifier subagent (fresh context)

Round 1 (head 1cd6a84): NOT VERIFIED. It found no BLOCKER and no HIGH, and everything it attacked over HTTP held. Every finding was fixed test-first: a failing-test commit, then a fix commit that touches no test file. Each is recorded as a departure, B-V1 to B-V6.

Round 2 (head d91c3c4): NOT VERIFIED. No BLOCKER, no HIGH; three MEDIUM, ten LOW, four points outside the plan. Fixed test-first in "Round 2 fixes (17 Dec)" below, departures B-N1 to B-N12, B-N2H, B-X1, B-X2.

Round 3 (head ca38d53): NOT VERIFIED, one reason: R3-M1, a second arrival of the right phone-move confirm destroyed the move and answered 500 (a database deadlock). No BLOCKER, no HIGH; everything else passed. Fixed test-first in "Round 3 fix (18 Dec)" below, departures B-R3M1 and B-R3L1; eight LOW (R3-L1 to R3-L8), each with its outcome there.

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

## Round 3 fix (18 Dec)

Verifier round 3 (head ca38d53): NOT VERIFIED, for one reason: R3-M1. No BLOCKER, no HIGH; the gate was green, all 13 round 2 findings and the 2 fixed extras were FIXED over real HTTP, ten of ten mutations went red. Its report: `H:/WORK/AZMION/wp07-scratch/verify-r3/REPORT.md`. The raw outputs of this round are kept in `H:/WORK/AZMION/wp07-scratch/fix-r3/out/`.

### R3-M1 MEDIUM: a second arrival of the RIGHT phone-move confirm destroyed the move and answered 500
- The finding: under the N10 fix the two codes were spent in one transaction and the move was finished in a later one. A second arrival of the same right confirm read "spent by its twin" as a dead code and closed the move. Its closing took the request row and then the ticket row; the finish took the ticket and then the request. PostgreSQL ended one of them (40P01): HTTP 500, and a rightful move was lost.
- Commits, in order: test `3dca86f` (`tests/Feature/Schema/Concurrency/PhoneMoveRaceTest.php`, 18 cases), test `df250b9` (`tests/Feature/Accounts/PhoneMoveRepeatTest.php`, 5 cases), test-only `e8cfe1e`, test-only `8efff36`, fix `dfb8a03` (six files under `app/`, no test file). Departure B-R3M1.
- The race test: forked processes, each on its own connection at its own isolation level, a barrier so they start together, real commits, the fixtures committed through a second connection and removed afterwards. Cases: the same right confirm twice (READ COMMITTED and REPEATABLE READ, the API action and the web action with the page's own closing step), four of the same at once (API and web), the right pair against a pair with one typo (both levels, API and web), two wrong pairs (both levels), two wrong pairs on the last try (both levels), a confirm against "cancel" (both levels), a confirm against the owner's freeze link (both levels).
- The two test-only commits between the first failing test and the fix, plainly:
  - `e8cfe1e`: at REPEATABLE READ the freeze link, when it waited behind a confirm, may end with "could not serialize access" (the account then stays active, the link stays good). It waits inside a nested transaction, which the framework cannot run again. READ COMMITTED, the level the app runs at, stays strict: both must succeed. A deadlock is never accepted at either level.
  - `8efff36`: (1) the race test now removes its own audit rows by the time they were written. Their ids come from the test clock and sort before the cleanup marker, so they stayed in the database and made `RevokeRoleLastAdminTest` fail once in a run of several folders (found by that run, before the fix was committed). (2) the web case of `PhoneMoveRepeatTest` now asks for the first answer when the second post carries the same codes, and `ticket_used` only with a wrong code (before: `ticket_used` in both cases; the lead asked for the same success answer where it is safe).
- Red, on ca38d53 with the first two test files (`red-1.plain.txt`, `red-2.plain.txt`), and again on 8efff36, the last head before the fix (`red-final.plain.txt`):
```
ca38d53:  PhoneMoveRaceTest     Tests:    13 failed, 5 passed (35 assertions)
          PhoneMoveRepeatTest   Tests:    2 failed, 3 passed (41 assertions)
8efff36:  both files            Tests:    15 failed, 8 passed (76 assertions)

the same right confirm twice, READ COMMITTED, API (the web case reads the same):
  +        0 => 'error: Illuminate\Database\QueryException: SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected DETAIL:  Process 229732 waits for ShareLock on transaction 898952; blocked by process 229733. Process 229733 waits for ShareLock on transaction 898953; blocked by process 229732.
  +        1 => 'phone_change_expired',
the same at REPEATABLE READ:
  +        0 => 'error: Illuminate\Database\QueryException: SQLSTATE[40001]: Serialization failure: 7 ERROR:  could not serialize access due to concurrent update
```
- What else went red before the fix, beyond the verifier's finding: the right pair against a typo (deadlock, or a serialization failure at REPEATABLE READ), two wrong pairs at REPEATABLE READ (one try counted instead of two), and the owner's freeze link against a confirm at BOTH levels: a second deadlock, on `users`, because the finish took the account row last. The verifier did not report that one.
- Green, on the fix (`green-final.txt`, five runs one after the other, then the Proof command of the plan):
```
  Tests:    23 passed (115 assertions)     (5 of 5 runs)

php artisan test --compact tests/Feature/Schema/Concurrency --filter=SignIn
  Tests:    52 passed (179 assertions)     (before round 3: 34 passed)

php artisan test --compact tests/Feature/Accounts tests/Feature/Schema/Concurrency tests/Feature/Ui/AuthPagesWiringTest.php tests/Feature/Foundation/AuthTicketTest.php tests/Feature/Foundation/CodeRequestTest.php tests/Architecture
  Tests:    280 passed (2365 assertions)
```
- The fix, in short (the whole of it is departure B-R3M1): the confirm is ONE transaction; every path takes the rows of a phone move in one order, written in the class comment of `app/Modules/Accounts/Actions/ConfirmPhoneChange.php`, which owns it: 1 the `users` row of the account, 2 the `phone_change` row(s) of `auth_tickets`, 3 the `phone_change_requests` row(s), 4 the `otp_codes` rows in id order. `close()`, `StartPhoneChange::cancel` and the freeze link follow it. The cancel now reads the request under its lock (it could write "rejected" over a move that had just finished). N10 holds as it was: `PhoneMoveCodesTogetherTest` and `PhoneChangeTest` are unchanged and green in the 280 above.
- What the second arrival gets now: with the codes the move was finished with, the answer of the first (API 204; web 303 back to the page with no problem on it), and nothing is written again (no second audit row, event, SMS or counted try: asserted). With any other code: 409 `ticket_used`, "This step was already completed." Never `phone_change_expired` when the number moved. The finished move of another account stays `ticket_invalid`.

### The verifier's own attack, again, over real HTTP
A one-off container served the app with `php -S` and `server.php` on port 8099 (database `dorodi_test_wp07fix_http`, migrated and seeded; six workers; never `artisan serve`), with the code of `dfb8a03`. `w01_double.php` is the verifier's `v02e_double.php` plus sections E and E2 of its `v02_phone.php`, with the round count as an argument (`fix-r3/php/`). 30 rounds each (`served-30.txt`):
```
one confirm alone: 204 in 787 ms
=== API: the second identical right confirm starts 0 ms after the first, 30 rounds
  30 x  first=204 ; second=204 ; moved=true ; request=completed ; SMS to the new number=1 ; freeze SMS to the old number=1 ; completed audit rows=1 ; phone_changed events=1
=== API: the second identical right confirm starts 50 ms after the first, 30 rounds
  30 x  first=204 ; second=204 ; moved=true ; request=completed ; SMS to the new number=1 ; freeze SMS to the old number=1 ; completed audit rows=1 ; phone_changed events=1
=== API: the second identical right confirm starts 150 ms after the first, 30 rounds
  30 x  first=204 ; second=204 ; moved=true ; request=completed ; SMS to the new number=1 ; freeze SMS to the old number=1 ; completed audit rows=1 ; phone_changed events=1
=== API: the right pair against a pair with one typo, same instant, 30 rounds
  23 x  right=204  ; typo=409 ticket_used ; wrong tries counted on the new code=0 ; moved=true ; request=completed
  7 x  right=204  ; typo=422 code_invalid ; wrong tries counted on the new code=1 ; moved=true ; request=completed
=== WEB: the confirm form posted twice from one browser session, the second 0 ms after the first, 30 rounds
  30 x  first=303 ; second=303 ; problem shown on the page after both=null ; move still open on the page=false ; moved=true ; request=completed ; phone_changed events=1
=== WEB: the confirm form posted twice from one browser session, the second 50 ms after the first, 30 rounds
  30 x  first=303 ; second=303 ; problem shown on the page after both=null ; move still open on the page=false ; moved=true ; request=completed ; phone_changed events=1
=== WEB: the confirm form posted twice from one browser session, the second 150 ms after the first, 30 rounds
  30 x  first=303 ; second=303 ; problem shown on the page after both=null ; move still open on the page=false ; moved=true ; request=completed ; phone_changed events=1
ERROR lines in the server log now: 0
ERROR lines with a deadlock (40P01) in the server log now: 0
lines with a serialization failure (40001) in the server log now: 0
```
The verifier's `v02e_double.php` itself, unchanged, on the same server (`served-verifier-v02e.txt`; in its round 3 run: 4 of 6 destroyed at 50 ms, 5 of 8 on the web, 19 deadlock lines):
```
=== API: the second identical confirm starts 50 ms after the first, 6 rounds
  6 x  first=204 ; second=204 ; moved=true ; request=completed ; SMS to the new number=1 ; other devices signed out=1
=== API: the second identical confirm starts 150 ms after the first, 6 rounds
  6 x  first=204 ; second=204 ; moved=true ; request=completed ; SMS to the new number=1 ; other devices signed out=1
=== API: the second identical confirm starts 300 ms after the first, 6 rounds
  6 x  first=204 ; second=204 ; moved=true ; request=completed ; SMS to the new number=1 ; other devices signed out=1
=== API: the second identical confirm starts 1500 ms after the first, 6 rounds
  6 x  first=204 ; second=204 ; moved=true ; request=completed ; SMS to the new number=1 ; other devices signed out=1
=== WEB: the confirm form posted twice at the same instant from one browser session (a double click that the page did not stop), 8 rounds
  8 x  303 + 303 ; moved=true ; request=completed
ERROR lines with a deadlock in the server log now: 0
```

### The LOW findings of round 3
- R3-L1 (documents): FIXED. Departure B-R3L1 in plan-WP-07.md names the three test files (`CodeRequestTest.php` in fix `a7b3ef7`; `kit-root-fallback.test.tsx`, the only file of `1c39660`; `OutboundLinksTest.php` in `9ced544`, after its fix commit).
- R3-L2 (comments): FIXED, `e6c9394`. `bootstrap/app.php` and the class comment of `app/Core/Http/TrustedHosts.php` say 400, the answer the framework gives.
- R3-L3 (a late second confirm was told its codes no longer work although the number moved): FIXED with R3-M1 (`PhoneMoveRepeatTest`, test `df250b9` and `8efff36`, fix `dfb8a03`).
- R3-L4 (a hand-made JSON call on a WEB address gets the framework's own body, with a model class name in a 404): CARRIED FORWARD as "R3-L4, web addresses answer a JSON caller in the framework's words". Not fixed here because it is a choice, not a repair: B-N7 left the addresses outside /api alone on purpose, and the fix has to pick a body shape for them. A browser, an Inertia visit and `*/*` get the clean page.
- R3-L5 (`/api` itself, outside `/api/v1`, answers the framework's "route could not be found"): ACCEPTED. `/api` is not an address of the API (every route is under `/api/v1`), the body names no class, and B-N7's promise is for an /api/v1 caller; the rule `api/*` is read in about nine places, so widening it is more than a small repair.
- R3-L6 (a trusted host name passes with any port, and the port comes back in a redirect): ACCEPTED. It is how the framework compares host names; a caller only redirects himself, and no link in a message uses the request's address (PublicUrl).
- R3-L7 (the 400 for an unknown host on a web address is the framework's plain English page): ACCEPTED. A real visitor sees it only when the DNS or the proxy is set wrong (the WP-25 note on `TRUSTED_HOSTS` in "Carried forward" covers that setup); a branded page for it would be new design work on the error pages, not a repair.
- R3-L8 (spec/05 1.4 shows `request_id` in the problem body and 400 for malformed JSON; the API sends no `request_id` and answers broken JSON with 422 `validation_failed`): CARRIED FORWARD as "R3-L8, problem body against spec/05 1.4". It was not opened by round 2 or 3, and it needs a decision first: build the two points or change the spec line.

### Gate on the new head
One full gate, on head **a283487** (the code head is e6c9394; the commit after it changes only plan-WP-07.md and this file), tree clean, exit code read from `$LASTEXITCODE`. It passed on the first run; no step was rerun and none timed out. The only commit after a283487 pastes this block.

```
161 tables, 1384 columns: apps\server\tests\Schema\spec02-columns.json matches spec/02
196 spec rows, 209 keys: apps\server\tests\Schema\spec08-settings.json matches spec/08
16 modules, 172 spec rows: apps\server\tests\Schema\spec03-permissions.json matches spec/03
Finished in 933ms on 290 files using 4 threads.
 Test Files  69 passed (69)
      Tests  668 passed (668)
 Test Files  7 passed (7)
      Tests  226 passed (226)
    PASS   ......................................................... 984 files
 [OK] No errors
  Tests:    4358 passed (36865 assertions)
  Duration: 555.69s
ALL CHECKS PASSED
GATE_EXIT=0
```

Test counts, before (the gate on 085ef27) and after: PHP 4335 to 4358 (the 23 new tests: 18 in `PhoneMoveRaceTest`, 5 in `PhoneMoveRepeatTest`), JS unit 668 to 668, browser 226 to 226. The three spec yardsticks did not move.

## Round 4 fix (19 Dec)

Verifier round 4 (head 162096f): NOT VERIFIED, for one reason: R4-M1 (a new move started during a confirm ended in a deadlock and HTTP 500, 5 of 90 pairs, opened by the round 3 fix), plus seven LOW. R3-M1 itself was FIXED (300 of 300 rounds). Its report: `H:/WORK/AZMION/wp07-scratch/verify-r4/REPORT.md`. The raw outputs of this round are in `H:/WORK/AZMION/wp07-scratch/fix-r4/out/`. Departures B-R4M1 and B-R4L.

### Commits, in order
- test `9b2ff45` `UserRowLockTest` (9), test `1718f6f` `PhoneMoveNeighbourRaceTest` (13), fix `d86c050` R4-M1 (lockUser, migration 002060, the lock-order comment), fix `46a9524` R4-L5 (sign-in finish), test `d1924d1` `NestedSerializationRetryTest` (3), fix `20ab00f` (nested 40001 run again), test `f66d056` `PhoneMoveRound4Test` (3: R4-L2, R4-L3, R4-L7), test `ef74408` five more race cases (R4-L4, R4-L6, sign out this device), test-only `d5f774e` (R4-L2 reads the confirm address of the open move; the page has no id field), fix `95a847a` R4-L2, fix `6619b61` R4-L3, fix `0f1e874` R4-L4, then `3d35b4d` (cherry-pick of `d8a1075` from wp/09-admin-core: every test starts with no trusted hosts; the order flake of TrustedProxiesTest that hit the WP-09 merge gate), docs `337e002`, and two commits found by the gate (below): fix `193b945` (migration 002060 passes Larastan: its helper takes and returns a literal-string) and test `86ccfcd` (`tests/Feature/Schema/SignInSchemaTest.php` pinned the old statement text `UPDATE users SET id = id` of the lock trigger; it now asks for `SET updated_at = updated_at` and for no `SET id = id`; what it asserts, that the lock trigger takes the user row lock first, did not change). No fix commit touches a test file.

### R4-M1 MEDIUM: the user row lock stopped foreign-key checks
- Cause (the verifier's diagnosis, confirmed by `UserRowLockTest` with two connections): `UPDATE users SET id = id` names the key column, so PostgreSQL takes the full row lock, which blocks every `FOR KEY SHARE` of a foreign-key check. A path that held a request row, a code row or a device row and then wrote a row that references the account waited for the confirm, which waited for that row.
- Red on 162096f (`red-lock.plain.txt`, `red-neighbour-2.plain.txt`, the second run with the fix held back, the same as the first run of the cut agent):
```
UserRowLockTest              Tests:    5 failed, 4 passed (18 assertions)      (55P03: the foreign-key check waited for the user row until lock_timeout)
PhoneMoveNeighbourRaceTest   Tests:    12 failed, 1 passed (20 assertions)
  the statements that were ended by 40P01 (counted in the output): insert into "phone_change_requests" 10, insert into "auth_events" 8, UPDATE device_sessions 4, insert into "auth_tickets" 1
  e.g. "start":"error: Illuminate\Database\QueryException: SQLSTATE[40P01]: Deadlock detected ... while locking tuple (4,6) in relation "users" SQL statement "SELECT 1 FROM ONLY "public"."users" x WHERE "id" OPERATOR(pg_catalog.=) $1 FOR KEY SHARE OF x" ... SQL: insert into "phone_change_requests" ...
```
- After the R4-M1 fix alone (`after-m1.plain.txt`): `Tests: 5 failed, 17 passed (71 assertions)`; `UserRowLockTest` 9 of 9; every start, code job, cancel and freeze case green except the code job at REPEATABLE READ (40001, below); the four sign-in cases still deadlocked (R4-L5).
- After the R4-L5 fix (`after-l5.plain.txt`, with `tests/Feature/Foundation`, `Accounts` and `Ui`): `Tests: 1 failed, 945 passed (9055 assertions)`; the one red case left: `"confirm":"error: Illuminate\Database\DeadlockException: SQLSTATE[40001]: Serialization failure ... SQL: SELECT id FROM otp_codes ... ORDER BY id FOR UPDATE"`.
- Why that one was not run again although the confirm has `DB::transaction(.., 2)`: the 40001 is raised in VerifyCode's nested transaction; Laravel 13.46 hands it up as a `DeadlockException` built with code 0 (`is_int('40001')` is false) and `ConcurrencyErrorDetector` knows a 40001 only by that code. `NestedSerializationRetryTest` red (`red-retry.plain.txt`): `Tests: 1 failed, 2 passed`, `DeadlockException SQLSTATE[40001] ... SELECT n FROM core_retry_rows WHERE id = 1 FOR UPDATE`. Green with the fix (`green-retry.plain.txt`): `tests/Feature/Core/Database tests/Feature/Schema/Concurrency tests/Architecture  Tests: 147 passed (994 assertions)`.
- Migration 002060 rehearsed on `dorodi_test_wp07fix` (`migration-rehearsal.txt`): `up: updated_at`, rollback `down: id = id`, migrate again DONE.
- The lock-order comment of `ConfirmPhoneChange` no longer says the start touches request rows only or that no two paths can deadlock; it names every path and the rule that holds (no path waits for the user row while it holds one of the other rows). Searched: no other comment or document in the branch makes the claim (`grep -rniE "can deadlock|request rows only|no two of them"` over `app`, `database`, plan and verify: only the round 3 bullet under "Not checked", now marked WRONG with a pointer here, and VerifyCode's two comments about code rows in id order, which are true).

### The LOW findings of round 4
- R4-L1 (the repeat rule is a yes/no test of the two SPENT codes of a finished move without a counted try): BY DESIGN. The codes are spent, they belong to the asker's own finished move, and the answer tells nothing the asker does not already know (the move finished). It can never pass a step and never touches a live code (R4-L7 now pins that). It is limited by `throttle:otp_verify`. The note that a replay compares against the newest spent code of that number, not that move's own, goes with it: harmless for the same reason.
- R4-L2 (web: a late copy of an older finished confirm dropped the move open in the session): FIXED, `95a847a`. Red (`red-lows.plain.txt`, then `red-l2b.plain.txt` after `d5f774e`): `Failed asserting that 'no open move' ends with "/settings/phone/<move 2>/confirm".` Green: the open move stays on the page and finishes with its own codes.
- R4-L3 (a confirm that passed sign-in before a staff lock still moved the number): FIXED, `6619b61`. Red: `Failed asserting that null is identical to 'account_locked'` (the number moved). Green: 423 `account_locked`, the number, the ticket, the codes and the tries untouched.
- R4-L4 (a sign-up of the same new number at the same instant: the confirm answered 500 on the unique index): FIXED, `0f1e874`. The race case steers the sign-up's uncommitted account between the confirm's check and its switch (it waits until `pg_stat_activity` shows the confirm waiting in `update "users" set "phone_enc"`). Red: `"confirm":"error: Illuminate\Database\UniqueConstraintViolationException: SQLSTATE[23505] ... users_phone_hash_kind_unique"`. Green: 409 `number_taken`, the move closed with the note "the new number already has an account", nothing moved.
- R4-L5 (a sign-in on a known second device during a confirm answered 500): FIXED, `46a9524` (B-R4M1 (1)). Two more cases pin that such a sign-in never ends signed in behind a finished move.
- R4-L6 (no test could fail on the change to `StartPhoneChange::cancel`): FIXED (test only), the cancel case of `ef74408`: the gate holds the two code rows so the confirm holds the request when cancel arrives. With the cancel of before round 3 it goes red at READ COMMITTED (`mutations-lows.plain.txt`: `"request":"rejected","note":"cancelled by the account owner"` over a moved number); at REPEATABLE READ the old cancel survives because its own transaction runs again, so READ COMMITTED is the case that pins it.
- R4-L7 (no test pinned the `spent` guard of `VerifyCode::sameAsSpent`): FIXED (test only), the third case of `f66d056`: a live code of the old number typed into a replay of a finished move answers 409 `ticket_used` and the live code keeps 0 tries. With the guard taken out: `Expected response status code [409] but received 204.`
- The other callers of the user row lock (the brief asked for races beyond the confirm): start, the code job, the sign-in finish, cancel and the freeze link are in `PhoneMoveNeighbourRaceTest`; "sign out this device" was added (`ef74408`, both levels), red with the old full row lock (a deadlock, then a serialization failure). The other Actions that call lockUser (PIN, authenticator, roles, staff lock, unlock, resets) take the user row first and only then other rows of the account, the order this round keeps; `UserRowLockTest` holds what the lock still does and no longer does.
- Areas run on the final code: `tests/Feature/Accounts tests/Feature/Schema/Concurrency  Tests: 185 passed (1177 assertions)` (`green-l4.plain.txt`).

### The verifier's races again, over real HTTP
A one-off container of this worktree (`fixr4-http`, mine, removed after) served the code of `3d35b4d` with `php -S` and the framework's `server.php` from `public/` on port 8099, eight workers, database `dorodi_test_wp07fix_http` (migrate:fresh --seed, sample:seed), QUEUE sync, environment local: the verifier's harness. The scripts are the verifier's own `a03_races.php` and `a05_signin.php` with only the database name changed (`fix-r4/php/`). Outputs `served-start.txt`, `served-signin.txt`, `served-lock-signup.txt`.
```
a. a NEW move started while the first is being confirmed (API), 40 rounds          (verifier on 162096f: 4 x 500 in 60 rounds)
  16 x  confirm 1=422 phone_change_expired ; start 2=201 ; number=old ; request 1=rejected ; then confirm 2=204 ; number at the end=N2 ; phone_changed events=1
  13 x  confirm 1=204 ; start 2=201 ; number=N1 ; request 1=completed ; then confirm 2=422 phone_change_expired ; number at the end=N1 ; phone_changed events=1
   9 x  confirm 1=204 ; start 2=201 ; number=N1 ; request 1=completed ; then confirm 2=422 code_invalid ; number at the end=N1 ; phone_changed events=1
   2 x  confirm 1=422 ticket_invalid ; start 2=201 ; number=old ; request 1=rejected ; then confirm 2=204 ; number at the end=N2 ; phone_changed events=1
f. the last step of a sign-in on a known second device against the confirm (API), 20 rounds   (verifier on 162096f: 2 x 500 in 20)
  20 x  confirm=204 ; sign-in=422 ticket_invalid ; moved=true ; request=completed ; phone_changed events=1 ; live devices=1
b. a staff lock while the move is being confirmed (API), 20 rounds                 (verifier: 10 of 20 moved the number AFTER the lock)
  10 x  confirm=423 account_locked ; lock=200 ; account=locked ; moved=false ; request=pending ; live devices=0 ; tokens=0 ; freeze SMS old=0
   9 x  confirm=204 ; lock=200 ; account=locked ; moved=true ; audit order: phone_change.completed > account.locked
   1 x  confirm=401 token_revoked ; lock=200 ; account=locked ; moved=false
c. a sign-up with the SAME new number at the same instant as the confirm (API), 20 rounds   (verifier: 6 x 500 in 20)
  20 x  confirm=204 ; sign-up=409 number_taken ; new number held by: the mover ; request=completed
laravel.log at the end of every section: ERROR lines=0 ; 40P01=0 ; 40001=0 ; 23505=0
```
- 100 rounds, 0 answers 500, 0 deadlocks (40P01) and 0 serialization failures in the log; the log file was never written after the smoke run, so no request logged an error at all. `php -S` with workers writes no status codes, so "500" is counted from the answers themselves, as the verifier did.
- Every end state is whole: one `phone_changed` event per account; when the new start replaced move 1 before its confirm could spend the codes, move 1 is closed (`phone_change_expired` or `ticket_invalid`) and move 2 finishes, the same answer the code of ca38d53 gave; when move 1 finished first, move 2 cannot finish (its old-number code went to a number the account no longer holds), as the verifier explained.
- The sign-in on the second device now always waits for the confirm's account row and is then refused (`ticket_invalid`, nothing written): the move signs every other device out and this one does not come in behind it; the person signs in again with the new number. Before (the verifier on 162096f): 500 in 2 of 20, `200 signed_in` in the other 18.
- Section c: in this run the sign-up never reached the number between the confirm's check and its switch, so R4-L4's path was not hit over HTTP; it is proven by the steered race case (above), not by this run.

### Gate on the new head
Three full gates were run, one after the other, each after the other worktree's gate had finished (`gate-step0-merge-3.exit` present), tree clean, exit code read from the log. Gate 1 on `337e002`: GATE_EXIT=1 at Larastan (2 errors in migration 002060, `DB::unprepared()` expects a literal-string; JS 668 and browser 226 had passed, PHP tests not reached; `gate-1.txt`), fixed by `193b945`. Gate 2 on `193b945`: GATE_EXIT=1, `Tests: 2 failed, 4389 passed`, both `SignInSchemaTest` pinning the old statement text (`gate-2.txt`), corrected by `86ccfcd`. Gate 3 on **b973208** (the code head is `86ccfcd`; `b973208` changes only plan-WP-07.md and this file) passed; no step was rerun inside it and none timed out. The only commit after b973208 pastes this block and adds one line to CLAUDE.md.

```
161 tables, 1384 columns: apps\server\tests\Schema\spec02-columns.json matches spec/02
196 spec rows, 209 keys: apps\server\tests\Schema\spec08-settings.json matches spec/08
16 modules, 172 spec rows: apps\server\tests\Schema\spec03-permissions.json matches spec/03
Finished in 988ms on 290 files using 4 threads.
 Test Files  69 passed (69)
      Tests  668 passed (668)
 Test Files  7 passed (7)
      Tests  226 passed (226)
    PASS   ......................................................... 990 files
 [OK] No errors
  Tests:    4391 passed (37023 assertions)
  Duration: 349.34s
ALL CHECKS PASSED
GATE_EXIT=0
```

Test counts, before (the gate on a283487) and after: PHP 4358 to 4391 (the 33 new tests: 9 in `UserRowLockTest`, 18 in `PhoneMoveNeighbourRaceTest`, 3 in `NestedSerializationRetryTest`, 3 in `PhoneMoveRound4Test`), JS unit 668 to 668, browser 226 to 226. The three spec yardsticks did not move.

### Outcome of every round 4 finding
- R4-M1 MEDIUM: FIXED (`d86c050`, with `46a9524` and `20ab00f` for the two shapes the new race test found behind it).
- R4-L1: BY DESIGN (reason above). R4-L2: FIXED `95a847a`. R4-L3: FIXED `6619b61`. R4-L4: FIXED `0f1e874`. R4-L5: FIXED `46a9524`. R4-L6: FIXED, test `ef74408`. R4-L7: FIXED, test `f66d056`.
- The order flake of `TrustedProxiesTest` that hit the WP-09 merge gate: `3d35b4d` (cherry-pick of `d8a1075`).

## Verifier round 5 (19 Dec): VERIFIED

Fresh-context verifier, narrow, on 8935bae (report kept outside the repo: `H:/WORK/AZMION/wp07-scratch/verify-r5/REPORT.md`, 251 lines, STATUS FINAL).
- R4-M1 over real HTTP: a new move started during a confirm, 0 x 500 in 90 rounds with the sync queue and 40 rounds with a real queue worker (240 jobs, 0 failed); a sign-in on a second device during a confirm, 0 x 500 in 58 rounds. No 40P01 or 40001 in any log (round 4: 4 of 60, 1 of 30, 2 of 20).
- Other holders of the account lock: 13 pairs (sign out, staff lock, sign-up, freeze link, cancel, PIN change, PIN reset, the code job and others), 260 rounds, 0 x 500, 0 deadlocks.
- The nested serialization detector retries only `ConfirmPhoneChange::decide` and `SignInFlow::nextOrDone`, and only at REPEATABLE READ or SERIALIZABLE; both are safe to run again. The app runs at READ COMMITTED.
- No foreign key points at `user_two_factor`, so its no-op update holds no foreign-key check.
- R4-L4 over HTTP: the sign-up won the race in 6 of 34 rounds; each time the confirm answered 409 `number_taken`, never 500.
- R4-L1 accepted as by design; R4-L2 to R4-L7 fixed, each mutation went red (119 targeted tests green at baseline).
- Repo rules: tests before fixes, repo identity, no AI trailer, no em or en dash.

New LOW findings, all in code round 4 did not change, carried (not fixed in WP-07):
- R5-L1: `ResetSecondStep` and `ResetPin` save a user loaded outside the retried block; on a forced retry the reset reports success while the old PIN still works. Fixed test-first on its own branch from `main` after WP-07 merges, before WP-09 calls `ResetSecondStep`.
- R5-L2: a pin_reset ticket won on the old number still resets the PIN after a phone move (the new-number check covers sign-in tickets only). Fixed with R5-L1.
- R5-L3: a freeze link and a new start at the same moment can leave an open move on a frozen account; it cannot finish (423) and expires in 30 minutes. Carried to WP-07b.
- R5-L4: two starts at once can leave two pending moves; finishing both never gave two moves or a 500. Carried to WP-07b.

Merge of `main` 768a83c (PRs #11 to #15) into this branch, 7654536: gate GATE_EXIT=0, PHP 4398 passed (37054 assertions), JS 668, browser 226, Larastan no errors.

## R5-L1 and R5-L2 fix (19 Dec)

Branch `fix/2026-12-19-wp07-r5-lows` from `main` ed9ce70 (WP-07 merged as PR #16). Raw outputs: `H:/WORK/AZMION/wp07-scratch/fix-r5/out/`. Commits, in order: test `0eb299d` (`FreshReadOnRetryTest`, 4 cases), fix `dbeb08e` (R5-L1), test `4950afb` (`TicketNumberBindingTest`, 4 cases), test-only `8d1d906` (a correction before the fix: the web case posts the new PIN as the page does, an Inertia visit; a plain post gets the refusal as JSON 422; still 4 of 4 red on the old code, `red-r5-l2b.txt`), fix `ba6a210` (R5-L2), then this docs commit. No fix commit touches a test file.

### R5-L1: a transaction run again wrote too little
- The test forces the second run, it does not wait for it: the Action runs on its own connection at REPEATABLE READ that really commits; at the statement right after its save of the user row a second connection changes a device row of the account and commits, and the Action's connection then locks that row, so PostgreSQL ends the transaction with a real 40001 and the framework runs it again (each case checks the failure happened and the Action started once more). Then it asserts what the Action reported.
- Red on ed9ce70 (`red-r5-l1.txt`), `Tests: 4 failed (12 assertions)`:
```
ResetSecondStep  {"run":{"forced":true,"runsAfter":1},"pin_hash set":true,"pin_reset_required":true,"pin_locked_until":"2026-12-19T06:43:18Z"}   the old PIN still verifies
ResetPin         {"run":{"forced":true,"runsAfter":1},"pin_reset_required":true,"pin_locked_until":"2026-12-19T06:43:19Z","pin_reset_at":null,"pin_changed_at":null}
ChangePin        {"run":{"forced":true,"runsAfter":1},"pin_changed_at":null}
SetPin           {"run":{"forced":true,"runsAfter":1},"pin_changed_at":null}
```
- Fix: inside the retried block, after `lockUser`, the account is read (`User::query()->findOrFail`) and that model is saved, audited and told; the caller's model is refreshed after the commit (before, it was changed in place). Green (`green-r5-l1.txt`): `Tests: 4 passed (22 assertions)`; `tests/Feature/Foundation tests/Feature/Accounts tests/Feature/Schema/Concurrency` `Tests: 933 passed (8069 assertions)` (`areas-r5-l1.txt`).
- Every Action that runs in `SecondStepLock::run()` or a `DB::transaction` with 2 attempts was read for the same shape (a model loaded before the block and saved inside it). Found and fixed, each with its own case: `ResetSecondStep`, `ResetPin` (named by the verifier) and `ChangePin`, `SetPin`. The last two were safe in effect (every column they set differs on a second run: a new salt in the hash, a later time); with a clock that stands still between the runs they lost `pin_changed_at`. Not the shape (they read inside, or write with SQL or the query builder): `ConfirmPhoneChange` decide and close, `StartPhoneChange::cancel`, `LockAccount` handle and byOwnerLink, `UnlockAccount`, `EnableTwoStep`, `DisableTwoStep`, `StartTotpEnrolment`, `SwitchToPin`, `RegenerateRecoveryCodes`, `ConfirmTotp`, `VerifyPin`, `VerifySecondStep` (both blocks), `GrantRole`, `RevokeRole` (and `TwoStepForcer` inside them), `RevokeDeviceSession`, `SignOutOtherDevices`, `TwoStepRoleGuardJob`, `SignInFlow` nextOrDone and turnOnPinMethod.

### R5-L2: a ticket won on the old number still acted after a phone move
- The rule, in one place (`ConsumeTicket::numberStillHeld`): a ticket of an account counts only while the account holds the number the ticket was won with; otherwise 422 `ticket_invalid`, before anything is written, so the ticket is not spent. Each kind:
  - `pin_reset`: `SignInFlow::resetPin` now locks the account first, reads it under the lock, compares, and only then spends the ticket and resets (the order of every path that signs devices out). This is the finding.
  - `second_step`: the finish already compared under the lock (round 4); it now uses the same helper. The steps before the finish wrote to the account first (the PIN step counted a wrong PIN, a gate wrote a PIN, an authenticator or consent): `secondStep()` and `atGate()` now refuse such a ticket too. That check is a plain read, not under the lock: a move that commits after it orders the step before the move, which changes no PIN, count or consent; the finish asks again under the lock.
  - `phone_change`: not changed. Its confirm checks the old-number code against the number the account holds NOW (read under the lock), so a move begun on a number the account no longer holds can never pass, and B-N10 closes it (`phone_change_expired`, ticket spent, request rejected). A `ticket_invalid` there would leave that request pending on the app.
  - `freeze`: bound to the REPLACED number on purpose (the "this was not me" link); the helper refuses to be asked about it.
  - `sign_up`: no account yet.
- Red on the app code of ed9ce70 (`red-r5-l2.txt`, again after the correction `red-r5-l2b.txt`), `Tests: 4 failed (34 assertions)`:
```
app forgot PIN    Expected response status code [422] but received 204.                     the PIN was reset after the move
web forgot PIN    Failed asserting that null is identical to 'ticket_invalid'.               the reset finished
app PIN step      -'ticket_invalid' +'pin_invalid'                                            the wrong PIN was counted
app consent gate  Failed asserting that true is false.                                        the consent was recorded, then the finish refused
```
- Green (`green-r5-l2.txt`, with `FreshReadOnRetryTest`): `Tests: 8 passed (73 assertions)`; `tests/Feature/Foundation tests/Feature/Accounts tests/Feature/Schema/Concurrency tests/Feature/Ui` `Tests: 1023 passed (9386 assertions)` (`areas-r5-l2.txt`).

### Gate
On **ba6a210** (the code head; this docs commit changes only CLAUDE.md and this file), tree clean, no other gate running, `gate.txt` (331 lines), exit code read from the log:

```
161 tables, 1384 columns: apps\server\tests\Schema\spec02-columns.json matches spec/02
196 spec rows, 209 keys: apps\server\tests\Schema\spec08-settings.json matches spec/08
16 modules, 172 spec rows: apps\server\tests\Schema\spec03-permissions.json matches spec/03
 Test Files  69 passed (69)
      Tests  668 passed (668)
 Test Files  7 passed (7)
      Tests  226 passed (226)
    PASS   ......................................................... 992 files
 [OK] No errors
  Tests:    4406 passed (37127 assertions)
ALL CHECKS PASSED
GATE_EXIT=0
```

PHP 4398 (the gate on the merge 7654536) to 4406: the 8 new cases (4 in `FreshReadOnRetryTest`, 4 in `TicketNumberBindingTest`). JS 668 and browser 226 unchanged; the three spec yardsticks did not move. CLAUDE.md gets two lines: re-read every model a retried transaction saves, and a web form test posts as an Inertia visit.

### Follow-up: a forgot-PIN ticket outlived a lock (19 Dec)
Found while fixing R5-L2 and reported as out of scope; the lead ruled it an account-takeover path and in scope: a forgot-PIN ticket won BEFORE a staff lock or the owner's freeze link still reset the PIN after it (the lock spent only phone move tickets, and the reset never read the account's status), so a stolen-SIM holder could set a PIN of their own on a frozen account and wait for the unlock.
- Test `084a8b1` (`PinResetAfterLockTest`, through the API route), red on c893fe9 (`red-lock.txt`), `Tests: 4 failed (29 assertions)`:
```
staff lock, then the reset         Expected response status code [409] but received 204.
freeze link, then the reset        Expected response status code [409] but received 204.
open tickets after a staff lock    [freeze, phone_change, pin_reset, second_step] stayed open, expected [freeze]
locked account, ticket not spent   Expected response status code [423] but received 204.
```
- Fix `1a20af5`:
  - `ConsumeTicket::voidAll($userId)` now spends every open ticket of the account except the freeze link (pin_reset, second_step, phone_change; sign_up has no account). It is called in `LockAccount::lockNow`, so it runs for both the staff lock and the freeze link, under the account lock, before the device rows (the lock order of `ConfirmPhoneChange`, whose comment now says so).
  - `SignInFlow::resetPin` reads the status under the account lock. An account that is not active gets 423 `account_locked` before anything is written. This covers a ticket stored in the instant after a lock committed: the code step read the account as active, so that ticket is not spent by the lock.
- The answers. spec/05 names no code for this route, so the house answers decide:
  - A ticket spent by the lock gets 409 `ticket_used` (`ConsumeTicket::find`). This is already the answer for a phone move ticket spent by the freeze link, and the ticket stays spent after an unlock (asserted).
  - An account that is not active gets 423 `account_locked`, as at every sign-in step.
  - A lock by too many wrong PINs is not a case here: the account stays active, and the forgot-PIN reset is the way out of that lock (`PinResetTest`).
- A sign-in in progress when the staff lock lands now gets 409 `ticket_used` at its next step, where before it got 423 `account_locked`. Signing in again shows `account_locked` (`LockAccountTest`, unchanged and green).
- Green (`green-lock.txt`, with `LockAccountTest`, `FreezeLinkTest`, `FreezeLastAdminTest`): `Tests: 33 passed (222 assertions)`; `tests/Feature/Foundation tests/Feature/Accounts tests/Feature/Schema/Concurrency` `Tests: 941 passed (8177 assertions)` (`areas-lock.txt`).
- Gate on **1a20af5** (`gate-lock.txt`), with a clean tree and no other gate running:
  - result: `ALL CHECKS PASSED`, `GATE_EXIT=0`;
  - PHP `Tests: 4410 passed (37184 assertions)`: 4406 plus the 4 new cases;
  - JS 668 and browser 226, Larastan `[OK] No errors`, Pint 993 files;
  - the three spec yardsticks did not change.

### Follow-up 2: the unlock spends the tickets too (19 Dec)
This closes the open point above. A ticket the code step stored in the instant after a lock committed was refused while the account stayed locked, but it was not spent, so it still acted after an unlock.
- Test `4524712` (`UnlockSpendsTicketsTest`): the race is stood in for by the ticket issuer storing the ticket while the account is locked, as the code step does right after the lock commits; then the unlock, then the API route. Red on 6f4ca06 (`red-unlock.txt`), `Tests: 2 failed (4 assertions)`:
```
forgot-PIN ticket, after the unlock   Expected response status code [409] but received 204.   the PIN was reset
sign-in ticket, after the unlock      Expected response status code [409] but received 200.   signed in
```
- Fix `152c2b0`: `UnlockAccount` calls `ConsumeTicket::voidAll` under the account lock, after the status changes and before the audit row. That spends every kind but the freeze link, as the lock does. A spent ticket answers 409 `ticket_used`. `UnlockAccount::handle` is the only unlock path: nothing else sets a locked account back to active (searched for `status` writes). A PIN lock (`pin_locked_until`) runs out by time and never changes the status.
- Green (`green-unlock.txt`, with `PinResetAfterLockTest`, `LockAccountTest`, `FreezeLinkTest`): `Tests: 29 passed (181 assertions)`; `tests/Feature/Foundation tests/Feature/Accounts tests/Feature/Schema/Concurrency` `Tests: 943 passed (8189 assertions)` (`areas-unlock.txt`).
- Gate on **152c2b0** (`gate-unlock.txt`), with a clean tree and no other gate running:
  - result: `ALL CHECKS PASSED`, `GATE_EXIT=0`;
  - PHP `Tests: 4412 passed (37196 assertions)`: 4410 plus the 2 new cases;
  - JS 668 and browser 226, Larastan `[OK] No errors`, Pint 994 files;
  - the three spec yardsticks did not change.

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
- Round 3 (18 Dec): a real double click in a browser on the phone-move form. The web proof is two posts from a script with a real session (cookies and XSRF token of a real sign-in), and the web action in the race test.
- Round 3: the served app ran in the `local` environment (the codes are read from the dev message log), not in production mode. No 500 was seen, so the production shape of one was not looked at again.
- Round 3: of the verifier's scripts only the phone-move ones were run again (`v02e_double.php` unchanged; sections E and E2 of `v02_phone.php` inside `w01_double.php`). The other attacks of round 3 were not repeated over HTTP; the gate covers them by tests.
- Round 3: three neighbours were read, not raced. A NEW move started while the old one is being confirmed (its transaction touches request rows only; WRONG, corrected in round 4: it also inserts rows that reference the account, and with the full row lock of that round it deadlocked, see "Round 4 fix (19 Dec)"). A staff lock of the account during a confirm (`LockAccount::handle` takes `users` rows only). A sign-up with the same new number at the same instant as the confirm: the unique index on the number then refuses the later writer and the answer would likely be a 500 (read, not run); this was so before round 2 and needs the same person to hold the new SIM in both flows.
- Round 3: at REPEATABLE READ a freeze link that waited behind a confirm ends with a serialization failure (the link stays good). The app runs at READ COMMITTED, where both succeed in the test.
- Round 4 (19 Dec): the served races ran in the `local` environment with the sync queue only; not with a real queue worker (the verifier's 8102 shape) and not in production mode. The code job's race is covered by the steered case of `PhoneMoveNeighbourRaceTest` (a queue worker's `DeliverCode` in its own process).
- Round 4: the verifier's other scripts (a01, a02, a04, a07, a08) were not run again over HTTP; R3-M1 and the repeat rule are covered by `PhoneMoveRaceTest` and `PhoneMoveRepeatTest`, both green in the areas run and the gate.
- Round 4: the Actions that call lockUser besides the phone move (PIN, authenticator, roles, staff lock, unlock, resets) were not raced one by one; they take the account row first, which this round keeps, and `UserRowLockTest` holds the lock itself.
- Round 4: whether the freeze link that waits behind a confirm at REPEATABLE READ is now run again (the nested 40001 is now recognised; it depends on the freeze link's own attempts) was not looked at; the race test still accepts both outcomes there and is green.
- R5 fix (19 Dec): no served app (php -S) was raced; the R5-L2 cases go through the routes in the test kernel (API and web), the moves through the API routes, except the gate case, whose move runs through the Actions the API controllers call (those routes sit behind the consent gate).
- R5 fix: the second run of R5-L1 is forced at REPEATABLE READ only (40001). At READ COMMITTED a deadlock after the save (40P01) would run it again the same way; that path is not forced. The fix is the same for both.
- R5 fix: a phone move that commits while a PIN step or a gate of a sign-in begun on the old number is running is caught only by the finish under the lock (the checks at those steps are plain reads, as decided above).
- R5 follow-up: a ticket stored in the instant after a lock committed is now refused while the account is locked and spent by the unlock (follow-up 2). The race itself was not run with two connections: the test stores the ticket through the ticket issuer while the account is locked.
