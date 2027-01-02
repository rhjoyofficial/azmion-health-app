# Spec part 08: Settings and rule data

- Change: `sdlc/0001-health-app-build/` · Tier T2 · Stage 2 Design · owner of this file: A1 spec-core
- Inputs: requirements.md section 8 (settings catalogue) and section 12 (CR-03..CR-14 from the spec review of 6 Dec), BR-04, BR-06, BR-07, BR-08, BR-10, BR-12, BR-14, FR-ADM-02, FR-ADM-03, FR-RX-03, FR-NTF-07, FR-NTF-08, FR-VLT-09; review additions (section 12a); lead decisions of 5 Dec (G5, G6, G7, G14, G19, CR-03 proposed); setting names already used by `03-permissions-security.md`, `05-api.md` and `07-ai.md`.
- Tables that hold this data: `setting_definitions`, `settings`, `setting_changes`, `rule_sets`, `medicine_rules`, `danger_signs`, `critical_value_rules`, `helplines`, `hospitals` (see `02-data-model.md` module M11), plus the catalogue tables named in section 2.18.
- Status: design. Every default below is a SAMPLE for test data. Joy and the company set the real values; I do not decide prices, legal limits or clinical lists (rule K2, intent constraints).

## 0. How to read this file

- **One rule for the whole product:** no business value is written in code. Code reads a setting key (section 2) or the active version of a rule set (section 3). A test in Stage 3 fails the build if a key is read in code but not defined here, or defined here but never read.
- **Columns of the settings tables:**

| Column | Meaning |
|---|---|
| Key | the setting key. Dotted, lower case. This file is the canonical name list (section 6 maps other names to it). |
| Type | `bool`, `int`, `money_taka` (whole taka, bigint), `bp` (basis points, 0 to 10000 = 0% to 100%), `text`, `text_list`, `int_list`, `enum`, `json`, `file`, `duration` (stored as an int with the unit in the key name). Same list as `setting_definitions.type`. |
| Default (sample) | the seeded value. Sample, not a company decision. |
| Allowed | range or values. Checked by `SettingsService` on save and again by a database check for money and bp types. |
| Scope | where an override may exist: `G` global, `S` per speciality, `D` per doctor, `A` per area, `R` per role. Lookup order: doctor > speciality > area > role > global. |
| Who | the role that may change it (codes as in 03 section 2): `ADM` admin, `ML` medical lead (Admin holds it now, CR-02), `CE` content editor. Money settings and role-related settings need a fresh second step (step-up, 03 section 6.1). |
| Effect | `now` = used on the next read (cache cleared on save, within seconds). `new` = applies only to records created after `effective_from`; existing records keep the value they copied at creation (snapshot columns in 02). |
| Audited | always `yes`: every change writes `setting_changes` (old value, new value, who, reason, effective_from) and an `audit_logs` row (FR-ADM-02, NFR-09). The column is kept so nobody has to guess. |
| Source | the requirement or decision that asks for it. |

## 1. How settings work

```mermaid
sequenceDiagram
  participant U as Admin user (AD-32)
  participant C as Confirm dialog (AD-33)
  participant S as SettingsService
  participant DB as PostgreSQL
  participant K as Cache (Redis)
  participant R as Readers (all modules)
  U->>C: new value
  C->>U: old value, new value, effect note, reason box
  U->>S: confirm with reason (+ step-up for money and role settings)
  S->>S: validate type, range, allowed values, cross rules (section 4)
  S->>DB: one transaction: settings (version + 1), setting_changes row, audit_logs row
  S->>K: delete cached key (event setting.changed)
  R->>S: get(key, scope)
  S->>K: read, else DB, then cache
  S-->>R: typed value
```

- **Storage.** `setting_definitions` holds the shape (key, type, default, range, allowed, scopes, edit permission, effect, sensitive flag, English description). It is seeded from section 2 of this file. `settings` holds the current value per scope. `setting_changes` is the append-only history.
- **Reading.** `SettingsService::get(key, scope)` returns a typed value. There is no raw `config()` call for business values. Missing value = the definition's default.
- **Snapshots.** A record that depends on a value at the time it was made copies it: the fee and platform share on the checkout, the recording mode on the consult, the hold time on the booking, the family size limit on the family group, the paper size on the prescription version, the upload target on the upload session, the doctor chat fee on the chat. So a change never rewrites history and every `new` setting stays honest.
- **Effective from.** A change may carry a future `effective_from` (for example a fee change from the 1st of next month). Until then the old value stays in force; a scheduled job does nothing special, because the read checks `effective_from`.
- **Sensitive settings.** Money, security and AI vendor settings are marked sensitive: shown only to ADM, and their history is visible only to ADM and the approver (read only).
- **No secrets here.** Keys, tokens and passwords live in `.env` only (Joy fills them). A setting may name an env variable (for example the AI vendor), never hold its value.

## 2. Settings catalogue

### 2.1 Brand and language (FR-ADM-09, DR-21, DR-22, BR-12, CR-12)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `brand.name_en` | text | Dorodi | 2 to 40 chars | G | ADM | now | yes | DR-21, catalogue "product name" |
| `brand.name_bn` | text | empty (Bangla screens then show `brand.name_en`, "Dorodi") | empty, or 2 to 40 chars | G | ADM | now | yes | FR-ADM-09, CR-12, DR-21 |
| `brand.logo_file` | file | seeded mark from `design/brand` | SVG or PNG, max 1 MB | G | ADM | now | yes | catalogue "logo" |
| `brand.colour_tokens` | json | {"primary":"#0E7C74","on_primary":"#FFFFFF","ai":"#5B47D6","perk":"#8A5F00","danger":"#C62828","surface":"#FFFFFF","text":"#1B1F23"} | hex colour for each fixed token name of the design system; a missing token falls back to the design system value; text and on-colour pairs checked against WCAG AA on save | G | ADM | now | yes | FR-ADM-09, CR-12, catalogue "colour tokens" |
| `brand.support_phone` | text | Sample 09600-000000 | phone format | G | ADM | now | yes | FR-NTF support |
| `lang.patient_default` | enum | bn | bn, en | G | ADM | now | yes | DR-22 |
| `lang.staff_default` | enum | en | bn, en | G | ADM | now | yes | DR-22 |
| `lang.enabled` | text_list | [bn, en] | subset of {bn, en}, at least one | G | ADM | now | yes | catalogue "languages" |
| `lang.digits` | enum | latin | latin, bangla | G | ADM | now | yes | DR-15, BR-12 |
| `system.sample_mode` | bool | true | true; false only when every active rule set has `sample_mode` = false (published by a named medical lead and reviewed by a different user) and no `is_sample` doctor is bookable | G | ADM (step-up) | now | yes | FR-FND-11, lead RT-07 (seed and reset commands refuse when false), RT-14 |

Brand is read at run time (CR-12). Every save of a `brand.*` key raises `brand_version` by one. `GET /meta/app-config` returns the name, Bangla name (or the English one when empty), logo URL, colour tokens and `brand_version` with an ETag. The apps read it at start and on every resume, the website and consoles on every page load, and PDFs at render time. A new release is never needed for a brand change. Signed PDFs already rendered keep the brand they were rendered with.

### 2.2 Coverage and consult catalogue (BR-14, FR-ADM-04, FR-DOC-06)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `coverage.outside_text` | json | {"bn":"...","en":"This area is not covered yet. Emergency help still works."} | both languages filled | G | CE, ADM | now | yes | BR-14, PA-20, G20 |
| `consult.types` | text_list | [video, audio] | subset of {video, audio}, at least one | G, S | ADM | new | yes | catalogue "consult types per speciality" |
| `consult.default_minutes` | int | 15 | 5 to 60 | G, S, D | ADM | new | yes | slot length for new schedule templates |
Coverage areas themselves are data: `areas.in_coverage` (02 M11), edited on the coverage screen with the same confirm, reason and audit. Specialities are data: `specialities` (02 M03).

### 2.3 Fees, platform share and money model (BR-08, BR-11, FR-PAY-02, DR-12)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `payments.money_model` | enum | platform_collects | platform_collects, pass_through | G | ADM | new | yes | DR-12, FR-PAY-02 |
| `payments.platform_fee_bp` | bp | 2000 (20%) | 0 to 10000 | G, S, D | ADM | new | yes | catalogue "platform fee %" |
| `doctor_chat.fee_taka` | money_taka | 0 | 0 to 5000 | G, S | ADM | new | yes | lead G6 (doctor-reviewed chat; 0 = free) |
| `money.two_person_threshold_taka` | money_taka | 2000 | 0 to 1000000 | G | ADM | now | yes | 03 Gap G-12 (refunds and adjustments above it need a second FIN or ADM) |
| `payments.sslcommerz_ipn_ips` | text_list | [] (empty = check off) | IPv4 or CIDR | G | ADM | now | yes | 03 section 10 |
| `payments.discount_borne_by` | enum | platform | platform, shared | G | ADM | new | yes | RT-29 (platform = doctor share on the list fee; shared = on the fee after discounts; 02 posting rule 3) |
| `payments.gateway_fee_on_refund` | enum | platform_bears | platform_bears | G | ADM | new | yes | RT-28 (only value today; kept as a setting so the company can choose later without code) |
Consult fees per speciality, booking kind, mode and (optionally) doctor are data: `fee_schedules` (02 M08), each row with `valid_from` and `valid_to`, so a fee change is a new row, never an edit. The fee and the platform share are copied onto the checkout at creation.

### 2.4 Refunds and no-shows (BR-08, FR-BKG-05, FR-CALL-04, DR-07, lead G5)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `refunds.patient_cancel_full_hours` | int | 24 | 0 to 168 | G, S | ADM | new | yes | catalogue "refund rules" (cancel this many hours or more before start = full refund) |
| `refunds.patient_cancel_late_bp` | bp | 5000 | 0 to 10000 | G, S | ADM | new | yes | refund share for a later cancel |
| `refunds.doctor_no_show_bp` | bp | 10000 | 0 to 10000 | G | ADM | new | yes | R3 top complaint "paid and the doctor never came" |
| `refunds.not_enough_service_bp` | bp | 10000 | 0 to 10000 | G | ADM | new | yes | FR-CALL-04, DR-07 (doctor answers "patient did not get enough service") |
| `refunds.instant_queue_timeout_bp` | bp | 10000 | 0 to 10000 | G | ADM | new | yes | lead G5 (auto refund when no doctor takes the patient in time) |
| `refunds.destination` | enum | patient_choice | original_method, wallet, patient_choice | G | ADM | now | yes | FR-PAY wallet |
| `noshow.patient_grace_minutes` | int | 10 | 0 to 30 | G, S | ADM | new | yes | catalogue "no-show rules" |
| `noshow.doctor_grace_minutes` | int | 5 | 0 to 30 | G, S | ADM | new | yes | catalogue "no-show rules" |
| `noshow.patient_fee_kept_bp` | bp | 10000 | 0 to 10000 | G, S | ADM | new | yes | share kept when the patient does not join |
| `noshow.doctor_flag_after_count` | int | 3 | 1 to 20 | G | ADM | now | yes | doctor no-shows in 30 days before operations is alerted |
Refund amounts are computed in whole taka by the shared money helper (round half up, BR-11). A refund share (bp) is applied as a fraction of the whole checkout: the cash part goes back first, then the wallet part; the coupon and token parts are released in the same fraction; the doctor share is clawed back in the same fraction and may leave the doctor's available balance negative, which is netted against later earnings (lead RT-02). Every refund is a NEW balanced ledger entry, never a reversal (02 M08 posting rule 7). The gateway fee is not recovered (`payments.gateway_fee_on_refund`). A payment that arrives after the slot hold expired re-takes the slot if it is still free; otherwise it is refunded in full (reason `hold_expired_paid`) and the patient gets a one-tap rebook (lead RT-09).

### 2.5 Booking, queue and follow-up (FR-BKG-02..05, FR-BKG-03, FR-RX-12, lead G5, G7)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `booking.hold_minutes` | int | 10 | 3 to 30 | G | ADM | new | yes | slot held while paying (05) |
| `booking.doctor_drop_hold_minutes` | int | 15 | 5 to 60 | G | ADM | new | yes | catalogue "slot hold time after a doctor drop", FR-CALL-04 |
| `booking.reschedule_min_hours` | int | 6 | 0 to 168 | G, S | ADM | new | yes | catalogue "reschedule/cancel windows" |
| `booking.max_reschedules` | int | 2 | 0 to 5 | G | ADM | new | yes | catalogue "reschedule/cancel windows" |
| `booking.max_days_ahead` | int | 30 | 1 to 90 | G | ADM | now | yes | how far ahead slots can be booked |
| `slots.generate_ahead_days` | int | 30 | 7 to 90 | G | ADM | now | yes | slot generator job (01 section 7) |
| `slots.keep_past_days` | int | 90 | 30 to 3650 | G | ADM | now | yes | unbooked past slots pruned (02 M03) |
| `queue.instant.accept_seconds` | int | 30 | 10 to 120 | G | ADM | new | yes | lead G7, RT-06 (the offer goes to ONE doctor at a time; this is that doctor's time to accept before it moves to the next; no broadcast) |
| `queue.instant.max_wait_minutes` | int | 20 | 5 to 120 | G | ADM | new | yes | lead G5 (patient paid first; after this wait with no doctor = automatic refund, reason `instant_queue_timeout`) |
| `followup.report_window_days` | int | 14 | 0 to 60 | G, S, D | ADM | new | yes | catalogue "follow-up window days", FR-RX-12 (free report follow-up) |
| `access.consult_window_days` | int | 14 | 1 to 90 | G | ADM | now | yes | 03 section 4 (doctor may read the patient's record this long after the consult) |

### 2.6 Reminders and notifications (FR-NTF-01..05, FR-RX-10, lead G7)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `reminders.before_consult_minutes` | int_list | [1440, 60, 10] | 1 to 4 items, each 5 to 2880 | G | ADM | new | yes | catalogue "reminder times" |
| `reminders.medicine_default_times` | text_list | ["08:00", "14:00", "21:00"] | HH:MM, Asia/Dhaka, 1 to 6 items | G | ADM | new | yes | FR-RX-10 |
| `reminders.snooze_minutes` | int | 10 | 5 to 60 | G | ADM | now | yes | lead G7 |
| `notifications.lock_screen_detail` | enum | generic | generic, title_only | G | ADM | now | yes | 01 gap 13 (push text privacy) |
| `notifications.quiet_hours` | json | {"from":"23:00","to":"07:00"} | HH:MM pair; calls, danger and critical alerts, and medicine reminders the patient or doctor set for a time inside the window ignore it (RT-36) | G | ADM | now | yes | marketing-type and routine reminders not sent at night |
| `alerts.critical_ack_minutes` | int | 15 | 5 to 120 | G | ADM, ML | now | yes | RT-35 (critical value not acknowledged or no shift = escalation) |
Message wording is data: `notification_templates` (02 M09), versioned, edited by CE with ADM approval (catalogue "message templates").

### 2.7 Calls and recordings (FR-CALL-01..12, BR-07, DR-08, DR-23, lead G7)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `recordings.default_mode` | enum | audio_video | off, audio_only, audio_video | G | ADM, ML | new | yes | FR-CALL-09, CR-10, DR-08 (video for every speciality and consult type unless a rule row says otherwise) |
| `recordings.patient_replay_days` | int | 7 | 0 to 30 | G | ADM | new | yes | BR-07, DR-23 (lead G15: family adults of a dependant too) |
| `calls.ring_seconds` | int | 45 | 15 to 120 | G | ADM | now | yes | 04/05 ring flow |
| `calls.room_empty_seconds` | int | 300 | 60 to 1800 | G | ADM | now | yes | 05 (room closes when empty) |
| `calls.token_minutes` | int | 10 | 2 to 60 | G | ADM | now | yes | 03, 05 (LiveKit join token life) |
| `calls.invite_code.expiry_minutes` | int | 30 | 5 to 1440 | G | ADM | new | yes | lead G7 (caregiver or family call invite code) |
| `caregiver.may_share_recordings` | bool | false | - | G | ADM | now | yes | 03 section 3 M05 note |
| `calls.sms_fallback_seconds` | int | 30 | 10 to 120 | G | ADM | now | yes | RT-38 (no answer to a ring within this time = SMS "your doctor is calling, open the app") |
The 5-year recording retention is `retention.recordings.years` (section 2.16).

Recording mode (CR-10): overrides are rows in the data table `recording_mode_rules` (section 2.18), one row per speciality, per consult type, or per speciality and consult type. Lookup for a new consult, first match wins: speciality + consult type, then speciality, then consult type, then `recordings.default_mode`. The seed has NO rule rows (no audio-only presets). A consult in audio mode records audio only, whatever the rule says. The result is copied to `consults.recording_mode` when the consult is created, so a later change applies only to new consults.

### 2.8 Intake, uploads and vault (FR-BKG-07, FR-BKG-08, FR-VLT-01, FR-VLT-05, lead G7)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `intake.voice_note.max_seconds` | int | 120 | 30 to 600 | G | ADM | new | yes | lead G7 |
| `uploads.allowed_types` | text_list | [image/jpeg, image/png, image/heic, application/pdf, audio/aac, audio/ogg, audio/mp4] | from a fixed safe list in code (the list of what the server can scan) | G | ADM | now | yes | catalogue "upload size/types", 03 section 8.5 |
| `uploads.max_original_mb` | int | 50 | 1 to 200 | G | ADM | now | yes | catalogue "upload size" (before reduction) |
| `uploads.target_kb` | int | 1024 | 100 to 10240 | G | ADM | new | yes | catalogue "upload compression target", FR-VLT-01 |
| `files.url_minutes` | int | 5 | 1 to 60 | G | ADM | now | yes | 03 section 8.5 (signed URL life) |
| `vault.share_window_presets` | int_list | [24, 72, 168, 720] (hours) | 1 to 6 items, each 1 to 8760 | G | ADM | now | yes | lead G7 (share window choices) |
| `text.max_chars` | json | {"default":2000,"symptoms":1000,"chat":1000} | 100 to 10000 each | G | ADM | now | yes | 03 section 8.1 |

### 2.9 Family, caregivers and accounts (FR-ACC-03, FR-ACC-05, FR-ACC-16, BR-06, lead G12)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `family.max_members` | int | 8 | 2 to 20 | G | ADM | new | yes | catalogue "max members per family" |
| `accounts.own_account_age` | int | 16 | 12 to 18 | G | ADM | now | yes | catalogue "own-account age", BR-06, DR-05, 03 Concern C-06 |
| `accounts.profile_required_fields` | text_list | [name, birth_date, sex, area] | from the profile field list | G | ADM | now | yes | FR-ACC-17 (completeness %) |
| `accounts.phone_move_evidence_days` | int | 30 | 7 to 365 | G | ADM | now | yes | 03 section 6.4 |
| `accounts.number_reuse_block_days` | int | 90 | 0 to 365 | G | ADM | now | yes | 03 section 6.4 |
| `hw.assist_session_hours` | int | 4 | 1 to 24 | G | ADM | now | yes | lead RT-08, round 3 (sets `assist_sessions.expires_at`; the session also ends when its consult closes) |
The "last adult cannot leave while dependants remain" rule (lead G12) is fixed, not a setting: it is enforced by the leave Action and a trigger on `family_members` (02 M02).

### 2.10 Sign-in, sessions and security (FR-FND-04, FR-FND-05, FR-ACC-12, FR-ACC-13, NFR-01, CR-03, CR-05)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `two_step.roles_may_disable` | text_list | PAT, FAD, DOC, DUT | any subset of PAT, FAD, DOC, DUT; no other role code can be saved (CR-05) | G | ADM (step-up) | now | yes | FR-FND-04, CR-05, catalogue "roles that may turn off two-step login" |
| `otp.valid_minutes` | int | 5 | 1 to 15 | G | ADM | now | yes | catalogue "OTP limits" |
| `otp.max_attempts` | int | 5 | 3 to 10 | G | ADM | now | yes | catalogue "OTP limits" |
| `pin.max_attempts` | int | 5 | 3 to 10 | G | ADM | now | yes | 03 section 5.2 |
| `pin.lock_minutes` | int | 30 | 5 to 1440 | G | ADM | now | yes | 03 section 5.2 |
| `pin.daily_lock_attempts` | int | 10 | 5 to 50 | G | ADM | now | yes | 03 section 5.2 (then locked until PIN reset) |
| `pin.resets_per_7_days` | int | 3 | 1 to 10 | G | ADM | now | yes | 03 section 5.2 |
| `security.pin_reset_cooloff_hours` | int | 24 | 0 to 168 | G | ADM | now | yes | 03 section 5.1, Concern C-16 |
| `sessions.staff_idle_minutes` | int | 30 | 5 to 480 | G, R | ADM | now | yes | catalogue "session timeout", NFR-01 |
| `sessions.patient_web_idle_minutes` | int | 60 | 5 to 1440 | G | ADM | now | yes | 03 section 6.1 |
| `sessions.mobile_max_days` | json | {"patient":90,"doctor":30} | 1 to 365 each | G | ADM | now | yes | 03 section 6.1 |
| `sessions.mobile_idle_days` | json | {"patient":30,"doctor":7} | 1 to 365 each | G | ADM | now | yes | 03 section 6.1 |
| `sessions.step_up_minutes` | int | 10 | 1 to 60 | G | ADM | now | yes | 03 section 6.1 |
| `app_lock.background_seconds` | int | 60 | 0 to 3600 | G, R | ADM | now | yes | FR-ACC-12; the same value for the doctor app (CR-03) unless a role override is set |
| `rx.sign_session_max_hours` | int | 12 | 0 (off) to 72 | G | ADM, ML | now | yes | 03 section 12, Concern C-08 |
| `access.emergency_minutes` | int | 30 | 10 to 120 | G | ADM | now | yes | FR-FND-14, lead RT-04 (duty doctor or duty supervisor only, for a case they serve now) |
| `access.emergency_notify_patient` | bool | true | - | G | ADM | now | yes | 03 RL-03 |
| `access.emergency_review_days` | int | 1 | 1 to 7 | G | ADM, ML | now | yes | 03 RL-03, RT-04 (same-day review; admin is alerted at once anyway) |
| `rate_limits.<limiter>` | json | per 03 section 8.3, e.g. `rate_limits.otp_send` = {"per_phone":[5,60],"per_device":[10,60],"per_ip":[10,60]}; `rate_limits.api` = [120,1]; `rate_limits.ai_helper` = {"hour":30,"day":200} | counts 1 to 10000, minutes 1 to 1440 | G | ADM | now | yes | catalogue "OTP limits", 03 section 8.3 (limiters: otp_send, otp_verify, pin_verify, second_step, two_factor, api, public, qr_verify, booking_write, upload, ai_helper, hw_lookup, webhooks, exports; 14 limiters, `qr_verify` and `hw_lookup` each their own row, round 3) |
| `api.idempotency_hours` | int | 24 | 1 to 168 | G | ADM | now | yes | 05 |
| `api.v1_sunset_days` | int | 180 | 30 to 730 | G | ADM | now | yes | 05 |
| `app.min_version` | json | {"patient":{"android":"0.1.0","ios":"0.1.0"},"doctor":{"android":"0.1.0","ios":"0.1.0"}} | semantic versions | G | ADM | now | yes | 05 (HTTP 426 below it) |
| `fraud.max_accounts_per_device` | int | 8 (= family size) | 1 to 20 | G | ADM | now | yes | FR-FND-12 (family on one phone is not fraud; above this a fraud signal is raised) |
| `fraud.rewards_per_device_days` | int | 90 | 1 to 3650 | G | ADM | now | yes | RT-49 (one coupon use per coupon and one invite reward per device in this window, family group or not) |

Two-step rule (CR-05): a user may turn two-step off only when EVERY role the user holds is on `two_step.roles_may_disable`. A doctor who also holds a staff role (for example supervisor) cannot turn it off. When a role that is not on the list is added to a user, two-step turns back on at once and the user is asked to set it up at the next sign-in. Removing a code from the list turns two-step back on for every user who had it off under that code (job, audited).

### 2.11 Doctors, shifts and payouts (FR-DOC-01..08, FR-PAY-06, FR-PAY-10)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `doctors.approval_checklist` | text_list | [BMDC number checked (Sample), degree certificate seen, NID seen, photo matches, speciality evidence, signed terms] | 1 to 20 items | G | ADM, ML | new | yes | FR-DOC-02 (02 M03) |
| `doctors.credential_warn_days` | int | 60 | 7 to 180 | G | ADM | now | yes | FR-DOC-08 (renewal warning before expiry) |
| `shifts.rate.instant_gp_hour_taka` | money_taka | 400 | 0 to 100000 | G | ADM | new | yes | catalogue "shift rates" |
| `shifts.rate.speciality_hour_taka` | money_taka | 600 | 0 to 100000 | G, S | ADM | new | yes | catalogue "shift rates" |
| `shifts.rate.chat_review_hour_taka` | money_taka | 300 | 0 to 100000 | G | ADM | new | yes | catalogue "shift rates" (duty doctor reviewing AI-forwarded chats) |
| `payouts.schedule` | enum | weekly | weekly, fortnightly, monthly | G | ADM | new | yes | catalogue "payout schedule"; a REMINDER to finance that a batch is due; it computes nothing; the batch pays only APPROVED withdrawal requests (one payout mechanism, lead RT-10) |
| `payouts.run_weekday` | int | 4 (Thursday, ISO) | 1 to 7 | G | ADM | new | yes | catalogue "payout schedule" |
| `payouts.min_withdrawal_taka` | money_taka | 1000 | 0 to 100000 | G | ADM | new | yes | catalogue "doctor minimum withdrawal amount", FR-PAY-10; compared with the AVAILABLE BALANCE at request and again at approval (RT-10) |
| `payouts.earnings_hold_days` | int | 7 | 0 to 60 | G | ADM | new | yes | RT-44 (days after consult close before earnings move from pending to available; EarningsReleaseJob) |
| `payouts.bank_change_cooloff_hours` | int | 48 | 0 to 336 | G | ADM | now | yes | 03 Gap G-12 (no payout to a bank account changed less than this long ago) |
`duty_shifts.rate_setting_key` (02 M03) names one of the three `shifts.rate.*` keys; the rate is copied to the shift when it closes.

### 2.12 The two AIs (FR-AID-*, FR-AIP-*, FR-CALL-12, FR-VLT-06, D1, DR-09, DR-10)
Capability switches: the keys, defaults and rules are owned by `07-ai.md` section 7.4 and repeated here only so the seed has one list.
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `helper.general_info` | bool | true | - | G | ADM, ML | now | yes | DR-09 |
| `helper.doctor_finder` | bool | true | - | G | ADM, ML | now | yes | DR-09 |
| `helper.own_condition_to_duty_doctor` | bool | true | - | G | ADM, ML | now | yes | DR-09, FR-AIP-06 |
| `helper.report_reader` | bool | false | - | G | ML | now | yes | DR-09, FR-AIP-03 |
| `helper.medicine_explainer` | bool | true (test build, CR-06) | - | G | ML | now | yes | FR-AIP-04, CR-06; limits in 07 section 7.2; Concern C-13: adviser and medical lead check before real patients |
| `helper.triage` | bool | true | cannot be false while any `helper.*` is true | G | ML | now | yes | BR-10 |
| `doctor.brief` | bool | true | - | G, S | ADM, ML | now | yes | FR-AID-01 |
| `doctor.live_transcript` | bool | false | true only after the evaluation passes (07 section 10) | G, S | ADM, ML | now | yes | FR-AID-02 |
| `doctor.live_prompts` | bool | false | - | G, S | ML | now | yes | DR-10, FR-AID-03 |
| `doctor.drafts` | bool | true | - | G, S | ADM, ML | now | yes | FR-AID-04..06 |
| `doctor.voice_note_summary` | bool | true | - | G | ADM, ML | now | yes | FR-BKG-08 |
| `vault.ocr` | bool | false | - | G | ADM | now | yes | FR-VLT-06 |
| `ai.indicator` | bool | false | - | G | ADM | now | yes | D1, FR-CALL-12, catalogue "AI indicator switch" |
| `ai.vendor_mode` | enum | fake | fake, test_vendor, self_hosted | G | ADM | now | yes | FR-AID-08, catalogue "AI switches per capability + vendor" |
| `ai.adapter.stt_batch` | enum | fake | key of an active `ai_vendors` row | G | ADM | now | yes | 07 section 3 |
| `ai.adapter.stt_live` | enum | fake | key of an active `ai_vendors` row | G | ADM | now | yes | 07 section 3 |
| `ai.adapter.llm` | enum | fake | key of an active `ai_vendors` row | G | ADM | now | yes | 07 section 3 |
| `ai.adapter.ocr` | enum | fake | key of an active `ai_vendors` row | G | ADM | now | yes | 07 section 3 |
| `ai.breaker_failures` | int | 5 | 1 to 50 | G | ADM | now | yes | 07 section 3 |
| `ai.prompt_min_gap_seconds` | int | 60 | 10 to 600 | G | ML | now | yes | 07 section 5 |
| `ai.live_batch_ms` | int | 1500 | 500 to 10000 | G | ADM | now | yes | 07 section 4.3 |
| `ai.confidence_bands` | json | {"high":8000,"medium":5000} (bp) | 0 to 10000, high > medium | G | ML | now | yes | 07 section 6.2 (canonical unit is basis points; 07 writes 0.8 / 0.5 and aligns) |
| `ai.daily_budget_usd_micros` | json | {"default":2000000} (USD 2 per capability per day) | 0 to 1000000000 each | G | ADM | now | yes | 07 section 9 |
| `ai.usd_to_bdt_rate` | int | 12250 (taka x 100, so 122.50) | 1000 to 100000 | G | ADM | now | yes | 07 section 9 (cost report only; result rounded to whole taka by the money helper) |
| `ai.helper.rule_text` | json | {"bn":"...","en":"This helper gives general information only. It does not diagnose or prescribe."} | both languages filled | G | ML (a content editor may draft; only ML saves, because it is safety text) | now | yes | AD-31, BR-02 |

### 2.13 Prescriptions and documents (FR-RX-*, FR-PAY-09, lead G17, G18)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `rx.paper_size` | enum | A4 | A4, A5 | G | ADM | new | yes | catalogue "prescription paper size", FR-RX-14 |
| `rx.amend_reason_min_chars` | int | 10 | 5 to 200 | G | ADM, ML | now | yes | BR-13 |
| `rx.list_a_min_video_seconds` | int | 120 | 0 to 1800 | G | ML | new | yes | RT-32 (list A needs video actually held this long, read from `consults.video_seconds`) |
| `documents.invoice_purposes` | text_list | [package, plan, service_order] | subset of checkout purpose types | G | ADM | new | yes | lead G17 (a receipt for every payment; an invoice for these purposes) |
| `documents.number_prefix` | json | {"receipt":"RCT","invoice":"INV","credit_note":"CRN"} | 2 to 6 capital letters | G | ADM | new | yes | lead G17 |
Labels on PDFs are bilingual EN/BN, drug names in CAPITALS, advice in Bangla (lead G18): fixed layout rules, not settings.

### 2.14 Reviews, support and quality (FR-NTF-06, DR-17, lead G13, G14)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `reviews.ratings_enabled` | bool | false | - | G | ADM | now | yes | catalogue "ratings switch", DR-17; lead G14: ONE switch also controls whether ratings show in the doctor's own performance view |
| `reviews.ask_after_minutes` | int | 30 | 0 to 1440 | G | ADM | new | yes | FR-NTF-06 (post-consult review prompt) |
| `support.first_reply_hours` | int | 24 | 1 to 168 | G | ADM | new | yes | R3 complaint "unreachable support" |
| `complaints.resolve_days` | int | 7 | 1 to 60 | G | ADM | new | yes | BMDC 7.5 grievance (02 M09 `due_at`) |
| `quality.sample_bp` | bp | 500 (5% of consults) | 0 to 10000 | G | ADM, ML | now | yes | FR-ADM-06 quality review |
| `quality.review_criteria` | text_list | [identity checked, consent present, history taken, advice clear, prescription matches diagnosis] | 1 to 20 items | G | ML | new | yes | 02 `quality_reviews` |
| `reports.min_cell_size` | int | 5 | 1 to 50 | G | ADM | now | yes | 03 (approver sees aggregates only) |
| `data_rights.response_days` | int | 30 | 1 to 90 | G | ADM | new | yes | FR-ACC-11 (adviser to confirm the legal limit) |

### 2.15 Perks, tokens, loyalty, invites, packages (FR-BNC-01..06, FR-PAY-12, FR-SVC-*, CR-09)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `tokens.per_taka` | int | 120 (120 tokens = BDT 1) | 1 to 100000 | G | ADM (step-up) | now | yes | FR-PAY-12, CR-09, catalogue "token value" |
| `tokens.default_earn_per_taka` | int | 1 (1 token for each whole taka paid, when no earn rule matches) | 0 to 10000 | G | ADM | new | yes | FR-PAY-12, catalogue "earn rules" (rule rows in `token_earn_rules` win; a customer type may add `customer_types.token_earn_bp` on shop purchases) |
| `tokens.expiry_days` | int | 365 | 30 to 3650 | G | ADM | new | yes | catalogue "token expiry" (each lot keeps its own expiry, 02 `token_lots`) |
| `tokens.max_redeem_bp` | bp | 5000 | 0 to 10000 | G | ADM | new | yes | max share of one bill payable in tokens |
| `invite.reward_tokens` | int | 6000 (= BDT 50 at 120 tokens per taka) | 0 to 1000000 | G | ADM | new | yes | catalogue "invite reward", FR-BNC-05, CR-04 (paid after the friend's first paid purchase) |
| `invite.reward_tokens_new_user` | int | 0 | 0 to 1000000 | G | ADM | new | yes | catalogue "invite reward" |
| `perks.enabled` | bool | true | - | G | ADM | now | yes | FR-BNC (perks skipped, checkout still works, section 7 of requirements) |
| `loyalty.enabled` | bool | true | - | G | ADM | now | yes | FR-PAY-12, CR-09 (usage discount tiers) |
| `loyalty.window_days` | int | 90 | 30 to 365 | G | ADM | now | yes | FR-PAY-12 (spend and paid consults are counted over this rolling window) |
| `loyalty.stack_with_perk` | bool | false (ASSUMPTION: the better of the perk tier and the loyalty tier applies, not both) | - | G | ADM (step-up) | new | yes | FR-PAY-12, FR-BNC-02 |
Tokens (CR-09): one token ledger for the whole service and the shop (02 M14). Earn: the first active `token_earn_rules` row that matches the paid line (transaction type, consult type and mode, doctor, partner service, amount band, highest priority first) sets the tokens; no match = `tokens.default_earn_per_taka` x whole taka paid. Redeem: taka = floor(tokens / `tokens.per_taka`); only taka x `tokens.per_taka` tokens are spent, the rest stay (example: 250 tokens at 120 = BDT 2, 240 spent, 10 kept). `tokens.max_redeem_bp` caps the share of one bill. A change of `tokens.per_taka` re-values every balance at once (effect now; the confirm dialog shows the old and new value of all outstanding tokens; ASSUMPTION). Loyalty: `loyalty_status` is recomputed after each paid checkout and nightly from the last `loyalty.window_days`; the highest tier reached gives its `discount_bp` (capped by `max_discount_taka`) on the next eligible checkout. Perk tiers, customer types, coupons, packages, plans, earn rules and loyalty tiers are data tables (section 2.18).

### 2.16 Retention (FR-FND-09, BR-07, NFR-02; defaults follow 03 section 9.1)
| Key | Type | Default (sample) | Allowed | Who | Effect | Audited | Data |
|---|---|---|---|---|---|---|---|
| `retention.accounts.years_after_close` | int | 1 | 0 to 10 | ADM | now | yes | users, persons, contact |
| `retention.health_records.years_after_last_activity` | int | 5 | 5 to 30 | ADM, ML | now | yes | intake, notes, prescriptions, vault, observations (BR-07, 03 Concern C-03) |
| `retention.recordings.years` | int | 5 | 1 to 10 | ADM | now | yes | call audio tracks (BR-07) |
| `retention.recordings_video.years` | int | 5 | 0 to 10, never above `retention.recordings.years` | ADM | now | yes | call video tracks |
| `retention.transcripts.years` | int | 1 | 0 to 10 | ADM | now | yes | live and batch transcripts, AI drafts |
| `retention.ai_jobs.days` | int | 1825 | 30 to 3650 | ADM | now | yes | AI job metadata and diffs without raw text (07 section 8) |
| `retention.ai_chat.days` | int | 365 | 30 to 3650 | ADM | now | yes | patient helper chats |
| `retention.ai_chat_danger.years` | int | 5 | 1 to 30 | ADM, ML | now | yes | helper chats where triage showed danger (kept as possible evidence in a complaint); any chat linked to a complaint or incident is also held until `ai_chat_sessions.legal_hold_until` (legal hold, round 3) |
| `retention.consent_records.years_after_close` | int | 7 | 7 to 30; never shorter than the data the consent covers | ADM | now | yes | consent records (append-only) |
| `retention.audit_logs.years` | int | 7 | 5 to 30 | ADM | now | yes | audit log (append-only, whole monthly partitions) |
| `retention.access_logs.years` | int | 7 | 5 to 30 | ADM | now | yes | record access log |
| `retention.finance.years` | int | 7 | 7 to 20 | ADM | now | yes | payments, ledger, refunds, invoices, payouts, tokens (accountant to confirm) |
| `retention.complaints.years` | int | 5 | 1 to 20 | ADM | now | yes | complaints |
| `retention.support.years` | int | 5 | 1 to 20 | ADM | now | yes | support threads |
| `retention.incidents.years` | int | 5 | 1 to 20 | ADM | now | yes | incidents |
| `retention.reviews.years` | int | 5 | 1 to 20 | ADM | now | yes | reviews |
| `retention.stats.years` | int | 5 | 1 to 20 | ADM | now | yes | daily stats (no personal data) |
| `retention.quality.years` | int | 5 | 1 to 20 | ADM | now | yes | quality reviews |
| `retention.perks.years` | int | 5 | 1 to 20 | ADM | now | yes | Bionic link and perk data |
| `retention.video_events.days` | int | 365 | 30 to 1825 | ADM | now | yes | health video view events (CR-11); counts stay in daily totals |
| `retention.operations.years` | int | 5 | 1 to 20 | ADM | now | yes | rosters, shifts, care-call tasks; logins of staff and partners after they left |
| `retention.doctors.years_after_leave` | int | 5 | 5 to 30 | ADM | now | yes | doctor profile and credentials |
| `retention.data_rights.years` | int | 5 | 1 to 20 | ADM | now | yes | data rights requests |
| `retention.fraud_signals.years` | int | 2 | 1 to 10 | ADM | now | yes | fraud signals |
| `retention.deletion_logs.years` | int | 7 | 5 to 30 | ADM | now | yes | deletion log |
| `retention.notifications.days` | int | 365 | 30 to 3650 | ADM | now | yes | in-app notifications (monthly partitions) |
| `retention.message_logs.days` | int | 30 | 7 to 365 | ADM | now | yes | SMS and mail log (OTP texts) |
| `retention.call_quality.days` | int | 365 | 30 to 3650 | ADM | now | yes | call quality samples |
| `retention.device_sessions.days_after_revoke` | int | 365 | 30 to 3650 | ADM | now | yes | devices and sign-ins |
| `retention.backup_runs.days` | int | 365 | 30 to 3650 | ADM | now | yes | backup run log |
| `retention.exports.days` | int | 7 | 1 to 30 | ADM | now | yes | data export files |
Scope for all retention keys is global. A legal hold on a person or consult (03 section 9.1) stops deletion whatever the setting says. Lowering a retention value does not delete at once: the next nightly `RetentionSweepJob` uses the new value and writes `deletion_logs`; the confirm dialog says how many rows the next run will remove.

### 2.17 Low-data mode and easy use (FR-WEB-06, FR-WEB-07)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `low_data.default_on` | bool | false | - | G, A | ADM | now | yes | catalogue "low-data defaults" (an area override can switch it on for weak-network upazilas) |
| `low_data.image_max_kb` | int | 150 | 20 to 1000 | G | ADM | now | yes | catalogue "low-data defaults" |
| `low_data.video_off_by_default` | bool | true | - | G | ADM | now | yes | audio-first in low-data mode |
| `low_data.page_size` | int | 10 | 5 to 50 | G | ADM | now | yes | smaller list pages |
| `ui.large_text_default` | bool | false | - | G | ADM | now | yes | FR-WEB-07 (each user can still change it) |

### 2.18 Catalogue items held as data tables, not as single settings
Same rules as settings (confirm with reason, step-up for money, full history in `audit_logs`), but they are lists with their own screens:
| Catalogue item (requirements section 8) | Table (02) | Who | Versioning |
|---|---|---|---|
| coverage areas | `areas.in_coverage` | ADM | audit history |
| specialities | `specialities` | ADM, ML | active flag, never deleted |
| consult fees per speciality | `fee_schedules` | ADM | new row per change (`valid_from`, `valid_to`) |
| message templates | `notification_templates` | CE, ADM | versions; sent rows pin the version |
| consent texts and versions | `consent_documents` | ADM (CE drafts) | versions; consent records pin the version |
| perk tiers | `perk_tiers` | ADM | audit history |
| customer types | `customer_types` | ADM | audit history |
| coupons | `coupons` | ADM | audit history |
| packages and plans | `packages`, `plans` | ADM | audit history; purchases copy the price |
| token earn rules (CR-09) | `token_earn_rules` | ADM (step-up) | `valid_from`, `valid_to`; a ledger line pins the rule id |
| usage discount tiers (CR-09) | `loyalty_tiers` | ADM (step-up) | `valid_from`, `valid_to`; a checkout pins the tier id |
| recording mode per speciality and consult type (CR-10) | `recording_mode_rules` | ADM, ML | audit history; consults copy the mode |
| health video topics (CR-11) | `health_video_topics` | ADM, CE | active flag, never deleted |
| danger-sign list, medicine rule data, helplines, nearest hospitals per upazila, critical values | rule sets (section 3) | ML (ADM now) | versioned rule sets |

### 2.19 Fee difference and dues (FR-DPT-09, FR-PAY-04, FR-PAY-11, CR-08)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `pass.decision_minutes` | int | 30 | 5 to 1440 | G | ADM | now | yes | FR-PAY-11 (time the patient has to accept a pass to a dearer doctor; never later than the slot start; no answer = the original doctor's cancel / reschedule path) |
| `dues.allowed` | bool | true | - | G | ADM (step-up) | now | yes | FR-PAY-11, catalogue "dues on fee difference" (false = the patient must use the wallet or pay now, else decline) |
| `dues.max_open_taka` | money_taka | 1000 | 0 to 100000 | G | ADM (step-up) | now | yes | FR-PAY-11 (a due that would push the person's open dues above this is not offered; wallet or pay now only) |

Fee difference (CR-08): difference = new doctor's list fee minus the original list fee for the same consult type and mode, in whole taka (ASSUMPTION: perk, coupon and token discounts of the first checkout are not re-applied to the difference). Cheaper doctor: the difference goes to the patient's wallet at once (a `refunds` row, reason `fee_difference`, destination wallet). Dearer doctor: the patient sees the new doctor and fee and agrees first (ASSUMPTION); then wallet first, then pay now, else a due. An open due is added to the next booking for the same person and that booking cannot confirm until it is paid (ASSUMPTION). Finance or admin may waive a due with a reason.

### 2.20 Health videos (FR-EDU-01..06, CR-11)
| Key | Type | Default (sample) | Allowed | Scope | Who | Effect | Audited | Source |
|---|---|---|---|---|---|---|---|---|
| `videos.enabled` | bool | true | - | G | ADM | now | yes | FR-EDU-01 (false hides the area in every app) |
| `videos.doctor_needs_approval` | bool | true (ASSUMPTION) | - | G | ADM, ML | now | yes | FR-EDU-03 (admin's own uploads always publish at once) |
| `videos.max_upload_mb` | int | 500 | 10 to 4000 | G | ADM | now | yes | FR-EDU-06, catalogue "health video limits" |
| `videos.max_minutes` | int | 15 | 1 to 120 | G | ADM | now | yes | FR-EDU-06 |
| `videos.standard_max_height` | int | 720 | 360 to 1080 | G | ADM | new | yes | FR-EDU-06 (standard rendition) |
| `videos.low_data_kbps` | int | 300 | 100 to 1500 | G | ADM | new | yes | FR-EDU-01, FR-EDU-06 (low-data rendition) |
| `videos.disclaimer_text` | json | {"bn":"এটি সাধারণ স্বাস্থ্য তথ্য, ব্যক্তিগত চিকিৎসা পরামর্শ নয়।","en":"General information, not personal medical advice."} | both languages filled | G | ML (ADM now) | now | yes | FR-EDU-04, BMDC 7.4 (safety text, like `ai.helper.rule_text`) |

## 3. Rule data (versioned)

### 3.1 What is rule data
Five kinds of clinical and safety lists, each kept as versioned sets in `rule_sets` (02 M11):
| Kind | Entry table | Used by | Requirement |
|---|---|---|---|
| `medicine_rules` | `medicine_rules` | prescription screen check at add and at sign | FR-RX-03, BR-04, lead G19 |
| `danger_signs` | `danger_signs` | booking start check, instant queue, AI triage | FR-BKG-11, BR-10, FR-AIP-05 |
| `critical_values` | `critical_value_rules` | vault value alert to the duty doctor | FR-VLT-09 |
| `helplines` | `helplines` | emergency screen | FR-NTF-07 |
| `hospitals` | `hospitals` | emergency screen, nearest hospitals by upazila | FR-NTF-08 |
The requirements call helplines and hospitals "settings". They are rule sets here because they are lists the emergency screen must show exactly as approved, and a mistake must be traceable to a version. The screen to edit them sits next to the settings catalogue (AD-32 group "Emergency").

### 3.2 Life of a rule set version

```mermaid
stateDiagram-v2
  [*] --> draft: create (empty, or copy of the active version)
  draft --> draft: edit entries
  draft --> in_review: submit with change note
  in_review --> draft: send back with reason
  in_review --> active: publish (second person)
  active --> retired: a newer version is published
  retired --> [*]
```

- **Who (lead RT-14).** The medical lead edits and submits; ADM may too while the Admin holds the medical lead role (CR-02). Content editors and operations read only.
- **Sample mode only: one person may write and publish.** While `system.sample_mode` is true, the author may publish their own version; the version row stores `sample_mode` = true and every screen showing it carries a "Sample rules" badge. No fake second admin is seeded.
- **Real use: two different people.** Once sample mode is off, a database check requires `reviewed_by` and `published_by` to differ from `created_by`, and the author must be a named medical lead (role ML with a BMDC number on file). `system.sample_mode` cannot be switched off while any active rule set still has `sample_mode` = true (section 2.1). Naming that medical lead is a concern for Joy and Dr. Moin before real patients.
- **One active version per kind.** Unique index `(kind) WHERE status = 'active'` (02). Publishing is one transaction: old active to `retired`, new to `active`, `published_at` set, an `audit_logs` row, cache cleared.
- **Entries are frozen after publish.** A trigger refuses UPDATE and DELETE on entry rows whose set is `in_review`, `active` or `retired`. To change anything, copy the active version into a new draft.
- **Never deleted.** Retired versions stay forever, because records point at them.
- **Diff view.** Before publishing, the reviewer sees added, removed and changed entries against the active version.
- **Import.** A whole set can be loaded from a CSV into a new draft (for example the 200-medicine sample list, DR-19). The import never touches the active version.

### 3.3 How a new version applies only to new records (FR-ADM-03 acceptance)
- `RuleSetService::active(kind)` returns the active version id and its entries (cached until the next publish).
- Every record that used rule data stores the version id it used:
  - `prescription_versions.rule_set_id` = the medicine rule version checked at signing.
  - `danger_sign_checks.rule_set_id` = the danger-sign version shown to the patient.
  - `critical_alerts.rule_id` points at an entry of a fixed version.
- A signed prescription is never checked again: its version, its warnings and the doctor's acknowledgements stay as they were (BR-13).
- A prescription still in DRAFT when a new medicine rule version is published is checked again at signing against the new active version. Any new warning or refusal is shown before the doctor can sign. So "new version applies to new prescriptions only" means: signed ones keep their version; unsigned ones get the newest rules.
- The emergency screen always shows the active helplines and hospitals; the app keeps the last copy it received for offline use (PA-25 partial state) together with its version id.

### 3.4 Medicine rule data (lead G19)
Each row of `medicine_rules` matches a generic name or one medicine, carries a list tag, a condition (`applies_when`), an outcome (`on_violation`) and reason text. Behaviour comes only from the row; code knows the outcomes, not the lists.

Outcomes:
| `on_violation` | What the prescription screen does |
|---|---|
| `allow` | nothing shown |
| `warn` | yellow warning with `reason_en` (and `reason_bn` for the patient copy if needed); the doctor must tick "I have read this" to keep the item; stored as a `prescription_warnings` row of kind `rule` |
| `refuse` | red message with the reason; the item cannot be saved |

Sample meanings of the tags (FR-RX-03 says "O any mode, A video only, B follow-up rules, blocked never"). The B-1 and B-2 split below is a SAMPLE for test data; the medical lead (Admin now) and Dr. Moin set the real meanings:
| Tag | Sample rule rows | Sample reason text (EN) |
|---|---|---|
| O (over the counter) | one row, `applies_when` = {}, `on_violation` = allow | - |
| A (video first) | `applies_when` = {"video_seconds_below":"setting"}, `on_violation` = refuse (reads `consults.video_seconds` against `rx.list_a_min_video_seconds`, not the booked or last mode, RT-32) | "List A medicine: needs a video consult." |
| B-1 (follow-up, add-on) | `applies_when` = {"label_not":"follow_up"}, `on_violation` = warn | "List B-1: usually only in a follow-up. Confirm you have enough history." |
| B-2 (follow-up, continue only) | `applies_when` = {"label_not":"follow_up"}, `on_violation` = refuse; second row `applies_when` = {"requires_prior_rx_days":180}, `on_violation` = refuse | "List B-2: only to continue a medicine the patient already takes, in a follow-up. Link the earlier prescription if it is from outside Dorodi." |
| blocked | `applies_when` = {}, `on_violation` = refuse (database check: blocked rows must refuse) | "Not allowed by telemedicine." |

Conditions understood by the checker (closed list; a new condition needs code and a test):
| `applies_when` key | Meaning |
|---|---|
| `mode` | booked consult mode is this value (`video`, `audio`); not used for list A (RT-32) |
| `video_seconds_below` | fires when `consults.video_seconds` (during the call: seconds so far) is below N; the value "setting" means `rx.list_a_min_video_seconds` |
| `label` / `label_not` | consult label is / is not this value (`first`, `follow_up`, `report_follow_up`) |
| `requires_prior_rx_days` | fires when the patient has NO prior evidence of the same generic in the last N days. Prior evidence = a signed prescription on this platform, OR an outside prescription in the vault that the doctor links to the item and confirms (`prescription_items.prior_evidence_confirmed`, RT-33) |
| `age_below` / `age_at_least` | patient age in years at the consult date |
| `pregnancy` | the intake marks pregnancy yes |
| `max_days` | fires when the prescribed duration is longer than N days |
Several rows may match one item; the strongest outcome wins (refuse > warn > allow) and every matching reason is shown.

### 3.5 Danger-sign list (BR-10, DR-06)
- Each entry: code, Bangla and English label, who it applies to (all, child, adult, pregnancy, elderly), trigger phrases for the AI triage (Bangla and English), and the action: `emergency_first` (stop, show 999, helplines and nearest hospitals, then the duty doctor) or `duty_doctor_now` (priority to the duty doctor queue).
- Sample list for test data (marked Sample): chest pain or pressure, severe breathing difficulty, fainting or not waking, fits, heavy bleeding, sudden weakness of one side or face, severe burn, poisoning, high fever with stiff neck, in pregnancy: bleeding or severe headache with blurred vision, in a child: not feeding or very drowsy. The medical lead replaces it.
- The danger path is never switched off by a setting (`helper.triage` stays on while the helper is on; booking always shows the check; lead G20: emergency help everywhere, only booking stops outside coverage).

### 3.6 Helplines and nearest hospitals per upazila (FR-NTF-07, FR-NTF-08)
- Helplines: name, number, scope (national, district, upazila), area, hours. The national emergency number row (999) is seeded and marked `required`; publishing a helplines version without it is refused.
- Hospitals: upazila, name, kind (upazila health complex, district hospital, medical college, private, clinic), phone, address, emergency yes or no, map point, optional partner link, order. The emergency screen lists the patient's upazila first, then the district hospital.
- Test data: Barguna district upazilas (Amtali, Bamna, Barguna Sadar, Betagi, Patharghata, Taltali) each with sample rows marked "Sample"; numbers are placeholders until the company checks them.

### 3.7 Critical values (FR-VLT-09)
- Each entry: value code, unit, low and/or high critical limit, message in Bangla and English. A value outside a limit raises a `critical_alerts` row to the active duty shift. With no active shift, or no acknowledgement within `alerts.critical_ack_minutes`, the alert escalates: the patient sees the entry's message with helplines and nearest hospitals, and operations is alerted (RT-35). A duty doctor may open a free audio follow-up consult from the alert (booking kind `alert_followup`, RT-25).
- Sample rows for tests only (for example blood glucose, haemoglobin, potassium); the medical lead sets the real limits.

## 4. Cross-setting checks (run on save; a failing save is refused with the reason)
1. `recordings.patient_replay_days` must be shorter than `retention.recordings.years` x 365.
2. `retention.recordings_video.years` must not exceed `retention.recordings.years`.
3. `access.consult_window_days` must be at least `followup.report_window_days` (the doctor needs the record during the free follow-up).
4. `queue.instant.max_wait_minutes` x 60 must be at least 3 x `queue.instant.accept_seconds` (at least three doctors can be offered the patient before the refund).
5. `uploads.target_kb` must be below `uploads.max_original_mb` x 1024.
6. `sessions.mobile_idle_days.*` must not exceed `sessions.mobile_max_days.*`.
7. `fraud.max_accounts_per_device` must be at least `family.max_members` (FR-FND-12).
8. `helper.triage` cannot be false while any other `helper.*` is true.
9. `refunds.instant_queue_timeout_bp` below 10000 shows a warning in the confirm dialog (the patient paid first and got no doctor; the R3 research names slow or partial refunds as a top complaint). Allowed, because prices and refund rules are the company's call.
10. `two_step.roles_may_disable` accepts only PAT, FAD, DOC and DUT; any other role code is refused (CR-05).
11. `system.sample_mode` = false is refused while any active rule set has `sample_mode` = true (RT-14).
12. `fraud.rewards_per_device_days` applies even inside one family group (RT-49).
13. A change of `tokens.per_taka` shows the old and new taka value of all outstanding tokens in the confirm dialog (CR-09).
14. `brand.colour_tokens` is refused when a text colour on its background fails WCAG AA contrast (CR-12).
15. `videos.low_data_kbps` must be below the bitrate of `videos.standard_max_height` (CR-11).

## 5. Seeding and tests
- Stage 3 turns section 2 into the seed for `setting_definitions` (one row per key, with type, default, allowed, scopes, edit permission, effect, sensitive flag) and section 3 into one active sample version per rule kind. Seeds are idempotent: re-running never overwrites a value an admin changed.
- Tests (Stage 4 evidence):
  - every key read in code exists in `setting_definitions`, and every defined key is read somewhere (no orphans);
  - each `new` setting: change it, then show that an old record keeps its snapshot and a new record uses the new value;
  - each money and bp setting refuses a negative or fractional value at the database too;
  - publishing a medicine rule version: a signed prescription keeps its `rule_set_id`; a draft is re-checked at signing (FR-ADM-03 acceptance);
  - an A medicine is refused when `consults.video_seconds` is below `rx.list_a_min_video_seconds` (a call that started on video and fell to audio after 10 seconds is refused, RT-32); a blocked medicine cannot be added (FR-RX-03 acceptance);
  - with `system.sample_mode` = false, a rule set cannot be published by the user who created it; with it true, a self-published version carries `sample_mode` = true and the "Sample rules" badge (RT-14);
  - a partial refund posts a balanced new entry and claws back the doctor share in the same fraction (02 M08 rule 7, RT-02);
  - every setting change and every publish leaves a `setting_changes` or `audit_logs` row that no role can edit (NFR-09);
  - a supervisor, finance or admin user finds no two-step off switch; a doctor who also holds a staff role is refused (CR-05);
  - 250 tokens at `tokens.per_taka` = 120 redeem BDT 2 and spend 240 (CR-09);
  - a rule row "Dermatology = audio_only" records audio only on the next dermatology consult and video on every other one (CR-10);
  - changing `brand.colour_tokens.primary` changes the apps, site and a new PDF on next load (CR-12).
- Settings count in this file: 196 rows in section 2 after the spec review of 6 Dec (182 after red-team round 3, plus 14: 3 loyalty, 3 fee difference and dues, 7 health videos, 1 video event retention; 4 keys renamed, not added). 209 keys when the one `rate_limits.<limiter>` row is counted as its 14 limiters. Plus 14 data-table catalogue items (section 2.18) and 5 rule kinds (section 3).

## 6. Canonical key names (other spec files)
This file is the one list. Where another spec file uses a different name for the same setting, the name on the right is canonical; the owner of that file aligns it (A2 owns 03, 05, 07; A3 owns 04, 06).
| Name used elsewhere | Where | Canonical key |
|---|---|---|
| `retention.audit_years` | 03 | `retention.audit_logs.years` |
| `retention.recordings_years` | 03 | `retention.recordings.years` |
| `retention.ai_transcripts_days` | 03 Gap G-10 | `retention.transcripts.years` (value in years: 1 year = the proposed 365 days) |
| `retention.helper_chats_days` | 03 Gap G-10 | `retention.ai_chat.days` |
| "instant queue max wait before refund" | 06 G5 | `queue.instant.max_wait_minutes` |
| "doctor-reviewed chat fee" | 06 G6 | `doctor_chat.fee_taka` |
| "instant assignment accept timer" | 06 G7 | `queue.instant.accept_seconds` |
| "voice note max length" | 06 G7, PA-27 | `intake.voice_note.max_seconds` |
| "call invite code expiry" | 06 G7 | `calls.invite_code.expiry_minutes` |
| "share window presets" | 06 G7 | `vault.share_window_presets` |
| "reminder snooze minutes" | 06 G7 | `reminders.snooze_minutes` |
| "ratings switch" (public and doctor performance) | 06 G14 | `reviews.ratings_enabled` (one switch) |
| "slot hold time" | 06 PA-26 | `booking.hold_minutes` |
| "follow-up window days" | requirements section 8 | `followup.report_window_days` |
| "own-account age" | requirements section 8 | `accounts.own_account_age` |
| "upload compression target" | requirements section 8 | `uploads.target_kb` |
| "prescription paper size" | requirements section 8 | `rx.paper_size` |
| "doctor minimum withdrawal amount" | requirements section 8 | `payouts.min_withdrawal_taka` |
| "session timeout" | requirements section 8 | `sessions.staff_idle_minutes` |
| "roles that may turn off two-step login" | requirements section 8 | `two_step.roles_may_disable` |
| "AI switches per capability + vendor" | requirements section 8 | the capability keys of section 2.12 + `ai.vendor_mode` + `ai.adapter.*` |
| `ai.live_transcript` | 07 section 4.3 (RT-48) | `doctor.live_transcript` |
| confidence bands 0.8 / 0.5 | 07 section 6.2 | `ai.confidence_bands` in basis points (8000 / 5000) |
| `access.emergency_minutes` default 60, review 3 days | 03 RL-01, RL-03 | defaults 30 minutes and 1 day (lead RT-04) |
| `recordings.mode_by_speciality` (retired 6 Dec, CR-10) | earlier spec text | `recordings.default_mode` + data table `recording_mode_rules` |
| `brand.colours` (renamed 6 Dec, CR-12) | earlier spec text | `brand.colour_tokens` |
| `tokens.taka_per_token` (retired 6 Dec, CR-09) | earlier spec text | `tokens.per_taka` (tokens per taka, not taka per token) |
| `tokens.earn_bp_default` (retired 6 Dec, CR-09) | earlier spec text | `tokens.default_earn_per_taka` + data table `token_earn_rules` |

## 7. Requirements section 8 coverage (every catalogue item has a home)
| Catalogue item | Home in this file |
|---|---|
| Product name, Bangla display name, logo, colour tokens (CR-12) | 2.1 `brand.name_en`, `brand.name_bn`, `brand.logo_file`, `brand.colour_tokens` |
| roles that may turn off two-step (CR-05) | 2.10 `two_step.roles_may_disable` |
| token value, earn rules, usage discount tiers (CR-09) | 2.15 `tokens.per_taka`, `tokens.default_earn_per_taka`, `loyalty.*` + 2.18 `token_earn_rules`, `loyalty_tiers` |
| dues on fee difference (CR-08) | 2.19 `pass.decision_minutes`, `dues.*` |
| recording mode per speciality and consult type (CR-10) | 2.7 `recordings.default_mode` + 2.18 `recording_mode_rules` |
| health video limits and approval (CR-11) | 2.20 `videos.*` + 2.18 `health_video_topics` |
| languages and default digits | 2.1 `lang.*` |
| coverage areas | 2.18 `areas.in_coverage` + 2.2 `coverage.outside_text` |
| specialities | 2.18 `specialities` |
| consult types and fees per speciality | 2.2 `consult.types` + 2.18 `fee_schedules` |
| platform fee % | 2.3 `payments.platform_fee_bp` |
| payment model (a/b) | 2.3 `payments.money_model` |
| refund rules | 2.4 `refunds.*` |
| no-show rules | 2.4 `noshow.*` |
| slot hold time after a doctor drop | 2.5 `booking.doctor_drop_hold_minutes` |
| reschedule/cancel windows | 2.5 `booking.reschedule_min_hours`, `booking.max_reschedules`; 2.4 `refunds.patient_cancel_full_hours` |
| reminder times | 2.6 `reminders.*` |
| follow-up window days | 2.5 `followup.report_window_days` |
| recording mode per speciality | 2.7 `recordings.default_mode` + 2.18 `recording_mode_rules` (CR-10) |
| retention per data type | 2.16 `retention.*` |
| patient replay days | 2.7 `recordings.patient_replay_days` |
| upload size/types | 2.8 `uploads.*` |
| OTP limits | 2.10 `otp.*`, `rate_limits.otp_send`, `rate_limits.otp_verify` |
| AI switches per capability + vendor | 2.12 |
| AI indicator switch | 2.12 `ai.indicator` |
| ratings switch | 2.14 `reviews.ratings_enabled` |
| danger-sign list (medical lead) | 3.5 |
| medicine rule data (medical lead) | 3.4 |
| helplines | 3.6 |
| nearest hospitals per upazila | 3.6 |
| perk tiers | 2.18 `perk_tiers` |
| coupons | 2.18 `coupons` |
| invite reward | 2.15 `invite.*` |
| packages and plans | 2.18 `packages`, `plans` |
| shift rates | 2.11 `shifts.rate.*` |
| payout schedule | 2.11 `payouts.schedule`, `payouts.run_weekday` |
| message templates | 2.18 `notification_templates` |
| session timeout | 2.10 `sessions.staff_idle_minutes` |
| low-data defaults | 2.17 `low_data.*` |
| roles that may turn off two-step login | 2.10 `two_step.roles_may_disable` |
| max members per family | 2.9 `family.max_members` |
| own-account age (16) | 2.9 `accounts.own_account_age` |
| upload compression target | 2.8 `uploads.target_kb` |
| prescription paper size (A4) | 2.13 `rx.paper_size` |
| doctor minimum withdrawal amount | 2.11 `payouts.min_withdrawal_taka` |
| customer types | 2.18 `customer_types` |
| token earn rate, value and expiry | 2.15 `tokens.*` + 2.18 `token_earn_rules` + `customer_types.token_earn_bp` |
| consent texts and versions | 2.18 `consent_documents` |
| Lead additions G5, G6, G7, G14, G17, G19 | 2.5, 2.3, 2.5 to 2.8, 2.14, 2.13, 3.4 |
| Red-team round 2 additions | `system.sample_mode`, `payments.discount_borne_by`, `payments.gateway_fee_on_refund`, `alerts.critical_ack_minutes`, `calls.sms_fallback_seconds`, `fraud.rewards_per_device_days`, `payouts.earnings_hold_days`, `rx.list_a_min_video_seconds`, `retention.ai_chat_danger.years`; round 3: `hw.assist_session_hours`; spec review 6 Dec: `loyalty.*`, `pass.decision_minutes`, `dues.*`, `videos.*`, `retention.video_events.days` |
