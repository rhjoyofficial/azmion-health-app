# infra/local: services for local work

Everything the server needs runs here in Docker. Run all commands from the repo root.

## What runs
- postgres (PostgreSQL 18.7), port 55432: database `dorodi`, tests use `dorodi_test`; extensions `btree_gist`, `pg_trgm`
- valkey (Valkey 9.2.1), port 56379: cache, queues (Horizon), sessions and Reverb
- garage (Garage 2.6.0, S3-compatible), port 53900 (admin 53903): files; bucket `local-smoke`, plus the FileStore buckets `dorodi-<bucket>` (dev) and `dorodi-test-<bucket>` (tests) for vault, clinical-docs, recordings, replay-cache, staging, exports, public-media, backups, health-videos, intake. `pwsh scripts/setup-local.ps1` creates any that are missing (safe to run again). In Git Bash, garage commands need `MSYS_NO_PATHCONV=1` in front, for example `MSYS_NO_PATHCONV=1 docker compose -f infra/local/compose.yaml exec -T garage /garage bucket list`
- mailpit (1.34.1): web 58025, SMTP 51025, catches every mail
- livekit (1.14.1), port 57880: call server. No room opens without our server, and it rings `http://app:8000/webhooks/livekit` when somebody comes or goes
- livekit-valkey: the message bus of the call server and the recorder, in the network `calls`; nothing of ours is in it
- recorder (LiveKit Egress 1.16.0) and recorder-sender: only with `--profile recorder` (up to 2.5 GB of memory). They stand in the network `calls`, which has no way out, and their key can only write into the bucket `intake`. `pwsh scripts/setup-local.ps1` makes the key. Then set `LIVEKIT_RECORDER=true` in `apps/server/.env`
- film-cutter (ffmpeg 7.1.6 from Debian, `film-cutter/Dockerfile`): makes the two versions of a health video; no port, no network, no secret. It ends after each film and is started again, so `Restarting` in the status is normal
- pdf (Gotenberg 9.12.0 with Chromium, MIT licence, held by its digest): makes our own pages into PDFs, receipts today; no port, a network of its own that only horizon shares, no way out. Try it: `PdfContainerTest` says how
- ai (our own, `services/ai`, Python 3.14): the AI service with the practice AI; no port, a network of its own that only horizon shares, no way out, no password to anything. Try its walls: `pwsh scripts/check-ai-service.ps1`
- scanner (ClamAV 1.5.5, GPL-2.0, a program of its own beside ours) and scanner-updates: only with `--profile scanner` (1 GB of memory all the time and up to 3, so not by itself). The first looks for viruses in what people upload and stands in a network without a way out that only horizon shares; the second fetches the signatures and never sees a file. Then set `SCANNER_HOST=scanner` in `apps/server/.env` and start horizon anew. **Without it every uploaded file says "is being checked" and the health page has a red line**: that is right, not a fault. Its limits stand in `scanner/clamd.conf`
- app (PHP 8.5 image from `php/Dockerfile`), port 58000; horizon; reverb, port 58080; scheduler

All ports listen on 127.0.0.1 only. They differ from the usual ones because Laragon on this PC uses 5432, 6379, 8025 and 1025.

## Daily use
- Start: `docker compose -f infra/local/compose.yaml up -d`
- Stop (keeps data): `docker compose -f infra/local/compose.yaml stop`
- Status: `docker compose -f infra/local/compose.yaml ps`
- Logs: `docker compose -f infra/local/compose.yaml logs -f horizon`
- Wipe everything, including data (asks nothing, use with care): `docker compose -f infra/local/compose.yaml down -v`

## Secrets
`infra/local/.env` and `apps/server/.env` are made by `pwsh scripts/setup-local.ps1` with fresh random values. Local test values only; never committed, never reused anywhere else.

## Why vendor is a volume
PHP reading `vendor/` through the Windows folder made each page take about 5 s (measured 9 Dec 2026). In a Docker volume it takes about 0.22 s. After `composer require` or a fresh clone, refill it: `docker compose -f infra/local/compose.yaml run --rm app composer install`.
