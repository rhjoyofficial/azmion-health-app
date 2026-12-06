# Spec 0001: Azmion health app (working name BioHealth), every feature on test data

- Change folder: `sdlc/0001-health-app-build/` · Tier: T2 (health data, money, logins) · Stage: 2 Design, waiting for "accept spec"
- Inputs, both ACCEPTED 5 Dec 2026: `requirements.md` (174 FR after the spec review of 6 Dec: CR-01 iOS too, CR-02 no named medical lead, CR-03..CR-14 from Joy's answers, section 8 below), `intent.md`
- Written by: Claude (lead) with 4 spec agents, 6 Figma agents and a fresh-context red team (3 rounds) · Product owner: Joy
- Figma: https://www.figma.com/design/ZwupI8SFRsgTUa8nXdtSSp (11 pages, listed in section 4)
- Code: none yet. No code before "accept spec", then "accept build readiness", then "accept plan" per work package.

## 1. What the product does, in one paragraph
A patient in Bangladesh (first area Barguna) opens the patient app (Android or iPhone, Bangla first), signs up with a phone code and two ticks, adds family members, finds a doctor or joins the instant GP queue, pays in the SSLCommerz sandbox, and has a video or audio consult. The doctor works in a separate doctor app or the web console, writes the prescription with a silent AI co-pilot that drafts notes but never prescribes, and signs it. The patient gets the prescription, medicine reminders, a family health vault, a 7-day call replay, services (pharmacy, lab, nursing on sample partners), Bionic perks and an AI helper that shows emergency help first when it hears danger signs. Admin roles run operations, clinical rules, money, content and reports. Everything runs on test data only.

## 2. How the spec is split (read in this order)
| Part | File | What it fixes | Size |
|---|---|---|---|
| Architecture | `spec/01-architecture.md` | apps, layers, modules, repo layout, call and AI pipeline, queues, storage, environments, gaps (section 13), red-team fixes (section 14) | 16 modules (M16 Health videos added 6 Dec) |
| Data model | `spec/02-data-model.md` | every table, keys, constraints, indexes for the real queries, ledger, audit chain, retention, growth path | 177 tables |
| Permissions and security | `spec/03-permissions-security.md` | 15 roles x actions matrix, sign-in and two-step, consent, emergency access, threat model, concerns C-01..C-22 | 22 concerns |
| Flows | `spec/04-flows.md` | every feature flow step by step, with errors and the screens it touches | 63 flows (FL-01..FL-63) |
| API | `spec/05-api.md` | every endpoint: method, path, who may call, input, output, errors, rate limit, realtime channels | 405 endpoints |
| Screens | `spec/06-screens.md` | every screen: id, FR ids, purpose, actions, states | 315 screens |
| AI | `spec/07-ai.md` | co-pilot and helper: switches, inputs, outputs, safety rules, fake AI first, vendor adapter | 2 AIs |
| Settings and rules | `spec/08-settings-rules.md` | every business value as an admin setting with its default; versioned clinical rule data | 196 settings |
| Concerns | `spec/09-concerns.md` | Joy's 14 decisions (JQ-01..JQ-14), adviser questions, build readiness concerns, accepted risks, assumptions to confirm (part E) | 5 parts |
| Red team | `spec/RED-TEAM-0001.md` | findings RT-01..RT-42 and how each was fixed | 3 rounds |

Screens per surface: patient app PA 109, doctor app DA 59, website and patient web WB 32, doctor console DC 34, admin AD 75, documents DOC 6 (21 new after the spec review of 6 Dec; the Figma check in section 4 is from 5 Dec and counts the 294 before it).

## 3. Design decisions fixed in this spec
- Stack: Flutter workspace (patient_app, doctor_app, packages/core, packages/ui) for Android 10+ (3 GB RAM phones) and iOS 15+; Laravel + PostgreSQL API; React via Inertia for website, doctor console and admin (same Laravel app); LiveKit self-hosted for calls with egress for recordings; small Python AI service (fake AI first, then a vendor adapter); queue + S3-compatible storage. Exact versions come in build readiness.
- Repo: `apps/server`, `apps/mobile/{patient_app,doctor_app,packages/core,packages/ui}`, `services/ai`, `infra/local`, `sdlc`, `design`. Private repo on Joy's GitHub; work on branches, Joy merges.
- Ids: UUID v7 public ids. Money: integer whole taka, shown on screens as "500৳", round half up in one helper, double-entry ledger; refunds are new entries; the doctor's share is clawed back and a negative doctor balance is netted from later earnings.
- Audit: append-only log with a row hash and a daily seal. Consent: versioned records per purpose (methods: in-app tick, caregiver on behalf, patient code, doctor spoken consent).
- Sign-in: patients use a phone code, then PIN or biometric; staff use a phone code, then an authenticator app or PIN; no passwords. A new device always asks the PIN (decision JQ-02). Two-step may be turned off only by patients, family adults, doctors and duty doctors, and only when every role the user holds is on that list (CR-05).
- Instant queue: the server offers each waiting patient to one free duty doctor at a time; auto refund after the maximum wait.
- Payouts: one path only: the doctor asks for a withdrawal, finance pays it in a payout batch.
- Emergency access: duty doctor or supervisor, own shift's case only, 30 minutes, admin alerted, reviewed within 1 day.
- Deletion: clinical and profile data deleted or anonymised; finance and consent rows the law needs stay under a tombstone id.
- Sample data: `sample:seed` and `sample:reset` artisan commands only, refused outside sample mode.
- AI: D1 locked (silent listening, consent at registration). One switch per AI capability. AI never prescribes. Danger signs show emergency help first.
- Language: patient app and website Bangla first; doctor app, console and admin English first; drug names in English capitals; advice in Bangla; Latin digits.

## 4. Figma file (ZwupI8SFRsgTUa8nXdtSSp)
<!-- FIGMA START -->
| Page | Link | Holds |
|---|---|---|
| 00 Cover | [0:1](https://www.figma.com/design/ZwupI8SFRsgTUa8nXdtSSp?node-id=0-1) | cover 87:2, file guide with links to every page 88:30, photo credits (v2 photos 6 Dec, Unsplash / Pexels; Joy + Dr. Moin credits line 112:16) 89:16 |
| 01 Case Study | [76:54177](https://www.figma.com/design/ZwupI8SFRsgTUa8nXdtSSp?node-id=76-54177) | publishable case study, 12 sections CS-00..CS-11 (problem, users, principles, research, structure, 4 journeys, design system, doctor tools, trust, accessibility, what is next) + "The team" block 112:143 (Dr. Chowdhury Md Moin, Founder; Rakibul Hasan Joy, Product and engineering lead); no invented numbers or quotes |
| 02 Brand & Logo | [32:2](https://www.figma.com/design/ZwupI8SFRsgTUa8nXdtSSp?node-id=32-2) | own logo mark, EN + BN wordmark, lockups, app icons (patient teal, doctor night), splash, colours, voice, photo library (v2), CR-12 note 114:52924 (brand comes from admin settings) |
| 03 Design System | [1:2](https://www.figma.com/design/ZwupI8SFRsgTUa8nXdtSSp?node-id=1-2) | v0.3: variables with Light and Night modes, EN + BN text styles, 64 component sets (336 variants) + C12 Rx timing 109:2442 (CR-14) + C13 Health videos 115:20111 (CR-11), warning tokens with Night values, icons, patterns; index design/DESIGN-SYSTEM-INDEX.md |
| 04 Patient App | [1:3](https://www.figma.com/design/ZwupI8SFRsgTUa8nXdtSSp?node-id=1-3) | PA-01..PA-109 (109 screens) + their states; prototype 'Patient main journey' from PA-01 |
| 05 Doctor App | [65:2](https://www.figma.com/design/ZwupI8SFRsgTUa8nXdtSSp?node-id=65-2) | DA-01..DA-59 (59) + states, Night mode; prototypes 'Doctor main journey' (DA-09) and 'Doctor sign-in and app lock (FL-54)' |
| 06 Website | [65:5049](https://www.figma.com/design/ZwupI8SFRsgTUa8nXdtSSp?node-id=65-5049) | WB-01..WB-32 (32) at 1440 + 4 at 390, with states |
| 07 Doctor Console | [65:5050](https://www.figma.com/design/ZwupI8SFRsgTUa8nXdtSSp?node-id=65-5050) | DC-01..DC-34 (34) at 1440x900, with states |
| 08 Admin | [65:3788](https://www.figma.com/design/ZwupI8SFRsgTUa8nXdtSSp?node-id=65-3788) | AD-01..AD-75 (75) for every staff role + 5 phone-width (health worker, partner), 127 state frames |
| 09 Documents | [74:53996](https://www.figma.com/design/ZwupI8SFRsgTUa8nXdtSSp?node-id=74-53996) | DOC-01..DOC-06: A4 prescription (full, minimal, amended, cancelled), receipt, invoice, data export, QR verify (4 results x 2 sizes), payout statement |
| 10 Feature Flows | [76:54167](https://www.figma.com/design/ZwupI8SFRsgTUa8nXdtSSp?node-id=76-54167) | FL-01..FL-63 (FL-55..63 added 6 Dec), every step, decision and error branch, 442 real screen thumbnails linked to their frames |

Checked 6 Dec by script (after the spec review round): exactly these 11 pages in this order; 315/315 screen ids present as frames (PA 109, DA 59, WB 32, DC 34, AD 75, DOC 6); 63/63 flows; every amount written amount-first "500৳" (Joy, 6 Dec; 0 old-format amounts on any page); 0 Bangla digits; no "বায়োহেলথ" left (name shows "BioHealth"). History: 5 Dec check was 294/294 screens, 54/54 flows.
<!-- FIGMA END -->

## 5. Requirements covered
Every FR id maps to the spec parts that design it (01..08), its screens and its flows. "Server only" = no screen by nature (encryption, backups, job runs). Checked by `build/build_spec_trace.py`.

<!-- TRACE START -->
Counts (script `build/build_spec_trace.py`): 174 FR; in a spec part 174/174; with a screen 171 + server only 3 = 174/174; in a flow 172 + server only 2 = 174/174; in the API 174/174; in the data model 174/174.

| FR | Requirement (short) | Spec parts | Screens | Flows |
|---|---|---|---|---|
| FR-FND-01 | have one role-and-permission model used by every app and API | 01 02 03 04 05 06 | AD-03, AD-07, AD-08 | FL-49, FL-53 |
| FR-FND-02 | write an audit log entry for every create/change/delete of health, mo... | 01 02 03 04 05 06 | AD-56 | FL-04, FL-13, FL-31, FL-32 +5 |
| FR-FND-03 | encrypt data in transit (HTTPS/WSS/SRTP) and sensitive fields and fil... | 02 03 04 05 06 | server only | server only |
| FR-FND-04 | turn two-step login ON by default for every user of every role; only... | 01 02 03 04 05 06 08 | PA-11, PA-94, DA-03, DA-47, DA-48, WB-16 +6 | FL-01, FL-02, FL-04, FL-54 |
| FR-FND-05 | rate-limit logins, OTP sends, forms and public APIs | 02 03 04 05 06 08 | PA-03, PA-04, DA-02, WB-14, DC-01, AD-01 | FL-01, FL-02, FL-38 |
| FR-FND-06 | back up the database and files on a schedule and prove a restore | 01 02 03 04 05 06 | AD-59 | FL-48 |
| FR-FND-07 | monitor uptime of web, API, call server and AI service | 01 02 04 05 06 | DA-51, WB-29, AD-59 | FL-48 |
| FR-FND-08 | keep records in FHIR-shaped structures (patient, encounter, observati... | 01 02 04 05 06 | DOC-04 | FL-31 |
| FR-FND-09 | delete data automatically when its retention setting expires, with a... | 01 02 03 04 05 06 08 | AD-32, AD-58 | FL-31, FL-48 |
| FR-FND-10 | keep all data and files movable to a Bangladesh server by configurati... | 01 02 03 04 05 06 | server only | FL-48 |
| FR-FND-11 | run in a sample data mode that seeds and resets the full test data set | 01 02 03 04 05 06 08 | AD-60 | FL-46 |
| FR-FND-12 | detect fraud signals: many accounts per device, repeated refunds, cou... | 01 02 03 04 05 06 08 | AD-24 | FL-03, FL-26 |
| FR-FND-13 | expose one versioned REST API with an OpenAPI description for the apps | 01 02 04 05 06 | server only | server only |
| FR-FND-14 | give an emergency access path that opens a record only with a written... | 02 03 04 05 06 08 | DA-14, DA-15, DC-13, AD-30 | FL-36 |
| FR-FND-15 | in sample data mode, create one ready test login for EVERY role in se... | 01 02 04 05 06 | AD-03, AD-60 | FL-46 |
| FR-ACC-01 | let a patient sign up with phone number and one-time code (in testing... | 02 04 05 06 | PA-03, PA-04, WB-14, AD-61 | FL-01, FL-02, FL-37, FL-39 +1 |
| FR-ACC-02 | hold a patient profile: name, birth date, sex, district/upazila, lang... | 02 04 05 06 | PA-08, PA-84, PA-85, WB-27 | FL-01 |
| FR-ACC-03 | allow dependant profiles inside an account and linked adult accounts... | 01 02 03 04 05 06 08 | PA-17, PA-86, PA-87, PA-90, WB-27 | FL-03, FL-37, FL-40 |
| FR-ACC-04 | let a caregiver act for a patient with an "acting for" bar always vis... | 02 03 04 05 06 | PA-17, PA-90 | FL-09, FL-37, FL-40 |
| FR-ACC-05 | treat a person under the "own account age" (setting, default 16, DR-0... | 01 02 03 04 05 06 08 | PA-17, PA-26, PA-41, PA-87, PA-92, DA-17 | FL-03, FL-09, FL-11, FL-41 |
| FR-ACC-06 | take sign-up consent in at most TWO ticks (DR-02): tick 1 required =... | 02 03 04 05 06 | PA-05, PA-06, PA-96, DA-56, WB-15, DC-02 +2 | FL-01, FL-37, FL-39, FL-43 |
| FR-ACC-07 | take a consent for each consultation (BMDC 5.4), recorded with the co... | 02 03 04 05 06 | PA-28, PA-50, PA-90, DA-57, WB-19, DC-06 +1 | FL-05, FL-06, FL-09, FL-37 +1 |
| FR-ACC-08 | ask for consent again when a consent text changes, at the next login | 01 02 03 04 05 06 | PA-07, WB-15, AD-36 | FL-02, FL-43 |
| FR-ACC-09 | switch every screen between Bangla and English | 01 02 04 05 06 | PA-02, PA-93, DA-47, DC-30 | FL-01, FL-51 |
| FR-ACC-10 | give privacy controls: who sees what in family and with doctors | 02 03 04 05 06 | PA-53, PA-58, PA-90, PA-91, WB-27 | FL-03, FL-19, FL-40 |
| FR-ACC-11 | give data rights: download my data, ask for correction, ask for delet... | 01 02 03 04 05 06 08 | PA-97, WB-27, AD-23, DOC-04 | FL-31 |
| FR-ACC-12 | lock the patient app AND the doctor app with a PIN or fingerprint / f... | 01 02 03 04 05 06 08 | PA-09, PA-10, PA-93, DA-53, DA-54 | FL-01, FL-03, FL-23, FL-51 +1 |
| FR-ACC-13 | list the devices logged in; a new device needs code + PIN | 01 02 03 04 05 06 08 | PA-09, PA-11, PA-95, PA-103, DA-47, DA-49 +3 | FL-02, FL-54 |
| FR-ACC-14 | move an account safely to a new phone number | 02 03 04 05 06 | PA-98, AD-09 | FL-38 |
| FR-ACC-15 | log every consent given or withdrawn | 02 04 05 06 | PA-05, PA-07, PA-93, PA-96, DA-56, AD-57 | FL-01, FL-43, FL-60 |
| FR-ACC-16 | let a family group hold several adults, each with their OWN login, wh... | 01 02 03 04 05 06 08 | PA-10, PA-16, PA-86, PA-88, PA-89, PA-103 +1 | FL-03, FL-41 |
| FR-ACC-17 | show a profile completeness percentage from the fields filled; under... | 02 04 05 06 08 | PA-08, PA-15, PA-84, PA-85 | FL-01 |
| FR-ACC-18 | let a patient (or the family adult for a dependant) withdraw AI liste... | 02 03 04 05 06 07 | PA-96, DA-13, DA-16, DC-06 | FL-31, FL-60 |
| FR-DOC-01 | let a doctor register with BMDC number, degrees, speciality, documents | 02 03 04 05 06 08 | DA-05, DA-06, WB-10, DC-02, AD-10 | FL-23 |
| FR-DOC-02 | approve or reject doctors with a checklist and reason | 02 04 05 06 08 | DA-06, DC-03, AD-10, AD-11 | FL-23 |
| FR-DOC-03 | store credential expiry dates and warn before expiry; block when expi... | 01 02 04 05 06 | DA-09, DA-45, DC-04, DC-26, AD-11, AD-12 | FL-23 |
| FR-DOC-04 | let a doctor set weekly schedules, slot length, breaks, leave | 02 04 05 06 | DA-36, DA-37, DC-17 | FL-24 |
| FR-DOC-05 | run a duty roster with shifts, duty doctors and a supervisor | 01 02 03 04 05 06 | PA-39, DA-10, DA-38, DC-18, DC-19, AD-14 | FL-06, FL-24 |
| FR-DOC-06 | manage departments and specialities | 02 04 05 06 08 | PA-21, DA-05, DC-02, AD-13 | FL-23 |
| FR-DOC-07 | show on every doctor profile: name, qualification, BMDC no., speciali... | 01 02 04 05 06 | PA-21, PA-23, PA-40, PA-43, WB-04, WB-05 +2 | FL-05, FL-06, FL-09, FL-23 |
| FR-DOC-08 | let a doctor be told "credential due" and upload renewals | 01 02 04 05 06 08 | DA-45, DC-26, AD-12 | FL-23 |
| FR-BKG-01 | list doctors with search and filters (speciality, language, fee, avai... | 02 04 05 06 | PA-21, PA-22, WB-04 | FL-05, FL-39 |
| FR-BKG-02 | book a scheduled consult in a free slot; a slot is never double-booked | 01 02 04 05 06 08 | PA-26, PA-32, WB-19 | FL-05, FL-39 |
| FR-BKG-03 | run an instant GP queue to the first free duty doctor, showing the do... | 01 02 03 04 05 06 08 | PA-15, PA-39, PA-40, DA-12, WB-21, DC-19 +1 | FL-06, FL-07, FL-24 |
| FR-BKG-04 | show honest availability: only bookable when a doctor is really on du... | 01 02 04 05 06 | PA-21, PA-23, PA-26, PA-39, DA-10, DA-37 +3 | FL-05, FL-06, FL-24 |
| FR-BKG-05 | let patients reschedule and cancel under settings rules | 01 02 04 05 06 08 | PA-33, PA-34, PA-35, PA-36, WB-22, AD-32 | FL-25, FL-26 |
| FR-BKG-06 | remind before the consult (push, SMS log, in-app) | 01 02 04 05 06 | PA-15, PA-32 | FL-05 |
| FR-BKG-07 | collect a pre-visit symptom form | 02 04 05 06 08 | PA-27, DA-13, WB-19, DC-05 | FL-08 |
| FR-BKG-08 | accept a Bangla voice note at intake (record + play; AI summary in M1... | 02 03 04 05 06 07 08 | PA-13, PA-27, DA-13, WB-19, DC-05 | FL-08 |
| FR-BKG-09 | support referral and second opinion between doctors with the patient'... | 02 04 05 06 | PA-38, DA-31, DC-28 | FL-42 |
| FR-BKG-10 | book an in-person follow-up at a partner clinic | 02 04 05 06 | PA-67, AD-62 | FL-45 |
| FR-BKG-11 | show a danger-sign check at the start of booking; emergency number +... | 02 03 04 05 06 08 | PA-24, PA-25, WB-18, AD-26, AD-65 | FL-05, FL-06, FL-07, FL-34 +2 |
| FR-BKG-12 | apply no-show rules for patient and doctor from settings | 01 02 04 05 06 | PA-34, AD-15, AD-16, AD-32 | FL-10, FL-26 |
| FR-BKG-13 | label each consult: first, follow-up, BMDC follow-up | 02 04 05 06 | PA-26, PA-33, PA-34, PA-60, DA-11, DA-23 +2 | FL-05, FL-12 |
| FR-BKG-14 | let a health worker book and join for a patient as an assisted consult | 02 03 04 05 06 | PA-34, DA-11, AD-15, AD-64, AD-65, AD-66 | FL-37 |
| FR-CALL-01 | hold video consults between patient and doctor on app and browser (Li... | 02 04 05 06 08 | PA-13, PA-14, PA-41, PA-43, DA-07, DA-16 +4 | FL-09, FL-37, FL-39 |
| FR-CALL-02 | hold audio-only consults | 02 04 05 06 | PA-13, PA-44, DA-16, WB-24, DC-06 | FL-09 |
| FR-CALL-03 | fall back to audio automatically when the network is weak | 02 04 05 06 | PA-43, PA-44, PA-47, DA-16, WB-24, DC-06 | FL-10 |
| FR-CALL-04 | reconnect automatically after a drop; if the doctor drops, hold the s... | 01 02 04 05 06 08 | PA-42, PA-47, PA-48, DA-20, DA-21, WB-24 +2 | FL-10 |
| FR-CALL-05 | ring the phone for an incoming call even when the app is closed | 01 02 04 05 06 | PA-12, PA-42, PA-104, DA-07, DA-12, DA-55 | FL-06, FL-09, FL-10, FL-44 |
| FR-CALL-06 | share and view documents during the call | 01 02 03 04 05 06 | PA-46, DA-18, WB-24, DC-06 | FL-09 |
| FR-CALL-07 | text chat during the call, saved to the consult | 01 02 04 05 06 | PA-45, DA-18, WB-24, DC-06 | FL-09 |
| FR-CALL-08 | let invited people join only as registered users with a code (no link... | 02 03 04 05 06 | PA-41, PA-49, PA-50, WB-23 | FL-09 |
| FR-CALL-09 | record the FULL call, start to end, securely on our own server (encry... | 01 02 03 04 05 06 08 | PA-34, PA-99, PA-100, DA-52, DA-57, WB-22 +4 | FL-09, FL-32, FL-62 |
| FR-CALL-10 | measure call quality (bitrate, drops) per consult | 02 04 05 06 | AD-16 | FL-10 |
| FR-CALL-11 | show an in-call checklist to the doctor: say name and degree, confirm... | 02 04 05 06 07 | DA-17, DA-29, DC-06, DC-12 | FL-11 |
| FR-CALL-12 | show the AI/recording indicator only when the indicator switch is on... | 02 04 05 06 07 08 | PA-43, DA-16, WB-24, DC-06, AD-31 | FL-09, FL-50 |
| FR-RX-01 | build an e-prescription: diagnosis, medicines (name in CAPITALS, dose... | 02 04 05 06 | PA-60, DA-23, WB-26, DC-08, DOC-01 | FL-12, FL-63 |
| FR-RX-02 | refuse to sign without a diagnosis | 02 03 04 05 06 | DA-27, DC-10 | FL-12 |
| FR-RX-03 | apply medicine rules from versioned rule data: list O any mode, A vid... | 02 03 04 05 06 07 08 | DA-23, DA-24, DC-08, DC-09, AD-25 | FL-12, FL-34 |
| FR-RX-04 | search a medicine database (sample list now, one import replaces it) | 02 04 05 06 | DA-24, DC-09, AD-25 | FL-12, FL-34 |
| FR-RX-05 | warn on interaction and allergy against the patient's record | 02 04 05 06 | DA-25, DC-08 | FL-12 |
| FR-RX-06 | sign from the doctor's logged-in session (no extra PIN, DR-11); on a... | 02 03 04 05 06 | PA-60, DA-08, DA-27, DA-28, DC-10, DC-32 +2 | FL-12, FL-13 |
| FR-RX-07 | produce a prescription PDF with doctor name, BMDC no., contact | 02 04 05 06 | PA-60, DA-26, WB-26, DC-10, DOC-01 | FL-12, FL-39, FL-63 |
| FR-RX-08 | amend or cancel a signed prescription only with a reason, keeping eve... | 02 04 05 06 | PA-60, PA-61, DA-30, DC-11, DOC-01, DOC-05 | FL-13 |
| FR-RX-09 | order lab tests from the prescription | 02 04 05 06 | PA-60, PA-65, DA-23, DC-08 | FL-12, FL-15 |
| FR-RX-10 | create medicine reminders from the prescription | 01 02 04 05 06 07 08 | PA-15, PA-60, PA-63, PA-64, DA-28 | FL-12, FL-16, FL-63 |
| FR-RX-11 | schedule follow-ups from the prescription | 02 04 05 06 | PA-60, DA-23, DC-08 | FL-12 |
| FR-RX-12 | allow a free report follow-up window after a consult (days = setting) | 02 03 04 05 06 08 | PA-51, PA-71, DA-34, DC-15, AD-32 | FL-17 |
| FR-RX-13 | let the patient choose any pharmacy and consent before a prescription... | 02 03 04 05 06 | PA-62, WB-26 | FL-14 |
| FR-RX-14 | keep the prescription flexible and light for busy doctors: only the l... | 01 02 04 05 06 08 | PA-60, PA-63, DA-23, DA-24, DA-26, DC-08 +2 | FL-12, FL-63 |
| FR-VLT-01 | upload reports and images any time with no size worry for the user: a... | 01 02 03 04 05 06 08 | PA-14, PA-46, PA-55, PA-56, WB-25 | FL-17, FL-18 |
| FR-VLT-02 | keep a per-person vault of reports, prescriptions, consult notes | 02 04 05 06 | PA-53, PA-57, DA-14, WB-25 | FL-12, FL-15, FL-18 |
| FR-VLT-03 | show a health timeline | 02 04 05 06 | PA-54, WB-25 | FL-18 |
| FR-VLT-04 | share chosen items with a doctor, time-limited | 02 03 04 05 06 | PA-27, PA-58, PA-59, DA-13, WB-25 | FL-08, FL-19, FL-42 |
| FR-VLT-05 | show recent items offline on the phone | 01 02 04 05 06 08 | PA-10, PA-19, PA-53 | FL-18 |
| FR-VLT-06 | read printed prescriptions by OCR into the vault (AI) | 02 04 05 06 07 08 | PA-74 | FL-52 |
| FR-VLT-07 | track report values over time with the report's own normal range | 02 04 05 06 | PA-57, PA-72 | FL-52 |
| FR-VLT-08 | keep a wellness log (weight, BP, sugar) | 02 04 05 06 | PA-73 | FL-52 |
| FR-VLT-09 | alert a duty doctor when an uploaded value is in a danger range (medi... | 01 02 03 04 05 06 08 | DA-09, DA-35, DC-04, DC-16, AD-27 | FL-15, FL-44 |
| FR-PAY-01 | take payment through SSLCommerz sandbox (cards, bKash, Nagad inside i... | 01 02 04 05 06 | PA-28, PA-30, PA-31, PA-76, WB-19, WB-20 +1 | FL-05, FL-06, FL-14, FL-15 +1 |
| FR-PAY-02 | support both money models by setting: platform collects and pays doct... | 01 02 04 05 06 08 | AD-32, AD-44 | FL-27, FL-33, FL-59 |
| FR-PAY-03 | refund automatically when the rules say so, to the original method by... | 01 02 04 05 06 | PA-31, PA-36, PA-48, PA-51, PA-82, AD-16 +1 | FL-06, FL-10, FL-21, FL-25 +3 |
| FR-PAY-04 | keep a wallet / credit balance in whole taka; refunds of fee differen... | 02 04 05 06 08 | PA-28, PA-37, PA-82, PA-109, AD-46 | FL-05, FL-26, FL-57 |
| FR-PAY-05 | issue invoices and receipts | 01 02 04 05 06 | PA-31, PA-34, PA-82, PA-83, WB-20, AD-47 +2 | FL-05, FL-45 |
| FR-PAY-06 | reconcile gateway reports against payments | 01 02 04 05 06 08 | AD-43 | FL-28 |
| FR-PAY-07 | calculate and record doctor payouts | 01 02 04 05 06 | DA-41, DA-43, DC-24, AD-44, DOC-06 | FL-27 |
| FR-PAY-08 | store all money as integer WHOLE TAKA with a ledger (no poisha, no fl... | 01 02 04 05 06 | PA-28, AD-41, AD-46, DOC-02 | FL-05, FL-26, FL-27, FL-28 +2 |
| FR-PAY-09 | direct bKash / Nagad gateways | 02 04 05 06 08 | PA-30 | FL-05 |
| FR-PAY-10 | let a doctor withdraw earnings only when the available balance reache... | 01 02 04 05 06 08 | DA-41, DA-42, DC-23, AD-45 | FL-27 |
| FR-PAY-11 | settle a fee difference when a consult is passed to a doctor with a h... | 01 02 04 05 06 08 | PA-28, PA-37, PA-82, PA-109, DA-40, WB-19 +4 | FL-25, FL-57, FL-58 |
| FR-PAY-12 | run reward tokens across the whole service on one token ledger (share... | 01 02 04 05 06 08 | PA-28, PA-29, PA-79, WB-19, AD-72, AD-73 +1 | FL-29, FL-59 |
| FR-NTF-01 | send push notifications (FCM) | 02 04 05 06 08 | PA-12, PA-18, PA-64, PA-93, PA-104, DA-07 +2 | FL-01, FL-12, FL-13, FL-16 +6 |
| FR-NTF-02 | keep a notification centre in app and web | 02 04 05 06 | PA-18, DA-46, WB-28, DC-29, AD-06 | FL-16, FL-22 |
| FR-NTF-03 | send messages from editable templates (push, SMS log, email log) | 02 04 05 06 | AD-37, AD-61 | FL-47 |
| FR-NTF-04 | take complaints / grievances with tracking to closure (BMDC 7.5) | 02 04 05 06 | PA-34, PA-101, WB-13, AD-19 | FL-21, FL-35, FL-53 |
| FR-NTF-05 | offer support chat and a call-back request | 02 04 05 06 | PA-102, WB-13, AD-18 | FL-10, FL-22, FL-25 |
| FR-NTF-06 | after a consult is closed, let the patient give a rating + comment an... | 02 03 04 05 06 08 | PA-23, PA-33, PA-52, DA-50, WB-05, AD-20 | FL-20 |
| FR-NTF-07 | show emergency helplines (list = setting) | 01 02 03 04 05 06 08 | PA-15, PA-25, WB-11, AD-35 | FL-07, FL-44 |
| FR-NTF-08 | show the nearest hospitals by upazila (list = setting) | 01 02 04 05 06 08 | PA-25, WB-11, AD-35 | FL-07 |
| FR-DPT-01 | show the doctor's queue: today, instant, follow-ups | 01 02 04 05 06 | DA-09, DA-11, DC-04 | FL-17 |
| FR-DPT-02 | show the patient's history for the consult (only what the doctor may... | 02 03 04 05 06 | DA-13, DA-14, DC-05, DC-13 | FL-19, FL-36 |
| FR-DPT-03 | hold a post-call workspace: notes, prescription, follow-up, sign | 02 04 05 06 | PA-51, DA-22, DA-29, DC-08, DC-12 | FL-11, FL-12 |
| FR-DPT-04 | keep templates and favourite medicines / advice | 02 04 05 06 | DA-23, DA-32, DC-08, DC-22 | FL-12 |
| FR-DPT-05 | show earnings and payouts | 02 04 05 06 | DA-09, DA-41, DA-43, DC-04, DC-23, DOC-06 | FL-27 |
| FR-DPT-06 | show the doctor's own performance (consults, times, ratings if on) | 01 02 04 05 06 | DA-44, DC-25 | FL-20 |
| FR-DPT-07 | answer doctor-reviewed chats in an inbox | 02 04 05 06 07 | PA-77, DA-33, DC-14 | FL-30 |
| FR-DPT-08 | work in a phone browser for queue, chat and signing (the doctor app F... | 02 04 05 06 | DC-31 | FL-12 |
| FR-DPT-09 | let a doctor in an emergency cancel, pass to another available doctor... | 01 02 04 05 06 08 | PA-37, PA-109, DA-39, DA-40, WB-32, DC-21 +1 | FL-25, FL-57, FL-58 |
| FR-ADM-01 | show an admin dashboard (consults, revenue, queue health, complaints) | 01 02 04 05 06 | AD-04, AD-05 | FL-53 |
| FR-ADM-02 | edit every business setting in section 8 without code, logged | 02 03 04 05 06 08 | AD-02, AD-32, AD-33 | FL-04, FL-20, FL-33, FL-62 |
| FR-ADM-03 | manage medicine rule data and the danger-sign list as versioned data... | 02 03 04 05 06 08 | AD-25, AD-26 | FL-07, FL-34 |
| FR-ADM-04 | manage coverage areas (division, district, upazila) | 02 03 04 05 06 08 | PA-08, PA-20, AD-34 | FL-05 |
| FR-ADM-05 | handle recording requests (older than 7 days) as a tracked manual wor... | 02 03 04 05 06 | PA-99, AD-21 | FL-32 |
| FR-ADM-06 | run quality review of sampled consults (medical lead) | 01 02 03 04 05 06 07 08 | AD-28 | FL-32 |
| FR-ADM-07 | edit website pages and blog (CMS) | 02 04 05 06 | AD-39, AD-40 | FL-47, FL-61 |
| FR-ADM-08 | report and export (CSV/XLSX) on consults, money, doctors, complaints | 01 02 03 04 05 06 | AD-05, AD-55 | FL-28, FL-53 |
| FR-ADM-09 | set brand from settings: product name (default "BioHealth"), Bangla d... | 02 04 05 06 08 | PA-01, WB-01, AD-38, DOC-01 | FL-47, FL-61 |
| FR-ADM-10 | keep a clinical incident log: report, investigate, close | 02 04 05 06 | DC-20, AD-19, AD-29 | FL-21, FL-35 |
| FR-AID-01 | give the doctor a pre-visit AI brief from the form, voice note and hi... | 02 04 05 06 07 08 | DA-13, DC-05 | FL-08 |
| FR-AID-02 | listen silently to the call (D1) and keep a live transcript | 01 02 04 05 06 07 08 | DA-16, DA-19, DC-06 | FL-09, FL-12, FL-60 |
| FR-AID-03 | show doctor-only prompts during the call, behind a switch | 01 02 04 05 06 07 08 | DA-16, DA-19, DC-06, AD-31 | FL-50 |
| FR-AID-04 | draft a SOAP note and a prescription after the call; the doctor edits... | 01 02 04 05 06 07 08 | DA-22, DA-23, DC-08 | FL-12 |
| FR-AID-05 | draft a Bangla care plan for the doctor to approve | 02 04 05 06 07 | DA-23, DC-08 | FL-12 |
| FR-AID-06 | show AI confidence and the source line for each draft item | 02 04 05 06 07 | DA-22, DC-08 | FL-12 |
| FR-AID-07 | track what the doctor changed in AI drafts | 02 04 05 06 07 | DA-22, DC-08 | FL-12 |
| FR-AID-08 | run on a swappable AI vendor, including a self-hosted option | 02 04 05 06 07 08 | AD-31 | FL-50 |
| FR-AIP-01 | answer general health information as a chat, labelled AI | 01 02 04 05 06 07 | PA-75 | FL-30 |
| FR-AIP-02 | help find the right type of doctor by open criteria (never "better do... | 02 04 05 06 07 | PA-75 | FL-30 |
| FR-AIP-03 | read back the patient's own report values with the report's range, be... | 02 04 05 06 07 08 | PA-75 | FL-30, FL-50 |
| FR-AIP-04 | explain in general what a medicine on the patient's own prescription... | 01 02 03 04 05 06 07 08 | PA-60, PA-75 | FL-30 |
| FR-AIP-05 | sort every chat into normal / beyond normal / danger; danger shows th... | 02 04 05 06 07 08 | PA-25, PA-75, AD-26 | FL-07, FL-30, FL-34 |
| FR-AIP-06 | send a chat to a duty doctor in one tap; the doctor replies in own na... | 02 03 04 05 06 07 08 | PA-76, PA-77, DA-33, DC-14 | FL-30 |
| FR-AIP-07 | have one on/off switch per AI capability, defaults per P9 | 02 04 05 06 07 | PA-75, AD-31 | FL-30, FL-50, FL-52, FL-60 |
| FR-SVC-01 | book home lab sample collection with a partner lab | 02 04 05 06 | PA-65, PA-70, PA-78, WB-02, AD-49, AD-62 | FL-15 |
| FR-SVC-02 | deliver lab reports into the vault | 02 04 05 06 | AD-63 | FL-15, FL-44 |
| FR-SVC-03 | order medicines from a partner pharmacy with the patient's consent | 02 04 05 06 | PA-62, PA-70, PA-78, AD-49, AD-62 | FL-14 |
| FR-SVC-04 | book home nursing / physio | 02 04 05 06 | PA-66, PA-70, PA-78, AD-62 | FL-45 |
| FR-SVC-05 | list partner clinics and hospitals | 02 04 05 06 | PA-67, PA-78, WB-12, AD-48 | FL-45 |
| FR-SVC-06 | sell health packages | 02 04 05 06 | PA-68, PA-70, PA-78, WB-02, AD-50 | FL-45 |
| FR-SVC-07 | sell family and corporate plans | 02 03 04 05 06 | PA-68, PA-78, AD-50 | FL-45 |
| FR-SVC-08 | record hospital cashback / insurance claims (partner insurer, sample) | 02 04 05 06 | PA-69, PA-78, AD-51 | FL-45 |
| FR-SVC-09 | manage partners and their users | 01 02 03 04 05 06 | AD-48, AD-62 | FL-14, FL-15, FL-49 |
| FR-SVC-10 | track lab and pharmacy orders in admin | 02 04 05 06 | AD-49, AD-63 | FL-14, FL-15 |
| FR-BNC-01 | link a patient to a (sample) Bionic / Bor de Guna customer by phone w... | 02 04 05 06 08 | PA-80, AD-54 | FL-29 |
| FR-BNC-02 | apply perk tiers (settings) | 02 04 05 06 08 | PA-15, PA-28, PA-29, PA-79, AD-52 | FL-05, FL-29 |
| FR-BNC-03 | keep data one way: perks flow in, health data never flows out | 01 02 03 04 05 06 | PA-80, AD-54 | FL-29 |
| FR-BNC-04 | run coupons and promo codes | 02 04 05 06 | PA-28, PA-29, PA-79, WB-19, AD-53 | FL-05, FL-29 |
| FR-BNC-05 | run invite rewards: the inviter is rewarded only after the invited fr... | 01 02 03 04 05 06 08 | PA-79, PA-81, AD-53 | FL-29 |
| FR-BNC-06 | sort customers into customer types (setting) and give reward tokens o... | 01 02 04 05 06 | PA-28, PA-29, PA-79, WB-19, AD-46, AD-52 +1 | FL-05, FL-29, FL-59 |
| FR-EDU-01 | give patients a Health videos area (patient app and patient web): gen... | 02 04 05 06 08 | PA-15, PA-105, PA-106, PA-107, WB-17, WB-30 +3 | FL-56 |
| FR-EDU-02 | let a doctor publish own health videos from the doctor app or console... | 02 04 05 06 | DA-58, DA-59, DC-33, DC-34 | FL-55 |
| FR-EDU-03 | let admin publish videos from the admin panel and review doctor video... | 02 04 05 06 08 | DA-58, DC-33, AD-67, AD-68, AD-69 | FL-55 |
| FR-EDU-04 | show the publisher on every video (doctor name + BMDC no., or the com... | 02 04 05 06 08 | PA-107, DA-59, WB-31, DC-34, AD-69 | FL-55, FL-56 |
| FR-EDU-05 | let admin unpublish a video and let patients report one; reports reac... | 02 04 05 06 | PA-107, PA-108, WB-31, AD-67, AD-70 | FL-56 |
| FR-EDU-06 | store videos on our own storage with size and length limits (settings... | 01 02 04 05 06 08 | PA-107, DA-59, WB-31, DC-34, AD-68, AD-71 | FL-55, FL-56 |
| FR-WEB-01 | show a public website (services, doctors, how it works, FAQ) from the... | 02 03 04 05 06 | WB-01, WB-02, WB-03, WB-06, AD-39 | FL-39, FL-47, FL-61 |
| FR-WEB-02 | publish a health blog | 02 04 05 06 | WB-07, WB-08, AD-40 | FL-47 |
| FR-WEB-03 | show legal pages with placeholder texts marked draft | 02 04 05 06 | PA-06, WB-09, AD-39 | FL-47 |
| FR-WEB-04 | let patients book and take calls on the website | 02 04 05 06 | WB-17, WB-22, WB-30 | FL-09, FL-39 |
| FR-WEB-05 | deliver the patient app for Android AND iOS from the same Flutter cod... | 02 04 05 06 | PA-01 | FL-01 |
| FR-WEB-06 | work in a low-data mode (smaller images, audio-first) | 02 04 05 06 08 | PA-15, PA-19, PA-93, PA-105, WB-27, WB-30 | FL-51, FL-56, FL-61 |
| FR-WEB-07 | follow easy-use design: large text option, plain Bangla, few steps | 02 04 05 06 08 | PA-02, PA-93, WB-01 | FL-01, FL-51 |
| FR-WEB-08 | deliver a SEPARATE doctor app for Android AND iOS (CR-01) (queue, cal... | 01 02 03 04 05 06 | DA-01, DA-02, DA-04 | FL-23 |
<!-- TRACE END -->

## 6. Not in this spec
Deployment and hosting (the team does it by hand), the Bangladesh server, real doctors and patients, licences and legal answers, store accounts, prices, the final name, publishing the case study. Every price, fee, limit and period is a setting with a sample default.

## 7. Gate
- [x] Accepted by Joy ("accept spec") on 6 Dec 2026, 14:25 Dhaka, in chat. Form saved 11:11 (gate "accept with changes"); all JQ-01..JQ-14 answered; changes applied as CR-03..CR-14. The dearer-doctor pass follows the default shown to him before the gate word (the patient agrees on screen first; FR-PAY-11). Assumptions AS-01..AS-08 (spec/09 part E) stand as defaults until he changes one.
- [x] CRs from the answers written into `requirements.md` section 12 (CR-03..CR-14, 6 Dec) and carried through the spec (section 8).
- [x] Figma updated for the spec review (21 new screens, changed screens in `spec/06-screens.md` section 11, flows FL-55..FL-63): checked 6 Dec, 315/315 screens, 63/63 flows (section 4).
- [ ] Dr. Moin has seen `SPEC-SUMMARY-0001.pdf` (ideas and approval, through Joy).

## 8. Spec review round 6 Dec

Joy answered JQ-01..JQ-14 on 6 Dec 2026 (`SPEC-REVIEW-0001.html`). Nine took the recommendation (JQ-02, 04, 05, 06, 07, 08, 09, 10, 14); five changed (JQ-01, 03, 11, 12, 13) and became CRs; four new CRs came with the answers. Detail per answer: `spec/09-concerns.md` part A.

| CR | What Joy decided | Where it landed |
|---|---|---|
| CR-03 | doctor app gets the same app lock and account PIN (word "proposed" dropped) | 01 gap 14 closed; 02 users.pin_hash; 04 FL-23 step 6, FL-54; 06 DA-53, DA-54 |
| CR-04 | invite reward paid after the friend's first paid purchase (word "proposed" dropped) | 04 FL-29 step 8; 06 PA-81, AD-53; 08 `invite.reward_tokens` 6,000 = BDT 50 |
| CR-05 | only PAT, FAD, DOC, DUT may turn two-step off; a user needs every role on the list | 02 user_two_factor rule + role trigger; 03 M02 row, RT-05 closed; 01 TwoStepRoleGuardJob; 04 FL-04 steps 1 and 7; 06 PA-94, DA-48, DC-30, AD-01, AD-08; 08 `two_step.roles_may_disable` |
| CR-06 | medicine explainer ON in the test build, within his D4 words | 07 section 7.2 explainer block and 7.4 row; 04 FL-30 step 6; 06 PA-60, PA-75; 08 `helper.medicine_explainer` true; 09 C-13 (adviser check before real patients) |
| CR-07 | AI listening can be withdrawn alone, service continues (FR-ACC-18) | 02 consents purpose ai_listening, consults.ai_listening_allowed; 05 `PUT /profiles/{id}/ai-listening`; 07 rule 4; 04 FL-60, FL-31; 06 PA-96, DA-13, DA-16, DC-06 |
| CR-08 | pass to a cheaper doctor: difference to the wallet; dearer: patient agrees, wallet first, then pay now, else a due on the next booking (FR-PAY-11) | 02 patient_dues, account 1200, posting rows 18a to 18e, checkouts purpose fee_difference; 05 pass-offer and dues endpoints; 01 PassOfferLapseJob; 04 FL-25 step 3a, FL-57, FL-58; 06 PA-37, PA-82, PA-109, WB-32, DA-40, DC-21, AD-75; 08 section 2.19 |
| CR-09 | tokens platform-wide, 120 tokens = BDT 1 by default, earn rules, usage (loyalty) tiers, redeem rounds down (FR-PAY-12) | 02 token_earn_rules, loyalty_tiers, loyalty_status, token book only until redeem; 03 C-22; 05 earn rules and loyalty endpoints; 01 TokenEarnJob, LoyaltyRecomputeJob; 04 FL-29, FL-59; 06 PA-28, PA-29, PA-79, WB-19, AD-72, AD-73; 08 `tokens.per_taka` 120, `loyalty.*` |
| CR-10 | video recording is the default; admin may change it per speciality or consult type; no presets | 02 recording_mode_rules, consults.recording_mode_source; 05 recording-mode-rules endpoints; 01 recording design; 04 FL-62; 06 AD-74, AD-32; 08 `recordings.default_mode` |
| CR-11 | health videos by doctors and the company (FR-EDU-01..06) | 02 module M16 (5 tables); 03 M16 matrix, threats T57 to T61; 05 M16 (16 endpoints) + doctor videos (5); 01 TranscodeHealthVideoJob, `health-videos` bucket; 04 FL-55, FL-56; 06 PA-105..108, DA-58, DA-59, WB-30, WB-31, DC-33, DC-34, AD-67..71; 08 section 2.20 |
| CR-12 | brand fully from settings; empty Bangla name shows "BioHealth" | 02 M11 brand note; 05 `/meta/app-config`, `/admin/brand/preview`; 01 BrandTheme; 04 FL-47 step 5, FL-61; 06 AD-38; 08 `brand.name_bn`, `brand.colour_tokens` |
| CR-13 | build order: website, then patient app, then doctor app | 01 inputs and build order note; 06 inputs line; carried into Stage 3a build readiness |
| CR-14 | prescription timing pictograms; doctor picks timing kind (before food with minutes, after food, with food, bedtime) and dose marks morning-noon-night | 02 prescription_items timing_kind, timing_minutes, dose_morning, dose_noon, dose_night; 05 prescription PUT; 07 reminders; 04 FL-63; 06 DA-23, DA-24, DA-26, DC-08, DC-09, PA-60, PA-63, DOC-01; Figma component "Rx timing" 109:2442 |

ASSUMPTIONS kept from Joy's answers (marked in the files): doctor videos need admin approval while admin's own uploads publish at once; on a dearer pass the patient agrees on screen first; declining or lapsing falls back to the original doctor's cancel / reschedule path; an open due is added to the next booking, which cannot confirm until it is paid. Further assumptions made in this round, for Joy to confirm, are listed in `spec/09-concerns.md` part E, AS-01..AS-08 (fee difference = list fee difference, wallet credit capped at money paid; loyalty per paying account; perk and loyalty discounts do not stack; a new token value re-values open tokens at once; videos for signed-in patients only, no comments; a bedtime dose rings at 22:00).

Open for the accountant: C-22 (token value posts in the money book only at redeem).
