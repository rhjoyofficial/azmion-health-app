# Requirements: Azmion health app (working name Dorodi), full feature build on test data

- Change folder: `sdlc/0001-health-app-build/` · Tier: T2 · Stage: 1a Requirement analysis · Product owner: Joy
- Sources read (nothing below is asked again where a source answers it): `00-SOURCE-INPUT-2026-12-03.md` (his notes), `ANSWERS-2026-12-03.md` (54 answers, ids A1-K2), decisions D1 + D2, research R1-R5 (BMDC 2020 guideline read directly), audit 4 Dec (61 findings), Figma v0.1 (ZwupI8SFRsgTUa8nXdtSSp), feature list (F1-F144 + audit-added A1-A18), build form defaults P1-P21 and K1-K6 (5 Dec), his 5 Dec direction.
- Source tags used below: `F12` = feature 12, `A3` = audit-added feature 3, `ans E1` = his 3 Dec answer, `D1` = locked decision, `BMDC 7.4` = guideline section, `P8` = build-form question, `DR-05` = decision in section 10, `JR mm04` = Joy's review note of 5 Dec on that section (form `health-app-requirements-0001-review.json`, saved 14:07 Dhaka).
- Status: ACCEPTED with changes, 5 Dec 2026 (gate below). His review changes are applied in place and listed in section 12a.

## 1. Purpose and scope
A telemedicine system for Bangladesh (first area Barguna) run by Azmion: patients and families book and hold video/audio consultations with registered doctors, receive signed e-prescriptions, keep a family health record, use services (lab, medicine, nursing, packages) and Bionic / Bor de Guna perks; doctors get an AI co-pilot, patients an AI helper. This change builds EVERY feature below on test data and tests it. Deployment, real users, legal and prices are out of scope (section 11).
Apps: patient app and a SEPARATE doctor app (DR-16), each for Android and iPhone (CR-01), both from one Flutter codebase with shared packages, website (public + patient web), doctor console (web, also works on a phone browser), admin panel (web), AI service, call server.

## 2. Roles and permissions
| Role | Who | May |
|---|---|---|
| Patient (account holder) | registered adult | own profile, family profiles, booking, calls, vault, payments, AI helper, complaints, data rights |
| Family adult | each adult of a family group, own login (FR-ACC-16) | own profile; co-manage the family's dependant profiles |
| Dependant profile | child (under 16, setting) or permitting adult inside a family | no login; acted for by the family adults |
| Caregiver (linked adult) | registered user linked to a patient | act for the patient within the sharing the patient chose (F4, P1) |
| Doctor | registered, BMDC no. verified, approved | own schedule, queue, consults, prescriptions, history of own patients, templates, earnings |
| Duty doctor | doctor on the roster for a shift | instant GP queue, doctor-reviewed chats, "send to duty doctor" cases, critical value alerts |
| Duty supervisor | senior doctor per shift (A17) | oversee the shift queue, reassign, clinical incident entry |
| Health worker | assisted-consult staff (P18) | book and join for a patient, recorded as assisted |
| Partner user | lab, pharmacy, nursing, clinic staff | see and update only orders sent to their partner |
| Operations staff | Azmion support | complaints, support chat, recording requests, doctor approval (if granted) |
| Finance staff | Azmion finance | reconciliation, refunds, doctor payouts, reports |
| Content editor | Azmion marketing | website CMS, blog, message templates (never patient data) |
| Medical lead | a named doctor, appointed later (none needed now, CR-02); until then Admin holds this role on sample data | medicine rule data, danger-sign list, AI rule text, quality review |
| Admin (super) | Joy / named admin | everything incl. roles, settings, AI settings, brand |
| Approver (read) | management (Dr. Moin) | dashboards and reports, read only |

Rules: permissions are checked at the server on every action and every record (no ID guessing); a doctor sees a patient's record only for a consult with that patient, a share the patient gave, or an emergency access with a reason (A16); content editors and marketing never see health data (F83); every role is a configurable permission set (F106).

## 3. Functional requirements
Priority: M = Must for this build, S = Should, C = Could (built behind a switch, may slip). Every item is built on test data.

### M01 Foundation and security
| ID | The system shall | Pri | Source | Acceptance |
|---|---|---|---|---|
| FR-FND-01 | have one role-and-permission model used by every app and API | M | F106 | a role without a permission gets 403 on API and UI for 10 sampled actions |
| FR-FND-02 | write an audit log entry for every create/change/delete of health, money, consent and role data (who, when, what, before/after) | M | F131 | each sampled action appears in the audit log with before/after |
| FR-FND-03 | encrypt data in transit (HTTPS/WSS/SRTP) and sensitive fields and files at rest | M | F129 | packet capture shows no plain text; DB column holds ciphertext |
| FR-FND-04 | turn two-step login ON by default for every user of every role; only patients, family adults, doctors and duty doctors may turn it off for their own account (setting "roles that may turn it off", default = those four, CR-05); every other staff role keeps it on; turning off and on is logged; a new device still asks the PIN (FR-ACC-13) | M | F130, JR mm01, CR-05 | a new user of each role gets the second step; a patient or doctor can turn it off only with the current second step and leaves an audit row; a supervisor, admin or finance user finds no off switch |
| FR-FND-05 | rate-limit logins, OTP sends, forms and public APIs | M | F137 | the 6th OTP request in the window is refused with a clear message |
| FR-FND-06 | back up the database and files on a schedule and prove a restore | M | F135 | restore of last backup into a scratch DB matches row counts |
| FR-FND-07 | monitor uptime of web, API, call server and AI service | S | F136 | stopping a service raises an alert within 5 minutes |
| FR-FND-08 | keep records in FHIR-shaped structures (patient, encounter, observation, medication request, document) | M | F138, ans J1 | export of one consult validates against the FHIR R4 shape used |
| FR-FND-09 | delete data automatically when its retention setting expires, with a deletion log | M | F134, ans E1 | a record past retention (test clock) is gone and the log shows it |
| FR-FND-10 | keep all data and files movable to a Bangladesh server by configuration only | M | F133, ans F3 | storage and DB endpoints change in config with no code change |
| FR-FND-11 | run in a sample data mode that seeds and resets the full test data set | M | F144 | one command seeds; one resets |
| FR-FND-12 | detect fraud signals: many accounts per device, repeated refunds, coupon abuse; accounts of one family group sharing a phone (FR-ACC-16) are NOT a fraud signal | S | F124, JR mm01 | seeded abuse pattern appears in the fraud queue; 3 family adults on one phone do not |
| FR-FND-13 | expose one versioned REST API with an OpenAPI description for the apps | M | F139, ans J1 | OpenAPI file validates; the app uses only documented endpoints |
| FR-FND-14 | give an emergency access path that opens a record only with a written reason, logged and reviewable | M | A16 | access without a reason is refused; with a reason it is logged |
| FR-FND-15 | in sample data mode, create one ready test login for EVERY role in section 2 (15 roles), listed in the seed file (never in chat) | M | JR gate | after seeding, each role's test login signs in and sees only its own menus |

### M02 Accounts, family and consent
| ID | The system shall | Pri | Source | Acceptance |
|---|---|---|---|---|
| FR-ACC-01 | let a patient sign up with phone number and one-time code (in testing the code shows in a log screen) | M | F1, K6 | new number + code creates an account |
| FR-ACC-02 | hold a patient profile: name, birth date, sex, district/upazila, language, allergies, conditions; optional address and NID number | M | F2, A4, P4 | profile saves; NID optional |
| FR-ACC-03 | allow dependant profiles inside an account and linked adult accounts with chosen sharing | M | F3, P1 | holder sees only what each profile allows |
| FR-ACC-04 | let a caregiver act for a patient with an "acting for" bar always visible | M | F4 | every caregiver action is logged as "acting for" |
| FR-ACC-05 | treat a person under the "own account age" (setting, default 16, DR-05) as a child: guardian books and joins; at that age the profile may move to its own account | M | P5, BMDC 5.2.3, JR DR-05 | a child booking without a guardian is refused; at 16 (test clock) the move is offered |
| FR-ACC-06 | take sign-up consent in at most TWO ticks (DR-02): tick 1 required = terms, privacy, call recording + AI listening (D1); tick 2 optional = product improvement + offers; each tick saved with its text version; the consent list is data, so it can be split later without code | M | F5, P2, D1, JR DR-02 | consent log holds 1 or 2 rows with versions; sign-up shows no more than 2 ticks |
| FR-ACC-07 | take a consent for each consultation (BMDC 5.4), recorded with the consult | M | F6 | a call cannot start without the consult consent row |
| FR-ACC-08 | ask for consent again when a consent text changes, at the next login | M | A9 | version bump forces re-consent |
| FR-ACC-09 | switch every screen between Bangla and English | M | F7 | all strings come from translation files; no missing key |
| FR-ACC-10 | give privacy controls: who sees what in family and with doctors | M | F8 | a hidden item is not visible to the linked adult |
| FR-ACC-11 | give data rights: download my data, ask for correction, ask for deletion (tracked to closure) | M | F9 | export file holds the patient's records; request reaches ops queue |
| FR-ACC-12 | lock the patient app AND the doctor app with a PIN or fingerprint / face (same account PIN, CR-03) | M | A1, CR-03 | either app opened from background asks for PIN or biometric |
| FR-ACC-13 | list the devices logged in; a new device needs code + PIN | M | A2 | second phone login shows on the list; can be logged out |
| FR-ACC-14 | move an account safely to a new phone number | M | A3 | change needs codes on old or support check, logged |
| FR-ACC-15 | log every consent given or withdrawn | M | F132 | consent history shows each change with time and version |
| FR-ACC-16 | let a family group hold several adults, each with their OWN login, who all manage the family's dependant profiles (max members per family = setting); several family accounts may be logged in on one phone with a quick account switch | M | F3, JR mm01 | 2 adults of one family both book for the same child; switching accounts on one phone asks the app lock, not a new sign-up |
| FR-ACC-17 | show a profile completeness percentage from the fields filled; under 100% shows a "complete your profile" prompt | S | JR DR-04 | filling the missing fields moves the bar to 100% and the prompt goes |
| FR-ACC-18 | let a patient (or the family adult for a dependant) withdraw AI listening alone, as its own consent purpose per person, and keep using the service; the doctor then works without AI for that person; D1 stays (consent at registration, no per-call prompt) | M | JQ-04, CR-07 | after withdrawal the next consult runs with no transcript or AI draft and the consent history shows the change |

### M03 Doctors and schedules
| ID | The system shall | Pri | Source | Acceptance |
|---|---|---|---|---|
| FR-DOC-01 | let a doctor register with BMDC number, degrees, speciality, documents | M | F96 | application reaches the approval queue |
| FR-DOC-02 | approve or reject doctors with a checklist and reason | M | F107 | unapproved doctor cannot be booked |
| FR-DOC-03 | store credential expiry dates and warn before expiry; block when expired | M | A5 | expired doctor is hidden from booking |
| FR-DOC-04 | let a doctor set weekly schedules, slot length, breaks, leave | M | F97 | slots appear in the directory |
| FR-DOC-05 | run a duty roster with shifts, duty doctors and a supervisor | M | F98, A17 | instant queue routes only to rostered duty doctors |
| FR-DOC-06 | manage departments and specialities | M | F110 | a new speciality shows in search |
| FR-DOC-07 | show on every doctor profile: name, qualification, BMDC no., speciality, languages, fee, next free time (BMDC 7.2) | M | F11, BMDC 7.2 | all fields visible on profile and in call header |
| FR-DOC-08 | let a doctor be told "credential due" and upload renewals | S | A5 | upload resets the warning after approval |

### M04 Find and book
| ID | The system shall | Pri | Source | Acceptance |
|---|---|---|---|---|
| FR-BKG-01 | list doctors with search and filters (speciality, language, fee, availability, sex) sorted by soonest available | M | F10, F12, P17 | filters combine; default sort = soonest |
| FR-BKG-02 | book a scheduled consult in a free slot; a slot is never double-booked | M | F13 | two parallel bookings of one slot: one wins, one is refused |
| FR-BKG-03 | run an instant GP queue to the first free duty doctor, showing the doctor's name and BMDC no. before the call | M | F14, P13, ans C1 | queue assigns; patient sees doctor identity first |
| FR-BKG-04 | show honest availability: only bookable when a doctor is really on duty; live waiting time | M | F15 | no slot shown for a doctor on leave |
| FR-BKG-05 | let patients reschedule and cancel under settings rules | M | F16 | rule from settings decides refund |
| FR-BKG-06 | remind before the consult (push, SMS log, in-app) | M | F17 | reminders at the setting times |
| FR-BKG-07 | collect a pre-visit symptom form | M | F18 | doctor sees it before the call |
| FR-BKG-08 | accept a Bangla voice note at intake (record + play; AI summary in M12) | M | F19 | doctor can play the note |
| FR-BKG-09 | support referral and second opinion between doctors with the patient's consent | S | F20 | referral creates a booking request for the second doctor |
| FR-BKG-10 | book an in-person follow-up at a partner clinic | C | F21 | booking reaches the partner queue |
| FR-BKG-11 | show a danger-sign check at the start of booking; emergency number + nearest hospital first, then a duty doctor | M | F68, A12, P6 | a ticked danger sign stops booking and shows the emergency screen |
| FR-BKG-12 | apply no-show rules for patient and doctor from settings | M | A14 | no-show (test clock) applies the set fee/refund |
| FR-BKG-13 | label each consult: first, follow-up, BMDC follow-up | M | A8 | label shows on consult and prescription |
| FR-BKG-14 | let a health worker book and join for a patient as an assisted consult | S | P18 | consult record shows "assisted by" |

### M05 Calls
| ID | The system shall | Pri | Source | Acceptance |
|---|---|---|---|---|
| FR-CALL-01 | hold video consults between patient and doctor on app and browser (LiveKit, self-hosted) | M | F30, P20 | two devices connect and see/hear each other |
| FR-CALL-02 | hold audio-only consults | M | F31 | audio call works with camera off |
| FR-CALL-03 | fall back to audio automatically when the network is weak | M | F32 | throttled network drops video, keeps audio |
| FR-CALL-04 | reconnect automatically after a drop; if the doctor drops, hold the slot and offer call-back under settings; after any dropped call the doctor records whether the patient got enough service (yes / no + note), and that answer drives the call-back and refund rules | M | F33, A10, P7, JR DR-07 | network cut of 20 s reconnects; doctor drop path follows settings; "no" opens a call-back or refund, "yes" closes the consult |
| FR-CALL-05 | ring the phone for an incoming call even when the app is closed | M | F34 | closed app rings on the test phone |
| FR-CALL-06 | share and view documents during the call | M | F35 | uploaded file opens for both |
| FR-CALL-07 | text chat during the call, saved to the consult | M | F36 | chat lines saved |
| FR-CALL-08 | let invited people join only as registered users with a code (no link guests) | M | F37, P3 | link without login is refused |
| FR-CALL-09 | record the FULL call, start to end, securely on our own server (encrypted, separate audio/video tracks per person); default mode = audio + video for every speciality and consult type; admin may change the mode for any speciality or consult type (setting, no preset exceptions, CR-10); patient replay 7 days, stream only; admin / operations may review any recording for service and call quality, every view logged with a reason (DR-23) | M | F38, ans E1, P8, JR mm05, CR-10 | recording plays; download blocked; day 8 patient replay refused; an admin quality view leaves a log row with the reason; changing one speciality to audio only records audio only for its next consult |
| FR-CALL-10 | measure call quality (bitrate, drops) per consult | S | F39 | quality line stored per consult |
| FR-CALL-11 | show an in-call checklist to the doctor: say name and degree, confirm patient age and identity, adult present for a child | M | A13 | consult cannot close until checklist done |
| FR-CALL-12 | show the AI/recording indicator only when the indicator switch is on (default off) | M | F50, D1 | switch on shows indicator; off hides it |

### M06 Prescription
| ID | The system shall | Pri | Source | Acceptance |
|---|---|---|---|---|
| FR-RX-01 | build an e-prescription: diagnosis, medicines (name in CAPITALS, dose, route, duration), tests, advice in Bangla | M | F53, F46, BMDC 5.7 | PDF shows all parts, drug names in capitals |
| FR-RX-02 | refuse to sign without a diagnosis | M | F55, BMDC 5.7.4 | sign without diagnosis is refused |
| FR-RX-03 | apply medicine rules from versioned rule data: list O any mode, A video only, B follow-up rules, blocked never | M | F54, F109 | a blocked drug cannot be added; an A drug in an audio consult is refused |
| FR-RX-04 | search a medicine database (sample list now, one import replaces it) | M | F56, P19 | search finds sample brands and generics |
| FR-RX-05 | warn on interaction and allergy against the patient's record | S | F57 | seeded pair gives a warning |
| FR-RX-06 | sign from the doctor's logged-in session (no extra PIN, DR-11); on a phone the doctor may add fingerprint / face as an optional quick confirm; add a QR code that verifies the prescription online | M | F58, P11, JR DR-11 | a logged-in doctor signs in one tap; a signed-out session cannot sign; QR page shows "valid" for a real one, "not found" for a fake |
| FR-RX-07 | produce a prescription PDF with doctor name, BMDC no., contact | M | F59, BMDC 7.2 | PDF fields present |
| FR-RX-08 | amend or cancel a signed prescription only with a reason, keeping every version | M | A7 | version history shows both |
| FR-RX-09 | order lab tests from the prescription | M | F60 | order shows in the patient's lab list |
| FR-RX-10 | create medicine reminders from the prescription | M | F61, ans D4 | reminders at dose times |
| FR-RX-11 | schedule follow-ups from the prescription | M | F62 | follow-up booking created |
| FR-RX-12 | allow a free report follow-up window after a consult (days = setting) | M | F63, P14 | report upload in window reaches the doctor free |
| FR-RX-13 | let the patient choose any pharmacy and consent before a prescription is sent to one | M | BMDC 5.7.5, ans I1 | sending needs a consent tap |
| FR-RX-14 | keep the prescription flexible and light for busy doctors: only the legal minimum is required (diagnosis, medicines; FR-RX-02/07), everything else optional; the PDF is a clean, well-organised, light design on A4 by default (paper size = setting) and prints only the sections that have content; under each medicine line a row of simple timing pictograms (medicine, clock, meal) shows when to take it, e.g. "30 min before food", drawn print-safe in black and white (CR-14) | M | JR mm06, CR-14 | a prescription with only diagnosis + 1 medicine signs and prints on one A4 page with no empty sections; a "30 min before food" line prints the medicine, clock and meal pictograms under it |

### M07 Health record vault
| ID | The system shall | Pri | Source | Acceptance |
|---|---|---|---|---|
| FR-VLT-01 | upload reports and images any time with no size worry for the user: a large file is first reduced automatically (image and PDF compression to the setting target), the user sees the reduced preview, confirms, and only then the final upload happens; file types from settings | M | F22, JR mm07 | a 15 MB phone photo is reduced, previewed, confirmed and stored under the target size; a refused type shows a message |
| FR-VLT-02 | keep a per-person vault of reports, prescriptions, consult notes | M | F23 | items grouped by person |
| FR-VLT-03 | show a health timeline | M | F24 | timeline in date order |
| FR-VLT-04 | share chosen items with a doctor, time-limited | M | F28 | doctor sees shared items only in the window |
| FR-VLT-05 | show recent items offline on the phone | S | F29 | airplane mode still opens last items |
| FR-VLT-06 | read printed prescriptions by OCR into the vault (AI) | C | F25 | sample photo yields medicines |
| FR-VLT-07 | track report values over time with the report's own normal range | C | F26, ans D3 | chart of a seeded value |
| FR-VLT-08 | keep a wellness log (weight, BP, sugar) | C | F27 | entries chart |
| FR-VLT-09 | alert a duty doctor when an uploaded value is in a danger range (medical lead's list) | S | A11 | seeded critical value raises an alert |

### M08 Payments (sandbox)
| ID | The system shall | Pri | Source | Acceptance |
|---|---|---|---|---|
| FR-PAY-01 | take payment through SSLCommerz sandbox (cards, bKash, Nagad inside it) | M | F86, ans G6, K1 | sandbox payment confirms the booking |
| FR-PAY-02 | support both money models by setting: platform collects and pays doctors, or doctor fee passed through | M | F91, ans G1, P12 | switching the setting changes the ledger lines |
| FR-PAY-03 | refund automatically when the rules say so, to the original method by default | M | F88 | doctor no-show triggers a sandbox refund |
| FR-PAY-04 | keep a wallet / credit balance in whole taka; refunds of fee differences land here; usable at checkout (CR-08) | M | F89, CR-08 | credit used at checkout; a fee-difference refund shows in the wallet ledger |
| FR-PAY-05 | issue invoices and receipts | M | F90 | PDF receipt per payment |
| FR-PAY-06 | reconcile gateway reports against payments | M | F112 | mismatch shows in a queue |
| FR-PAY-07 | calculate and record doctor payouts | M | F113, F103 | payout run lists each doctor's amount |
| FR-PAY-08 | store all money as integer WHOLE TAKA with a ledger (no poisha, no floats); every fee, percentage or split is rounded to whole taka by one shared rule (half up), so totals always add up | M | NFR rule, JR s4 | ledger sums match payments to the taka; a 7.5% fee on BDT 499 is stored as BDT 37 |
| FR-PAY-09 | direct bKash / Nagad gateways | C | F87 | built behind a switch on their sandbox if available |
| FR-PAY-10 | let a doctor withdraw earnings only when the available balance reaches the minimum withdrawal amount (setting), like a freelance marketplace | M | JR mm08 | a withdrawal below the minimum is refused with the amount still needed; at or above it the request reaches finance |
| FR-PAY-11 | settle a fee difference when a consult is passed to a doctor with a higher fee: the patient sees the new doctor and the new fee first; the difference is taken from the wallet first, then paid now, or else recorded as a due; an open due is added to the patient's next booking and must be paid with it (ASSUMPTION: the patient agrees on screen before a higher-fee pass becomes final; declining keeps the original doctor's cancel / reschedule path) | M | JQ-11, CR-08 | higher-fee pass with enough wallet takes it from the wallet; with no wallet and no payment it records a due; the next booking's total shows the due and cannot confirm without it |
| FR-PAY-12 | run reward tokens across the whole service on one token ledger (shared with FR-BNC-06): token value is a setting (default 120 tokens = 1 taka); admin sets earn rules by payment amount, doctor, consult type, service and transaction type; admin sets usage-based discount tiers (for example by spend or paid consults in a period) so frequent patients get a discount, like ride-hailing loyalty; at redeem the amount rounds DOWN to whole taka and only the tokens needed are spent | M | JQ-12, CR-09 | a paid consult earns tokens by the rule; 250 tokens at 120 = 1 taka redeem BDT 2 and spend 240; reaching a tier applies its discount on the next booking; the token ledger balances |

### M09 Notifications, trust and support
| ID | The system shall | Pri | Source | Acceptance |
|---|---|---|---|---|
| FR-NTF-01 | send push notifications (FCM) | M | F141, K2 | test phone receives a push |
| FR-NTF-02 | keep a notification centre in app and web | M | F95 | all sent items listed |
| FR-NTF-03 | send messages from editable templates (push, SMS log, email log) | M | F120 | template change shows in the next message |
| FR-NTF-04 | take complaints / grievances with tracking to closure (BMDC 7.5) | M | F93, F116 | complaint gets an id and status |
| FR-NTF-05 | offer support chat and a call-back request | M | F94 | message reaches the support inbox |
| FR-NTF-06 | after a consult is closed, let the patient give a rating + comment and the doctor (optional) give feedback about the consult; nothing is published instantly: every review waits in the admin approval queue; public display behind a switch, default OFF (DR-17) | M | F92, P17, JR mm04 | a closed consult offers the review form; an unapproved review is not visible; approved + switch on shows it |
| FR-NTF-07 | show emergency helplines (list = setting) | M | F71, ans D5 | list shows on the emergency screen |
| FR-NTF-08 | show the nearest hospitals by upazila (list = setting) | M | A15 | Barguna upazila shows its hospitals |

### M10 Doctor portal
| ID | The system shall | Pri | Source | Acceptance |
|---|---|---|---|---|
| FR-DPT-01 | show the doctor's queue: today, instant, follow-ups | M | F99 | queue updates live |
| FR-DPT-02 | show the patient's history for the consult (only what the doctor may see) | M | F100 | non-shared items hidden |
| FR-DPT-03 | hold a post-call workspace: notes, prescription, follow-up, sign | M | F47 | consult closes only after sign or "no prescription" |
| FR-DPT-04 | keep templates and favourite medicines / advice | M | F102 | template fills the prescription |
| FR-DPT-05 | show earnings and payouts | M | F103 | figures match the payout run |
| FR-DPT-06 | show the doctor's own performance (consults, times, ratings if on) | S | F104 | numbers match the data |
| FR-DPT-07 | answer doctor-reviewed chats in an inbox | M | F101, F70 | chat answered in doctor's name |
| FR-DPT-08 | work in a phone browser for queue, chat and signing (the doctor app FR-WEB-08 is the main phone route) | M | A18, P16 | all three done on a phone screen |
| FR-DPT-09 | let a doctor in an emergency cancel, pass to another available doctor, or reschedule a booked consult (with a reason); the patient gets a notification at once and a customer-care call task is created to phone the patient; on a pass the fee difference follows FR-PAY-11 (lower fee = difference into the wallet; higher fee = the patient pays it) (CR-08) | M | JR mm10, CR-08 | each of the 3 actions notifies the patient and puts a call task in the support queue; a passed consult appears in the new doctor's queue; a pass to a cheaper doctor puts the difference in the wallet |

### M11 Admin and settings
| ID | The system shall | Pri | Source | Acceptance |
|---|---|---|---|---|
| FR-ADM-01 | show an admin dashboard (consults, revenue, queue health, complaints) | M | F105 | numbers match the data |
| FR-ADM-02 | edit every business setting in section 8 without code, logged | M | F108, ans K2 | change appears in the audit log and takes effect |
| FR-ADM-03 | manage medicine rule data and the danger-sign list as versioned data (medical lead) | M | F109 | new version applies to new prescriptions only |
| FR-ADM-04 | manage coverage areas (division, district, upazila) | M | F111, ans I2 | booking outside coverage shows a message |
| FR-ADM-05 | handle recording requests (older than 7 days) as a tracked manual workflow | M | F117, ans E1 | request goes request > approve > deliver > close |
| FR-ADM-06 | run quality review of sampled consults (medical lead) | S | F118 | reviewer score stored |
| FR-ADM-07 | edit website pages and blog (CMS) | M | F119, F126 | page change visible on the site |
| FR-ADM-08 | report and export (CSV/XLSX) on consults, money, doctors, complaints | M | F122 | export matches screen totals |
| FR-ADM-09 | set brand from settings: product name (default "Dorodi"), Bangla display name (empty = "Dorodi" is shown in Bangla screens too), logo, and colours as design tokens; every app, the website, consoles and PDFs read them at run time, so one change shows everywhere without a new release (CR-12) | M | F123, P21, CR-12 | changing the primary colour or the name in settings changes the apps, site and PDF on next load; Bangla screens show "Dorodi" until a Bangla name is set |
| FR-ADM-10 | keep a clinical incident log: report, investigate, close | M | A6 | incident moves through statuses |

### M12 The two AIs (fake AI first, then a test vendor; test data only)
| ID | The system shall | Pri | Source | Acceptance |
|---|---|---|---|---|
| FR-AID-01 | give the doctor a pre-visit AI brief from the form, voice note and history | M | F40 | brief shows before the call |
| FR-AID-02 | listen silently to the call (D1) and keep a live transcript | M | F41, F42, D1 | transcript appears for an acted call |
| FR-AID-03 | show doctor-only prompts during the call, behind a switch | S | F43, P10 | switch off = no prompts |
| FR-AID-04 | draft a SOAP note and a prescription after the call; the doctor edits and signs | M | F44, F45 | nothing reaches the patient unsigned |
| FR-AID-05 | draft a Bangla care plan for the doctor to approve | M | F46 | approved text goes on the prescription |
| FR-AID-06 | show AI confidence and the source line for each draft item | M | F48 | each item shows its transcript line |
| FR-AID-07 | track what the doctor changed in AI drafts | M | F49 | diff stored per consult |
| FR-AID-08 | run on a swappable AI vendor, including a self-hosted option | M | F51, F52, ans E2 | vendor changed in settings, same tests pass |
| FR-AIP-01 | answer general health information as a chat, labelled AI | M | F64, D2 | answer carries the AI label |
| FR-AIP-02 | help find the right type of doctor by open criteria (never "better doctor" opinions) | M | F65, D2 | finder returns doctors by criteria |
| FR-AIP-03 | read back the patient's own report values with the report's range, behind a switch default OFF | S | F66, ans D3, P9 | switch off = refused politely |
| FR-AIP-04 | explain in general what a medicine on the patient's own prescription is for, as a helpful guide, and set dose-time alarms / reminders from that prescription; never start, stop or change a dose (his D4 words); switch default ON in this test build (CR-06; adviser check C-13 before real patients) | M | F67, ans D4, CR-06 | a "what is this medicine for" question gets a general answer with the AI label; a dose-change question is refused with a doctor link; a reminder is set from the prescription |
| FR-AIP-05 | sort every chat into normal / beyond normal / danger; danger shows the emergency screen FIRST | M | D2, F68 | seeded danger phrase triggers the emergency screen |
| FR-AIP-06 | send a chat to a duty doctor in one tap; the doctor replies in own name | M | F69, F70, BMDC 7.4 | reply shows doctor name + BMDC no. |
| FR-AIP-07 | have one on/off switch per AI capability, defaults per P9 | M | F121, P9 | each switch tested on and off |

### M13 Services (sample partners)
| ID | The system shall | Pri | Source | Acceptance |
|---|---|---|---|---|
| FR-SVC-01 | book home lab sample collection with a partner lab | M | F72 | order reaches the partner user |
| FR-SVC-02 | deliver lab reports into the vault | M | F73 | partner upload appears in the patient vault |
| FR-SVC-03 | order medicines from a partner pharmacy with the patient's consent | M | F74, BMDC 5.7.5 | order needs consent; reaches pharmacy |
| FR-SVC-04 | book home nursing / physio | S | F75 | order reaches partner |
| FR-SVC-05 | list partner clinics and hospitals | S | F76 | list by area |
| FR-SVC-06 | sell health packages | S | F77 | package purchase in sandbox |
| FR-SVC-07 | sell family and corporate plans | S | F78, F79 | plan grants member benefits |
| FR-SVC-08 | record hospital cashback / insurance claims (partner insurer, sample) | C | F80, R1 IDRA | claim record flows to partner |
| FR-SVC-09 | manage partners and their users | M | F114 | partner user sees only own orders |
| FR-SVC-10 | track lab and pharmacy orders in admin | M | F115 | order statuses visible |

### M14 Bionic perks (sample shop)
| ID | The system shall | Pri | Source | Acceptance |
|---|---|---|---|---|
| FR-BNC-01 | link a patient to a (sample) Bionic / Bor de Guna customer by phone with consent | M | F81 | link shows perk tier |
| FR-BNC-02 | apply perk tiers (settings) | M | F82 | tier discount applies at checkout |
| FR-BNC-03 | keep data one way: perks flow in, health data never flows out | M | F83 | no API returns health data to the shop side |
| FR-BNC-04 | run coupons and promo codes | M | F84 | coupon applies within its rules |
| FR-BNC-05 | run invite rewards: the inviter is rewarded only after the invited friend's first paid purchase (CR-04) | S | F85, CR-04 | a sign-up alone credits nothing; the friend's first paid sandbox purchase credits the inviter once |
| FR-BNC-06 | sort customers into customer types (setting) and give reward tokens on shop purchases, kept in the one token ledger of FR-PAY-12 and usable on later purchases (earn rule, token value, expiry = settings) | M | JR mm14, CR-09 | a sandbox purchase adds tokens; the next checkout can spend them; the token ledger balances |

### M16 Health videos (CR-11)
| ID | The system shall | Pri | Source | Acceptance |
|---|---|---|---|---|
| FR-EDU-01 | give patients a Health videos area (patient app and patient web): general videos about health, life and lifestyle, by topic and language, streamed, with a low-data option | M | CR-11 | a patient browses by topic and plays a video; low-data mode plays the smaller version |
| FR-EDU-02 | let a doctor publish own health videos from the doctor app or console (title, topic, language, cover image) | M | CR-11 | a doctor upload appears in the admin review list |
| FR-EDU-03 | let admin publish videos from the admin panel and review doctor videos before patients see them (ASSUMPTION: doctor videos need admin approval, like reviews FR-NTF-06) | M | CR-11 | an unapproved doctor video is not visible to patients; approval publishes it; admin's own upload publishes at once |
| FR-EDU-04 | show the publisher on every video (doctor name + BMDC no., or the company) and the line "general information, not personal medical advice" | M | CR-11, BMDC 7.4 | each video page shows publisher and the line |
| FR-EDU-05 | let admin unpublish a video and let patients report one; reports reach admin | S | CR-11 | a report shows in the admin queue; unpublished video disappears for patients |
| FR-EDU-06 | store videos on our own storage with size and length limits (settings), make a smaller low-data version, stream only | S | CR-11 | an upload over the limit is refused with the limit shown |

### M15 Website and apps
| ID | The system shall | Pri | Source | Acceptance |
|---|---|---|---|---|
| FR-WEB-01 | show a public website (services, doctors, how it works, FAQ) from the CMS | M | F125 | pages render, no ad pixels |
| FR-WEB-02 | publish a health blog | S | F126 | post visible |
| FR-WEB-03 | show legal pages with placeholder texts marked draft | M | F127 | pages show "draft" mark |
| FR-WEB-04 | let patients book and take calls on the website | M | F128 | full journey in a browser |
| FR-WEB-05 | deliver the patient app for Android AND iOS from the same Flutter code (CR-01) | M | F140, K5, CR-01 | APK and iOS build install and run the journey on a real phone each |
| FR-WEB-06 | work in a low-data mode (smaller images, audio-first) | S | F142 | low-data switch reduces page weight |
| FR-WEB-07 | follow easy-use design: large text option, plain Bangla, few steps | M | F143 | usability checklist passed per screen |
| FR-WEB-08 | deliver a SEPARATE doctor app for Android AND iOS (CR-01) (queue, calls, chat, prescription and sign, earnings), built from the same Flutter codebase and shared packages as the patient app | M | JR DR-16 | doctor app installs beside the patient app (Android and iPhone) and runs a full consult; a patient login is refused in the doctor app |

## 4. Business rules
| ID | Rule | Source | Fixed / SETTING |
|---|---|---|---|
| BR-01 | AI listening consent = registration only; no per-call AI prompt (consult consent FR-ACC-07 is separate) | D1, BMDC 5.4 | fixed |
| BR-02 | AI never prescribes or counsels on its own; anything patient-specific goes to a doctor who replies in own name (default switches) | BMDC 7.4, D2 | switches (company decides) |
| BR-03 | A doctor must be registered, approved and in date to be bookable | BMDC 3, A5 | fixed |
| BR-04 | Prescription needs a diagnosis; drug names in capitals; medicine list rules from rule data | BMDC 5.7 | rule data (medical lead) |
| BR-05 | Patient may use any pharmacy; consent before a prescription goes to one | BMDC 5.7.5 | fixed |
| BR-06 | Child (under the own-account age, default 16) only with an identified adult | BMDC 5.2.3, JR DR-05 | fixed rule, SETTING (age) |
| BR-07 | Recordings kept 5 years then auto-deleted; patient replay 7 days; older = manual request | ans E1 | SETTING |
| BR-08 | Every price, fee, platform %, shift rate, refund and no-show rule, perk, coupon = setting | ans K2, G2, C2 | SETTING |
| BR-09 | Health data never feeds marketing; no ad pixels in apps or patient pages | F83 | fixed |
| BR-10 | Danger signs always show emergency help first | D2, A12 | list = medical lead data |
| BR-11 | Every money amount in integer whole taka (BDT, no poisha), rounded half up by one shared rule, with a ledger | global rule, JR s4 | fixed |
| BR-12 | Dates DD/MM/YYYY, time Asia/Dhaka; digits Latin by default | P15, his rule | SETTING (digits) |
| BR-13 | Signed prescriptions are never edited, only amended/cancelled with a reason | A7 | fixed |
| BR-14 | Services only within the coverage area (Bangladesh territory) | BMDC 3.4, ans I2 | SETTING (areas) |

## 5. Non-functional requirements
| ID | Requirement |
|---|---|
| NFR-01 Security | OWASP ASVS level 2 practices; server-side authorisation on every record; secrets only in .env (Joy fills); signed webhooks; session timeout for staff (setting) |
| NFR-02 Privacy | health data = sensitive (Data Protection Act 2026); purpose + retention stated per data type; access logged; minimum data to partners |
| NFR-03 Performance | API p95 under 500 ms and page interactive under 3 s on a mid Android phone on 4G, measured with the seeded data |
| NFR-04 Calls | call joins in under 5 s; audio holds at 32 kbps; reconnect within 20 s |
| NFR-05 Availability | design for 99.5% (measured only after deployment); every service has a health endpoint |
| NFR-06 Devices | Android 10+ phones (API 29) with 3 GB RAM (DR-24; Flutter itself supports API 24 and up, checked 5 Dec); iPhone on iOS 15+ (Flutter's supported floor, checked 5 Dec; CR-01); Chrome, Edge, Firefox, Safari latest two versions; doctor console from 360 px wide |
| NFR-07 Language | Bangla and English everywhere; Bangla fonts render correctly on screen and in PDFs |
| NFR-08 Accessibility | WCAG 2.2 AA contrast and touch targets 44 px; text scale up to 130% without breaking |
| NFR-09 Audit | audit log and consent log cannot be edited by any role |
| NFR-10 Scalability | stateless app servers, queues for slow work, storage S3-compatible; document what breaks at 10x and 100x in spec |
| NFR-11 Maintainability | layered code, global components reused, tests on every money and clinical rule, each module demo-able alone |
| NFR-12 Testability | every FR has an automated test or a scripted manual check; seed data covers every FR |

## 6. Data requirements (full model in spec.md)
Main entities: account, person profile (patient / dependant), link and sharing, device, consent + versions, doctor + credential + documents, speciality, schedule + slot, roster + shift, booking, consult (type, assisted, checklist), call session + recording tracks + transcript, form + voice note, prescription + versions + items + signature + QR, medicine + rule data versions, lab order, vault item, timeline entry, payment + ledger + refund + wallet + invoice + payout, notification + template, complaint, support thread, review, partner + partner user + order, package + plan + member, Bionic link + perk tier + coupon + invite, AI job + draft + edit diff + switch, incident, emergency access, setting + history, role + permission, audit log, coverage area, hospital list, helpline list.
Sensitive marks: every clinical entity, recordings, transcripts, consents. Retention: setting per type (default 5 years, BR-07).

## 7. External interfaces
| Service | Use | Mode now | If down |
|---|---|---|---|
| LiveKit (self-hosted, on this PC) | calls, recordings | local | booking shows "call service unavailable", slot held |
| SSLCommerz | payments | sandbox (K1) | booking stays unpaid, retry |
| SMS gateway | codes, reminders | none: log screen (K6) | n/a |
| Firebase FCM | push | test project (K2) | in-app centre still holds the message |
| AI provider | the two AIs | fake AI first, test vendor later (K3), made-up data | drafts marked "AI unavailable", doctor works manually |
| Email | receipts, staff mail | local mail catcher | queue retries |
| Bionic shop | perks | sample shop data only | perks skipped, checkout works |

## 8. Settings catalogue (admin, no code; every change logged)
Product name, Bangla display name, logo, colour tokens (CR-12) · roles that may turn off two-step (CR-05) · token value, earn rules, usage discount tiers (CR-09) · dues on fee difference (CR-08) · recording mode per speciality and consult type (CR-10) · health video limits and approval (CR-11) · languages and default digits · coverage areas · specialities · consult types and fees per speciality · platform fee % · payment model (a/b) · refund rules · no-show rules · slot hold time after a doctor drop · reschedule/cancel windows · reminder times · follow-up window days · retention per data type · patient replay days · upload size/types · OTP limits · AI switches per capability + vendor · AI indicator switch · ratings switch · danger-sign list (medical lead) · medicine rule data (medical lead) · helplines · nearest hospitals per upazila · perk tiers · coupons · invite reward · packages and plans · shift rates · payout schedule · message templates · session timeout · low-data defaults · max members per family · own-account age (16) · upload compression target · prescription paper size (A4) · doctor minimum withdrawal amount · customer types · token expiry · consent texts and versions.

## 9. Test data
20 sample doctors across 8 specialities with "Sample" BMDC numbers, some expiring; 50 patients with families (children, linked adults, a caregiver); a duty roster for a week; 200 sample medicines with O / A / B-1 / B-2 / blocked tags; a sample danger-sign list; sample reports with normal and critical values; 2 partner labs, 2 pharmacies, 1 nursing partner, 2 clinics; sample packages and plans; a sample Bionic customer list with tiers; Barguna upazilas with sample hospitals and helplines; sample prices in every setting; acted call scripts in Bangla for AI tests; one ready test login per role, all 15 roles (FR-FND-15, his gate note); families with 2 and 3 adults sharing one phone; a doctor balance just under and just over the minimum withdrawal; large sample photos and PDFs for the compression test.

## 10. Decisions (all 25 CLOSED by Joy, 5 Dec 2026; my recommendation unless marked CHANGED or ADDED)
| ID | Question | Decision |
|---|---|---|
| DR-01 | Family: profile inside an account, or linked account? | Both (children need profiles; adults need their own login and privacy) |
| DR-02 | Sign-up consent: one tick or separate? | ADDED: at most two ticks (required: terms + privacy + recording/AI; optional: improvement + offers), each with its text version; consent list is data so it can be split later (FR-ACC-06) |
| DR-03 | Guests by link? | No; registered users with a code only (keeps the consent model whole) |
| DR-04 | Patient identity | Phone code + doctor's check in the call; NID optional; ADDED: profile completeness % with a prompt under 100% (FR-ACC-17) |
| DR-05 | Children | CHANGED: under 16 = guardian books and joins; at 16 move to own account; age is a setting (FR-ACC-05, BR-06) |
| DR-06 | Danger signs | Emergency number + nearest hospital first, then duty doctor; sample list until the medical lead's |
| DR-07 | Call drops | Reconnect > audio > doctor calls back; hold and refund rules are settings; ADDED: the doctor records whether the patient got enough service, which drives call-back / refund (FR-CALL-04) |
| DR-08 | Recording | CHANGED by his M05 note: full call recorded on our server, audio + video by default, mode per speciality setting; replay 7 days, stream only (FR-CALL-09) |
| DR-09 | Patient AI scope | Every capability built, each with a switch; defaults: info + doctor finder ON, own-condition to duty doctor, report reader OFF |
| DR-10 | Doctor live prompts | Build behind a switch after the after-call drafts work |
| DR-11 | Prescription signing | CHANGED: the logged-in doctor session signs (no PIN); optional fingerprint / face on the phone; QR + BMDC no.; amend/cancel with reason and versions (FR-RX-06) |
| DR-12 | Money model | Build both behind a setting, sandbox only, wallet included |
| DR-13 | Instant GP | First free duty doctor, identity shown before the call |
| DR-14 | Messages outside a call | No open chat; follow-up window + doctor-reviewed chat only |
| DR-15 | Digits | Latin by default; Bangla digits as a setting |
| DR-16 | Doctor console on phone | CHANGED: separate doctor Android app from the shared Flutter code; web console stays (FR-WEB-08) |
| DR-17 | Ratings | Build with moderation, switch OFF; sort by soonest available |
| DR-18 | Assisted consults | Build the health-worker role (module 13) |
| DR-19 | Medicine list | 200-item sample with list tags; one import replaces it |
| DR-20 | Call technology | LiveKit only for the build; Agora only in a comparison trial |
| DR-21 | Name | "Dorodi" as a setting |
| DR-22 | Default language per app | Patient app + website Bangla first; doctor console + admin English first; prescription: Bangla advice, drug names in English capitals (doctors write in English; BMDC capitals rule) |
| DR-23 | Who may watch a recording | Patient (7 days), the consult's doctor, medical lead; CHANGED by his M05 note: admin / operations may review for service and call quality, every view logged with a reason (FR-CALL-09) |
| DR-24 | Supported phones | CHANGED: Android 10+ (API 29) with 3 GB RAM (Flutter supports API 24+, checked 5 Dec; LiveKit minimum checked in build readiness) (NFR-06) |
| DR-25 | Performance targets | As NFR-03 / NFR-04 (measurable on the seed data; adjust after the Barguna network test) |

## 11. Out of scope and assumptions
Out of scope now (his 5 Dec word): deployment and hosting, Bangladesh server, real doctors and patients, licences and legal answers (adviser and medical-lead sheets parked), store accounts, real prices, final name and trademark, publishing the case study, the real medicine database, real SMS, real AI vendor contract.
- ASSUMPTION: no link to the live ERP or live shops; sample shop data. If wrong: an integration work package is added.
- ASSUMPTION: testing on a real Android phone over USB (BIOS virtualization off). If wrong: an emulator after he turns it on.
- ASSUMPTION: "Must" = needed for the full journey and the rules; "Could" items are built behind switches and may be cut by Joy at a module gate without a CR.
- Admin (M11): Joy will add more admin needs later (JR mm11); each one comes in as a CR below, so nothing already accepted is reopened.

## 12a. Review round 1 changes (applied before acceptance, from his form of 5 Dec)
New: FR-FND-15 (test login per role), FR-ACC-16 (family adults, own logins, account switch on one phone), FR-ACC-17 (profile %), FR-RX-14 (light A4 prescription, flexible fields), FR-PAY-10 (doctor minimum withdrawal), FR-DPT-09 (doctor emergency cancel / pass / reschedule + care call), FR-BNC-06 (customer types + reward tokens), FR-WEB-08 (separate doctor app); role "Family adult".
Changed: FR-FND-04 (two-step on for all, user may turn off), FR-FND-12 (family on one phone is not fraud), FR-ACC-05 + BR-06 (age 16), FR-ACC-06 (max two ticks), FR-CALL-04 (doctor service answer), FR-CALL-09 (full call recorded, admin quality review), FR-NTF-06 (post-consult reviews, admin approval, now Must), FR-RX-06 (session signing), FR-VLT-01 (auto-reduce, preview, confirm), FR-PAY-08 + BR-11 (whole taka), NFR-06 (Android 10+), DR-02/04/05/07/08/11/16/23/24, settings catalogue, test data.
Read as (Joy corrects at the intent review if wrong): his note on "FR-FND-12" is the family-on-one-phone need, so it landed in FR-ACC-16 and as an exception in FR-FND-12; "15-16" = 16; "pass" = hand to another doctor; "tokens" = reward points on purchases.

## 12. Change log after acceptance
| CR | Date | Change | Asked by / OK | Affects |
|---|---|---|---|---|
| CR-01 | 5 Dec 2026 | Build iPhone (iOS) versions of BOTH apps now, not later: a Mac and an iPhone are available; patient app first, then doctor app | Joy, intent review form 14:47 (his words: "I wanna build for Android + IOS both. i have both device no problem") | section 1, FR-WEB-05, FR-WEB-08, NFR-06 |
| CR-02 | 5 Dec 2026 | No named medical lead now (Dr. Newton dropped from the project for now); the role stays in the system, Admin holds it on sample data | Joy, chat 5 Dec ("no need dr. newton now") | section 2 roles |
| CR-03 | 6 Dec 2026 | The doctor app gets the same app lock as the patient app (PIN or biometric, same account PIN); screens DA-53, DA-54 | Joy, spec review JQ-05 (recommended) | FR-ACC-12 |
| CR-04 | 6 Dec 2026 | Invite reward paid only after the friend's first paid purchase, not at sign-up | Joy, spec review JQ-06 (recommended) | FR-BNC-05 |
| CR-05 | 6 Dec 2026 | Two-step: only patients, family adults, doctors and duty doctors may turn it off; all other staff keep it on | Joy, spec review JQ-01 CHANGED (his words: "doctors and patients can do turn off, others are not, cause their roles if too important") | FR-FND-04 |
| CR-06 | 6 Dec 2026 | Medicine explainer ships ON (test build) within his D4 limits: general purpose of a medicine on the own prescription + dose reminders, never a dose change | Joy, spec review JQ-03 CHANGED ("as i said" = his 3 Dec answer D4) | FR-AIP-04 |
| CR-07 | 6 Dec 2026 | A patient may withdraw AI listening alone and keep the service; D1 unchanged | Joy, spec review JQ-04 (recommended) | FR-ACC-18 (new) |
| CR-08 | 6 Dec 2026 | Pass to another doctor: lower fee = difference into the app wallet; higher fee = patient pays (wallet first, then pay now, else a due added to the next booking) | Joy, spec review JQ-11 CHANGED (his words: "lower fee differences refunds in app wallet, if higher patient must pay it, or with will dedcut from wallet, or show dues, next book patient must pay with that amount") | FR-DPT-09, FR-PAY-04 (now Must), FR-PAY-11 (new) |
| CR-09 | 6 Dec 2026 | Reward tokens across the whole service: value set by admin (default 120 tokens = 1 taka), earn rules by payment, doctor, type and transaction, usage-based discount tiers like ride-hailing apps; redeem rounds down to whole taka | Joy, spec review JQ-12 CHANGED (his words: "we default set 120 token = 1 taka ... how much he taking our service based on that we make discount for that patient, like Uber") | FR-PAY-12 (new), FR-BNC-06 |
| CR-10 | 6 Dec 2026 | Video recording is the default for every speciality; admin can change the mode for any type; no audio-only presets | Joy, spec review JQ-13 CHANGED ("Keep video as the default. admin can change it for any type.") | FR-CALL-09 |
| CR-11 | 6 Dec 2026 | NEW module Health videos: patients watch general health and lifestyle videos; doctors publish their own; admin publishes from the admin panel | Joy, spec review overview note | M16 FR-EDU-01..06 (new) |
| CR-12 | 6 Dec 2026 | Brand fully from settings (name, colours, logo change everywhere at once); the name shows "Dorodi" in Bangla screens too until admin sets a Bangla name | Joy, spec review Figma pages 02 + 04 notes | FR-ADM-09 |
| CR-13 | 6 Dec 2026 | Build order: website first, then the patient app, then the doctor app (replaces "patient app first" in CR-01 and intent) | Joy, spec review Figma page 06 note ("we will first complete, website then app") | build order in build-readiness, CR-01 |
| CR-14 | 6 Dec 2026 | Prescription: timing pictograms (medicine, clock, meal) under each medicine line, print-safe | Joy, spec review Figma page 09 note | FR-RX-14 |
| CR-15 | 9 Dec 2026 | (1) Site map: new Figma page "11 Site Map", organised like the BDG ERP site map reference (structure only, not its names): one card per area titled "Surface - Area", grid by surface, under each card a tree of every screen (spec/06 ids) with its states, sheets and dialogs; cross-cutting cards for sign-in, navigation, empty states. (2) Multi-level collapsible sidebar on the web work areas: admin panel, doctor console, signed-in patient web. Public website keeps a top menu; both phone apps keep bottom tabs. Sidebar = 3 levels (group > item > sub-item), each group folds, the whole bar folds to an icon rail, each user's choice is remembered, items shown per role (AD-03), a slide-out drawer at 360 wide. Done now in Figma in parallel with WP-02 to WP-05; built in code in WP-06 (layouts). | Joy, 9 Dec 2026 (his words: "here is a reference of a site map, i do not want the names, just a reference, how organised I want" and "Also multi-level sidebar, collapsable."); choices picked 9 Dec: "Web work areas", "3 levels, remembered", "New Figma page now" | spec/06 (AD-03, section 0 global components, section 8 Figma pages), DESIGN-PLAN page list, WP-06 |
| CR-16 | 13 Dec 2026 | Product name is **Dorodi** and in Bangla **দরদী** (Joy, chat 13 Dec: "দরদী in bangla"); Bangla screens, Bangla wordmark and Bangla lockups show দরদী, English ones Dorodi (this sets the CR-12 Bangla display name default). Replaced everywhere: code, config, local infra (Docker project, image, database, user, file buckets), CI, every document, the Figma file (all 12 pages; restore point "Before rename to Dorodi") and the brand PNGs (re-exported from the Figma masters). Doctor app home label "Dorodi Dr" (fits the store label length). This row keeps the one mention of the old working name, BioHealth, for the record. Name clearance (trademark, domain, store) not checked: still open | Joy, chat 13 Dec ("Fully replace name BioHealth to 'Dorodi'") | name everywhere; FR-ADM-09 default value |
| CR-17 | 19 Dec 2026 | Working domain is **dorodi.azmion.com** until a domain of Dorodi's own is bought. DNS: A record `dorodi` in the Cloudflare zone azmion.com to the KVM 4 server 200.234.43.59, DNS only (not proxied), created 19 Dec 2026; the certificate comes from the server's own resolver at deploy. The public deploy sets `APP_URL=https://dorodi.azmion.com`; `TRUSTED_HOSTS` lists only names beyond it (plan-WP-07 B-N2H). Nothing is served there before the deploy work package. Moving later to a Dorodi domain = a new `APP_URL`, the old name in `TRUSTED_HOSTS` for a while and a 301 from it. Checked the same day: Google Safe Browsing shows no unsafe content for azmion.com (it was listed as deceptive on 3 Dec 2026, the day it was registered, and was clear by about 7 Dec). The old landing page on biohealth.website stays as it is; retiring it or sending it to the new name is the deploy work package's call | Joy, chat 19 Dec ("for now make a subdomain dorodi.azmion.com") | WP-25 (deploy, infra), every link the server builds from `APP_URL` (SMS links, e-mail links, the freeze link) |
| CR-18 | 19 Dec 2026 | A web session has an absolute lifetime besides its idle limit: **staff 12 hours, patient web 30 days** from sign-in; then the person signs in again (the second step follows the existing rules). Both are settings in the catalogue (`session.staff_absolute_hours`, default 12; `session.patient_web_absolute_days`, default 30), each with a floor and a ceiling, step-up to change. Closes the open question of verifier round 2 of WP-07 ("no absolute web-session lifetime in the spec"). Built as its own small work package WP-07b after WP-07 is merged, so WP-07's verified head does not move | Joy, chat 19 Dec ("follow recommendations", on the recommendation: staff 12 hours, patient web 30 days) | FR-FND sign-in, NFR-01, settings catalogue, WP-07b |
| CR-19 | 19 Dec 2026 | Some health videos are public: a per-video flag (default off, set by a content editor with the publish right) lets anyone watch that video without signing in; signed-in patients see all. A public video still streams through a short-lived signed address, on its own rate limit, with no autoplay, no tracking and the general-information note under it | Joy, plan questions form 19 Dec, W5 ("Yes. Some videos are public.") | M16 videos (CR-11), FR-WEB public pages, plan-WP-10 |
| CR-20 | 19 Dec 2026 | The home page shows "Get the app" buttons now, each labelled "Coming soon" and not a link until an admin saves that platform's store address (two settings); then that button is the real link | Joy, form 19 Dec, W6 ("Shown with a coming soon label", note "when available show the real with link") | FR-WEB home page, settings catalogue, plan-WP-10 |
| CR-21 | 19 Dec 2026 | Blog posts have topics (an admin-managed list in Bangla and English, up to 3 per post) and the blog filters by one topic; the default order stays newest first | Joy, form 19 Dec, W9 ("Yes", note "default: Newest first") | FR-WEB-03 blog, CMS tables, plan-WP-10 |
| CR-22 | 19 Dec 2026 | Doctors may upload documents as PDF from day one, besides JPG and PNG. PDFs with active content or encryption are refused; size and page caps are settings; staff get them only as a download through a short-lived signed link. A virus scanner is carried to the infra work package | Joy, form 19 Dec, D5 ("PDF too, from day one.") | M04 doctor onboarding, plan-WP-11, WP-25 |
| CR-23 | 19 Dec 2026 | Documents required before a doctor is approved: BMDC registration, a degree certificate, NID, a specialist certificate (when applying with a speciality other than general practice) and a background document (CV); the types are an admin-managed list, so more can be added and made required | Joy, form 19 Dec, D7 ("BMDC registration, One degree certificate, NID, Specialist certificate, Other: Background and more, also from system it can be increased") | M04 doctor onboarding, plan-WP-11 |
| CR-24 | 19 Dec 2026 | Duty shift swaps in the system: a doctor asks, operations, the supervisor or an admin approves or declines, the roster changes on approval, and the doctors and every patient whose booking is touched are notified (the patient may keep the booking with the new doctor or cancel with a full refund). Read from his note on the D8 answer; that reading confirmed by Joy 19 Dec ("follow recommendations") | Joy, form 19 Dec, D8 note ("doc request, from admin part approve, notify get doctors and patients with proper system") | M04 duty roster, M05 booking, notifications, plan-WP-11 |
| CR-25 | 19 Dec 2026 | The 30-day reapply wait and the 180-day wipe of a rejected doctor application run by themselves, and an approver may decide otherwise for one application at any time, with a reason and an audit row; the longest keep is a setting (default 5 years) | Joy, form 19 Dec, D10 note ("if authority want can take decision anytime ... all work default if authority do not take any actions") | M04 doctor onboarding, data retention, plan-WP-11 |
| CR-26 | 19 Dec 2026 | A doctor's fee request works as an offer with counter-offers (like Fiverr's custom offers, without commission or escrow): doctor proposes inside the fee range, admin accepts, counters or declines, doctor answers a counter; one open offer at a time; full history both sides see; an accepted fee applies from a stated date, never to bookings already made | Joy, form 19 Dec, D11 note ("make sure it work like Fiverr system.") | M04 doctor fees, plan-WP-11 |
| CR-27 | 19 Dec 2026 | A departed doctor's name and registration number are kept 5 years (setting, default 5); a lawyer's confirmation before real use is advised and does not block the build | Joy, form 19 Dec, D12 ("Number of years: 5") | data retention, settings catalogue, plan-WP-11 |
| CR-28 | 22 Dec 2026 | Deleting an account takes two steps. The request reaches our staff; when an admin accepts it, the account is switched off at once (no sign-in to the app, nobody it was shared with sees it, no messages). The person may come back within 60 days (setting, default 60) by signing in and choosing to keep the account; then everything is as before. When the 60 days end without that, the personal data is deleted for good by itself. Staff cannot shorten the 60 days. What stays the same: a legal hold stops the deletion, and records the law makes us keep stay locked for their time. Replaces the deletion that ran at once when operations confirmed it. The same rule deletes the values a person typed themselves in the vault, except a value that raised an alert, which stays with the doctor's record. A lawyer's look at the 60 days against the 30-day answer time is advised before real use and does not block the build | Joy, chat 22 Dec ("request comes to us, when from admin accept, it got deactivated, if user 60 days not try or do not want then thier info be deleted parmanently.") | FR-ACC-11, FL-31, settings catalogue, plan-WP-08 decision 33, plan-WP-18 |
| CR-29 | 22 Dec 2026 | Sharing a paper from the vault with a doctor does not ask for the PIN again. The person still sees the doctor's name, the papers and the end date and confirms once. Sharing a whole record with a family adult is unchanged (it asks for the PIN) | Joy, chat 22 Dec ("no need for PIN"), vault question 2 | M12 vault, plan-WP-18, plan-WP-08 decision 46 |
| CR-30 | 22 Dec 2026 | A PDF report in a patient's vault is kept twice: as page pictures that everyone allowed reads, and as the original PDF that only the patient's own side (the patient, or the parent who manages the child) can take back. No doctor opens the original. CR-22 stays as it is for doctors' own documents | Joy, chat 22 Dec (vault question 1, answer b) | FR-VLT-01, plan-WP-18 |
| CR-31 | 22 Dec 2026 | The public health videos of CR-19 get a page of their own on the website, laid out the way YouTube shows videos: a grid of cover pictures with the length on the cover, title, who made it and the topic, search and topic filter, and a page per video with the player on top and more videos beside or below it. The videos are ours and stream from our server; no YouTube embed, no tracking, no autoplay | Joy, chat 22 Dec ("like youtube shows"), website question on public videos; layout read from his words | CR-19, FR-WEB public pages, plan-WP-10, WP-23 |
| CR-32 | 22 Dec 2026 | A doctor may open their own uploaded PDF document again only for a limited time after sending it (setting, default 24 hours); after that only staff with the review right get it. A duty given up always needs a replacement doctor, also when another duty doctor stays on the shift | Joy, chat 22 Dec ("9. default, 10. default, but allowed for certain time"); the 24 hours is our default, his to change in the settings | CR-22, CR-24, M04 doctor onboarding and duty roster, plan-WP-11 |
| CR-33 | 22 Dec 2026 | When a patient lost their old number, the account moves to the new number at the earliest 24 hours after the request (setting, 0 to 72 hours, changed only with a fresh second step), so the real owner has time to see the message on the old number and stop it. After the move the old number gets a link that locks the account, good for 72 hours. A move the patient makes with codes from both numbers stays immediate | Joy, chat 22 Dec ("1. yes") | plan-WP-08 decision 37, FR-ACC |
| CR-34 | 22 Dec 2026 | Photos and PDFs for the health records are sent through our own server, one page per request, not straight to the file store by a signed link as spec/03 8.5 and spec/05 1.9 say: every picture is redrawn and encrypted before anybody can read it. The web server caps the size of one upload | Joy, chat 22 Dec ("2. accept"), with the accept of plan-WP-18 | FR-VLT, plan-WP-18 decisions 5 and 13 |
| CR-35 | 23 Dec 2026 | Staff never receive the original PDF of a doctor's document. They see its pages drawn inside our own page, with nothing in the file able to run and no download. This narrows CR-22, which gave staff a download through a short-lived link. The check of the PDF at upload stays as the second layer. The same viewer serves the health records vault | Lead's decision after the security review of the PDF check (harmful files could still pass a check), reported to Joy 23 Dec; his to change | CR-22, CR-30, plan-WP-11 decision R13, plan-WP-18 |
| CR-36 | 24 Dec 2026 | A patient may cancel a booked consult in the last 6 hours before it. Nothing is paid back then, and the time is free for somebody else. Before the last 6 hours the refund rules stay as they are | Joy, chat 24 Dec ("all default, accept plan 12 and 23"), booking question 1, answer a | M04, refund settings, plan-WP-12, plan-WP-13 |
| CR-37 | 24 Dec 2026 | A patient who has paid and leaves the instant line gets everything back as long as no doctor has said yes, and also when the doctor said yes and does not come in time. Otherwise half comes back | Joy, chat 24 Dec ("all default, accept plan 12 and 23"), booking question 2, answer a | M04 instant queue, plan-WP-12, plan-WP-13 |
| CR-38 | 24 Dec 2026 | A health video may be up to 2,000 MB (was 500 MB; setting). The original film is deleted 90 days after the video was published (setting). The two versions that patients watch are always kept | Joy, chat 24 Dec ("all default, accept plan 12 and 23"), video question 3, answer a | FR-EDU, `videos.max_upload_mb`, plan-WP-23 |
| CR-39 | 24 Dec 2026 | Doctors do not advertise in health videos, neither their chamber nor products. Their name and the button "Book this doctor" stand beside the video | Joy, chat 24 Dec ("all default, accept plan 12 and 23"), video question 4, answer a | FR-EDU, plan-WP-23 |
| CR-40 | 24 Dec 2026 | No real patients in health videos at the beginning. This is looked at again when a lawyer has written the consent paper | Joy, chat 24 Dec ("all default, accept plan 12 and 23"), video question 5, answer a | FR-EDU, plan-WP-23 |
| CR-41 | 24 Dec 2026 | Health videos, changes to the accepted spec: the film goes through our own server in pieces (as CR-34); a small container of its own with ffmpeg joins the pinned software; a published video of a doctor is not changed but taken off, changed and sent again for approval; views are counted without keeping who watched; three more reasons to report a video | Joy, chat 24 Dec ("all default, accept plan 12 and 23"), the list "Change requests" of plan-WP-23 | spec/02, spec/05 1.9, spec/06, build-readiness section 2, plan-WP-23 |
| CR-42 | 24 Dec 2026 | Booking, changes to the accepted spec: the fourteen points CR-12-01 to CR-12-14 of plan-WP-12, among them that a moved booking stays the same booking, that the danger check of a guest is not stored, that health worker visits move to WP-24, and that referrals come as a small third part after WP-16 | Joy, chat 24 Dec ("all default, accept plan 12 and 23"), the list in plan-WP-12 | spec/01, 02, 03, 05 and 08, plan-WP-12 |
| CR-43 | 27 Dec 2026 | Dorodi has its own names: **dorodi.app is the primary domain**, dorodi.cloud belongs to Dorodi too (its use is open). This ends the "until" of CR-17: the public deploy sets `APP_URL=https://dorodi.app`; `dorodi.azmion.com` stays in `TRUSTED_HOSTS` for a while and answers with a 301 to the same path on dorodi.app. Browsers open `.app` names only over https, so the certificate must stand before the first visit. No DNS record is made before the deploy work package. Contact details patients see: phone 01334943781, e-mail dorodiapp@gmail.com, office 65, Feroza Garden, Shahid Smriti Sarak, Barguna-8700, Bangladesh. (**Address replaced by CR-44.**) They are settings, never text in code: `brand.support_phone` exists and carries a sample number until go-live; e-mail and office address get their settings with the contact page | Joy, chat 27 Dec ("website: dorodi.app (primary). also took dorodi.cloud", with the number, the e-mail and the office address) | CR-17, WP-25 (deploy, DNS, certificate, 301), plan-WP-15 part 15b (contact page), every link built from `APP_URL` |
| CR-44 | 28 Dec 2026 | The business details of Dorodi follow its trade licence. Business name: Dorodi / দরদী. Address, as on the licence: Kroke, 6 No Ward, Barguna Union, Barguna Sadar, Barguna, Barishal / ক্রোক, ৬ নং ওয়ার্ড, বরগুনা ইউনিয়ন, বরগুনা সদর, বরগুনা, বরিশাল. It takes the place of the office address in CR-43; phone and e-mail stay as they are there. These are settings, never text in code, and get their real values at go-live: the contact page, the legal pages, and `documents.issuer` of the receipts | Joy, chat 28 Dec ("kroke, all goes as licence") | CR-43, contact page, legal pages, plan-WP-13 (`documents.issuer`) |

## Traceability check
Features F1-F144: every number appears in a Source column above. Audit-added A1-A18: every number appears. Checked by script `build/check_requirements_trace.py`: FR 174, BR 14, DR 25, NFR 12. Features covered 144 of 144 (missing none); audit-added covered 18 of 18 (missing none); duplicate ids: none.

## Gate
- [x] Accepted by Joy on 5 Dec 2026 (form saved 14:07 Dhaka). His words: gate decision "Accept with the changes I wrote" + "also i am building so must i have all the roles in default." Changes applied in section 12a (FR-FND-15 covers the roles note). Later changes = CR-NN in section 12.
