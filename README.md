# Azmion health app (working name BioHealth)

Telemedicine for Bangladesh: patient app + doctor app (Android and iOS, Flutter), website, doctor console and admin (Laravel + PostgreSQL + React via Inertia), LiveKit calls, a small AI service. Test data only for now.

## How this project runs
- Every change follows the SDLC in `sdlc/`: requirements, intent, spec, build readiness, a plan per work package, then code, test, verify. No stage starts without the product owner's gate word.
- Current record: `sdlc/0001-health-app-build/` (requirements accepted, intent accepted 5 Dec 2026; next: spec).
- Before any work: `git pull` first (several people work here).
- Planning files, research and audit live in the root, `research/` and `audit-2026-12-04/`; their builders are in `build/`.
