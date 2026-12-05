# Spec part 05: API (REST v1, webhooks, realtime, push)

- Change: `sdlc/0001-health-app-build/` · Tier T2 · Stage 2 Design · owner of this file: A2 (spec-security-api)
- Who uses it: the patient app and the doctor app (Flutter, Android + iOS), the patient web, doctor console and admin (React via Inertia, same Laravel app), the AI service (internal API only), partners (scoped tokens), SSLCommerz and LiveKit (webhooks).
- Roles and record rules: `03-permissions-security.md` (role codes PAT, FAD, CG, DOC, DUT, SUP, HW, PU, OPS, FIN, CE, ML, ADM, APR; "ANY" = any signed-in user; "PUBLIC" = no sign-in).
- Doc facts checked 5 Dec 2026 are marked "checked 5 Dec". Library versions are fixed in build readiness.

## 1. Conventions

### 1.1 Base path and versioning
- JSON API base: `https://<api-host>/api/v1`. One major version in the path (FR-FND-13). Additive changes (new fields, new endpoints) stay in v1; a breaking change makes `v2`, and v1 lives on for `api.v1_sunset_days` after v2 ships, announced with `Deprecation` and `Sunset` response headers.
- Apps send `X-App-Version` and `X-App-Platform` (`android`, `ios`, `web`). Below `app.min_version` the API answers 426 with a problem body telling the user to update.
- Webhooks are outside the versioned path: `/webhooks/...`. The AI service's callbacks use `/internal/...` on a private network only.
- Inertia pages (`/console/...`, `/admin/...`, patient web `/app/...`) call the same Actions/Services as the API controllers; their JSON helpers use the same `/api/v1` routes with the session cookie (below). The Inertia page routes themselves are not part of this public contract.

### 1.2 Authentication
| Client | Method | Notes |
|---|---|---|
| Patient app, doctor app | Bearer token (Laravel Sanctum personal access token, one per device) | `Authorization: Bearer <id>|<token>`; abilities `app:patient` or `app:doctor` + scopes; token stored hashed (SHA-256) on the server (checked 5 Dec) |
| Patient web, doctor console, admin, partner area | Session cookie (Sanctum stateful SPA auth on the same site) + CSRF token | `X-XSRF-TOKEN` header from the `XSRF-TOKEN` cookie |
| Partner machine access (optional, lab report push) | Sanctum token issued by ADM to a partner, abilities `partner:<id>:orders` | IP allowlist setting per partner |
| AI service to Laravel | HMAC-SHA256 signed request (`X-Signature`, `X-Timestamp`, 5-minute window) on the private network | secret in `.env` on both sides |
| Laravel to AI service | same HMAC scheme, opposite key | AI service has no public port |
| Webhooks in | per provider (section 3) | |
Sign-in flows (lead decisions G1, G2: phone code + PIN or device biometric for patients; phone code + TOTP or PIN for staff) are in 03 section 5. Every endpoint below is behind a role permission and a record policy.

### 1.3 Requests and responses
- JSON, UTF-8, `snake_case` field names. Request bodies only for POST/PUT/PATCH.
- Ids: public UUID v7 strings everywhere (`id`, `*_id`). Never internal integers.
- Time: ISO 8601 in UTC with `Z` (`2026-12-05T09:30:00Z`). Dates without time (birth date): `YYYY-MM-DD`. The apps show Asia/Dhaka and DD/MM/YYYY (BR-12); the API never formats for display.
- Money: integer whole taka in fields named `*_taka` (for example `fee_taka: 499`). No decimals, no strings, no floats (BR-11, FR-PAY-08). Vendor costs in foreign currency (AI) are integer `*_usd_micros`.
- Language: `Accept-Language: bn` or `en` picks message text and problem titles; data is never translated by the API except CMS content and templates that hold both.
- Low-data mode (FR-WEB-06): header `X-Data-Saver: on` (or the user preference) makes list responses return small image variants and omit optional blocks.

### 1.4 Errors: RFC 9457 problem details
Checked 5 Dec (rfc-editor.org): media type `application/problem+json`; standard members `type`, `title`, `status`, `detail`, `instance`; extension members allowed; obsoletes RFC 7807.
```json
{
  "type": "https://<api-host>/problems/slot-taken",
  "title": "This time is no longer free",
  "status": 409,
  "detail": "Another booking took this slot. Please choose another time.",
  "instance": "/api/v1/bookings",
  "code": "slot_taken",
  "request_id": "01JF3X...",
  "errors": { "slot_id": ["The selected slot is taken."] }
}
```
Extensions we use: `code` (stable machine code; the app maps it to a translated message), `request_id`, `errors` (field validation, 422 only), `retry_after_seconds` (429), `needed_taka` (withdrawal under the minimum, FR-PAY-10).
| Status | When |
|---|---|
| 400 | malformed JSON or header |
| 401 | no or bad token / session |
| 403 | role lacks the permission (record not visible = 404) |
| 404 | not found OR not allowed to see it (no existence leak) |
| 409 | state conflict (slot taken, already signed, idempotency key reused with another body) |
| 412 | `If-Match` ETag does not match (someone else changed it) |
| 422 | validation failed (`errors`) or business rule refused (`code`, for example `diagnosis_required`, `drug_blocked`, `video_only_drug`) |
| 423 | account or record locked (PIN lock, legal hold) |
| 426 | app version too old |
| 429 | rate limit (`Retry-After` header) |
| 503 | dependent service down (`code`: `call_service_unavailable`, `ai_unavailable`, `payment_gateway_unavailable`) |

### 1.5 Pagination, filtering, sorting
- Cursor pagination on EVERY list: `?limit=20&cursor=<opaque>`; `limit` default 20, max 100. Response: `{ "data": [...], "next_cursor": "...", "has_more": true }`. No total counts on large lists (admin reports have their own counts).
- Filters: `filter[field]=value` (for example `filter[status]=open&filter[from]=2026-12-01`). Allowed filters are listed per endpoint in the OpenAPI file; unknown filters give 422.
- Sort: `sort=field` or `sort=-field`; only listed fields. Doctor search default sort = soonest available (FR-BKG-01).
- Lists apply the record policy in the database query (03 RL-14).

### 1.6 Idempotency
- Header `Idempotency-Key: <uuid>` is REQUIRED on: create booking, reschedule, cancel, instant queue join, create payment, refund request, manual refund, payout run create/approve, withdrawal, sign prescription, amend/cancel prescription, send to pharmacy, create lab/pharmacy/care orders, package/plan purchase, data export request, doctor emergency action, send-to-duty-doctor. Marked "IDEM" in the tables.
- Server stores key + user + route + body hash + response for `api.idempotency_hours` (default 24). Same key + same body = the first response again. Same key + different body = 409 `idempotency_key_reused`.
- Business uniqueness backs it up (one booking per slot, one payment per `tran_id`, one sign per prescription version).

### 1.7 Concurrency: ETags
- Editable singletons return `ETag`; updates must send `If-Match` (412 on mismatch): profile, intake form, prescription draft, doctor schedule, settings, permission sets, CMS pages, sharing scopes. Marked "ETAG".
- `GET /meta/app-config` and CMS reads support `If-None-Match` (304) to save data on slow networks.

### 1.8 Rate limits
Limiter names and defaults are in 03 section 8.3. Every response carries `X-RateLimit-Limit` and `X-RateLimit-Remaining`; 429 carries `Retry-After`.

### 1.9 Files
Upload: ask for an upload slot, PUT the file to the returned short-lived URL, then call "complete" (scan runs, status `pending` until clean). Download: endpoints return a signed URL valid `files.url_minutes` (default 5), never the file through JSON. Recordings stream as HLS with signed segment URLs; no download URL exists.

## 2. Endpoint groups per module

Columns: Method | Path (under `/api/v1` unless it starts with `/webhooks` or `/internal`) | Roles | FR ids | Notes (PAG = paginated, IDEM = idempotency key required, ETAG = If-Match required, STEP = step-up required, RL = special rate limit).

### M01 Foundation and security
| Method | Path | Roles | FR | Notes |
|---|---|---|---|---|
| GET | /health | PUBLIC | FR-FND-07, NFR-05 | liveness; also `/health/ready` with DB, queue, storage, LiveKit, AI checks (admin token) |
| GET | /meta/app-config | PUBLIC | FR-ADM-09, FR-ACC-09, FR-CALL-12, FR-WEB-06 | brand name, logo URL, colours, languages, digits, min app version, public switches (indicator, ratings); ETag/304 |
| GET | /me/permissions | ANY | FR-FND-01 | permission codes for menus; server still checks |
| GET | /me/access-log | PAT, FAD | FR-FND-02, NFR-02 | who opened my (or my dependant's) record; PAG |
| GET | /admin/audit-logs | ADM, ML (clinical, R) | FR-FND-02, NFR-09 | PAG; filter actor, entity, action, date |
| GET | /admin/audit-logs/{id} | ADM | FR-FND-02 | before/after shown masked unless step-up |
| POST | /emergency-access | DOC, DUT, SUP, ML | FR-FND-14 | body: profile_id, reason (min 20 chars); returns window end; IDEM |
| GET | /admin/emergency-access | ML, ADM, SUP (own shift) | FR-FND-14 | PAG; filter reviewed |
| POST | /admin/emergency-access/{id}/review | ML, ADM | FR-FND-14 | outcome + note |
| GET | /admin/roles | ADM | FR-FND-01 | permission sets |
| POST | /admin/roles | ADM | FR-FND-01 | new permission set; STEP |
| PATCH | /admin/roles/{id} | ADM | FR-FND-01 | ETAG, STEP |
| GET | /admin/users | ADM, OPS | FR-FND-01 | PAG; filter role, status |
| POST | /admin/users | ADM | FR-FND-01, FR-SVC-09 | invite a staff user (email/phone + roles) |
| PUT | /admin/users/{id}/roles | ADM | FR-FND-01 | STEP |
| POST | /admin/users/{id}/lock | OPS (R), ADM (R) | FR-ACC-13 | signs out all devices, reason |
| GET | /admin/fraud-signals | OPS, ADM, FIN (S) | FR-FND-12 | PAG |
| PATCH | /admin/fraud-signals/{id} | OPS, ADM | FR-FND-12 | resolve / dismiss with note |
| GET | /admin/retention/deletion-log | ADM | FR-FND-09 | PAG |
| POST | /admin/legal-holds | ADM | FR-FND-09 | person or consult, reason |
| DELETE | /admin/legal-holds/{id} | ADM | FR-FND-09 | reason |
| GET | /admin/system/status | OPS, ADM | FR-FND-06, FR-FND-07 | uptime, queues, last backup, last restore test |
| GET | /consults/{id}/fhir-bundle | PAT, FAD, CG (S), DOC (S), DUT (S) | FR-FND-08 | FHIR R4-shaped Bundle of one consult |
Not HTTP: sample data seed/reset and test logins per role are server commands only (`SAMPLE_MODE=true`) (FR-FND-11, FR-FND-15). Encryption, rate limits, config-only storage move and the OpenAPI file are cross-cutting (FR-FND-03, FR-FND-05, FR-FND-10, FR-FND-13).

### M02 Accounts, family and consent
| Method | Path | Roles | FR | Notes |
|---|---|---|---|---|
| POST | /auth/otp/request | PUBLIC | FR-ACC-01, FR-FND-05 | phone, purpose (sign_in, sign_up, phone_change); RL `otp-send` |
| POST | /auth/otp/verify | PUBLIC | FR-ACC-01 | returns `sign_up_ticket` (new number) or `pin_ticket` (known number); RL `otp-verify` |
| POST | /auth/register | PUBLIC (ticket) | FR-ACC-01, FR-ACC-02, FR-ACC-06 | name, birth date, sex, area, language, PIN, consent ticks (1 required, 1 optional) with text versions; IDEM |
| POST | /auth/pin/verify | PUBLIC (ticket) | FR-FND-04, FR-ACC-13 | issues device token (`app:patient`); not needed when the user turned two-step off (G1: phone code only, also on a new device); RL `second-step` |
| POST | /auth/pin/reset | PUBLIC (fresh OTP ticket) | FR-ACC-12, FR-ACC-13 | lead G3: phone code then a new PIN (same PIN as the app lock); signs out other devices, notifies them, starts the 24 h cool-off on recordings and exports; RL 3 per 7 days |
| POST | /auth/staff/otp/verify | PUBLIC | FR-FND-04 | lead G2: staff first step = phone code (requested via /auth/otp/request, purpose `staff_sign_in`); returns `two_factor_ticket`, or a token if the user turned two-step off |
| POST | /auth/two-factor/challenge | PUBLIC (ticket) | FR-FND-04 | `code` (TOTP), `pin` or `recovery_code`; issues token (`app:doctor` from the doctor app) or the web session; RL `second-step` |
| POST | /auth/device-key/challenge | PUBLIC (ticket) | FR-FND-04 | lead G1: biometric path; the enrolled device signs a server challenge with its hardware key; only on a device enrolled after a PIN sign-in |
| POST | /me/device-key | ANY (app) | FR-FND-04, FR-ACC-12 | enrol this device's biometric-unlocked public key; STEP |
| POST | /auth/logout | ANY | FR-ACC-13 | revokes this token + its push tokens |
| GET | /me | ANY | FR-ACC-02, FR-ACC-17 | profile, roles, profile completeness % and missing fields |
| PATCH | /me/profile | PAT, FAD, CG, staff (own) | FR-ACC-02, FR-ACC-17 | ETAG |
| PATCH | /me/preferences | ANY | FR-ACC-09, FR-WEB-06, FR-WEB-07, BR-12 | language, digits, low-data, large text |
| GET | /me/two-factor | ANY | FR-FND-04 | on/off, may_disable |
| POST | /me/two-factor/enable | ANY | FR-FND-04 | turns two-step on; staff may add TOTP (returns secret, QR) or use the PIN |
| POST | /me/two-factor/confirm | staff roles | FR-FND-04 | code; then recovery codes |
| POST | /me/two-factor/disable | ANY (role allowed by setting) | FR-FND-04 | needs current second step; STEP; audited |
| POST | /me/two-factor/recovery-codes | staff roles | FR-FND-04 | regenerate; STEP |
| PUT | /me/pin | ANY | FR-ACC-12, FR-ACC-13 | old PIN + new PIN (the account PIN is also the app lock PIN, G1; doctor app lock = proposed CR-03) |
| POST | /me/step-up | ANY | FR-CALL-09, FR-ACC-11, FR-ACC-14 | PIN, TOTP or device key; returns a step-up window |
| GET | /me/devices | ANY | FR-ACC-13 | list |
| DELETE | /me/devices/{id} | ANY (own) | FR-ACC-13 | sign that device out |
| POST | /me/phone-change | ANY | FR-ACC-14 | starts: OTP to old and new; STEP |
| POST | /me/phone-change/{id}/confirm | ANY | FR-ACC-14 | both codes; revokes other tokens |
| POST | /phone-change-requests | PUBLIC (OTP on new number) | FR-ACC-14 | old SIM lost path (lead G11): creates a support check task in operations; evidence upload slots for NID or birth certificate photo; video selfie check is booked with support |
| GET | /admin/phone-change-requests | OPS, ADM | FR-ACC-14 | PAG |
| POST | /admin/phone-change-requests/{id}/decision | OPS (R), ADM (R) | FR-ACC-14 | second staff approval (03 C-07) |
| GET | /families/mine | PAT, FAD | FR-ACC-16 | members, dependants, max members |
| POST | /families | PAT | FR-ACC-16 | create family group |
| POST | /families/{id}/invitations | PAT (holder) | FR-ACC-16 | invite adult by phone; max members setting |
| POST | /family-invitations/{token}/accept | ANY patient-side | FR-ACC-16 | invitee has own login |
| DELETE | /families/{id}/members/{member_id} | PAT (holder), FAD (self = leave) | FR-ACC-16 | |
| GET | /profiles | PAT, FAD, CG | FR-ACC-03 | own + dependants + cared-for, with scopes |
| POST | /profiles | PAT, FAD | FR-ACC-03, FR-ACC-05 | create dependant; age checks |
| GET | /profiles/{id} | PAT, FAD, CG (S), DOC (S) | FR-ACC-02, FR-ACC-03 | fields filtered by sharing |
| PATCH | /profiles/{id} | PAT, FAD, CG (S) | FR-ACC-02 | ETAG |
| POST | /profiles/{id}/move-to-own-account | PAT, FAD + the person (OTP) | FR-ACC-05 | offered at own-account age |
| GET | /profiles/{id}/sharing | PAT, FAD | FR-ACC-10 | who sees what |
| PUT | /profiles/{id}/sharing | PAT, FAD | FR-ACC-10, FR-ACC-03 | ETAG |
| POST | /caregiver-links | PAT, FAD | FR-ACC-03, FR-ACC-04 | invite caregiver by phone with scopes |
| POST | /caregiver-links/{id}/accept | CG | FR-ACC-04 | |
| PATCH | /caregiver-links/{id} | PAT, FAD | FR-ACC-04, FR-ACC-10 | change scopes |
| DELETE | /caregiver-links/{id} | PAT, FAD, CG | FR-ACC-04 | ends at once |
| GET | /consent-texts/current | PUBLIC | FR-ACC-06, FR-ACC-08 | texts + versions, bn/en |
| GET | /me/consents | ANY | FR-ACC-15 | history; PAG |
| POST | /me/consents | ANY | FR-ACC-08, FR-ACC-15 | give / re-consent (version); IDEM |
| POST | /me/consents/{id}/withdraw | ANY | FR-ACC-15, FR-ACC-11 | tick 2 any time, freely; tick 1 opens the account close / deletion request (lead G4) |
| GET | /admin/consent-texts | ADM | FR-ACC-06 | all versions |
| POST | /admin/consent-texts | ADM | FR-ACC-08 | new version forces re-consent; STEP |
| POST | /me/data-requests | ANY | FR-ACC-11 | type export/correct/delete; STEP; IDEM; RL `exports` |
| GET | /me/data-requests | ANY | FR-ACC-11 | status; PAG |
| GET | /me/data-requests/{id}/download | ANY (own) | FR-ACC-11 | signed URL 24 h, max 3; STEP |
| GET | /admin/data-requests | OPS, ADM | FR-ACC-11 | PAG |
| PATCH | /admin/data-requests/{id} | OPS, ADM, DOC/ML (S) | FR-ACC-11 | status, note, outcome |
Not HTTP: the app lock (FR-ACC-12) is local; switching between family accounts on one phone (FR-ACC-16) uses the tokens already stored per account; child age checks (FR-ACC-05) run inside booking and profile rules.

### M03 Doctors and schedules
| Method | Path | Roles | FR | Notes |
|---|---|---|---|---|
| GET | /doctors | PUBLIC | FR-BKG-01, FR-DOC-07, FR-BKG-04 | search; filters speciality, language, fee range, sex, available_from; sort soonest; PAG |
| GET | /doctors/{id} | PUBLIC | FR-DOC-07 | name, qualification, BMDC no., speciality, languages, fee, next free time |
| GET | /specialities | PUBLIC | FR-DOC-06 | with departments |
| POST | /doctor-applications | PUBLIC (applicant sign-up) | FR-DOC-01 | BMDC no., degrees, speciality; IDEM |
| POST | /doctor-applications/{id}/documents | applicant | FR-DOC-01 | upload slot (1.9) |
| GET | /admin/doctor-applications | OPS (S), ML, ADM | FR-DOC-02 | PAG |
| POST | /admin/doctor-applications/{id}/decision | OPS (S), ML, ADM | FR-DOC-02 | checklist + approve/reject + reason |
| PATCH | /admin/doctors/{id}/status | ML, ADM, OPS (R) | FR-DOC-02, FR-DOC-03, BR-03 | suspend, hide, reinstate; reason |
| GET | /doctor/me/credentials | DOC | FR-DOC-03, FR-DOC-08 | expiry dates + warnings |
| POST | /doctor/me/credentials | DOC | FR-DOC-08 | renewal upload |
| POST | /admin/doctors/{id}/credentials/{credential_id}/decision | OPS (S), ML, ADM | FR-DOC-08 | resets the warning |
| GET | /doctor/me/schedule | DOC | FR-DOC-04 | weekly template, slot length, breaks |
| PUT | /doctor/me/schedule | DOC | FR-DOC-04 | ETAG; future booked slots kept |
| GET | /doctor/me/leaves | DOC | FR-DOC-04 | PAG |
| POST | /doctor/me/leaves | DOC | FR-DOC-04, FR-BKG-04 | clashes with bookings returned for the doctor to handle (FR-DPT-09) |
| DELETE | /doctor/me/leaves/{id} | DOC | FR-DOC-04 | |
| PUT | /admin/doctors/{id}/schedule | OPS (R), ADM (R) | FR-DOC-04 | ETAG; reason |
| GET | /admin/shifts | OPS, SUP, ML, ADM | FR-DOC-05 | roster by week; PAG |
| POST | /admin/shifts | OPS, ML, ADM | FR-DOC-05 | shift with duty doctors + supervisor |
| PATCH | /admin/shifts/{id} | OPS, ML, ADM, SUP (own shift) | FR-DOC-05 | ETAG |
| POST | /admin/specialities | ML, ADM | FR-DOC-06 | |
| PATCH | /admin/specialities/{id} | ML, ADM | FR-DOC-06 | |

### M04 Find and book
| Method | Path | Roles | FR | Notes |
|---|---|---|---|---|
| GET | /doctors/{id}/slots | PUBLIC | FR-BKG-01, FR-BKG-04 | `from`, `to`; only bookable slots (on duty, not on leave, in date) |
| POST | /danger-checks | PUBLIC and all patient-side roles | FR-BKG-11, BR-10 | answers to the danger list version; result `emergency` returns helplines + nearest hospitals first; works everywhere, also outside coverage (lead G20) |
| POST | /bookings | PAT, FAD, CG (S), HW (S) | FR-BKG-02, FR-BKG-13, FR-BKG-14, FR-ACC-05, FR-ADM-04, BR-14 | slot or follow-up of; profile; holds the slot `booking.hold_minutes` until paid; 409 if taken; 422 `outside_coverage` (only booking stops, G20); IDEM |
| GET | /bookings | PAT, FAD, CG (S), HW (S) | FR-BKG-02 | PAG; filter status, profile |
| GET | /bookings/{id} | PAT, FAD, CG (S), HW (S), DOC (S) | FR-BKG-02, FR-BKG-13 | consult label first / follow-up / BMDC follow-up |
| POST | /bookings/{id}/reschedule | PAT, FAD, CG (S) | FR-BKG-05 | rules from settings; IDEM |
| POST | /bookings/{id}/cancel | PAT, FAD, CG (S), OPS (R) | FR-BKG-05, FR-PAY-03 | refund by rules; IDEM |
| PUT | /bookings/{id}/intake | PAT, FAD, CG (S), HW (S) | FR-BKG-07 | symptom form; ETAG |
| GET | /bookings/{id}/intake | owner side, DOC (S), DUT (S) | FR-BKG-07, FR-AID-01 | |
| POST | /bookings/{id}/voice-notes | PAT, FAD, CG (S), HW (S) | FR-BKG-08 | upload slot, audio only |
| GET | /bookings/{id}/voice-notes/{note_id} | owner side, DOC (S), DUT (S) | FR-BKG-08 | signed stream URL |
| POST | /instant-queue/entries | PAT, FAD, CG (S), HW (S) | FR-BKG-03, FR-BKG-04 | after danger check; IDEM |
| GET | /instant-queue/entries/{id} | owner side | FR-BKG-03, FR-BKG-04 | position, live wait; doctor name + BMDC no. once assigned |
| DELETE | /instant-queue/entries/{id} | owner side | FR-BKG-03 | leave the queue, refund by rules |
| POST | /referrals | DOC (S), DUT (S) | FR-BKG-09 | to doctor or speciality; pending patient consent |
| POST | /referrals/{id}/consent | PAT, FAD | FR-BKG-09 | creates the booking request |
| GET | /partner-clinics/{id}/slots | PAT, FAD, CG | FR-BKG-10 | C priority |
| POST | /clinic-visits | PAT, FAD, CG (S) | FR-BKG-10 | to partner clinic queue; IDEM |
| POST | /admin/bookings/{id}/no-show-override | OPS (R), FIN (R) | FR-BKG-12 | the no-show job applies rules; humans only override |
Not HTTP: reminders (FR-BKG-06) and no-show detection (FR-BKG-12) are scheduled jobs that send through M09.

### M05 Calls
| Method | Path | Roles | FR | Notes |
|---|---|---|---|---|
| GET | /consults/{id} | participants, SUP (list fields) | FR-CALL-01, FR-DOC-07 | state, doctor identity, consult type, call mode, indicator switch |
| POST | /consults/{id}/consent | PAT, FAD (guardian), HW (records) | FR-ACC-07 | explicit per-consult consent; IDEM |
| POST | /consults/{id}/join-token | PAT, FAD, CG (S), HW (S), DOC (S), DUT (S), invited user | FR-CALL-01, FR-CALL-02, FR-CALL-08 | 422 `consent_required` without the consent row; returns LiveKit URL + token (section 4); 503 `call_service_unavailable` keeps the slot |
| POST | /consults/{id}/ring | DOC (S), DUT (S) | FR-CALL-05 | pushes the incoming-call notice to the patient's devices (section 6) |
| POST | /consults/{id}/ring/decline | patient side | FR-CALL-05 | patient declines; doctor sees it |
| POST | /consults/{id}/invitations | PAT, FAD | FR-CALL-08 | invite a REGISTERED user by phone; returns a 6-digit join code |
| POST | /consult-invitations/accept | ANY patient-side | FR-CALL-08 | code + sign-in; no link guests |
| GET | /consults/{id}/messages | participants | FR-CALL-07 | in-call chat; PAG |
| POST | /consults/{id}/messages | participants | FR-CALL-07 | client message id for de-duplication |
| POST | /consults/{id}/files | participants | FR-CALL-06 | upload slot; also stored to the vault |
| GET | /consults/{id}/files/{file_id} | participants | FR-CALL-06 | signed URL |
| PUT | /consults/{id}/checklist | DOC (S), DUT (S) | FR-CALL-11 | name+degree said, age + identity confirmed, adult present for a child |
| POST | /consults/{id}/drop-outcome | DOC (S), DUT (S) | FR-CALL-04 | `enough_service` yes/no + note; "no" opens call-back or refund by settings |
| POST | /consults/{id}/call-back | DOC (S), DUT (S) | FR-CALL-04 | within the hold time; rings again |
| POST | /consults/{id}/quality-samples | participants (app) | FR-CALL-10 | batch of client stats (bitrate, packet loss, mode switches) |
| GET | /consults/{id}/recording | PAT, and every FAD who manages the dependant (replay window, G15), DOC (S), DUT (S), ML/ADM/OPS/SUP (R) | FR-CALL-09 | STEP; `reason` required for staff; returns HLS URL valid 5 min; logged |
| GET | /admin/consults/{id}/call-quality | OPS, ADM | FR-CALL-10 | per-consult line |
| GET | /admin/consults | OPS, ADM, SUP (shift) | FR-ADM-01, FR-CALL-10 | PAG; list fields only |
| POST | /webhooks/livekit | LiveKit server | FR-CALL-01, FR-CALL-04, FR-CALL-09, FR-CALL-10 | signed JWT + body SHA-256 (section 3.2) |
Not HTTP: audio fallback on a weak network and reconnect (FR-CALL-03, FR-CALL-04 reconnect part) are LiveKit client behaviour; the indicator switch (FR-CALL-12) comes from `/meta/app-config` and `/consults/{id}`.

### M06 Prescription
| Method | Path | Roles | FR | Notes |
|---|---|---|---|---|
| GET | /consults/{id}/prescription | DOC (S), DUT (S) | FR-RX-01, FR-RX-14 | current draft or signed version |
| PUT | /consults/{id}/prescription | DOC (S), DUT (S) | FR-RX-01, FR-RX-14, FR-AID-05 | draft: diagnosis, items, tests, advice (Bangla), follow-up; ETAG |
| POST | /consults/{id}/prescription/check | DOC (S), DUT (S) | FR-RX-03, FR-RX-05 | rule set version + consult mode/type; returns blocked / video-only / follow-up-only / interaction / allergy warnings |
| POST | /prescriptions/{id}/sign | DOC (S), DUT (S) | FR-RX-02, FR-RX-06, FR-DPT-08 | server re-runs checks; 422 `diagnosis_required`, `drug_blocked`, `video_only_drug`; optional `local_confirm`; IDEM |
| POST | /prescriptions/{id}/amend | DOC (signer) | FR-RX-08, BR-13 | reason; creates version n+1 (draft) to sign; IDEM |
| POST | /prescriptions/{id}/cancel | DOC (signer), ML (R) | FR-RX-08 | reason; patient notified; IDEM |
| GET | /prescriptions | PAT, FAD, CG (S), HW (S), DOC (S) | FR-VLT-02 | PAG; filter profile |
| GET | /prescriptions/{id} | PAT, FAD, CG (S), HW (S), DOC (S), PU (pharmacy, sent), ML (R) | FR-RX-01, FR-BKG-13 | |
| GET | /prescriptions/{id}/versions | owner side, DOC (S), ML (R) | FR-RX-08 | all versions with reasons |
| GET | /prescriptions/{id}/pdf | owner side, DOC (S), PU (sent) | FR-RX-07, FR-RX-14 | signed URL; A4 default (setting), only filled sections |
| GET | /verify/prescriptions/{code} | PUBLIC | FR-RX-06 | valid / amended / cancelled / not found + doctor name, BMDC no., date, patient initials + age band; no medicines; RL `public` 30/min |
| POST | /prescriptions/{id}/pharmacy-send | PAT, FAD, CG (S) | FR-RX-13, FR-SVC-03, BR-05 | pharmacy of the patient's choice + consent tap; IDEM |
| GET | /medicines | DOC, DUT, ML, ADM | FR-RX-04 | `q` search brand + generic; returns list tag (O/A/B-1/B-2/blocked) of the active rule set; PAG |
| GET | /medicines/{id} | DOC, DUT, ML, ADM | FR-RX-04 | |
| POST | /admin/medicine-imports | ML | FR-RX-04, FR-ADM-03 | file import replaces the sample list (P19); IDEM |
| GET | /admin/medicine-rule-sets | ML, ADM (read) | FR-RX-03, FR-ADM-03 | versions |
| POST | /admin/medicine-rule-sets | ML | FR-ADM-03 | new draft version |
| POST | /admin/medicine-rule-sets/{id}/publish | ML | FR-ADM-03 | applies to new prescriptions only; STEP |
| GET | /me/medicine-reminders | PAT, FAD, CG (S) | FR-RX-10 | from signed prescriptions; PAG |
| PATCH | /me/medicine-reminders/{id} | PAT, FAD, CG (S) | FR-RX-10 | on/off, times |
| POST | /consults/{id}/follow-up-reports | PAT, FAD, CG (S) | FR-RX-12 | free within `followup.report_window_days`; vault item ids |
Created by the sign action (no own endpoint): lab orders listed on the prescription (FR-RX-09, the patient books collection in M13), medicine reminders (FR-RX-10), follow-up booking offer (FR-RX-11, booked through `POST /bookings` with `follow_up_of`).

### M07 Health record vault
| Method | Path | Roles | FR | Notes |
|---|---|---|---|---|
| POST | /uploads | owner side, DOC (S), PU (S), applicant | FR-VLT-01 | declares type, size (after client reduction), purpose; returns upload URL; RL `upload` |
| POST | /uploads/{id}/complete | same | FR-VLT-01 | starts type check + scan; status pending/clean/refused |
| GET | /profiles/{id}/vault-items | owner side, DOC (S), DUT (S) | FR-VLT-02, FR-VLT-05 | PAG; filter type, from; `since` for offline sync |
| POST | /profiles/{id}/vault-items | owner side, DOC (S) | FR-VLT-02 | from a clean upload |
| GET | /vault-items/{id} | owner side, DOC (S), DUT (S), ML (R) | FR-VLT-02 | metadata |
| GET | /vault-items/{id}/file | same | FR-VLT-02 | signed URL |
| PATCH | /vault-items/{id} | owner side | FR-VLT-02 | title, date, person |
| DELETE | /vault-items/{id} | PAT, FAD (own uploads only) | FR-VLT-02, FR-ACC-11 | signed clinical documents refused |
| GET | /profiles/{id}/timeline | owner side, DOC (S) | FR-VLT-03 | date order; PAG |
| POST | /shares | PAT, FAD | FR-VLT-04 | items + doctor + expiry |
| GET | /shares | PAT, FAD | FR-VLT-04 | PAG |
| DELETE | /shares/{id} | PAT, FAD | FR-VLT-04 | revoke at once |
| GET | /doctor/shared-with-me | DOC | FR-VLT-04 | live shares only; PAG |
| POST | /vault-items/{id}/ocr | owner side | FR-VLT-06 | AI job; result needs the patient's confirm |
| GET | /profiles/{id}/observations | owner side, DOC (S) | FR-VLT-07 | series with the report's own range |
| POST | /profiles/{id}/observations | owner side, DOC (S) | FR-VLT-07, FR-VLT-09 | human-confirmed values; danger-range check on write |
| GET | /profiles/{id}/wellness-entries | owner side | FR-VLT-08 | PAG |
| POST | /profiles/{id}/wellness-entries | owner side | FR-VLT-08 | weight, BP, sugar |
| GET | /duty/critical-alerts | DUT, SUP | FR-VLT-09 | open alerts of the shift; PAG |
| POST | /duty/critical-alerts/{id}/acknowledge | DUT, SUP | FR-VLT-09 | action taken note |

### M08 Payments (sandbox)
| Method | Path | Roles | FR | Notes |
|---|---|---|---|---|
| POST | /checkout/quote | PAT, FAD, CG (S), HW (S) | FR-PAY-02, FR-PAY-04, FR-BNC-02, FR-BNC-04, FR-BNC-06 | server-side price lines in taka: fee, perk, coupon, tokens, wallet, total |
| POST | /payments | PAT, FAD, CG (S), HW (S) | FR-PAY-01, FR-PAY-08 | for booking / order / package / plan; quote id; returns gateway URL; IDEM |
| GET | /payments/{id} | payer | FR-PAY-01 | status (pending, paid, failed, on_hold, refunded) |
| GET | /me/payments | payer | FR-PAY-05 | PAG |
| GET | /payments/{id}/receipt | payer, FIN | FR-PAY-05 | PDF signed URL |
| GET | /payments/{id}/invoice | payer, FIN | FR-PAY-05 | PDF signed URL |
| GET | /payments/sslcommerz/return/{result} | browser (PUBLIC) | FR-PAY-01 | success/fail/cancel landing; shows "checking", never marks paid |
| GET | /me/wallet | PAT, FAD | FR-PAY-04 | balance taka |
| GET | /me/wallet/entries | PAT, FAD | FR-PAY-04 | PAG |
| POST | /payments/{id}/refund-requests | payer, OPS (R) | FR-PAY-03 | reason; IDEM |
| GET | /admin/refunds | FIN, ADM | FR-PAY-03 | PAG |
| POST | /admin/refunds | FIN (R), ADM (R) | FR-PAY-03 | manual refund; two-person above threshold; IDEM |
| POST | /admin/refunds/{id}/approve | FIN (not creator), ADM | FR-PAY-03 | sends the sandbox refund call; IDEM |
| GET | /admin/reconciliation/runs | FIN, ADM | FR-PAY-06 | PAG |
| POST | /admin/reconciliation/runs | FIN | FR-PAY-06 | upload gateway report; IDEM |
| GET | /admin/reconciliation/mismatches | FIN, ADM | FR-PAY-06 | PAG |
| PATCH | /admin/reconciliation/mismatches/{id} | FIN | FR-PAY-06 | resolve with note |
| GET | /admin/ledger | FIN, ADM | FR-PAY-08, FR-PAY-02 | PAG; filter account, from |
| POST | /admin/payout-runs | FIN | FR-PAY-07 | period; IDEM |
| GET | /admin/payout-runs | FIN, ADM | FR-PAY-07 | PAG |
| GET | /admin/payout-runs/{id} | FIN, ADM | FR-PAY-07, FR-DPT-05 | lines per doctor |
| POST | /admin/payout-runs/{id}/approve | FIN (not creator), ADM | FR-PAY-07 | STEP; IDEM |
| POST | /admin/wallet-adjustments | FIN (R) | FR-PAY-04, FR-BNC-06 | wallet or token balance; two-person above threshold; IDEM |
| GET | /doctor/me/earnings | DOC | FR-DPT-05, FR-PAY-10 | available, pending, minimum withdrawal, needed_taka |
| POST | /doctor/me/withdrawals | DOC | FR-PAY-10 | 422 `below_minimum` with `needed_taka`; IDEM |
| GET | /doctor/me/withdrawals | DOC | FR-PAY-10 | PAG |
| GET | /admin/withdrawals | FIN | FR-PAY-10 | PAG |
| POST | /admin/withdrawals/{id}/decision | FIN | FR-PAY-10 | approve/reject; IDEM |
| POST | /webhooks/sslcommerz/ipn | SSLCommerz | FR-PAY-01, FR-PAY-03 | section 3.1 |
| POST | /webhooks/bkash | bKash (behind switch) | FR-PAY-09 | C priority; signed SNS-format message per bKash docs (R4 1.1); built only if their sandbox allows |
Money model a/b (FR-PAY-02) is a setting; it changes the ledger lines written by the payment and payout actions.

### M09 Notifications, trust and support
| Method | Path | Roles | FR | Notes |
|---|---|---|---|---|
| POST | /me/push-tokens | ANY (app) | FR-NTF-01, FR-CALL-05 | kind `fcm`, `apns_voip`; device id |
| DELETE | /me/push-tokens/{id} | ANY | FR-NTF-01 | |
| GET | /me/notifications | ANY | FR-NTF-02 | PAG; unread count in header `X-Unread-Count` |
| POST | /me/notifications/read | ANY | FR-NTF-02 | ids or `all` |
| GET | /admin/message-templates | CE, ADM | FR-NTF-03 | per channel and language |
| PATCH | /admin/message-templates/{id} | CE, ADM | FR-NTF-03 | ETAG; lint refuses clinical placeholders in push/SMS |
| GET | /admin/message-log | OPS, ADM | FR-NTF-03, FR-ACC-01 | SMS and email log; OTP codes visible only when `SAMPLE_MODE=true` (K6); PAG |
| POST | /complaints | PAT, FAD, CG, DOC, DUT, SUP, HW, PU | FR-NTF-04 | category, text, linked consult or order |
| GET | /complaints | filer | FR-NTF-04 | PAG |
| GET | /complaints/{id} | filer, OPS, ML (clinical), SUP (shift), ADM | FR-NTF-04 | status history |
| POST | /complaints/{id}/messages | filer, handler | FR-NTF-04 | |
| GET | /admin/complaints | OPS, ML (S), SUP (S), ADM | FR-NTF-04 | PAG |
| PATCH | /admin/complaints/{id} | OPS, ML (S), SUP (S), ADM | FR-NTF-04 | status, assignee, closure note |
| POST | /support/threads | ANY | FR-NTF-05 | |
| GET | /support/threads | ANY (own) | FR-NTF-05 | PAG |
| POST | /support/threads/{id}/messages | owner, OPS, ADM | FR-NTF-05 | |
| POST | /support/callback-requests | ANY | FR-NTF-05 | preferred time |
| GET | /admin/support/threads | OPS, ADM | FR-NTF-05 | PAG |
| GET | /admin/care-call-tasks | OPS, ADM | FR-DPT-09, FR-NTF-05 | call-back and doctor-emergency tasks; PAG |
| PATCH | /admin/care-call-tasks/{id} | OPS | FR-DPT-09 | outcome |
| POST | /consults/{id}/reviews | PAT, FAD (rating + comment), DOC (S) (feedback) | FR-NTF-06 | only after close; one per side; IDEM |
| GET | /doctors/{id}/reviews | PUBLIC | FR-NTF-06, DR-17 | approved only AND ratings switch on; else empty list |
| GET | /admin/reviews | OPS, ADM | FR-NTF-06 | moderation queue; PAG |
| PATCH | /admin/reviews/{id} | OPS, ADM | FR-NTF-06 | approve / reject + reason |
| GET | /emergency-info | PUBLIC | FR-NTF-07, FR-NTF-08 | helplines + nearest hospitals by `upazila_id`; works for any area, inside or outside coverage (G20); cached for offline |
Helpline and hospital lists are edited through the settings endpoints (M11).

### M10 Doctor portal
| Method | Path | Roles | FR | Notes |
|---|---|---|---|---|
| GET | /doctor/me/queue | DOC | FR-DPT-01 | today, instant (if on duty), follow-ups, report follow-ups; live via channel |
| GET | /duty/queue | DUT, SUP | FR-BKG-03, FR-DPT-01, FR-DOC-05 | instant entries of the current shift |
| POST | /duty/queue/{entry_id}/accept | DUT | FR-BKG-03 | first wins (409 for the rest); IDEM |
| POST | /duty/queue/{entry_id}/reassign | SUP (R) | FR-DOC-05 | to a duty doctor of the shift |
| GET | /doctor/consults/{id}/patient-history | DOC (S), DUT (S) | FR-DPT-02 | only what RL-01/02 allow |
| PATCH | /consults/{id}/notes | DOC (S), DUT (S) | FR-DPT-03, FR-AID-04, FR-AID-07 | SOAP note; ETAG; diff vs AI draft stored |
| POST | /consults/{id}/close | DOC (S), DUT (S) | FR-DPT-03, FR-CALL-11 | needs checklist + (signed prescription or `no_prescription` reason) |
| POST | /consults/{id}/doctor-action | DOC (S), DUT (S), SUP (R) | FR-DPT-09 | `cancel`, `pass` (to doctor_id), `reschedule` (slot); reason; notifies patient + creates care-call task; IDEM |
| GET | /doctor/me/templates | DOC | FR-DPT-04 | PAG |
| POST | /doctor/me/templates | DOC | FR-DPT-04 | prescription / advice / favourite medicine |
| PATCH | /doctor/me/templates/{id} | DOC | FR-DPT-04 | |
| DELETE | /doctor/me/templates/{id} | DOC | FR-DPT-04 | |
| GET | /doctor/me/performance | DOC | FR-DPT-06 | consults, times, ratings if switch on |
| GET | /admin/doctors/{id}/performance | ML, ADM, APR | FR-DPT-06 | aggregate |
| GET | /doctor/chat-inbox | DOC (S), DUT (S) | FR-DPT-07, FR-AIP-06 | doctor-reviewed chats routed to the doctor or the duty queue; PAG |
| GET | /doctor/chat-inbox/{case_id} | DOC (S), DUT (S) | FR-DPT-07 | conversation + AI summary |
| POST | /doctor/chat-inbox/{case_id}/reply | DOC (S), DUT (S) | FR-DPT-07, FR-AIP-06 | reply shows doctor name + BMDC no.; IDEM |
| GET | /doctor/me/payouts | DOC | FR-DPT-05 | PAG |
Phone browser use of queue, chat and sign (FR-DPT-08) uses the same endpoints through the console.

### M11 Admin and settings
| Method | Path | Roles | FR | Notes |
|---|---|---|---|---|
| GET | /admin/dashboard | ADM, APR, OPS (S), FIN (S), ML (S) | FR-ADM-01 | tiles filtered by role |
| GET | /admin/settings | ADM, ML (clinical keys), FIN (read money keys) | FR-ADM-02, BR-08 | grouped catalogue |
| PATCH | /admin/settings/{key} | ADM, ML (clinical keys) | FR-ADM-02, FR-ADM-09, BR-08 | ETAG; money and role keys STEP; audit row |
| GET | /admin/settings/{key}/history | ADM, ML | FR-ADM-02 | PAG |
| POST | /admin/brand/logo | ADM | FR-ADM-09 | upload slot |
| GET | /admin/danger-sign-sets | ML, ADM (read) | FR-ADM-03, BR-10 | versions |
| POST | /admin/danger-sign-sets | ML | FR-ADM-03 | new draft (Bangla, Banglish, English phrases + check questions) |
| POST | /admin/danger-sign-sets/{id}/publish | ML | FR-ADM-03 | STEP |
| GET | /admin/coverage-areas | OPS, ADM | FR-ADM-04, BR-14 | tree division > district > upazila |
| PUT | /admin/coverage-areas | OPS, ADM | FR-ADM-04 | ETAG |
| POST | /recording-requests | PAT, FAD | FR-ADM-05 | for a consult older than the replay window |
| GET | /admin/recording-requests | OPS, ML, ADM | FR-ADM-05 | PAG |
| PATCH | /admin/recording-requests/{id} | ML/ADM (approve), OPS (deliver, close) | FR-ADM-05 | request > approve > deliver > close |
| GET | /admin/quality-reviews/sample | ML | FR-ADM-06 | random sample per setting |
| POST | /admin/quality-reviews | ML | FR-ADM-06 | score + notes |
| GET | /admin/cms/{type} | CE, ADM | FR-ADM-07, FR-WEB-02, FR-WEB-03 | type = pages, posts; PAG |
| POST | /admin/cms/{type} | CE, ADM | FR-ADM-07 | draft |
| PATCH | /admin/cms/{type}/{id} | CE, ADM | FR-ADM-07 | ETAG |
| POST | /admin/cms/{type}/{id}/publish | CE, ADM | FR-ADM-07 | |
| GET | /admin/reports/{report} | ADM, APR, FIN (money), OPS (ops), ML (clinical de-identified) | FR-ADM-08 | consults, money, doctors, complaints; small cells masked |
| POST | /admin/exports | same | FR-ADM-08 | CSV/XLSX job; RL `exports`; IDEM |
| GET | /admin/exports/{id}/file | requester | FR-ADM-08 | signed URL |
| POST | /incidents | DOC, DUT, SUP, HW, PU, OPS, ML, ADM | FR-ADM-10 | report |
| GET | /admin/incidents | ML, ADM, SUP (S) | FR-ADM-10 | PAG |
| GET | /admin/incidents/{id} | ML, ADM, SUP (S) | FR-ADM-10 | |
| PATCH | /admin/incidents/{id} | ML, ADM, SUP (S) | FR-ADM-10 | report > investigate > close |

### M12 The two AIs
| Method | Path | Roles | FR | Notes |
|---|---|---|---|---|
| GET | /consults/{id}/ai/brief | DOC (S), DUT (S) | FR-AID-01 | from intake, voice note, history; `status: ready / pending / unavailable` |
| GET | /consults/{id}/ai/transcript | DOC (S), DUT (S), ML (R) | FR-AID-02 | lines with speaker (from track) and time; PAG; live lines also by channel |
| POST | /consults/{id}/ai/prompts/{prompt_id}/dismiss | DOC (S) | FR-AID-03 | switch-gated |
| GET | /consults/{id}/ai/drafts | DOC (S), DUT (S) | FR-AID-04, FR-AID-05, FR-AID-06 | SOAP, prescription, care plan; each item with source line ids + confidence band |
| POST | /consults/{id}/ai/drafts/regenerate | DOC (S) | FR-AID-04 | IDEM |
| POST | /consults/{id}/ai/drafts/{draft_id}/apply | DOC (S), DUT (S) | FR-AID-04, FR-AID-05, FR-AID-07 | copies chosen items into the note / prescription draft; never signs |
| GET | /consults/{id}/ai/diff | DOC (S), ML | FR-AID-07 | accepted / edited / removed / added per item |
| POST | /helper/conversations | PAT, FAD, CG (S) | FR-AIP-01 | profile context id (which person) |
| GET | /helper/conversations/{id} | owner | FR-AIP-01 | messages with AI label and triage level |
| POST | /helper/conversations/{id}/messages | owner | FR-AIP-01, FR-AIP-02, FR-AIP-03, FR-AIP-04, FR-AIP-05 | danger first; RL `ai-helper`; 503 `ai_unavailable` shows doctor + emergency links |
| GET | /helper/doctor-finder | owner | FR-AIP-02 | open criteria only (speciality, language, sex, fee, availability); never ranking by "better" |
| POST | /helper/conversations/{id}/send-to-doctor | owner | FR-AIP-06 | creates a doctor-reviewed chat case; IDEM |
| GET | /admin/ai/switches | ADM, ML | FR-AIP-07, FR-AID-03, FR-AID-08 | per capability on/off + vendor |
| PATCH | /admin/ai/switches/{capability} | ADM (all), ML (clinical) | FR-AIP-07, FR-AID-08 | audit |
| GET | /admin/ai/usage | ADM, ML, FIN (cost) | FR-AID-08 | jobs, seconds, tokens, cost; PAG |
| POST | /admin/ai/evaluations | ML, ADM | FR-AID-08 | run the evaluation set against the active adapters |
| GET | /admin/ai/evaluations/{id} | ML, ADM | FR-AID-08 | pass/fail per criterion |
| POST | /internal/ai/jobs/{id}/result | AI service | FR-AID-01, FR-AID-04, FR-AID-05, FR-VLT-06 | HMAC; private network |
| POST | /internal/ai/consults/{id}/transcript-lines | AI service | FR-AID-02 | HMAC; batch of lines; rebroadcast to the doctor channel |
| POST | /internal/ai/consults/{id}/prompts | AI service | FR-AID-03 | HMAC; dropped if the switch is off |
The AI service's own API is in `07-ai.md` section 3.

### M13 Services (sample partners)
| Method | Path | Roles | FR | Notes |
|---|---|---|---|---|
| GET | /partners | PUBLIC | FR-SVC-05 | filter type, area; PAG |
| GET | /services/catalogue | PUBLIC | FR-SVC-01, FR-SVC-04, FR-SVC-06 | tests, nursing services, packages with prices in taka |
| POST | /lab-orders | PAT, FAD, CG (S), HW (S) | FR-SVC-01, FR-RX-09 | tests (from a prescription or chosen), address, time; IDEM |
| GET | /lab-orders | owner side | FR-SVC-01 | PAG |
| GET | /lab-orders/{id} | owner side, PU (S) | FR-SVC-01, FR-SVC-02 | |
| POST | /pharmacy-orders | PAT, FAD, CG (S) | FR-SVC-03, FR-RX-13 | prescription id + consent; IDEM |
| GET | /pharmacy-orders/{id} | owner side, PU (S) | FR-SVC-03 | |
| POST | /care-orders | PAT, FAD, CG (S) | FR-SVC-04 | nursing / physio; IDEM |
| POST | /orders/{type}/{id}/cancel | owner side, OPS (R) | FR-SVC-10 | type = lab, pharmacy, care, clinic |
| GET | /partner/orders | PU | FR-SVC-09, FR-SVC-10 | own partner only; PAG |
| GET | /partner/orders/{id} | PU | FR-SVC-09 | minimum fields (03 section 9.4) |
| PATCH | /partner/orders/{id}/status | PU | FR-SVC-10 | accepted, collected, delivered, reported, cancelled |
| POST | /partner/orders/{id}/reports | PU (lab) | FR-SVC-02 | upload slot; lands in the patient vault marked "from partner" |
| GET | /admin/partners | OPS, ADM | FR-SVC-09 | PAG |
| POST | /admin/partners | OPS, ADM | FR-SVC-09 | |
| PATCH | /admin/partners/{id} | OPS, ADM | FR-SVC-09 | |
| POST | /admin/partners/{id}/users | OPS, ADM | FR-SVC-09 | invite partner user |
| DELETE | /admin/partners/{id}/users/{user_id} | OPS, ADM | FR-SVC-09 | revokes tokens |
| GET | /admin/orders | OPS, ADM, FIN (money fields) | FR-SVC-10 | all order types; PAG |
| GET | /packages | PUBLIC | FR-SVC-06 | |
| POST | /packages/{id}/purchase | PAT, FAD | FR-SVC-06 | via checkout quote + payment; IDEM |
| GET | /plans | PUBLIC | FR-SVC-07 | family and corporate |
| POST | /plans/{id}/subscribe | PAT, FAD | FR-SVC-07 | prepaid period; IDEM |
| GET | /me/plan-memberships | PAT, FAD | FR-SVC-07 | benefits used/left |
| POST | /plan-memberships/{id}/members | PAT (holder), OPS (corporate) | FR-SVC-07 | add member |
| POST | /admin/packages | ADM | FR-SVC-06 | |
| PATCH | /admin/packages/{id} | ADM | FR-SVC-06 | |
| POST | /admin/plans | ADM | FR-SVC-07 | |
| PATCH | /admin/plans/{id} | ADM | FR-SVC-07 | |
| POST | /insurance-claims | PAT, FAD | FR-SVC-08 | C priority; sample insurer |
| GET | /insurance-claims/{id} | owner, PU (insurer) | FR-SVC-08 | |
| PATCH | /partner/claims/{id} | PU (insurer) | FR-SVC-08 | status |

### M14 Bionic perks (sample shop)
| Method | Path | Roles | FR | Notes |
|---|---|---|---|---|
| POST | /me/bionic-link | PAT, FAD | FR-BNC-01, FR-BNC-03 | one-time code from the shop account + consent; no lookup call to the shop |
| DELETE | /me/bionic-link | PAT, FAD | FR-BNC-01 | |
| GET | /me/perks | PAT, FAD | FR-BNC-02, FR-BNC-06 | tier, customer type, token balance |
| GET | /me/reward-tokens/ledger | PAT, FAD | FR-BNC-06 | PAG |
| POST | /coupons/validate | PAT, FAD, CG (S) | FR-BNC-04 | code + basket; rules result |
| GET | /me/invite-code | PAT, FAD | FR-BNC-05 | |
| POST | /invites/redeem | new user (at sign-up) | FR-BNC-05 | credits the inviter after the first paid consult (rule = setting) |
| POST | /integrations/bionic/tier-feed | Bionic shop (signed) | FR-BNC-01, FR-BNC-02, FR-BNC-03 | inbound only: hashed phone > tier list, HMAC signed; nothing is ever returned but `202` |
| GET | /admin/coupons | ADM, FIN (read) | FR-BNC-04 | PAG |
| POST | /admin/coupons | ADM | FR-BNC-04 | |
| PATCH | /admin/coupons/{id} | ADM | FR-BNC-04 | |
Perk tiers, customer types, token earn rate, value and expiry, invite reward = settings endpoints (M11).

### M15 Website and apps
| Method | Path | Roles | FR | Notes |
|---|---|---|---|---|
| GET | /cms/pages/{slug} | PUBLIC | FR-WEB-01, FR-WEB-03 | bn/en; legal pages carry `draft: true` |
| GET | /cms/posts | PUBLIC | FR-WEB-02 | PAG |
| GET | /cms/posts/{slug} | PUBLIC | FR-WEB-02 | |
The website journey (FR-WEB-04) uses the same booking, call and payment endpoints through the patient web. App delivery (FR-WEB-05, FR-WEB-08), easy-use design (FR-WEB-07) and the doctor app refusing patient logins (FR-WEB-08, token ability check) need no own endpoint.

### Endpoint count
Counted by script on this file (rows that start with an HTTP method in the module tables).
- Total endpoints: **343** (incl. 4 webhooks / inbound integrations and 3 internal AI callbacks; counted 5 Dec).

## 3. Webhooks

### 3.1 In: SSLCommerz IPN (FR-PAY-01, FR-PAY-03)
Checked 5 Dec (context7 `/websites/developer_sslcommerz_doc_v4`).
- `POST /webhooks/sslcommerz/ipn`, form-encoded. Fields used: `status` (VALID / FAILED / CANCELLED / EXPIRED / UNATTEMPTED), `tran_id`, `val_id`, `amount`, `currency`, `currency_type`, `currency_amount`, `store_amount`, `bank_tran_id`, `card_type`, `value_a..d`, `verify_sign`, `verify_key`, `risk_level`, `risk_title`.
- Handling: (1) store the raw notice (encrypted) with receipt time; (2) look up our payment by `tran_id` (we set it, random, unique); unknown = log + 200; (3) if `status = VALID`, call the Order Validation API `GET validator/api/validationserverAPI.php?val_id=...&store_id=...&store_passwd=...&format=json` (sandbox host now; credentials from `.env`); (4) accept only if the response status is VALID or VALIDATED and `tran_id`, amount (as integer taka) and currency equal our row; (5) `risk_level = 1` sets the payment to `on_hold` for FIN review; (6) mark paid, write ledger lines, confirm the booking, all in one DB transaction; (7) a second notice for the same `tran_id` is a no-op; (8) answer 200 quickly; heavy work goes to the queue.
- `verify_sign` / `verify_key` are checked as an extra step using the method of the official SSLCommerz library (the docs list the fields but the exact hashing rule was not in the pages read; build readiness confirms). The validation API call is the binding check.
- Optional IP allowlist for the gateway's notifier addresses (setting `payments.sslcommerz_ipn_ips`, empty = off).
- Refunds: the refund API (initiate + status) is called from the approve action; it requires our public IP to be registered with SSLCommerz on live (A2 tech fact-check 9). Refund status is polled by a job until final.

### 3.2 In: LiveKit events
Checked 5 Dec (LiveKit docs via context7 `/websites/livekit_io`).
- `POST /webhooks/livekit`, `Content-Type: application/webhook+json`. The `Authorization` header holds a JWT signed with our LiveKit API secret that includes a SHA-256 of the body. We verify the JWT and compare the hash of the RAW body (the PHP server SDK's webhook receiver, or the same steps in our code); failure = 401.
- Events used: `room_started`, `room_finished` (consult call end time), `participant_joined`, `participant_left`, `participant_connection_aborted` (drop detection for FR-CALL-04), `track_published`, `track_unpublished` (start/stop per-track egress), `egress_started`, `egress_updated`, `egress_ended` (store object keys, sizes, SHA-256 of recordings, FR-CALL-09).
- De-duplication by the event id; events can arrive out of order, so state changes check timestamps.

### 3.3 In: Bionic tier feed (FR-BNC-01..03)
- `POST /integrations/bionic/tier-feed`, body = list of `{phone_hash, tier, customer_type, valid_until}` where `phone_hash = HMAC-SHA256(shared_salt, E.164 phone)`. Headers `X-Signature` (HMAC-SHA256 of timestamp + body) and `X-Timestamp`; 5-minute window; replay ids stored. Response always `202` with no data. The health side matches hashes locally; the shop never learns who matched (A0 M14).

### 3.4 Out: partner webhooks (optional per partner)
- Events: `order.created`, `order.cancelled` (ids, type, scheduled time, status only; the partner then fetches the order with its token, which applies the minimum-data rule).
- Signed: `X-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "t.body">` with a per-partner secret; retries with backoff for 24 h; URL HTTPS only, set by ADM.

## 4. LiveKit join tokens (FR-CALL-01, FR-CALL-02, FR-CALL-08)
Checked 5 Dec: grants `roomJoin`, `room`, `canPublish`, `canSubscribe`, `canPublishData`, `canPublishSources`, `hidden`, `recorder`; "Omitted permissions are granted" for `canPublish`, `canSubscribe`, `canPublishData`, so every token sets them explicitly.
| Identity | Grants |
|---|---|
| Patient / family adult / caregiver / health worker / invited user | `roomJoin=true`, `room=<consult_id>`, `canSubscribe=true`, `canPublish=true`, `canPublishData=true` (in-call signalling only; chat goes through the API), `canPublishSources=[camera, microphone]` for video, `[microphone]` for audio consults, `canUpdateOwnMetadata=false` |
| Doctor | same as patient + metadata name, BMDC no. shown in the call header (FR-DOC-07) |
| AI listener (server agent) | `roomJoin=true`, `hidden=true`, `canSubscribe=true`, `canPublish=false`, `canPublishData=false` |
| Recorder (egress) | started server-side with `roomRecord` on a server token; recorder identity `recorder=true`, `hidden=true` |
- Identity = user public id + device id; name = display name. TTL `calls.token_minutes` (default 10). A new token per join; tokens are never cached by the app between consults.
- Room created server-side when the consult opens (empty timeout = `calls.room_empty_seconds`); E2EE is not used in this build because the AI listener and recorder must read the media (LiveKit agents can join E2EE rooms only when given the key, R2 B1); media is DTLS-SRTP encrypted in transit and the server is ours.

## 5. Realtime events (Laravel Reverb)
Channel authorisation goes through Laravel's broadcast auth endpoint; for the apps it is routed through the API group with `auth:sanctum` (checked 5 Dec, Laravel 13.x docs: `withBroadcasting(..., ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']])`). Presence channels return user data instead of `true` (checked 5 Dec). Every callback uses the same policies as the API.
| Channel | Who may listen | Events (payload, ids only unless stated) |
|---|---|---|
| `private-users.{user_id}` | that user | `notification.created` {id, type, title_key}; `session.revoked` {device_id}; `consent.required` {version} |
| `private-consults.{consult_id}` | participants of the consult | `consult.state_changed` {state, at}; `consult.doctor_ready` {doctor_id}; `consult.message_created` {message_id}; `consult.file_shared` {file_id}; `consult.ring` / `consult.ring_declined`; `consult.closed` |
| `private-consults.{consult_id}.doctor` | the consult's doctor (DOC/DUT) only | `ai.transcript_lines` {lines: [{id, speaker, text, at}]} (health data, doctor only); `ai.prompt` {id, kind, text}; `ai.drafts_ready` {draft_ids}; `ai.status` {status} |
| `private-instant-queue-entries.{entry_id}` | the patient side of that entry | `queue.position` {position, wait_minutes}; `queue.assigned` {doctor_id, name, bmdc_no, consult_id} |
| `presence-duty.{shift_id}` | duty doctors and the supervisor of the shift | presence (name, status); `queue.entry_added` {entry_id, consult_type, wait}; `queue.entry_taken` {entry_id, doctor_id}; `alert.critical_value` {alert_id}; `chat_case.added` {case_id} |
| `private-doctors.{doctor_id}` | that doctor | `queue.updated` {counts}; `booking.changed` {booking_id}; `chat_case.assigned` {case_id} |
| `private-partners.{partner_id}` | users of that partner | `order.created` / `order.updated` {order_id, status} |
| `private-ops` | OPS, ADM | `complaint.created`, `care_call_task.created`, `recording_request.created`, `fraud_signal.created` {id} |
| `private-finance` | FIN, ADM | `payment.on_hold`, `withdrawal.requested`, `reconciliation.mismatch` {id} |
Rules: payloads carry ids and statuses; the client fetches details through the API (which re-checks access). The only exception is the doctor-only AI channel, where live transcript lines are sent because a fetch per line is too slow. No event goes to public channels. Reverb tuning past about 1,000 connections (A2 tech fact-check 7) is a build-readiness item.

## 6. Push notifications (FR-NTF-01, FR-CALL-05, FR-BKG-06)
Content rule for every channel: no clinical content in the title or body (no diagnosis, medicine, test name or doctor speciality that reveals a condition); deep link opens the app, which asks for the app lock and fetches details (03 T13). Text comes from editable templates (FR-NTF-03) in the user's language.

### 6.1 Types
| Type | Android (FCM) | iOS | Data payload |
|---|---|---|---|
| `incoming_call` | FCM data message, `android.priority = high`; app shows a full-screen-intent notification on channel `calls` (importance high, ringtone) | PushKit VoIP push sent by our server directly to APNs, reported to CallKit at once | `{type, consult_id, call_id, caller_name, expires_at}` |
| `call_missed` / `call_back` | FCM notification + data, high | APNs alert | `{type, consult_id}` |
| `consult_reminder` | FCM notification, high (channel `reminders`) | APNs alert, priority 10 | `{type, booking_id, starts_at}` |
| `doctor_ready` (join now) | FCM notification, high | APNs alert, priority 10, time-sensitive interruption level | `{type, consult_id}` |
| `queue_assigned` | FCM notification, high | APNs alert | `{type, entry_id, consult_id}` |
| `prescription_ready` | FCM notification, normal | APNs alert | `{type, prescription_id}` |
| `medicine_reminder` | local notification scheduled on the phone from the API list (works offline), plus server push as fallback | same | `{type, reminder_id}` |
| `report_ready`, `order_status` | FCM notification, normal | APNs alert | `{type, order_id}` |
| `payment_status`, `refund_status` | FCM notification, normal | APNs alert | `{type, payment_id}` |
| `new_device_sign_in`, `security_notice` | FCM notification, high | APNs alert | `{type}` |
| `doctor_queue` (doctor app) | FCM notification, high (channel `duty`) | APNs alert, time-sensitive | `{type, entry_id}` |
| `critical_value_alert` (duty) | FCM notification, high | APNs alert, time-sensitive | `{type, alert_id}` |
| `chat_reply` (doctor replied) | FCM notification, normal | APNs alert | `{type, case_id}` |

### 6.2 Incoming calls when the app is closed
Facts checked 5 Dec:
- FCM: `android.priority: "high"` lets FCM wake a sleeping device; high-priority messages "generally should result in user interaction"; when sending only data fields to iOS, only `apns-priority: 5` is allowed, so FCM data messages cannot ring an iPhone (firebase.google.com docs via context7). The FCM v1 reference now marks the `token` target as deprecated in favour of `fid` during a transition; build readiness confirms which the Flutter plugin returns.
- Android 14+: `USE_FULL_SCREEN_INTENT` "can be granted only to apps that provide calling and alarm functionalities"; the Play Store revokes it on install for other apps; apps check `NotificationManager#canUseFullScreenIntent()` and can open `ACTION_MANAGE_APP_USE_FULL_SCREEN_INTENT` (source.android.com, fsi-limits page).
- iOS: VoIP pushes (`apns-push-type: voip`, topic `<bundle id>.voip`) must be reported to CallKit with `reportNewIncomingCall` before the handler returns; if not, the system ends the app, and repeated failures can stop VoIP pushes to the app (Apple DTS statement quoted on Apple Developer Forums; Apple's own PushKit page did not render its text for me, so mark this "checked via Apple forums, to re-read on the Apple page in build readiness"). Apps that do not use CallKit may not use PushKit.
Design:
1. Doctor taps "call patient" > `POST /consults/{id}/ring` > server creates a `call_id` with expiry `calls.ring_seconds` (default 45).
2. Android: high-priority FCM data message to each patient-side device of that consult; the app's messaging handler shows a full-screen-intent call notification on the `calls` channel (patient app declares calling capability; if `canUseFullScreenIntent()` is false, it shows a high-priority heads-up notification and the onboarding screen guides the user to the setting). Battery-saver guidance for Xiaomi, Oppo, Vivo, Realme etc. at first run (R4 section 5).
3. iOS: server sends a VoIP push to APNs with the APNs key from `.env`; the app reports it to CallKit immediately (native call screen); accept opens the app and joins with a fresh join token.
4. Both: if no answer within the ring time, `call_missed` push + an SMS log entry "Your doctor is calling, open the app" (SMS gateway later) and the doctor sees "not answered" with call-back options (FR-CALL-04 rules).
5. The LiveKit Flutter SDK does not provide CallKit or the Android call service; this is app-side work (A2 tech fact-check 4). The package choice is a build-readiness item.
6. Every app open fetches state from the server, so a lost push never loses the consult (R4 mitigation 7).

## 7. FR coverage notes
Every FR id appears in at least one endpoint row above, or in a "Not HTTP" note with the reason (cross-cutting rules, scheduled jobs, client-only behaviour). The lead's trace script can grep `FR-[A-Z]+-[0-9]+` in this file against requirements.md.

## 8. OpenAPI plan (FR-FND-13)
- One file: `apps/server/openapi.yaml`, OpenAPI 3.1, HAND-KEPT as the contract (design first): every path in section 2, request and response schemas, problem types, security schemes (bearer, cookie, HMAC for internal), pagination and idempotency headers as shared components.
- Reasons for hand-kept over generated: the contract is reviewed before code; the Flutter client is generated from it; generators from Laravel code miss policies and problem types.
- CI checks on every push: (1) the file validates (OpenAPI linter, ruleset: no unused schemas, every operation has an `operationId`, a `security` entry, at least one 4xx problem response); (2) a route-diff test fails if Laravel has an `/api/v1` route not in the file or the file has a path Laravel lacks; (3) contract tests: feature tests validate real responses against the schemas; (4) breaking-change check against `main` (removed paths or fields fail unless the path version changes).
- Dart client for `packages/core` generated from the file; generated code is not edited by hand.
- Internal AI API: separate `services/ai/openapi.yaml` (same checks), not exposed publicly.
- Tool names and versions are fixed in build readiness.
