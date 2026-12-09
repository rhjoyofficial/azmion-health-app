# Plan: WP-01 Repo skeleton (server app, local services, checks)

- Change id: 0001-health-app-build, work package WP-01 (reads build-readiness.md accepted 9 Dec 2026; spec.md accepted 6 Dec 2026)
- Status: accepted (9 Dec 2026, 13:30 Dhaka, Joy, his words: "accept plan")
- Branch: `wp/01-repo-skeleton`. Departure (9 Dec): PR #1 and PR #2 were still open at "accept plan", so the branch is cut from `sdlc/0001-build-readiness` (stacked); its PR targets main and shows only WP-01 commits once #1 and #2 are merged
- Size: M (one to two days). Needs nothing from Joy except "accept plan" and the merges: no accounts, no keys

## What you get at the end (plain words)

An empty but complete Laravel + React project in `apps/server` that starts with two commands, runs on your PC with all its services in Docker, shows a working home page and sign-in page (Laravel's starter screens, replaced later in WP-06/WP-07), has a `/health` page that proves the database, cache, queue, file store, mail, live updates and call server are all reachable, and has one command that runs every test and code check. No business feature yet: that starts in WP-02.

## Requirements and layers

- Delivers: D-16 local services, D-17 / D-21 server in Docker, D-19 repo layout (server part), D-15 Valkey proven with Horizon, Reverb and LiveKit; NFR-05 health endpoint; FR-FND-13 OpenAPI file started (health endpoint only) with a contract test; NFR-11 architecture tests in place (layer rule skeleton, no debug calls); NFR-12 test tooling (Pest, parallel). Repo CLAUDE.md and REVIEW.md (build readiness section 3).
- Layers touched: infra (`infra/local`), server Http layer (one health controller), test and quality tooling. No Actions, models or tables yet.
- Global components reused: none yet (this WP is first). It creates the empty homes `app/Core` and `app/Modules` that WP-02 fills.
- Not in this WP: `apps/mobile` (WP-27), `services/ai` code (WP-20), LiveKit Egress and local TLS for the file store (WP-16), seed data (WP-05), replacing the starter kit's email sign-in (WP-07).

## Files that change (all NEW unless marked)

- `infra/local/compose.yaml`: services, all on host ports that do not clash with Laragon or anything else on this PC:
  - `postgres` (postgres:18.7, port 55432, extensions `btree_gist`, `pg_trgm` enabled by an init script)
  - `valkey` (valkey 9.2, port 56379, AOF on so queued jobs survive a restart)
  - `garage` (Garage 2.6 S3 store, port 53900; init script makes the layout, one access key, one `local-smoke` bucket)
  - `mailpit` (1.34, web 58025, SMTP 51025)
  - `livekit` (1.13.11, port 57880, uses Valkey as its bus; dev keys local only)
  - `app` (our PHP 8.5 image, `php artisan serve` on 58000), `horizon`, `reverb` (58080), `scheduler` (`schedule:work`): same image, same code mount
- `infra/local/php/Dockerfile`: official PHP 8.5 CLI image + extensions `pcntl posix pdo_pgsql redis intl gd zip bcmath exif sodium` + Composer 2.10. Version tags pinned, never `latest`.
- `infra/local/postgres/init.sql`, `infra/local/garage/garage.toml` + `init.sh`, `infra/local/livekit/livekit.yaml`
- `infra/local/.env.example` (ports, local-only dev passwords) and `infra/local/README.md` (start, stop, reset, what runs where)
- `apps/server/`: Laravel 13 from the official React starter kit (Inertia 3, React 19, TypeScript 5.9, Tailwind 4, Fortify, Wayfinder), created inside the `app` container. Then:
  - `composer.json`: + Pest 5.3 and pest-plugin-laravel 5.0 (replacing the kit's PHPUnit setup), Larastan 3.16, Horizon 5.52, Reverb, Sanctum 4.5, the S3 storage driver
  - `.env.example`: pgsql on `postgres`, Valkey for cache / queue / sessions / Reverb scaling, S3 disk on Garage, mail to Mailpit, `APP_TIMEZONE=Asia/Dhaka`, locale `bn` with fallback `en`
  - `routes/web.php` (changed): `GET /health` (JSON); `routes/api.php`: `GET /api/v1/health` (same answer, API form)
  - `app/Http/Controllers/HealthController.php` + `app/Support/Health/*`: one small check per dependency (database, cache, queue worker alive, file store write + read + delete, mail transport, Reverb port, LiveKit), each with a 2-second time limit; answer `{status, checks: {...}, version}`; HTTP 200 when all ok, 503 otherwise
  - `openapi/openapi.yaml`: OpenAPI 3.1 with the health endpoint and the shared error shape from spec/05
  - `tests/Feature/HealthTest.php`, `tests/Feature/OpenApiContractTest.php`, `tests/Architecture/RulesTest.php` (no `dd`/`dump`/`env()` outside config, strict layer folders ready for modules)
  - `phpstan.neon` (Larastan level 7), `pint.json`, kit's ESLint / Prettier kept
  - `vite.config.ts` (changed): Wayfinder `command` runs `php artisan wayfinder:generate` inside the `app` container (the plugin has a `command` option, checked in its docs 9 Dec); dev server on Windows
  - `app/Core/README.md`, `app/Modules/README.md`: one line each on what goes there (spec/01 section 3)
- `scripts/check.ps1`: ONE command, exits non-zero on any failure: Pint (test mode), Larastan, Pest (parallel), ESLint, TypeScript `--noEmit`, production Vite build, OpenAPI lint
- `.github/workflows/ci.yml`: the same checks on every PR (Ubuntu runner, PostgreSQL 18 + Valkey service containers, PHP 8.5, Node 24)
- `CLAUDE.md` (repo, under one page): commands, ports, conventions, "things Claude gets wrong" (first entry: commits use the repo identity with NO AI trailer and PR texts carry no AI line, even when a tool reminder suggests one; broken on 9 Dec); `REVIEW.md` from the SDLC template
- `README.md` (changed): how to start the project in two commands
- `.gitignore` (changed): `apps/server/.env`, `infra/local/.env`, storage and cache folders

## Order of work

1. `git pull`; confirm PR #1 and PR #2 are merged; cut `wp/01-repo-skeleton` from main.
2. Write the PHP image and compose file; check each host port is free; `docker compose up -d` for the data services; every health check green.
3. Create the Laravel app from the React starter kit inside the `app` container; run `npm ci` on Windows; first commit = the untouched kit (so later diffs show only our changes).
4. Point `.env.example` at the Docker services; migrate the kit's own tables into PostgreSQL 18.7; open the home page.
5. Swap PHPUnit for Pest 5, add Larastan and Pint config; the kit's own tests pass under Pest.
6. Install Horizon, Reverb and Sanctum; start the `horizon`, `reverb` and `scheduler` services; dispatch one test job and see Horizon run it on Valkey; send one test broadcast through Reverb on Valkey; LiveKit starts on Valkey and answers. (Valkey failing any of the three = switch to Redis 8.12, a one-line change, and record it in build-readiness D-15.)
7. Health endpoint with its checks, OpenAPI file, contract test, health tests (including "file store down gives 503").
8. Architecture tests; Wayfinder command through Docker; Vite hot reload on Windows serving pages from the container.
9. Speed check (D-21): time the home page and `/health` 20 times warm. Target: median under 300 ms. If slower, move `vendor` into a Docker volume and measure again; last resort, the repo into the WSL file system (I would stop and ask you before that, because it moves the working folder).
10. `scripts/check.ps1` and the CI workflow; push; CI green.
11. Repo CLAUDE.md, REVIEW.md, README; `verify-WP-01.md` with the outputs pasted; fresh verifier subagent; PR for you.

## Risks

- Riskiest step: step 9, speed of Windows files seen from Docker. Measured with real numbers, fallbacks in order; the WSL move only with your OK.
- Two halves on two systems (Vite on Windows, PHP in Linux): the Wayfinder command and hot reload must cross over. The plugin's `command` option exists (docs checked); if hot reload still fails, Vite moves into the container as well (option kept, not taken now because it hides `node_modules` from your editor).
- Valkey vs Redis with Horizon, Reverb, LiveKit: proven in step 6, fallback ready.
- Garage needs a one-time layout and key setup: done by `init.sh`, repeatable, no manual clicks.
- The starter kit pins TypeScript 5.x and renames Vite: no blind upgrades (versions file traps 3 to 5).
- Options not taken: Laravel Sail (we need our own service list anyway, and Sail also moves Node into Docker); PHP on Windows (no `pcntl`, so no Horizon); a second clone of the repo inside WSL (two copies to keep in step).

## Proof (pasted into verify-WP-01.md)

- `docker compose -f infra/local/compose.yaml ps`: every service running and healthy.
- `curl http://localhost:58000/health`: `"status":"ok"` with all 7 checks ok; with Garage stopped: 503 and only `storage` failing.
- `pwsh scripts/check.ps1`: exit code 0, with the counts (tests passed, Larastan 0 errors, ESLint 0, tsc 0, build ok).
- Horizon dashboard on localhost shows the test job done; the Reverb test event received; LiveKit log shows it joined Valkey.
- Speed numbers from step 9 (median and slowest).
- Screenshots in Chrome: home page, sign-in page, `/health`, Horizon.
- CI run green on the PR; verifier subagent report with no open Important finding.

## Rollback

Nothing is live and main only changes when you merge. Before merge: close the PR and delete the branch; `docker compose -f infra/local/compose.yaml down -v` removes the containers and their test data. After merge: `git revert -m 1 <merge commit>`.

## Departures during the build (9 Dec 2026, recorded as they happened)

1. Branch stacked on `sdlc/0001-build-readiness` (PR #1 and #2 still open at "accept plan").
2. The React starter kit already ships Pest 5.4 (not PHPUnit), so no swap was needed.
3. The kit uses pnpm and Vite+ (`vp check` = oxlint + oxfmt) instead of npm and ESLint/Prettier: kept as shipped.
4. App time zone stays UTC (spec/02: store UTC, show Asia/Dhaka through `DhakaTime` in WP-02). The plan's `APP_TIMEZONE=Asia/Dhaka` was wrong; PHP and PostgreSQL are UTC too.
5. Garage creates its layout, key and bucket itself (`server --single-node --default-bucket`, Garage 2.3+), so no `init.sh`.
6. Health code lives in `app/Core/Health` (spec/01 layout has no `app/Support`). Check names: database, cache, queue, storage, mail, realtime (Reverb), calls (LiveKit).
7. Security review finding: `/health` was public and expensive. Now it needs the `X-Health-Token` header (closed outside local and tests when no token is set, 404 otherwise) and reuses results for 10 s; Laravel's `/up` stays the public liveness answer.
8. "OpenAPI lint" is a Pest test that validates the whole file with the parser already installed, instead of a separate tool.
9. Reverb scaling over Valkey pub/sub turned on, so D-15 is proven for Horizon, Reverb and LiveKit.
10. Speed check failed on the plain Windows mount (median 5.1 s); fallback 1 (`vendor` in a Docker volume) brought it to 0.22 s. The WSL fallback was not needed.
11. The storage check fails in about 4 s when Garage is down (two S3 calls of up to 2 s each), not 2 s.
12. Verifier finding (fixed): a repeat health call within 10 s returned 500, because cached `CheckResult` objects cannot be rebuilt (`cache.serializable_classes` = false, kept on purpose as an APP_KEY-leak guard). The cache now holds plain values; a test through the serializing file store was written first, failed for that reason (1e8cef9), then passed with the test file unchanged.
13. Rate limits moved inside `EnsureHealthAccess` (verifier round 2 and the security review, 9 Dec): a route `throttle` always runs first because of Laravel's middleware priority, so the first attempt to put the token check first had no effect. Now: no token = 404 and nothing counted; wrong token = counted per IP (10 a minute), past that every token from that IP gets 404 for a minute; right token = its own 30 a minute, then 429. Accepted trade-off: someone guessing from the monitor's own IP can lock it out for a minute. New setups get a 32-byte token (existing `.env` files keep theirs). Tests written first (fe777f8), failed for these reasons, then passed unchanged.
14. No screenshot of `/health`: it is a JSON answer behind a header token, proven with curl output in verify-WP-01.md instead.
15. Root `.gitignore` unchanged: its `.env` rule and the kit's `apps/server/.gitignore` already cover every file the plan named (verifier checked `git ls-files`).
16. The database and cache checks rely on the drivers' own time limits (no explicit 2 s), only the network checks use `health.timeout_seconds`. Revisit if a slow database ever stalls the answer.
17. `livekit` and `scheduler` have no compose health check: LiveKit is covered by the `calls` check, and the scheduler has no jobs until WP-02.

18. Wording: WP-02 fills `app/Core`; `app/Modules` stays empty until WP-03 (first module, build-readiness WP table). `app/Modules/README.md` says WP-03, which is right.
19. Verifier round 3 (fixed in two steps): with the cache (Valkey) down, health answered 500 because the rate limiter read Valkey before any check ran (present since 017acc4). Step 1 (e5e6b47) let the limits step aside on a cache error; the security review then showed that also lifted the guessing limit during an outage, and verifier round 4 showed web `/health` still died earlier, in the Valkey session. Step 2 (see 21): the counts moved to the file store and the web route was dropped. Which checks fail with Valkey down varies: `cache`, `queue` and `calls` always; `realtime` only if Reverb has restarted at that moment.
20. For the deploy WP, not this one: (a) with Valkey down the answer takes about 12 s (the cache read and the checks each wait for a Valkey timeout), so the monitor timeout must be at least 30 s or the Valkey timeouts must be cut; (b) behind a reverse proxy, TrustProxies must be set, or every caller shares the proxy's IP and about 10 wrong tokens a minute keep the monitor at 404.
21. One health route only: `/api/v1/health` (plan said `/health` too). The web group starts a session stored in Valkey, so a web health route answers 500 when Valkey is down, before any health code runs; monitors already use the API route (no cookies). `/up` stays the public liveness answer. Rate-limit counts live in the file store (`health.limiter_store`), never Valkey, so a Valkey outage neither breaks the answer nor lifts the guessing limit; with several app servers each keeps its own count. Tests written first (574b512), failed for these reasons, passed unchanged. Live with Valkey stopped: right token 503 in 11.8 s; after 10 wrong tokens even the right one got 404; `/up` 200.
22. For the deploy WP (verifier round 5 notes): the file store's counter is not atomic, so under php-fpm parallel wrong-token requests can get a few more than 10 tries a minute (defence in depth only, the token is 192+ bits); expired limiter files are removed only when read again, so add a prune of `storage/framework/cache/data` to the scheduler at deploy.
