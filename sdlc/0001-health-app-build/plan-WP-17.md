# Plan: WP-17 Prescriptions (write, check, sign, paper with QR, change, cancel, times of taking)

- Change id: 0001-health-app-build, WP-17 (reads build-readiness.md line 107; requirements.md FR-RX-01 to 14, FR-DPT-03, FR-BKG-13, BR-02, BR-03, BR-05, BR-13, DR-11, DR-19, DR-20, DR-22, CR-03, CR-06, CR-14; spec/02 to 06 and 08; plan-WP-16.md)
- Status: first version, 25 Dec 2026. **Not reviewed. Waits for the lead, then for Joy: three questions.** No code.
- Code read: `origin/wp/11-r4-join`, paths under `apps/server`; the vault on `origin/wp/18a-vault`. WP-12, 13, 15 and 16 are plans today, not code.
- Tried on 25 Dec 2026: the database part on a database of our own (up, broken on purpose, back, up again), and the paper in a locked container with made-up text (see "Measured").
- Branch for the build: `wp/17-prescriptions`, after WP-16a is on `main`.
- Size: L. **Two pull requests: 17a write, check, sign, change, cancel; 17b the paper, the QR page, the patient's side, reminders.** 17a alone is for practice only: signing is locked on a real website until 17b is there (8).

## What you get at the end (plain words)

**The doctor writes.** After the call, or already during it, the doctor types the diagnosis and looks for a medicine by brand or by content. The list shows both, so two brands that look alike are told apart by what is in them. The doctor taps how many in the morning, at noon and at night, before or after food, for how many days. There are also "every 8 hours", "only when needed, at most 4 a day", "once a week" and "once". Every change is saved by itself. When the line is bad, a bar says "Not saved since 14:02" and the page keeps trying.

**The app looks along.** It stops the doctor in few cases, and each stop has a reason:
- a medicine that may never be written by telemedicine
- a medicine that needs a video call when there was none
- a medicine the patient is allergic to, two medicines with the same content, or a pair on the list of dangerous pairs: the doctor can go on, with a written reason

Everything else is one quiet line. An app that shouts at every medicine is not read any more.

**The app says what it does not know.** It never says "safe". Before signing it shows a box "Not checked by the app": always the dose, and each allergy it could not match with a medicine. It never works out a dose, never proposes a medicine, never changes what the doctor wrote.

**The doctor signs.** One tap, from the login. The page shows exactly the words that will be signed. If something changed in the meantime, in another window or in the rules, nothing is signed and the new version is shown. A double tap signs once. If the line breaks at that moment, the page asks our server afterwards and says "Signed at 14:05" or "Not signed".

**Signed means closed.** Nobody can change a signed prescription, not the doctor, not we. We keep the words themselves, sealed, not only a picture of them. A change is a new version with a reason. The old one stays readable and carries the word "Replaced" or "Cancelled".

**The paper.** One A4 page for a normal prescription, black and white, large letters. Under each medicine stand pictures AND words: morning, noon, night, before or after food, how many days. The end of the list is marked and the medicines are counted, so nobody can add a line by hand.

**The QR code.** The pharmacy scans it with any phone, without an account. The page says VALID, REPLACED, CANCELLED or NOT FOUND, with the doctor's name, registration number and date. A stranger sees no illness, no medicine and no whole name. (What a pharmacy can see more is Question 2.)

**The patient.** The prescription lies in the health records. The page shows today's medicines with picture and word. The patient can keep the PDF on the phone and show it without internet. A parent sees the prescriptions of the child, a caregiver only when the patient has allowed it. Reminders are made and can be switched off or moved. When the doctor changes or cancels, the patient gets a message and an SMS, and if nobody has opened it after an hour, our office calls.

**What does not come here:** favourites and templates (WP-19), drafts written by the computer (WP-20), sending to a pharmacy and ordering tests (WP-22), reminders that ring when the page is closed (the phone app, WP-30).

## Requirements and layers

| Requirement | Where in this plan |
|---|---|
| FR-RX-01, 02 builder, diagnosis needed | 17a, decisions 1 to 7, 20 |
| FR-RX-03 rules O, A, B, blocked | 17a, decisions 9 to 12 |
| FR-RX-04 medicine search, sample list | 17a, decisions 13 to 15 |
| FR-RX-05 interaction, allergy | 17a, decisions 16 to 18 |
| FR-RX-06, DR-11 sign by session; QR | 17a, decisions 20 to 25; 17b, decisions 32 to 35 |
| FR-RX-07, 14 the paper | 17b, decisions 27 to 31 |
| FR-RX-08, BR-13 change, cancel | 17a, decision 26 |
| FR-RX-09 tests | the lines are written and signed here; ordering them is WP-22 (38) |
| FR-RX-10 reminders | 17b, decision 37 |
| FR-RX-11 follow-up | 17b, decision 38 |
| FR-RX-12 free report follow-up | 17b, decision 39 |
| FR-RX-13 pharmacy | WP-22; the door is in "Interfaces" |
| CR-14 pictures of the times | 17a input, 17b paper and patient page (5, 29, 36) |
| FR-DPT-03 closing the consult | 17a, decision 24 |
| BR-02 no computer signs | decision 19 |
| FR-FND-02 audit, NFR access log | every write and every read of a patient's prescription |

Layers of build-readiness: database (PostgreSQL guards), domain (Actions in `app/Modules/Prescriptions`), web (Inertia pages under `/console` and `/app`, one public page), jobs (Horizon), one container for the paper. No new package: `bacon/bacon-qr-code` 3.1.1 is in composer.json, sealing is PHP's own sodium.

## What the law and BMDC say, and how sure we are

| Statement | Source | How sure |
|---|---|---|
| A prescription by a doctor registered with BMDC is a written list of medicines, or how to use them | Narcotics Control Act 2018, s.2(27), read on bdlaws.minlaw.gov.bd | read today |
| Only a doctor may prescribe a narcotic as medicine, and with one prescription it may be bought **once** | same Act, s.12(1), (2) | read today |
| The first schedule names morphine, codeine, pethidine, ketamine, tramadol, phenobarbital, methylphenidate, diazepam, clonazepam, alprazolam, bromazepam, midazolam, zolpidem and many more, and calls them narcotics or "psychotropic substances" | same Act, first schedule, gazette pages 15051 to 15057: the text of all seven, pages 15055 and 15056 also as pictures | read today |
| A mixture that holds one of them counts as one | same Act, s.2(29)(b) | read today |
| The government can add names by gazette (s.65); tapentadol was added this way | the Act; a newspaper (The Financial Express) for tapentadol | the Act read; the gazettes after 2018 **not found** |
| The change of 16 July 2026 (Act 101 of 2026) touches neither s.12 nor the schedule | its text, looked through for both | read today |
| BMDC, Telemedicine Guidelines 2020: narcotics and psychotropics are never prescribed by telemedicine | `research/R5`, row 15 | read by our research |
| The same paper's lists contain some of them: B-1 names clonazepam and diazepam, A names tramadol and zolpidem | `research/R5`, section B | the paper contradicts itself |
| A diagnosis is needed; names in capitals; directions in Bangla or English as the patient wishes | R5 rows 14, 17 | read by our research |
| A prescription by e-mail or message is allowed, for any pharmacy | R5 row 16 | read by our research |
| How long a prescription is good for; how long it must be kept | nothing found (R1) | **unknown: the lawyer** |
| Whether our signature by login is a signature under the ICT Act 2006, or whether the doctor needs a certificate | R1 section 7: unclear | **unknown: the lawyer (C-09)** |

## What stands today (read in the code)

| Piece | Where | What it means for this plan |
|---|---|---|
| `medicines`, `medicine_import_batches` | `database/migrations/2026_12_13_000700`, lines 25 to 66 | brand, generic, strength, form; one active batch; a row can still be changed by anybody; **the contents of a mixture are one text** |
| `medicine_interactions` | same file, lines 68 to 81 | a pair of generics as text; no version |
| `medicine_rules` | same file, lines 83 to 116 | a rule names ONE exact generic or one medicine; blocked must refuse (line 107) |
| `prescriptions` | `2026_12_13_000710`, lines 61 to 105 | consult, person, doctor, number and QR code never change; **nothing stops two prescriptions for one consult** |
| `prescription_versions` | same file, lines 107 to 174, guard 180 to 259 | born a draft; signing needs the ACTIVE rule set; frozen after; one signed and one draft at most |
| children of a version | guard lines 262 to 293 | rows of a signed version cannot be written; a write that races a signature waits |
| `prescription_items` | lines 295 to 349 | three marks morning, noon, night, all or none; **no unit, no "every 8 hours", no "when needed", no "once a week"** |
| `prescription_warnings` | lines 370 to 395 | serious needs a reason |
| shares, follow-up plans, reminders | `2026_12_13_000720`, lines 30 to 149 | need a version that is `signed`; a reminder needs an end date |
| Module `Prescriptions` | 12 plain models, `RuleData/MedicineRuleEntries.php`, README | no Action, no page |
| Rule conditions | `MedicineRuleEntries.php`, `conditionProblem()` | a closed list: `mode`, `video_seconds_below`, `label`, `label_not`, `requires_prior_rx_days`, `age_below`, `age_at_least`, `pregnancy`, `max_days` |
| Sample rules | `database/sample/RuleDataSample.php`, lines 98 to 130 | six generics have a rule; **the other medicines of the sample list have none** |
| Sample medicines | `database/sample/data/medicines.csv`, 200 rows | made-up brands, real contents, one content per row |
| Allergies | `2026_12_12_000200`, lines 53 to 64 | typed by the patient; the matching name (`substance_generic`) may be empty |
| Pregnancy, weight, medicines from elsewhere | nowhere | only a free answer in the encrypted form, a condition name in the rules, or a value typed into the vault |
| May this doctor practise today | `Doctors/Support/PractisingDoctors.php`, line 18, behind `Contracts/BookableCheck.php`, line 14 | approved, and the papers valid today in Dhaka |
| Last full login | `app/Modules/Foundation/Actions/StartDeviceSession.php`, lines 45, 62: `second_step_at` | the 12 hours rule can be asked |
| Encrypted files | `Core/Files/EnvelopeCipher.php`, `FileStore::storeGenerated`, `ObjectPath::prescription()` lines 31 to 38 | the PDF has its place |
| Rights | `config/permission-matrix.php`, lines 481 to 539, 789 | keys for draft, sign, amend, cancel, read, QR and search exist |
| Settings | `config/settings-catalogue.php`, lines 422, 430, 447, 851, 939, 1358, 1366, 1374 | days for the report, access of 14 days, reminder times, 12 hours, QR limit, paper, reason, 120 seconds |

## Who promised what: one table

| From | What it says | Answer here |
|---|---|---|
| plan-WP-16 l.225 | video seconds come only from the server's looks at the call | read under the consult's lock when signing (11) |
| plan-WP-16 l.250, 613 | WP-17 starts at `ended`, asks `ChecklistState::open(consult)`, and closes | 24 |
| plan-WP-16 l.369 | notes may be written while the call runs | the draft too; signing not (20) |
| plan-WP-16, row 18 of its table | "unable to complete" can be the end | closing with a reason (24) |
| plan-WP-16 l.273 | prescriptions never ask whether the disk has room | kept (30) |
| plan-WP-13 l.367 to 371 | a small Chromium container behind `Core\Documents\PdfMaker`; WP-17 needs the same | used (28); what a locked container needs is measured |
| plan-WP-13 l.732, 733 | only WP-17 writes `closed_at`; money counts from `ended_at` | 24 |
| plan-WP-12 l.53, 599 | one free report follow-up per consult is WP-17's to check | 39 |
| plan-WP-12 decision 20 | `bmdc_follow_up` is never given until the medical lead says how | 12 |
| plan-WP-15 l.334 | reminders through `reminders:run`, `ReminderSource::stillWanted` | 37 |
| plan-WP-15 l.82 | reviews need a closed consult | 24 |
| plan-WP-18 l.195 to 205 | `WriteTimelineEntry`, kind `prescription`, scope `prescriptions` | 36 |
| plan-WP-18 l.693 | WP-17's plan adds `CreateSystemVaultItem` to the Vault | 36; needs the Vault owner's review |
| plan-WP-18 l.219 | the person's row is locked first | "Lock order" |
| plan-WP-08 l.92, 198, 800 | hidden items can be prescriptions; switched-off people; the summary in the export | 36, 34; `PrescriptionSummary` in "Interfaces" |
| plan-WP-07 l.242 | the guard on signing reads `device_sessions.second_step_at` | 21 |
| plan-WP-09 l.294, 344, 345 | the brand on PDFs; the medicine list import is WP-17's | 29, 15 |
| plan-WP-10 l.401, 482, 538 | the QR page lives in the site's group as a named route; take its line out of `SiteLinksTest` | 32 |
| plan-WP-11 l.21, 62, 653 | the block with the doctor's identity; kept 5 years; every doctor Action asks `mayPractise` | 21, 27 |
| plan-WP-06 l.20, 340 | pictures of the times and the letter sizes of the paper are WP-17's | 29 |
| plan-WP-05 l.37, 38 | `ai_draft_id` points to a draft of the computer | 19 |
| README of the module | supersede first, then sign; write the dose from the marks; move the pointer | 26, 5, 22 |
| WP-19, 20, 21, 22, 24, 30, 31 | expect doors | "Interfaces" |
