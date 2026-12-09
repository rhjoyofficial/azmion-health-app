# Azmion health app (working name BioHealth)

Telemedicine for Bangladesh: patient app + doctor app (Android and iOS, Flutter), website, doctor console and admin (Laravel + PostgreSQL + React via Inertia), LiveKit calls, a small AI service. Test data only for now.

## How this project runs
- Every change follows the SDLC in `sdlc/`: requirements, intent, spec, build readiness, a plan per work package, then code, test, verify. No stage starts without the product owner's gate word.
- Current record: `sdlc/0001-health-app-build/` (requirements, intent, spec and build readiness accepted; building work package by work package, see `plan-WP-NN.md`).
- Before any work: `git pull` first (several people work here). Read `CLAUDE.md` (commands, ports, conventions) and `REVIEW.md` (how pull requests are reviewed).
- Planning files, research and audit live in the root, `research/` and `audit-2026-12-04/`; their builders are in `build/`.

## Where the code lives
- `apps/server`: Laravel 13 server with all web parts (React via Inertia) and the REST API (`/api/v1`, contract in `apps/server/openapi/openapi.yaml`)
- `infra/local`: Docker services for local work (see its README)
- `scripts`: `setup-local.ps1` (one-time local setup), `check.ps1` (every test and code check)
- Later: `apps/mobile` (Flutter, WP-27), `services/ai` (Python, WP-20)

## Start it (Windows, Docker Desktop running)
1. One time: `pwsh scripts/setup-local.ps1`, then the first-time lines in `CLAUDE.md`.
2. Every day: `docker compose -f infra/local/compose.yaml up -d`, then `cd apps/server` and `pnpm dev`.
3. Open http://localhost:58000. Before a pull request: `pwsh scripts/check.ps1`.
