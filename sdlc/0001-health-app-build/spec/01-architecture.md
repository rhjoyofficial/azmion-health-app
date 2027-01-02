# 01 Architecture: Azmion health app (working name Dorodi)

- Change: `sdlc/0001-health-app-build/` · Tier T2 · Stage 2 Design · owner of this file: A1 spec-core
- Inputs: `requirements.md` (174 FR after the spec review CRs of 6 Dec, CR-03..CR-14; accepted 5 Dec 2026), `intent.md` (accepted 5 Dec 2026), `DESIGN-PLAN-0001.md` section 3 (fixed decisions), research R2, R4 and audit A2.
- Companion files: `02-data-model.md` (every table), `08-settings-rules.md` (settings and rule data). Security detail, the API list and the AI design live in A2's files (`03-permissions-security.md`, `05-api.md`, `07-ai.md`); this file only names where they plug in.
- Exact versions are NOT fixed here (that is build readiness, Stage 3a). This file names the technology and the capability.
- Build order (CR-13, Joy 6 Dec): website and patient web first (with the admin panel and doctor console it needs), then the patient app, then the doctor app. The server modules are shared, so the order changes which client is built first, not the design.

## 0. Facts checked in current docs (5 Dec 2026, context7)

| # | Fact used in this design | Source read | Checked |
|---|---|---|---|
| F1 | Laravel's `HasUuids` trait generates UUIDv7 ids by default (time-ordered, good for B-tree indexes); `Str::uuid7()` exists | Laravel 13.x docs, eloquent.md + strings.md | checked 5 Dec 2026 |
| F2 | Laravel `encrypted` cast encrypts a column with the app key; the column must be TEXT; encrypted values cannot be searched; `APP_PREVIOUS_KEYS` allows key rotation | Laravel 13.x eloquent-mutators.md, encryption.md | checked 5 Dec 2026 |
| F3 | Laravel queued jobs support `tries`, `backoff` (array = stepped backoff), `retryUntil` / `RetryFor`, `ShouldBeUnique` (needs an atomic-lock cache such as Redis); Horizon supervises Redis queues | Laravel 13.x queues.md, horizon.md | checked 5 Dec 2026 |
| F4 | Laravel Reverb scales horizontally through Redis pub/sub (`REVERB_SCALING_ENABLED=true`); private channels are authorised by `Broadcast::channel` callbacks; events implement `ShouldBroadcast` | Laravel 13.x reverb.md, broadcasting.md | checked 5 Dec 2026 |
| F5 | PostgreSQL has a native `uuidv7()` function and `uuid_extract_timestamp()` | PostgreSQL current docs, functions-uuid | checked 5 Dec 2026 |
| F6 | PostgreSQL exclusion constraints with `btree_gist` reject overlapping ranges for the same key (`EXCLUDE USING gist (doctor_id WITH =, during WITH &&)`); temporal `UNIQUE (... WITHOUT OVERLAPS)` behaves the same way | PostgreSQL current docs, rangetypes, ddl-temporal-tables | checked 5 Dec 2026 |
| F7 | PostgreSQL declarative partitioning (`PARTITION BY RANGE`); a primary key or unique constraint on a partitioned table must include every partition-key column | PostgreSQL current docs, ddl-partitioning | checked 5 Dec 2026 |
| F8 | PostgreSQL row level security: `ALTER TABLE ... ENABLE ROW LEVEL SECURITY` + `CREATE POLICY`; with RLS on and no policy, default deny | PostgreSQL current docs, sql-createpolicy, ddl-rowsecurity | checked 5 Dec 2026 |
| F9 | `pg_trgm` GIN/GiST indexes serve `LIKE`/`ILIKE` searches that are not left-anchored; `jsonb` GIN indexes serve `@>` containment | PostgreSQL current docs, pgtrgm, datatype-json | checked 5 Dec 2026 |
| F10 | LiveKit Egress: `StartTrackEgress` is DEPRECATED; the replacement is `StartEgress` with a `MediaSource` and the `PASSTHROUGH` preset (one track to one file; video keeps its codec, audio becomes Opus in OGG). Composite recording uses `StartEgress` with a `TemplateSource` | docs.livekit.io egress API reference | checked 5 Dec 2026 |
| F11 | LiveKit Egress uploads to any S3-compatible store (`endpoint`, `force_path_style`), has a backup storage used after a failed upload, needs the same Redis as the LiveKit server, and runs as a Docker image | livekit/egress README + pkg/config | checked 5 Dec 2026 |
| F12 | LiveKit webhooks include `room_started`, `room_finished`, `participant_joined`, `participant_left`, `participant_connection_aborted`, `track_published`, `egress_started`, `egress_updated`, `egress_ended` | docs.livekit.io webhooks-events | checked 5 Dec 2026 |
| F13 | Dart pub workspaces: a root pubspec lists the packages; members carry `resolution: workspace`; one shared dependency resolution. Melos 7 relies on pub workspaces and keeps its config under `melos:` in the root pubspec (no `melos.yaml`) | Flutter 3.27 release notes; invertase/melos 7.8.2 docs | checked 5 Dec 2026 |

Facts taken from research without a fresh check are marked "(R2)", "(R4)" or "(A2)" where used. Anything not checked is written as ASSUMPTION.

## 1. System context

```mermaid
flowchart LR
  subgraph People
    P[Patient / family adult / caregiver]
    HW[Health worker]
    D[Doctor / duty doctor / duty supervisor]
    PU[Partner user: lab, pharmacy, nursing, clinic]
    ST[Azmion staff: operations, finance, content editor, medical lead, admin]
    AP[Approver: management, read only]
  end
  BH((Dorodi system))
  P -- patient app, website --> BH
  HW -- patient app / web, assisted mode --> BH
  D -- doctor app, doctor console --> BH
  PU -- partner screens in admin web --> BH
  ST -- admin panel --> BH
  AP -- dashboards, reports --> BH
  BH -- hosted checkout, IPN, refund API --> SSL[SSLCommerz sandbox]
  BH -- push --> FCM[Firebase Cloud Messaging]
  BH -- VoIP push for ringing on iPhone --> APNS[Apple Push Notification service]
  BH -- SMS text written to a log screen, no gateway now --> SMS[(SMS log)]
  BH -- email --> MC[Local mail catcher]
  BH -- prompts, transcripts: fake AI now, test vendor later --> AIV[AI vendor adapter]
  BSH[Sample Bionic shop data] -- perks flow IN only --> BH
```

Rules shown by the diagram: health data never flows to the Bionic side (FR-BNC-03, BR-09); there is no ad pixel or analytics vendor anywhere (BR-09); the SMS gateway is a log table until a real gateway is chosen (K6); every external system sits behind one adapter interface so it can be swapped by configuration.

## 2. Containers

```mermaid
flowchart TB
  subgraph Clients
    PA[patient_app - Flutter, Android + iOS]
    DA[doctor_app - Flutter, Android + iOS]
    WEB[Website + patient web - React via Inertia]
    DC[Doctor console - React via Inertia, works from 360 px]
    ADM[Admin panel - React via Inertia, all staff + partner screens]
  end
  subgraph Server[apps/server - Laravel]
    API[REST API /api/v1 - OpenAPI described]
    INR[Inertia web routes]
    WK[Queue workers - Horizon]
    SCH[Scheduler - cron jobs]
    RV[Reverb - WebSocket server]
  end
  PG[(PostgreSQL - all relational data)]
  RD[(Redis - queues, cache, locks, Reverb + LiveKit bus)]
  S3[(S3-compatible object storage - files, recordings, exports, backups)]
  subgraph Media
    LK[LiveKit server - SFU + embedded TURN]
    EG[LiveKit Egress - per-track recorder]
  end
  AI[services/ai - Python: AI service + LiveKit agent for silent transcription + egress control]
  PA & DA --> API
  WEB & DC & ADM --> INR
  PA & DA & WEB & DC --> RV
  PA & DA & WEB & DC -- WebRTC media --> LK
  API & INR --> PG
  API & INR --> RD
  WK --> PG & RD & S3
  SCH --> RD
  RV --> RD
  API -- room tokens --> LK
  LK -- webhooks --> API
  AI -- joins room as hidden participant --> LK
  AI -- start/stop egress --> EG
  EG --> S3
  EG -- shares Redis with LiveKit --> RD
  EG -- egress webhooks --> API
  WK -- jobs over HTTP, signed --> AI
  AI -- results callback, signed --> API
  WK --> FCM2[FCM / APNs]
  WK --> SSL2[SSLCommerz sandbox]
  WK --> MAIL[Mail catcher]
```

| Container | Technology (capability) | Holds state? | Talks to |
|---|---|---|---|
| patient_app | Flutter, one codebase for Android 10+ and iOS 15+ (NFR-06); LiveKit Flutter client; CallKit / Android full-screen call notification done in the app (A2: the LiveKit Flutter SDK does not do it) | local cache only (encrypted, FR-VLT-05) | API, Reverb, LiveKit |
| doctor_app | same Flutter workspace, separate app id and icon (FR-WEB-08); refuses a patient login | local cache only | API, Reverb, LiveKit |
| Website, patient web, doctor console, admin | React pages served by Laravel through Inertia; one Laravel app, separate route groups and layouts per audience | none | Laravel (same origin), Reverb, LiveKit (browser calls) |
| Partner portal + health-worker pages (lead decision G9) | live INSIDE the admin web app, each with its own small menu and layout that is responsive down to phone width; the menu shows only what the role's permissions allow (partner user: own partner's orders and uploads; health worker: assisted booking and join) | none | same as admin |
| REST API | Laravel controllers under `/api/v1`, JSON, OpenAPI file (FR-FND-13) | stateless | PostgreSQL, Redis, S3 |
| Queue workers | Laravel queues on Redis, supervised by Horizon (F3) | stateless | all back-end stores, external adapters |
| Scheduler | Laravel scheduler (one runner, `onOneServer` lock in Redis) | stateless | dispatches jobs |
| Reverb | Laravel Reverb WebSocket server; private channels authorised by Laravel (F4) | connections only | Redis pub/sub |
| PostgreSQL | primary store; extensions `btree_gist` (slot overlap), `pg_trgm` (medicine and doctor search) | yes | |
| Redis | queues, cache, atomic locks, rate-limit counters, Reverb scaling bus, LiveKit + Egress bus | volatile (queues persisted with AOF) | |
| Object storage | S3-compatible; buckets per data class (section 9); TLS endpoint (A2: Egress needs `https://`) | yes | |
| LiveKit server | self-hosted SFU, embedded TURN (TLS 443 for mobile networks, A2) | rooms in memory | Redis |
| LiveKit Egress | Docker image, per-track recording with `StartEgress` + `MediaSource` + `PASSTHROUGH` (F10) | none | LiveKit, Redis, S3 |
| services/ai | Python; HTTP API for AI jobs; LiveKit agent that joins a room silently and transcribes each participant's own audio track (A2: one session per participant); egress control client; vendor adapter (fake, self-hosted, external) | none (results go back to Laravel) | LiveKit, Egress, S3 (read audio), Laravel callback |
| FCM / APNs | push; APNs VoIP push for the iPhone ringing screen (R2: PushKit requires CallKit) | | |
| SSLCommerz sandbox | hosted checkout, IPN, validation, refund API (R4, A2: refund API needs a registered public IP on live, sandbox first) | | |
| SMS log, mail catcher | `message_logs` table + a log screen; local SMTP catcher | | |

## 3. Repository layout

```
healthcare-app/                       git repo (private, rhjoyofficial)
  apps/
    server/                           Laravel app: API + Inertia web + jobs + Reverb
      app/
        Core/                         shared building blocks (section 6): Money, Settings, Audit, Ids, Files, Rules, Ledger, Pagination, Policies base
        Modules/
          Foundation/                 M01  roles, permissions, audit, 2FA, OTP, devices, backups, retention, fraud, sample data
          Accounts/                   M02  users, persons, family, caregivers, consent, privacy, data rights
          Doctors/                    M03  doctors, credentials, specialities, schedules, slots, roster
          Booking/                    M04  search, bookings, queue, intake, danger check, referrals, no-show
          Calls/                      M05  consults, call sessions, LiveKit tokens + webhooks, recordings, quality
          Prescriptions/              M06  prescriptions, versions, items, rule checks, PDF, QR
          Vault/                      M07  vault items, uploads, timeline, observations, critical alerts
          Payments/                   M08  checkout, SSLCommerz, ledger postings, refunds, invoices, payouts, recon
          Notifications/              M09  templates, notifications, reminders, complaints, support, reviews, helplines
          DoctorPortal/               M10  queue views, templates, favourites, doctor chats, earnings, stats
          Admin/                      M11  settings, rule data editing, areas, recording requests, quality, CMS, incidents, reports
          AI/                         M12  AI jobs, drafts, diffs, patient helper chat, switches, vendor client
          Services/                   M13  partners, orders, packages, plans, insurance claims
          Perks/                      M14  Bionic link, perk tiers, coupons, invites, customer types, tokens, earn rules, loyalty tiers (CR-09)
          Web/                        M15  public site controllers, app version endpoint, `/meta/app-config` brand (CR-12)
          Education/                  M16  health video topics, videos, renditions, reports, view events (CR-11)
        Each module folder:  Http/Controllers, Http/Requests, Http/Resources, Actions, Services, Models, Policies, Events, Listeners, Jobs, Data (DTOs), routes.php
      resources/js/                   React (Inertia): Pages/{Website,PatientWeb,Console,Admin,Admin/Partner,Admin/HealthWorker}, Components (shared UI), Layouts (Admin, PartnerLite, HealthWorkerLite: small menus, phone-width responsive, G9), lib (api, money, dates, i18n)
      lang/{bn,en}/                   translation files (FR-ACC-09), one key set shared with mobile via export
      database/migrations, seeders/   seeders = sample data mode (FR-FND-11, FR-FND-15)
      openapi/                        openapi.yaml (FR-FND-13), contract tests
      tests/                          Pest: Unit, Feature (per module), Architecture tests (layer rules)
    mobile/                           Dart pub workspace (F13), Melos scripts in the root pubspec
      pubspec.yaml                    workspace: [patient_app, doctor_app, packages/core, packages/ui]
      patient_app/                    app shell, routes, screens PA-xx, flavour config, CallKit/Android call setup
      doctor_app/                     app shell, routes, screens DA-xx
      packages/core/                  API client (generated from openapi), models, auth + token store, repositories, sync + offline cache, i18n loader, money + date helpers, realtime client, LiveKit call engine
      packages/ui/                    design tokens (from Figma 03 Design System), widgets: buttons, inputs, forms, lists, states (empty/loading/error/partial), call screen parts, Bangla text helpers
  services/
    ai/                               Python: app (HTTP API), agent (LiveKit silent transcriber), egress (recording control), vendors (fake, self_hosted, external), tests
  infra/
    local/                            Docker compose for local: postgres, redis, object storage, livekit, egress, mail catcher, ai; env examples; TLS for local object storage; seed + reset scripts
  design/                             brand + photo assets (A4), Figma exports
  sdlc/                               SDLC records (this folder)
```

Module boundary rule (NFR-11): a module may call another module only through that module's public Actions or Events, never its Models directly; enforced by architecture tests in `tests/Architecture`.

## 4. Layers

### 4.1 Server (Laravel)

| Layer | Folder | Holds | May call |
|---|---|---|---|
| Http | `Http/Controllers`, `Http/Requests`, `Http/Resources` | routing, input validation (Form Requests), authorisation call (`$this->authorize` with a Policy), JSON shaping (Resources) | Actions only |
| Actions / Services | `Actions`, `Services` | one business operation per Action (`BookSlot`, `SignPrescription`); rules, transactions, events; Services hold reusable logic (pricing, rule checks) | Domain models, Core, other modules' Actions |
| Domain models | `Models`, `Data` | Eloquent models with casts (encrypted, money), state rules, scopes; DTOs | Repositories / Eloquent |
| Repositories / Eloquent | query builders, scopes, raw SQL for reports | data access | PostgreSQL |

### 4.2 Mobile (Flutter)

| Layer | Package | Holds | May call |
|---|---|---|---|
| Presentation | `patient_app` / `doctor_app` `screens/`, shared `ui` widgets | screens, widgets, navigation | state |
| State | app `state/` (one controller per screen or flow) | screen state, loading/error/partial, form state | domain use cases |
| Domain | `core/domain` | entities, use cases (`BookSlot`, `JoinCall`), validation shared with the server rules where safe | data repositories |
| Data | `core/data` | repositories, generated API client, offline cache, realtime client | REST API, Reverb, local storage |

### 4.3 One feature through every layer: "book a scheduled slot" (FR-BKG-02, FR-PAY-01)

```mermaid
sequenceDiagram
  participant UI as PA-xx Doctor profile screen (presentation)
  participant ST as BookingController (state)
  participant UC as BookSlot use case (domain)
  participant RP as BookingRepository (data)
  participant API as POST /api/v1/bookings (Http: controller + StoreBookingRequest + BookingPolicy)
  participant AC as BookSlotAction (Actions)
  participant SV as PricingService + DangerCheckGate (Services)
  participant DB as PostgreSQL
  UI->>ST: tap slot, confirm
  ST->>UC: book(slotId, personId, mode)
  UC->>UC: check person + consent locally (fast feedback)
  UC->>RP: createBooking(dto, idempotencyKey)
  RP->>API: JSON + Idempotency-Key header
  API->>API: validate input, authorize (acting for person? coverage area?)
  API->>AC: handle(data)
  AC->>SV: danger check done? price snapshot (Money helper, whole taka)
  AC->>DB: BEGIN; UPDATE slots SET status='held' WHERE id=? AND status='open'
  AC->>DB: INSERT bookings (partial unique index on slot_id = second guard)
  AC->>DB: INSERT checkout + lines; audit_logs row; COMMIT
  AC-->>API: Booking (pending_payment) + checkout id
  API-->>RP: 201 + BookingResource
  RP-->>UC: Booking entity
  UC-->>ST: success, go to payment
  ST-->>UI: payment screen (SSLCommerz hosted page in web view)
  Note over DB,AC: IPN later: ValidatePaymentJob -> ConfirmBookingAction -> ledger entry -> BookingConfirmed event -> reminders scheduled + doctor queue updated on Reverb
```

If two people tap the same slot at the same moment, the `UPDATE ... WHERE status='open'` lets one transaction through; the loser updates 0 rows and gets "This time was just taken" with the next free times. The partial unique index on `bookings.slot_id` is the second guard if any code path skips the hold (02-data-model.md, M04).

## 5. Cross-module flows (summary; full flows with every action are A3's `04-flows.md`)

| Flow | Main path through containers |
|---|---|
| Sign up | app -> API OTP send (rate limit) -> `message_logs` (code visible on the test log screen) -> verify -> user + person + consent rows (max 2 ticks) -> 2FA on by default (FR-FND-04) |
| Instant GP | app -> danger check -> booking kind instant -> payment FIRST (lead decision G5) -> `queue_entries` -> AssignInstantQueueJob OFFERS the entry to ONE free duty doctor at a time (row lock `FOR UPDATE SKIP LOCKED`; `queue_entries.offered_doctor_id`, `offer_expires_at`); that doctor accepts within `queue.instant.accept_seconds` or the offer moves to the next; no broadcast, no first-wins race; the duty supervisor may assign by hand (`assigned_how` = 'supervisor') (lead RT-06) -> Reverb event to patient and doctor -> identity card shown -> call |
| Call | API issues LiveKit token (room = call session id) -> both join -> LiveKit webhook `participant_joined` -> API asks services/ai to start per-track egress + silent agent (switches permitting) -> transcript segments posted back -> `room_finished` -> post-call workspace |
| Prescription | doctor console/app -> draft version (AI draft optional) -> rule checks (active medicine rule set) -> sign (session, optional biometric on phone) -> version frozen, content hash -> RenderPrescriptionPdfJob -> vault item + notification + QR verify page |
| Payment | checkout -> SSLCommerz hosted page -> IPN -> validation call -> balanced ledger entry (02 posting rules) -> booking confirmed. Late payment (hold already expired, lead RT-09): the slot is re-taken if still free, else the payment is refunded in full (reason `hold_expired_paid`), the patient is notified and offered a one-tap rebook. Refund (lead RT-02): RefundJob -> SSLCommerz refund API for the cash part, wallet credit for the wallet part -> a NEW balanced refund entry: coupon and token parts released in the same fraction, doctor share clawed back in the same fraction (the doctor's available balance may go negative and is netted against later earnings); never a reversal |
| Doctor payout | consult closed -> earnings in `2100` pending -> EarningsReleaseJob after `payouts.earnings_hold_days` -> `2110` available -> doctor makes a withdrawal request (available balance must be at least `payouts.min_withdrawal_taka`, amount at most the available balance) -> finance approves (balance re-checked under a row lock; bank changed less than `payouts.bank_change_cooloff_hours` ago = refused) -> `2120` in payout -> PayoutBatchJob pays approved requests in a finance batch -> mark paid -> `1000` bank. ONE mechanism; nothing is paid without a request (lead RT-10, RT-53) |

## 6. Shared and global components (build once, reuse first)

### 6.1 Server (`app/Core`)

| Component | What it does | Used by |
|---|---|---|
| `Money` value object + `MoneyHelper` | whole-taka bigint arithmetic; percent in basis points; ONE rounding rule (half up, FR-PAY-08); `split(total, feeBp)` returns fee and remainder so parts always add up; formats "1,250৳" (taka sign) with Latin digits by default; "BDT" is for prose and export column headers only | Payments, Perks, Services, Booking, Doctor earnings |
| `SettingsService` | typed get with scope fallback (doctor > speciality > global), cache with invalidation on change, validation against `setting_definitions`, writes `setting_changes`; `effective_from` support | every module |
| `RuleSetService` | returns the active version of a rule set kind (medicine, danger signs, critical values, helplines, hospitals) and pins its id on the record that used it | Prescriptions, Booking, Vault, AI, Notifications |
| `AuditLogger` | one call `audit(action, subject, before, after, reason)`; redacts encrypted fields to "changed"; adds actor, acting-for, device, request id | every write Action (FR-FND-02) |
| `AccessLogger` | read access to sensitive records (vault item opened, recording played) with reason when required | Vault, Calls, emergency access |
| `BasePolicy` | deny by default; helpers `actingFor()`, `hasConsultWith()`, `hasShare()`, `isEmergencyAccess()`; ownership scoping so no id guessing (FR-FND-01, A16) | all Policies |
| `HasPublicUuid` + route binding | UUIDv7 ids (F1), route model binding only through scoped queries | all models |
| `Paginated` resource + query trait | cursor pagination on `(created_at, id)` for big lists, page/size for admin tables; max page size setting; standard envelope `{data, meta, links}` | every list endpoint |
| `Idempotency` middleware | `Idempotency-Key` header stored in `idempotency_keys`; same key returns the first response | bookings, payments, prescriptions sign, withdrawals |
| `FileStore` | upload to the right bucket, content hash, type check, size check, app-level encryption for sensitive files, signed short-lived URLs, stream-only for recordings | Vault, Calls, Prescriptions, CMS, Exports |
| `LedgerPoster` | builds a balanced journal entry (debit = credit) in one transaction; refuses unbalanced; books: `money_bdt`, `reward_tokens` | Payments, Perks |
| `StateMachine` trait | allowed status transitions per model + history row | bookings, consults, orders, complaints, incidents, recording requests |
| `Notifier` | renders a template by key + locale + version, chooses channels, writes `notifications`, queues delivery | every module |
| `SampleMode` guard | reads `system.sample_mode`; marks data `is_sample`, blocks real-looking BMDC numbers, shows "Sample" badges, enables the OTP log screen and single-person rule publish only in sample mode (RT-14); the artisan commands `sample:seed` and `sample:reset` refuse unless `APP_ENV` is local or testing AND sample mode is on (RT-07) | Foundation, Doctors, Accounts, Rule sets |
| `Clock` | injectable clock with a test clock (acceptance tests use "test clock": FR-ACC-05, FR-BKG-12, FR-FND-09, FR-CALL-09) | all time rules |
| `DhakaTime` + `DateFormat` | store UTC, show Asia/Dhaka, DD/MM/YYYY, Latin digits default, Bangla digits by setting (BR-12) | API resources, PDFs, web |

### 6.2 Web (React via Inertia, `resources/js`)

Shared: `BrandTheme` (CSS variables from `brand.colour_tokens`, CR-12), `VideoPlayer` (HLS, low-data switch, publisher line + disclaimer, CR-11), `DataTable` (server pagination, filters, CSV/XLSX export button), `FormField` family (text, phone, money input in whole taka, date DD/MM/YYYY, select, file upload with reduce-preview-confirm), `StateBlock` (empty, loading, error, partial), `ConfirmDialog` (reason required variant for emergency access, amend, cancel), `AuditTrail` panel, `SettingEditor` (renders a control from a setting definition), `RuleSetEditor` (draft, diff, publish), `MoneyText`, `DateText`, `StatusBadge`, `SampleBadge`, `ActingForBar`, `CallPanel` (LiveKit web client), `i18n` hook using the same keys as mobile.

### 6.3 Mobile (`packages/core`, `packages/ui`)

Shared: `AppLock` (PIN + optional fingerprint/face, used by BOTH apps: the doctor app gets the same app lock as the patient app, CR-03; the PIN is the account PIN checked against `users.pin_hash` at new-device login), `ApiClient` (generated from OpenAPI, auth headers, idempotency keys, retry with backoff on network errors only, error mapping to typed failures), `AuthStore` (secure storage, several accounts on one phone with quick switch behind the app lock, FR-ACC-16), `RealtimeClient` (Reverb private channels), `CallEngine` (LiveKit connect, audio fallback, reconnect, CallKit / full-screen intent bridge), `OfflineCache` (FR-VLT-05; RT-39: an encrypted local database whose key lives in Android Keystore / iOS Keychain and is released only after the app lock opens; holds the last N vault items, active prescriptions and the emergency list, nothing else; the offline PIN verifier allows 5 tries then needs the network and a phone code; signing out or a remote `session.revoked` wipes the cache), `Translations` (bn/en keys, FR-ACC-09), `MoneyText`, `DateText`, `BrandTheme` (reads name, Bangla name, logo and colour tokens from `/meta/app-config` at start and on resume; re-themes when `brand_version` moves; CR-12), `TimingPictograms` (medicine, clock and meal line icons under a prescription line, CR-14), form widgets with validation, `AsyncStateView` (loading/empty/error/partial/offline), `PaginatedListView`, `ActingForBar`, `EmergencyScreen` (helplines + hospitals, works offline from cached rule data), `UploadReducer` (image compression to the setting target before upload, FR-VLT-01).

## 7. Background jobs

All jobs run on Redis queues under Horizon (F3). Queues by priority: `critical` (call ringing, instant queue, payment validation), `default`, `ai`, `media`, `reports`, `maintenance`. Retry column: tries / backoff in seconds. "Unique" = `ShouldBeUnique` keyed by subject id. Every job is idempotent: it re-reads state and exits if already done. A job that exhausts retries lands in `failed_jobs` and raises an ops alert.

| Job | Trigger | What it does | Retry |
|---|---|---|---|
| SendOtpJob | OTP request | renders OTP template, writes `message_logs` (SMS log screen in sample mode) | 3 / [5,30,60] |
| ExpireOtpCodesJob | every 15 min | deletes used or expired OTP rows | 1 |
| ReleaseExpiredSlotHoldsJob | every minute | sets held slots whose `hold_expires_at` passed back to open; expires unpaid bookings. A payment that arrives later is handled by ValidatePaymentJob (late payment rule, RT-09) | 3 / [10,30,60], unique |
| GenerateSlotsJob | nightly 01:00 Dhaka + on schedule change | creates slot rows for the next N days (setting) from schedule templates minus exceptions, leave and the doctor's duty-shift hours (RT-27; the reverse is guarded by the `duty_shift_members` overlap trigger) | 3 / [60,300,900], unique per doctor |
| AssignInstantQueueJob | queue entry created, doctor became available, every 15 s while queue not empty | offers the oldest waiting entry to ONE free duty doctor in the active shift (longest idle first; doctors who declined this entry skipped); event only to that doctor and the patient; no broadcast (FR-BKG-03, DR-13, lead RT-06) | 5 / [2,5,10,20,30], unique per entry |
| InstantOfferExpiryJob | every 5 s while offers are open | an offer not accepted within `queue.instant.accept_seconds` goes back to waiting and is offered to the next free duty doctor (the declining doctor is skipped) | 3 / [1,2,5], unique per entry |
| InstantQueueTimeoutJob | every minute | an entry past `queue.instant.max_wait_minutes` times out; the booking is cancelled and the auto refund runs to the original method (G5) | 5 / [10,30,60,300,900], unique per entry |
| RecomputeWaitTimesJob | every 30 s while queue active | updates live waiting time shown to patients (FR-BKG-04) | 1 |
| ScheduleRemindersJob | booking confirmed, prescription signed | creates `scheduled_notifications` at setting times (FR-BKG-06, FR-RX-10) | 3 / [10,60,300] |
| DispatchDueNotificationsJob | every minute | sends due scheduled notifications | 3 / [10,60,300] |
| SendNotificationJob | notification created | push (FCM / APNs), SMS log, email; writes status | 5 / [10,30,120,600,1800] |
| RingDoctorOrPatientJob | call ready | high-priority push / VoIP push to ring the other party (FR-CALL-05). iOS: every VoIP push is reported to CallKit as an incoming call, so a ring for a call that already ended is shown and ended at once, never dropped (RT-37) | 3 / [2,5,10] (critical queue) |
| RingFallbackSmsJob | `calls.sms_fallback_seconds` after a ring with no answer | sends one SMS "your doctor is calling, open the app"; for Android phones that kill background apps (Xiaomi, Oppo, Vivo, Realme, Tecno) the app also shows a one-time battery-setting guide (RT-38) | 2 / [5,10] (critical queue) |
| CallDropWatchJob | LiveKit `participant_left` / `participant_connection_aborted` | starts hold timer (slot hold after doctor drop setting), offers call-back, opens service-outcome prompt (FR-CALL-04) | 3 / [5,10,30] |
| StartRecordingJob | `participant_joined` with both parties present and recording mode not off | asks services/ai to start one egress per published track (F10) | 5 / [2,5,10,30,60] |
| FinalizeRecordingJob | `egress_ended` webhook | marks track ready, stores file ref, size, duration; sets `patient_replay_until`, `retention_until` | 5 / [30,60,300,900,1800] |
| ComposeReplayJob | first patient replay or approved recording request | builds a viewable HLS composite from the tracks into the `replay-cache` bucket (expires with the replay window) | 3 / [60,300,900] (media queue) |
| NoShowCheckJob | slot start + grace (setting) | marks patient or doctor no-show, applies fee/refund rule (FR-BKG-12) | 3 / [30,60,300], unique per booking |
| ExpireReferralsJob | every hour | ends referrals nobody answered or booked in `referral.valid_days` (FR-BKG-09) | 1 (the next hour looks again; maintenance queue) |
| RenderPrescriptionPdfJob | prescription version signed | renders A4 PDF (Bangla fonts embedded, only filled sections, FR-RX-14), stores file, adds vault item | 5 / [10,30,60,300,600] |
| ValidatePaymentJob | SSLCommerz IPN received / return URL | calls the validation API, posts the balanced entry, confirms the purpose. If the slot hold expired first: re-take the slot when still open (column `payments.late_after_hold` = true; a column, not a setting), else queue a full refund with reason `hold_expired_paid` and notify with a one-tap rebook (RT-09) | 6 / [5,15,60,300,900,3600] |
| PaymentTimeoutJob | 30 min after initiation | queries transaction status; expires stale | 3 / [60,300,900] |
| RefundJob | refund rule fired or staff approved | computes the fraction once (`refunds` row, under a checkout row lock), SSLCommerz refund for the cash part + status poll, wallet credit for the wallet part; on success posts ONE new balanced `refund` entry with coupon/token release and doctor clawback (02 posting rule 7; never a reversal; FR-PAY-03, lead RT-02) | 6 / [60,300,900,1800,3600,7200] |
| GenerateInvoiceJob | payment paid / refund done | receipt PDF for every paid payment; invoice PDF in addition for packages, plans and service orders; credit note for every refund (FR-PAY-05, lead decision G17) | 3 / [30,120,600] |
| ReconcileGatewayJob | settlement file imported, nightly 03:00 | matches rows to payments; mismatches to the recon queue (FR-PAY-06) | 2 / [600,1800] |
| EarningsReleaseJob | hourly | moves each closed consult's doctor earnings from `2100` pending to `2110` available once `payouts.earnings_hold_days` passed and no complaint or refund is open on it (posting row `earnings_released`, RT-44) | 3 / [60,300,900], unique per consult |
| PayoutBatchJob | finance starts a batch (payout schedule setting) | takes APPROVED withdrawal requests only, one `payout_items` row per request, posts `payout_paid` when finance marks the bank transfer done, `payout_failed` returns the money to `2110` (FR-PAY-07, FR-PAY-10, lead RT-10) | 2 / [300,900] |
| CredentialExpiryJob | daily 08:00 Dhaka | warns doctors N days before expiry; hides expired doctors from booking (FR-DOC-03, FR-DOC-08) | 3 / [300,900,1800] |
| ConsentVersionCheck | at login (inline, not a job) + PublishConsentVersionJob | publishing a new consent version flags users for re-consent at next login (FR-ACC-08) | 3 / [60,300,900] |
| OwnAccountAgeJob | daily | finds dependants reaching the own-account age (setting 16) and offers the move (FR-ACC-05) | 3 / [300,900,1800] |
| ExportDataJob | data-rights export, admin report export, FHIR export | builds the file (JSON + PDF for patients, CSV/XLSX for admin, FHIR R4 bundle) into `exports` bucket with expiry (FR-ACC-11, FR-ADM-08, FR-FND-08) | 3 / [60,300,900] (reports queue) |
| RetentionSweepJob | nightly 02:00 Dhaka | deletes records and files past their retention setting, aggregate by aggregate, writes `deletion_logs`; data-rights deletion tombstones the person (02 Conventions "Erasure", lead RT-11); each `deletion_logs` row is also shipped to the `deletion-log` bucket (object lock) so a restore replays it (RT-34) (FR-FND-09) | 3 / [600,1800,3600], unique |
| PartitionMaintenanceJob | daily | creates next 3 months of partitions; detaches and drops partitions past retention (maintenance DB role) | 3 / [600,1800,3600] |
| AuditSealJob | daily 00:10 Dhaka | hashes the previous day's audit rows into `audit_seals` (tamper evidence, NFR-09) | 5 / [60,300,900,1800,3600] |
| BackupJob + RestoreDrillJob | nightly backup; weekly restore drill into a scratch DB | dumps DB, syncs buckets to the backup target, records checksums; drill compares row counts (FR-FND-06) | 3 / [600,1800,3600] |
| HealthProbeJob | every minute | probes web, API, Reverb, LiveKit, Egress, AI service health endpoints; alert after 5 min down (FR-FND-07, NFR-05) | 1 |
| FraudScanJob | hourly | device-to-account counts excluding family-group members on one phone, refund frequency, coupon abuse (FR-FND-12) | 2 / [300,900] |
| AiJob family (PreVisitBrief, LiveTranscript control, SoapDraft, RxDraft, CarePlanDraft, Ocr, VoiceNoteSummary, PatientChatAnswer, Triage) | domain events, switches on | sends work to services/ai, stores drafts; on failure marks "AI unavailable" so the doctor works manually | 3 / [5,30,120] (ai queue); live work has no retry, it degrades |
| CriticalValueCheckJob | observation saved | compares against the active critical-value rule set; raises a duty-doctor alert (FR-VLT-09) | 3 / [5,30,60] (critical queue) |
| CriticalAlertEscalationJob | every minute | an alert with no active shift, or not acknowledged within `alerts.critical_ack_minutes`, escalates: the patient gets the rule's message with helplines and hospitals, operations is alerted, `critical_alerts.escalated_at` set (RT-35) | 3 / [10,30,60] (critical queue) |
| TokenEarnJob / TokenExpiryJob | purchase paid / daily | finds the earn rule (`token_earn_rules`, else `tokens.default_earn_per_taka`) and posts reward tokens in the token book only (T1000 / T2000); expiry posts T2000 -> T3100. The money book posts token value only at redeem, in whole taka (FR-BNC-06, FR-PAY-12, CR-09, Concern C-22) | 3 / [60,300,900] |
| LoyaltyRecomputeJob | paid checkout or refund; nightly 01:15 Dhaka | recomputes `loyalty_status` over `loyalty.window_days` and the tier reached (FR-PAY-12) | 3 / [60,300,900], unique per user |
| PassOfferLapseJob | every minute | a pending pass to a dearer doctor past `decision_due_at` becomes 'lapsed'; the booking goes to the original doctor's cancel / reschedule path and the patient is told (FR-PAY-11, ASSUMPTION) | 3 / [10,30,60], unique per intervention |
| TranscodeHealthVideoJob | health video uploaded | probes length and type, refuses over `videos.max_minutes`, makes the standard and low-data HLS renditions in the `health-videos` bucket, then sets status in_review or published (FR-EDU-06, CR-11) | 3 / [60,300,900] (media queue) |
| TwoStepRoleGuardJob | `two_step.roles_may_disable` changed | turns two-step back on for every user who had it off but now holds a role not on the list (FR-FND-04, CR-05) | 3 / [60,300,900] |
| StaffWithoutNumberJob | daily 08:10 Dhaka | tells every admin of each active staff login that holds a staff role and has no phone number, with a link to its page: where two people are needed, one human with two logins is known by the number alone (added 30 Dec 2026) | 3 / [60,300,900] |
| InviteRewardJob | invitee's first paid purchase | credits the inviter, refused when the device already earned a reward within `fraud.rewards_per_device_days` (FR-BNC-05, RT-16, RT-49) | 3 / [60,300,900], unique per invitee |
| DailyStatsJob | nightly 01:30 Dhaka | fills `daily_metrics` and `doctor_daily_stats` (FR-ADM-01, FR-DPT-06) | 2 / [600,1800] |
| QualitySampleJob | weekly | picks consults for quality review (FR-ADM-06) | 2 / [600,1800] |
| `sample:seed` / `sample:reset` (artisan commands, not queue jobs, lead RT-07) | one command each, run on the server by the team | seeds or resets the full test data set incl. one login per role (FR-FND-11, FR-FND-15); refused unless `APP_ENV` is local or testing AND `system.sample_mode` is true; each run writes `sample_data_runs`. The admin web shows only a read-only status card (last run, counts), no button | n/a |

## 8. Realtime events (Reverb, private channels)

**`05-api.md` is the single authority for channel and event names (lead RT-15); the table below is a summary of purpose only, and where a name differs, 05 wins.** Channel names use UUIDs; every private channel is authorised server-side by a `Broadcast::channel` callback that runs the same Policy as the API (F4). The instant queue has no shared presence channel for offers: an offer goes to one doctor's own channel (RT-06).

| Channel | Event | Who listens | Purpose |
|---|---|---|---|
| `private-user.{userId}` | `notification.created`, `session.revoked`, `consent.required` | the user's apps | notification centre, forced logout, re-consent prompt |
| `private-booking.{bookingId}` | `booking.status_changed`, `queue.position_changed`, `queue.doctor_assigned` (doctor name + BMDC no. before the call, FR-BKG-03), `booking.pass_offer` (CR-08) | patient, acting adults, caregiver | live booking and queue status, pass to a dearer doctor waiting for the patient |
| `private-consult.{consultId}` | `call.ready`, `call.participant_joined`, `call.participant_dropped`, `call.reconnected`, `call.ended`, `chat.message`, `file.shared` | consult participants | in-call state outside the media plane, chat (FR-CALL-07), shared docs (FR-CALL-06) |
| `private-consult.{consultId}.doctor` | `transcript.segment`, `ai.prompt`, `ai.draft_ready` | the consult's doctor only | live transcript (FR-AID-02), doctor-only prompts (FR-AID-03), drafts (FR-AID-04) |
| `private-doctor.{doctorId}` | `queue.updated`, `booking.assigned`, `booking.passed_in`, `chat.waiting`, `critical_alert.raised` | doctor app + console | live queue (FR-DPT-01), passed consults (FR-DPT-09), doctor-reviewed chats, critical alerts |
| `private-shift.{shiftId}` | `queue.updated`, `doctor.status_changed` | duty doctors + supervisor | shift queue oversight (FR-DOC-05, A17) |
| `private-partner.{partnerId}` | `order.created`, `order.updated` | partner users | partner order queue (FR-SVC-09) |
| `private-staff.{queue}` (support, complaints, recon, fraud, recording-requests, reviews, incidents) | `item.created`, `item.updated` | staff with that permission | admin work queues |
| `private-ai-chat.{sessionId}` | `ai.reply`, `ai.triage_danger` | the patient | patient AI helper (FR-AIP-01..06); danger shows the emergency screen first |

Fallback: when Reverb is down the apps poll the same resources every 15 s (shown as "partial" state); call ringing never depends on Reverb (push + VoIP push).

## 9. Files, recordings, storage paths and encryption

### 9.1 Buckets and paths

| Bucket | Path pattern | Content | Encryption at rest | Access |
|---|---|---|---|---|
| `vault` | `persons/{personId}/{yyyy}/{mm}/{fileId}` | uploads, partner lab reports, consult-shared files | app-level envelope encryption (per-file data key, key wrapped by the app key; F2 rotation applies) + bucket encryption | signed URL 5 min, after Policy + access log |
| `clinical-docs` | `prescriptions/{prescriptionId}/v{n}/{fileId}.pdf`, `invoices/{yyyy}/{mm}/{fileId}.pdf` | generated PDFs | bucket encryption; PDFs re-renderable from the immutable version | signed URL 5 min |
| `recordings` | `consults/{consultId}/{callSessionId}/{participantId}/{trackKind}-{egressId}.{ogg or webm or mp4}` | per-track egress output (F10) | bucket server-side encryption (store must support it; confirm in build readiness) | never a download URL; stream only via the replay proxy |
| `replay-cache` | `consults/{consultId}/hls/{replayId}/` | composed HLS for patient replay and approved requests | bucket encryption; objects expire with the replay window | short-lived signed playlist URLs, proxy checks `patient_replay_until` |
| `staging` | `uploads/{userId}/{uploadSessionId}/` | large PDFs waiting for reduce + preview + confirm (FR-VLT-01) | bucket encryption | owner only; lifecycle delete after 24 h |
| `exports` | `exports/{exportJobId}/{file}` | data-rights exports, admin reports, FHIR bundles | app-level encryption for patient exports | signed URL, expires (setting) |
| `public-media` | `cms/{entryId}/{fileId}`, `brand/{fileId}` | website images, logos | none (public content only, never health data) | public CDN-able |
| `health-videos` | `videos/{videoId}/source/{fileId}`, `videos/{videoId}/{standard or low_data}/hls/` | health videos (CR-11): source and two renditions; no health data | bucket encryption | stream only, short-lived signed playlist URLs to signed-in patients; source never served |
| `backups` | `db/{yyyy}/{mm}/{dd}/`, `buckets/{bucket}/{date}/` | DB dumps, bucket sync | encrypted dump files (key outside the bucket) | maintenance role only |
| `deletion-log` | `{yyyy}/{mm}/{dd}/{deletionLogId}.json` | one copy of every `deletion_logs` row (ids and hashes only, no personal data) | bucket encryption + object lock (write once) | maintenance role; the restore script replays it after any DB restore, so deleted data never comes back (RT-34) |

Database: sensitive text columns use the Laravel `encrypted` cast (F2) and are TEXT; equality lookups use a blind index column (HMAC-SHA256 with a separate key) such as `phone_hash`. Searchable fields (doctor name, medicine name) are not sensitive and use `pg_trgm` (F9).

### 9.2 Recording design (FR-CALL-09, DR-08, DR-23)

- Per-track recording, never composite at call time (A2: composite = one room per Egress instance, 4+ CPUs; track passthrough is cheap). One `StartEgress` + `MediaSource` + `PASSTHROUGH` per published track (F10). Mode (CR-10): `recordings.default_mode` = `audio_video` for every speciality and consult type; admin may set `audio_only` or `off` for any speciality, consult type or both (`recording_mode_rules`, lookup order in 08 section 2.7); the mode is copied to the consult at creation; an audio consult records audio only. Video bitrate cap is a setting that the apps apply when publishing.
- Patient replay (7 days, stream only): the first replay request runs ComposeReplayJob, which builds one HLS composite into `replay-cache`, expiring at `patient_replay_until`. The proxy refuses on day 8.
- Quality review by admin / operations: same composite path, reason required, one row per view in `recording_access_logs`.
- Retention: `retention.recordings.years` (default 5, BR-07) by RetentionSweepJob; video can carry its own `retention.recordings_video.years` (A2 advice) so video can be dropped earlier if the company decides.
- E2EE stays off: the media server is our own; server-side recording and the silent AI agent need the media (R2: Egress behaviour under E2EE not documented).

## 10. Environments

| Environment | Now? | What runs | Notes |
|---|---|---|---|
| local (this PC + the Mac) | yes | `infra/local` compose: PostgreSQL, Redis, S3-compatible store with a local TLS cert, LiveKit server, Egress, mail catcher, services/ai; Laravel via `php artisan serve` + Vite; Horizon; Reverb | phones on the same Wi-Fi reach the PC by LAN IP; sample data mode on |
| test (CI) | at build | PostgreSQL + Redis service containers; fake AI; fake SSLCommerz; no LiveKit (call tests use a LiveKit test double, plus a scripted manual two-phone check) | |
| staging / production | NOT now (out of scope, intent) | same containers | the team decides hosting by hand |

Configuration-only move to a Bangladesh server (FR-FND-10): every endpoint and credential is an environment variable (DB host, Redis, S3 endpoint + bucket names + path style, LiveKit URL + keys, Egress storage, AI service URL, mail, push keys, SSLCommerz store id); no host name, bucket or region is written in code; file references in the DB store bucket key + object key only (never a full URL), so a copy of DB + buckets moves as-is; LiveKit room names and egress paths carry no host. The move is "copy DB, copy buckets, change .env". Restricted personal data (NID) sits in its own table `person_identities` so a later in-country real-time copy rule (R4) can be met for that table alone.

## 11. How each NFR is met

| NFR | How the design meets it | Proof planned |
|---|---|---|
| NFR-01 Security | Policies on every action and record (deny by default, scoped queries, UUIDv7 ids), Form Request validation, rate limits per route group, signed webhooks (SSLCommerz validation call, LiveKit webhook signature, AI callback HMAC), secrets only in `.env`, staff session timeout setting, 2FA on by default | A2's `03-permissions-security.md` + ASVS L2 checklist test |
| NFR-02 Privacy | sensitive flag per table (02), retention setting per data type, access logs on sensitive reads, partners see only their orders, no health data in notifications beyond "you have a new message" style text (setting), health data never to Perks side | permission matrix tests; Perks API contract test |
| NFR-03 Performance | indexes named per real query (02), cursor pagination, no N+1 (eager loading checked by `Model::preventLazyLoading` in non-production), settings and rule sets cached with invalidation on change, slow work on queues | seeded-data load test: p95 < 500 ms on the 20 busiest endpoints |
| NFR-04 Calls | LiveKit adaptive stream + dynacast + simulcast on (A2), audio fallback, TURN over TLS 443, reconnect handled by the SDK, token issue < 100 ms | two-phone test: join < 5 s, throttled network keeps audio at 32 kbps, 20 s cut reconnects |
| NFR-05 Availability | stateless app servers, health endpoint on every service, HealthProbeJob alerts, queues retry, Reverb fallback to polling | stop-a-service drill |
| NFR-06 Devices | Flutter app for Android 10+ / iOS 15+; React web for current browsers; console layouts from 360 px | device matrix run |
| NFR-07 Language | translation keys shared web + mobile, Bangla fonts embedded in PDFs (Hind Siliguri), drug names in English capitals | missing-key test, PDF render test |
| NFR-08 Accessibility | `ui` tokens with AA contrast, 44 px targets, text scale 130% layouts | widget tests at 1.3 scale, contrast check |
| NFR-09 Audit | `audit_logs` and `consent_records` append-only (DB role without UPDATE/DELETE + trigger), daily seals | test: UPDATE as app role fails; seal verify job |
| NFR-10 Scalability | stateless servers, Redis queues, S3 storage, partitioned high-volume tables, growth path below | load test numbers recorded per release |
| NFR-11 Maintainability | modules + layers + architecture tests, Core components reused, tests on every money and clinical rule | architecture test suite |
| NFR-12 Testability | Clock with test clock, sample data mode covers every FR, fake adapters for every external service | FR -> test map in verify.md |

## 12. Growth path

Baseline (B) = Barguna pilot assumption: 5,000 patients, 20 doctors, 100 consults a day. 10x = 1,000 consults a day; 100x = 10,000 consults a day (about 150 concurrent calls at peak, ESTIMATE from A2's 12 busy hours).

| Part | What breaks at 10x | Fix at 10x | What breaks at 100x | Fix at 100x |
|---|---|---|---|---|
| Recording storage (audio + video per track, 720p cap, A2 maths ~390 MB per 15-min call) | ~390 GB/day, ~710 TB at the 5-year plateau | video bitrate cap setting to 540p (~190 MB/call), separate video retention, lifecycle tiering to cheaper disks | ~3.9 TB/day | default `audio_only` for most specialities (~7 MB/call), video only where the medical lead requires it; second storage site |
| Egress CPU | fine with per-track egress (A2: hundreds of tracks per instance) | 2 egress instances | composite replays pile up | compose on demand only, replay-cache with expiry, dedicated media worker pool |
| LiveKit SFU | one node ~ fine for ~20 concurrent calls | 2 nodes behind the LiveKit multi-node setup with Redis | ~150 concurrent calls | node pool sized by load test; TURN on its own nodes |
| PostgreSQL | `audit_logs`, `transcript_segments`, `notifications`, `call_quality_stats` grow to 100M+ rows | monthly partitions on `audit_logs`, `notifications`, `call_quality_stats`; `transcript_segments` is NOT partitioned (its UNIQUE (call_participant_id, seq) must hold across the table, RT-52) and is indexed by consult; read replica for reports and exports | write volume on audit + transcripts | move transcripts to their own DB or object storage (JSON per consult) after the consult closes; partition `journal_lines` by year; connection pooler |
| Slots | 20 doctors x 30 slots/day = 220k rows/year; at 10x 2.2M | delete unbooked past slots after 90 days | 22M/year | generate slots only 14 days ahead (setting), archive past |
| Queue workers | instant queue assignment contention | `FOR UPDATE SKIP LOCKED`, one assigner per shift | many shifts | shard the assigner by shift / speciality |
| Reverb | ~1,000 open connections per process limit (A2 `stream_select`) | `ext-uv` event loop, 2 Reverb nodes with `REVERB_SCALING_ENABLED` (F4) | tens of thousands of connections | Reverb node pool behind a load balancer, dedicated Redis for pub/sub |
| AI service | fake / small vendor fine | separate GPU host when self-hosted STT starts (A2: one 48 GB GPU ~10-20 concurrent calls) | 150 concurrent calls | GPU pool, after-call drafts only by default, live transcript only where the switch is on |
| Notifications | FCM fine | batch sends | SMS cost and delivery | SMS only for OTP and reminders, push first, per-operator delivery monitor (R4) |
| Health videos (CR-11) | storage grows with uploads (two renditions per video, ~15 min at 720p) | size and length limits (settings), low-data rendition | many plays | CDN in front of the `health-videos` bucket (no health data, signed URLs) |
| Exports and reports | reports scan big tables | `daily_metrics` pre-aggregation, read replica | | warehouse copy (out of scope now) |

## 13. Gaps for the lead

Found while designing; requirements.md was NOT edited. Each needs a decision or a CR.

1. **15 roles vs "one test login per role" (FR-FND-15).** Section 2 lists 15 roles, but "Dependant profile" has no login by definition (FR-ACC-03, DR-01). Design: seed 14 logins plus one dependant profile inside a seeded family. Needs Joy's OK that this meets his gate note.
2. **Data rights deletion vs append-only records (FR-ACC-11 vs NFR-09, FR-PAY-08, BR-07).** A deletion request cannot remove ledger lines, audit rows, consent rows or recordings under their retention. CLOSED by lead RT-11: tombstone. The `persons` and `users` rows stay as a tombstone id (all personal columns emptied, `erased_at` set, status `erased`); finance, consent and audit rows keep pointing at that id; health records and files with no legal hold are deleted; audit before/after hold field names and an HMAC, not values, so nothing personal survives there; the patient is told what was kept and why. A legal adviser confirms the kept list later.
3. **Retention of the audit log and consent log is not stated.** BR-07 covers recordings only; FR-FND-09 says "per data type". Design default: setting `retention.audit_logs.years` = 7 and `retention.consent_records.years_after_close` = 7 after account closure (ASSUMPTION), dropped by whole monthly partition by the maintenance role, itself logged. NFR-09 ("cannot be edited by any role") is kept: no role can UPDATE or DELETE a row; only partition drop after retention.
4. **App lock PIN vs new-device PIN (FR-ACC-12 vs FR-ACC-13).** FR-ACC-13 needs the server to check a PIN on a new device, so the PIN cannot be device-only. Design: one account PIN, hashed on the server (`users.pin_hash`), the app lock checks it locally from a stored verifier and the server checks it at new-device login. Confirm one PIN serves both.
5. **Child turns 16 (FR-ACC-05).** Not stated what the family adults may still see of the history once the profile moves to its own account. Design default: their access ends at the move except items the new owner shares; earlier bookings and payments stay visible to the adult who paid (money records only).
6. **Doctor fee source (FR-DOC-07 vs BR-08).** CLOSED 6 Dec (JQ-10 recommended): fee schedule per speciality, consult type and mode, with an optional per-doctor override row (`fee_schedules.doctor_id`) set by admin.
7. **Passed consult with a different fee (FR-DPT-09).** CLOSED 6 Dec by CR-08 (FR-PAY-11): a cheaper doctor puts the difference in the wallet; a dearer doctor waits for the patient to agree, then wallet first, then pay now, else a due added to the next booking (02 posting rows 18a to 18e, `patient_dues`).
8. **Reward token value and whole taka (FR-BNC-06 vs BR-11).** CLOSED 6 Dec by CR-09 (FR-PAY-12): 120 tokens = BDT 1 by default; redeem rounds DOWN and spends only the tokens needed. New consequence: the money book posts token value only at redeem (Concern C-22 for the accountant).
9. **Recording replay format.** Per-track recording (needed for cost, A2) means the patient's 7-day replay and quality review need a composed file. Design: compose on first replay into an expiring cache (section 9.2). This adds a media job not named in the FRs; no requirement change, noted for the record.
10. **Local infrastructure needs Docker.** LiveKit Egress runs as a Docker image and needs Redis shared with LiveKit (F11). This PC had BIOS virtualization off and no WSL (memory, Oct 2026), the same blocker as the Android emulator in the intent. Recording and the AI agent therefore need either virtualization switched on here or the infra stack on the Mac. Joy's action before Module M05 build.
11. **LiveKit server-side SDK in PHP.** `StartTrackEgress` is deprecated (F10) and the community PHP SDK lagged the protocol (A2: last tag Mar 2026). Design: Laravel uses PHP only for access tokens and webhook verification; egress and the agent are driven from services/ai (Python, first-party SDK). Fixed in this design; listed so build readiness checks the Python SDK's `StartEgress` support.
12. **Platform-collects money model may need a payment licence (R4: draft PSO regulation).** Not a build blocker (sandbox only, both models behind a setting, FR-PAY-02), but the ledger must keep doctor service and platform fee as separate lines (R4 VAT note). Done in 02; listed so the legal adviser sees it later.
13. **Push text and privacy.** No FR says what a push may show on a locked screen. Design default: generic text ("You have a new message from Dorodi"), detail only inside the app; a setting can allow more. A2 to confirm in `03-permissions-security.md`.
14. **Doctor app lock (CR-03).** CLOSED 6 Dec: Joy accepted (JQ-05); FR-ACC-12 now names both apps. The doctor app uses the same `AppLock` component and the same account PIN.
15. **Instant queue paid up front (G5) vs FR-BKG-05 refund rules.** The automatic refund on queue timeout is a new refund reason (`instant_queue_timeout`) that does not appear in the settings catalogue of requirements section 8; added in `08-settings-rules.md` as `queue.instant.max_wait_minutes`. The lead's decision covers it; listed so the requirements trace picks it up.
16. **NID and date of birth may be "restricted" personal data (R4).** Design keeps NID in `person_identities`; date of birth stays on `persons` because age rules need it on every booking. If the law later needs an in-country real-time copy of restricted data, `persons` is affected too. Noted for FR-FND-10.
17. **Setting names differ between spec files.** (Round 2: the full list of names other files must change is in section 14.2.) `03-permissions-security.md` uses `retention.audit_years`, `retention.recordings_years`, `retention.ai_transcripts_days` and `retention.helper_chats_days`; the canonical names are in `08-settings-rules.md` section 6. Owner of 03 (A2) aligns them; the seed uses only the 08 names.
18. **Helplines and hospitals are "settings" in requirements but rule sets in this design** (FR-NTF-07, FR-NTF-08). Design: versioned rule data with a second-person publish, so the emergency screen always shows an approved, traceable list (08 section 3.1). No requirement changes; listed so the trace reads them as covered.
19. **Two-person publish of rule data with one human (CR-02).** Admin holds the medical lead role now, but a rule version must be published by a different user than its author (08 section 3.2). CLOSED by lead RT-14: in sample mode one person may publish, and each such version is stored with `rule_sets.sample_mode` = true and shown with a "Sample rules" badge; no fake second admin is seeded. `system.sample_mode` cannot be turned off while any active set is a sample version; real use needs a named medical lead as author and a different user as reviewer (database check).
20. **Gaps raised by red-team round 2 that need Joy or a CR (not fixable in design alone).** ALL CLOSED 6 Dec: RT-05 by CR-05, RT-16 by CR-04, RT-22 by JQ-02 (recommended), RT-23 by CR-06, RT-42 by CR-07. Original text: RT-05: the spec review form asks Joy whether staff roles may turn off two-step (default kept). RT-16: FR-BNC-05 says "when the invitee signs up"; the design rewards on the first paid purchase (fraud), so FR-BNC-05 acceptance needs a CR. RT-22: FR-ACC-13 (code + PIN on a new device) vs G1 (two-step off = phone code only); a CR must pick one. RT-23: FR-AIP-04 is a Must but `helper.medicine_explainer` ships off; a CR moves it to Should or the medical lead approves the content. RT-42: withdrawing one purpose (for example AI listening) without closing the account is modelled (`consent_records.purpose`), but requirements G4 still says tick 1 is all-or-nothing; a CR aligns it.

## 14. Red-team fixes (round 2)

Source: `RED-TEAM-0001.md` (53 findings) and the binding lead decisions in `DESIGN-PLAN-0001.md` section 10. This file, `02-data-model.md` and `08-settings-rules.md` are the canonical source for table and setting names.

### 14.1 What changed, and where

| RT id | What changed | Where |
|---|---|---|
| RT-01 | Full chart of accounts (1000 bank, 1100 gateway clearing, 2100/2110/2120 doctor pending/available/in payout, 2200 wallet, 2300 partner payable, 2400 token liability, 4100-4140 revenue, 5100 perk discount, 5105 coupon promo, 5110 gateway fee, 5120 fee difference, 5130 token reward; token book T1000-T3100); the posting map replaced by balanced posting rules 1 to 6 and rows 1 to 19 with one worked basket | 02 section 9.1, chart of accounts, "Posting rules (balanced)"; 01 jobs TokenEarnJob |
| RT-02 | Refunds are new balanced entries, never reversals; fraction of the whole checkout, cash first then wallet; coupon and token parts released; doctor share clawed back in the same fraction; `2110` may go negative and is netted; `refunds` gains `checkout_id`, `cash_taka`, `wallet_taka`, `fraction_bp`, `coupon_released_taka`, `token_released_taka`, `doctor_clawback_taka`, `platform_part_taka`, `clawback_account`; `reverses_entry_id` only for corrections | 02 `refunds`, `journal_entries`, posting rule 7; 08 2.4 note; 01 section 5 Payment, RefundJob |
| RT-04 | `emergency_accesses` gains `actor_role` (duty_doctor, duty_supervisor), `context_type`, `context_id`, `admin_alerted_at`, `patient_notified_at`; default 30 minutes; review within 1 day | 02 M01 `emergency_accesses`; 08 `access.emergency_minutes`, `access.emergency_review_days` |
| RT-05 | CLOSED 6 Dec by CR-05: default PAT, FAD, DOC, DUT; staff codes refused; step-up needed to change it | 08 `two_step.roles_may_disable`, section 4 check 10; 01 gap 20 |
| RT-06 | One offer model: one doctor at a time, accept timer, next doctor, supervisor may assign; no broadcast or first-wins | 02 `queue_entries.assigned_how`; 08 `queue.instant.accept_seconds`; 01 section 5, AssignInstantQueueJob, section 8 note |
| RT-07 | Seed and reset are artisan commands only (`sample:seed`, `sample:reset`), refused unless `APP_ENV` local/testing and `system.sample_mode` on; admin web read-only status | 01 section 6.1, jobs table; 02 `sample_data_runs`; 08 `system.sample_mode` |
| RT-09 | Late payment after hold expiry: re-take slot if free, else full refund (`hold_expired_paid`), notification, one-tap rebook | 02 `bookings`, `payments.late_after_hold`, `refunds.reason`; 08 2.4 note; 01 section 5, ReleaseExpiredSlotHoldsJob, ValidatePaymentJob |
| RT-10 | One payout mechanism: withdrawal request, approval with re-check under lock, finance batch of approved requests; minimum compared with the available balance | 02 `withdrawal_requests` CHECK, `payout_runs`, `payout_items.withdrawal_request_id` NOT NULL UNIQUE; 08 `payouts.min_withdrawal_taka`, `payouts.schedule`; 01 section 5, PayoutBatchJob (replaces PayoutRunJob) |
| RT-11 | Deletion by tombstone: `persons.erased_at`, `users.status` 'erased' + `erased_at`; audit before/after keep field names + HMAC | 02 Conventions "Erasure", `users`, `persons`, `audit_logs`; 01 gap 2, RetentionSweepJob |
| RT-14 | Sample-mode single-person publish flagged per version (`rule_sets.sample_mode` + badge); real use needs two different people and a named medical lead; sample mode cannot be switched off while a sample version is active | 02 `rule_sets`; 08 section 3.2, section 4 check 11, `system.sample_mode`; 01 gap 19, `SampleMode` guard |
| RT-16 | Invite reward on first paid purchase, one per device per window | 02 `invite_redemptions.device_fingerprint_hash`; 08 `fraud.rewards_per_device_days`; 01 InviteRewardJob, gap 20 |
| RT-17 | `users.kind` replaced by `account_kind` (round 3 supersedes the round 2 `primary_app`): a doctor who is also a patient has a separate patient account on the same phone; UNIQUE (phone_hash, account_kind) | 02 `users` |
| RT-18 | No password column; staff second step = TOTP or PIN only | 02 `users`, `user_two_factor.method` |
| RT-19 | One tamper design (row hash + daily seal, no `prev_hash`); canonical names listed for 03 | 02 `audit_logs`; 01 section 14.2 |
| RT-20 | Encryption per field decided here (free text encrypted, coded values plain): `diagnosis_enc`, `chief_complaint_enc`, `findings_enc`, `person_allergies.reaction_enc`, `person_conditions.text_enc` | 02 Conventions, `prescription_versions`, `person_allergies`, `person_conditions` |
| RT-25 | Free audio follow-up from a critical alert: booking kind `alert_followup` + `critical_alert_id`; `critical_alerts.followup_booking_id` | 02 `bookings`, `critical_alerts`; 08 section 3.7 |
| RT-26 | Pass to another doctor goes through the slot EXCLUDE path (target slot must be free) | 02 `bookings` |
| RT-27 | Duty-shift overlap guard against held or booked slots; slot generator skips shift hours | 02 `duty_shift_members` trigger; 01 GenerateSlotsJob |
| RT-28 | Gateway fee posted at settlement (5110 / 1100); `settlement_rows.journal_entry_id`; fee not recovered on refund (setting) | 02 posting row 5, `settlement_rows`; 08 `payments.gateway_fee_on_refund` |
| RT-29 | Who bears a discount: `checkouts.discount_borne_by` snapshot of a setting (default platform) | 02 `checkouts`, posting rule 3; 08 `payments.discount_borne_by` |
| RT-30 | An adult may be in several family groups; a dependant in exactly one | 02 `family_members` constraints |
| RT-31 | Consult created with the booking in status `pending_payment`, so consent can be recorded at the payment summary | 02 `consults.status`, `consent_records` contexts |
| RT-32 | List A reads `consults.video_seconds` (seconds actually on video) against `rx.list_a_min_video_seconds`; `prescription_versions.video_seconds_at_sign` | 02 `consults`, `prescription_versions`; 08 `rx.list_a_min_video_seconds`, section 3.4 row A, condition `video_seconds_below`, section 5 test |
| RT-33 | B-2 prior evidence may be an outside prescription in the vault that the doctor links and confirms | 02 `prescription_items.prior_evidence_vault_item_id`, `prior_evidence_confirmed`; 08 section 3.4 |
| RT-34 | `deletion_logs` gains `method`, `trigger`, `shipped_at`; copy in the `deletion-log` bucket with object lock, replayed after a restore | 02 `deletion_logs`; 01 section 9.1, RetentionSweepJob |
| RT-35 | Critical alert escalation when no shift or no acknowledgement in time | 02 `critical_alerts.escalated_at`, `escalation`; 08 `alerts.critical_ack_minutes`, section 3.7; 01 CriticalAlertEscalationJob |
| RT-36 | Quiet hours exempt medicine reminders set for a time inside the window | 08 `notifications.quiet_hours` |
| RT-37 | iOS: every VoIP push reported to CallKit | 01 RingDoctorOrPatientJob |
| RT-38 | SMS fallback after no answer + battery-setting guide on aggressive Android phones | 08 `calls.sms_fallback_seconds`; 01 RingFallbackSmsJob |
| RT-39 | Offline cache: encrypted DB, key in Keystore/Keychain released after app lock, limited contents, 5 offline PIN tries, wipe on sign-out or revoke | 01 section 6.3 |
| RT-40 | Consent `method` (`patient_otp` for assisted consults, with `proof_ref`); `assist_sessions` table; OTP purposes `consent_proof`, `assist_session` | 02 `consent_records`, `assist_sessions`, `otp_codes` |
| RT-41 | Recording access needs a basis (`basis_type`, `basis_id`: complaint, quality sample, incident, request) | 02 `recording_access_logs` |
| RT-42 | `consent_documents.purposes`, `consent_records.purpose` let one purpose be withdrawn alone | 02 `consent_documents`, `consent_records`; 01 gap 20 |
| RT-43 | `persons.birth_date` nullable with a check; move at 16 into an existing login is a merge; health-worker registration on someone else's phone creates a profile without login | 02 `persons` |
| RT-44 | Earnings hold setting + EarningsReleaseJob | 08 `payouts.earnings_hold_days`; 01 EarningsReleaseJob, section 5 |
| RT-45 | `payments.gateway` only 'sslcommerz' plus `method`; wallet and free parts are never `payments` rows, so reconciliation matches card/MFS money only | 02 `payments`, `checkouts.money_paid_taka` |
| RT-47 | `doctor_chats.status` gains `awaiting_payment` (data side of the pay step; the flow and endpoint are 04/05) | 02 `doctor_chats` |
| RT-48 | Canonical switch name `doctor.live_transcript` | 08 section 6 |
| RT-49 | Reward fraud per device across family groups | 02 `coupon_redemptions`, `invite_redemptions`; 08 `fraud.rewards_per_device_days`, section 4 check 12 |
| RT-50 | OTP purposes list completed | 02 `otp_codes.purpose` |
| RT-52 | `transcript_segments` UNIQUE (call_participant_id, seq), no partition | 02 `transcript_segments`; 01 section 12 |
| RT-53 | Withdrawal re-checked against the live available balance under a lock at approval | 02 `withdrawal_requests`; 01 section 5 |
| Low notes | `ai.confidence_bands` canonical in basis points; `quality.sample_bp` source FR-ADM-06; `ai.helper.rule_text` saved by ML only; danger-triage helper chats kept `retention.ai_chat_danger.years` (5) | 08 2.12, 2.14, 2.16 |

Left to other files (not owned here): RT-03, RT-08, RT-12, RT-13, RT-15 names, RT-19 names, RT-22, RT-41 permissions, RT-47 flow and endpoint, RT-50 endpoint list (A2: 03, 05, 07); RT-16 flow text, RT-21, RT-24, RT-25 flow, RT-26 screen, RT-31 flow, RT-38 screen, RT-51 (A3: 04, 06); RT-46 (07).

### 14.2 Names other files must change (canonical here)

| File | Uses | Must use |
|---|---|---|
| 03 | `user_devices` | `device_sessions` |
| 03 | `acting_for_profile_id` | `acting_for_person_id` |
| 03 | `consent_logs` | `consent_records` |
| 03 | `prev_hash` chain | row hash + daily `audit_seals` (no chain) |
| 03 | `retention.audit_years`, `retention.recordings_years`, `retention.ai_transcripts_days`, `retention.helper_chats_days` | the 08 section 2.16 keys (`retention.audit_logs.years`, `retention.recordings.years`, `retention.transcripts.years`, `retention.ai_chat.days`) |
| 03 | `access.emergency_minutes` 60, review 3 days, any DOC/DUT/SUP/ML | 30 minutes, 1 day, duty doctor or duty supervisor for their own case (`emergency_accesses.actor_role`, `context_type`, `context_id`) |
| 03 | password sign-in for staff | phone code + TOTP or staff PIN (`user_two_factor.method` IN ('totp','pin')) |
| 05 | OTP purposes | the 10 values of `otp_codes.purpose` |
| 05 | `payments.gateway` 'wallet' | gateway 'sslcommerz' only; wallet and free parts live on `checkouts` |
| 05 | first-wins instant accept for any duty doctor, `presence-duty.{shift_id}` offers | one offer to one doctor (`queue_entries.offered_doctor_id`); accept only by that doctor |
| 05 | payout run endpoints that compute balances | withdrawal requests + finance batches (`withdrawal_requests`, `payout_runs`, `payout_items`) |
| 05 | channel table | 05 stays the authority; 01 section 8 defers to it |
| 07 | `ai.live_transcript` | `doctor.live_transcript` |
| 07 | confidence bands 0.8 / 0.5 | `ai.confidence_bands` 8000 / 5000 basis points |
| 06 | AD-60 seed and reset buttons | read-only status card; `sample:seed` / `sample:reset` on the server |
| 04 | FL-29 reward at sign-up | reward on the invitee's first paid purchase |
| 04, 06 | DA-42, AD-44, AD-45 payout run | withdrawal request -> approval -> finance batch |

### 14.3 Round 3 (A2 leftovers from 03 "Left to other files")

| RT id | What changed | Where |
|---|---|---|
| RT-17 | `users.primary_app` replaced by `account_kind` ('patient','doctor','partner','staff'); UNIQUE (phone_hash, account_kind) and (email, account_kind), so a doctor's separate patient account uses the same number; roles must match the kind (trigger on `user_roles`) | 02 `users` |
| RT-03 | `refunds.reason_code` adds `consent_refused` | 02 `refunds` |
| RT-24 | `consults.close_kind` adds `unable_to_complete`; `refunds.reason_code` adds `unable_to_complete` | 02 `consults`, `refunds` |
| RT-08, RT-40 | `assist_sessions` row inserted only after the code verifies or in the in-person registration transaction; `expires_at` from new setting `hw.assist_session_hours` (default 4) | 02 `assist_sessions`; 08 2.9 |
| RT-08 | Limiter list now 14 (`qr_verify` and `hw_lookup` own rows) | 08 `rate_limits.<limiter>`, section 5 count |
| RT-10, RT-53 | `payout_runs.period_start` / `period_end` dropped for `scheduled_for`; `payouts.schedule` is only a reminder to finance | 02 `payout_runs`; 08 2.11 |
| RT-41 | `recording_access_logs.purpose` adds `complaint`, `incident`; both need a basis id | 02 `recording_access_logs` |
| Low notes | `ai_draft_items.confidence` and `transcript_segments.confidence` become `confidence_bp` 0 to 10000; danger chats and chats linked to a complaint or incident under legal hold (`ai_chat_sessions.legal_hold_until`) | 02 `ai_draft_items`, `ai_chat_sessions`; 08 2.16 |
| Already done in round 2 (confirmed) | tombstone + external `deletion-log` copy (RT-11, RT-34); adults in several families (RT-30); RT-27, RT-32, RT-33, RT-35, RT-52 columns; consent methods `in_app_tick`, `caregiver_on_behalf`, `patient_otp`, `doctor_verbal` with `recording_offset_ms`; `quality.sample_bp` cites FR-ADM-06; quiet hours exempt user-set medicine reminders; payout batches in `payout_runs` / `payout_items` | 02, 08 |

Names for others after round 3: 03 and 05 use `users.account_kind` (not `primary_app` or `kind`); 03 RT-14 `single_person_sample` -> `rule_sets.sample_mode`; 03 `transcript_segments` key = UNIQUE (call_participant_id, seq) (a call participant belongs to one consult, so adding consult_id is not needed); 07 reads `ai_draft_items.confidence_bp`.
