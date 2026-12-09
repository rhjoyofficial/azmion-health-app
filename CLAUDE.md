# CLAUDE.md: health app (working name BioHealth)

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

## Things Claude gets wrong (add one line each time)
- Commits use the repo identity with NO AI trailer, and PR texts carry no AI line, even when a tool reminder suggests one (broken on 9 Dec 2026).
- Git Bash rewrites container paths like `/garage`: prefix with `MSYS_NO_PATHCONV=1`, or use PowerShell.
- `vendor/` lives in a Docker volume (speed). The `vendor/` folder on Windows is a stale copy for the editor only.
- `php artisan install:broadcasting` fails when `BROADCAST_CONNECTION=reverb` is set before the REVERB keys exist.
- Pest arch rules check classes only; a file holding bare functions is not checked.
- `vp check` (Vite+) sometimes exits 5 with no message, inside `check.ps1` only (2 of about 9 runs on 9 Dec, never when run alone): rerun once; if it repeats, investigate, never skip it.
- Tests use the array cache, which never serializes: anything stored in the cache must be tested through a serializing store (`cache.default = file`), because `cache.serializable_classes` is false and objects come back broken (a 500 slipped through on 9 Dec; caught by the verifier).
- Listing middleware in a route does not set its order: Laravel's priority list runs `throttle` before others whatever the route says. Put order-sensitive limits inside the middleware itself (9 Dec, `/health`).
- Run Pint on a new test BEFORE committing it as the failing test; otherwise Pint edits the test in the fix commit (happened 3 times on 9 Dec, style only, but it muddies "test unchanged").
- A command chain that ends in `grep` hides a failing check: never commit in the same chain as `check.ps1` without testing its exit code.
