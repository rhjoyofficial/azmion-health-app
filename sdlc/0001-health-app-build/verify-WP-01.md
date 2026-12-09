# Verify: WP-01 Repo skeleton

- Change folder: `sdlc/0001-health-app-build/` · reads plan-WP-01.md accepted 9 Dec 2026 (13:30 Dhaka, Joy)
- Branch checked: `wp/01-repo-skeleton` at 89bf657 (code); this file, departure 22 and one OpenAPI description line come after it, with no code changes · PR #3
- Checked on Joy's PC, 9 Dec 2026, 13:35 to 17:00 Dhaka. Departures from the plan: plan-WP-01.md, last section (22 items).

## Checks run

| Check | Command | Expected | Result |
|---|---|---|---|
| All checks, one command | `pwsh scripts/check.ps1` | exit 0 | exit 0 (my run and the verifier's, at 89bf657); see the note on `vp check` below |
| JS lint + format | `pnpm check` (Vite+) | clean | 73 files formatted, 0 lint errors in 64 files |
| TypeScript | `pnpm types:check` | 0 errors | 0 errors |
| Build | `pnpm build` | succeeds | built in about 9 to 12 s |
| PHP style | `vendor/bin/pint --test` | clean | PASS, 81 files |
| Static analysis | `vendor/bin/phpstan analyse` (Larastan level 7) | 0 errors | No errors |
| Tests | `php artisan test --parallel` (PostgreSQL 18.7) | all pass | 80 passed, 235 assertions |
| CI on GitHub | PR #3, workflow `ci` | green | pass in 1 m 8 s (run 48266524287, at 89bf657) |

```
==> JS lint + format (Vite+)
pass: All 73 files are correctly formatted
pass: Found no warnings or lint errors in 64 files
==> TypeScript types
==> Production build
✓ built in 8.76s
==> PHP style (Pint)
    PASS   .......................................................... 81 files
==> PHP static analysis (Larastan level 7)
 [OK] No errors
==> PHP tests (Pest, parallel)
  Tests:    80 passed (235 assertions)
ALL CHECKS PASSED
```

## Proof items from the plan

1. Services (`docker compose -f infra/local/compose.yaml ps`): app, garage, horizon, mailpit, postgres, reverb, valkey all `Up (healthy)`; livekit and scheduler `Up` (no health check of their own, departure 17).
2. `GET /api/v1/health` with the access token, all ok (HTTP 200):
   ```
   {"status":"ok","checks":{"database":{"status":"ok","ms":25},"cache":{"status":"ok","ms":1},"queue":{"status":"ok","ms":1},"storage":{"status":"ok","ms":137},"mail":{"status":"ok","ms":5},"realtime":{"status":"ok","ms":1},"calls":{"status":"ok","ms":13}},"version":"dev"}
   ```
   Repeat calls within 10 s answer from the cache (plain arrays in Valkey, identical timings), never 500.
3. Garage stopped: HTTP 503 in about 4.4 s, only `storage` fails; the log holds the reason (`File store refused the write`), the answer does not. After restart: 200.
4. Valkey stopped: HTTP 503 in about 11.9 s, `cache`, `queue` and `calls` fail (`realtime` too if Reverb restarts at that moment); wrong-token limit still holds; `/up` 200. After restart: 200.
5. Access and limits (only route: `/api/v1/health`; the web `/health` was dropped, departure 21):
   - no token, empty token, `?token=` query: 404, nothing counted (35 in a row, then the right token still gets 200);
   - wrong token: 404, counted per IP; after 10 in a minute even the right token gets 404 until the minute ends (200 again 62 s after the first wrong one);
   - right token: 30 a minute, then 429 with `Retry-After`;
   - `/up`: public 200.
6. Horizon on Valkey: `Artisan::queue('inspire')` ran, Horizon API shows it `completed` on queue `default`; `horizon:status` "Horizon is running".
7. Reverb on Valkey: a pusher-js client subscribed to `wp01-proof` received `{"via":"valkey pubsub"}` sent by Laravel; Valkey `PUBSUB CHANNELS` lists `reverb` and LiveKit's channels.
8. LiveKit: starts, logs `connecting to redis {"addr": "valkey:6379"}`, answers HTTP 200.
9. Speed (D-21), `/login`, 10 warm requests: before median 5.11 s; after `vendor` in a Docker volume median 0.22 s (verifier: 0.247 s via 127.0.0.1). Health warm median 0.133 s. Target under 0.3 s: met. Use 127.0.0.1, not localhost (IPv6 first adds 0.2 s).
10. Vite on Windows with PHP in Docker: pages served on :58000 load `/@vite/client` and `app.tsx` from the Windows dev server; no console errors. Wayfinder runs artisan through Docker (about 10 s per run).
11. Rules really catch problems (a green suite can lie):
    - a temporary class with `dd()`, `env()` and no strict types failed 3 architecture rules, then was removed;
    - a temporary break in `openapi.yaml` failed the contract test, then was restored;
    - a badly formatted temporary file made `check.ps1` exit 1 naming the Pint step, then was removed.
12. Versions (verifier): PHP 8.5.13 with pcntl, posix, pdo_pgsql, redis, intl, gd, zip, bcmath, exif, sodium; Composer 2.10.3; Laravel 13.46.0; PostgreSQL 18.7 with btree_gist and pg_trgm in both databases; Valkey 9.2.1 appendonly; no `.env` file tracked by git.

## Problems found and fixed during verification (each with a test written first where code changed)

1. CI first run: 12 page tests failed because tests ran before the frontend build. Build now runs first in CI and `check.ps1`.
2. Security review 1: `/health` was public and ran real checks per call. Now token-only (404 otherwise), results reused for 10 s, `/up` public.
3. Storage check took 11.7 s with Garage down (S3 retries). Now about 4 s.
4. Verifier round 1: a repeat call within 10 s gave 500 (cached objects cannot be rebuilt, `cache.serializable_classes` false). The cache now holds plain values. Test 1e8cef9 failed with the 500 first.
5. Verifier round 2: moving the token check before `throttle` had no effect (Laravel's middleware priority), so a no-token burst locked out the monitor. Limits moved inside `EnsureHealthAccess`. Test fe777f8 failed first.
6. Security review 2: wrong-token guesses were not limited after step 5. Now 10 a minute per IP, then lockout. Test fe777f8.
7. Verifier round 3: Valkey down gave 500 (the limiter read Valkey before any check). Test e79f7fb failed first.
8. Verifier round 4 and security review 3: the web `/health` died in the Valkey session; the step-7 fix also lifted the guessing limit during an outage. Web route dropped, counts moved to the file store. Test 574b512 failed first.
9. My own process slips, now in the repo CLAUDE.md: one commit made in the same command chain as a failing `check.ps1`; Pint edited a committed failing test three times (style only), so Pint now runs before the test commit; commit 6221591 says "verify-WP-01.md final" but the file write had been refused, so this file landed in the next commit.

## UI
Starter-kit screens only (replaced by the Figma design in WP-06 and WP-07): `evidence/wp-01/wp01-home.png`, `wp01-login.png`, `wp01-horizon.png`. No health screenshot (JSON behind a header token, departure 14).

## Verifier subagent (fresh context, 5 rounds)

- Round 1 at 017acc4: NOT VERIFIED (repeat-call 500, item 4 above).
- Round 2 at 3604510: NOT VERIFIED (throttle order, item 5).
- Round 3 at 4521523: NOT VERIFIED (Valkey down 500, item 7).
- Round 4 at e5e6b47: NOT VERIFIED (web `/health` 500 through the session, item 8).
- Round 5 at 89bf657: **VERIFIED.** Its summary: one route only; Valkey stopped gives 503 in 11.88 s naming `cache`, `queue`, `calls`; 10 wrong tokens 404 at about 0.12 s each, then the right token 404 until the window ends; no-token burst never counts; right token 30 a minute then 429; failing tests at 574b512 failed for the stated reasons and are unchanged since; `check.ps1` exit 0, 80 passed; CI green (run 48266524287); departures 19 to 21 honest. Nits taken into departure 22 and the OpenAPI 404 text.

## Not checked
- `vp check` exited 5 with no message in 2 of about 9 `check.ps1` runs early on 9 Dec (never when run alone, 0 of 12; not seen in the later runs). Cause unknown; recorded in CLAUDE.md. CI on Linux passed every time.
- The per-IP separation of the limits (a guesser on one IP not affecting a monitor on another): every local caller reaches the container from the same bridge IP.
- That the Horizon compose health check turns unhealthy when Horizon stops (not forced).
- Reachability from a phone or another PC (ports are 127.0.0.1 only, on purpose for now).
- LiveKit calls, TURN, Egress, TLS for the file store: WP-16. Deploy points (monitor timeout, TrustProxies, limiter file prune): departures 20 and 22.
