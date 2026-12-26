# CLAUDE.md: health app (working name Dorodi)

Read this first in every session. Keep it under one page.

## Before any work
- `git pull` (Alhaz and Rahul also push). Never commit to `main`; one branch `wp/NN-name` and one PR per work package.
- SDLC record: `sdlc/0001-health-app-build/` (requirements, intent, spec, build-readiness, `plan-WP-NN.md`, `verify-WP-NN.md`). No code without Joy's "accept plan" for that work package.

## Commands (run from the repo root)
- First time: `pwsh scripts/setup-local.ps1`, then `docker compose -f infra/local/compose.yaml run --rm app composer install`, `... run --rm app php artisan key:generate`, `... run --rm app php artisan migrate`, then `cd apps/server; pnpm install`.
- Start: `docker compose -f infra/local/compose.yaml up -d`, then `cd apps/server; pnpm dev`. App: http://localhost:58000
- All checks (must pass before a PR): `pwsh scripts/check.ps1`
- Artisan / Composer: `docker compose -f infra/local/compose.yaml exec app php artisan <cmd>` (PHP runs only in Docker, D-21)
- Health: `curl -H "X-Health-Token: <HEALTH_TOKEN from apps/server/.env>" http://127.0.0.1:58000/api/v1/health` (monitors use the API route: no session); public liveness: `/up`. Use 127.0.0.1, not localhost: ports listen on IPv4 only and `localhost` tries IPv6 first (+0.2 s).

## Ports (127.0.0.1 only; Laragon owns the defaults)
app 58000, Reverb 58080, PostgreSQL 55432, Valkey 56379, Garage S3 53900 (admin 53903), Mailpit 58025 / SMTP 51025, LiveKit 57880 (RTC 57881 tcp, 57882 udp).

## Conventions
- Layers and modules: spec/01 sections 3 and 4; shared pieces in `app/Core`, features in `app/Modules/<Name>`; a module uses another only through its Actions or Events.
- Times stored in UTC, shown in Asia/Dhaka (spec/02). Money in whole taka, shown "500৳". Every business value is a setting.
- Tests on PostgreSQL (never SQLite). `declare(strict_types=1)` in our own code. No em dashes in text.
- Frontend tooling is Vite+ (`pnpm check`, `pnpm build`) with pnpm, not npm or ESLint.
- Use the Core kit (`apps/server/app/Core/README.md`), never a local copy: time from `Clock`, money as `Money`, every write `AuditLogger::audit()` in the same transaction, lists via `ListQuery`, ledger only via `LedgerPoster`, business values via `SettingsService`. Architecture tests enforce most of it.
- Use the web UI kit (`apps/server/resources/js/kit/`, gallery `/dev/ui-kit` on a developer PC), never raw colours or local copies (`kit/theme/no-raw-colours.test.ts` fails on a raw palette step, white, black or a hex value; extra theme tokens live in `resources/css/app.css`): tokens as Tailwind utilities (`bg-surface-card`, `text-text-primary`, `text-body`), words through `t()` from `lang/json/<namespace>/{bn,en}.json`, numbers, money and dates through the kit formatters (`useFormat()`), loading/empty/error/partial/offline through `StateBlock`. JS tests: `pnpm test` (Vite+, jsdom, axe); `pnpm test:browser` (headless Chromium: axe with contrast on in Light/Night x bn/en, keyboard walks, 360 px and 130 % text full-page screenshots and the page weight, written to `apps/server/node_modules/.cache/dorodi-evidence/` so the gate leaves the tree clean, or into `sdlc/0001-health-app-build/evidence/wp-06/` with `KIT_RECORD_EVIDENCE=1`; once per PC `pnpm exec playwright install chromium`; `PAGE_WEIGHT_REUSE=1` skips its gallery build on re-runs).
- A second worktree never uses `exec app` (that container mounts the main checkout): PHP via `docker compose -p dorodi -f <worktree>/infra/local/compose.yaml --env-file <main>/infra/local/.env run --rm --no-deps -T -e DB_DATABASE=<own db> app ...`, Wayfinder via `WAYFINDER_COMMAND` in the worktree's `.env`, checks via `pwsh scripts/check.ps1 -ServerPath ... -EnvFile ... -TestDatabase ...`.
- Run tests for one area on its own database: `docker compose -f infra/local/compose.yaml exec -T -e DB_DATABASE=dorodi_test_<name> app php artisan test --compact <paths>` (create it once with `exec -T postgres createdb -U dorodi dorodi_test_<name>`).

## Things Claude gets wrong (add one line each time)
- Commits use the repo identity with NO AI trailer, and PR texts carry no AI line, even when a tool reminder suggests one (broken on 9 Dec 2026).
- The public website builds every redirect and address from `APP_URL`, never from the request Host: open it through the address in `APP_URL`, or a redirect lands on another host.
- Git Bash rewrites container paths like `/garage`: prefix with `MSYS_NO_PATHCONV=1`, or use PowerShell.
- `vendor/` lives in a Docker volume (speed). The `vendor/` folder on Windows is a stale copy for the editor only.
- `php artisan install:broadcasting` fails when `BROADCAST_CONNECTION=reverb` is set before the REVERB keys exist.
- Pest arch rules check classes only; a file holding bare functions is not checked.
- `vp check` / `vp fmt` (vite-plus 1.8.0) on Windows sometimes exit 5 AFTER printing "pass": a crash on exit at the default 12 threads (5 of 50 runs; 0 of 110 at 4 or 1 threads; also outside check.ps1; `RAYON_NUM_THREADS` is ignored). `check.ps1` runs `check:fmt` + `check:lint` with `--threads=4`; retest when vite-plus is upgraded (13 Dec). `vp test run` (default workers) exited 0 in 50 of 50 runs on Windows (13 Dec, WP-06): no cap needed.
- Tests use the array cache, which never serializes: anything stored in the cache must be tested through a serializing store (`cache.default = file`), because `cache.serializable_classes` is false and objects come back broken (a 500 slipped through on 9 Dec; caught by the verifier).
- Listing middleware in a route does not set its order: Laravel's priority list runs `throttle` before others whatever the route says. Put order-sensitive limits inside the middleware itself (9 Dec, `/health`).
- Run Pint on a new test BEFORE committing it as the failing test; otherwise Pint edits the test in the fix commit (happened 3 times on 9 Dec, style only, but it muddies "test unchanged").
- A command chain that ends in `grep` hides a failing check: never commit in the same chain as `check.ps1` without testing its exit code.
- `migrate:fresh` drops tables, not SQL functions: write every function as `CREATE OR REPLACE FUNCTION`, or the second test run fails.
- RefreshDatabase never commits, so DEFERRABLE (commit-time) triggers never fire in a normal test: use `SET CONSTRAINTS ALL IMMEDIATE`, or a connection that really commits (the ledger parallel test).
- Rows written at one frozen `TestClock` instant have no defined order (UUIDv7 of the same millisecond): advance the clock between writes when a test checks order (flaky test, 12 Dec).
- Pest helper functions declared at file level are global: two test files with the same function name crash the whole suite (12 Dec). Prefix helpers with their area, e.g. `ledgerPost()`.
- Every page blank in the browser while the server answers 200: a stale `apps/server/public/hot` points at a Vite dev server that is not running. Delete the file (it is generated), or start `pnpm dev` (12 Dec).
- CI runs real Garage S3 through `scripts/ci-garage.sh` (FileStore tests need it). A new bucket = add it there, in `setup-local.ps1` and in phpunit.xml. Rehearsing that script in Git Bash needs `MSYS_NO_PATHCONV=1` (it rewrites `/garage`).
- Laravel's `timestamp()` / `timestampTz()` / `timestamps()` make precision 0 (whole seconds): always `timestampTz('x', 6)` / `timestampsTz(6)`; a time used as a match key rounded away broke idempotency (12 Dec). `SchemaConventionsTest` refuses anything else.
- A database guard that only LOCKS a row (`FOR UPDATE`, `FOR NO KEY UPDATE`) and then checks other rows fails at REPEATABLE READ: the second transaction checks with its old snapshot. Make it UPDATE the row (a no-op is enough), so the second one waits at READ COMMITTED and gets a serialization error above it; prove it with a two-connection race at both levels (12 Dec, last-adult rule).
- A partial UNIQUE guard keyed on a status list copied from the spec must cover EVERY status that holds the resource, and the rows it ties together must agree (same doctor, slot not void): try each status and each mismatch with raw SQL before calling the guard done (12 Dec, one live booking per slot).
- An `EXPLAIN` index test that names one index fails when two indexes serve the query: the planner's pick depends on statistics left by earlier tests. Accept every index that serves it, and run the suite serially as well as in parallel (12 Dec). A table whose pages outlive its rows (after a race test) also lets a filter-only index plus a Sort win: `Tests\Support\IndexPlan::of()` sets `enable_sort = off` (17 Dec) and refreshes the statistics of every table the query names; keep both, and explain through it.
- Two tables that point at each other (slots.booking_id <-> bookings.slot_id): enforce the agreement with a two-column FK `(booking_id, id) -> bookings (id, slot_id)` over a UNIQUE (id, slot_id), not with triggers. A trigger misses INSERT or races with plain reads; the FK covers every write path and PostgreSQL's FK locks serialise both sides (12 Dec, verifier round 3).
- A CHECK passes when its result is NULL: `CHECK (a = b * c)` accepts a row with c NULL. Spec CHECKs that compare nullable columns need `IS NOT NULL` or `coalesce` (five spec CHECKs had this hole in WP-04).
- PostgreSQL reports the CHECK whose name sorts first when a value breaks two: a data-driven test value must break exactly one CHECK.
- A referential action (ON UPDATE CASCADE, SET NULL) runs at once even on a DEFERRABLE FK; only the check is deferred. And RefreshDatabase never commits: fire deferred checks with `SET CONSTRAINTS ALL IMMEDIATE`.
- Parallel schema agents on one working tree break each other's `migrate:fresh`: give each its own migration folder loaded only in its own runs (plan-WP-04 R10), and keep cross-group columns as plain uuids until the lead joins them.
- A no-op UPDATE used as a row lock must name a column that is no key (`SET updated_at = updated_at`): `SET id = id` takes the FULL row lock, which blocks every foreign-key check against that row and deadlocked the phone move (19 Dec, R4-M1). And a serialization failure (40001) inside a NESTED `DB::transaction` is not run again by the outer one in the bare framework (it arrives as a DeadlockException with code 0): Core binds `NestedConcurrencyErrorDetector` for that; keep it.
- `DB::transaction($work, 2)` (and `SecondStepLock::run`) runs the closure again after a serialization failure or deadlock: re-read inside it, after the lock, every model it saves. A model loaded before it and saved in a rolled-back first run believes its values are stored, so the second run writes only what differs, or nothing (19 Dec, R5-L1: an admin reset reported success and the old PIN still worked).
- A web form test must post as the page does, with `X-Inertia: true`: only then does a refusal come back as a 303 with the problem flashed; a plain post gets problem+json 422 (19 Dec).
- The query builder drops microseconds from a Carbon value (it writes `Y-m-d H:i:s`), while `now()` in SQL keeps them: two set-once timestamps written in the same second can trip a strict time CHECK (`b > a`) or compare wrongly. Write the time in SQL, or format it with `.u`, and make a test's times differ by a whole second (13 Dec, WP-05 group C).
