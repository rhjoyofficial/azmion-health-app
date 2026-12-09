# Build readiness: Azmion health app (working name BioHealth), spec 0001

- Change folder: `sdlc/0001-health-app-build/` · Stage: 3a Build readiness (once per product, before the first plan.md) · Owner: Joy
- Reads: requirements.md (accepted 5 Dec 2026, CR-01..CR-14 to 6 Dec), intent.md (accepted 5 Dec 2026, CR-13 note 6 Dec), spec.md (accepted 6 Dec 2026, 14:25 Dhaka)
- Status: accepted (9 Dec 2026, 12:47 Dhaka, Joy). Updated 9 Dec before the gate: D-17 Docker, D-21 server in Docker, environment recheck

## 1. Read-back (understanding check)

1. We build a telemedicine service for Bangladesh, working name BioHealth (a setting): a public website, patient web, doctor console, admin panel, a patient app and a separate doctor app (Android + iPhone), a call server and a small AI service.
2. Everything runs on test data only: sample doctors, sample patients, sandbox payments, fake AI first. No deployment, hosting, real patients or legal answers in this build (intent, out of scope).
3. Must-haves: sign-up with phone code + PIN, families and caregivers, consent (two ticks, AI listens silently, D1), find and book a doctor or join the instant GP queue, video/audio call recorded in full on our own server, AI drafts for the doctor (doctor signs), e-prescription PDF with QR and timing pictograms, health vault, payments in whole taka with a ledger, wallet, dues, tokens and loyalty, notifications, admin for every staff role, health videos, partner services, Bionic perks.
4. Hard rules: every business value is an admin setting (BR-08); money is integer whole taka, rounded half up by one rule, shown "500৳" (BR-11, Joy 6 Dec); audit log on every health, money, consent and role change; deny by default; Bangla first for patients, Latin digits; AI never prescribes; danger signs show emergency help first.
5. Build order (CR-13): website first (the Laravel server with all web surfaces: public site, patient web, doctor console, admin), then the patient app, then the doctor app, then both apps tested together.
6. Size: 174 FR, 315 screens, 63 flows, 177 tables, 405 endpoints, 196 settings (spec.md section 1).
7. Claude does all design, code and tests; Joy gives every gate word and merges; Alhaz and Rahul review; ideas and approval from Dr. Moin through Joy (intent Q3).

Read-back result: no gap or contradiction found that needs a new CR. Two readings for Joy to confirm at this gate (marked ASSUMPTION in section 4): "website first" covers every web surface including the doctor console and admin, so a full consult can be tested in two browsers before any app exists; and the 8 spec assumptions AS-01..AS-08 stand.

## 2. Technologies fixed

Checked 6 Dec 2026 against the official registries and release pages (full table with source URLs: `build-readiness-versions-2026-12-06.md`). Pin exact versions in lock files; nothing changes after this gate without a CR.

| Layer | Tool | Version fixed | Why / constraint |
|---|---|---|---|
| Server language | PHP | 8.5.x (8.5.13 now) | Laravel 13 supports 8.3 to 8.5; 8.6 is too new; Pest 5 needs 8.4+. Runs in the Docker server image (D-21, 9 Dec); the PC's Windows PHP 8.4.12 is not used for this project |
| Server framework | Laravel | 13.x (13.45.0 now), from the official React starter kit | security fixes to 17 Mar 2028 |
| Server packages | Horizon / Reverb / Sanctum | 5.52 / 1.14 / 4.5 | queues dashboard, realtime, mobile tokens |
| Server tests + quality | Pest 5.3 + pest-plugin-laravel 5.0, Larastan 3.16 (PHPStan 2.4), Pint 1.32 | as listed | the starter kit ships PHPUnit; we add Pest in WP-01 |
| Web | Inertia 3 (inertia-laravel 3.8, @inertiajs/react 3.11), React 19.3, TypeScript 5.9 (not 7 yet), Vite 8.4, Tailwind CSS 4.3 | as listed | starter kit stack; TypeScript 7 only after a test |
| Web runtime | Node.js | 24 LTS (24.21.0 installed) | Vite 8 needs 22.12+; 26 LTS later by CR if needed |
| Database | PostgreSQL | 18.7 | 19.0 is a fresh x.0; move after 19.1 or 19.2 |
| Cache, queues, realtime scaling | Valkey | 9.2.1 (BSD) | D-15 |
| Object storage (local) | Garage | 2.6.0 (S3-compatible) | D-14; MinIO community edition is archived and unmaintained since Oct 2025 |
| Calls | LiveKit server / Egress | 1.13.11 / 1.15.0 | self-hosted; Egress writes to any S3-compatible store |
| Calls from Laravel | own small token + webhook client on a JWT library | n/a | there is no official LiveKit PHP SDK; the community one is old (spec/09 BR-2); room and egress control runs from the Python service with the official SDK |
| AI service | Python 3.14 (3.14.7 installed), FastAPI 0.165.2 (pinned, still 0.x), livekit-agents 1.9.1, livekit-api 2.0.1 | as listed | Agents needs Python 3.10 to 3.15 |
| Mobile | Flutter 3.50.2 / Dart 3.14.2 (installed = current stable), Melos 8.10.2, pub workspace | as listed | Flutter floor: Android API 24, iOS 15; our floor stays Android 10 (API 29) and iOS 15 (NFR-06) |
| Mobile packages | flutter_riverpod 3.5, go_router 18.1, dio 5.11, flutter_secure_storage 11.2, local_auth 3.0, firebase_core 5.2 + firebase_messaging 17.1, livekit_client 2.15, flutter_callkit_incoming 3.1.6 | as listed | D-13 |
| iPhone builds | Xcode 26+ with the iOS 26 SDK, on the Mac | required by Apple since 28 Apr 2026 | K5 |
| Payments | SSLCommerz API v4 sandbox, own small client | n/a | the official Laravel library is old (Laravel 5.6 to 10); every payment is confirmed through the validation API on the server |
| Local services | Docker Desktop 4.101 (WSL 2), Mailpit 1.34.1 | as listed | needs CPU virtualization ON (E1); Docker Desktop is free for small companies (under 250 staff and USD 10M revenue; recheck at install) |

## 3. SDLC model fixed

- Tier T2 for the product. Each work package (WP) runs Stage 3 plan.md -> code -> Stage 4 verify.md.
- Delivery model: iterative, one work package at a time in the order of section 5; a demo (screenshots or a short screen recording) and a gate after each phase (A website, B patient app, C doctor app). At most 2 work packages in parallel, only when their files do not overlap.
- Gate words: "accept build readiness" (this file, once), then per WP "accept plan" before code. No code before "accept plan" for that WP.
- Artifacts: `sdlc/0001-health-app-build/plan-WP-NN.md` and `verify-WP-NN.md` per work package; the repo CLAUDE.md (under one page) and REVIEW.md are written in WP-01.
- Branches: never commit to main. One branch per work package `wp/NN-short-name`, one PR per WP into main; Joy merges. Commits use the repo identity, no AI trailer.
- Review: Claude self-checks (tests, lint, screenshots), then a fresh-context verifier subagent reports against plan.md; Alhaz / Rahul may review the PR; Joy approves as code owner.
- Before every work session: `git pull` (Alhaz has write access).

## 4. Decisions closed

Every decision the build needs, with its answer and source. Business decisions are Joy's; technical ones are taken by the lead under his rule "take system ownership" and shown here for his gate.

| # | Decision | Answer | Source |
|---|---|---|---|
| D-01 | Stack | Flutter apps + Laravel + PostgreSQL + React via Inertia; LiveKit self-hosted; Python AI service | Joy J1/J2 (3 Dec), intent |
| D-02 | Build order | website (all web surfaces) -> patient app -> doctor app -> both together | CR-13 (6 Dec) |
| D-03 | Scope of "website first" | ASSUMPTION: includes public site, patient web, doctor console and admin, so the whole service is testable in browsers first | lead reading of CR-13, confirm at this gate |
| D-04 | Platforms | Android 10+ (3 GB), iOS 15+ (or the current Flutter floor, section 2), latest two browser versions | NFR-06, CR-01 |
| D-05 | Money | integer whole taka, half up, one shared rule, "500৳" on screens, "BDT" in chat/exports | FR-PAY-08, BR-11, Joy 6 Dec |
| D-06 | Tokens | own token book, 120 tokens = 1৳ default, value posted to money only at redeem | CR-09, C-22 default |
| D-07 | Dearer-doctor pass | patient agrees on screen first; wallet, then pay now, else due on the next booking | CR-08, default shown before "accept spec" |
| D-08 | Spec assumptions AS-01..AS-08 | stand as defaults until Joy changes one (each would be a CR) | spec/09 part E, accepted with the spec |
| D-09 | Adviser and Dr. Moin questions (Part B) | do not block the test build; defaults in the build | spec/09 part B |
| D-10 | AI | fake AI first behind the vendor interface; a test vendor only with made-up data and Joy's key | FR-AID-08, K3 |
| D-11 | SMS | none: codes show in a log screen in sample mode | K6, FR-ACC-01 |
| D-12 | Payments | SSLCommerz sandbox only | FR-PAY-01, K1 |
| D-13 | Flutter state management | Riverpod 3 (one Notifier per screen or flow = the "one controller per screen" layer of spec/01 4.2); Bloc not used | lead: less boilerplate for one builder, testable without widgets, current and maintained (checked 6 Dec) |
| D-14 | Local object storage | Garage 2.6 (single binary, S3 API); runs unmodified as its own service (AGPLv3 is fine for that); SeaweedFS 4.56 (Apache 2.0) is the fallback | lead: MinIO community is dead (archived Oct 2025); storage stays behind the S3 settings so hosting can change by config (FR-FND-10) |
| D-15 | Cache and queues store | Valkey 9.2 (BSD licence); WP-01 proves Horizon, Reverb and LiveKit on it; if any fails, Redis 8.12 (unmodified, its AGPLv3 option) | lead: no licence question for a commercial product |
| D-16 | Local services | Docker compose (`infra/local`) for PostgreSQL, Redis, object storage, LiveKit, Egress, mail catcher, AI service | spec/01 section 10 |
| D-17 | Where Docker runs | On this PC, Docker from WP-01 on (no native PostgreSQL install). Host ports differ from Laragon's 5432/6379/8025/1025, see section 10 | BR-1 (spec/09 part C); 6 Dec: virtualization OFF; 9 Dec: ON, Docker + PostgreSQL 18.7 container proven |
| D-18 | iPhone builds | on Joy's Mac with Xcode; push on iPhone needs a paid Apple Developer account (APNs); without it the iPhone app runs but gets no push | BR-3, K5 |
| D-20 | Incoming calls on a locked iPhone | CallKit rung by an Apple PushKit VoIP push (APNs), not by FCM; needs the paid Apple Developer account (K5); Android uses an FCM high-priority message + full-screen call notification | lead; confirm in the plan of WP-30 against Apple docs |
| D-21 | Where the Laravel server runs locally | In a Linux Docker container (PHP 8.5 image with pcntl, posix, pdo_pgsql, redis, intl, gd, zip): web, Horizon, Reverb, scheduler and the Pest tests. Node/Vite stays on Windows. WP-01 measures page time on the Windows bind mount; if too slow, `vendor` goes into a Docker volume, then (last step) the repo moves into the WSL file system. Laragon and Windows PHP are not used by this project | lead, 9 Dec: Packagist shows laravel/horizon 5.52 requires ext-pcntl + ext-posix; Laravel 13 docs: Pail and job timeouts need PCNTL; Windows PHP has no pcntl (checked: not loaded). Also gives dev/prod parity (the real server will be Linux) |
| D-19 | Repo layout | one private repo, `apps/server`, `apps/mobile` (pub workspace: patient_app, doctor_app, packages/core, packages/ui), `services/ai`, `infra/local` | spec/01 section 3 |

Open decisions that block the build: 0.

## 5. Work breakdown

Owner of every WP: Claude (build + tests); Joy (gate + merge); reviewers Alhaz / Rahul (optional per PR). Size: S under a day, M one to two days, L three days or more. Database first: the whole schema is built and tested (WP-03..05) before any screen.

### Phase A: website (server + all web surfaces)

| WP | What | Depends on | Size |
|---|---|---|---|
| WP-01 | Repo skeleton: Laravel app, React/Inertia, TypeScript, lint/format/static analysis, Pest, CI script, `infra/local` compose, repo CLAUDE.md + REVIEW.md, health endpoint | readiness gate | M |
| WP-02 | Core kit (`app/Core`): Money, Settings, Audit + access log, ids, pagination, idempotency, clock, Dhaka time, state machine, base policy, sample mode, file store, ledger poster, notifier; architecture tests for the layer and module rules | WP-01 | L |
| WP-03 | Schema part 1: M01 Foundation, M02 Accounts, M03 Doctors, M04 Booking (migrations, constraints, indexes, RLS where specified) + schema tests | WP-02 | L |
| WP-04 | Schema part 2: M05 Calls, M06 Prescriptions, M07 Vault, M08 Payments, M09 Notifications | WP-03 | L |
| WP-05 | Schema part 3: M10..M16 incl. tokens, loyalty, dues, health videos; all 196 setting definitions; sample data seeders (14 role logins + dependant, FR-FND-15) | WP-04 | L |
| WP-06 | Web UI kit: design tokens from Figma page 03, BrandTheme (colour tokens from settings, CR-12), layouts (website, patient web, console, admin, lite), DataTable, form fields, state blocks, dialogs, audit trail panel, i18n bn/en | WP-01 | L |
| WP-07 | Sign-in and security: phone code (log screen), PIN, two-step rules (CR-05), devices, roles and permissions, staff second step, session rules, rate limits | WP-05, WP-06 | L |
| WP-08 | Accounts: profiles, family adults + dependants, caregivers, consent (two ticks, withdraw AI listening CR-07), data rights | WP-07 | L |
| WP-09 | Admin core: settings editor, rule data, brand settings (CR-12), areas, CMS, roles admin | WP-07 | L |
| WP-10 | Public website: home, services, doctors, how it works, FAQ, blog, legal drafts, health videos public entry | WP-06, WP-09 | M |
| WP-11 | Doctors: registration, credentials, approval, specialities, fees, schedules, slots, roster, duty status | WP-08, WP-09 | L |
| WP-12 | Find and book + instant queue + intake + danger check + referrals + no-show | WP-11 | L |
| WP-13 | Payments (sandbox): checkout, SSLCommerz sandbox, ledger, refunds, wallet, dues + fee difference (CR-08), receipts/invoices, payouts, reconciliation | WP-12, K1 | L |
| WP-14 | Perks, tokens, loyalty, coupons, invites (CR-04, CR-09) | WP-13 | M |
| WP-15 | Notifications, reminders, support, complaints, reviews (admin approval), helplines | WP-12 | M |
| WP-16 | Calls: LiveKit tokens + webhooks, web call screens, full recording via Egress (CR-10 modes), replay rules, quality review | WP-12, Docker (E1) | L |
| WP-17 | Prescriptions: builder with Rx timing (CR-14), rule checks, sign by session, PDF A4 + QR verify, amend/cancel | WP-16 | L |
| WP-18 | Vault: uploads with reduce-preview-confirm, timeline, observations, critical value alerts, sharing | WP-08 | M |
| WP-19 | Doctor console: queue, consult workspace, chats inbox, templates/favourites, earnings, stats, emergency cancel/pass/reschedule | WP-16, WP-17 | L |
| WP-20 | AI service (Python): fake AI, vendor interface, silent transcriber agent, drafts (SOAP, Rx, care plan) with confidence + source lines, diffs | WP-16 | L |
| WP-21 | Patient AI helper: general info, doctor finder, report reader (switch), medicine explainer ON (CR-06), danger triage, hand-off to duty doctor | WP-20, WP-15 | M |
| WP-22 | Services: partner labs, pharmacy, nursing, clinics, packages, plans, claims; partner lite admin | WP-13 | M |
| WP-23 | Health videos (CR-11): topics, upload, transcode + low-data rendition, admin approval, reports, player | WP-09, WP-11 | M |
| WP-24 | Operations, finance and reports: health worker lite, payout runs, recon queues, reports, exports | WP-13, WP-19 | M |
| WP-25 | Data rights, retention jobs, backups + restore proof, monitoring endpoints, fraud rules | WP-08, WP-16 | M |
| WP-26 | Phase A end-to-end: every web flow on seed data in two browsers, full trace check, verifier, demo for Joy | all above | M |

### Phase B: patient app (Flutter)

| WP | What | Depends on | Size |
|---|---|---|---|
| WP-27 | Mobile workspace: pub workspace + Melos, packages/core (API client from OpenAPI, auth store, realtime, money/date, i18n) and packages/ui (tokens, widgets, states), flavours, CI build | WP-26 | L |
| WP-28 | Patient app: start, sign-up, PIN/app lock, consent, profile, family, settings | WP-27, K4 | L |
| WP-29 | Patient app: find and book, queue, pay, wallet, dues, tokens | WP-28 | L |
| WP-30 | Patient app: calls (Android full-screen call, iOS CallKit), recording notices, replay | WP-29, K2 | L |
| WP-31 | Patient app: prescriptions with pictograms, reminders, vault, AI helper, services, perks, health videos, notifications | WP-30 | L |
| WP-32 | Patient app end-to-end on a real Android phone and an iPhone; verifier; demo | WP-31, K5 | M |

### Phase C: doctor app (Flutter) and both together

| WP | What | Depends on | Size |
|---|---|---|---|
| WP-33 | Doctor app: shell, sign-in, app lock (CR-03), duty status, today, queue | WP-32 | M |
| WP-34 | Doctor app: calls, AI brief and drafts, prescription builder + sign, chats | WP-33 | L |
| WP-35 | Doctor app: earnings, withdrawals, schedule, leave, my videos, settings, night mode | WP-34 | M |
| WP-36 | Both apps together: full consult patient app <-> doctor app on two phones (Android + iPhone), trace check, verifier, final demo | WP-35 | M |

## 6. Layers

Server (Laravel), from spec/01 section 4.1: Http (controllers thin, Form Requests validate, Policies authorise, Resources shape JSON) > Actions / Services (one business operation per Action; all business rules live here only) > Domain models (casts, states, scopes, DTOs) > Eloquent / query builders > PostgreSQL. Events + queued Jobs for slow work (PDF, transcode, AI, notifications, payouts). A module calls another module only through its public Actions or Events; architecture tests enforce it.

Web (React via Inertia): Pages (one per screen id) > Layouts > shared Components (UI kit) > lib (api, money, dates, i18n). No business rule in the browser except display helpers; the server decides.

Mobile (Flutter), from spec/01 section 4.2: Presentation (screens per PA/DA id, ui widgets) > State (one controller per screen or flow) > Domain (entities, use cases) > Data (repositories, generated API client, offline cache, realtime). Screens never call the API directly.

AI service (Python): HTTP API (called by Laravel jobs only) > use cases (brief, transcript, drafts, helper answers) > vendor adapters (fake, self-hosted, external) ; the LiveKit agent joins calls silently and posts transcript segments back. It never writes to the database; Laravel stores everything.

## 7. Global components and generics (reuse first)

Inventory (built once in WP-02, WP-06, WP-27; every plan.md names what it reuses):
- Server `app/Core`: Money, SettingsService, RuleSetService, AuditLogger, AccessLogger, BasePolicy, HasPublicUuid, Paginated + list query (filters, sort, cursor or page), Idempotency middleware, FileStore, LedgerPoster (money and token books), StateMachine, Notifier, SampleMode, Clock, DhakaTime/DateFormat (spec/01 section 6.1).
- Web: BrandTheme, DataTable (server pagination, filters, export), FormField family (phone, money in whole taka, date DD/MM/YYYY, file with reduce-preview-confirm), StateBlock (empty, loading, error, partial), ConfirmDialog (with reason), AuditTrail, SettingEditor, VideoPlayer, Rx timing pictograms (from Figma component set 109:2442).
- Mobile `packages/core` + `packages/ui`: ApiClient, AuthStore (several accounts, quick switch), AppLock (both apps), RealtimeClient, call engine, money/date/i18n helpers, design tokens, widgets and states, Rx timing pictograms.
- Rule: a piece two modules need is built once in the kit, never copied. Copy found in review = Important finding.

## 8. Conventions

- Names: plain English; screen ids in file names (`PA-28-payment-summary`); settings keys exactly as spec/08 (for example `tokens.per_taka`); tables and columns as spec/02.
- API: REST under `/api/v1`, JSON, cursor pagination envelope `{data, meta, links}`, errors `{error: {code, message, fields}}` with the codes in spec/05; `Idempotency-Key` on money and signing calls; OpenAPI file is the contract, mobile client generated from it.
- i18n: one key set (`bn`, `en`) shared by web and mobile; Bangla first for patient surfaces; Latin digits by default; money "500৳".
- Commits: `wp-NN: <what>`; one PR per WP; no secrets in git (`.env` ignored; Joy fills keys).
- Tests: Pest Unit / Feature per module / Architecture; Flutter unit + widget + integration; a test per money rule and clinical rule (NFR-11); seed data covers every FR (NFR-12).
- Text: no em dashes; dates DD/MM/YYYY; Asia/Dhaka.

## 9. Definition of done (every work package)

Tests green with the command output pasted in verify-WP-NN.md; lint and static analysis 0 errors; screenshots of each screen next to its Figma frame (2 to 3 rounds in Chrome); FR trace for the WP updated; verifier subagent report with no open Important finding; repo CLAUDE.md updated if a lesson came up; PR open for Joy.

## 10. Environment ready

Checked on this PC 6 Dec 2026: PHP 8.4.12 (Laragon also has 8.3.33), Composer 2.10.3, Node 24.21.0, npm 11.19.0, Python 3.14.7, Git 2.55.0, Flutter 3.50.2 / Dart 3.14.2, Docker CLI 29.8.0 (daemon cannot run: CPU virtualization is OFF in the firmware), no local PostgreSQL or Redis, 32 GB RAM.

Rechecked 9 Dec 2026, 12:20 Dhaka: CPU virtualization is now ON (AMD SVM, hypervisor present). Docker Desktop 4.102.0 runs (engine 29.10.1, Compose 5.8.1, WSL 2 `docker-desktop`, 12 CPUs, about 16 GB for WSL by default). Proven: `hello-world` ran, and a `postgres:18` container started and answered `PostgreSQL 18.7`, then was removed. Android emulator: WHPX installed and usable. Correction to the 6 Dec line: Laragon already runs its own PostgreSQL (5432), Redis 5 (6379) and Mailpit (8025/1025) for other projects, so `infra/local/compose.yaml` must publish this project's services on other host ports (for example 55432, 56379, 58025, 51025); WP-01 fixes the exact numbers and keeps them in `.env`.

Still missing on this PC (9 Dec), each with the WP that needs it: Android SDK command-line tools + accepted SDK licences (`flutter doctor` shows both; Joy ticks the tools in Android Studio SDK Manager and runs `flutter doctor --android-licenses` himself, by WP-27); an emulator image (Claude, WP-27); Melos (Claude, WP-27); cloudflared quick tunnel, no account, so the SSLCommerz sandbox can reach this PC for payment confirmations (Claude, WP-13); Firebase CLI + FlutterFire CLI (Claude installs, Joy signs in once, WP-30); LiveKit CLI `lk` (optional, Claude, WP-16). Not checkable from here: the Mac (Xcode 26+, Flutter 3.50.2, how Claude works on it), asked before WP-30. Disk 205 GB free on C (Docker), 677 GB on H; 32 GB RAM.

- Repo: private github.com/rhjoyofficial/azmion-health-app; main protected by habit (PR only).
- Local run (after WP-01): `docker compose -f infra/local/compose.yaml up -d`, then `php artisan serve` + `npm run dev` + Horizon + Reverb (one `composer dev` script).
- Test command (after WP-01): `php artisan test` (Pest, parallel), `npm run lint && npm run typecheck`; later `melos run test`.
- Sample data: `php artisan sample:seed` (local/testing only, sample mode on).

Things only Joy can do (Claude never types secrets or creates accounts):

| # | What | Needed by | Note |
|---|---|---|---|
| E1 | Turn on CPU virtualization (Intel VT-x / AMD SVM) in the BIOS, then Docker Desktop with WSL 2 | WP-16 (calls and recording); best before WP-01 | DONE, checked 9 Dec 2026: virtualization ON, Docker runs, emulator acceleration usable |
| K1 | SSLCommerz sandbox store (store id + password into `.env`) | WP-13 | free test account |
| K2 | Firebase test project (Android `google-services.json`, iOS `GoogleService-Info.plist`) | WP-30 | free |
| K3 | AI test vendor key | after WP-20 (fake AI first) | made-up data only |
| K4 | Android phone with USB debugging | WP-28 | he has one |
| K5 | Mac with Xcode 26+; paid Apple Developer account (USD 99 a year) for iPhone push AND for ringing incoming calls on a locked iPhone (D-20) | WP-30 / WP-32 | he has a Mac and an iPhone; without the account the iPhone app works but cannot ring or push |
| K6 | SMS sender | not needed now | codes show in the log screen |

## Gate
- [x] Accepted by Joy on 9 Dec 2026, 12:47 Dhaka (chat). His words: "accept build readiness and others all accept plan". Read as: build readiness accepted, D-03 and D-21 confirmed, and every default on ANSWERS-TECH-TOOLS-2026-12-09.html section 4 accepted (results cadence, reviews optional, pace, AS-01..AS-08). Not read as an advance "accept plan" for plans not yet written: SDLC rule 1, each plan-WP-NN.md still gets its own "accept plan".
