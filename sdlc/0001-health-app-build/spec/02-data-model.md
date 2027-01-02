# 02 Data model (database first)

- Change: `sdlc/0001-health-app-build/` · Tier T2 · Stage 2 Design · owner: A1 spec-core
- Database: PostgreSQL (one database, schema `public`); extensions `btree_gist` (no overlapping slots), `pg_trgm` (name search). Versions are fixed at build readiness.
- Facts checked in docs on 5 Dec 2026 are listed in `01-architecture.md` section 0 (F1 to F13) and cited here by number.
- Every FR (174 of 174) is mapped to tables in section 18.
- Spec review of 6 Dec (CR-03..CR-14) added: `patient_dues`, `token_earn_rules`, `loyalty_tiers`, `loyalty_status`, `recording_mode_rules`, module M16 Health videos (5 tables); changed: checkouts, checkout_lines, journal kinds, chart of accounts, posting rows 1 to 18, token_lots, booking_interventions, consults, prescription_items, user_two_factor rules, consent purpose `ai_listening`.

## 1. Conventions (apply to every table unless the table says otherwise)

| Topic | Rule |
|---|---|
| Primary key | `id uuid` NOT NULL PRIMARY KEY. Generated in the app by Laravel `HasUuids`, which produces UUIDv7 by default (F1); DB default `uuidv7()` (F5) as a safety net for seeds and raw SQL. The same id is the public id in URLs and the API. Exception (22 Dec 2026, privacy review of the website pages): where a guest sees the id and its time is nobody's business, the app makes a random UUIDv4: `doctors.id` and the files of the bucket `public-media`; such a row is never ordered by its id. Why one key and no bigint: UUIDv7 is time-ordered, so B-tree inserts stay at the right edge; one key means no mapping table and no guessable numbers. Cost accepted: 16 bytes per key instead of 8. |
| Partitioned tables | primary key `(id, <partition column>)` because the key must include the partition key (F7). Marked "PARTITIONED monthly". |
| Common columns | `created_at timestamptz NOT NULL DEFAULT now()`, `updated_at timestamptz NOT NULL DEFAULT now()`. Append-only tables (marked APPEND-ONLY) have no `updated_at`. These columns are not repeated in the tables below. |
| Time | `timestamptz`, stored UTC, shown Asia/Dhaka. Calendar dates (birth date, report date) are `date`. |
| Money | `*_taka bigint` whole taka, `CHECK (*_taka >= 0)` unless the column is a signed balance. Never float, never numeric for money. Percent and rates as basis points `*_bp integer` (750 = 7.5%). Rounding in one place, `MoneyHelper` (half up, FR-PAY-08). |
| Status and kinds | `text` with a `CHECK (col IN (...))` list (easier to change than PostgreSQL enum types; the migration edits the check). |
| Sensitive text | `*_enc text`, Laravel `encrypted` cast (F2); not searchable. Equality lookup through a blind index `*_hash bytea` = HMAC-SHA256 with a key separate from the app key. |
| Encryption per field (RT-20, this file is the authority; 03 aligns) | ENCRYPTED (free text a rule never reads): diagnosis text, chief complaint, findings, condition text, allergy reaction text, intake answers, consult notes, chat and call messages, outcome and reason notes, transcripts. PLAIN under database disk encryption + `access_logs` (values a rule, an index or a chart must read): `observations.value_num` and unit (critical-value check, trends), `person_allergies.substance_generic` (allergy check), `prescription_items` medicine names and generics (rule and interaction check, BMDC capitals), `person_conditions.code`, `persons.display_name` and `birth_date` (screens, age rules). |
| Erasure (RT-11) | A deletion request or retention expiry deletes or anonymises clinical and profile data. Rows that law or audit must keep (ledger, invoices, refunds, consent records, audit and access logs) are NOT deleted: they keep pointing at the same `persons.id` / `users.id`, and those two rows become a TOMBSTONE (identity columns set NULL or replaced, `erased_at` set). The tombstone id is the only link left. Audit rows never hold raw personal values (see `audit_logs.before`), so nothing personal stays behind in append-only tables. Every erasure writes `deletion_logs` with its method. |
| Foreign keys | default `ON DELETE RESTRICT` (health and money rows are never removed by a cascade by accident). `CASCADE` only inside one aggregate whose parent is removed by the retention job (for example lines of a draft). `SET NULL` only for optional references, for example a staff user who is pseudonymised. Every FK column has an index. |
| Soft delete | none by default. Records leave by the retention job (hard delete + `deletion_logs`). Tables where the user can hide or remove an item without destroying evidence carry `deleted_at`. |
| Sample data | tables that hold people, doctors, partners or medicines carry `is_sample boolean NOT NULL DEFAULT false` (FR-FND-11); BMDC numbers of sample doctors start with `SAMPLE-`. |
| Sensitive flag | S = health or other sensitive personal data (reads are logged, retention applies, never to marketing); P = personal, not health; M = money; - = none. |
| Retention | each table names its retention setting key (catalogue in `08-settings-rules.md`). "-" = kept while the parent lives. |
| FHIR | each clinical table names the FHIR R4 resource it maps to on export (FR-FND-08); data is stored relationally, the FHIR JSON is built at export time (A2: the Bangladesh Core IG is v0.5.0 and still changing, so it is not hard-coded). |
| Naming | tables snake_case plural; FK `<thing>_id`; booleans `is_` / `has_`; times `*_at`; dates `*_on`. |

Index notes name the real query they serve, written "Q: ...".

## 2. Module M01 Foundation and security

```mermaid
erDiagram
  users ||--o{ user_roles : has
  roles ||--o{ user_roles : grants
  roles ||--o{ role_permissions : has
  permissions ||--o{ role_permissions : in
  users ||--o| user_two_factor : uses
  users ||--o{ device_sessions : signs_in_on
  users ||--o{ audit_logs : acts
  audit_logs }o--|| audit_seals : sealed_by_day
  users ||--o{ access_logs : reads
  users ||--o{ emergency_accesses : opens
  users ||--o{ export_jobs : requests
  files ||--o{ export_jobs : output
  users ||--o{ idempotency_keys : sends
  device_sessions ||--o{ fraud_signals : flagged
```

### `users` · FHIR: none (login identity; the person is in `persons`, the doctor in `doctors`) · Sensitive: P · Retention: `retention.accounts.years_after_close`
Every login: patient, family adult, caregiver, doctor, partner user, staff.
| Column | Type | Null | Notes |
|---|---|---|---|
| account_kind | text | NOT NULL | CHECK IN ('patient','doctor','partner','staff') (lead RT-17, round 3). One login = one kind. A doctor or staff member who is also a patient has a SEPARATE patient account on the same phone number: uniqueness is per (phone_hash, account_kind), not per phone. The patient app signs in only to the 'patient' account of that phone, the doctor app only to the 'doctor' account (and refuses with `not_a_doctor_account` otherwise, FR-WEB-08), the admin web to 'staff' or 'partner' (it asks which when the phone has both). Roles must match the kind: a 'patient' account holds only patient-side roles (patient, family adult, caregiver), a 'doctor' account only DOC / DUT / SUP, a 'staff' account only staff roles incl. HW, a 'partner' account only PU (checked by the role-grant Action and a trigger on `user_roles`). The token carries the ability `app:patient`, `app:doctor` or `app:staff`. |
| phone_enc | text | NULL | E.164 phone, encrypted |
| phone_hash | bytea | NULL | blind index of the phone |
| email | citext | NULL | staff and doctors; patients optional |
| pin_hash | text | NULL | account PIN (app lock + new device, FR-ACC-12, FR-ACC-13); argon2id; used by the patient app AND the doctor app (same app lock, CR-03); for staff it is the staff PIN second step (lead G2) |
| locale | text | NOT NULL | CHECK IN ('bn','en'); default from app (DR-22) |
| digits | text | NOT NULL | CHECK IN ('latin','bangla'); default 'latin' (BR-12) |
| low_data_mode | boolean | NOT NULL | default false (FR-WEB-06) |
| large_text | boolean | NOT NULL | default false (FR-WEB-07) |
| two_factor_required | boolean | NOT NULL | default true (FR-FND-04) |
| status | text | NOT NULL | CHECK IN ('active','locked','closed','erased') ('erased' = tombstone, RT-11) |
| erased_at | timestamptz | NULL | set by the erasure Action; phone, email and PIN are NULL from then on |
| consent_check_due | boolean | NOT NULL | true when a consent version changed (FR-ACC-08) |
| last_login_at | timestamptz | NULL | |
| closed_at | timestamptz | NULL | |
| is_sample | boolean | NOT NULL | |
Constraints: UNIQUE (phone_hash, account_kind) WHERE phone_hash IS NOT NULL (RT-17: one phone may hold one account of each kind); UNIQUE (email, account_kind) WHERE email IS NOT NULL; CHECK (status = 'erased' OR phone_hash IS NOT NULL OR email IS NOT NULL); CHECK (status <> 'erased' OR (phone_hash IS NULL AND pin_hash IS NULL)).
No password column (RT-18): every login starts with a phone code; staff and doctors then give TOTP or the staff PIN, patients the account PIN or the device key (lead G1, G2). There is no "forgot password" path; a lost PIN is reset by phone code (G3).
Indexes: unique ones above (Q: OTP login by phone; staff login by email).

### `roles` · FHIR: none · Sensitive: - · Retention: -
| Column | Type | Null | Notes |
|---|---|---|---|
| key | text | NOT NULL | UNIQUE; the 15 roles of requirements section 2 (patient, family_adult, dependant, caregiver, doctor, duty_doctor, duty_supervisor, health_worker, partner_user, operations, finance, content_editor, medical_lead, admin, approver) plus custom roles (FR-FND-01, F106) |
| name_en, name_bn | text | NOT NULL | |
| is_system | boolean | NOT NULL | system roles cannot be deleted |
| has_login | boolean | NOT NULL | false only for `dependant` (see gap 1 in 01) |

### `permissions` · FHIR: none · Sensitive: - · Retention: -
| Column | Type | Null | Notes |
|---|---|---|---|
| key | text | NOT NULL | UNIQUE, e.g. `booking.create.for_person`, `recording.view.quality` |
| module | text | NOT NULL | M01..M15 |
| description | text | NOT NULL | |
| touches_health_data | boolean | NOT NULL | content editor and marketing roles may never hold these (F83); enforced by a check in the role editor + test |

### `role_permissions` · Sensitive: - · Retention: -
Columns: role_id uuid NOT NULL FK roles CASCADE, permission_id uuid NOT NULL FK permissions RESTRICT. PK (role_id, permission_id) (no `id`). Index (permission_id).

### `user_roles` · Sensitive: P · Retention: -
| Column | Type | Null | Notes |
|---|---|---|---|
| user_id | uuid | NOT NULL | FK users CASCADE |
| role_id | uuid | NOT NULL | FK roles RESTRICT |
| scope_type | text | NULL | CHECK IN ('partner','speciality','area') for scoped roles (partner user sees only their partner, FR-SVC-09) |
| scope_id | uuid | NULL | |
| granted_by | uuid | NULL | FK users SET NULL |
| revoked_at | timestamptz | NULL | |
Constraints: UNIQUE NULLS NOT DISTINCT (user_id, role_id, scope_type, scope_id) WHERE revoked_at IS NULL.
Indexes: (user_id) WHERE revoked_at IS NULL (Q: load a user's roles at login).

### `user_two_factor` · Sensitive: P · Retention: -
| Column | Type | Null | Notes |
|---|---|---|---|
| user_id | uuid | NOT NULL | FK users CASCADE; UNIQUE |
| method | text | NOT NULL | CHECK IN ('totp','pin'); 'pin' = the second step is `users.pin_hash`. No SMS code as a second step: it would repeat the first factor (RT-18) |
| secret_enc | text | NULL | TOTP secret |
| recovery_codes_enc | text | NULL | hashed codes, encrypted list |
| enabled | boolean | NOT NULL | default true (FR-FND-04) |
| disabled_at, disabled_reason | timestamptz, text | NULL | turning off needs the current second step; the change is also in `audit_logs` |
| last_used_at | timestamptz | NULL | |
Two-step off rule (FR-FND-04, CR-05): the disable Action refuses unless EVERY active `user_roles` code of the user is in `two_step.roles_may_disable` (default PAT, FAD, DOC, DUT; staff codes can never be saved there, 08 section 2.10). A trigger on `user_roles` INSERT sets `enabled` = true and `users.two_factor_required` = true when the new role is not on that list, and writes an `audit_logs` row; the next sign-in asks the user to set up the second step.

### `otp_codes` · Sensitive: P · Retention: deleted 24 h after expiry (ExpireOtpCodesJob)
| Column | Type | Null | Notes |
|---|---|---|---|
| phone_hash | bytea | NOT NULL | |
| purpose | text | NOT NULL | CHECK IN ('sign_up','sign_in','staff_sign_in','new_device','pin_reset','phone_change_old','phone_change_new','caregiver_invite','consent_proof','assist_session'). Canonical list (RT-50): 05 `/auth/otp/request` uses these values; `consent_proof` = patient OTP for a health-worker or caregiver-booked consult (RT-03, RT-40); `assist_session` = health worker lookup (RT-08) |
| code_hash | text | NOT NULL | never plain |
| attempts | smallint | NOT NULL | CHECK (attempts <= 10) |
| expires_at | timestamptz | NOT NULL | |
| consumed_at | timestamptz | NULL | |
| asked_by_user_id | uuid | NULL | FK users RESTRICT, indexed where set. The login that asked for a code sent to somebody else's number, so the code opens only for them (WP-24 decision 20). CHECK: set for `assist_session` and `consent_proof`, open for `sign_up` (a health worker began it), empty for every other purpose |
| asks_for | text | NULL | CHECK: only at a code that a health worker asked for; IN ('register','family') at a `sign_up`, `consult:<booking>:<bn or en>:<version>` at a `consent_proof` (the yes to a consult, WP-24 decision 25). What the text of the code said, so what the code is a yes to; when the number got or lost an account since, a new code is needed (WP-24 decision 27) |
Indexes: (phone_hash, purpose, created_at DESC) (Q: latest code to verify; count sends in the window for FR-FND-05, also counted in Redis).

### `device_sessions` · Sensitive: P · Retention: `retention.device_sessions.days_after_revoke`
One row per signed-in app install or browser (FR-ACC-13); several accounts on one phone share `device_fingerprint_hash` (FR-ACC-16).
| Column | Type | Null | Notes |
|---|---|---|---|
| user_id | uuid | NOT NULL | FK users CASCADE |
| app | text | NOT NULL | CHECK IN ('patient_app','doctor_app','web') |
| platform | text | NOT NULL | CHECK IN ('android','ios','web') |
| device_fingerprint_hash | bytea | NULL | install id hash; used by fraud scan |
| device_name | text | NULL | "Samsung A15" |
| push_token_enc | text | NULL | FCM token |
| voip_token_enc | text | NULL | APNs VoIP token (iPhone ringing, FR-CALL-05) |
| trusted_at | timestamptz | NULL | after code + PIN on a new device |
| last_seen_at | timestamptz | NOT NULL | |
| ip_last | inet | NULL | |
| revoked_at, revoked_by | timestamptz, uuid | NULL | revoked_by FK users SET NULL |
Indexes: (user_id) WHERE revoked_at IS NULL (Q: "devices logged in" list); (device_fingerprint_hash) (Q: accounts per device, fraud scan).
Framework tokens: the API token table of the auth package (Laravel's personal access tokens or the method A2 picks in `03-permissions-security.md`) gets a `device_session_id` column so revoking a device revokes its tokens.

### `audit_logs` · FHIR: AuditEvent · Sensitive: S · Retention: `retention.audit_logs.years` · APPEND-ONLY · PARTITIONED monthly on `occurred_at`
| Column | Type | Null | Notes |
|---|---|---|---|
| occurred_at | timestamptz | NOT NULL | partition key; PK (id, occurred_at) |
| actor_user_id | uuid | NULL | NULL = system job; no FK (rows outlive users) |
| actor_role | text | NULL | role used for the action |
| acting_for_person_id | uuid | NULL | caregiver / family adult / health worker "acting for" (FR-ACC-04) |
| device_session_id | uuid | NULL | |
| action | text | NOT NULL | `booking.created`, `prescription.signed`, `setting.changed`, `role.granted`, `consent.withdrawn` |
| subject_type | text | NOT NULL | table name |
| subject_id | uuid | NOT NULL | |
| before | jsonb | NULL | changed field names; for P and S fields only an HMAC of the old value, never the raw personal or health value (RT-11); non-personal fields (status, amounts, setting values, ids) in clear |
| after | jsonb | NULL | same rule |
| reason | text | NULL | required for amend, cancel, emergency access, recording view |
| request_id | uuid | NULL | ties rows of one request |
| ip | inet | NULL | |
| row_hash | bytea | NOT NULL | SHA-256 of the row content, input to the daily seal. ONE tamper design (RT-19): row hash + daily `audit_seals`; no per-row `prev_hash` chain. Reads are logged in `access_logs`, never here |
Append-only enforcement (NFR-09): the app DB role has INSERT and SELECT only (no UPDATE, DELETE, TRUNCATE); a `BEFORE UPDATE OR DELETE` trigger raises an error for every role; old months leave only by partition detach + drop run by the maintenance role, written to `deletion_logs`.
Indexes: (subject_type, subject_id, occurred_at DESC) (Q: history panel of one record); (actor_user_id, occurred_at DESC) (Q: what did this staff member do); BRIN (occurred_at) per partition (Q: date range export).

### `audit_seals` · Sensitive: - · Retention: same as audit_logs · APPEND-ONLY
Columns: day date NOT NULL UNIQUE, row_count bigint NOT NULL, seal_hash bytea NOT NULL (hash over that day's `row_hash` values in id order), previous_seal_hash bytea NULL. Lets a check prove no audit row was changed or removed.

### `access_logs` · FHIR: AuditEvent (read) · Sensitive: S · Retention: `retention.access_logs.years` · APPEND-ONLY · PARTITIONED monthly on `occurred_at`
Reads of sensitive records (vault item opened, history viewed, recording played is in `recording_access_logs`).
Columns: occurred_at timestamptz NOT NULL (PK with id), user_id uuid NOT NULL, role text NOT NULL, person_id uuid NOT NULL (whose data), subject_type text NOT NULL, subject_id uuid NOT NULL, basis text NOT NULL CHECK IN ('own','acting_for','consult','share','emergency','partner_order','staff_permission'), emergency_access_id uuid NULL, ip inet NULL.
Indexes: (person_id, occurred_at DESC) (Q: "who saw my data" for the patient and for audits).

### `emergency_accesses` · Sensitive: S · Retention: `retention.audit_logs.years` · APPEND-ONLY except review columns
FR-FND-14, A16.
| Column | Type | Null | Notes |
|---|---|---|---|
| user_id | uuid | NOT NULL | FK users RESTRICT |
| actor_role | text | NOT NULL | CHECK IN ('duty_doctor','duty_supervisor') (lead RT-04: nobody else) |
| person_id | uuid | NOT NULL | FK persons RESTRICT |
| context_type | text | NOT NULL | CHECK IN ('consult','queue_entry','critical_alert','doctor_chat'): the open case the actor is serving NOW; the Action checks it belongs to the actor's active shift or consult (RT-04) |
| context_id | uuid | NOT NULL | |
| reason | text | NOT NULL | CHECK (char_length(reason) >= 20) |
| opened_at | timestamptz | NOT NULL | |
| expires_at | timestamptz | NOT NULL | opened_at + setting `access.emergency_minutes` (default 30, RT-04) |
| admin_alerted_at | timestamptz | NOT NULL | instant alert to admin, same transaction queues the push |
| patient_notified_at | timestamptz | NULL | the patient sees the entry in the access history afterwards |
| reviewed_by | uuid | NULL | FK users SET NULL |
| reviewed_at | timestamptz | NULL | |
| review_outcome | text | NULL | CHECK IN ('justified','not_justified','needs_followup') |
Indexes: (person_id, opened_at DESC); (reviewed_at) WHERE reviewed_at IS NULL (Q: review queue).

### `deletion_logs` · Sensitive: - · Retention: `retention.deletion_logs.years` · APPEND-ONLY
FR-FND-09, RT-11, RT-34. Columns: data_type text NOT NULL, record_id uuid NOT NULL, person_id uuid NULL (the tombstone id after erasure), method text NOT NULL CHECK IN ('deleted','anonymised','tombstoned'), trigger text NOT NULL CHECK IN ('retention','data_rights','admin'), rule_key text NOT NULL (setting key or request id), rule_value text NOT NULL, files_deleted integer NOT NULL, job_run_id uuid NOT NULL, deleted_at timestamptz NOT NULL, shipped_at timestamptz NULL. No content of the deleted record is kept.
Off-site copy (RT-34): every row is also written, in the same job step, as one object to the `deletion-log` bucket with object lock (write once, 01 section 9.1). A restore from an older backup replays the deletion log from that bucket before the system is used again (restore runbook), so erased data cannot come back.
Indexes: (data_type, deleted_at DESC); (person_id).

### `backup_runs` · Sensitive: - · Retention: `retention.backup_runs.days`
FR-FND-06. Columns: kind text NOT NULL CHECK IN ('db_dump','bucket_sync','restore_drill'), started_at timestamptz NOT NULL, finished_at timestamptz NULL, status text NOT NULL CHECK IN ('running','ok','failed'), target text NOT NULL, size_bytes bigint NULL, checksum text NULL, restored_into text NULL, row_counts jsonb NULL (restore drill: table -> count vs source), error text NULL.
Indexes: (kind, started_at DESC).

### `service_checks` · Sensitive: - · Retention: 30 days
FR-FND-07. Columns: service text NOT NULL CHECK IN ('web','api','reverb','livekit','egress','ai','postgres','redis','storage','queue'), checked_at timestamptz NOT NULL, ok boolean NOT NULL, latency_ms integer NULL, detail text NULL, alert_sent_at timestamptz NULL.
Indexes: (service, checked_at DESC).

### `fraud_signals` · Sensitive: P · Retention: `retention.fraud_signals.years`
FR-FND-12. Columns: signal text NOT NULL CHECK IN ('many_accounts_one_device','repeated_refunds','coupon_abuse','otp_flood','other'), subject_type text NOT NULL, subject_id uuid NOT NULL, device_fingerprint_hash bytea NULL, score smallint NOT NULL CHECK (score BETWEEN 0 AND 100), details jsonb NOT NULL, status text NOT NULL CHECK IN ('open','dismissed','confirmed'), reviewed_by uuid NULL FK users SET NULL, reviewed_at timestamptz NULL, amount integer NOT NULL DEFAULT 1, times integer NOT NULL DEFAULT 1, last_at timestamptz NOT NULL DEFAULT now(), decided_note text NULL, quiet_until timestamptz NULL.
Rule: accounts that are active members of the same `family_groups` row count as one household when accounts per device are counted (FR-FND-12, FR-ACC-16).
Rule (WP-25): one open row for a subject, found again it counts `times` up; `amount` is what was counted (households, refunds, logins, codes). A decided row has `reviewed_at`, `decided_note` (10 to 500 characters) and `quiet_until`, an open one none of them; until then the subject stays quiet unless `amount` grew by half. Its years count from `last_at` or `reviewed_at`, whichever is later; an open row stays until somebody has decided it (main, 1 Jan 2027).
Indexes: (status, created_at DESC) (Q: fraud queue); UNIQUE (signal, subject_type, subject_id) WHERE status='open'; (signal, subject_type, subject_id, created_at DESC, id DESC) (Q: is this subject still quiet); (greatest(last_at, reviewed_at)) (Q: signs of misuse that are over).

### `idempotency_keys` · Sensitive: - · Retention: 48 h
Columns: user_id uuid NOT NULL FK users CASCADE, key text NOT NULL, route text NOT NULL, request_hash bytea NOT NULL, response_status smallint NULL, response_body jsonb NULL, locked_until timestamptz NULL, expires_at timestamptz NOT NULL. UNIQUE (user_id, key).

### `files` · FHIR: Attachment (inside DocumentReference / Media) · Sensitive: S when `bucket` is vault, recordings, clinical-docs, exports · Retention: follows the owning record
One row per stored object; DB keeps bucket + key, never a URL (FR-FND-10).
| Column | Type | Null | Notes |
|---|---|---|---|
| bucket | text | NOT NULL | CHECK IN ('vault','clinical-docs','recordings','replay-cache','staging','exports','public-media','backups') |
| object_key | text | NOT NULL | path patterns in 01 section 9 |
| mime | text | NOT NULL | checked against allowed types setting |
| size_bytes | bigint | NOT NULL | CHECK (size_bytes >= 0) |
| width_px | integer | NULL | whole pixels of a website picture as stored (originals under `cms/images/` only), so that a page keeps its place while it loads; CHECK both NULL or both > 0, with height_px |
| height_px | integer | NULL | see width_px |
| sha256 | bytea | NOT NULL | |
| encryption | text | NOT NULL | CHECK IN ('envelope','bucket','none'); 'none' only for public-media |
| wrapped_data_key | text | NULL | envelope key, encrypted with the app key |
| original_name_enc | text | NULL | |
| owner_person_id | uuid | NULL | FK persons RESTRICT |
| ended_person_id | uuid | NULL | FK persons RESTRICT; the health record this file belonged to has ended and its content still has to go; the job finds it here until it could (plan-WP-25 decision 7) |
| uploaded_by | uuid | NULL | FK users SET NULL |
| scan_state | text | NOT NULL | CHECK IN ('not_needed','waiting','clean','refused','unchecked'); DEFAULT 'waiting'. Only not_needed and clean are handed out (CR-22, plan-WP-25 decision 25). not_needed = we made it or drew it again; unchecked = it goes past a limit of the scanner, so nobody read it to the end; these two and refused are final, and nothing becomes not_needed (trigger `files_scan_moves`) |
| scan_next_at | timestamptz | NULL | when it is looked at next; NOT NULL exactly while waiting |
| scan_tries | smallint | NOT NULL | how often it could not be read; CHECK (>= 0) |
| scanned_at | timestamptz | NULL | NOT NULL when clean, refused or unchecked |
| scan_signatures | text | NULL | version of the scanner and number of its signatures; NOT NULL when clean, refused or unchecked |
| scan_signatures_at | timestamptz | NULL | when those signatures were made; NOT NULL when clean, refused or unchecked. Older than `uploads.scan_again_days`: scanned again before it is handed out |
| scan_found | text | NULL | the name of what was found, or of the limit; NOT NULL exactly when refused or unchecked. For the office, never shown to the person |
| deleted_at | timestamptz | NULL | object removed from storage |
Constraints: UNIQUE (bucket, object_key).
Indexes: (owner_person_id); (sha256) (Q: duplicate upload check); (scan_next_at, id) WHERE waiting and not deleted (Q: what waits for the scanner); (scanned_at, id) WHERE refused or unchecked and not deleted (Q: whose content goes tonight).

### `export_jobs` · Sensitive: S · Retention: `retention.exports.days`
FR-ACC-11, FR-ADM-08, FR-FND-08. Columns: kind text NOT NULL CHECK IN ('my_data','admin_report','fhir_bundle'), requested_by uuid NOT NULL FK users RESTRICT, person_id uuid NULL FK persons RESTRICT, params jsonb NOT NULL, status text NOT NULL CHECK IN ('queued','running','ready','failed','expired'), file_id uuid NULL FK files RESTRICT, row_count integer NULL, fhir_validation jsonb NULL, expires_at timestamptz NULL.
Indexes: (requested_by, created_at DESC).

### `sample_data_runs` · Sensitive: - · Retention: -
FR-FND-11, FR-FND-15, RT-07. Written ONLY by the artisan commands `sample:seed` and `sample:reset`, which refuse to run unless `APP_ENV` is `local` or `testing` AND setting `system.sample_mode` is true. No HTTP endpoint writes this table; the admin web reads it for a read-only "Sample data" status page (last run, counts, the command to run). Columns: action text NOT NULL CHECK IN ('seed','reset'), seed_version text NOT NULL, started_at timestamptz NOT NULL, finished_at timestamptz NULL, status text NOT NULL, counts jsonb NULL (table -> rows), logins_file text NULL (path of the seed file listing test logins; never shown in chat).

## 3. Module M02 Accounts, family and consent

```mermaid
erDiagram
  users ||--o| persons : "is (adult with login)"
  persons ||--o| person_identities : has
  persons ||--o{ person_allergies : has
  persons ||--o{ person_conditions : has
  family_groups ||--o{ family_members : has
  persons ||--o{ family_members : "member of"
  persons ||--o{ caregiver_links : "cared for"
  users ||--o{ caregiver_links : "caregiver"
  persons ||--o{ access_grants : grants
  persons ||--o{ privacy_rules : sets
  consent_documents ||--o{ consent_records : "agreed as"
  persons ||--o{ consent_records : gives
  users ||--o{ phone_change_requests : asks
  persons ||--o{ data_rights_requests : asks
```

### `persons` · FHIR: Patient · Sensitive: S · Retention: `retention.health_records.years_after_last_activity`
Every patient profile: adults with a login and dependants without one (DR-01).
| Column | Type | Null | Notes |
|---|---|---|---|
| user_id | uuid | NULL | FK users RESTRICT; UNIQUE WHERE NOT NULL; NULL = dependant |
| display_name | text | NOT NULL | not encrypted: needed on screens, call header, prescription; table is access-controlled |
| birth_date | date | NULL | age rules (FR-ACC-05); CHECK (erased_at IS NOT NULL OR birth_date IS NOT NULL) |
| sex | text | NOT NULL | CHECK IN ('female','male','other','unknown') |
| upazila_id | uuid | NULL | FK areas RESTRICT; district derived from the area tree |
| preferred_language | text | NOT NULL | CHECK IN ('bn','en') |
| blood_group | text | NULL | CHECK IN ('A+','A-','B+','B-','AB+','AB-','O+','O-') |
| completeness_pct | smallint | NOT NULL | CHECK BETWEEN 0 AND 100; recomputed on save (FR-ACC-17) |
| own_account_offer_at | timestamptz | NULL | when the 16th birthday offer was made (FR-ACC-05) |
| own_account_moved_at | timestamptz | NULL | |
| created_by | uuid | NOT NULL | FK users RESTRICT |
| is_sample | boolean | NOT NULL | |
| deleted_at | timestamptz | NULL | profile removed by the holder (records kept per retention) |
| of_age_on | date | NULL | the 18th birthday of somebody who was a child when they were erased; CHECK (of_age_on IS NULL OR erased_at IS NOT NULL). The years of a health record begin there (plan-WP-25 decision 7) |
| erased_at | timestamptz | NULL | tombstone (RT-11): display_name set to 'Erased person', birth_date, upazila and blood group set NULL, `person_identities` row deleted; kept finance, consent and audit rows still point here |
Move at 16 into an EXISTING login (RT-43): if the young person's phone already has a login with its own profile, the move is a MERGE after a phone code to that number: the dependant profile (the one with the clinical history) becomes the login's profile, the other profile's records are re-pointed to it, and the other profile becomes a tombstone; one `audit_logs` row per re-pointed table. A patient registered on a family member's phone (health worker, FL-37) is created as a profile without login in that phone owner's family, never as a second login on the same number.
Indexes: (upazila_id) (Q: coverage and area reports); (birth_date) WHERE user_id IS NULL (Q: daily own-account age job).

### `person_identities` · FHIR: Patient.identifier · Sensitive: S (restricted class, R4) · Retention: same as persons
Kept apart so it can be mirrored in-country alone (01 section 10). Columns: person_id uuid NOT NULL FK persons CASCADE UNIQUE, nid_number_enc text NULL, nid_hash bytea NULL, address_enc text NULL, verified_at timestamptz NULL, verified_by uuid NULL FK users SET NULL. UNIQUE (nid_hash) WHERE nid_hash IS NOT NULL.

### `person_allergies` · FHIR: AllergyIntolerance · Sensitive: S · Retention: health records
Columns: person_id uuid NOT NULL FK persons CASCADE, substance text NOT NULL, substance_generic text NULL (for the allergy check against medicine generics, FR-RX-05), reaction_enc text NULL, severity text NULL CHECK IN ('mild','moderate','severe','unknown'), recorded_by uuid NOT NULL FK users RESTRICT, source text NOT NULL CHECK IN ('patient','doctor','import'). Index (person_id).

### `person_conditions` · FHIR: Condition · Sensitive: S · Retention: health records
Columns: person_id uuid NOT NULL FK persons CASCADE, code text NULL (ICD-11 when known), text_enc text NOT NULL, onset_on date NULL, status text NOT NULL CHECK IN ('active','resolved','unknown'), recorded_by uuid NOT NULL FK users RESTRICT, consult_id uuid NULL FK consults SET NULL. Index (person_id, status).

### `family_groups` · FHIR: Group · Sensitive: P · Retention: -
Columns: name text NOT NULL, holder_user_id uuid NOT NULL FK users RESTRICT, max_members_snapshot smallint NOT NULL (setting at creation; changes apply to new groups only).

### `family_members` · FHIR: RelatedPerson + Group.member · Sensitive: P · Retention: -
FR-ACC-03, FR-ACC-16.
| Column | Type | Null | Notes |
|---|---|---|---|
| family_group_id | uuid | NOT NULL | FK family_groups CASCADE |
| person_id | uuid | NOT NULL | FK persons RESTRICT |
| member_role | text | NOT NULL | CHECK IN ('holder','adult','dependant') |
| relationship | text | NULL | CHECK IN ('son','daughter','father','mother','grandparent','grandchild','spouse','sibling','other'), the words of the enum `Relationship`; NULL for the holder (for the call checklist "adult present") |
| can_manage_dependants | boolean | NOT NULL | adults true by default |
| joined_at | timestamptz | NOT NULL | |
| left_at | timestamptz | NULL | |
Constraints: UNIQUE (family_group_id, person_id) WHERE left_at IS NULL; UNIQUE (person_id) WHERE left_at IS NULL AND member_role = 'dependant' (a dependant belongs to exactly one group; an adult may be active in several groups, for example own children and own parents, FR-ACC-16, RT-30); CHECK (member_role <> 'dependant' OR can_manage_dependants = false). Member count against `family.max_members` checked in the Action with a row lock on the group.
Last-adult rule (lead decision G12): the last active adult or holder cannot leave while active dependants remain. Enforced twice: the LeaveFamily Action checks under a row lock on the group, and a `BEFORE UPDATE OF left_at` constraint trigger refuses setting `left_at` on an adult/holder row when, after the change, the group would have 0 active adults and at least 1 active dependant. The way out is to add another adult first, or move each dependant out (to another family or to their own account at the own-account age).
Indexes: (family_group_id) WHERE left_at IS NULL (Q: family list).

### `caregiver_links` · FHIR: RelatedPerson · Sensitive: P · Retention: -
FR-ACC-03, FR-ACC-04, P1. Columns: person_id uuid NOT NULL FK persons RESTRICT, caregiver_user_id uuid NOT NULL FK users RESTRICT, status text NOT NULL CHECK IN ('invited','active','revoked','expired'), invite_code_hash text NULL, invited_by uuid NOT NULL FK users RESTRICT, accepted_at, revoked_at timestamptz NULL. UNIQUE (person_id, caregiver_user_id) WHERE status IN ('invited','active'). Index (caregiver_user_id) WHERE status='active' (Q: "people I care for" list). What the caregiver may see = rows in `access_grants` with grantee = the caregiver.

### `access_grants` · FHIR: Consent (provision) · Sensitive: S · Retention: health records
One table for every "who may see what": family sharing, caregiver scope, time-limited share with a doctor (FR-ACC-10, FR-VLT-04, FR-DPT-02).
| Column | Type | Null | Notes |
|---|---|---|---|
| person_id | uuid | NOT NULL | whose data; FK persons RESTRICT |
| grantee_type | text | NOT NULL | CHECK IN ('user','doctor') |
| grantee_id | uuid | NOT NULL | users.id or doctors.id |
| scope | text | NOT NULL | CHECK IN ('profile','bookings','consults','prescriptions','vault_all','vault_item','payments','act_for','consult_on_behalf'); `consult_on_behalf` = the adult patient lets this caregiver give the per-consult consent for them (lead RT-03) |
| item_type, item_id | text, uuid | NULL | set when scope = 'vault_item' |
| valid_from | timestamptz | NOT NULL | |
| valid_until | timestamptz | NULL | required for doctor shares (CHECK (grantee_type <> 'doctor' OR valid_until IS NOT NULL)); the patient picks from the presets in setting `vault.share_window_presets` |
| granted_by | uuid | NOT NULL | FK users RESTRICT |
| revoked_at | timestamptz | NULL | |
Indexes: (grantee_type, grantee_id, person_id) WHERE revoked_at IS NULL (Q: Policy check "may this doctor see this item"); (person_id) (Q: "who can see my data" screen).

### `privacy_rules` · Sensitive: S · Retention: health records
Hidden items inside a family (FR-ACC-10). Columns: person_id uuid NOT NULL FK persons CASCADE, item_type text NOT NULL, item_id uuid NOT NULL, hidden_from_user_id uuid NULL (NULL = hidden from every other family adult) FK users CASCADE. UNIQUE NULLS NOT DISTINCT (person_id, item_type, item_id, hidden_from_user_id). Index (item_type, item_id).

### `consent_documents` · FHIR: Contract / Consent.policy · Sensitive: - · Retention: never deleted (evidence)
Consent texts as data, so the two-tick screen can be split later without code (FR-ACC-06).
| Column | Type | Null | Notes |
|---|---|---|---|
| key | text | NOT NULL | 'terms','privacy','recording_ai','improvement','offers','consult','pharmacy_share','referral_share','bionic_link','caregiver_link','doctor_onboarding' (doctor consents to call recording and silent AI listening, lead RT-13),'invitee_call' (a registered family invitee's own terms cover recording and AI listening, RT-13) |
| audience | text | NOT NULL | CHECK IN ('patient','doctor','invitee','partner') |
| purposes | text[] | NOT NULL | purposes the text covers, from {terms, privacy, recording, ai_listening, improvement, offers, consult, sharing}; tick 1 bundles terms + privacy + recording + ai_listening. Kept apart in data so a single purpose can be withdrawn later if Joy decides (RT-42); today withdrawing tick 1 opens the account close request (lead G4) |
| version | integer | NOT NULL | |
| locale | text | NOT NULL | CHECK IN ('bn','en') |
| title, body | text | NOT NULL | |
| signup_tick | smallint | NULL | CHECK IN (1,2); tick 1 = required bundle, tick 2 = optional bundle; NULL = not on the sign-up screen |
| is_required | boolean | NOT NULL | |
| status | text | NOT NULL | CHECK IN ('draft','published','retired') |
| published_at, published_by | timestamptz, uuid | NULL | |
Constraints: UNIQUE (key, version, locale); a trigger blocks UPDATE of title/body/version once status = 'published'; at most 2 distinct `signup_tick` values among published rows (checked in the publish Action; the screen shows at most two ticks, DR-02).

### `consent_records` · FHIR: Consent · Sensitive: S · Retention: `retention.consent_records.years_after_close` · APPEND-ONLY
FR-ACC-06, 07, 08, 13 (pharmacy), 15.
| Column | Type | Null | Notes |
|---|---|---|---|
| person_id | uuid | NOT NULL | FK persons RESTRICT |
| given_by_user_id | uuid | NOT NULL | the person, the guardian, the caregiver with `consult_on_behalf`, or the doctor who recorded a spoken consent |
| method | text | NOT NULL | CHECK IN ('in_app_tick','caregiver_on_behalf','doctor_verbal','patient_otp') (lead RT-03, RT-40) |
| proof_ref | text | NULL | for 'patient_otp': hash of the verified `consent_proof` code and its verify time; for 'doctor_verbal': call session id |
| recording_offset_ms | bigint | NULL | for 'doctor_verbal': where in the call recording the patient said yes |
| purpose | text | NULL | set when one purpose is withdrawn or given again alone (RT-42); `ai_listening` = AI listening for this person (FR-ACC-18, CR-07): after a 'withdrawn' row the next consult of that person starts no AI agent, no transcript and no AI draft; a later 'given' row turns it back on |
| consent_document_id | uuid | NOT NULL | FK consent_documents RESTRICT (pins key + version + locale) |
| action | text | NOT NULL | CHECK IN ('given','withdrawn') |
| context | text | NOT NULL | CHECK IN ('signup','reconsent','consult','pharmacy_send','referral','bionic_link','caregiver_link','settings','doctor_onboarding','call_invite') |
| consult_id | uuid | NULL | FK consults RESTRICT (consult consent, FR-ACC-07) |
| target_type, target_id | text, uuid | NULL | e.g. the pharmacy partner for a pharmacy send |
| device_session_id | uuid | NULL | |
| recorded_at | timestamptz | NOT NULL | |
Rules: CHECK (method <> 'doctor_verbal' OR (context = 'consult' AND recording_offset_ms IS NOT NULL)); CHECK (method <> 'patient_otp' OR proof_ref IS NOT NULL). The Action allows 'caregiver_on_behalf' only when the caregiver holds an active `consult_on_behalf` grant, and requires 'patient_otp' or 'doctor_verbal' for a health-worker assisted consult (a worker never ticks for the patient, RT-40). The consult row exists from booking time (status `pending_payment`), so the consult consent ticked on the payment summary has a consult id (RT-31). The join token needs any one valid consult consent row.
Append-only as `audit_logs` (no UPDATE/DELETE grant + trigger).
Indexes: (person_id, consent_document_id, recorded_at DESC) (Q: current state of each consent = latest row); (consult_id) (Q: call start check "consult consent exists").
Current state view `consent_current` = DISTINCT ON (person_id, key) latest row, joined to the document.

### `phone_change_requests` · Sensitive: P · Retention: `retention.accounts.years_after_close`
FR-ACC-14. Columns: user_id uuid NOT NULL FK users RESTRICT, old_phone_hash bytea NOT NULL, new_phone_hash bytea NOT NULL, method text NOT NULL CHECK IN ('old_and_new_codes','support_check'), status text NOT NULL CHECK IN ('pending','verified','rejected','completed'), checked_by uuid NULL FK users SET NULL, check_note text NULL, completed_at timestamptz NULL. Index (status) WHERE status='pending' (Q: support queue).

### `data_rights_requests` · FHIR: Task · Sensitive: S · Retention: `retention.data_rights.years`
FR-ACC-11. Columns: person_id uuid NOT NULL FK persons RESTRICT, requested_by uuid NOT NULL FK users RESTRICT, type text NOT NULL CHECK IN ('export','correction','deletion'), details_enc text NULL, status text NOT NULL CHECK IN ('received','in_progress','waiting_patient','done','refused'), assigned_to uuid NULL FK users SET NULL, due_at timestamptz NOT NULL (setting `data_rights.response_days`), outcome_enc text NULL (what was deleted, pseudonymised or kept and why; see gap 2 in 01), export_job_id uuid NULL FK export_jobs SET NULL, closed_at timestamptz NULL. Index (status, due_at) (Q: ops queue sorted by due date).

## 4. Module M03 Doctors and schedules

```mermaid
erDiagram
  users ||--o| doctors : "is"
  doctors ||--o{ doctor_qualifications : has
  doctors ||--o{ doctor_credentials : holds
  doctors ||--o{ doctor_approval_reviews : reviewed_in
  departments ||--o{ specialities : groups
  doctors ||--o{ doctor_specialities : practises
  specialities ||--o{ doctor_specialities : in
  doctors ||--o{ schedule_templates : sets
  doctors ||--o{ schedule_exceptions : takes
  doctors ||--o{ slots : offers
  duty_shifts ||--o{ duty_shift_members : staffed_by
  doctors ||--o{ duty_shift_members : works
```

### `doctors` · FHIR: Practitioner · Sensitive: P · Retention: `retention.doctors.years_after_leave`
| Column | Type | Null | Notes |
|---|---|---|---|
| user_id | uuid | NOT NULL | FK users RESTRICT; UNIQUE |
| full_name | text | NOT NULL | shown on profile, call header, prescription (FR-DOC-07, BMDC 7.2) |
| title | text | NULL | 'Dr.' / 'Prof. Dr.' |
| bmdc_number | text | NOT NULL | UNIQUE; sample doctors CHECK (NOT is_sample OR bmdc_number LIKE 'SAMPLE-%') |
| sex | text | NOT NULL | CHECK IN ('female','male','other') (filter, FR-BKG-01) |
| languages | text[] | NOT NULL | e.g. {bn,en} |
| bio_en, bio_bn | text | NULL | |
| contact_phone | text | NULL | printed on the prescription (FR-RX-07) |
| photo_file_id | uuid | NULL | FK files SET NULL |
| status | text | NOT NULL | CHECK IN ('applied','under_review','approved','rejected','suspended','left') |
| is_bookable | boolean | NOT NULL | maintained by Actions: approved AND credentials in date AND not suspended (BR-03); indexed for search |
| approved_at, approved_by | timestamptz, uuid | NULL | |
| payout_account_enc | text | NULL | bank or MFS account for payouts |
| payout_account_changed_at | timestamptz | NULL | approvals wait `payouts.bank_change_cooloff_hours` after a change |
| is_sample | boolean | NOT NULL | |
Indexes: GIN (full_name gin_trgm_ops) (Q: search by name, F9); (is_bookable) WHERE is_bookable (Q: directory list).

### `doctor_qualifications` · FHIR: Practitioner.qualification · Sensitive: P · Retention: doctors
Columns: doctor_id uuid NOT NULL FK doctors CASCADE, degree text NOT NULL, institute text NULL, year smallint NULL CHECK (year BETWEEN 1950 AND 2100), sort smallint NOT NULL.

### `doctor_credentials` · FHIR: Practitioner.qualification (identifier + period) · Sensitive: P · Retention: doctors
FR-DOC-01, 03, 08.
| Column | Type | Null | Notes |
|---|---|---|---|
| doctor_id | uuid | NOT NULL | FK doctors RESTRICT |
| type | text | NOT NULL | CHECK IN ('bmdc_registration','degree_certificate','nid','specialist_certificate','other') |
| number | text | NULL | |
| issued_on, expires_on | date | NULL | |
| file_id | uuid | NOT NULL | FK files RESTRICT |
| status | text | NOT NULL | CHECK IN ('pending','verified','rejected','expired','superseded') |
| verified_by, verified_at | uuid, timestamptz | NULL | manual BMDC look-up (R4) |
| check_note | text | NULL | |
| replaces_id | uuid | NULL | FK doctor_credentials (renewal, FR-DOC-08) |
Indexes: (expires_on) WHERE status='verified' (Q: daily expiry job); (doctor_id, type).

### `doctor_approval_reviews` · Sensitive: P · Retention: doctors · APPEND-ONLY
FR-DOC-02. Columns: doctor_id uuid NOT NULL FK doctors RESTRICT, reviewer_id uuid NOT NULL FK users RESTRICT, checklist jsonb NOT NULL (item key -> {checked, note}; items from setting `doctors.approval_checklist`), decision text NOT NULL CHECK IN ('approve','reject','request_changes'), reason text NULL CHECK (decision='approve' OR reason IS NOT NULL), decided_at timestamptz NOT NULL. Index (doctor_id, decided_at DESC).

### `departments` · FHIR: Organization (department) · Sensitive: - · Retention: -
Columns: name_en, name_bn text NOT NULL, sort smallint NOT NULL, is_active boolean NOT NULL. UNIQUE (name_en).

### `specialities` · FHIR: PractitionerRole.specialty (code) · Sensitive: - · Retention: -
FR-DOC-06. Columns: department_id uuid NOT NULL FK departments RESTRICT, slug text NOT NULL UNIQUE, name_en, name_bn text NOT NULL, is_gp boolean NOT NULL (instant queue), sort smallint NOT NULL, is_active boolean NOT NULL.

### `doctor_specialities` · FHIR: PractitionerRole · Sensitive: - · Retention: doctors
Columns: doctor_id uuid NOT NULL FK doctors CASCADE, speciality_id uuid NOT NULL FK specialities RESTRICT, is_primary boolean NOT NULL. PK (doctor_id, speciality_id). UNIQUE (doctor_id) WHERE is_primary. Index (speciality_id, doctor_id) (Q: directory filter by speciality).

### `schedule_templates` · FHIR: Schedule · Sensitive: - · Retention: doctors
FR-DOC-04. Columns: doctor_id uuid NOT NULL FK doctors CASCADE, weekday smallint NOT NULL CHECK (weekday BETWEEN 1 AND 7) (ISO: 1 = Monday, 7 = Sunday), start_time time NOT NULL, end_time time NOT NULL CHECK (end_time > start_time), slot_minutes smallint NOT NULL CHECK (slot_minutes BETWEEN 5 AND 120), modes text[] NOT NULL (subset of {video,audio}), speciality_id uuid NULL FK specialities, valid_from date NOT NULL, valid_to date NULL CHECK (valid_to IS NULL OR valid_to >= valid_from). Times are Asia/Dhaka wall-clock; slot generation converts to UTC. Index (doctor_id, weekday).

### `schedule_exceptions` · Sensitive: - · Retention: 1 year after `ends_at`
FR-DOC-04 breaks and leave, FR-BKG-04. Columns: doctor_id uuid NOT NULL FK doctors CASCADE, kind text NOT NULL CHECK IN ('leave','break','extra_hours','blocked'), starts_at, ends_at timestamptz NOT NULL CHECK (ends_at > starts_at), note text NULL. Index (doctor_id, starts_at). Creating a leave cancels open slots in the window and routes booked ones to FR-DPT-09 handling.

### `slots` · FHIR: Slot · Sensitive: - · Retention: unbooked past slots deleted after `slots.keep_past_days` (default 90)
FR-BKG-02, FR-BKG-04.
| Column | Type | Null | Notes |
|---|---|---|---|
| doctor_id | uuid | NOT NULL | FK doctors RESTRICT |
| starts_at, ends_at | timestamptz | NOT NULL | CHECK (ends_at > starts_at) |
| during | tstzrange | NOT NULL | GENERATED ALWAYS AS (tstzrange(starts_at, ends_at, '[)')) STORED |
| modes | text[] | NOT NULL | |
| status | text | NOT NULL | CHECK IN ('open','held','booked','blocked','void') |
| hold_expires_at | timestamptz | NULL | CHECK (status <> 'held' OR hold_expires_at IS NOT NULL) |
| booking_id | uuid | NULL | FK bookings SET NULL (set when booked) |
| generated_from_template_id | uuid | NULL | FK schedule_templates SET NULL |
**No double booking, two guards:** (1) `EXCLUDE USING gist (doctor_id WITH =, during WITH &&) WHERE (status <> 'void')`: one doctor can never have overlapping live slots (btree_gist, F6). (2) On `bookings`: `UNIQUE (slot_id) WHERE status IN ('pending_payment','confirmed','in_call','completed')` so one slot carries at most one live booking even under parallel requests; the hold `UPDATE slots SET status='held' ... WHERE id = $1 AND status = 'open'` lets exactly one transaction through first.
Indexes: (doctor_id, starts_at) WHERE status = 'open' (Q: next free time per doctor, directory sort by soonest, FR-BKG-01); (hold_expires_at) WHERE status = 'held' (Q: release job).

### `duty_shifts` · FHIR: Schedule (roster) · Sensitive: - · Retention: `retention.operations.years`
FR-DOC-05, A17. Columns: kind text NOT NULL CHECK IN ('instant_gp','speciality','chat_review'), speciality_id uuid NULL FK specialities, starts_at, ends_at timestamptz NOT NULL CHECK (ends_at > starts_at), rate_setting_key text NOT NULL (shift pay comes from settings), status text NOT NULL CHECK IN ('planned','active','closed'), created_by uuid NOT NULL FK users. Index (status, starts_at) (Q: current active shift).

### `duty_shift_members` · FHIR: PractitionerRole (availableTime) · Sensitive: - · Retention: duty_shifts
Columns: duty_shift_id uuid NOT NULL FK duty_shifts CASCADE, doctor_id uuid NOT NULL FK doctors RESTRICT, role text NOT NULL CHECK IN ('duty_doctor','supervisor'), availability text NOT NULL CHECK IN ('off','available','busy','away'), checked_in_at, checked_out_at timestamptz NULL, last_assigned_at timestamptz NULL (fair rotation). UNIQUE (duty_shift_id, doctor_id); UNIQUE (duty_shift_id) WHERE role = 'supervisor'.
Overlap guard (RT-27): a constraint trigger on INSERT or UPDATE refuses a member row whose shift time overlaps a `slots` row of the same doctor with status 'held' or 'booked'; roster publish lists the conflicts first; GenerateSlotsJob creates no open slots in hours where the doctor is on a duty shift.
Indexes: (duty_shift_id, availability, last_assigned_at) (Q: first free duty doctor, `FOR UPDATE SKIP LOCKED`, FR-BKG-03).

## 5. Module M04 Find and book

```mermaid
erDiagram
  persons ||--o{ bookings : "booked for"
  doctors ||--o{ bookings : with
  slots ||--o| bookings : fills
  bookings ||--o{ booking_status_history : moves
  bookings ||--o| queue_entries : waits_in
  bookings ||--o| intake_forms : has
  intake_form_templates ||--o{ intake_forms : shapes
  bookings ||--o{ voice_notes : has
  persons ||--o{ danger_sign_checks : answers
  bookings ||--o| danger_sign_checks : starts_with
  consults ||--o{ referrals : "refers from"
  referrals ||--o| bookings : results_in
  bookings ||--o{ no_show_records : may_have
  persons ||--o{ assist_sessions : assisted_in
  assist_sessions ||--o| bookings : leads_to
  bookings ||--o| checkouts : paid_by
```

### `bookings` · FHIR: Appointment · Sensitive: S · Retention: health records
| Column | Type | Null | Notes |
|---|---|---|---|
| number | text | NOT NULL | UNIQUE human number `BK-2026-000123` |
| person_id | uuid | NOT NULL | patient; FK persons RESTRICT |
| booked_by_user_id | uuid | NOT NULL | FK users RESTRICT; may be a family adult, caregiver or health worker |
| acting_for | boolean | NOT NULL | true when booked_by is not the person's own login |
| assisted_by_user_id | uuid | NULL | health worker (FR-BKG-14) FK users RESTRICT |
| kind | text | NOT NULL | CHECK IN ('scheduled','instant','follow_up','referral','report_followup','alert_followup'); `alert_followup` = free audio consult a duty doctor opens from a critical alert (RT-25) |
| critical_alert_id | uuid | NULL | FK critical_alerts RESTRICT; CHECK (kind <> 'alert_followup' OR critical_alert_id IS NOT NULL OR the booking is over): the visit stays for its money when the health record ended |
| mode | text | NOT NULL | CHECK IN ('video','audio') |
| label | text | NOT NULL | CHECK IN ('first','follow_up','bmdc_follow_up') (FR-BKG-13) |
| speciality_id | uuid | NOT NULL | FK specialities RESTRICT |
| doctor_id | uuid | NULL | NULL while an instant booking waits; FK doctors RESTRICT |
| slot_id | uuid | NULL | FK slots RESTRICT; CHECK (kind <> 'scheduled' OR slot_id IS NOT NULL) |
| scheduled_start | timestamptz | NULL | copy of slot start (fast sorting) |
| status | text | NOT NULL | CHECK IN ('pending_payment','confirmed','in_queue','assigned','in_call','completed','cancelled','no_show_patient','no_show_doctor','expired','rescheduled') |
| fee_taka | bigint | NOT NULL | price snapshot at booking, CHECK >= 0 |
| checkout_id | uuid | NULL | FK checkouts RESTRICT |
| parent_consult_id | uuid | NULL | follow-up / report follow-up of; FK consults RESTRICT |
| rescheduled_from_id | uuid | NULL | FK bookings RESTRICT |
| danger_check_id | uuid | NULL | FK danger_sign_checks RESTRICT; NOT NULL for patient-created bookings (checked in Action) |
| entitlement_usage_id | uuid | NULL | package / plan benefit used (M13) |
| upazila_id | uuid | NULL | coverage check at booking (FR-ADM-04) |
| cancelled_at, cancelled_by | timestamptz, uuid | NULL | |
| cancel_reason | text | NULL | |
Constraints: partial unique on slot_id described under `slots`.
Late payment (lead RT-09): a VALID payment that arrives after the hold expired (booking 'expired', slot released) re-takes the slot with the same conditional UPDATE if it is still open and the booking goes to 'confirmed'; if the slot is gone the system posts an automatic FULL refund (reason `hold_expired_paid`), notifies the patient and offers one-tap rebook. The gateway session timeout is set equal to `booking.hold_minutes`.
Pass to another doctor (FR-DPT-09, RT-26): the target doctor's free slot at that time is held through the same conditional UPDATE and EXCLUDE path, then the booking moves (`booking_interventions` row); the pass list shows only doctors who have such a free slot.
Indexes: (person_id, scheduled_start DESC) (Q: my bookings); (doctor_id, scheduled_start) WHERE status IN ('confirmed','assigned','in_call') (Q: doctor today queue, FR-DPT-01); (status, created_at) WHERE status = 'pending_payment' (Q: expiry job); (booked_by_user_id, created_at DESC) (Q: bookings I made for others).

### `booking_status_history` · Sensitive: S · Retention: bookings · APPEND-ONLY
Columns: booking_id uuid NOT NULL FK bookings CASCADE, from_status text NULL, to_status text NOT NULL, changed_by uuid NULL, reason text NULL, changed_at timestamptz NOT NULL. Index (booking_id, changed_at).

### `queue_entries` · Sensitive: S · Retention: 1 year
FR-BKG-03, FR-BKG-04, lead decision G5 (the patient pays BEFORE joining; an entry exists only for a booking whose checkout is paid or free). Columns: booking_id uuid NOT NULL FK bookings CASCADE UNIQUE, duty_shift_id uuid NULL FK duty_shifts, speciality_id uuid NOT NULL FK specialities, entered_at timestamptz NOT NULL, priority smallint NOT NULL default 0, status text NOT NULL CHECK IN ('waiting','offered','assigned','left','timed_out'), offered_doctor_id uuid NULL FK doctors, offer_expires_at timestamptz NULL (setting `queue.instant.accept_seconds`; CHECK (status <> 'offered' OR offer_expires_at IS NOT NULL)), declined_doctor_ids uuid[] NOT NULL default '{}' (not offered again to the same doctor), assigned_doctor_id uuid NULL FK doctors, assigned_at timestamptz NULL, max_wait_until timestamptz NOT NULL (entered_at + setting `queue.instant.max_wait_minutes`; past it the entry times out and the auto refund runs), refund_id uuid NULL FK refunds, estimated_wait_s integer NULL, assigned_how text NULL CHECK IN ('offer_accepted','supervisor'). ONE assignment model (lead RT-06): the server offers each waiting entry to ONE free duty doctor at a time (`offered`, accept timer `queue.instant.accept_seconds`); accept = 'assigned'; decline or timeout adds the doctor to `declined_doctor_ids` and offers the next one. There is no broadcast list and no first-to-accept race; a duty supervisor may assign by hand ('supervisor'). Indexes: (speciality_id, status, priority DESC, entered_at) WHERE status = 'waiting' (Q: next patient in line); (max_wait_until) WHERE status IN ('waiting','offered') (Q: timeout + auto refund job); (offer_expires_at) WHERE status = 'offered' (Q: re-offer job).

### `assist_sessions` · Sensitive: S · Retention: `retention.operations.years`
FR-BKG-14, lead RT-08. The health worker's scope: from the moment the patient proves they agree (phone code to the patient's own phone, or the worker registers the patient with them present) until the consult closes. The Policy for a health worker reads only persons with an OPEN session. Columns: health_worker_user_id uuid NOT NULL FK users RESTRICT, person_id uuid NOT NULL FK persons RESTRICT, opened_by text NOT NULL CHECK IN ('lookup_code','registered_here'), code_verified_at timestamptz NULL, CHECK (opened_by <> 'lookup_code' OR code_verified_at IS NOT NULL) (the row is INSERTED only after the patient's `assist_session` code verifies, or in the same transaction that registers the patient in person; a lookup alone creates no row, round 3), booking_id uuid NULL FK bookings RESTRICT, consult_id uuid NULL FK consults RESTRICT, status text NOT NULL CHECK IN ('open','closed','expired'), expires_at timestamptz NOT NULL (opened + `hw.assist_session_hours`, or the consult close, whichever is first), closed_at timestamptz NULL, phone_hash bytea NOT NULL (the number the code went to), code_id uuid NULL UNIQUE FK otp_codes SET NULL (one code opens one session; old codes are cleared away), closed_by text NULL CHECK IN ('worker','patient','consult','time','newer'). UNIQUE (person_id) WHERE status = 'open' (one patient, one open session; CR-24-03). Index (health_worker_user_id) WHERE status = 'open' (Q: my assisted patients today), (health_worker_user_id, created_at DESC, id DESC) (Q: my own sessions), (expires_at) WHERE status = 'open' (Q: those that are over). A guard refuses: another worker, person, number, way or time later; a session that ended and opens again; a worker who is no staff login or is the patient; a code that is not used up, was made for something else or went to another number. The lookup endpoint answers only "match yes / no" plus initials before the code is verified (05), so it is not a phone enumeration tool.

### `intake_form_templates` · FHIR: Questionnaire · Sensitive: - · Retention: -
Columns: speciality_id uuid NULL FK specialities, version integer NOT NULL, status text NOT NULL CHECK IN ('draft','published','retired'), questions jsonb NOT NULL (id, type, label_bn, label_en, required, options). UNIQUE NULLS NOT DISTINCT (speciality_id, version).

### `intake_forms` · FHIR: QuestionnaireResponse · Sensitive: S · Retention: health records
FR-BKG-07. Columns: booking_id uuid NOT NULL FK bookings CASCADE UNIQUE, template_id uuid NOT NULL FK intake_form_templates RESTRICT, answers_enc text NOT NULL (JSON, encrypted), submitted_by uuid NOT NULL FK users, submitted_at timestamptz NOT NULL.

### `voice_notes` · FHIR: Media (R4) · Sensitive: S · Retention: health records
FR-BKG-08. Columns: booking_id uuid NOT NULL FK bookings CASCADE, file_id uuid NOT NULL FK files RESTRICT, duration_s integer NOT NULL CHECK (duration_s BETWEEN 1 AND 600) (600 s = hard ceiling; the working limit is the setting `intake.voice_note.max_seconds`, checked in the request), summary_draft_id uuid NULL FK ai_drafts SET NULL (FR-AID-01). Index (booking_id).

### `danger_sign_checks` · FHIR: QuestionnaireResponse + Flag · Sensitive: S · Retention: health records
FR-BKG-11, FR-AIP-05. Columns: person_id uuid NOT NULL FK persons RESTRICT, checked_by_user_id uuid NOT NULL FK users, context text NOT NULL CHECK IN ('booking','ai_chat','instant'), rule_set_id uuid NOT NULL FK rule_sets RESTRICT (version used), ticked_sign_ids uuid[] NOT NULL, outcome text NOT NULL CHECK IN ('clear','emergency_shown'), emergency_shown_at timestamptz NULL, continued_to text NULL CHECK IN ('booking','duty_doctor','left'). Index (person_id, created_at DESC).

### `referrals` · FHIR: ServiceRequest (referral) · Sensitive: S · Retention: health records
FR-BKG-09. Columns: from_consult_id uuid NOT NULL FK consults RESTRICT, from_doctor_id uuid NOT NULL FK doctors, kind text NOT NULL CHECK IN ('referral','second_opinion'), to_doctor_id uuid NULL FK doctors, to_speciality_id uuid NULL FK specialities, CHECK (to_doctor_id IS NOT NULL OR to_speciality_id IS NOT NULL), reason_enc text NOT NULL, consent_record_id uuid NULL FK consent_records RESTRICT (required before the receiver sees records), status text NOT NULL CHECK IN ('proposed','patient_consented','booked','declined','expired'), booking_id uuid NULL FK bookings. Index (to_doctor_id, status).

### `no_show_records` · Sensitive: M · Retention: `retention.finance.years`
FR-BKG-12. Columns: booking_id uuid NOT NULL FK bookings RESTRICT, party text NOT NULL CHECK IN ('patient','doctor'), detected_at timestamptz NOT NULL, rule_snapshot jsonb NOT NULL (setting values used), fee_taka bigint NOT NULL CHECK >= 0, refund_id uuid NULL FK refunds, journal_entry_id uuid NULL FK journal_entries. UNIQUE (booking_id, party).

## 6. Module M05 Calls

```mermaid
erDiagram
  bookings ||--o| consults : becomes
  consults ||--o{ consult_checklist_items : needs
  consults ||--o{ call_sessions : "held in"
  call_sessions ||--o{ call_participants : joined_by
  consults ||--o{ call_invites : invites
  call_sessions ||--o{ call_drops : suffers
  call_participants ||--o{ call_quality_stats : measured
  consults ||--o{ call_messages : chat
  consults ||--o| recordings : recorded_as
  recordings ||--o{ recording_tracks : has
  recordings ||--o{ recording_access_logs : viewed
  recordings ||--o{ recording_replays : composed_into
  specialities ||--o{ recording_mode_rules : overrides
```

### `consults` · FHIR: Encounter · Sensitive: S · Retention: health records
| Column | Type | Null | Notes |
|---|---|---|---|
| booking_id | uuid | NOT NULL | FK bookings RESTRICT; UNIQUE |
| person_id | uuid | NOT NULL | FK persons RESTRICT |
| doctor_id | uuid | NOT NULL | FK doctors RESTRICT |
| mode | text | NOT NULL | CHECK IN ('video','audio'); may change to audio during the call (FR-CALL-03) |
| label | text | NOT NULL | copy of booking label (FR-BKG-13) |
| assisted_by_user_id | uuid | NULL | health worker (FR-BKG-14) |
| duty_shift_id | uuid | NULL | FK duty_shifts |
| consent_record_id | uuid | NULL | FK consent_records RESTRICT; CHECK (status IN ('pending_payment','waiting','cancelled') OR consent_record_id IS NOT NULL): a call cannot start without it (FR-ACC-07) |
| status | text | NOT NULL | CHECK IN ('pending_payment','waiting','in_progress','interrupted','ended','closed','cancelled'); the row is created WITH the booking (RT-31) |
| video_seconds | integer | NOT NULL | default 0; seconds both sides had video on, summed from `call_quality_stats` during the call; the list A rule reads it (RT-32) |
| started_at, ended_at, closed_at | timestamptz | NULL | |
| close_kind | text | NULL | CHECK IN ('signed','no_prescription','unable_to_complete') (FR-DPT-03; 'unable_to_complete' = the call could not give care (connection, patient unsuitable for remote care); the closing checklist of FR-CALL-11 still applies to closing, not to ending the call, RT-24; a refund follows by rule) |
| checklist_done_at | timestamptz | NULL | CHECK (status <> 'closed' OR checklist_done_at IS NOT NULL) (FR-CALL-11) |
| service_outcome | text | NULL | CHECK IN ('enough','not_enough') after any drop (FR-CALL-04) |
| service_outcome_note | text | NULL | |
| words_gone_at | timestamptz | NULL | the health record of this consult ended: its words, notes and chat are gone, the row stays for the money and the doctor's numbers (plan-WP-25 decision 7) |
| followup_window_until | timestamptz | NULL | closed_at + setting days (FR-RX-12) |
| quality_summary | jsonb | NULL | avg bitrate, drops, audio fallback seconds (FR-CALL-10) |
| recording_mode | text | NOT NULL | CHECK IN ('off','audio_only','audio_video'); snapshot at creation of the lookup in 08 section 2.7: `recording_mode_rules` (speciality + consult type, then speciality, then consult type) else `recordings.default_mode`; an audio consult records audio only (FR-CALL-09, CR-10) |
| recording_mode_source | text | NOT NULL | CHECK IN ('rule_speciality_kind','rule_speciality','rule_kind','default','audio_consult'); shows admin why a consult recorded the way it did |
| ai_listening_allowed | boolean | NOT NULL | snapshot of `consent_current` purpose `ai_listening` at consult creation and again at call start (FR-ACC-18, CR-07); false = no agent, no transcript, no AI draft for this consult |
Indexes: (doctor_id, started_at DESC) (Q: doctor's past consults, own-patient history); (person_id, started_at DESC) (Q: patient's consult list); (status) WHERE status IN ('waiting','in_progress','interrupted') (Q: live ops board).

### `consult_checklist_items` · Sensitive: S · Retention: consults
FR-CALL-11. Columns: consult_id uuid NOT NULL FK consults CASCADE, item_key text NOT NULL CHECK IN ('said_name_degree','confirmed_age_identity','adult_present_for_child'), done_at timestamptz NULL, not_applicable boolean NOT NULL default false. UNIQUE (consult_id, item_key).

### `call_sessions` · FHIR: Encounter (part) · Sensitive: S · Retention: consults
One LiveKit room; a reconnect inside the room keeps the session; a call-back after a drop opens a new session.
Columns: consult_id uuid NOT NULL FK consults RESTRICT, attempt_no smallint NOT NULL CHECK (attempt_no >= 1), livekit_room text NOT NULL UNIQUE (= session id), started_at, ended_at timestamptz NULL, end_reason text NULL CHECK IN ('normal','patient_dropped','doctor_dropped','network','timeout','service_down'). UNIQUE (consult_id, attempt_no).

### `call_participants` · Sensitive: S · Retention: consults
FR-CALL-01, 08. Columns: call_session_id uuid NOT NULL FK call_sessions CASCADE, user_id uuid NULL FK users RESTRICT (NULL only for the AI agent), role text NOT NULL CHECK IN ('patient','guardian','caregiver','family_adult','invitee','health_worker','doctor','ai_agent'), livekit_identity text NOT NULL, joined_at, left_at timestamptz NULL, drop_count smallint NOT NULL default 0, audio_fallback_seconds integer NOT NULL default 0. UNIQUE (call_session_id, livekit_identity).

### `call_invites` · Sensitive: P · Retention: consults
FR-CALL-08 (registered users with a code only, DR-03). Columns: consult_id uuid NOT NULL FK consults CASCADE, invited_user_id uuid NOT NULL FK users RESTRICT, invited_by uuid NOT NULL FK users, code_hash text NOT NULL, expires_at timestamptz NOT NULL (created_at + setting `calls.invite_code.expiry_minutes`), accepted_at timestamptz NULL, revoked_at timestamptz NULL. UNIQUE (consult_id, invited_user_id) WHERE revoked_at IS NULL.

### `call_drops` · Sensitive: S · Retention: consults
FR-CALL-04, DR-07. Columns: call_session_id uuid NOT NULL FK call_sessions CASCADE, party text NOT NULL CHECK IN ('patient','doctor'), dropped_at timestamptz NOT NULL, reconnected_at timestamptz NULL, hold_until timestamptz NULL (slot hold after a doctor drop, setting), outcome text NULL CHECK IN ('reconnected','call_back','refund','closed_enough'), support_task_id uuid NULL FK support_tasks, refund_id uuid NULL FK refunds. Index (call_session_id).

### `call_quality_stats` · Sensitive: - · Retention: `retention.call_quality.days` · PARTITIONED monthly on `minute`
FR-CALL-10. One row per participant per minute (not per sample; keeps volume down). Columns: minute timestamptz NOT NULL (PK with id), call_participant_id uuid NOT NULL, consult_id uuid NOT NULL, bitrate_kbps integer NULL, packet_loss_pm smallint NULL (per mille), rtt_ms integer NULL, quality text NULL CHECK IN ('excellent','good','poor','lost'), video_on boolean NOT NULL. Index (consult_id, minute).

### `call_messages` · FHIR: Communication · Sensitive: S · Retention: health records
FR-CALL-06, 07. Columns: consult_id uuid NOT NULL FK consults RESTRICT, sender_user_id uuid NOT NULL FK users, body_enc text NULL, file_id uuid NULL FK files RESTRICT, CHECK (body_enc IS NOT NULL OR file_id IS NOT NULL), sent_at timestamptz NOT NULL. Index (consult_id, sent_at). APPEND-ONLY.

### `recording_mode_rules` · Sensitive: - · Retention: - (history in `audit_logs`)
FR-CALL-09, CR-10. Admin (or the medical lead) changes the recording mode for any speciality, any consult type, or one speciality and consult type. The seed has no rows: every consult records audio + video. Columns: speciality_id uuid NULL FK specialities RESTRICT, booking_kind text NULL CHECK IN the `bookings.kind` list (the consult type: scheduled, instant, follow_up, report_followup, alert_followup), mode text NOT NULL CHECK IN ('off','audio_only','audio_video'), reason text NOT NULL CHECK (char_length(reason) >= 5), set_by uuid NOT NULL FK users, is_active boolean NOT NULL default true. CHECK (speciality_id IS NOT NULL OR booking_kind IS NOT NULL). UNIQUE NULLS NOT DISTINCT (speciality_id, booking_kind) WHERE is_active. Index (speciality_id, booking_kind) (Q: mode lookup when a consult is created).

### `recordings` · FHIR: Media (R4) / DocumentReference · Sensitive: S · Retention: `retention.recordings.years` (default 5, BR-07); video part `retention.recordings_video.years`
FR-CALL-09. Columns: consult_id uuid NOT NULL FK consults RESTRICT UNIQUE, mode text NOT NULL CHECK IN ('audio_only','audio_video'), status text NOT NULL CHECK IN ('recording','processing','ready','partial','failed','deleted'), started_at, ended_at timestamptz NULL, patient_replay_until timestamptz NULL (ended_at + `recordings.patient_replay_days`, 7), retention_until timestamptz NOT NULL, video_retention_until timestamptz NULL, deleted_at timestamptz NULL. Index (retention_until) WHERE deleted_at IS NULL (Q: retention sweep).

### `recording_tracks` · Sensitive: S · Retention: recordings
Columns: recording_id uuid NOT NULL FK recordings CASCADE, call_session_id uuid NOT NULL FK call_sessions, call_participant_id uuid NOT NULL FK call_participants, kind text NOT NULL CHECK IN ('audio','video'), egress_id text NOT NULL UNIQUE (LiveKit egress id, F10), file_id uuid NULL FK files RESTRICT, status text NOT NULL CHECK IN ('active','complete','failed'), duration_ms bigint NULL, size_bytes bigint NULL, codec text NULL. Index (recording_id).

### `recording_access_logs` · FHIR: AuditEvent · Sensitive: S · Retention: `retention.audit_logs.years` · APPEND-ONLY
DR-23. Columns: recording_id uuid NOT NULL (no FK: survives recording deletion), user_id uuid NOT NULL, role text NOT NULL, purpose text NOT NULL CHECK IN ('patient_replay','consult_doctor','medical_lead','quality_review','complaint','incident','request_delivery'), reason text NULL CHECK (purpose IN ('patient_replay','consult_doctor') OR char_length(reason) >= 10), basis_type text NULL CHECK IN ('complaint','incident','quality_sample','recording_request'), basis_id uuid NULL, CHECK (purpose NOT IN ('quality_review','complaint','incident') OR basis_id IS NOT NULL) (staff view only on a complaint, incident, quality sample or approved request, RT-41; 03 holds who), started_at timestamptz NOT NULL, ended_at timestamptz NULL, ip inet NULL. Index (recording_id, started_at DESC); (user_id, started_at DESC).

### `recording_replays` · Sensitive: S · Retention: until `expires_at`
Composed HLS copy for stream-only viewing (01 section 9.2). Columns: recording_id uuid NOT NULL FK recordings CASCADE, purpose text NOT NULL CHECK IN ('patient_replay','quality_review','request_delivery'), status text NOT NULL CHECK IN ('queued','composing','ready','failed','expired'), hls_prefix text NULL (replay-cache bucket), expires_at timestamptz NOT NULL. Index (expires_at) WHERE status = 'ready'.

## 7. Module M06 Prescription

```mermaid
erDiagram
  consults ||--o{ prescriptions : produces
  prescriptions ||--o{ prescription_versions : versions
  prescription_versions ||--o{ prescription_items : lists
  prescription_versions ||--o{ prescription_tests : orders
  prescription_versions ||--o{ prescription_warnings : flags
  prescription_versions ||--o{ prescription_shares : "sent to pharmacy"
  prescription_versions ||--o{ follow_up_plans : plans
  prescription_items ||--o{ medication_reminders : remind
  medicines ||--o{ prescription_items : chosen
  medicine_import_batches ||--o{ medicines : loads
  rule_sets ||--o{ medicine_rules : contains
  rule_sets ||--o{ prescription_versions : "checked against"
```

### `prescriptions` · FHIR: (grouping) RequestGroup / Composition · Sensitive: S · Retention: health records
| Column | Type | Null | Notes |
|---|---|---|---|
| consult_id | uuid | NOT NULL | FK consults RESTRICT |
| person_id | uuid | NOT NULL | FK persons RESTRICT |
| doctor_id | uuid | NOT NULL | FK doctors RESTRICT |
| number | text | NOT NULL | UNIQUE `RX-2026-000456` |
| status | text | NOT NULL | CHECK IN ('draft','signed','amended','cancelled') (status of the latest version) |
| current_version_id | uuid | NULL | FK prescription_versions (DEFERRABLE) |
| qr_token | text | NOT NULL | UNIQUE; 128-bit random, base32; the QR verify URL carries only this (FR-RX-06) |
| emptied_at | timestamptz | NULL | its health record ended and it stays only for an order at a pharmacy, without diagnosis, words, PDF or the medicines nobody ordered; no page and no list shows it (plan-WP-25 decision 7) |
Indexes: (person_id, created_at DESC) (Q: my prescriptions); (consult_id).

### `prescription_versions` · FHIR: Composition (+ Provenance for the signature) · Sensitive: S · Retention: health records
FR-RX-01, 02, 06, 07, 08, 14; BR-13.
| Column | Type | Null | Notes |
|---|---|---|---|
| prescription_id | uuid | NOT NULL | FK prescriptions RESTRICT |
| version_no | smallint | NOT NULL | UNIQUE (prescription_id, version_no) |
| status | text | NOT NULL | CHECK IN ('draft','signed','superseded','cancelled') |
| diagnosis_enc | text | NULL | encrypted (RT-20); CHECK (status = 'draft' OR diagnosis_enc IS NOT NULL); "not blank" is checked by the SignAction before encrypting (FR-RX-02) |
| diagnosis_code | text | NULL | ICD code when the doctor picks one (plain, for reports) |
| chief_complaint_enc, findings_enc | text | NULL | optional (FR-RX-14), encrypted |
| advice_bn, advice_en | text | NULL | Bangla advice (DR-22) |
| follow_up_after_days | smallint | NULL | |
| rule_set_id | uuid | NOT NULL | FK rule_sets RESTRICT: the medicine rule version checked (FR-RX-03, FR-ADM-03) |
| mode_at_sign | text | NULL | 'video' / 'audio' (shown on the PDF) |
| video_seconds_at_sign | integer | NULL | copy of `consults.video_seconds`; the list A rule reads this, not the booked or last mode (RT-32) |
| signed_at | timestamptz | NULL | |
| signed_by_doctor_id | uuid | NULL | FK doctors RESTRICT |
| signed_device_session_id | uuid | NULL | logged-in session that signed (DR-11) |
| signature_method | text | NULL | CHECK IN ('session','session_plus_biometric') |
| content_hash | bytea | NULL | SHA-256 of the canonical signed content |
| pdf_file_id | uuid | NULL | FK files RESTRICT |
| emptied_at | timestamptz | NULL | its health record ended and it stays only for an order at a pharmacy, without diagnosis, words, PDF or the medicines nobody ordered; no page and no list shows it (plan-WP-25 decision 7) |
| paper_size | text | NOT NULL | snapshot of setting (A4 default) |
| amend_reason | text | NULL | CHECK (version_no = 1 OR amend_reason IS NOT NULL) |
| cancel_reason | text | NULL | CHECK (status <> 'cancelled' OR cancel_reason IS NOT NULL) |
| ai_draft_id | uuid | NULL | FK ai_drafts SET NULL (FR-AID-04) |
Immutability: a `BEFORE UPDATE` trigger refuses any change to a row whose OLD.signed_at IS NOT NULL except the status move 'signed' -> 'superseded' or 'cancelled' (with cancel_reason) and `pdf_file_id` set once; `BEFORE DELETE` refuses signed rows. Child tables (items, tests) refuse INSERT/UPDATE/DELETE when the parent version is signed (trigger). Amend = new version row (version_no + 1).
Indexes: (prescription_id, version_no DESC).

### `prescription_items` · FHIR: MedicationRequest · Sensitive: S · Retention: prescription_versions
| Column | Type | Null | Notes |
|---|---|---|---|
| version_id | uuid | NOT NULL | FK prescription_versions CASCADE (cascade only reaches drafts; signed are protected by trigger) |
| medicine_id | uuid | NULL | FK medicines RESTRICT; NULL = free text by doctor (still rule-checked by generic) |
| name_snapshot | text | NOT NULL | CHECK (name_snapshot = upper(name_snapshot)) (BMDC capitals, FR-RX-01) |
| generic_snapshot | text | NULL | |
| strength | text | NULL | |
| dose | text | NOT NULL | "1+0+1" |
| route | text | NOT NULL | CHECK IN ('oral','topical','inhaled','injection','eye','ear','nasal','rectal','other') |
| duration_days | smallint | NULL | CHECK (duration_days > 0) |
| instructions_bn | text | NULL | |
| timing_kind | text | NULL | CHECK IN ('before_food','after_food','with_food','bedtime'); the timing kind the doctor picks per medicine (FR-RX-14, CR-14); drives the meal or bedtime pictogram; NULL = no timing shown |
| timing_minutes | smallint | NULL | CHECK (timing_minutes BETWEEN 1 AND 240); CHECK (timing_minutes IS NULL OR timing_kind IN ('before_food','after_food')); e.g. 30 for "30 min before food"; drives the clock pictogram |
| dose_morning | numeric(3,1) | NULL | dose marks, morning (the first figure of 1-0-1); CHECK (dose_morning >= 0); 0.5 allowed for half a tablet |
| dose_noon | numeric(3,1) | NULL | dose marks, noon; CHECK (dose_noon >= 0) |
| dose_night | numeric(3,1) | NULL | dose marks, night; CHECK (dose_night >= 0). CHECK: the three dose marks are all NULL or all set. When set, `dose` is written from them ("1-0-1") so the text and the marks never differ |
| list_tag_snapshot | text | NOT NULL | CHECK IN ('O','A','B1','B2') (blocked can never be saved) |
| prior_evidence_vault_item_id | uuid | NULL | FK vault_items NO ACTION DEFERRABLE (both end together with the health record); an earlier prescription from outside the platform that the doctor checked (RT-33) |
| prior_evidence_confirmed | boolean | NOT NULL | default false; CHECK (NOT prior_evidence_confirmed OR prior_evidence_vault_item_id IS NOT NULL); counts as prior evidence for the B-2 rule (08 section 3.4) |
| sort | smallint | NOT NULL | |
Index (version_id, sort).
Pictograms (CR-14): the PDF and the app draw, under each medicine line, the dose marks (morning, noon, night, for example 1-0-1), a clock icon with the minutes when `timing_minutes` is set, and a meal icon (before / after / with food) or a bedtime icon from `timing_kind`. This matches the Figma component set "Rx timing" (node 109:2442, page 03; variants Before food, After food, With food, Bedtime, Dose marks; props Minutes, Morning, Noon, Night, Show label, Show English). Black line icons only, so a black and white print keeps them. The medication reminders (FR-RX-10) read the same columns: one reminder per dose time with a mark above 0; a bedtime dose rings at 22:00 and the patient may move it on PA-63 (ASSUMPTION).

### `prescription_tests` · FHIR: ServiceRequest · Sensitive: S · Retention: prescription_versions
Columns: version_id uuid NOT NULL FK prescription_versions CASCADE, test_code text NULL, test_name text NOT NULL, note text NULL, sort smallint NOT NULL.

### `prescription_warnings` · FHIR: DetectedIssue · Sensitive: S · Retention: prescription_versions
FR-RX-05. Columns: version_id uuid NOT NULL FK prescription_versions CASCADE, kind text NOT NULL CHECK IN ('interaction','allergy','rule','dose'), item_id uuid NULL FK prescription_items CASCADE, detail text NOT NULL, severity text NOT NULL CHECK IN ('info','warning','serious'), acknowledged_by_doctor boolean NOT NULL, override_reason text NULL CHECK (severity <> 'serious' OR override_reason IS NOT NULL).

### `prescription_shares` · FHIR: Communication (to pharmacy) · Sensitive: S · Retention: health records
FR-RX-13, BR-05. Columns: version_id uuid NOT NULL FK prescription_versions RESTRICT, partner_id uuid NOT NULL FK partners RESTRICT (pharmacy the patient chose), consent_record_id uuid NOT NULL FK consent_records RESTRICT, shared_by uuid NOT NULL FK users, shared_at timestamptz NOT NULL, service_order_id uuid NULL FK service_orders. Index (partner_id, shared_at DESC).

### `follow_up_plans` · FHIR: CarePlan.activity / ServiceRequest · Sensitive: S · Retention: health records
FR-RX-11. Columns: version_id uuid NOT NULL FK prescription_versions RESTRICT, due_on date NOT NULL, mode text NOT NULL CHECK IN ('video','audio','in_person'), booking_id uuid NULL FK bookings, status text NOT NULL CHECK IN ('planned','booked','done','skipped').

### `medication_reminders` · FHIR: MedicationRequest.dosageInstruction.timing · Sensitive: S · Retention: health records
FR-RX-10. Columns: person_id uuid NOT NULL FK persons RESTRICT, prescription_item_id uuid NOT NULL FK prescription_items RESTRICT, times_local time[] NOT NULL, starts_on date NOT NULL, ends_on date NOT NULL CHECK (ends_on >= starts_on), is_active boolean NOT NULL, paused_by uuid NULL. Index (person_id) WHERE is_active.

### `medicines` · FHIR: Medication · Sensitive: - · Retention: -
FR-RX-04, DR-19. Columns: brand_name text NOT NULL, generic_name text NOT NULL, strength text NULL, form text NOT NULL, manufacturer text NULL, dar_number text NULL (DGDA code later, R2), import_batch_id uuid NOT NULL FK medicine_import_batches RESTRICT, is_active boolean NOT NULL, is_sample boolean NOT NULL. Indexes: GIN (brand_name gin_trgm_ops), GIN (generic_name gin_trgm_ops) (Q: medicine search as the doctor types, F9); (generic_name) (Q: rule and interaction lookups).

### `medicine_import_batches` · Sensitive: - · Retention: -
Columns: source text NOT NULL ('sample','dgda','licensed_db'), file_id uuid NULL FK files, row_count integer NOT NULL, imported_by uuid NOT NULL FK users, status text NOT NULL CHECK IN ('loaded','active','replaced'). One import replaces the active list (old rows set inactive, never deleted, because signed prescriptions point at them).

### `medicine_interactions` · FHIR: (knowledge, not exported) · Sensitive: - · Retention: -
FR-RX-05. Columns: generic_a text NOT NULL, generic_b text NOT NULL, CHECK (generic_a < generic_b) (one row per pair), severity text NOT NULL CHECK IN ('minor','moderate','major'), text_en text NOT NULL, is_sample boolean NOT NULL. UNIQUE (generic_a, generic_b).

### `medicine_rules` (rule data) · Sensitive: - · Retention: never deleted (signed prescriptions pin the version)
FR-RX-03, FR-ADM-03, lead decision G19 (behaviour comes from the rule row, not from code).
| Column | Type | Null | Notes |
|---|---|---|---|
| rule_set_id | uuid | NOT NULL | FK rule_sets RESTRICT |
| match_type | text | NOT NULL | CHECK IN ('generic','medicine') |
| generic_name | text | NULL | |
| medicine_id | uuid | NULL | FK medicines RESTRICT; CHECK (num_nonnulls(generic_name, medicine_id) = 1) |
| list_tag | text | NOT NULL | CHECK IN ('O','A','B1','B2','blocked') |
| applies_when | jsonb | NOT NULL | default '{}'; conditions under which the rule fires, e.g. {"mode":"audio"}, {"label_not":"bmdc_follow_up"}, {"requires_prior_in_person_days":180} |
| on_violation | text | NOT NULL | CHECK IN ('allow','warn','refuse'); what the prescription screen does when the conditions match (B-1 / B-2 rows say warn or refuse; 'blocked' rows must be refuse: CHECK (list_tag <> 'blocked' OR on_violation = 'refuse')) |
| reason_en | text | NULL | shown to the doctor; CHECK (on_violation = 'allow' OR reason_en IS NOT NULL) |
| reason_bn | text | NULL | |
| note | text | NULL | medical lead's internal note |
Constraints: UNIQUE NULLS NOT DISTINCT (rule_set_id, generic_name, medicine_id, list_tag). Rows are immutable once the set is published (trigger). A 'warn' outcome is stored as a `prescription_warnings` row of kind 'rule' (the doctor acknowledges it); a 'refuse' outcome stops the item from being saved. Meaning of the tags: `08-settings-rules.md` section 3.

## 8. Module M07 Health record vault

```mermaid
erDiagram
  persons ||--o{ vault_items : owns
  files ||--o| vault_items : stores
  users ||--o{ upload_sessions : uploads
  upload_sessions ||--o| vault_items : confirms_into
  persons ||--o{ timeline_entries : shows
  persons ||--o{ observations : has
  vault_items ||--o{ observations : "read from"
  rule_sets ||--o{ critical_value_rules : contains
  observations ||--o{ critical_alerts : raises
```

### `vault_items` · FHIR: DocumentReference · Sensitive: S · Retention: health records
FR-VLT-02, 04, 06; FR-SVC-02.
| Column | Type | Null | Notes |
|---|---|---|---|
| person_id | uuid | NOT NULL | FK persons RESTRICT |
| kind | text | NOT NULL | CHECK IN ('report','image','prescription','consult_note','lab_result','discharge','other') |
| title | text | NOT NULL | |
| source | text | NOT NULL | CHECK IN ('upload','consult','partner_lab','ocr','system') |
| file_id | uuid | NULL | FK files RESTRICT |
| consult_id | uuid | NULL | FK consults RESTRICT |
| prescription_version_id | uuid | NULL | FK prescription_versions RESTRICT |
| service_order_id | uuid | NULL | FK service_orders RESTRICT |
| occurred_on | date | NOT NULL | report date, for the timeline |
| uploaded_by | uuid | NOT NULL | FK users RESTRICT |
| status | text | NOT NULL | CHECK IN ('active','hidden','deleted') |
| deleted_at | timestamptz | NULL | user removal; file kept until retention unless the item was a user upload |
Indexes: (person_id, occurred_on DESC) WHERE status = 'active' (Q: vault list grouped by person, newest first); (service_order_id).

### `upload_sessions` · Sensitive: S · Retention: 24 h after expiry
FR-VLT-01 reduce, preview, confirm. Images are reduced on the device / in the browser; large PDFs go to `staging` and are reduced on the server. Columns: user_id uuid NOT NULL FK users CASCADE, person_id uuid NOT NULL FK persons, original_size_bytes bigint NOT NULL, reduced_file_id uuid NULL FK files, target_bytes bigint NOT NULL (setting snapshot), status text NOT NULL CHECK IN ('received','reduced','confirmed','refused','abandoned','expired'), refuse_reason text NULL, expires_at timestamptz NOT NULL, vault_item_id uuid NULL FK vault_items. Index (expires_at) WHERE status IN ('received','reduced').

### `timeline_entries` · FHIR: (view over Encounter, Composition, DocumentReference, Observation) · Sensitive: S · Retention: follows the source record
FR-VLT-03. Written by domain event listeners so the timeline pages fast. Columns: person_id uuid NOT NULL FK persons CASCADE, occurred_at timestamptz NOT NULL, kind text NOT NULL CHECK IN ('consult','prescription','report','lab_order','observation','vaccination','note'), ref_type text NOT NULL, ref_id uuid NOT NULL, title text NOT NULL, UNIQUE (ref_type, ref_id). Index (person_id, occurred_at DESC, id) (Q: cursor-paginated timeline).

### `observations` · FHIR: Observation · Sensitive: S · Retention: health records
FR-VLT-07, 08, 09; FR-AIP-03. Columns: person_id uuid NOT NULL FK persons RESTRICT, code text NOT NULL (local code list, LOINC later), label text NOT NULL, value_num numeric(14,4) NULL (a lab value, not money), value_text text NULL, CHECK (value_num IS NOT NULL OR value_text IS NOT NULL), unit text NULL, ref_low, ref_high numeric(14,4) NULL (the report's own range, ans D3), source text NOT NULL CHECK IN ('report','wellness','partner_lab','ocr','doctor'), vault_item_id uuid NULL FK vault_items, observed_at timestamptz NOT NULL, entered_by uuid NOT NULL FK users, is_critical boolean NOT NULL default false. Index (person_id, code, observed_at) (Q: chart of one value over time).

### `critical_value_rules` (rule data) · Sensitive: - · Retention: never deleted
FR-VLT-09. Entries of a rule set of kind `critical_values`. Columns: rule_set_id uuid NOT NULL FK rule_sets RESTRICT, code text NOT NULL, unit text NOT NULL, low_critical, high_critical numeric(14,4) NULL, CHECK (low_critical IS NOT NULL OR high_critical IS NOT NULL), message_bn, message_en text NOT NULL. UNIQUE (rule_set_id, code, unit).

### `critical_alerts` · FHIR: Flag · Sensitive: S · Retention: health records
Columns: observation_id uuid NOT NULL FK observations RESTRICT UNIQUE, rule_id uuid NOT NULL FK critical_value_rules RESTRICT, raised_at timestamptz NOT NULL, duty_shift_id uuid NULL FK duty_shifts, assigned_doctor_id uuid NULL FK doctors, acknowledged_at timestamptz NULL, outcome text NULL CHECK IN ('contacted_patient','advised_emergency','false_alarm','other'), outcome_note_enc text NULL, doctor_chat_id uuid NULL FK doctor_chats, followup_booking_id uuid NULL FK bookings (RT-25), escalated_at timestamptz NULL, escalation text NULL CHECK IN ('no_shift','not_acknowledged'). Escalation (RT-35): when no duty shift is active, or nobody acknowledges within `alerts.critical_ack_minutes`, CriticalAlertEscalationJob sets `escalated_at`, shows the patient the emergency text for that value (helplines, nearest hospitals) and alerts operations. Index (acknowledged_at) WHERE acknowledged_at IS NULL (Q: duty doctor alert list); (raised_at) WHERE acknowledged_at IS NULL AND escalated_at IS NULL (Q: escalation job).

## 9. Module M08 Payments, ledger and payouts

### 9.1 Ledger decision

- One double-entry engine with two **books**: `money_bdt` (unit = whole taka) and `reward_tokens` (unit = whole tokens).
- Why one engine and not a separate token table: one balancing rule, one test suite and one balance cache for every movement (NFR-11), and the token movements get the same audit, reversal and reconciliation for free. Why two books and not one: a token is not money; the book column on every entry and every account (with a check that both match) makes it impossible to add tokens to taka in a sum or a report.
- Tokens (changed by CR-09, Concern C-22): the token book counts every token per user (grant, redeem, expiry, re-issue). Because a token is worth a fraction of a taka (default 120 tokens = BDT 1) and the money book holds whole taka only, the money book posts a token movement only at REDEEM, as expense `5130` in whole taka inside the checkout settlement (rows 1, 3), and back at refund (rows 6, 7, 9). Grants and expiry post in the token book only. The value of unspent tokens is a report figure, floor(open tokens / `tokens.per_taka`). The earlier RT-01 accrual through `2400` / `4130` is not posted. Every token movement therefore writes a token-book entry and a money-book entry sharing one `business_ref`. Expiry needs lots, so `token_lots` tracks earned amounts, remaining balance (FIFO spend) and the taka value per token at grant time.
- Entries are never updated or deleted. A REFUND is its own new entry with its own amounts (partial refunds allowed, lead RT-02); `reverses_entry_id` is used only by finance to correct a posting mistake.
- Every posting row in the table below is a test case (Stage 3): the test posts it and the balance trigger must accept it, before any checkout code is written (RT-01).

```mermaid
erDiagram
  checkouts ||--o{ checkout_lines : has
  checkouts ||--o{ payments : "paid by"
  payments ||--o{ payment_events : logs
  payments ||--o{ refunds : refunded_by
  payments ||--o| invoices : documented_by
  invoices ||--o{ invoice_lines : has
  ledger_accounts ||--o{ journal_lines : posted_to
  journal_entries ||--o{ journal_lines : contains
  ledger_accounts ||--|| ledger_balances : cached_in
  doctors ||--o{ withdrawal_requests : asks
  payout_runs ||--o{ payout_items : pays
  withdrawal_requests ||--o| payout_items : paid_in
  settlement_imports ||--o{ settlement_rows : has
  settlement_rows }o--o| payments : matches
  booking_interventions ||--o| patient_dues : may_raise
  patient_dues }o--o| checkouts : paid_in
```

### `fee_schedules` · Sensitive: M · Retention: never deleted (bookings snapshot the fee, the schedule is history)
BR-08, FR-DOC-07. Columns: speciality_id uuid NOT NULL FK specialities, booking_kind text NOT NULL CHECK IN ('scheduled','instant','follow_up','report_followup'), mode text NOT NULL CHECK IN ('video','audio'), doctor_id uuid NULL FK doctors (per-doctor override, gap 6 in 01), fee_taka bigint NOT NULL CHECK (fee_taka >= 0), platform_fee_bp integer NULL CHECK (platform_fee_bp BETWEEN 0 AND 10000) (NULL = global setting), valid_from timestamptz NOT NULL, valid_to timestamptz NULL, created_by uuid NOT NULL FK users. EXCLUDE USING gist (speciality_id WITH =, booking_kind WITH =, mode WITH =, (coalesce(doctor_id, '00000000-0000-0000-0000-000000000000'::uuid)) WITH =, tstzrange(valid_from, valid_to) WITH &&) (no two prices for the same thing at the same time, F6). Index (speciality_id, booking_kind, mode, valid_from DESC).

### `checkouts` · FHIR: ChargeItem (grouped) · Sensitive: M · Retention: `retention.finance.years`
One priced basket for anything a patient pays: booking, package, plan, service order. Discounts are applied here once, through `MoneyHelper`.
| Column | Type | Null | Notes |
|---|---|---|---|
| person_id | uuid | NOT NULL | FK persons RESTRICT |
| payer_user_id | uuid | NOT NULL | FK users RESTRICT |
| purpose_type | text | NOT NULL | CHECK IN ('booking','doctor_chat','package','plan','service_order','wallet_topup','fee_difference') ('fee_difference' = the patient pays now for a pass to a dearer doctor, FR-PAY-11) |
| purpose_id | uuid | NOT NULL | |
| subtotal_taka | bigint | NOT NULL | CHECK >= 0 |
| perk_discount_taka, coupon_discount_taka, token_discount_taka, wallet_used_taka, entitlement_discount_taka, loyalty_discount_taka | bigint | NOT NULL | each CHECK >= 0, default 0; `loyalty_discount_taka` = the usage tier discount (FR-PAY-12, CR-09) |
| dues_added_taka | bigint | NOT NULL | default 0, CHECK >= 0; open `patient_dues` of this person added to this checkout (FR-PAY-11, CR-08); never discounted |
| tokens_spent | bigint | NOT NULL | default 0; tokens taken from lots; CHECK (tokens_spent = token_discount_taka x tokens_per_taka_snapshot) (redeem rounds DOWN to whole taka, only the tokens needed are spent) |
| tokens_per_taka_snapshot | integer | NULL | `tokens.per_taka` at quote; CHECK (token_discount_taka = 0 OR tokens_per_taka_snapshot > 0) |
| loyalty_tier_id | uuid | NULL | FK loyalty_tiers RESTRICT; the tier that gave the discount |
| total_taka | bigint | NOT NULL | CHECK (total_taka = subtotal_taka + dues_added_taka - perk_discount_taka - coupon_discount_taka - token_discount_taka - entitlement_discount_taka - loyalty_discount_taka - wallet_used_taka AND total_taka >= 0) |
| money_model | text | NOT NULL | CHECK IN ('platform_collects','pass_through') snapshot of FR-PAY-02 setting |
| discount_borne_by | text | NOT NULL | CHECK IN ('platform','shared') snapshot of `payments.discount_borne_by` (RT-29) |
| money_paid_taka | bigint | NOT NULL | default 0; cash + wallet actually paid; refunds per checkout never exceed it (RT-02) |
| refunded_taka | bigint | NOT NULL | default 0; CHECK (refunded_taka <= money_paid_taka); updated under a row lock by the refund Action |
| status | text | NOT NULL | CHECK IN ('open','awaiting_payment','paid','free','expired','cancelled','refunded','partially_refunded') |
| expires_at | timestamptz | NOT NULL | |
Indexes: (purpose_type, purpose_id) (Q: checkout of this booking); (person_id, created_at DESC).
Dues rule (CR-08): a booking checkout for a person with open `patient_dues` adds them to `dues_added_taka` and cannot reach 'paid' or 'free' unless they are paid in the same checkout (ASSUMPTION). Discounts never reduce a due. A 'fee_difference' checkout is refunded together with its parent booking checkout, in the same fraction.

### `checkout_lines` · FHIR: ChargeItem · Sensitive: M · Retention: checkouts
Columns: checkout_id uuid NOT NULL FK checkouts CASCADE, kind text NOT NULL CHECK IN ('doctor_service','platform_fee','service_item','package','plan','perk_discount','coupon_discount','token_discount','entitlement','wallet','loyalty_discount','due','fee_difference'), description text NOT NULL, amount_taka bigint NOT NULL (positive charge, negative discount), vat_class text NOT NULL CHECK IN ('exempt','taxable','none') (doctor service and platform fee on separate lines, R4), payee_type text NULL CHECK IN ('doctor','partner','platform'), payee_id uuid NULL. Index (checkout_id).

### `payments` · FHIR: PaymentNotice · Sensitive: M · Retention: `retention.finance.years`
FR-PAY-01, 09. Columns: checkout_id uuid NOT NULL FK checkouts RESTRICT, amount_taka bigint NOT NULL CHECK (amount_taka > 0), currency char(3) NOT NULL CHECK (currency = 'BDT'), gateway text NOT NULL CHECK IN ('sslcommerz'), method text NULL (card, bKash, Nagad ... as the gateway reports it). Wallet use and free checkouts are NEVER `payments` rows: wallet money moves only in the ledger and in `checkouts.wallet_used_taka`, so reconciliation sees gateway payments only (RT-45). late_after_hold boolean NOT NULL default false (RT-09), tran_id text NOT NULL UNIQUE (our id sent to the gateway), gateway_val_id text NULL, gateway_bank_tran_id text NULL, card_brand text NULL, status text NOT NULL CHECK IN ('initiated','pending','paid','failed','cancelled','expired','refunded','partially_refunded'), paid_at timestamptz NULL, validated_at timestamptz NULL, gateway_fee_taka bigint NULL, journal_entry_id uuid NULL FK journal_entries, hold_note text NULL CHECK (char_length(hold_note) BETWEEN 10 AND 500) (why a person released or refused a held payment; personal data, emptied at erasure). No card numbers are ever stored (hosted checkout). Indexes: (checkout_id); (status, created_at) WHERE status IN ('initiated','pending') (Q: timeout job).

### `payment_events` · Sensitive: M · Retention: payments · APPEND-ONLY
Columns: payment_id uuid NULL FK payments RESTRICT (NULL if the IPN cannot be matched), source text NOT NULL CHECK IN ('ipn','return_url','validation','status_query','refund_api'), payload jsonb NOT NULL (gateway fields; no card data), signature_ok boolean NULL, received_at timestamptz NOT NULL. Index (payment_id, received_at).

### `refunds` · FHIR: PaymentReconciliation (negative) · Sensitive: M · Retention: `retention.finance.years`
FR-PAY-03, lead RT-02. A refund is a NEW ledger entry with its own amounts (posting rows 6 to 9); several partial refunds per checkout are allowed. Columns: checkout_id uuid NOT NULL FK checkouts RESTRICT, payment_id uuid NULL FK payments RESTRICT (NULL when only wallet money comes back), amount_taka bigint NOT NULL CHECK (amount_taka > 0) (money back), cash_taka, wallet_taka bigint NOT NULL CHECK >= 0, CHECK (cash_taka + wallet_taka = amount_taka), fraction_bp integer NOT NULL CHECK (fraction_bp BETWEEN 1 AND 10000) (amount / money paid), coupon_released_taka, token_released_taka, doctor_clawback_taka, platform_part_taka bigint NOT NULL CHECK >= 0, clawback_account text NULL CHECK IN ('pending','available'), destination text NOT NULL CHECK IN ('original_method','wallet'), reason_code text NOT NULL CHECK IN ('doctor_no_show','patient_cancel','reschedule_rule','call_not_enough','fee_difference','instant_queue_timeout','hold_expired_paid','consent_refused','unable_to_complete','complaint','admin') ('fee_difference' = a pass to a cheaper doctor: destination always 'wallet', no fraction clawback, amount = list fee difference, never more than the money paid on the checkout, posting row 18e, CR-08; 'consent_refused' = the patient refused the per-consult consent before the call started, full refund, lead RT-03; 'unable_to_complete' = the consult was closed with close_kind 'unable_to_complete', share from `refunds.not_enough_service_bp`, RT-24), rule_snapshot jsonb NOT NULL, status text NOT NULL CHECK IN ('requested','approved','initiated','succeeded','failed','rejected'), requested_by uuid NULL (NULL = system rule), approved_by uuid NULL, gateway_refund_ref text NULL, journal_entry_id uuid NULL FK journal_entries, completed_at timestamptz NULL. The refund Action locks the checkout row, checks `refunded_taka + amount_taka <= money_paid_taka`, and posts the entry in the same transaction. Money goes back cash first (up to the cash paid), then wallet, unless `refunds.destination` = wallet. Above `money.two_person_threshold_taka` a second FIN or ADM user approves. Index (status) WHERE status IN ('requested','approved','initiated'); (checkout_id).

### `patient_dues` · Sensitive: M · Retention: `retention.finance.years`
FR-PAY-11, CR-08. A fee difference the patient chose to keep as a due after a pass to a dearer doctor. Columns: person_id uuid NOT NULL FK persons RESTRICT (the patient of the consult), payer_user_id uuid NOT NULL FK users RESTRICT (who paid the booking), booking_intervention_id uuid NOT NULL FK booking_interventions RESTRICT UNIQUE, booking_id uuid NOT NULL FK bookings RESTRICT, amount_taka bigint NOT NULL CHECK (amount_taka > 0), status text NOT NULL CHECK IN ('open','paid','waived'), raised_entry_id uuid NOT NULL FK journal_entries (posting row 18b), paid_checkout_id uuid NULL FK checkouts RESTRICT, settled_entry_id uuid NULL FK journal_entries (row 18c or 18d), waived_by uuid NULL FK users, waive_reason text NULL, CHECK (status <> 'paid' OR paid_checkout_id IS NOT NULL), CHECK (status <> 'waived' OR (waived_by IS NOT NULL AND char_length(waive_reason) >= 5)). The sum of open dues per person may not pass `dues.max_open_taka` (checked under a row lock on the person at the pass). Indexes: (person_id) WHERE status = 'open' (Q: open dues at the next booking's quote); (status, created_at) (Q: finance dues list).

### `invoices` · FHIR: Invoice · Sensitive: M · Retention: `retention.finance.years`
FR-PAY-05, lead decision G17: a **receipt** for every paid payment (any purpose); an **invoice** in addition for packages, plans and service orders (checkout purpose IN ('package','plan','service_order')); a **credit note** for every refund. Number series per kind and year (`RCT-`, `INV-`, `CRN-`). Columns: number text NOT NULL UNIQUE (gap-free per kind and year through a counter row locked at issue), kind text NOT NULL CHECK IN ('invoice','receipt','credit_note'), checkout_id uuid NOT NULL FK checkouts RESTRICT, payment_id uuid NULL FK payments, refund_id uuid NULL FK refunds, person_id uuid NOT NULL FK persons, total_taka bigint NOT NULL, issued_at timestamptz NOT NULL, pdf_file_id uuid NULL FK files. UNIQUE (payment_id, kind) WHERE kind IN ('receipt','invoice') (one receipt and at most one invoice per payment); UNIQUE (refund_id) WHERE kind = 'credit_note'; CHECK (kind <> 'credit_note' OR refund_id IS NOT NULL). Index (person_id, issued_at DESC).

### `invoice_lines` · Sensitive: M · Retention: invoices
Columns: invoice_id uuid NOT NULL FK invoices CASCADE, description text NOT NULL, amount_taka bigint NOT NULL, vat_class text NOT NULL, sort smallint NOT NULL.

### `ledger_accounts` · Sensitive: M · Retention: never deleted
| Column | Type | Null | Notes |
|---|---|---|---|
| book | text | NOT NULL | CHECK IN ('money_bdt','reward_tokens') |
| code | text | NOT NULL | from the chart of accounts below (seeded; finance cannot add codes without a migration) |
| name | text | NOT NULL | |
| type | text | NOT NULL | CHECK IN ('asset','liability','equity','revenue','expense') |
| owner_type | text | NULL | CHECK IN ('user','doctor','partner') for sub-ledgers (one account per wallet, doctor, partner) |
| owner_id | uuid | NULL | |
| is_active | boolean | NOT NULL | |
Constraints: UNIQUE NULLS NOT DISTINCT (book, code, owner_type, owner_id).

Chart of accounts (lead RT-01). Sub-ledger = one account row per owner.
| Code | Name | Type | Sub-ledger | Note |
|---|---|---|---|---|
| `1000-bank` | Company bank account | asset | - | gateway settlements in, payouts out |
| `1100-gateway-clearing` | Gateway clearing | asset | - | money the patient paid that SSLCommerz has not settled yet; refunds through the gateway reduce it |
| `1200-patient-dues-receivable` | Fee differences the patient still owes | asset | user | raised by a dearer pass kept as a due; cleared by the next booking's checkout or a waiver (CR-08) |
| `2100-doctor-payable-pending` | Doctor earnings on hold | liability | doctor | until the consult closes + `payouts.earnings_hold_days` |
| `2110-doctor-payable-available` | Doctor earnings available | liability | doctor | MAY GO NEGATIVE after a clawback (shown to the doctor as "owed back"); netted by the next releases; no withdrawal while below the minimum (RT-02) |
| `2120-doctor-payable-in-payout` | Approved withdrawals not yet paid | liability | doctor | |
| `2200-patient-wallet` | Patient wallet | liability | user | |
| `2300-partner-payable` | Partner payable | liability | partner | |
| `2400-token-liability` | Value of unspent reward tokens | liability | - | NOT posted while a token is worth less than 1 taka (CR-09, Concern C-22): the outstanding value is a report figure, floor(open tokens / `tokens.per_taka`); kept in the chart for an accrual if the accountant asks |
| `4100-platform-fee-revenue` | Platform fee / service charge | revenue | - | |
| `4110-consult-revenue` | Consult revenue | revenue | - | platform_collects: gross in, doctor share moved out at the split |
| `4120-no-show-fee-revenue` | No-show fee kept by the platform | revenue | - | used only if the company sets a platform no-show fee |
| `4130-token-breakage` | Expired tokens | revenue | - | not posted while 2400 is not posted (C-22); expiry shows in the token book only |
| `4140-service-commission` | Partner service commission | revenue | - | |
| `5100-perk-discount-expense` | Perk, loyalty tier and entitlement discounts | expense | - | loyalty tier discount added (CR-09) |
| `5105-coupon-promo-expense` | Coupons and promotions | expense | - | |
| `5110-gateway-fee-expense` | Gateway fees | expense | - | posted at settlement (RT-28) |
| `5120-fee-difference-expense` | Fee differences waived | expense | - | only when finance or admin waives a due (CR-08); the patient pays a dearer pass otherwise |
| `5130-token-reward-expense` | Value of tokens redeemed | expense | - | posted at redeem in whole taka (CR-09, C-22); grants and expiry are token-book only |
| `T1000-tokens-issued` | Tokens issued | token book | - | |
| `T2000-user-tokens` | User tokens | token book | user | |
| `T3000-tokens-redeemed` | Tokens redeemed | token book | - | |
| `T3100-tokens-expired` | Tokens expired | token book | - | |
VAT is not posted in this build (sample data); `checkout_lines.vat_class` keeps doctor service and platform fee apart so a VAT account can be added later (R4).

### `journal_entries` · Sensitive: M · Retention: never deleted while finance retention runs · APPEND-ONLY
| Column | Type | Null | Notes |
|---|---|---|---|
| book | text | NOT NULL | CHECK IN ('money_bdt','reward_tokens') |
| seq | bigint | NOT NULL | GENERATED ALWAYS AS IDENTITY, UNIQUE (human entry number) |
| kind | text | NOT NULL | CHECK IN ('checkout_settled','fee_split','earnings_released','gateway_settlement','refund','wallet_topup','service_order','fee_difference','due_settled','due_waived','no_show_fee','payout_approved','payout_paid','payout_failed','token_earn','token_expire','invite_reward','correction') |
| business_ref | uuid | NULL | ties entries of one business event (token redemption = 2 entries) |
| source_type, source_id | text, uuid | NOT NULL | payment, refund, payout item, checkout |
| occurred_at | timestamptz | NOT NULL | |
| memo | text | NULL | |
| reverses_entry_id | uuid | NULL | FK journal_entries RESTRICT; UNIQUE WHERE NOT NULL; only for kind 'correction' by finance (CHECK (reverses_entry_id IS NULL OR kind = 'correction')); refunds never use it (RT-02) |
| created_by | uuid | NULL | NULL = system |
Indexes: (source_type, source_id); (occurred_at).

### `journal_lines` · Sensitive: M · Retention: journal_entries · APPEND-ONLY
Columns: entry_id uuid NOT NULL FK journal_entries RESTRICT, account_id uuid NOT NULL FK ledger_accounts RESTRICT, debit_amount bigint NOT NULL default 0 CHECK (debit_amount >= 0), credit_amount bigint NOT NULL default 0 CHECK (credit_amount >= 0), CHECK ((debit_amount > 0) <> (credit_amount > 0)) (exactly one side). Unit = the book's unit (whole taka or whole tokens).
Balance rule: a `CONSTRAINT TRIGGER ... DEFERRABLE INITIALLY DEFERRED` checks at commit that, per entry, sum(debit) = sum(credit) and every line's account is in the entry's book. App role has no UPDATE/DELETE.
Indexes: (account_id, entry_id) (Q: account statement, doctor earnings history); (entry_id).

### `ledger_balances` · Sensitive: M · Retention: ledger_accounts
Columns: account_id uuid NOT NULL PRIMARY KEY FK ledger_accounts RESTRICT (no `id`), balance bigint NOT NULL (signed, positive on the account's normal side), last_entry_id uuid NOT NULL, updated_at. Updated in the same transaction as the lines by `LedgerPoster` (rows locked in account-id order to avoid deadlocks); a nightly job recomputes from lines and alerts on any difference. Wallet balance (FR-PAY-04) = the user's `2200` account; doctor available balance (FR-PAY-10) = the doctor's `2110` account, which may be negative (RT-02); a trigger refuses a negative balance on every other account except `1100` during refunds before settlement.

### Posting rules (balanced; lead RT-01, RT-02; RT-28, RT-29)

Rules:
1. Each numbered row is ONE journal entry; debit total = credit total (shown in the last column).
2. Example basket: consult fee 500, platform fee 7.5% = 38 (`MoneyHelper.split`, half up of 37.5), coupon 50, tokens BDT 20 (2,400 tokens at 120 per taka, CR-09), wallet 30, card 400. Money paid = card + wallet = 430. Model platform_collects, discount borne by the platform, unless the row says otherwise.
3. Discount bearer (`payments.discount_borne_by`): `platform` (default) = the doctor share is computed on the list fee, so doctors are never surprised; `shared` = on the fee after discounts (coupon, perk, token, entitlement; wallet is payment, not discount).
4. The fee split posts in the same transaction as the settlement when the booking is confirmed; a late payment that cannot get its slot (RT-09) is settled without a split and refunded in full.
5. A refund refunds a FRACTION f = money back / money paid of the whole checkout: doctor share, coupon and token value come back in the same fraction (each part rounded half up by `MoneyHelper`); the platform line takes the rounding remainder so the entry balances. The coupon itself is usable again only when f = 100% and it is still valid. Tokens come back as a new lot.
6. Gateway fee on refunds (`payments.gateway_fee_on_refund`, default `platform_bears`): the patient gets the full refund amount; whatever fee the gateway keeps shows up in the settlement (row 5).

| # | Event | Debit | Credit | Balance |
|---|---|---|---|---|
| 1 | Checkout settled (payment validated) | 1100 gateway clearing 400; 2200 wallet (user) 30; 5105 coupon promo 50; 5130 token reward expense 20 | 4110 consult revenue 500 | 500 = 500 |
| 1t | same `business_ref`, token book | T2000 user tokens (user) 2,400 | T3000 tokens redeemed 2,400 | 2,400 = 2,400 |
| 2 | Fee split, discount borne by platform | 4110 consult revenue 462 | 2100 doctor pending (doctor) 462 | 462 = 462 |
| 2s | Fee split, discount `shared`: base 500 - 70 = 430, split(430, 750) = fee 32, doctor 398 | 4110 consult revenue 398 | 2100 doctor pending 398 | 398 = 398 |
| 3 | pass_through model: doctor fee 500 + service charge 38 = 538; same discounts, card 438 | 1100 gateway clearing 438; 2200 wallet 30; 5105 coupon promo 50; 5130 token reward expense 20 | 2100 doctor pending 500; 4100 platform fee revenue 38 | 538 = 538 |
| 4 | Earnings released (consult closed + `payouts.earnings_hold_days`; EarningsReleaseJob, unique per consult) | 2100 doctor pending 462 | 2110 doctor available 462 | 462 = 462 |
| 5 | Gateway settlement: SSLCommerz pays 400 less fee 9 | 1000 bank 391; 5110 gateway fee 9 | 1100 gateway clearing 400 | 400 = 400 |
| 6 | Full refund, doctor no-show (f = 100%), earning still pending | 2100 doctor pending 462 (clawback); 4110 consult revenue 38 | 1100 gateway clearing 400; 2200 wallet 30; 5105 coupon promo 50; 5130 token reward expense 20 | 500 = 500 |
| 6t | token book: 2,400 tokens re-issued as a new lot | T1000 tokens issued 2,400 | T2000 user tokens 2,400 | 2,400 = 2,400 |
| 7 | Partial refund, late cancel: 50% of money paid = 215 back (f = 215 / 430), earning already available | 2110 doctor available 231 (round(462 x f)); 4110 consult revenue 19 (remainder) | 1100 gateway clearing 215 (cash first); 5105 coupon promo 25; 5130 token reward expense 10 | 250 = 250 |
| 7t | token book: 1,200 tokens re-issued (BDT 10 x 120) | T1000 tokens issued 1,200 | T2000 user tokens 1,200 | 1,200 = 1,200 |
| 8 | Same as 7 after the doctor was already paid out: the clawback line is the same; 2110 goes to -231 ("owed back"); row 4 releases later net it; no withdrawal until available >= minimum | (as row 7) | (as row 7) | 250 = 250 |
| 9 | Late valid payment, slot already gone (RT-09, reason `hold_expired_paid`): row 1 posted, no split, then full refund | 4110 consult revenue 500 | 1100 gateway clearing 400; 2200 wallet 30; 5105 coupon promo 50; 5130 token reward expense 20 | 500 = 500 |
| 10 | Withdrawal approved 3,000 (RT-10) | 2110 doctor available 3,000 | 2120 doctor in payout 3,000 | 3,000 = 3,000 |
| 11 | Withdrawal paid in a payout batch | 2120 doctor in payout 3,000 | 1000 bank 3,000 | 3,000 = 3,000 |
| 12 | Payout item failed (bank refused) | 2120 doctor in payout 3,000 | 2110 doctor available 3,000 | 3,000 = 3,000 |
| 13 | Tokens earned on a paid purchase: card 400 paid, no rule matches, `tokens.default_earn_per_taka` 1 = 400 tokens | no money entry (C-22) | | |
| 13t | token book | T1000 tokens issued 400 | T2000 user tokens (user) 400 | 400 = 400 |
| 14 | Lot of 600 tokens expired | no money entry (C-22) | | |
| 14t | token book | T2000 user tokens 600 | T3100 tokens expired 600 | 600 = 600 |
| 15 | Invite reward 6,000 tokens (invitee's first paid purchase, CR-04) | token book only, as 13t: T1000 6,000 | T2000 (inviter) 6,000 | 6,000 = 6,000 |
| 16 | Wallet top-up 200 by card | 1100 gateway clearing 200 | 2200 wallet (user) 200 | 200 = 200 |
| 17 | Partner service order 1,000, commission 10% | 1100 gateway clearing 1,000 | 2300 partner payable 900; 4140 service commission 100 | 1,000 = 1,000 |
| 18a | Pass to a DEARER doctor (CR-08): A fee 500 (share 462) to B fee 600 (share 555 = 600 - split fee 45); difference 100; the patient agreed; wallet 40 first, card 60 for the rest (a 'fee_difference' checkout) | 2100 pending (A) 462; 2200 wallet (user) 40; 1100 gateway clearing 60 | 2100 pending (B) 555; 4110 consult revenue 7 (platform fee 45 - 38) | 562 = 562 |
| 18b | Same pass, no wallet and no payment: kept as a due (`patient_dues` row) | 2100 pending (A) 462; 1200 dues receivable (user) 100 | 2100 pending (B) 555; 4110 consult revenue 7 | 562 = 562 |
| 18c | The due is paid inside the next booking's checkout (its other lines post as row 1) | 1100 gateway clearing 100 | 1200 dues receivable (user) 100 | 100 = 100 |
| 18d | The due is waived by finance or admin with a reason | 5120 fee difference expense 100 | 1200 dues receivable (user) 100 | 100 = 100 |
| 18e | Pass to a CHEAPER doctor (CR-08): A fee 500 (share 462) to C fee 400 (share 370 = 400 - split fee 30); difference 100 into the wallet (`refunds` row, reason `fee_difference`) | 2100 pending (A) 462; 4110 consult revenue 8 (platform fee 38 - 30) | 2100 pending (C) 370; 2200 wallet (user) 100 | 470 = 470 |
| 19 | Patient no-show, fee kept (`noshow.patient_fee_kept_bp` 10000) | no entry; the doctor share releases as row 4 | | |
The 7.5% of BDT 499 example of FR-PAY-08 gives 37 (37.425 rounded half up).
Rows 18a to 18e use the platform_collects model and the list fees (ASSUMPTION: the difference is the list fee difference; discounts of the first checkout are not re-applied). In pass_through the platform part posts to 4100 instead of 4110. If the target doctor's share is computed under `shared` discounts, the same lines carry the shared shares.

### `withdrawal_requests` · Sensitive: M · Retention: `retention.finance.years`
FR-PAY-10, lead RT-10, RT-53. The ONLY way a doctor is paid. Columns: doctor_id uuid NOT NULL FK doctors RESTRICT, amount_taka bigint NOT NULL CHECK (amount_taka > 0), available_at_request_taka bigint NOT NULL, minimum_taka_snapshot bigint NOT NULL, CHECK (available_at_request_taka >= minimum_taka_snapshot AND amount_taka <= available_at_request_taka) (the AVAILABLE BALANCE must reach the minimum; the amount may be any part of it), status text NOT NULL CHECK IN ('requested','approved','in_payout','paid','failed','rejected','cancelled'), decided_by uuid NULL, decided_at timestamptz NULL, reject_reason text NULL, approval_entry_id uuid NULL FK journal_entries (posting row 10), payout_item_id uuid NULL FK payout_items. Re-check at approval: the Action locks the doctor's `2110` balance row (`FOR UPDATE`), re-reads available (a clawback may have lowered it), refuses if available < minimum or amount > available, then posts row 10 so the same money cannot be requested twice. Bank details changed less than `payouts.bank_change_cooloff_hours` ago block approval. UNIQUE (doctor_id) WHERE status IN ('requested','approved','in_payout') (one open request per doctor). Index (status, created_at).

### `payout_runs` · Sensitive: M · Retention: `retention.finance.years`
FR-PAY-07, lead RT-10: a payout run is a BATCH of approved withdrawal requests, nothing else; no job computes balances and pays everyone. Finance builds it from requests in status 'approved' (on the `payouts.schedule` day or by hand). `payouts.schedule` only reminds finance when a batch is due; it computes nothing. Columns: scheduled_for date NOT NULL (the reminder day the batch answers), status text NOT NULL CHECK IN ('draft','approved','paid','cancelled'), created_by uuid NOT NULL, approved_by uuid NULL, CHECK (approved_by IS NULL OR approved_by <> created_by) (two people), paid_at timestamptz NULL, total_taka bigint NOT NULL CHECK >= 0.

### `payout_items` · Sensitive: M · Retention: payout_runs
Columns: payout_run_id uuid NOT NULL FK payout_runs RESTRICT, withdrawal_request_id uuid NOT NULL FK withdrawal_requests RESTRICT UNIQUE, doctor_id uuid NOT NULL FK doctors RESTRICT, amount_taka bigint NOT NULL CHECK (amount_taka > 0) (= the request amount), method text NOT NULL CHECK IN ('bank','mfs'), reference text NULL, status text NOT NULL CHECK IN ('pending','paid','failed'), journal_entry_id uuid NULL FK journal_entries. UNIQUE (payout_run_id, doctor_id).

### `settlement_imports` · Sensitive: M · Retention: `retention.finance.years`
FR-PAY-06. Columns: gateway text NOT NULL, period_start, period_end date NOT NULL, file_id uuid NOT NULL FK files, imported_by uuid NOT NULL, row_count integer NOT NULL, matched_count, mismatch_count integer NOT NULL.

### `settlement_rows` · Sensitive: M · Retention: settlement_imports
Columns: import_id uuid NOT NULL FK settlement_imports CASCADE, tran_id text NOT NULL, amount_taka bigint NOT NULL, fee_taka bigint NOT NULL, settled_on date NULL, payment_id uuid NULL FK payments, journal_entry_id uuid NULL FK journal_entries (posting row 5: bank net + gateway fee, RT-28), match_status text NOT NULL CHECK IN ('matched','amount_mismatch','missing_payment','missing_in_gateway','duplicate'), resolved_by uuid NULL, resolution_note text NULL. Index (match_status) WHERE match_status <> 'matched' (Q: recon queue); (tran_id).

## 10. Module M09 Notifications, trust and support

```mermaid
erDiagram
  notification_templates ||--o{ notifications : renders
  users ||--o{ notifications : receives
  users ||--o{ scheduled_notifications : due
  scheduled_notifications ||--o| notifications : becomes
  notifications ||--o{ message_logs : delivered_as
  persons ||--o{ complaints : raises
  complaints ||--o{ complaint_events : moves
  users ||--o{ support_threads : opens
  support_threads ||--o{ support_messages : has
  support_tasks }o--o| bookings : about
  consults ||--o{ reviews : reviewed_in
  rule_sets ||--o{ helplines : lists
  rule_sets ||--o{ hospitals : lists
  rule_sets ||--o{ danger_signs : lists
  areas ||--o{ hospitals : located_in
```

### `notification_templates` · Sensitive: - · Retention: never deleted (sent rows pin the version)
FR-NTF-03. Columns: key text NOT NULL ('booking.confirmed','call.incoming','rx.signed','reminder.medicine','otp.code' ...), channel text NOT NULL CHECK IN ('push','sms','email','in_app'), locale text NOT NULL CHECK IN ('bn','en'), version integer NOT NULL, title text NULL, body text NOT NULL (placeholders `{{doctor_name}}`), status text NOT NULL CHECK IN ('draft','published','retired'), edited_by uuid NOT NULL. UNIQUE (key, channel, locale, version); UNIQUE (key, channel, locale) WHERE status = 'published'. Editable by content editor: templates never carry health data placeholders that the editor can see filled.

### `notifications` · FHIR: Communication · Sensitive: S (body may name a doctor or a medicine) · Retention: `retention.notifications.days` · PARTITIONED monthly on `created_at`
FR-NTF-01, 02. Columns: created_at (PK with id), user_id uuid NOT NULL, person_id uuid NULL (about whom), template_key text NOT NULL, template_version integer NOT NULL, channels text[] NOT NULL, title text NULL, body_enc text NOT NULL, data jsonb NOT NULL (deep link: type + id only), push_status text NULL CHECK IN ('queued','sent','failed','skipped'), read_at timestamptz NULL. Index (user_id, created_at DESC) (Q: notification centre list); (user_id) WHERE read_at IS NULL (Q: unread badge).

### `scheduled_notifications` · Sensitive: S · Retention: 30 days after fire
FR-BKG-06, FR-RX-10, lead decision G7 (snooze). Columns: user_id uuid NOT NULL FK users CASCADE, template_key text NOT NULL, ref_type text NOT NULL, ref_id uuid NOT NULL, fire_at timestamptz NOT NULL, status text NOT NULL CHECK IN ('pending','sent','snoozed','taken','cancelled','failed'), snooze_count smallint NOT NULL default 0 CHECK (snooze_count <= 10), snoozed_from_id uuid NULL FK scheduled_notifications (a snooze creates a new row at now + setting `reminders.snooze_minutes`), notification_id uuid NULL. UNIQUE (ref_type, ref_id, template_key, fire_at). Index (fire_at) WHERE status = 'pending' (Q: dispatch job every minute).

### `message_logs` · Sensitive: P (OTP body) · Retention: `retention.message_logs.days` · PARTITIONED monthly on `created_at`
SMS log screen (K6, FR-ACC-01) and email log (FR-NTF-03). Columns: created_at (PK with id), channel text NOT NULL CHECK IN ('sms','email'), to_hash bytea NOT NULL, to_masked text NOT NULL ('01XXXXXX789'), template_key text NOT NULL, body_enc text NOT NULL, provider text NOT NULL CHECK IN ('log_only','mail_catcher','sms_gateway','smtp'), status text NOT NULL CHECK IN ('logged','sent','failed'), provider_ref text NULL. Index (to_hash, created_at DESC) (Q: support looks up what was sent to a number). OTP bodies are viewable on the log screen only in sample mode.

### `complaints` · FHIR: Task (grievance) · Sensitive: S · Retention: `retention.complaints.years`
FR-NTF-04 (BMDC 7.5). Columns: number text NOT NULL UNIQUE (`CMP-2026-000012`), person_id uuid NULL FK persons, raised_by uuid NOT NULL FK users, category text NOT NULL CHECK IN ('doctor_conduct','no_show','payment','refund','technical','privacy','prescription','other'), consult_id uuid NULL FK consults, booking_id uuid NULL FK bookings, description_enc text NOT NULL, status text NOT NULL CHECK IN ('open','acknowledged','investigating','resolved','closed','escalated'), assigned_to uuid NULL FK users SET NULL, due_at timestamptz NOT NULL (SLA setting), resolution_enc text NULL, closed_at timestamptz NULL. Index (status, due_at) (Q: ops queue); (raised_by, created_at DESC) (Q: my complaints).

### `complaint_events` · Sensitive: S · Retention: complaints · APPEND-ONLY
Columns: complaint_id uuid NOT NULL FK complaints CASCADE, from_status, to_status text, note_enc text NULL, by_user_id uuid NOT NULL, visible_to_patient boolean NOT NULL, at timestamptz NOT NULL.

### `support_threads` · Sensitive: S · Retention: `retention.support.years`
FR-NTF-05. Columns: user_id uuid NOT NULL FK users, person_id uuid NULL FK persons, kind text NOT NULL CHECK IN ('chat','call_back'), subject text NULL, preferred_call_at timestamptz NULL, status text NOT NULL CHECK IN ('open','waiting_user','closed'), assigned_to uuid NULL FK users SET NULL, closed_at timestamptz NULL. Index (status, created_at) (Q: support inbox).

### `support_messages` · Sensitive: S · Retention: support threads · APPEND-ONLY
Columns: thread_id uuid NOT NULL FK support_threads CASCADE, sender_user_id uuid NOT NULL, sender_side text NOT NULL CHECK IN ('user','staff'), body_enc text NULL, file_id uuid NULL FK files, sent_at timestamptz NOT NULL. Index (thread_id, sent_at).

### `support_tasks` · FHIR: Task · Sensitive: S · Retention: `retention.support.years`
Care calls after a doctor emergency action (FR-DPT-09) and call-backs after drops (FR-CALL-04). Columns: kind text NOT NULL CHECK IN ('care_call','call_back','refund_follow_up','data_request_follow_up'), booking_id uuid NULL FK bookings, consult_id uuid NULL FK consults, person_id uuid NOT NULL FK persons, status text NOT NULL CHECK IN ('open','in_progress','done','unreachable','cancelled'), assigned_to uuid NULL, due_at timestamptz NOT NULL, outcome_note_enc text NULL. Index (status, due_at).

### `reviews` · Sensitive: P · Retention: `retention.reviews.years`
FR-NTF-06, DR-17. Columns: consult_id uuid NOT NULL FK consults RESTRICT, author_user_id uuid NOT NULL FK users, author_side text NOT NULL CHECK IN ('patient','doctor'), rating smallint NULL CHECK (rating BETWEEN 1 AND 5), CHECK (author_side = 'patient' OR rating IS NULL), comment text NULL, status text NOT NULL CHECK IN ('pending','approved','rejected'), moderated_by uuid NULL, moderated_at timestamptz NULL, reject_reason text NULL. UNIQUE (consult_id, author_side). Public display also needs the setting `reviews.ratings_enabled` = on; the same single switch decides whether ratings show in the doctor's own performance view (lead decision G14). Indexes: (status, created_at) WHERE status = 'pending' (Q: approval queue); doctor rating average comes from `doctor_daily_stats`.

### `helplines` (rule data) · Sensitive: - · Retention: never deleted
FR-NTF-07. Entries of a rule set of kind `helplines`. Columns: rule_set_id uuid NOT NULL FK rule_sets RESTRICT, name_en, name_bn text NOT NULL, number text NOT NULL, scope text NOT NULL CHECK IN ('national','district','upazila'), area_id uuid NULL FK areas, available text NULL ('24/7'), sort smallint NOT NULL.

### `hospitals` (rule data) · FHIR: Location + Organization · Sensitive: - · Retention: never deleted
FR-NTF-08, A15. Columns: rule_set_id uuid NOT NULL FK rule_sets RESTRICT, upazila_id uuid NOT NULL FK areas, name_en, name_bn text NOT NULL, kind text NOT NULL CHECK IN ('upazila_health_complex','district_hospital','medical_college','private','clinic'), phone text NULL, address text NULL, has_emergency boolean NOT NULL, lat, lng numeric(9,6) NULL, partner_id uuid NULL FK partners, sort smallint NOT NULL. Index (rule_set_id, upazila_id, sort) (Q: emergency screen list for the patient's upazila).

### `danger_signs` (rule data) · Sensitive: - · Retention: never deleted
FR-BKG-11, BR-10, FR-AIP-05. Columns: rule_set_id uuid NOT NULL FK rule_sets RESTRICT, code text NOT NULL, label_bn, label_en text NOT NULL, applies_to text NOT NULL CHECK IN ('all','child','adult','pregnancy','elderly'), ai_trigger_phrases_bn text[] NOT NULL default '{}', ai_trigger_phrases_en text[] NOT NULL default '{}', action text NOT NULL CHECK IN ('emergency_first','duty_doctor_now'), sort smallint NOT NULL. UNIQUE (rule_set_id, code).

## 11. Module M10 Doctor portal

```mermaid
erDiagram
  doctors ||--o{ doctor_templates : keeps
  doctors ||--o{ doctor_favourites : keeps
  medicines ||--o{ doctor_favourites : in
  persons ||--o{ doctor_chats : asks
  doctor_chats ||--o{ doctor_chat_messages : has
  consults ||--o{ consult_notes : documents
  bookings ||--o{ booking_interventions : changed_by
  doctors ||--o{ doctor_daily_stats : measured
```

### `doctor_templates` · Sensitive: - · Retention: doctors
FR-DPT-04. Columns: doctor_id uuid NOT NULL FK doctors CASCADE, kind text NOT NULL CHECK IN ('prescription','advice','test_set','note'), name text NOT NULL, body jsonb NOT NULL, use_count integer NOT NULL default 0. UNIQUE (doctor_id, kind, name).

### `doctor_favourites` · Sensitive: - · Retention: doctors
Columns: doctor_id uuid NOT NULL FK doctors CASCADE, medicine_id uuid NOT NULL FK medicines RESTRICT, default_dose text NULL, default_timing_kind text NULL (same CHECK as prescription_items.timing_kind), default_timing_minutes smallint NULL, default_dose_marks text NULL ("1-0-1"; CR-14), default_duration_days smallint NULL, default_instructions_bn text NULL. UNIQUE (doctor_id, medicine_id).

### `doctor_chats` · FHIR: Communication (thread) · Sensitive: S · Retention: health records
FR-DPT-07, FR-AIP-06, FR-RX-12 (report follow-up in the free window), DR-14 (no open chat). Columns: person_id uuid NOT NULL FK persons RESTRICT, origin text NOT NULL CHECK IN ('ai_helper','report_followup','critical_alert'), consult_id uuid NULL FK consults (required for report_followup: CHECK (origin <> 'report_followup' OR consult_id IS NOT NULL)), status text NOT NULL CHECK IN ('awaiting_payment','waiting','assigned','answered','closed','expired') (a chat with a fee starts in `awaiting_payment` and moves to `waiting` when its checkout is paid, RT-47), assigned_doctor_id uuid NULL FK doctors, assigned_at, answered_at timestamptz NULL, sla_due_at timestamptz NOT NULL, ai_chat_session_id uuid NULL FK ai_chat_sessions, fee_taka bigint NOT NULL default 0 CHECK (fee_taka >= 0) (snapshot of setting `doctor_chat.fee_taka`, lead decision G6; may be 0; report follow-ups inside the free window are always 0), checkout_id uuid NULL FK checkouts (CHECK (fee_taka = 0 OR checkout_id IS NOT NULL)). Indexes: (status, sla_due_at) WHERE status IN ('waiting','assigned') (Q: doctor-reviewed chat inbox); (assigned_doctor_id, status).

### `doctor_chat_messages` · Sensitive: S · Retention: doctor_chats · APPEND-ONLY
Columns: chat_id uuid NOT NULL FK doctor_chats CASCADE, sender_side text NOT NULL CHECK IN ('patient','doctor','system'), sender_user_id uuid NULL, doctor_name_snapshot text NULL, bmdc_snapshot text NULL, CHECK (sender_side <> 'doctor' OR (doctor_name_snapshot IS NOT NULL AND bmdc_snapshot IS NOT NULL)) (reply in own name with BMDC no., BMDC 7.4), body_enc text NULL, file_id uuid NULL FK files, sent_at timestamptz NOT NULL. Index (chat_id, sent_at).

### `consult_notes` · FHIR: Composition (clinical note, SOAP) · Sensitive: S · Retention: health records
FR-DPT-03, FR-AID-04. Columns: consult_id uuid NOT NULL FK consults RESTRICT, version_no smallint NOT NULL, subjective_enc, objective_enc, assessment_enc, plan_enc text NULL, signed_at timestamptz NULL, signed_by_doctor_id uuid NULL FK doctors, ai_draft_id uuid NULL FK ai_drafts SET NULL, amend_reason text NULL CHECK (version_no = 1 OR amend_reason IS NOT NULL). UNIQUE (consult_id, version_no). Same immutability trigger as prescription versions.

### `booking_interventions` · Sensitive: S · Retention: health records
FR-DPT-09. Columns: booking_id uuid NOT NULL FK bookings RESTRICT, doctor_id uuid NOT NULL FK doctors, action text NOT NULL CHECK IN ('cancel','pass','reschedule'), reason text NOT NULL CHECK (char_length(reason) >= 5), new_doctor_id uuid NULL FK doctors, CHECK (action <> 'pass' OR new_doctor_id IS NOT NULL), new_slot_id uuid NULL FK slots, CHECK (action <> 'reschedule' OR new_slot_id IS NOT NULL), new_booking_id uuid NULL FK bookings, old_fee_taka, new_fee_taka bigint NULL CHECK >= 0 (list fees, pass only), fee_difference_taka bigint NULL (signed: new minus old; positive = dearer, CR-08), patient_decision text NULL CHECK IN ('not_needed','pending','accepted','declined','lapsed') (a dearer pass waits for the patient, FR-PAY-11; 'declined' and 'lapsed' fall back to the original doctor's cancel / reschedule path, ASSUMPTION), decision_due_at timestamptz NULL (now + `pass.decision_minutes`, never after the slot start), decided_at timestamptz NULL, settlement text NULL CHECK IN ('wallet','paid_now','due','wallet_and_paid','wallet_and_due','wallet_credit'), fee_difference_checkout_id uuid NULL FK checkouts, refund_id uuid NULL FK refunds (cheaper pass), patient_due_id uuid NULL FK patient_dues, CHECK (action <> 'pass' OR fee_difference_taka IS NOT NULL), notification_id uuid NULL, support_task_id uuid NOT NULL FK support_tasks. Index (booking_id); (patient_decision, decision_due_at) WHERE patient_decision = 'pending' (Q: lapse job).

### `doctor_daily_stats` · Sensitive: - · Retention: `retention.stats.years`
FR-DPT-06, FR-ADM-01. Columns: doctor_id uuid NOT NULL FK doctors CASCADE, day date NOT NULL, consults integer NOT NULL, avg_wait_s integer NULL, avg_duration_s integer NULL, no_shows integer NOT NULL, rating_count integer NOT NULL, rating_sum integer NOT NULL (average = sum / count, shown only if `reviews.ratings_enabled` is on, G14), earnings_taka bigint NOT NULL. PK (doctor_id, day) (no `id`).

## 12. Module M11 Admin, settings and rule data

```mermaid
erDiagram
  setting_definitions ||--o{ settings : "valued as"
  settings ||--o{ setting_changes : history
  rule_sets ||--o{ medicine_rules : kind_medicine
  rule_sets ||--o{ danger_signs : kind_danger
  rule_sets ||--o{ critical_value_rules : kind_critical
  rule_sets ||--o{ helplines : kind_helplines
  rule_sets ||--o{ hospitals : kind_hospitals
  areas ||--o{ areas : contains
  recordings ||--o{ recording_requests : requested
  consults ||--o{ quality_reviews : sampled
  cms_entries ||--o{ cms_entry_versions : versions
  incidents ||--o{ incident_events : moves
```

Brand (FR-ADM-09, CR-12): name, Bangla display name, logo and colour tokens are `settings` rows (`brand.*`, 08 section 2.1); the logo is a `files` row in `public-media`. `brand_version` = the number of `setting_changes` rows for `brand.*` keys; `GET /meta/app-config` returns it with an ETag, so apps refresh only when it moves. No extra table.

### `setting_definitions` · Sensitive: - · Retention: -
Columns: key text NOT NULL PRIMARY KEY (no `id`), group text NOT NULL, type text NOT NULL CHECK IN ('bool','int','money_taka','bp','text','text_list','enum','json','file','duration'), default_value jsonb NOT NULL, min_value, max_value jsonb NULL, allowed jsonb NULL, scope_types text[] NOT NULL (subset of {global,speciality,doctor,area,role}), edit_permission text NOT NULL (permission key), takes_effect text NOT NULL CHECK IN ('now','new_records'), is_sensitive boolean NOT NULL, description_en text NOT NULL. Seeded from `08-settings-rules.md`.

### `settings` · Sensitive: per definition · Retention: -
FR-ADM-02. Columns: key text NOT NULL FK setting_definitions RESTRICT, scope_type text NOT NULL CHECK IN ('global','speciality','doctor','area','role'), scope_id uuid NULL, CHECK ((scope_type = 'global') = (scope_id IS NULL)), value jsonb NOT NULL, version integer NOT NULL, updated_by uuid NOT NULL. UNIQUE NULLS NOT DISTINCT (key, scope_type, scope_id). Validation of `value` against the definition happens in `SettingsService` (types, range, allowed) and again by a check trigger for the money and bp types (non-negative integers).

### `setting_changes` · Sensitive: per definition · Retention: never deleted · APPEND-ONLY
Columns: key text NOT NULL, scope_type text NOT NULL, scope_id uuid NULL, old_value jsonb NULL, new_value jsonb NOT NULL, version integer NOT NULL, changed_by uuid NOT NULL, reason text NULL, effective_from timestamptz NOT NULL, changed_at timestamptz NOT NULL. Index (key, changed_at DESC). (Also mirrored in `audit_logs`.)

### `rule_sets` · FHIR: (knowledge artefact, PlanDefinition-like; not exported) · Sensitive: - · Retention: never deleted
FR-ADM-03. Columns: kind text NOT NULL CHECK IN ('medicine_rules','danger_signs','critical_values','helplines','hospitals','helper_topics','medicine_explanations'), version_no integer NOT NULL, status text NOT NULL CHECK IN ('draft','in_review','active','retired'), title text NOT NULL, change_note text NOT NULL, created_by uuid NOT NULL, reviewed_by uuid NULL, published_by uuid NULL, published_at timestamptz NULL, copied_from_id uuid NULL FK rule_sets, sample_mode boolean NOT NULL (copied from `system.sample_mode` at publish), CHECK (status NOT IN ('active','retired') OR sample_mode OR (reviewed_by IS NOT NULL AND reviewed_by <> created_by AND published_by <> created_by)) (lead RT-14: one person may write and publish ONLY in sample mode, and the version says so; real use needs a named medical lead plus a different reviewer). UNIQUE (kind, version_no); UNIQUE (kind) WHERE status = 'active' (exactly one active version per kind). Publishing flips the old active to 'retired' and the new to 'active' in one transaction; records pin the version id they used, so a new version applies to new prescriptions only (detail in 08 section 3).

### `areas` · FHIR: Location · Sensitive: - · Retention: -
FR-ADM-04, BR-14. Columns: parent_id uuid NULL FK areas RESTRICT, level text NOT NULL CHECK IN ('country','division','district','upazila','union'), code text NOT NULL UNIQUE (BBS geo code), name_en, name_bn text NOT NULL, in_coverage boolean NOT NULL default false, sort smallint NOT NULL. Index (parent_id); (level, in_coverage).

### `recording_requests` · FHIR: Task · Sensitive: S · Retention: `retention.recordings.years`
FR-ADM-05. Columns: recording_id uuid NOT NULL FK recordings RESTRICT, requested_by uuid NOT NULL FK users, requester_kind text NOT NULL CHECK IN ('patient','doctor','authority','internal'), reason text NOT NULL, status text NOT NULL CHECK IN ('requested','approved','rejected','delivered','closed'), approved_by uuid NULL, CHECK (approved_by IS NULL OR approved_by <> requested_by), decision_reason text NULL, delivery_method text NULL CHECK IN ('stream_link','secure_copy'), replay_id uuid NULL FK recording_replays, delivered_at, closed_at timestamptz NULL. Index (status, created_at).

### `quality_reviews` · Sensitive: S · Retention: `retention.quality.years`
FR-ADM-06. Columns: consult_id uuid NOT NULL FK consults RESTRICT, sample_batch text NOT NULL, reviewer_id uuid NOT NULL FK users, scores jsonb NOT NULL (criterion -> 0..5, criteria from setting), total_score smallint NOT NULL CHECK (total_score BETWEEN 0 AND 100), comments_enc text NULL, status text NOT NULL CHECK IN ('assigned','done'), done_at timestamptz NULL. UNIQUE (consult_id, reviewer_id).

### `cms_entries` · Sensitive: - · Retention: -
FR-ADM-07, FR-WEB-01, 02, 03. Columns: kind text NOT NULL CHECK IN ('page','post','legal','faq','service'), slug text NOT NULL, locale text NOT NULL CHECK IN ('bn','en'), is_legal_draft boolean NOT NULL default false (shows the "draft" mark, FR-WEB-03), status text NOT NULL CHECK IN ('draft','published','archived'), published_version_id uuid NULL, published_at timestamptz NULL. UNIQUE (kind, slug, locale). Index (kind, status, published_at DESC) (Q: blog list).

### `cms_entry_versions` · Sensitive: - · Retention: last 50 versions per entry
Columns: entry_id uuid NOT NULL FK cms_entries CASCADE, version integer NOT NULL, title text NOT NULL, summary text NULL, blocks jsonb NOT NULL (content blocks, images as file ids in public-media), seo jsonb NULL, edited_by uuid NOT NULL. UNIQUE (entry_id, version). No tracking or ad pixel block types exist (BR-09).

### `incidents` · FHIR: (AdverseEvent) · Sensitive: S · Retention: `retention.incidents.years`
FR-ADM-10. Columns: number text NOT NULL UNIQUE, reported_by uuid NOT NULL FK users, consult_id uuid NULL FK consults, person_id uuid NULL FK persons, severity text NOT NULL CHECK IN ('near_miss','low','moderate','severe','death'), category text NOT NULL, description_enc text NOT NULL, status text NOT NULL CHECK IN ('reported','investigating','action_taken','closed'), investigator_id uuid NULL, root_cause_enc, actions_enc text NULL, closed_at timestamptz NULL. Indexes: (status, severity); (closed_at) (Q: incidents that are over).

### `incident_events` · Sensitive: S · Retention: incidents · APPEND-ONLY
Columns: incident_id uuid NOT NULL FK incidents CASCADE, from_status, to_status text, note_enc text NULL, by_user_id uuid NOT NULL, at timestamptz NOT NULL.

### `daily_metrics` · Sensitive: - · Retention: `retention.stats.years`
FR-ADM-01. Columns: day date NOT NULL, metric text NOT NULL ('consults_done','revenue_taka','refunds_taka','queue_avg_wait_s','complaints_open', ...), dimension text NOT NULL default '' (speciality slug, upazila code), value bigint NOT NULL. PK (day, metric, dimension) (no `id`).

## 13. Module M12 The two AIs

```mermaid
erDiagram
  ai_vendors ||--o{ ai_jobs : runs
  consults ||--o{ ai_jobs : about
  consults ||--o{ transcript_segments : transcribed
  ai_jobs ||--o{ ai_drafts : produces
  ai_drafts ||--o{ ai_draft_items : has
  ai_drafts ||--o{ ai_draft_diffs : "compared in"
  consults ||--o{ ai_live_prompts : shows
  users ||--o{ ai_chat_sessions : chats
  ai_chat_sessions ||--o{ ai_chat_messages : has
  ai_chat_messages }o--o| doctor_chats : "sent to doctor"
```

### `ai_vendors` · Sensitive: - · Retention: -
FR-AID-08. Columns: key text NOT NULL UNIQUE ('fake','self_hosted_stt','test_vendor'), kind text NOT NULL CHECK IN ('fake','self_hosted','external'), capabilities text[] NOT NULL, endpoint_env_key text NOT NULL (name of the env var, never the secret), model text NULL, is_active boolean NOT NULL, terms_ref text NULL (the contract; an external vendor is never active without it). key and kind never change (trigger). Which vendor serves which capability = settings `ai.adapter.<stt_batch|stt_live|llm|ocr>` and `ai.vendor_mode` (08 section 2.12).

### `ai_jobs` · Sensitive: S · Retention: `retention.ai_jobs.days`
Columns: kind text NOT NULL CHECK IN ('pre_visit_brief','transcribe_track','live_transcript','soap_draft','rx_draft','care_plan_draft','ocr','voice_note_summary','patient_chat_answer','doctor_finder','report_readback','triage','evaluation'), capability text NOT NULL (the switch it hangs on, closed list), vendor_id uuid NOT NULL FK ai_vendors, model text NULL, consult_id uuid NULL FK consults, subject_type text NULL, subject_id uuid NULL, status text NOT NULL CHECK IN ('queued','running','succeeded','failed','unavailable','switched_off'), started_at, finished_at timestamptz NULL, input_tokens, output_tokens integer NULL, audio_seconds integer NULL, error text NULL (a code of small letters, never a sentence), prompt_version text NULL, input_hash bytea NULL, cost_usd_micros bigint NOT NULL default 0, latency_ms integer NULL, runs smallint NOT NULL default 0. Subject needed. An external vendor gets kind evaluation only, a finished job never changes (trigger). UNIQUE (subject_type, subject_id, kind) WHERE status IN ('queued','running') (one open task for one thing). Index (consult_id, kind); (created_at) WHERE status IN ('queued','running').

### `ai_usage_days` · Sensitive: - · Retention: -
plan-WP-20: numbers of one Dhaka day, no person in them; they stay when the jobs are gone. Columns: day date NOT NULL, capability text NOT NULL, vendor_id uuid NOT NULL FK ai_vendors RESTRICT, jobs integer NOT NULL default 0, failed integer NOT NULL default 0, audio_seconds bigint NOT NULL default 0, input_tokens bigint NOT NULL default 0, output_tokens bigint NOT NULL default 0, cost_usd_micros bigint NOT NULL default 0. PK (day, capability, vendor_id).

### `transcript_segments` · FHIR: (DocumentReference content on export) · Sensitive: S · Retention: `retention.transcripts.years` · not partitioned (RT-52)
FR-AID-02, FR-AID-06. Not partitioned, so the idempotency key below needs no partition column; at 10x closed-consult transcripts move to object storage (01 section 12). Columns: consult_id uuid NOT NULL, call_session_id uuid NOT NULL, call_participant_id uuid NOT NULL, speaker_side text NOT NULL CHECK IN ('patient','doctor','other'), seq integer NOT NULL, start_ms, end_ms bigint NOT NULL, text_enc text NOT NULL, confidence_bp integer NULL CHECK (confidence_bp BETWEEN 0 AND 10000) (basis points, round 3), language text NULL, origin text NOT NULL default 'after_call' CHECK IN ('live','after_call'), recording_track_id uuid NULL FK recording_tracks SET NULL. UNIQUE (call_participant_id, origin, seq) (a retried batch cannot insert the same segment twice, RT-52; a participant belongs to one session and one consult). Index (consult_id, start_ms) (Q: transcript view and source-line lookup).

### `ai_drafts` · Sensitive: S · Retention: health records
FR-AID-01, 04, 05; FR-VLT-06 (OCR result). Columns: consult_id uuid NULL FK consults, person_id uuid NOT NULL FK persons, kind text NOT NULL CHECK IN ('pre_visit_brief','soap','prescription','care_plan','ocr_extract','voice_note_summary'), ai_job_id uuid NOT NULL FK ai_jobs, status text NOT NULL CHECK IN ('ready','accepted','partly_accepted','discarded','unavailable'), content_enc text NULL (full draft JSON; empty exactly when words_deleted_at is set), words_deleted_at timestamptz NULL, for_doctor_id uuid NULL FK doctors RESTRICT (needed for the four kinds about a consult), input_hash bytea NULL, reviewed_by_doctor_id uuid NULL, reviewed_at timestamptz NULL. The words never change, they are only deleted (trigger). UNIQUE (consult_id, kind) WHERE status = 'ready'. Rule: nothing from a draft reaches the patient until a doctor signs the final record (FR-AID-04). Index (consult_id, kind).

### `ai_draft_items` · Sensitive: S · Retention: ai_drafts
FR-AID-06. Columns: draft_id uuid NOT NULL FK ai_drafts CASCADE, section text NOT NULL ('subjective','medicine','test','advice', ...), item_key text NOT NULL, text_enc text NOT NULL, confidence_bp integer NOT NULL CHECK (confidence_bp BETWEEN 0 AND 10000) (basis points, same unit as `ai.confidence_bands` and 07 section 6.2), source_segment_ids uuid[] NOT NULL default '{}' (transcript lines behind the item), source_type text NULL, source_id uuid NULL (form, voice note or record behind a line of the brief), flags text[] NOT NULL default '{}' ('no_source','not_in_list','not_allowed','warning','missing_part'; an item without a source carries 'no_source'), structured_enc text NULL, decision text NULL CHECK IN ('kept','edited','removed'), decided_at timestamptz NULL, sort smallint NOT NULL. UNIQUE (draft_id, item_key).

### `ai_draft_diffs` · Sensitive: S · Retention: ai_drafts
FR-AID-07. Columns: draft_id uuid NOT NULL FK ai_drafts CASCADE, final_type text NOT NULL CHECK IN ('prescription_version','consult_note','care_plan'), final_id uuid NOT NULL, diff_enc text NULL (locked JSON, per item: kept / edited with before-after / removed / added by doctor), kept_count, edited_count, removed_count, added_count integer NOT NULL, computed_at timestamptz NOT NULL. UNIQUE (draft_id, final_type, final_id).

### `ai_live_prompts` · Sensitive: S · Retention: ai_drafts
FR-AID-03. Columns: consult_id uuid NOT NULL FK consults RESTRICT, ai_job_id uuid NOT NULL FK ai_jobs, kind text NOT NULL CHECK IN ('ask_about','check_danger_sign','missing_info'), text_enc text NOT NULL, source_segment_ids uuid[] NOT NULL, shown_at timestamptz NOT NULL, dismissed_at timestamptz NULL, used boolean NULL. Index (consult_id, shown_at).

### `ai_chat_sessions` · Sensitive: S · Retention: `retention.ai_chat.days`
FR-AIP-01..06. Columns: user_id uuid NOT NULL FK users, person_id uuid NOT NULL FK persons (about whom), started_at timestamptz NOT NULL, last_message_at timestamptz NOT NULL, highest_triage text NOT NULL CHECK IN ('normal','beyond_normal','danger'), closed_at timestamptz NULL, legal_hold_until timestamptz NULL (set when the session is linked to a complaint or incident; RetentionSweepJob skips it until then). Retention: 'normal' and 'beyond_normal' sessions follow `retention.ai_chat.days`; 'danger' sessions follow `retention.ai_chat_danger.years`; any session with `legal_hold_until` in the future is kept (round 3 legal hold). Index (user_id, last_message_at DESC).

### `ai_chat_messages` · Sensitive: S · Retention: ai_chat_sessions · APPEND-ONLY
Columns: session_id uuid NOT NULL FK ai_chat_sessions CASCADE, role text NOT NULL CHECK IN ('user','assistant','system'), capability text NULL CHECK IN ('health_info','doctor_finder','report_readback','medicine_explain'), body_enc text NOT NULL, triage_class text NULL CHECK IN ('normal','beyond_normal','danger') (FR-AIP-05), refused boolean NOT NULL default false, refusal_reason text NULL CHECK IN ('switch_off','dose_change','diagnosis_request','out_of_scope','not_own_medicine','better_doctor','no_approved_text','unsafe_reply'), client_key uuid NULL (one press, one line), source_type text NULL CHECK IN ('helper_topic','medicine_explanation','speciality'), source_id uuid NULL (which approved text was shown), prescription_item_id uuid NULL FK prescription_items (the medicine it is about; NOT NULL with source_type medicine_explanation: its name and its text are read at each reading through the right to the prescription, the stored words are neutral), ai_job_id uuid NULL FK ai_jobs, danger_check_id uuid NULL FK danger_sign_checks, doctor_chat_id uuid NULL FK doctor_chats (sent to duty doctor, FR-AIP-06), sent_at timestamptz NOT NULL. Index (session_id, sent_at).

### `helper_topics` (rule data) · Sensitive: - · Retention: never deleted
FR-AIP-01, FR-AIP-02 (plan-WP-21). Entries of a rule set of kind `helper_topics`. Columns: rule_set_id uuid NOT NULL FK rule_sets RESTRICT, code text NOT NULL, title_bn, title_en, body_bn, body_en text NOT NULL, phrases_bn text[] NOT NULL default '{}', phrases_en text[] NOT NULL default '{}', speciality_id uuid NULL FK specialities RESTRICT, source text NOT NULL, sort smallint NOT NULL. UNIQUE (rule_set_id, code).

### `medicine_explanations` (rule data) · Sensitive: - · Retention: never deleted
FR-AIP-04 (plan-WP-21). Entries of a rule set of kind `medicine_explanations`. Columns: rule_set_id uuid NOT NULL FK rule_sets RESTRICT, ingredient_id uuid NOT NULL FK ingredients RESTRICT, used_for_bn, used_for_en, cautions_bn, cautions_en text NOT NULL, source text NOT NULL. UNIQUE (rule_set_id, ingredient_id).

## 14. Module M13 Services (sample partners)

```mermaid
erDiagram
  partners ||--o{ partner_users : employs
  partners ||--o{ partner_services : offers
  persons ||--o{ service_orders : orders
  partners ||--o{ service_orders : fulfils
  service_orders ||--o{ service_order_items : has
  service_orders ||--o{ service_order_events : moves
  packages ||--o{ package_purchases : sold_as
  plans ||--o{ plan_subscriptions : sold_as
  corporate_accounts ||--o{ plan_subscriptions : buys
  plan_subscriptions ||--o{ plan_members : covers
  persons ||--o{ entitlement_usages : uses
  persons ||--o{ insurance_claims : claims
```

### `partners` · FHIR: Organization · Sensitive: P · Retention: -
FR-SVC-05, 09. Columns: kind text NOT NULL CHECK IN ('lab','pharmacy','nursing','physio','clinic','hospital','insurer'), name text NOT NULL, upazila_id uuid NULL FK areas, areas_served uuid[] NOT NULL default '{}', phone text NULL, address text NULL, status text NOT NULL CHECK IN ('active','paused','ended'), is_sample boolean NOT NULL. Index (kind, status); GIN (areas_served) (Q: partners serving my upazila).

### `partner_users` · Sensitive: P · Retention: -
Columns: partner_id uuid NOT NULL FK partners RESTRICT, user_id uuid NOT NULL FK users RESTRICT, role text NOT NULL CHECK IN ('staff','manager'), revoked_at timestamptz NULL. UNIQUE (partner_id, user_id). Mirrored as a scoped `user_roles` row (scope_type 'partner'), which is what Policies check.

### `partner_services` · FHIR: ActivityDefinition / ChargeItemDefinition · Sensitive: M · Retention: -
Columns: partner_id uuid NOT NULL FK partners CASCADE, kind text NOT NULL CHECK IN ('lab_test','home_collection_fee','nursing_visit','physio_session','delivery_fee','clinic_visit'), code text NOT NULL, name_en, name_bn text NOT NULL, price_taka bigint NOT NULL CHECK >= 0, is_active boolean NOT NULL. UNIQUE (partner_id, code).

### `service_orders` · FHIR: ServiceRequest (lab, nursing) / MedicationRequest dispatch (pharmacy) / Appointment (clinic visit) · Sensitive: S · Retention: health records
FR-SVC-01, 03, 04, 10; FR-RX-09; FR-BKG-10.
| Column | Type | Null | Notes |
|---|---|---|---|
| number | text | NOT NULL | UNIQUE `SO-2026-000045` |
| kind | text | NOT NULL | CHECK IN ('lab_home_collection','lab_walk_in','medicine','nursing','physio','clinic_visit') |
| person_id | uuid | NOT NULL | FK persons RESTRICT |
| ordered_by | uuid | NOT NULL | FK users RESTRICT |
| partner_id | uuid | NOT NULL | FK partners RESTRICT |
| prescription_version_id | uuid | NULL | FK prescription_versions RESTRICT |
| consent_record_id | uuid | NULL | FK consent_records RESTRICT; CHECK (kind <> 'medicine' OR consent_record_id IS NOT NULL) (BR-05) |
| status | text | NOT NULL | CHECK IN ('requested','accepted','scheduled','in_progress','completed','cancelled','rejected') |
| scheduled_for | timestamptz | NULL | |
| address_enc | text | NULL | home visits |
| checkout_id | uuid | NULL | FK checkouts |
| total_taka | bigint | NOT NULL | CHECK >= 0 |
Indexes: (partner_id, status, created_at DESC) (Q: partner order queue, partner sees only own); (person_id, created_at DESC) (Q: my orders); (status) (Q: admin order tracking). Since migration 026044: (partner_id) INCLUDE (partner_share_taka, partner_back_taka, status, refund_settled_at) (Q: money owed to each partner, and the plain index on the partner); (kind, created_at DESC, id DESC) (Q: office list of one kind); (partner_id, sent_at DESC, id DESC) WHERE sent_at IS NOT NULL AND status IN ('completed','cancelled','rejected') (Q: a partner's orders that are over).

### `service_order_items` · Sensitive: S · Retention: service_orders
Columns: order_id uuid NOT NULL FK service_orders CASCADE, partner_service_id uuid NULL FK partner_services, medicine_id uuid NULL FK medicines, CHECK (num_nonnulls(partner_service_id, medicine_id) = 1), name_snapshot text NOT NULL, quantity integer NOT NULL CHECK (quantity > 0), unit_price_taka bigint NOT NULL CHECK >= 0, line_total_taka bigint NOT NULL CHECK (line_total_taka = quantity * unit_price_taka).

### `service_order_events` · Sensitive: S · Retention: service_orders · APPEND-ONLY
Columns: order_id uuid NOT NULL FK service_orders CASCADE, from_status, to_status text, by_user_id uuid NULL, note text NULL, at timestamptz NOT NULL.

### `packages` · Sensitive: M · Retention: -
FR-SVC-06. Columns: code text NOT NULL UNIQUE, name_en, name_bn text NOT NULL, price_taka bigint NOT NULL CHECK >= 0, validity_days smallint NOT NULL CHECK > 0, benefits jsonb NOT NULL (benefit key -> count, e.g. {"gp_consult":3,"lab_discount_bp":1000}), is_active boolean NOT NULL.

### `package_purchases` · FHIR: Coverage-like · Sensitive: M · Retention: `retention.finance.years`
Columns: person_id uuid NOT NULL FK persons, package_id uuid NOT NULL FK packages RESTRICT, checkout_id uuid NOT NULL FK checkouts, benefits_snapshot jsonb NOT NULL, starts_on, ends_on date NOT NULL, status text NOT NULL CHECK IN ('active','expired','refunded'). Index (person_id, status).

### `plans` · Sensitive: M · Retention: -
FR-SVC-07. Columns: kind text NOT NULL CHECK IN ('family','corporate'), code text NOT NULL UNIQUE, name_en, name_bn text NOT NULL, price_taka bigint NOT NULL CHECK >= 0, period_days smallint NOT NULL, max_members smallint NOT NULL CHECK > 0, benefits jsonb NOT NULL, is_active boolean NOT NULL.

### `corporate_accounts` · Sensitive: P · Retention: -
Columns: name text NOT NULL, contact_name, contact_phone text NULL, billing_note text NULL, is_sample boolean NOT NULL.

### `plan_subscriptions` · FHIR: Coverage · Sensitive: M · Retention: `retention.finance.years`
Columns: plan_id uuid NOT NULL FK plans RESTRICT, holder_user_id uuid NULL FK users, corporate_account_id uuid NULL FK corporate_accounts, CHECK (num_nonnulls(holder_user_id, corporate_account_id) = 1), checkout_id uuid NULL FK checkouts, benefits_snapshot jsonb NOT NULL, starts_on, ends_on date NOT NULL, status text NOT NULL CHECK IN ('active','expired','cancelled').

### `plan_members` · Sensitive: P · Retention: plan_subscriptions
Columns: subscription_id uuid NOT NULL FK plan_subscriptions CASCADE, person_id uuid NOT NULL FK persons, added_at timestamptz NOT NULL, removed_at timestamptz NULL. UNIQUE (subscription_id, person_id) WHERE removed_at IS NULL.

### `entitlement_usages` · Sensitive: M · Retention: `retention.finance.years`
Columns: source_type text NOT NULL CHECK IN ('package','plan'), source_id uuid NOT NULL, person_id uuid NOT NULL FK persons, benefit_key text NOT NULL, booking_id uuid NULL FK bookings, service_order_id uuid NULL FK service_orders, used_at timestamptz NOT NULL, reversed_at timestamptz NULL. Remaining count = snapshot count minus live usages, checked under a row lock on the purchase or subscription. Index (source_type, source_id, benefit_key).

### `insurance_claims` · FHIR: Claim · Sensitive: S · Retention: `retention.finance.years`
FR-SVC-08. Columns: person_id uuid NOT NULL FK persons, insurer_partner_id uuid NOT NULL FK partners, booking_id uuid NULL, service_order_id uuid NULL, claimed_taka bigint NOT NULL CHECK > 0, approved_taka bigint NULL CHECK >= 0, status text NOT NULL CHECK IN ('draft','submitted','approved','partly_approved','rejected','paid'), document_file_ids uuid[] NOT NULL default '{}', submitted_at, decided_at timestamptz NULL, decision_note text NULL.

## 15. Module M14 Bionic perks (sample shop), tokens and loyalty

```mermaid
erDiagram
  bionic_customers ||--o{ bionic_links : linked_by
  users ||--o{ bionic_links : links
  perk_tiers ||--o{ bionic_customers : tier
  customer_types ||--o{ bionic_customers : type
  coupons ||--o{ coupon_redemptions : used
  users ||--o| invite_codes : owns
  invite_codes ||--o{ invite_redemptions : used
  users ||--o{ token_lots : earns
  token_earn_rules ||--o{ token_lots : granted_by
  loyalty_tiers ||--o{ loyalty_status : reached
  users ||--|| loyalty_status : has
```

Data direction rule (FR-BNC-03, BR-09): these tables hold shop-side facts coming IN (tier, type). No table in this module stores a health record, and no API under the Perks module reads M02 to M07 clinical tables; an architecture test enforces it.

### `bionic_customers` · Sensitive: P · Retention: `retention.perks.years`
Columns: shop_customer_ref text NOT NULL UNIQUE, phone_hash bytea NOT NULL, perk_tier_key text NOT NULL, customer_type_key text NOT NULL, is_sample boolean NOT NULL, imported_at timestamptz NOT NULL. Index (phone_hash) (Q: link by phone).

### `bionic_links` · Sensitive: P · Retention: `retention.perks.years`
FR-BNC-01. Columns: user_id uuid NOT NULL FK users RESTRICT, bionic_customer_id uuid NOT NULL FK bionic_customers RESTRICT, consent_record_id uuid NOT NULL FK consent_records RESTRICT, linked_at timestamptz NOT NULL, unlinked_at timestamptz NULL. UNIQUE (user_id) WHERE unlinked_at IS NULL; UNIQUE (bionic_customer_id) WHERE unlinked_at IS NULL.

### `perk_tiers` · Sensitive: - · Retention: -
FR-BNC-02. Columns: key text NOT NULL UNIQUE, name_en, name_bn text NOT NULL, discount_bp integer NOT NULL CHECK (discount_bp BETWEEN 0 AND 10000), max_discount_taka bigint NULL, applies_to text[] NOT NULL (purpose types), is_active boolean NOT NULL. Changes logged in `audit_logs`.

### `customer_types` · Sensitive: - · Retention: -
FR-BNC-06. Columns: key text NOT NULL UNIQUE, name_en, name_bn text NOT NULL, token_earn_bp integer NOT NULL CHECK (token_earn_bp BETWEEN 0 AND 10000) (extra earn on shop purchases on top of `token_earn_rules`, as basis points of the earned tokens, CR-09), is_default boolean NOT NULL, rules jsonb NOT NULL default '{}' (how a customer falls into the type). UNIQUE (is_default) WHERE is_default.

### `coupons` · Sensitive: M · Retention: `retention.finance.years`
FR-BNC-04. Columns: code citext NOT NULL UNIQUE, kind text NOT NULL CHECK IN ('percent','fixed'), value_bp integer NULL, value_taka bigint NULL, CHECK ((kind = 'percent' AND value_bp BETWEEN 1 AND 10000 AND value_taka IS NULL) OR (kind = 'fixed' AND value_taka > 0 AND value_bp IS NULL)), max_discount_taka bigint NULL, min_spend_taka bigint NOT NULL default 0, applies_to text[] NOT NULL, valid_from, valid_to timestamptz NOT NULL CHECK (valid_to > valid_from), max_uses integer NULL, max_uses_per_user integer NOT NULL default 1, is_active boolean NOT NULL, created_by uuid NOT NULL.

### `coupon_redemptions` · Sensitive: M · Retention: coupons
Columns: coupon_id uuid NOT NULL FK coupons RESTRICT, user_id uuid NOT NULL FK users, checkout_id uuid NOT NULL FK checkouts, discount_taka bigint NOT NULL CHECK > 0, redeemed_at timestamptz NOT NULL, reversed_at timestamptz NULL, device_fingerprint_hash bytea NULL. UNIQUE (coupon_id, checkout_id). Per device (RT-49): one redemption of the same coupon per device in `fraud.rewards_per_device_days`, family group or not (the family exemption counts accounts only). Use counts checked under a row lock on the coupon. Index (coupon_id, user_id) (Q: per-user use limit, fraud scan).

### `invite_codes` · Sensitive: P · Retention: -
FR-BNC-05. Columns: user_id uuid NOT NULL FK users UNIQUE, code text NOT NULL UNIQUE.

### `invite_redemptions` · Sensitive: M · Retention: `retention.finance.years`
Columns: invite_code_id uuid NOT NULL FK invite_codes RESTRICT, invitee_user_id uuid NOT NULL FK users UNIQUE (one inviter per new user), qualified_at timestamptz NULL (first paid purchase, never sign-up: RT-16), reward_entry_id uuid NULL FK journal_entries, device_fingerprint_hash bytea NULL (one invite reward per device in `fraud.rewards_per_device_days`, RT-49), CHECK (invitee_user_id is not the code owner: enforced in the Action).

### `token_lots` · Sensitive: M · Retention: `retention.finance.years`
FR-BNC-06, FR-PAY-12 (one token ledger for the service and the shop, CR-09). Columns: user_id uuid NOT NULL FK users, earned_entry_id uuid NOT NULL FK journal_entries UNIQUE (token-book entry), source text NOT NULL CHECK IN ('service_purchase','shop_purchase','invite','refund_reissue'), source_checkout_id uuid NULL FK checkouts (service purchase), shop_order_ref text NULL (shop purchase), earn_rule_id uuid NULL FK token_earn_rules (NULL = default rate or invite), amount bigint NOT NULL CHECK (amount > 0), remaining bigint NOT NULL CHECK (remaining BETWEEN 0 AND amount), expires_at timestamptz NOT NULL. Index (user_id, expires_at) WHERE remaining > 0 (Q: FIFO spend, expiry job). Sum of `remaining` per user = that user's T2000 balance (nightly check). No taka value is stored on a lot: the value is read from `tokens.per_taka` at redeem (CR-09).

### `token_earn_rules` · Sensitive: M · Retention: never deleted (lots pin the rule)
FR-PAY-12, CR-09. Admin sets how many tokens a payment earns. The first active row that matches, highest `priority` first, wins; no match = `tokens.default_earn_per_taka`. Columns: name text NOT NULL, transaction_type text NOT NULL CHECK IN ('consult','doctor_chat','package','plan','service_order','shop_purchase','any'), booking_kind text NULL CHECK IN the `bookings.kind` list, mode text NULL CHECK IN ('video','audio'), doctor_id uuid NULL FK doctors, speciality_id uuid NULL FK specialities, partner_service_id uuid NULL FK partner_services, min_amount_taka bigint NULL CHECK >= 0, max_amount_taka bigint NULL, CHECK (max_amount_taka IS NULL OR min_amount_taka IS NULL OR max_amount_taka >= min_amount_taka), tokens_per_taka integer NULL CHECK (tokens_per_taka >= 0) (tokens per whole taka paid), fixed_tokens integer NULL CHECK (fixed_tokens >= 0), CHECK ((tokens_per_taka IS NULL) <> (fixed_tokens IS NULL)), priority smallint NOT NULL default 100, valid_from timestamptz NOT NULL, valid_to timestamptz NULL CHECK (valid_to IS NULL OR valid_to > valid_from), is_active boolean NOT NULL, created_by uuid NOT NULL FK users. Earn base = money paid (card + wallet), never the discounted part; tokens are whole numbers (floor). Index (transaction_type, is_active, priority DESC) (Q: rule match at earn).

### `loyalty_tiers` · Sensitive: - · Retention: never deleted (checkouts pin the tier)
FR-PAY-12, CR-09. Usage-based discount tiers, like ride-hailing loyalty. Columns: key text NOT NULL UNIQUE, name_en, name_bn text NOT NULL, measure text NOT NULL CHECK IN ('spend_taka','paid_consults'), threshold bigint NOT NULL CHECK (threshold > 0) (counted over `loyalty.window_days`), discount_bp integer NOT NULL CHECK (discount_bp BETWEEN 0 AND 10000), max_discount_taka bigint NULL CHECK >= 0, applies_to text[] NOT NULL (checkout purpose types; never 'fee_difference' or dues), sort smallint NOT NULL, valid_from timestamptz NOT NULL, valid_to timestamptz NULL, is_active boolean NOT NULL. UNIQUE (measure, threshold) WHERE is_active. Seed: 3 sample tiers, marked sample.

### `loyalty_status` · Sensitive: M · Retention: `retention.finance.years`
FR-PAY-12. One row per paying account (ASSUMPTION: a family adult's payments for the family count to that adult's tier). Columns: user_id uuid NOT NULL FK users UNIQUE, spend_taka_window bigint NOT NULL default 0, paid_consults_window integer NOT NULL default 0, tier_id uuid NULL FK loyalty_tiers, computed_at timestamptz NOT NULL. Recomputed after each paid checkout and nightly from paid checkouts minus refunds in the window. Index (tier_id) (Q: admin tier report).

## 16. Module M15 Website and apps

### `app_versions` · Sensitive: - · Retention: -
FR-WEB-05, FR-WEB-08. Columns: app text NOT NULL CHECK IN ('patient_app','doctor_app'), platform text NOT NULL CHECK IN ('android','ios'), latest_version text NOT NULL, min_supported_version text NOT NULL, store_url text NULL, notes_en, notes_bn text NULL. UNIQUE (app, platform). Apps call it at start; below the minimum shows "please update".

Website pages, blog and legal pages use `cms_entries` (M11). Patient web booking and calls (FR-WEB-04) use the same M04/M05 tables as the app. Low-data mode and large text are user columns (`users.low_data_mode`, `users.large_text`) plus settings.

Laravel framework tables (not counted below, not designed here): `jobs`/`failed_jobs`, `job_batches`, `cache`, `cache_locks`, `sessions` (web), the API token table of the chosen auth package (with `device_session_id`, see `device_sessions`), `migrations`.

## 17. Module M16 Health videos (CR-11)

```mermaid
erDiagram
  health_video_topics ||--o{ health_videos : groups
  doctors ||--o{ health_videos : publishes
  health_videos ||--o{ health_video_renditions : streams_as
  health_videos ||--o{ health_video_reports : reported_by
  health_videos ||--o{ health_video_events : watched
```

General health and lifestyle videos (FR-EDU-01..06). Not health records: a view event holds no clinical data. Files live in the bucket `health-videos` (01 section 9.1), stream only.

### `health_video_topics` · Sensitive: - · Retention: -
FR-EDU-01. Columns: key text NOT NULL UNIQUE, name_en, name_bn text NOT NULL, sort smallint NOT NULL, is_active boolean NOT NULL. Never deleted (videos point at it).

### `health_videos` · FHIR: none · Sensitive: P (publisher) · Retention: while published; source file deleted 90 days after a final unpublish
FR-EDU-02, 03, 04, 05.
| Column | Type | Null | Notes |
|---|---|---|---|
| publisher_type | text | NOT NULL | CHECK IN ('doctor','company') |
| doctor_id | uuid | NULL | FK doctors RESTRICT; CHECK ((publisher_type = 'doctor') = (doctor_id IS NOT NULL)) |
| uploaded_by | uuid | NOT NULL | FK users RESTRICT (the doctor or an admin / content editor) |
| topic_id | uuid | NOT NULL | FK health_video_topics RESTRICT |
| language | text | NOT NULL | CHECK IN ('bn','en') |
| title | text | NOT NULL | CHECK (char_length(title) BETWEEN 3 AND 120) |
| description | text | NULL | |
| cover_file_id | uuid | NULL | FK files RESTRICT |
| source_file_id | uuid | NOT NULL | FK files RESTRICT; size within `videos.max_upload_mb` (FR-EDU-06) |
| duration_seconds | integer | NULL | CHECK (duration_seconds <= `videos.max_minutes` x 60, checked by the Action after probing) |
| status | text | NOT NULL | CHECK IN ('draft','processing','in_review','published','rejected','unpublished','failed'); a doctor video goes processing > in_review > published or rejected when `videos.doctor_needs_approval` is true (ASSUMPTION); a company video goes processing > published |
| submitted_at, reviewed_at, published_at, unpublished_at | timestamptz | NULL | |
| reviewed_by, unpublished_by | uuid | NULL | FK users |
| review_note, unpublish_reason | text | NULL | CHECK (status <> 'rejected' OR review_note IS NOT NULL); CHECK (status <> 'unpublished' OR unpublish_reason IS NOT NULL) |
| play_count | bigint | NOT NULL | default 0; cache, rebuilt nightly from events |
| is_sample | boolean | NOT NULL | |
Publisher line (FR-EDU-04): the doctor's current name and BMDC number are read from `doctors` at show time; a doctor who is suspended or whose BMDC expired has the videos hidden until fixed (same rule as booking). The disclaimer is `videos.disclaimer_text`.
Indexes: (status, topic_id, language, published_at DESC) (Q: patient topic list); (doctor_id, created_at DESC) (Q: doctor My videos); (status, submitted_at) WHERE status = 'in_review' (Q: admin review queue); GIN trigram on title (Q: video search).

### `health_video_renditions` · Sensitive: - · Retention: health_videos
FR-EDU-01, FR-EDU-06. Columns: video_id uuid NOT NULL FK health_videos CASCADE, kind text NOT NULL CHECK IN ('standard','low_data'), file_id uuid NULL FK files (HLS playlist), height smallint NOT NULL, bitrate_kbps integer NOT NULL, status text NOT NULL CHECK IN ('processing','ready','failed'), error text NULL. UNIQUE (video_id, kind). A video is published only when both renditions are 'ready'.

### `health_video_reports` · Sensitive: P · Retention: 2 years after handling
FR-EDU-05. Columns: video_id uuid NOT NULL FK health_videos RESTRICT, reporter_user_id uuid NOT NULL FK users, reason text NOT NULL CHECK IN ('wrong_information','unsafe_advice','offensive','not_health','other'), note text NULL CHECK (char_length(note) <= 500), status text NOT NULL CHECK IN ('open','dismissed','actioned'), handled_by uuid NULL FK users, handled_at timestamptz NULL, action_note text NULL. UNIQUE (video_id, reporter_user_id) WHERE status = 'open' (one open report per person per video). Indexes: (status, created_at) (Q: admin reports queue); (handled_at) WHERE handled_at IS NOT NULL (Q: reports that are over).

### `health_video_events` · Sensitive: P · Retention: `retention.video_events.days` · APPEND-ONLY · PARTITIONED monthly on `occurred_at`
FR-EDU-01. Columns: video_id uuid NOT NULL (no FK, partitioned), user_id uuid NULL, event text NOT NULL CHECK IN ('play','complete'), low_data boolean NOT NULL, surface text NOT NULL CHECK IN ('patient_app','patient_web'), occurred_at timestamptz NOT NULL. Daily totals go to `daily_metrics`.

## 18. FR to tables (all 174)

"no data" = the FR is met by code, configuration or the device, with no table of its own.

| FR | Tables |
|---|---|
| FR-FND-01 | roles, permissions, role_permissions, user_roles |
| FR-FND-02 | audit_logs, audit_seals |
| FR-FND-03 | files (encryption, wrapped_data_key), every `*_enc` column, `*_hash` blind indexes |
| FR-FND-04 | user_two_factor (two-step off rule + user_roles trigger, CR-05), users.two_factor_required, settings (`two_step.roles_may_disable`), audit_logs |
| FR-FND-05 | otp_codes (plus Redis counters) |
| FR-FND-06 | backup_runs |
| FR-FND-07 | service_checks |
| FR-FND-08 | export_jobs (kind fhir_bundle) + FHIR mapping of every clinical table |
| FR-FND-09 | deletion_logs, settings (`retention.*`), retention columns (recordings.retention_until, etc.) |
| FR-FND-10 | files (bucket + object key only, no URLs), person_identities |
| FR-FND-11 | sample_data_runs (artisan commands only, RT-07), `is_sample` columns, setting `system.sample_mode` |
| FR-FND-12 | fraud_signals, device_sessions, family_members |
| FR-FND-13 | no data (OpenAPI file); idempotency_keys supports the API |
| FR-FND-14 | emergency_accesses, access_logs |
| FR-FND-15 | sample_data_runs, users, user_roles, roles |
| FR-ACC-01 | users, otp_codes, message_logs |
| FR-ACC-02 | persons, person_identities, person_allergies, person_conditions, areas |
| FR-ACC-03 | persons, family_groups, family_members, caregiver_links, access_grants |
| FR-ACC-04 | caregiver_links, access_grants (scope act_for), audit_logs.acting_for_person_id |
| FR-ACC-05 | persons (birth_date, own_account_offer_at, own_account_moved_at), family_members, settings |
| FR-ACC-06 | consent_documents, consent_records |
| FR-ACC-07 | consent_records (context consult), consults.consent_record_id |
| FR-ACC-08 | consent_documents, consent_records, users.consent_check_due |
| FR-ACC-09 | users.locale (strings are translation files: no table) |
| FR-ACC-10 | privacy_rules, access_grants |
| FR-ACC-11 | data_rights_requests, export_jobs, deletion_logs (tombstone erasure, RT-11) |
| FR-ACC-12 | users.pin_hash (patient app and doctor app, CR-03), settings (`app_lock.background_seconds`) |
| FR-ACC-13 | device_sessions, users.pin_hash, otp_codes |
| FR-ACC-14 | phone_change_requests, otp_codes |
| FR-ACC-15 | consent_records |
| FR-ACC-16 | family_groups, family_members, device_sessions |
| FR-ACC-17 | persons.completeness_pct |
| FR-ACC-18 | consent_records (purpose `ai_listening`), consent_current, consults.ai_listening_allowed |
| FR-DOC-01 | doctors, doctor_qualifications, doctor_credentials, doctor_specialities, files |
| FR-DOC-02 | doctor_approval_reviews, doctors.status |
| FR-DOC-03 | doctor_credentials, doctors.is_bookable |
| FR-DOC-04 | schedule_templates, schedule_exceptions, slots |
| FR-DOC-05 | duty_shifts, duty_shift_members |
| FR-DOC-06 | departments, specialities |
| FR-DOC-07 | doctors, doctor_qualifications, doctor_specialities, fee_schedules, slots |
| FR-DOC-08 | doctor_credentials (replaces_id), notifications |
| FR-BKG-01 | doctors, doctor_specialities, slots, fee_schedules |
| FR-BKG-02 | slots, bookings, checkouts |
| FR-BKG-03 | queue_entries, duty_shift_members, bookings |
| FR-BKG-04 | slots, schedule_exceptions, queue_entries.estimated_wait_s |
| FR-BKG-05 | bookings, booking_status_history, refunds, settings |
| FR-BKG-06 | scheduled_notifications, notifications |
| FR-BKG-07 | intake_form_templates, intake_forms |
| FR-BKG-08 | voice_notes, files |
| FR-BKG-09 | referrals, consent_records, bookings |
| FR-BKG-10 | service_orders (kind clinic_visit), partners |
| FR-BKG-11 | danger_sign_checks, danger_signs, helplines, hospitals, rule_sets |
| FR-BKG-12 | no_show_records, refunds, journal_entries |
| FR-BKG-13 | bookings.label, consults.label |
| FR-BKG-14 | assist_sessions, bookings.assisted_by_user_id, consults.assisted_by_user_id, consent_records.method |
| FR-CALL-01 | consults, call_sessions, call_participants |
| FR-CALL-02 | consults.mode, call_sessions |
| FR-CALL-03 | call_participants.audio_fallback_seconds, call_quality_stats.video_on |
| FR-CALL-04 | call_drops, consults.service_outcome, support_tasks, refunds |
| FR-CALL-05 | device_sessions (push_token_enc, voip_token_enc), notifications |
| FR-CALL-06 | call_messages.file_id, files |
| FR-CALL-07 | call_messages |
| FR-CALL-08 | call_invites, call_participants |
| FR-CALL-09 | recordings, recording_tracks, recording_access_logs, recording_replays, files, recording_mode_rules, consults.recording_mode, recording_mode_source, settings (`recordings.default_mode`) |
| FR-CALL-10 | call_quality_stats, consults.quality_summary |
| FR-CALL-11 | consult_checklist_items, consults.checklist_done_at |
| FR-CALL-12 | settings (`ai.indicator`) only |
| FR-RX-01 | prescriptions, prescription_versions, prescription_items, prescription_tests |
| FR-RX-02 | prescription_versions (diagnosis check) |
| FR-RX-03 | rule_sets, medicine_rules, prescription_versions.rule_set_id, prescription_warnings |
| FR-RX-04 | medicines, medicine_import_batches |
| FR-RX-05 | medicine_interactions, person_allergies, prescription_warnings |
| FR-RX-06 | prescription_versions (signed_device_session_id, signature_method, content_hash), prescriptions.qr_token |
| FR-RX-07 | prescription_versions.pdf_file_id, doctors, files |
| FR-RX-08 | prescription_versions (amend_reason, cancel_reason, version_no) |
| FR-RX-09 | service_orders.prescription_version_id, service_order_items |
| FR-RX-10 | medication_reminders, scheduled_notifications |
| FR-RX-11 | follow_up_plans, bookings |
| FR-RX-12 | consults.followup_window_until, doctor_chats (origin report_followup), bookings (kind report_followup) |
| FR-RX-13 | prescription_shares, consent_records |
| FR-RX-14 | prescription_versions (optional fields, paper_size), prescription_items (timing_kind, timing_minutes, dose_morning, dose_noon, dose_night for the pictograms, CR-14), settings |
| FR-VLT-01 | upload_sessions, files, vault_items |
| FR-VLT-02 | vault_items |
| FR-VLT-03 | timeline_entries |
| FR-VLT-04 | access_grants (scope vault_item, valid_until) |
| FR-VLT-05 | no data (encrypted cache on the device) |
| FR-VLT-06 | ai_jobs (kind ocr), ai_drafts (kind ocr_extract), vault_items |
| FR-VLT-07 | observations |
| FR-VLT-08 | observations (source wellness) |
| FR-VLT-09 | critical_value_rules, critical_alerts, observations |
| FR-PAY-01 | checkouts, checkout_lines, payments, payment_events |
| FR-PAY-02 | settings (`payments.money_model`), checkouts.money_model, journal_lines |
| FR-PAY-03 | refunds, journal_entries (kind 'refund', posting rows 6 to 9) |
| FR-PAY-04 | ledger_accounts (wallet sub-ledger), journal_lines, ledger_balances, refunds (reason `fee_difference`, destination wallet), checkouts.wallet_used_taka |
| FR-PAY-05 | invoices, invoice_lines |
| FR-PAY-06 | settlement_imports, settlement_rows |
| FR-PAY-07 | withdrawal_requests, payout_runs, payout_items |
| FR-PAY-08 | journal_entries, journal_lines, ledger_balances, checkout_lines (all `*_taka` bigint) |
| FR-PAY-09 | payments.gateway (bkash, nagad); no extra table |
| FR-PAY-10 | withdrawal_requests, ledger_balances |
| FR-PAY-11 | booking_interventions (fees, patient_decision, settlement), patient_dues, checkouts (purpose 'fee_difference', dues_added_taka), ledger_accounts (1200), journal_entries (rows 18a to 18e) |
| FR-PAY-12 | token_earn_rules, token_lots, loyalty_tiers, loyalty_status, checkouts (tokens_spent, tokens_per_taka_snapshot, loyalty_discount_taka, loyalty_tier_id), ledger_accounts (book reward_tokens), journal_lines |
| FR-NTF-01 | device_sessions, notifications |
| FR-NTF-02 | notifications |
| FR-NTF-03 | notification_templates, message_logs |
| FR-NTF-04 | complaints, complaint_events |
| FR-NTF-05 | support_threads, support_messages |
| FR-NTF-06 | reviews |
| FR-NTF-07 | helplines, rule_sets |
| FR-NTF-08 | hospitals, areas, rule_sets |
| FR-DPT-01 | bookings, queue_entries, consults |
| FR-DPT-02 | access_grants, consults, vault_items, access_logs |
| FR-DPT-03 | consult_notes, prescriptions, consults.close_kind |
| FR-DPT-04 | doctor_templates, doctor_favourites |
| FR-DPT-05 | ledger_balances, journal_lines, payout_items, withdrawal_requests |
| FR-DPT-06 | doctor_daily_stats |
| FR-DPT-07 | doctor_chats, doctor_chat_messages |
| FR-DPT-08 | no data (responsive console) |
| FR-DPT-09 | booking_interventions (incl. fee difference decision, CR-08), support_tasks, notifications, patient_dues, refunds |
| FR-ADM-01 | daily_metrics, doctor_daily_stats |
| FR-ADM-02 | setting_definitions, settings, setting_changes |
| FR-ADM-03 | rule_sets, medicine_rules, danger_signs (+ critical_value_rules, helplines, hospitals) |
| FR-ADM-04 | areas |
| FR-ADM-05 | recording_requests, recording_replays |
| FR-ADM-06 | quality_reviews |
| FR-ADM-07 | cms_entries, cms_entry_versions |
| FR-ADM-08 | export_jobs (kind admin_report) |
| FR-ADM-09 | settings (`brand.name_en`, `brand.name_bn`, `brand.logo_file`, `brand.colour_tokens`), setting_changes (brand_version), files |
| FR-ADM-10 | incidents, incident_events |
| FR-AID-01 | ai_jobs, ai_drafts (kind pre_visit_brief), voice_notes, intake_forms |
| FR-AID-02 | transcript_segments, ai_jobs |
| FR-AID-03 | ai_live_prompts |
| FR-AID-04 | ai_drafts, ai_draft_items, consult_notes.ai_draft_id, prescription_versions.ai_draft_id |
| FR-AID-05 | ai_drafts (kind care_plan), prescription_versions.advice_bn |
| FR-AID-06 | ai_draft_items (confidence_bp, source_segment_ids), transcript_segments |
| FR-AID-07 | ai_draft_diffs |
| FR-AID-08 | ai_vendors, settings (`ai.adapter.*`, `ai.vendor_mode`) |
| FR-AIP-01 | ai_chat_sessions, ai_chat_messages |
| FR-AIP-02 | ai_chat_messages (capability doctor_finder), doctors, doctor_specialities |
| FR-AIP-03 | ai_chat_messages, observations, settings |
| FR-AIP-04 | ai_chat_messages (refusal_reason dose_change), prescription_items (the patient's own medicines and timing), medication_reminders, settings (`helper.medicine_explainer`) |
| FR-AIP-05 | ai_chat_messages.triage_class, danger_sign_checks, danger_signs |
| FR-AIP-06 | doctor_chats, doctor_chat_messages, ai_chat_messages.doctor_chat_id |
| FR-AIP-07 | settings (capability switches `helper.*`, `doctor.*`, `vault.ocr`), setting_changes |
| FR-SVC-01 | partners, partner_services, service_orders, service_order_items |
| FR-SVC-02 | vault_items.service_order_id, service_orders |
| FR-SVC-03 | service_orders (consent check), consent_records, prescription_shares |
| FR-SVC-04 | service_orders (kind nursing, physio) |
| FR-SVC-05 | partners, areas |
| FR-SVC-06 | packages, package_purchases, entitlement_usages |
| FR-SVC-07 | plans, corporate_accounts, plan_subscriptions, plan_members, entitlement_usages |
| FR-SVC-08 | insurance_claims |
| FR-SVC-09 | partners, partner_users, user_roles (scope partner) |
| FR-SVC-10 | service_orders, service_order_events |
| FR-BNC-01 | bionic_customers, bionic_links, consent_records |
| FR-BNC-02 | perk_tiers, checkouts.perk_discount_taka, checkout_lines |
| FR-BNC-03 | no data (architecture rule + test: no Perks API reads clinical tables) |
| FR-BNC-04 | coupons, coupon_redemptions |
| FR-BNC-05 | invite_codes, invite_redemptions (first paid purchase, CR-04), token_lots (source invite), journal_entries |
| FR-BNC-06 | customer_types, token_lots (source shop_purchase), token_earn_rules, ledger_accounts (book reward_tokens), journal_entries, journal_lines |
| FR-EDU-01 | health_video_topics, health_videos, health_video_renditions, health_video_events |
| FR-EDU-02 | health_videos (publisher_type doctor), files |
| FR-EDU-03 | health_videos (status, reviewed_by), settings (`videos.doctor_needs_approval`) |
| FR-EDU-04 | health_videos (doctor_id), doctors, settings (`videos.disclaimer_text`) |
| FR-EDU-05 | health_video_reports, health_videos (unpublish columns) |
| FR-EDU-06 | health_video_renditions, files, settings (`videos.*`) |
| FR-WEB-01 | cms_entries, cms_entry_versions |
| FR-WEB-02 | cms_entries (kind post) |
| FR-WEB-03 | cms_entries.is_legal_draft |
| FR-WEB-04 | bookings, consults, call_sessions (same tables as the app) |
| FR-WEB-05 | app_versions |
| FR-WEB-06 | users.low_data_mode, settings (`low_data.*`) |
| FR-WEB-07 | users.large_text |
| FR-WEB-08 | app_versions, users.kind, user_roles |

Coverage: 174 of 174 FRs listed (9 added by the spec review of 6 Dec: FR-ACC-18, FR-PAY-11, FR-PAY-12, FR-EDU-01..06); 5 are "no data" or settings-only by nature (FR-FND-13, FR-VLT-05, FR-DPT-08, FR-BNC-03, FR-CALL-12).

## 19. Growth path (rows)

Baseline B = 100 consults a day (pilot assumption, 01 section 12). Rows per year; "10x" and "100x" scale consults per day.

| Table | Rows / year at B | at 10x | at 100x | Plan |
|---|---|---|---|---|
| audit_logs | ~3 M (about 60 per consult + account and staff actions) | ~30 M | ~300 M | PARTITIONED monthly from day one; BRIN on time; drop by partition after retention |
| access_logs | ~1 M | ~10 M | ~100 M | PARTITIONED monthly |
| transcript_segments | ~7 M (about 200 per consult) | ~73 M | ~730 M | PARTITIONED monthly; at 100x move closed consults' transcripts to object storage as one encrypted JSON per consult, keep only the last 3 months in PostgreSQL |
| call_quality_stats | ~1.1 M (per minute per participant) | ~11 M | ~110 M | PARTITIONED monthly; retention 180 days |
| notifications | ~0.5 M | ~5 M | ~50 M | PARTITIONED monthly; retention 365 days |
| message_logs | ~0.3 M | ~3 M | ~30 M | PARTITIONED monthly; retention 180 days |
| slots | ~0.22 M (20 doctors) | ~2.2 M | ~22 M | delete unbooked past slots after 90 days; generate only 14 days ahead |
| journal_lines | ~0.25 M | ~2.5 M | ~25 M | fine to 10x; at 100x partition by year (PK (id, occurred_at) needs the entry time copied to the line) |
| bookings, consults, prescriptions | ~40 k each | ~400 k | ~4 M | plain tables with the named indexes; no partition needed |
| vault_items, files | ~0.1 M | ~1 M | ~10 M | plain; object storage carries the bytes |
| recording_tracks | ~0.15 M | ~1.5 M | ~15 M | plain; bytes in object storage (storage maths in 01 section 12) |
| health_video_events | ~1 M (5,000 patients, a few plays a week) | ~10 M | ~100 M | PARTITIONED monthly; retention 365 days; totals in `daily_metrics` |
| ai_jobs | ~0.3 M | ~3 M | ~30 M | retention 90 days for job rows (drafts stay with the record) |

Archive rule: nothing clinical is archived to another store before its retention ends except transcripts at 100x (still encrypted, still readable through the same Policy). Reports at 10x and above read from a replica.

## 20. Table count

Domain tables designed in this file: 177 after the spec review of 6 Dec (167 after red-team round 2, plus `recording_mode_rules`, `patient_dues`, `token_earn_rules`, `loyalty_tiers`, `loyalty_status` and the 5 tables of M16; counted by script over the table headings; M01 20, M02 13, M03 12, M04 10, M05 13, M06 12, M07 6, M08 18, M09 13, M10 7, M11 12, M12 9, M13 14, M14 12, M15 1, M16 5), plus the view `consent_current` and the Laravel framework tables (not counted).
