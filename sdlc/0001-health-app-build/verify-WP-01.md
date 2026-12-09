# Verify: WP-01 Repo skeleton

- Change folder: `sdlc/0001-health-app-build/` · reads plan-WP-01.md accepted 9 Dec 2026 (13:30 Dhaka, Joy)
- Branch checked: `wp/01-repo-skeleton` (head before this file: ba744a6) · PR #3 (draft)
- Checked on Joy's PC, 9 Dec 2026, 13:35 to 15:05 Dhaka. Departures from the plan: plan-WP-01.md, last section (11 items).

## Checks run

| Check | Command | Expected | Result |
|---|---|---|---|
| All checks, one command | `pwsh scripts/check.ps1` | exit 0 | exit 0 (3 runs in a row); see note on `vp check` below |
| JS lint + format | `pnpm check` (Vite+) | clean | 73 files formatted, 0 lint errors in 64 files |
| TypeScript | `pnpm types:check` | 0 errors | 0 errors |
| Build | `pnpm build` | succeeds | built in 11.6 s |
| PHP style | `vendor/bin/pint --test` | clean | PASS, 81 files |
| Static analysis | `vendor/bin/phpstan analyse` (Larastan level 7) | 0 errors | No errors |
| Tests | `php artisan test --parallel` (PostgreSQL 18.7) | all pass | 73 passed, 214 assertions |
| CI on GitHub | PR #3, workflow `ci` | green | pass in 1 m 10 s (run 48259828844); first run failed and found a real gap (below) |

```
==> JS lint + format (Vite+)
pass: All 73 files are correctly formatted (815ms, 12 threads)
pass: Found no warnings or lint errors in 64 files (639ms, 12 threads)
==> TypeScript types
==> Production build
✓ built in 11.58s
==> PHP style (Pint)
    PASS   .......................................................... 81 files
==> PHP static analysis (Larastan level 7)
 [OK] No errors
==> PHP tests (Pest, parallel)
  Tests:    73 passed (214 assertions)
ALL CHECKS PASSED
```

## Proof items from the plan

1. Services (`docker compose -f infra/local/compose.yaml ps`): app, garage, horizon, mailpit, postgres, reverb, valkey all `Up (healthy)`; livekit and scheduler `Up` (no health check of their own; LiveKit is covered by the `calls` check below).
2. Health with access token, all ok (HTTP 200):
   ```
   {"status":"ok","checks":{"database":{"status":"ok","ms":25},"cache":{"status":"ok","ms":1},"queue":{"status":"ok","ms":1},"storage":{"status":"ok","ms":137},"mail":{"status":"ok","ms":5},"realtime":{"status":"ok","ms":1},"calls":{"status":"ok","ms":13}},"version":"dev"}
   ```
3. Garage stopped: HTTP 503, only `storage` fails; the log holds the reason (`File store refused the write`), the answer does not. After restart: 200.
4. Access: no token 404, wrong token 404, right token 200, `/up` public 200.
5. Horizon on Valkey: `Artisan::queue('inspire')` ran, Horizon API shows it `completed` on queue `default` (a tinker closure job also reached Horizon but cannot be rebuilt by a worker; that is a tinker limit, not ours).
6. Reverb on Valkey: a pusher-js client subscribed to `wp01-proof` received `{"via":"valkey pubsub"}` sent by Laravel; Valkey `PUBSUB CHANNELS` lists `reverb` and LiveKit's channels.
7. LiveKit: starts, logs `connecting to redis {"addr": "valkey:6379"}`, answers HTTP 200.
8. Speed (D-21), `/login`, 10 warm requests: before median 5.11 s (min 4.32, max 5.62); after `vendor` in a Docker volume median 0.22 s (min 0.21, max 0.24). Target under 0.3 s: met.
9. Vite on Windows with PHP in Docker: pages served on :58000 load `/@vite/client` and `app.tsx` from the Windows dev server; no console errors. Wayfinder runs artisan through Docker (about 10 s per run, only when routes or controllers change).
10. Rules really catch problems (a green suite can lie):
    - a temporary class with `dd()`, `env()` and no strict types failed 3 architecture rules, then was removed;
    - a temporary break in `openapi.yaml` failed the contract test, then was restored;
    - a badly formatted temporary file made `check.ps1` exit 1 naming the Pint step, then was removed.

## Problems found and fixed during verification
- CI's first run: 12 page tests failed because tests ran before the frontend build (they passed on this PC only because a build already existed). Fixed: build before PHP tests in CI and `check.ps1`.
- Security review (automated) on `/health`: was public and ran real checks per call. Fixed (token, 10 s cache, 404).
- Storage check took 11.7 s when Garage was down (S3 retries). Fixed to about 4 s.
- My own process slip: one commit (6cf97d1) was made in the same command chain as a failing `check.ps1`; the tree was green on the next three runs without changes, and the lesson is in CLAUDE.md.

## UI
Starter-kit screens only (replaced by the Figma design in WP-06 and WP-07): `evidence/wp-01/wp01-home.png`, `wp01-login.png`, `wp01-horizon.png`. No Figma comparison in this work package (nothing designed yet).

## Verifier subagent
(added below after its run)

## Not checked
- `vp check` exited 5 with no message in 2 of about 9 `check.ps1` runs (never when run alone, 0 of 12). Cause unknown; recorded in CLAUDE.md. CI on Linux passed.
- That the Horizon health check in compose turns unhealthy when Horizon stops (not forced).
- Horizon and Reverb are not yet reachable from a phone or another PC (all ports are 127.0.0.1 only, on purpose for now).
- LiveKit calls, TURN, Egress, TLS for the file store: WP-16.
