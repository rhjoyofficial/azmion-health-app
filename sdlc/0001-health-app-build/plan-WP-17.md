# Plan: WP-17 Prescriptions (write, check, sign, paper with QR, change, cancel, times of taking)

- Change id: 0001-health-app-build, WP-17 (reads build-readiness.md line 107; requirements.md FR-RX-01 to 14, FR-DPT-03, FR-BKG-13, BR-02, BR-03, BR-05, BR-13, DR-11, DR-19, DR-20, DR-22, CR-03, CR-06, CR-14; spec/02 to 06 and 08; plan-WP-16.md)
- Status: **ACCEPTED 26 Dec 2026** (Joy, 26 Dec 2026, on "default, accept plan 13, 14, 15, 16 and 17": "default, make sure in future scaleable and changeable"). What follows is the state before that word. third version, 25 Dec 2026. Review R1 (0 blocker, 5 high, 20 medium, 15 low) and review R2 (0 blocker, 2 high, 7 medium, 12 low) are folded in, see the two tables at the end. **The lead reads the changed places, then Joy: four questions.** No code.
- Code read: `origin/wp/11-r4-join`, paths under `apps/server`; the vault on `origin/wp/18a-vault`. WP-12, 13, 15 and 16 are plans today, not code.
- Tried on 25 Dec 2026: the database part of 17a and 17b on a database of our own (up, broken on purpose, back, up again, races), and the paper in a locked container with made-up text (see "Measured").
- Branch for the build: `wp/17-prescriptions`, after WP-16a is on `main`.
- Size: L. **Two pull requests: 17a write, check, sign, change, cancel; 17b the paper, the QR page, the patient's side, reminders.** 17a alone is for practice only: signing is locked on a real website until 17b is there (8).

## What you get at the end (plain words)

**The doctor writes.** After the call, or already during it, the doctor types the diagnosis and looks for a medicine by brand or by content. The list shows both, so two brands that look alike are told apart by what is in them. The doctor taps how many in the morning, at noon and at night, before or after food, for how many days. There are also "every second day", "on Monday and Thursday", "once a month", "every 8 hours", "only when needed, at most 4 a day" and "once". A course that goes down step by step is written as "then". Every change is saved by itself. When the line is bad, a bar says "Not saved since 14:02" and the page keeps trying.

**The app looks along.** It stops the doctor in few cases, and each stop has a reason:
- a medicine that may never be written by telemedicine
- a medicine that needs a video call when there was none
- a medicine the patient is allergic to (from the profile or told in this call), two medicines with the same content, or a pair on the list of dangerous pairs: the doctor can go on, with a written reason

Everything else is one quiet line. An app that shouts at every medicine is not read any more.

**The app says what it does not know.** It never says "safe". Before signing it shows a box "Not checked by the app": the dose, each allergy it could not match with a medicine, pregnancy, weight, medicines from elsewhere, and what the patient keeps private. It never works out a dose, never proposes a medicine, never changes what the doctor wrote.

**The doctor signs.** One tap, from the login. The page shows exactly the words that will be signed. If something changed in the meantime, in another window or in the rules, nothing is signed and the new version is shown. A double tap signs once. If the line breaks at that moment, the page asks our server afterwards and says "Signed at 14:05" or "Not signed".

**Signed means closed.** Nobody can change a signed prescription, not the doctor, not we. We keep the words themselves, sealed, not only a picture of them. A change is a new version with a reason. The old one stays readable and carries the word "Replaced" or "Cancelled".

**The paper.** One A4 page for a normal prescription, black and white, large letters. Under each medicine stand pictures AND words: the times of the day, a clock with the minutes, before or after food, how many days. The end of the list is marked and the medicines are counted, so nobody can add a line by hand.

**The QR code.** The pharmacy scans it with any phone, without an account. The page says GENUINE, REPLACED, CANCELLED or NOT FOUND, with the doctor's name, registration number, the date and how old the paper is. A stranger sees no illness, no medicine, no name and no initials. (What a pharmacy can see more is Question 2.)

**The patient.** The prescription lies in the health records. The page shows today's medicines with picture and word. The patient can keep the PDF on the phone and show it without internet. A parent sees the prescriptions of the child, a caregiver only when the patient has allowed it. What the doctor noted only for the record (for example "pregnant: yes") is on none of these pages. Every prescription page says: "Before the first dose, {person} should open this prescription in their own login." Reminders are made and can be switched off or moved. When the doctor changes or cancels, the patient gets a message and an SMS, and if nobody has opened it after two hours, our office calls.

**What does not come here:** favourites and templates (WP-19), drafts written by the computer (WP-20), sending to a pharmacy and ordering tests (WP-22), reminders that ring when the page is closed (the phone app, WP-30).

## What can be changed without a rebuild (plain words)

Joy's condition of 26 Dec 2026 is that this must scale and stay changeable. So this is how hard each change is:

- **By a setting, at once, by an admin:** stop all new signatures (`rx.signing_enabled`), the letters in front of a prescription number, the address the pharmacy looks at (`rx.check_address`), how long a login is good for signing, the minutes until somebody is reminded or the office calls, the ages for the questions about weight and pregnancy, from how many tablets the page asks "Really?"
- **By a row of data, with two qualified people where it is dangerous:** the medicines, their contents and other names, the pairs, the groups of allergies, the names "never by telemedicine", the rules O, A, B. A new law or a new list of BMDC is data, not code
- **By one class, some days:** the look of the paper and its letters; old papers are drawn from the signed words and stay as they were said. Another way of signing, for example a certificate for each doctor, has its place (`signature_method`), but it is a small package of its own
- **Hard on purpose, only with the medical lead, a migration and a new reading:** the seven ways of taking a medicine, what is inside the signed words, that signed words never change, that "never by telemedicine" wins over every rule. Here a quick change can hurt somebody
- **Said honestly:** a second country is a rewrite, not a setting (the law on narcotics, BMDC and its lists, 1+0+1, the languages of the paper); we would set up a separate installation for it. The same holds for a second company: one list of medicines and one medical lead answer for all

What has to be done when we grow stands in the table "When we grow" at the end.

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
| FR-RX-12 free report afterwards | 17b, decision 39: sent, read, answered; no booking |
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
| The first schedule names, in **class ka item 4 to 6**, morphine, codeine, pethidine, fentanyl, ketamine, nalbuphine, pentazocine, but also noscapine, papaverine, pholcodine, naloxone and naltrexone; in **class kha item 4** tramadol, phenobarbital, methylphenidate; in **class ga item 3** diazepam, clonazepam, alprazolam, bromazepam, midazolam, zolpidem, and more in each | same Act, first schedule, gazette pages 15051 to 15056, looked at as pictures | read today |
| Each class also takes in every alkaloid, salt, isomer, analogue or agonist, "under whatever trade name" | same schedule: class ka item 7, class kha item 5, class ga item 4 | read today |
| Class ka item 8 names chemicals from which such drugs are made: ephedrine, pseudoephedrine, ergometrine, ergotamine, potassium permanganate, hydrochloric acid and others. The explanation on page 15056 calls only ka 4 to 6, kha 4 and 5, ga 3 and 4 "psychotropic", **not** item 8 | same schedule | read today; whether BMDC's ban covers them is for the medical lead |
| Some names stand there only under a condition: caffeine only in a liquid drink above 0.145 percent. An ordinary headache tablet with caffeine is not meant | same schedule, class kha item 4, page 15055 as a picture; in the copied text the condition was lost | read today |
| The schedule spells many names in its own way ("Methylphenedate", "Pseudoephedirne", "Noscapaine", "Naltraxone") | same schedule | read today |
| A mixture that holds one of them counts as one | same Act, s.2(29)(b) | read today |
| The government can add names by gazette **and take names off** (s.65); tapentadol was added this way | the Act; a newspaper (The Financial Express) for tapentadol | the Act read; the gazettes after 2018 **not found** |
| The change of 16 July 2026 (Act 101 of 2026) touches neither s.12 nor the schedule | its text, looked through for both | read today |
| BMDC, Telemedicine Guidelines 2020: narcotics and psychotropics are never prescribed by telemedicine. It names the "Narcotic Drugs and Psychotropic Substances Act", which is **not** the title of our Act of 2018 | `research/R5`, row 15 | read by our research; that it means our Act is our reading, for the lawyer |
| The same paper's lists contain at least six of them: list A (allowed in a video call) has tramadol, zolpidem, methylphenidate, phenobarbitone; list B-1 has clonazepam, diazepam | `research/R5`, section B, line 46 | the paper contradicts itself |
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
| Rights | `database/data/permission-matrix.php`, lines 481 to 539, 789 | keys for draft, sign, amend, cancel, read, QR and search exist |
| Settings | `database/data/settings-catalogue.php`, lines 422, 430, 447, 851, 939, 1358, 1366, 1374 | days for the report, access of 14 days, reminder times, 12 hours, QR limit, paper, reason, 120 seconds |

## Who promised what: one table

| From | What it says | Answer here |
|---|---|---|
| plan-WP-16 l.225 | video seconds come only from the server's looks at the call | read under the consult's lock when signing (11) |
| plan-WP-16 l.250, 613 | WP-17 starts at `ended`, asks `ChecklistState::open(consult)`, and closes | 24 |
| plan-WP-16 l.369 | notes may be written while the call runs | the draft too; signing not (20) |
| plan-WP-16, row 18 of its table | "unable to complete" can be the end | closing with a reason (24) |
| plan-WP-16 l.273 | prescriptions never ask whether the disk has room | kept (30) |
| plan-WP-13 l.367 to 371 | a small Chromium container behind `Core\Documents\PdfMaker`; WP-17 needs the same | used (28); what a locked container needs is measured |
| plan-WP-13 (17fee178) decision 37, l.733 | only WP-17 writes `closed_at`; the doctor's share is released when `ended_at` AND `service_outcome` are there, after 7 days; `RefundDoor` does not read `service_outcome`, a debt that is there already stays, nothing is owed twice | 24: closing moves no money by itself; only "close for a doctor" calls the door |
| plan-WP-12 l.57, 693, decision 19 | `report_followup` is a kind of booking that WP-17 may make | not any more: a report is sent, not booked (39); one line for plan-WP-12 is in "Interfaces" |
| plan-WP-12 decision 20 | `bmdc_follow_up` is never given until the medical lead says how | 12 |
| plan-WP-15 l.349, decision 15 | reminders through `reminders:run`, `ReminderSource::stillWanted` | 37 |
| plan-WP-15 l.82 | reviews need a closed consult | 24 |
| plan-WP-18 l.195 to 205 | `WriteTimelineEntry`, kind `prescription`, scope `prescriptions` | 36 |
| plan-WP-18 l.693 | WP-17's plan adds `CreateSystemVaultItem` to the Vault | 36; needs the Vault owner's review |
| plan-WP-18 decision 24, `VaultAccess::OTHERS_SEE` | others see only uploads until WP-17 brings the rule for the papers of a doctor | 36 brings it, in 17b, with the Vault's review |
| plan-WP-18 l.219 | the person's row is locked first | "Lock order" |
| plan-WP-08 l.92, 198, 800 | hidden items can be prescriptions; switched-off people; the summary in the export | 36, 34; `PrescriptionSummary` in "Interfaces" |
| plan-WP-07 l.242 | the guard on signing reads `device_sessions.second_step_at` | 21 |
| plan-WP-09 l.294, 344, 345 | the brand on PDFs; the medicine list import is WP-17's | 29, 15 |
| plan-WP-10 l.401, 482, 538 | the QR page lives in the site's group as a named route; take its line out of `SiteLinksTest` | 32 |
| plan-WP-11 l.21, 62, 653 | the block with the doctor's identity; kept 5 years; every doctor Action asks `mayPractise` | 21, 27 |
| plan-WP-06 l.20, 340 | pictures of the times and the letter sizes of the paper are WP-17's | 29 |
| plan-WP-05 l.37, 38 | `ai_draft_id` points to a draft of the computer | 19 |
| `StillSignedIn` (on `wp/11-r4-join`) | asked inside the transaction whether the login still lives | 21, 22 |
| README of the module | supersede first, then sign; write the dose from the marks; move the pointer | 26, 5, 22 |
| WP-19, 20, 21, 22, 24, 30, 31 | expect doors | "Interfaces" |

## Database first

Two migrations in 17a, one in 17b. All three were tried together (see "Measured"). They can go back **as long as there is no prescription at all, not even a draft**; the way back counts them and refuses with a sentence, because words would be lost. The way up refuses as well when lines without a unit exist.

**`017000_medicine_contents.php` (17a)**

| Table | What | Guards |
|---|---|---|
| `ingredients` NEW | one row per content: `name` (small letters, unique), `never_remote`, `never_remote_source`, `law_group` (psychotropic, chemical, under a condition), `decision_id`, `is_sample` | no "+", "/", "," or " and " in a name; a name that contains a forbidden name is refused ("codeine sulphate"); the name never changes, no real row is deleted. **Putting "never" on: one person, at once. It is refused while another content that holds this name is still free** ("tapentadol" while "tapentadol hydrochloride" is free). **Taking it off: only with the yes of a second person** |
| `ingredient_names` NEW | other names (salt, spelling of the law, Bangla) that point to **one** base content | a name is a content or another name, never both; a new other name of a harmless content needs the second person and cannot hold a forbidden name |
| `ingredient_decisions` NEW | a question ("new content", "other name", "take off", "into a group", "out of a group"), who asked, who answered, reason, source, `used_at` | the one who asks cannot answer; an answer never changes. **One yes serves one change, for ever:** the guard writes `used_at` in the same statement and refuses a used yes, whatever has happened in between |
| `medicine_ingredients` NEW | which contents a medicine has, with strength | written once: when `medicines.contents_closed_at` is set, nothing is added, changed or deleted. A correction is a new medicine |
| `medicine_batch_members` NEW | which medicines a list has | an unchanged medicine keeps its row and stands in both lists; a list goes live only when no rule in force names a medicine that would go |
| `ingredient_groups` NEW | "amoxicillin belongs to penicillins", with the source of that sentence | in and out only with a second person; **empty until the medical lead fills it**; three marked sample rows for practice |
| `medicines` | guard: a row never changes except `is_active` and the one closing of its contents | a correction is a new row, so an old prescription never points at other words |
| `medicine_interactions` | `entered_by`, `confirmed_by`, `ended_by`, `end_confirmed_by`; UNIQUE on the pair only among the living ones | two different people for every real pair, in and out. **A pair never changes, like a group:** it is ended by two people and written anew; an ended one never wakes up; only samples can be deleted |

**The first filling.** The migration writes one content per different `generic_name` that exists, looks first among the other names, and links it. It stops with the list of names when a text names several contents ("+", "/", ",", " and ") or when real medicines are there already. Names from the law come from a file, `database/data/never-remote.php`: name, class, item, condition, group and **both spellings**, made from the pictures of the gazette, not from the copied text. They are in every database, practice or real. A name under a condition (caffeine) is in the file but not forbidden; the medical lead decides it.

**`017010_prescription_signing.php` (17a)**

| Table | What | Guards |
|---|---|---|
| the number | NEW sequence `prescription_number_seq`; CHECK `prescriptions_number_form_check`: 2 to 6 capital letters, a dash, four digits of the year, a dash, at least 6 digits | today nothing makes a number and any text is taken (1) |
| `prescriptions` | UNIQUE on `consult_id` where the status is not `cancelled`; a check at the end of the transaction: the label and the state of the current version say the same | two windows cannot make two prescriptions; a label "cancelled" over a version that is still signed cannot be saved |
| `prescription_items` | `schedule_kind` (seven kinds, decision 5), `dose_unit`, `dose_amount`, `every_hours`, `step_days`, `week_days` (1 = Monday to 7), `month_day` (1 to 28), `max_per_day`, `times_total` (how many days of taking), `until_next_visit`, `continues_item_id` ("then"), `own_words_agree`. All amounts become `numeric(5,1)`: 200 ml must fit | one CHECK per kind says which fields it has and which stay empty; not all zero; whole or half pieces **in every kind**, capsules and puffs whole only; "when needed" always has a highest number a day; days OR "until the next visit". **`times_total` must fit:** weekly only in whole weeks (days of the week times weeks), monthly only in months of 30 days, "every N days" counted from the days. A top against typing errors: 5,000 ml, 999 units, else 99.5; it is no check of the dose. A typed brand has only Latin letters, digits and signs, no blank at the ends, no two blanks |
| `prescription_item_ingredients` NEW | contents of each line | frozen with the version, by the guard that exists |
| `prescription_warnings` | `code`, kinds `duplicate`, `not_checked` and `words`; `detail` and `override_reason` become `detail_enc` and `override_reason_enc` | a warning above "info" cannot be stored unread. `code` is the number of the rule, never its condition: "pregnancy" stands nowhere in the open |
| `prescription_versions` | `safety_facts_enc`, `patient_words_enc`, `record_words_enc`, `record_hash`, `check_number_enc`, `seal`, `seal_key_id`, `cancelled_at`, `cancelled_by`. The hash of the patient's part goes into `content_hash`, which is there already | signed: the facts, both parts, both hashes, seal and key; draft: no words, no seal; the check number only when Question 2 is answered with a; cancelled: who and when, written only with the cancel. `chief_complaint_enc` and `findings_enc` are there already and stay empty here: they stand in neither signed part |
| signing trigger NEW | runs when `signed_at` is set; **locks the login, the doctor and every content first** (FOR SHARE), then looks | the login still lives; the signer is the doctor of the consult, approved, papers valid today in Dhaka; every line has a known content; none is `never_remote`; **the contents of a line are exactly those of its medicine, both ways, and so is its name**; a typed brand is compared as decision 4 says; "then" follows a line of the same content that has an end; there is something to sign. **It uses its own clock:** a signature dated back by more than 5 minutes is refused, and the papers must be valid on the later of both days. **A prescription whose current version is cancelled gets no new version; a consult whose money goes back gets no prescription afterwards** (1, 24) |
| `prescription_private_conflicts` NEW | line, hidden line, `serious`, read by whom and when, shown to the doctor | written in the signing, never in the preview and never in the signed words; only the patient's side reads it, no page of the doctor or of our staff (17) |
| `consults` | `close_reason_enc`, `closed_by`, `closed_for_doctor`; the CHECK becomes "checklist done, OR a reason"; every end but `signed` needs a reason | no invented time for a checklist that nobody did; every closed consult names who closed it; `unable_to_complete` only with the outcome `not_enough` or as "closed for a doctor" (24) |

The signing trigger is the net under the program: a morphine line cannot be signed even when somebody forgets the check in the code, and a line cannot hide what its medicine holds. What it cannot see: a brand typed by hand whose name says nothing, with wrong contents chosen beside it.

**`017020_prescription_patient_side.php` (17b):** `prescription_change_watch (version_id, what, told_at, opened_at, opened_by)` for "has the patient's side seen the change"; `what` is `changed` or `cancelled`, one row for each, because the paper that came with a change can be cancelled later and that is news again; `prescription_starts (version_id, starts_on, said_by)`, one row per version, for "I have the medicine" (37), because a medicine that nothing rings for needs a first day too; `medication_reminders` gets `step_days`, `week_days`, `month_day` and `minutes_before`, at most one of the three patterns, and one reminder per line; the function `medication_reminder_rings_on(..., day)` says whether a reminder rings on a day, `medication_reminder_last_day(...)` gives the day of the last time. **A check at the end of the transaction holds reminder and line together:** same pattern, last day is the day of the last time, and a line that continues another begins the day after it (5, 37). UNIQUE on `doctor_chats (consult_id)` where the origin is `report_followup`.

**The real questions and their index**

| | Question | Index |
|---|---|---|
| Q1 | the prescription of this consult | the new UNIQUE |
| Q2 | my prescriptions, newest first | `prescriptions_person_created_index` (there) |
| Q3 | a code from a QR | `prescriptions_qr_token_unique` (there) |
| Q4 | search by brand or content while typing | the trigram indexes (there) |
| Q5 | what this doctor signed | NEW `prescription_versions_signed_index` |
| Q6 | signed, but no PDF yet | NEW `prescription_versions_no_pdf_index` (updated_at, id), only those rows: the longest untried first |
| Q7 | other running medicines of this person | Q2, then the lines by `prescription_items_version_sort_index` |
| Q8 | ended, not closed, older than 30 minutes | NEW `consults_unclosed_index`, only those rows |
| Q9 | a change that nobody has opened; a serious note that nobody has read | NEW `prescription_change_watch_open_index` and `prescription_private_conflicts_unread_index`, only those rows |
| Q10 | what a typed brand names | NEW, each on the plain words of the name: `medicines_brand_plain_index`, `ingredients_name_plain_index`, `ingredient_names_plain_index` |

## Decisions

### Writing

1. **One living prescription per consult.** It is made with the first saved word; how its number is made stands at the end of this point. After a cancel, or when the consult was closed with `no_prescription` by mistake, **the same doctor may write a new one with a new number**, inside `access.consult_window_days` (14), although the consult is closed. **Never after `unable_to_complete`, and never on a consult that was closed without a prescription and whose money goes back** (`not_enough`): the patient has the money and is offered a new booking. The trigger holds this too. Signing it leaves `closed_at` and `close_kind` as they are. Numbers may have holes; that is said in the README.
   - **The number:** `RX-2027-000456`: letters, the year in Dhaka, and the next value of the sequence `prescription_number_seq`, at least six digits. The count never starts again. **A sequence and not a counter row like the receipts of WP-13:** with a counter row every doctor who saves a first word would wait for every other one, and a draft that is thrown away would hold them all up. A prescription needs no series without holes; a receipt does.
   - **The letters** come from the setting `documents.number_prefix`, which gets the kind `prescription`, default `RX`, 2 to 6 capitals like the others. As built, the setting and its check `DocumentNumberPrefixes` know only receipt, invoice and credit note and refuse any other kind. A value that was saved before has no `prescription`: then `RX` counts, and the next save asks for all four. New letters count for new prescriptions only. WP-13 owns the other three kinds and the rule that no two kinds share their letters.
2. **It saves itself.** Two seconds after the last key the page sends the whole draft with the row version it knows (`RowVersion`, `ETag`). No answer: the bar "Not saved since 14:02", again after 2, 5, 10 and then every 15 seconds, and a warning when the window is closed. The unsaved words stay in the memory of the page only. They are not written into the browser's storage: on a shared chamber computer that would be a patient's illness in the open.
3. **Two windows.** The second save gets 409 and shows "Changed in another window at 14:03. Load again. Your words are kept below, to copy." Nothing is mixed by the program.
4. **A medicine comes from the list, or is written by its contents.** Not on the list: the doctor picks the contents from the list of contents and types the brand. The check then works as for every other medicine, and the paper says "typed by the doctor". A content that is not on our list cannot be written; the page gives the number of our office. Free text without contents would walk past every check. (Question 3.)
   **A typed brand is compared with every content, every other name and every brand of the list.** Every group of whole words in it is looked up. A number glued to a word is cut off first ("DIAZEPAM5"), signs count as blanks, and **brands that left the list count too:** a mixture that was taken off because it is forbidden cannot come back by typing. Does it name something that holds a content the line does not have ("DIAZEPAM" or "MIXA FORTE", content paracetamol), signing stops. In doubt it stops.
   **The way out for an honest line:** a hit that lies inside the name of a chosen content does not count. "INSULIN GLARGINE PEN" with the content insulin glargine is signed, although "insulin" is a content too.
   **Advice, own words and tests** are searched for forbidden names too, but they do not stop: "stop taking diazepam" is good advice. It is a serious warning (kind `words`): the doctor ticks "I do not prescribe it here", and that goes into the record.
5. **How to take it, seven kinds, one table.** `DosePlan` is the only function that turns the fields of a line into words, pictures, the line on "Today" and the reminder. Paper, page and reminder ask it and nothing else.

   | Kind | Sentence | Pictures | "Today" | Reminder |
   |---|---|---|---|---|
   | `marks` | "1+0+1. 1 tablet in the morning, 1 tablet at night, 30 minutes after food, for 5 days" | sunrise, sun, moon with the number; plate; clock with the minutes | at these times, every day | every day at these times |
   | `every_days` | "Every 2nd day: 1 tablet in the morning, 15 times in 30 days" | the same, above it a strip of days, every 2nd one filled | on its days; else "Not today. Next: Thursday" | `step_days` |
   | `weekly` | "Only on Monday and Thursday: 1 tablet in the morning, 8 times in 4 weeks" | the same, above it seven days, two of them filled | as above | `week_days` |
   | `monthly` | "Once a month, on the 5th: 1 tablet in the morning, 3 times" | the same, above it a calendar sheet with "5" | as above | `month_day` |
   | `every_hours` | "Every 8 hours: 1 tablet, for 5 days" | clock with "8 hours" and the number | the times, counted from the first dose | only when the hours divide 24 (1, 2, 3, 4, 6, 8, 12, 24) or are 48 or 72 (step of 2 or 3 days). Else none, and the page says "No reminder for this medicine. Every N hours from the last one" |
   | `as_needed` | "Only when needed: 1 tablet, at most 4 in one day, at least 6 hours between two" | the word "WHEN NEEDED" in a frame, the number, "at most 4" | in a block of its own | none, and the page says so |
   | `once` | "Once: 1 tablet" | the word "ONCE" in a frame | until it is ticked or the day is over | none, and the page says so |

   - Weeks are asked in weeks, months in months; the sentence prints how many TIMES, never "28 days" for a weekly medicine. **The number of times is a field of the line (`times_total`), not a sum made later,** so the paper and the phone cannot differ: "on the 5th, 3 times" rings 3 times, whatever the first day is.
   - **"1+0+1" stands beside the pictures because every pharmacy in Bangladesh reads it.** A half is written in words: "half a tablet", never "½", "0.5" or "1.0" (ISMP list 2024: a half is written as text, a zero behind the comma is read as ten times as much). Units are written out, liquids are in ml, spoons do not exist here.
   - **"Then":** a line may continue the line before with the same content ("2 tablets for 5 days, then 1 tablet for 5 days"). This is one course and no double. **A line that continues another begins the day after the last day of that line.** The last day of a line is the last of its days; for weekly and monthly it is the day of its last time. When the patient moves the first day, all following lines move with it. "Today" and the reminder know only the step of today: "4, then 2, then 1" is never 7 on one morning. Cancel and change end the whole chain.
   - **Own words** of the doctor stand under the sentence and cannot replace it. Who adds some ticks "My words do not change the times above", because else picture and words tell two stories.
   - **A plain upper number per unit** (setting, for example 4 tablets at once) asks "Really 10 tablets at once?". It is no check of the dose.
   - **Weekly is a kind of its own** because a weekly medicine taken daily has killed people (ISMP on methotrexate: 25 deaths in four years, 2004). Which contents may ONLY be weekly is for the medical lead: a rule condition `weekly_only`, NEW, in the closed list.
6. **How long:** a number of days, weeks or months, or "until the next visit". The second one needs a follow-up date. How it ends is in 37.
7. **Three facts are asked, because we do not have them.** They are part of the draft, encrypted, and part of the signed record, not of the patient's words (20).
   - **Allergies:** "asked: none", "asked: these", "could not ask". The list from the profile stands beside it with its date and "typed by the patient". No answer: no signing. (Question 4.) **What the patient says now is checked at once like the profile (16),** and a button "Add to the profile" stores it there with the source `doctor`; the tap is the doctor's.
   - **Pregnant or breastfeeding:** yes, no, not known. Asked for women between two ages (settings, the medical lead's). It is never printed and never on a page of the patient's side. **"Not known" counts like "yes" for a warning.**
   - **Weight of a child** under 12 years (setting): kg, and who said it. "Not known" is allowed. It is printed beside the age.
   - **The age,** when the profile has no birth date. BMDC wants the doctor to ask for it.
   The app does **not** work out a dose from the weight. We have no source for doses, and the app stores take a dose calculator only from an approved body (research R2). It shows the weight next to the dose field. That is all.

### Checking

8. **Signing is locked on a real website until all of this is true:** the active medicine list is not a sample; the active rules were published by two people; the contents list has the law's names; no question about a content is open for a medicine of the active list; a sealing key is there; 17b is built. `SigningReady` says which one is missing; the page of the contents shows it to who can do something about it (not the public health answer: a website that waits for its list is not ill). **`rx.signing_enabled` set to "yes" by hand does not open the lock:** both must say yes.
9. **One checker, `CheckPrescription`,** without any writing. It runs when the draft is saved, in the preview, and again inside the signing. Only the last one counts. Every rule for every content of the medicine is asked; the strongest answer wins (refuse, warn, allow; spec/08 3.4) and all reasons are shown. **A mixture is checked by each of its contents.** Today a rule for "codeine" does not see "paracetamol + codeine".
10. **Never by telemedicine: a list in the database, not in the head of a rule editor.** It holds what the first schedule of the Act names, with salts and both spellings, plus tapentadol. It wins over every rule. Why so strict: BMDC forbids narcotics and psychotropics, and the Act says which medicines are that. That BMDC's own lists name six of them is a contradiction that a computer must not settle by itself. (Question 1.)
    - **Adding a name: one clinician, at once. Taking one off: two named clinicians,** held by the database, with reason and source, in the audit log. Each time anew: a yes that was used once is used up.
    - **A name that is forbidden later takes its salts along.** `ForbidContent` looks for every content that holds the new name, itself or by another name, shows them, and forbids them first and the name last, in one transaction. A new gazette must not leave "tapentadol hydrochloride" free.
    - **A content nobody knows stops.** A list with an unknown content waits until a second person has said "this is another name of X" or "new, looked at, not in the schedule".
    - Three groups for the medical lead: **psychotropic or narcotic** (class ka 4 to 7, kha 4 and 5, ga 3 and 4), **chemicals** (ka 8: pseudoephedrine, ephedrine, ergotamine and others), **under a condition** (caffeine). The first two are blocked until the medical lead has decided, the third is not. In the first group stand ordinary cough medicines (noscapine, pholcodine) and two medicines that act against narcotics (naloxone, naltrexone).
    - **What the patient hears.** Where a content is refused, the doctor gets a ready sentence for the advice: "Do not stop this medicine suddenly. See a doctor in person in the next days." The American FDA warns on all medicines of the diazepam kind that a sudden stop can cause fits that threaten life. The medical lead words it.
11. **"Needs video"** reads `consults.video_seconds` under the lock of the consult, never the booked kind (RT-32). A change (26) uses the same number: no new call took place.
12. **First visit or follow-up.** The label comes from the booking. `follow_up` here means "was with this doctor on Dorodi before". BMDC means **a visit in person within six weeks**. That is not the same. So in the sample rules B-1 stays a warning that the doctor must tick, with these words: "BMDC allows this only after a visit in person. Did the patient see you in person?" The answer is part of the signed record. B-2 stays refused without an earlier prescription that the doctor has opened and confirmed (RT-33). The two B-2 samples of today (clonazepam, alprazolam) become "never", so sertraline becomes the B-2 sample; that is practice data and says nothing about BMDC's list. The real rules are the medical lead's.
13. **A medicine without any rule is not "allowed", it is "not sorted".** On a practice machine it warns; on a real website it refuses. The rule set cannot be published while an active content has no rule (`validateForPublish`). Rules are written for **contents**: `MedicineRuleEntries::rules()` asks `ingredients`, not the texts of the medicine list, so a content that exists only in mixtures can have a rule. The sample rules get one line for every sample content.
14. **Names that look alike.** The search shows brand, CONTENT, strength and form in one line, the content larger than the brand. Enter never takes the first hit: a medicine is chosen by tap or arrow key. When two hits have similar names and different contents, they are kept apart with "Not the same medicine". Similarity comes from the trigram index that is there. Search is by English letters; Bangla names are not in our data.
15. **The list of medicines comes in by a file and a command, for two people:** `medicines:import {file} --by=`, which shows what would change, and `medicines:publish {batch} --by=` by somebody else. A page for it comes when a real list exists. The file has brand, contents with strength, form, maker, DGDA number; a second file has the pairs, also with two people. The switch is one transaction: the new list is active, **an unchanged medicine keeps its row**, missing ones become inactive, drafts keep their line and warn "no longer on the list". Publishing refuses while a rule names a medicine that would go. **The way back** is the switch to the members of the list before. **Where the file comes from is open:** the DGDA register names no licence, the known medicine websites forbid copying, and commercial data costs money (research R2). See "Told to you".
16. **Allergies.** Each allergy **of the profile and of the answer of today (7)** is compared with each content, by name, by other names and by group (`ingredient_groups`). A hit is serious: go on only with a written reason. **What cannot be matched is named, from both:** "The patient wrote: 'red tablets'. The app cannot check this." The group table is empty at the start, so "penicillin" does not find amoxicillin until the medical lead has filled it. Until then the page says so at every penicillin entry: not matched, please read.
17. **Pairs and doubles.** The same content twice, or a pair from `medicine_interactions` (levels `minor`, `moderate`, `major`: quiet, quiet, serious), in this prescription **and against everything of Dorodi that still runs for this person**.
    - **What the doctor may read anyway** (`PersonAccess` and the hidden items of RL-02) is shown: which medicine, which prescription.
    - **For something the patient hides, the doctor sees nothing:** no warning, no other answer, no line in the log or in the signed record. Hidden is never sent, not just greyed out (spec/03 RL-02). It is looked at only inside the signing.
    - **Then the patient is told, at once and before the first dose,** on top of the prescription and as a notice in the app: "This prescription may not go together with a medicine you keep private. Ask your doctor or pharmacist before you take it." With three buttons: "I have read this", "Show it to this doctor" and "Call us". Only who may see the hidden prescription sees this line; a caregiver from whom it is hidden does not.
    - **This line is the only protection that is left, so for a serious pair or a double content it does not wait in the app:**
      1. **An SMS** that must arrive, urgent, not held at night, only to who may see the hidden prescription. Neutral words that still press, the same as for a changed prescription ("Important news from Dorodi. Please open the app now."), see "Interfaces".
      2. **The reminder of that line starts only after the tap "I have read this".** The steps that continue the line wait too. After the tap the first day is asked as in 37. Who may not see the note sees the line on "Today" as always, and nothing about waiting.
      3. **Not read after 2 hours** (`rx.changed_unread_minutes`, 120): the same office list as the unopened changes (26), **with the same words for both:** "Has not opened something important on the prescription. Please ask the patient to open the app before the next dose." The list shows the person and the person's own number (for a child: the managers'), no reason, no kind, no prescription number. So our staff cannot tell the two apart. As long as SMS is not live, it stands there at once, like a change.
    - A quiet pair is only the line on the page: no SMS, no office, no waiting.
    - **"Show it to this doctor":** the doctor gets the name of that one medicine; the hiding stays for everybody else. From then on this one medicine counts as visible for this doctor, so the next check (a change, a new prescription) gives an ordinary serious warning.
    - **The box carries ALWAYS, hidden or not:** "Medicines the patient keeps private are not shown to you. Ask." The medical lead signs both sentences.
    - **The box has true numbers:** "Pairs: checked against 12. Pregnancy: rules for 0 of 100 contents. Weight: not checked. Medicines from elsewhere: 2 typed by the patient, not checked." The numbers count only what is not hidden, else a number would tell the doctor. "No interactions found" is never said.
    - **A private medicine that was shown to one doctor (30 Dec 2026).** That doctor is warned with its name and answers. Everything that others can read later says only "a medicine the patient has shown to the doctor": the signed record, the row of the warning, its kind and its code, and the reason, because the doctor may write the name into it. What was really shown and answered stands encrypted in `prescription_private_warnings`, frozen with the signature. Two people can read it: the doctor who signed, and the medical lead with a written reason and a line in the log. **The seal does not cover this part.**
18. **How loud.** Three levels. **Stop:** cannot be signed. **Serious:** the line opens, a reason is needed, at least 10 characters. **Quiet:** one line, no tap, except where a rule asks for a tick. Studies find that doctors click away 46 to 96 of 100 warnings; where only the worst ones interrupt, they are read more. So a new kind of "serious" needs the medical lead.
19. **The computer writes no line.** A draft from WP-20 is a list of proposals beside the page. A line gets into the prescription only when the doctor takes it, one by one, and then it is checked like any other. `ai_draft_id` says where it came from.

### Signing

20. **What is signed: the words, in two parts.** `PrescriptionWords` builds both in a fixed order (JSON, sorted keys, numbers as text, Unicode NFC). These bytes are stored encrypted and never built again.
    - **Both parts say in which form they are written: `"format": 1`, from the first signature on,** inside the signed bytes. Paper, page, QR page, phone and "Printed again" all ask `PrescriptionWords::read()`, and that chooses the reader by this number. When the words change one day (a new way of taking, a new field), they become format 2 with a reader of their own, and **the reader of format 1 is never deleted**, because its papers live for years. A number that a program does not know is never guessed at: the page says "Please open the paper", the phone shows the stored PDF. Without the number nobody could tell later which rules an old prescription was written by.
    - **For the patient:** number, version, patient (name, age, sex, weight of a child), doctor (name, degrees, BMDC number), date, label, diagnosis, every line as fields AND as the printed sentence, tests, advice, follow-up. The paper, the patient's page and the QR page are drawn **from these bytes**, never from the tables. A new layout in five years cannot change what was said.
    - **For the record:** the three facts, the answers to "seen in person?", each warning with its reason, and what it was checked against (number of the rule set, of the medicine list, how many pairs).
    - **Two hashes, one seal over both.** So the first part can be proved alone, and nobody has to hand out the second to do it. The hash the doctor's page sends back (`wordsHash`) covers both.
    - **Who reads the record part:** the doctor of the consult, and with a written reason the supervisor and the medical lead. **Nobody else and no other program:** not the paper, not the page, not the phone, not a caregiver or a parent, not WP-21, not WP-22. A girl of 15 can say "pregnant" to the doctor without telling the phone of her father.
    - **Nobody of the office reads the prescription of their own side** (decision of 30 Dec; own side as in 24: the doctor of the consult, the patient, whoever paid, whoever manages or cares for one of them, **and every adult of one family with one of them, also without a child and without a share**, by every login with the same phone number; `PersonsNear` of Accounts, as plan-WP-15 decision 21. It names too many rather than too few, also somebody who has left the family: then a colleague does it). The answer is 409 `office_decides`. For a supervisor the medical lead reads it, for a medical lead another medical lead. **Why:** a father who works for us as a supervisor could else read here, with any reason, the "pregnant" that his daughter told only the doctor. The refusal leaves the line `prescription.read_refused` in the audit log: who and which prescription, not what stands in it and not the typed reason. The patient's own way to the own paper does not go through this door and stays as it is.
    - **Every export carries the same sentence, always:** "Doctors also keep notes for the record. Ask us if you want to see them." So nobody can see from it whether there is something. What a parent may learn is for the lawyer and the medical lead.

    Signing is possible when the call has ended. Not during it.
21. **Who may sign.** The doctor of the consult, in a session of the console or the doctor app, with a full login (phone code and second step) not older than `rx.sign_session_max_hours` (12); older: the second step once, then the tap. `mayPractise` and `StillSignedIn::assert` are asked **inside the transaction, under its locks and before anything is built**, and the trigger asks login and doctor once more. So a stolen laptop cannot sign in the second in which the doctor presses "sign out everywhere". A doctor whose papers ran out yesterday cannot sign today. The page says why, the draft stays, and the consult goes on the office's list at once, because a patient is waiting. What was signed before stays valid.
    **Closing (24) and cancelling (26) do not ask `mayPractise`:** stopping something dangerous is always allowed to the one who signed it.
22. **One transaction,** in this order: person, user and login (`StillSignedIn`), consult, prescription, versions (the current one must not be cancelled); ask `mayPractise`; build the words; compare `wordsHash` with the preview the doctor saw (409 `changed_since_preview`); check (9); seal; supersede the old version if there is one; sign; move the pointer; close the consult if it is still open (24); vault item, time line, reminders, follow-up; look at hidden medicines (17); **the notices to the patient's side, as rows of the same transaction** (WP-15 decision 1); audit. After the commit: the job for the paper.
23. **The seal.** Ed25519 from PHP's sodium over a fixed word, the version's id and the two SHA-256 of the words. The secret key stands in the server's environment, its public part and its number in a file of the code, so old seals can be checked after a key change. It proves that the words were not changed in the database behind our back. It does **not** prove that the doctor held the phone, and **it does not cover the state**: who has the database can turn "cancelled" back into "signed". Therefore `prescriptions:verify` compares each night the seals AND every cancel in the audit log with the state of its version and of its prescription (cancelled, and still pointing to that version), and raises an alarm.
    - **The lists outside the database.** Each night it also writes one line for every signed version that stands in no list yet: id, key, both hashes. So a missed night is caught up. **And it reads the old lists again:** a line whose version is gone from the database or has other hashes is an alarm; that is the only thing that finds a deleted version, or one sealed anew with a stolen key. **The audit log knows every list** (`prescription.seal_list_written`: name, number of lines, SHA-256; no word of a prescription): a list that is gone, changed or not written by us is an alarm every night. **What is suspicious never gets into a list:** a version whose seal does not hold, or that was signed before the last list and stands in none, is reported every night until a person has cleared it up. A list that cannot be written, read back or read is an alarm too, never silence. The very first list is said in the output. No lawful erasure of a signed version exists (40); if one ever comes, it must leave a trace that this check asks.
    - **Where the lists lie:** `RX_SEAL_LIST_DISK`. `local` is for a developer PC only: whoever has the server has the lists as well. **Before real patients it must be a bucket of its own with object lock (write once), like `deletion-log` (spec/01, 9.1), with a key that cannot delete.** Today no such disk is set up, and the seals of the audit log lie in the same database: they do not help here. Without object lock the check still sees a list that was taken away, but nobody can bring it back. A list must not live longer than the audit log that knows it (`retention.audit_logs.years`), or it counts as not ours.
    - **A sealed copy of the key** lies outside the server; two named people can open it. Where, the lead writes into the runbook before real patients.
    - **Key lost:** a new one with a new number signs from now on; old seals are still checked with the old public part.
    - **Key stolen:** new key at once; every seal of the old number is compared with a list of hashes that `prescriptions:verify` writes each night outside the database. What was not on the list before the theft shows "Cannot be confirmed. Call us." The papers of that last day are then looked at by hand.
24. **Closing the consult.** WP-17 is the only one that writes `closed_at`, `close_kind` and `followup_window_until`.

    | Case | `close_kind` | Checklist | Where the reason stands | Written anew within 14 days (1) |
    |---|---|---|---|---|
    | signed, all points done | `signed` | time | none needed | after a cancel |
    | signed, a point is open (`ChecklistState::open`) | `signed` | empty | `close_reason_enc` | after a cancel |
    | the talk helped, no paper needed | `no_prescription` | time or empty | `close_reason_enc`, always | yes, unless the outcome is `not_enough` |
    | the call could not give care (the meaning of spec/02): the doctor closes, **only when the outcome is `not_enough`** | `unable_to_complete` | empty | `close_reason_enc`, always | never |
    | the doctor cannot or does not sign: supervisor or medical lead closes for the doctor, with any outcome | `unable_to_complete` and `closed_for_doctor` | empty | `close_reason_enc`, always | never |

    `closed_by` stands on every one of them.

    - **Money, one rule: closing moves no money.** What is owed was written by WP-16 together with the outcome, also when the doctor signs afterwards. **Only "close for a doctor" calls `RefundDoor::owe(booking, refunds.not_enough_service_bp, 'call_not_enough')`,** in the same transaction; a debt that is there already stays, nothing is owed twice. **It does so with any outcome, also with `enough`:** the talk may have been good and the patient still has no paper (plan-WP-13, "Interfaces", WP-17).
    - Is the outcome `enough` or still empty, the doctor's page does not offer "The call could not give care". It says "Our office decides that" and gives the number.
    - **"Close for a doctor who cannot"** is one route, for a supervisor or the medical lead, with a fresh second step. It throws the draft away, tells the patient in the app and by SMS (it is about money, row in "Interfaces"), and offers a new booking. Nobody signs for another doctor. **Nobody closes a consult in which they are the doctor, or one of their own side** (the patient, whoever paid, the doctor, by every login with the same phone number: the rule of plan-WP-13 decision 44, and everybody of their own family as in 20); the answer is 409 `office_decides`, and the medical lead does it (decision of 30 Dec). **It takes the booking first, then the consult** ("Lock order"), because `RefundDoor` writes the booking.
    - The share of the doctor is released by `ended_at` AND `service_outcome` after 7 days (WP-13 decision 37). The office's list shows such a consult after 2 hours, long before.
    - **Closing answers nothing about the call.** Was `service_outcome` empty, it stays empty, whoever closes, and the consult stays on the office's list of WP-16. That list, its count, its alarm (`CallsCheck`) and its index ask `Consult::waitsForAnswer()` (`ended_at` set, `service_outcome` empty) and never the status.
    - A reason is for us and the doctor. The patient reads only "Closed without a prescription" and our number.
25. **A bad line, a double tap, a forgotten one.**
    - The tap sends an idempotency key. The same key gets the same answer. A second key finds a signed version and gets "Signed at 14:05".
    - No answer: the page asks `GET /consults/{id}/prescription` until it knows. It never says "signed" by itself, and never "not signed" while it does not know.
    - A draft that is not signed 30 minutes after the call (setting) reminds the doctor. After 2 hours (setting) it stands on the office's list. The patient's page says "The doctor is still writing", not a time.
26. **Change and cancel.**
    - **Change:** only the doctor who signed, with a reason, as long as the doctor may read this patient (`access.consult_window_days`, 14). It copies the version into a new draft; the old one **stays valid until the new one is signed**, and the page says so in one sentence, with a second button beside it: **"Stop it now"** (cancel, then write anew, 1). A change that is never signed changes nothing; the draft is deleted after 24 hours. **Cancelling deletes an open change in the same transaction:** what is cancelled cannot come back to life by a signature.
    - **Cancel:** the doctor who signed, at any time, also after the 14 days: then the page shows the doctor this one paper and nothing else of the patient. Or the medical lead, for a doctor who is gone, **also on their own side** (decision of 30 Dec 2026): stopping a dangerous paper is safety and may not wait for a second person, it opens nothing to read, and it stands in the audit log. The audit line then says `own_side: true`, asked behind the lock of the person, and the other active medical leads and the admins get a notice with the number of the prescription and no word about health; when there is nobody else, the audit line is enough. This door asks for the role as well as the key, because every doctor holds the key for the own ones. With a reason. It counts at once.
    - **Who hears of it:** everybody who may read this prescription at this moment (not who booked it last month), in the app and by SMS, not held at night. The app says for whom, the SMS does not, and no medicine is named. The exact row and the words stand in "Interfaces". A pharmacy that has it from us gets it through WP-22.
    - **If nobody of the patient's side has opened it** after 2 hours (setting), it is a task for our people to call and stands on the office's list with the phone number, in the words of 17. The doctor's own look does not count, and neither does somebody the prescription was only shared with: only the person, a manager of the family or a caregiver ends the watch. **As long as SMS is not live, it stands there at once;** the program asks the state of the SMS door, nobody has to remember it.
    - The words of the reason are for the patient too, so the page says that above the field.
    - Reminders of the old version stop in the same transaction.

### The paper (17b)

27. **What stands on it.** Only the patient's part (20): Dorodi's name and address, the doctor's name, degrees and BMDC number; the patient's name, age, sex, weight of a child; date, number, version; the label; the diagnosis; medicines in capitals; tests; advice; follow-up; the QR. Empty parts are not printed. **The contact is Dorodi's address and phone number,** not the doctor's own: that one is private (plan-WP-11 decision 47). A secondary source says that an online pharmacy must see a contact address; whether ours is enough is for the lawyer.
28. **Made by the locked Chromium container** behind `Core\Documents\PdfMaker` (plan-WP-13 decision 36), first choice Gotenberg in its Chromium-only image, pinned by its digest. No internet, no script, nothing writable but its temporary folder and its home in memory. The page we send holds everything: letters, pictures and QR as parts of the page. **Our own check refuses to send a page that names any outside address,** because the container only leaves such a picture out and still answers "200" (measured).
29. **Looks.** A4, black on white, no grey areas, 14 mm margin; medicines 15 point, directions 13 point, nothing below 10. Hind Siliguri for Bangla and English, from our own files. Under each medicine the row of pictures of its kind (table in 5): rising sun with "সকাল", high sun with "দুপুর", moon with "রাত", the number big; a plate for food; **a clock with the minutes** ("30 min before food"), as CR-14 wants it. Then the sentence in Bangla, then in English, with "1+0+1" in front. The three times must differ without colour.
    **Pictures never stand alone.** In a small study in a hospital in Dehradun, 8 of 100 patients who could not read understood all ten standard pictures. So before the pictures are final, ten to fifteen people who cannot read are asked what they mean (list for the pilot).
    **Against additions by hand:** a line under the last medicine, "Medicines: 3", "End of the list"; every page carries number, version and "page 1 of 2". The total to sell (marks times days) is printed for tablets and capsules.
30. **Made once, kept for ever.** A job makes the PDF, `storeGenerated` seals and stores it, `pdf_file_id` is written once. It never asks about disk room. `prescriptions:finish` (every 5 minutes) catches what got lost: **it looks first for a file under the version's path** and takes that one, so that no second file with a diagnosis lies around. It also makes what 17a could not make yet for signed practice rows: vault item, time line, reminders. The patient sees the words at once, also while the PDF is not ready.
    **The same words do not give the same bytes:** Chromium writes the time into the file (measured). So the stored file is THE file, and the hash of the words is the proof. If a file is ever lost, the paper is drawn again from the words, on request, with the line "Printed again on (date)". It is not stored in the place of the old one.
31. **A replaced or cancelled version** can still be opened. The page and a new print carry a thick frame "REPLACED on (date)" or "CANCELLED on (date). Do not use." The stored file itself stays as it was. A paper in a drawer cannot be called back: that is why the QR exists, and the paper says beside it: "Pharmacy: please scan before you sell. **The page must begin with (address of our website).**" A forger can print a code that leads to a page of his own; the address in letters is the only thing that shows it.
    - **The address is a setting, NEW `rx.check_address`,** and stands in the QR and in the letters beside it. Empty, the default, means the address of our website, as it is today. It takes only `https`, a name without a path, and only a name this server answers to (`TRUSTED_HOSTS`), so a typing error cannot send every pharmacy to a stranger. New papers carry the new address, old papers keep theirs.
    - **The rule for old addresses: an address that was printed once keeps working for as long as papers are kept.** It must show the check page itself, under its own name, and not only lead on to the new one, because the paper in the hand says "the page must begin with" the old one. So the old name stays paid for, with its certificate, and nobody else can buy it and answer GENUINE. This rule stands in the runbook of WP-25 with the list of all addresses ever used (`setting_changes` has them).

### The QR page (17b)

32. **`GET /{locale}/rx/{code}/{version}`**, public, without an account, without a script, light enough for an old phone. `no-store`, `noindex`, no referrer. The code is 128 random bits (26 letters and digits), new per prescription. The version in the address says which PAPER is held, so the page can say "This paper is version 1. It was replaced on 3 January. Do not sell from it." Without the version the page could only speak about the newest one.
33. **What everybody sees:** the word GENUINE (valid), REPLACED or CANCELLED, with a colour and a sign; doctor's name and BMDC number; the date with its age and, when the days are over, that too: "Genuine. Written 14 months ago. The course has ended."; **how many medicines**; and "Check the address above: it must begin with ...". There stands the address under which the page was opened, if it is the one of `rx.check_address` or was it once (31); under any other name there is no such page (404). Not the diagnosis, not the medicines, not the name, **no initials and no age group**: doctor, date and initials together lead to a person (spec/06, threat T25). Initials and age group come only after the six digits (35). A wrong code and a prescription that does not exist give the same page, NOT FOUND, with "Do not sell. Call us."
    **Limits.** 120 pages a minute per address, not 30: in Bangladesh many phones share one address. Who is over it sees "Too many checks at the moment. This says nothing about the paper. Call us", never something that looks like NOT FOUND.
34. **What the page checks before it says GENUINE:** the state of the version (not a label beside it), the seal, the words. A broken seal shows "Cannot be confirmed. Call us." and raises an alarm. The page keeps answering when the patient's account is switched off or deleted and when the doctor has left: a paper in the pharmacy must stay checkable. A doctor whose registration was taken away does not make old papers invalid by itself: the medical lead gets the list of what that doctor signed in the last 30 days and cancels where needed.
35. **A true code on a false paper.** Somebody copies the QR of a real prescription onto a paper of his own, or writes 30 where 3 stood. The page above says GENUINE, and the number of medicines may even fit. **Only a comparison of the medicines finds it.** Proposal: the paper carries a check number of six digits, printed beside the QR but not inside it. Who types it sees the lines of medicines, initials and age group to compare, nothing else: no diagnosis, no name. Who has the number has the paper in the hand, **or a photo of it**, and has read them already. **Only wrong tries count: 5 an hour per code and address, 30 a day per code altogether.** So a stranger with a photo cannot easily lock the honest pharmacy out, and 30 of a million is no way to guess. An old version shows no medicines. (Question 2; the accepted spec says "never the medicines".)

### The patient (17b)

36. **One page, `/app/prescriptions/{id}`,** drawn from the signed words. On top: "Today" with morning, noon, night, each with the pictures, words and numbers of the paper. Then each medicine: how many days, until when. The diagnosis stands below, folded: phones are shared.
    - **One line stands on every prescription page, for every reader, always:** "Before the first dose, {person} should open this prescription in their own login." For a child, and for a person without an own login: "Before the first dose, somebody who looks after {person} should open this prescription in their own login." It tells nobody anything, because it is always there. It is what reaches a wife who buys and gives the medicine and must not see a note (17). It stands on the page, not on the paper and not on the QR page.
    - **It lies in the vault** as a system item (`CreateSystemVaultItem`, NEW in the Vault module) and on the time line. The title is "Prescription, date": no doctor's name (one search leads from it to the speciality), no diagnosis, no medicine.
    - **One hide for both doors, one place for the rule.** For a paper with a `prescription_version_id` the vault asks the hide rules of the PRESCRIPTION, all kinds of them, also "hidden from this one person". Hiding or showing such a paper in the vault writes the rule of the prescription. Nothing is copied. So the paper of version 2 is hidden from the first second, as version 1 was.
    - **The paper in the vault follows the scope `prescriptions`,** not `vault_all`: a caregiver who may read prescriptions sees it in both places, everybody else in none. `VaultAccess.php` gets this rule in 17b, with the Vault owner's review.
    - **Who may read:** the patient's part (20), through `PersonAccess` with the scope `prescriptions` (WP-08): the person, the parent of a child, a caregiver who was allowed, the doctor inside the consult and its 14 days. When a child turns 16, WP-08's rules decide at that moment, not this plan. Hidden items stay hidden. Every reading by somebody else leaves a line.
    - **Without internet:** "Keep on this phone" saves the PDF. The page says that anyone who uses the phone can open it. The phone app (WP-30) will keep it locked. A web page alone cannot promise to open without a line.
    - **Forgotten a dose?** We have no source for an answer. The page says "Ask your doctor or pharmacist" with a button. Not more, until the medical lead has written a text.
37. **Reminders.** Made with the signature by `DosePlan`, as the table in 5 says for each kind; whether one rings on a day is asked of **one** function, `medication_reminder_rings_on`, by the page "Today" and by the running job. The times come from `reminders.medicine_default_times`, "before food 30 minutes" rings 30 minutes earlier. The first day begins when the patient taps "I have the medicine"; without a tap, the next morning. **That is the first day of a line that stands alone, or of the first line of a chain. A line that continues another begins the day after the last day of that line (5), and moving the first day moves the whole chain.** A weekly one begins on its first named weekday. The last day is the day of the last of its times (`times_total`). A line with an unread serious note waits (17). The patient can move times or switch off; the times of one medicine all differ, and how many there are comes from the signed line, never from the row that can be changed. The text on a locked phone says "Time for your medicine", never the name. WP-15 sends them; without the phone app they appear only on the open page, and the page says so. The buttons "taken, later, skip" need a phone that rings: WP-30. `stillWanted` asks before sending: version still signed, reminder still on, no serious note unread on this line or on one before it in the chain. Cancel and change stop every reminder of the version, so the whole chain.
    **"Until the next visit" does not end in silence.** It ends at the follow-up date, at the latest after 90 days (setting). Seven days before (setting) a notice says "Book your visit. Do not stop this medicine without asking your doctor", and after the end "Today" keeps the line with the same words. The medical lead words it.
38. **Tests and follow-up.** Tests are lines of the signed words and are shown with "Where can I do this?" (WP-22). A follow-up date makes a row in `follow_up_plans` and a button "Book", which opens WP-12's booking with this doctor (kind `follow_up`).
39. **Showing a report afterwards: sent, not booked** (FL-17). `POST /app/consults/{consult}/report`: papers from the vault and a note, free, until `consults.followup_window_until`. That column is written once at closing from `followup.report_window_days` (14), so a changed setting does not move a window that has begun.
    - It is one row in `doctor_chats`: origin `report_followup`, fee 0, assigned to the doctor of the consult. One per consult, held by a UNIQUE index; more papers can be added until the doctor has answered. No slot, no call, no kind of booking.
    - **The papers are shared with this doctor until the later of the two** (decision of 30 Dec 2026): the end of the window, or the moment the answer is due, because a report that comes in the last hours of the window is due 48 hours later. Once the answer is given they close with the window, and at once when the window is over. A share that the family has made longer since stays as they gave it. The page says how long, before anything is sent.
    - The doctor gets a notice and a line in the console, reads, and **answers in writing or offers a visit**; an offered visit is a `follow_up` that the patient books and pays like any other. No answer after 48 hours (setting, our guess): the office's list.
40. **Reading and deleting.** The copy of somebody's data holds every signed version with the patient's part of the words, and always the sentence of 20 (`PrescriptionsSection`). The access log gets `prescription` with who and why. Prescriptions stay after an account is deleted for as long as the law wants (person-data-map line 125), locked; reminders go (line 126).
41. **New settings:** `rx.signing_enabled` no, `rx.unsigned_remind_minutes` 30, `rx.unsigned_office_minutes` 120, `rx.changed_unread_minutes` 120 (for changes and for notes, so that they look alike), `rx.weight_below_age` 12, `rx.pregnancy_from_age` 12, `rx.pregnancy_to_age` 55, `rx.ask_above_units` (4 tablets, 4 capsules, 40 ml, 10 drops and so on; it asks "Really?" and never stops), `followup.report_answer_hours` 48, `reminders.medicine_max_days` 90, `reminders.medicine_end_notice_days` 7, `rate_limits.qr_check_number` 5 an hour and 30 a day, `rx.check_address` empty. **Changed:** `rate_limits.qr_verify` from 30 to 120 a minute; `documents.number_prefix` gets the key `prescription`, default `RX` (1). Ages, units, hours and days are **our guesses, for the medical lead**.
    - `rx.check_address`: text or empty, at most 100 letters, global, `settings.edit`, for new papers (`new_records`), PIN of the class brand. On the page: "Address for checking a prescription", "Printed beside the QR code. Empty means our website. An address that was printed once must keep working for as long as papers are kept." / "প্রেসক্রিপশন যাচাইয়ের ঠিকানা", "QR কোডের পাশে ছাপা হয়। খালি থাকলে আমাদের ওয়েবসাইট। একবার ছাপা হলে সেই ঠিকানা কাগজ যত দিন রাখা হয়, তত দিন চালু রাখতে হবে।" The description of `documents.number_prefix` names prescriptions too, in both languages.

## States

| Version | To | Who |
|---|---|---|
| (new) | `draft` | `SaveDraft`, `StartChange` |
| `draft` | `signed` | `SignPrescription` only |
| `draft` | deleted | closing without a prescription or for a doctor who cannot; cancelling while a change is open; an unsigned change after 24 hours |
| `signed` | `superseded` | `SignPrescription` of the next version, same transaction |
| `signed` | `cancelled` | `CancelPrescription` |

`prescriptions.status` is a label for lists. Whoever needs the truth reads the version. The database checks at the end of each transaction that both say the same.

## Lock order

WP-12's and WP-16's order stays: persons, users, slot, seat, booking, entry, consult, call session. WP-17 adds behind it: **prescription, its versions by number, then login, doctor, rule set and contents (FOR SHARE, by the triggers), then new rows.** `CloseForDoctor` takes the booking at its place, before the consult. **Whoever writes several contents takes them in the order of their id, and a login always before a doctor's row:** the other way round ran into a deadlock with a signature, and the loser was the one who forbids. So `ForbidContent` also tries again after a deadlock. `StillSignedIn` writes the user row at its place in this order, never later. **The locks on person, consult and prescription are no-op UPDATEs, not `FOR UPDATE`** (rule of this repository: a lock alone lets the other side read an old snapshot at REPEATABLE READ). The rows the trigger only reads itself (login, doctor, contents) may be locked with FOR SHARE: a change of the same row is then seen or ends in an error, tried at both levels. The import and the publishing of rules take only their own tables. The container for the paper and the SMS service are never called inside a transaction.

| # | Race, on two connections, both orders | What must be true |
|---|---|---|
| R1 | two taps on "sign", with one key and with two | one signature, both hear "signed at" |
| R2 | sign against save of the same draft from another window | what is signed is what the preview showed, or 409 |
| R3 | sign against the publishing of new rules | the new rules were asked, or the signature came first |
| R4 | sign against a content that becomes `never_remote`, alone and together with its salts | refused, or signed before; the forbidding always arrives |
| R5 | first save in two windows; and a new draft after a cancel in two windows | one prescription |
| R6 | signing a change against cancelling the old version | one of the two; never a signed change of a cancelled one. **Tried at both levels** |
| R7 | sign against "close without a prescription" | one end of the consult |
| R8 | two jobs make the same PDF | one file, no orphan |
| R9 | cancel against a reminder that is being sent | not sent, or sent before the cancel |
| R10 | two reports sent for one consult at once | one row |
| R11 | sign against "sign out everywhere" (login taken away) | refused, or signed before. **Tried at READ COMMITTED and REPEATABLE READ** |
| R12 | sign against the end of the doctor's approval | the same. **Tried at both levels** |
| R13 | the doctor signs while a supervisor closes for the doctor | one end of the consult |
| R14 | the end of the call owes the part of "not enough" while a supervisor closes for the doctor | both are done, one debt: the part of whoever came first |

## Threat model

| Danger | What could happen | What stops it | What is left |
|---|---|---|---|
| **The wrong medicine is picked** (look-alike, first hit) | somebody is hurt | content in large letters, no automatic first hit, preview, both names on the paper (14) | a doctor who picks and signs without reading |
| **The app looks safer than it is** | the doctor relies on a check that never ran | "Not checked by the app", the number of known pairs, unmatched allergies by name (16, 17) | habit |
| **A check is walked past** by a mixture, a salt, another spelling, a typed name, an open old window, a direct call | a forbidden medicine is signed | contents of every line and other names; unknown contents stop; typed brands are compared by whole words, also with brands that left the list; a name forbidden later takes its salts along; check inside the signing; trigger in the database (4, 9, 10, 22) | a typed brand that says nothing with wrong contents beside it; a sentence in the advice, which the doctor ticked; a wrong content in our own list |
| **One person shortens the forbidden list** | morphine by telemedicine; a dangerous pair made harmless | taking off, contents, groups and pairs need two named clinicians, held by the database; a yes is used up; pairs never change (10, 17) | two people who agree on something wrong |
| **A new medicine is dangerous together with a hidden one** | somebody dies, and the program knew it when the doctor signed | SMS, the reminder of the line waits, the office calls after two hours, and the line for every reader "Before the first dose ..." (17, 36) | the patient does not open the app and nobody is reached; the pair is not on our list |
| **The steps of one course are taken together** | 7 tablets instead of 4, and no slow end | the next step begins the day after the last; the database holds the days together (5, 37) | who goes by the paper alone and does not read "then" |
| **Somebody else signs** (unlocked computer, stolen session) | a false prescription | full login within 12 hours, app lock, `mayPractise`; login and doctor are asked again inside the transaction and by the trigger; the doctor sees everything signed in his or her name (21) | a borrowed, open phone. The lawyer's point C-09 |
| **Signed words are changed in the database** | nobody can trust any prescription | guards; seal with a key outside the database; nightly check of seals and cancels (23) | the state is not sealed: until the next night a cancelled one could show GENUINE; whoever has database AND key |
| **False paper** | medicines for misuse | QR, count, end line, check number (29, 33, 35) | a pharmacy that does not scan |
| **False code:** the QR leads to a copy of our page | the same | the address in letters beside the QR and on the page (31, 33); a line in the leaflet for pharmacies (WP-22) | a pharmacist who does not look at the address |
| **An old address of ours runs out and somebody buys it** | every old paper leads to a page that says GENUINE to anything | the rule in 31, the list of all addresses in the runbook, a check of the certificates each night (WP-25) | if we close down |
| **A stranger locks the pharmacy out** of the six digits | a true paper cannot be compared | only wrong tries count, per code and address (35) | somebody who uses up 30 tries a day; the first page still answers |
| **Codes are guessed or collected** | who saw which doctor | 128 bits; limit; no initials without the six digits; codes are cut out of our web server's logs | whoever photographs a paper |
| **A stranger learns the illness** | shame, blackmail | neither QR page, notice, SMS nor title names illness, medicine or doctor to a stranger, except the doctor on the QR page | the paper itself shows the diagnosis (BMDC wants it) |
| **Somebody of the family learns what was only for the doctor** (pregnancy, a hidden medicine) | violence at home | two signed parts; the same sentence in every export; one hide for both doors; the note about a hidden medicine only for who may see it; the line "Before the first dose ..." stands always; the office reads one sentence for changes and notes (17, 20, 36) | the diagnosis on the paper can tell it anyway: the doctor chooses the words. An SMS "Important news" on a shared phone: it is the same text for a change and for a note. A reminder that stays silent. Our staff: who reads this prescription with a written reason, or the message log with its own right, can guess that it was a note and not a change, but not about what |
| **Text of the doctor carries code** into the paper | the container reads our files or calls out | all text escaped; no script; no network; page with an outside address refused (28) | a hole in Chromium itself: the monthly update |
| **An old version is used** | the wrong dose | SMS, frame, QR with version, office calls (26, 31, 32) | a paper bought from before the change |
| **A pharmacy sells twice from one paper** | too much medicine | not stopped: we do not know what was sold | said on no page as if we did |
| **Staff read out of curiosity** | trust is gone | only a supervisor or the medical lead, with a written reason and a line in the log; never of their own side (20), and the refusal is logged too | a real case read too widely; a relative with another phone number and without a link in the app is not known to us |

## Routes: who may call each one (deny by default)

Every write takes the row version or an idempotency key. A route without a line here does not exist. **As built, WP-17 has no `/api/v1`:** the calls (WP-16) have none either, so an app could not reach a consult. The package that builds the phone apps adds the names of spec/05 (lines 268 to 294) over the same Actions; every answer of the console is plain JSON already.

| Route | Right and rule | Input | Limit | Leaves |
|---|---|---|---|---|
| GET `/console/consults/{consult}/prescription` | `prescriptions.drafts.edit`, own consult | none | `api` | access log |
| PUT, same address | same; consult `in_progress`, `interrupted` or `ended`; or `closed` while a change is open (26), or when its last prescription is cancelled or it was closed with `no_prescription` and no money goes back, within 14 days (1) | whole draft, version | 60 a minute | rows |
| POST `.../prescription/allergies` | same | what the patient said today | `api` | a row in the profile, source `doctor` |
| POST `.../prescription/preview` | same | version | `api` | nothing; answers words, warnings, `wordsHash` |
| POST `/console/prescriptions/{prescription}/sign` | `prescriptions.prescriptions.sign`, own consult, decision 21 | `wordsHash`, key | 10 a minute | audit |
| POST `/console/consults/{consult}/close` | `doctor_portal.consults.close`, own consult; not `mayPractise` | which case (24; `unable_to_complete` only with the outcome `not_enough`, else 409 with the number of our office), reason, key | 10 a minute | audit |
| POST `/admin/consults/{consult}/close-for-doctor` (medical lead), POST `/console/office/consults/{consult}/close-for-doctor` (supervisor: a doctor account has no way into the admin area) | NEW key `prescriptions.consults.close_for_doctor`; fresh second step; the own consult or one of the own side: 409 `office_decides` | reason, key | 10 a minute | audit, money through `RefundDoor`, notice |
| POST `/console/prescriptions/{prescription}/change` | `...amend`, the signer | reason, key | 10 a minute | audit: that a reason was given, never its words |
| GET `/console/prescriptions/{prescription}` | `...cancel`, the signer; also after the 14 days (26) | none | `api` | access log; this one paper and nothing else of the patient |
| POST `/console/prescriptions/{prescription}/cancel` | `...cancel`, the signer | reason, key | 10 a minute | audit without the words of the reason (they stand in the version), notices |
| POST `/admin/prescriptions/{prescription}/cancel` | `...cancel` (medical lead), fresh second step | reason, key | 10 a minute | audit, notices |
| GET `/admin/prescriptions/{prescription}` (medical lead), GET `/console/office/prescriptions/{prescription}` (supervisor, while an approved doctor) | `...read`, and no other role that holds the key | none | `api` | nothing: the page shows the number and asks for the reason. Every signed prescription, not only of an own shift: spec/03 M06 gives the supervisor "R", a written reason, without a note that narrows it |
| POST `.../read` at both | same; both signed parts | written reason, in the body: an address stands in the log of every web server | `api` | access log, audit with the reason |
| GET `/console/medicines` | `prescriptions.medicines.search` | 2 letters at least, 20 rows | 120 a minute | nothing |
| GET `/console/reports`, GET `/console/reports/{chat}`, POST `.../answer` | `doctor_portal.chats.answer`, own chat; while it waits for the answer, then as long as this patient may be read | answer in words, or "offer a visit", or both; key | 10 a minute | notice |
| POST `/console/prescriptions/{prescription}/private-warnings` | `...sign`, the signer, inside the days of reading | none | `api` | access log |
| POST `/admin/prescriptions/{prescription}/private-warnings` | `...read`, the medical lead alone, never of the own side | written reason | `api` | access log, audit with the reason |
| GET `/admin/contents`, POST `.../{ingredient}/forbid` | `prescriptions.medicine_rules.edit` | source, reason | `api` | audit |
| POST `/admin/content-questions`, POST `.../{question}/answer` | same right, fresh second step; **another person answers** (10) | kind, name, reason, source; yes or no | `api` | audit |
| GET `/app/prescriptions` (sends on to the person who is picked), `/app/people/{person}/prescriptions`, `/app/prescriptions/{prescription}`, `.../versions/{version}` | `...read` through `PersonAccess`, scope `prescriptions` | cursor | `api` | access log when not own |
| GET `.../{version}/pdf` | same, then a signed link | none | 30 a minute | access log when not own |
| POST `/app/prescriptions/{prescription}/start` | own side | the first day, key | `api` | row |
| PATCH `/app/medicine-reminders/{reminder}` | own side | on, times (all different, as many as the signed line has), key | `api` | row |
| POST `/app/private-conflicts/{conflict}/read` | only who may see the hidden prescription (17) | none | `api` | who read it and when |
| POST `/app/private-conflicts/{conflict}/show` | the person or a manager of the family who may see the hidden prescription (17) | none | 10 an hour | notice to this doctor, audit |
| GET, POST `/app/consults/{consult}/report`, GET `/app/reports/{chat}` | own side, decision 39; a caregiver sends none and reads none | ids of vault items, a note, key | `api` | chat, shares, notice |
| GET `/{locale}/rx/{code}/{version}` | everybody | 26 letters, a number | `qr_verify` 120 a minute per address | a counter, no person |
| POST, same address | everybody (only with Question 2, answer a) | 6 digits | wrong ones: 5 an hour per code and address, 30 a day per code | a counter |

## Files that change, and their one owner

NEW unless it says MODIFIED. Paths under `apps/server`.

| Group | Files |
|---|---|
| Lead (first) | the migrations; `database/data/never-remote.php`; `database/data/{permission-matrix,settings-catalogue,person-data-map}.php` MODIFIED; `routes/{console,app,admin,api,site}.php` MODIFIED; `lang/{bn,en}/prescriptions.php`; `prescriptions-pages.d.ts`; `Modules/Prescriptions/Contracts/*`; provider MODIFIED; `Support/PrescriptionNumber.php`; `app/Core/Settings/Checks/DocumentNumberPrefixes.php` MODIFIED (the fourth kind), `app/Core/Settings/Checks/RxCheckAddress.php` |
| A medicines and checks | `Modules/Prescriptions/Checks/{CheckPrescription,RuleCheck,AllergyCheck,PairCheck,NeverRemoteCheck,WordsCheck}.php`; `Actions/Medicines/{SearchMedicines,ForbidContent,AskAboutContent,AnswerAboutContent}.php`; `Console/{ImportMedicines,PublishMedicines}.php`; `RuleData/MedicineRuleEntries.php` MODIFIED; `database/sample/{MedicineSample,RuleDataSample}.php` MODIFIED; `Models/PrescriptionWarning.php` and `PrescriptionWarningFactory.php` MODIFIED (the two `_enc` columns); page `admin/contents` |
| B writing | `Actions/Drafts/{SaveDraft,PreviewPrescription,DropDraft,AddAllergyFromConsult}.php`; `Support/{DosePlan,SafetyFacts}.php`; `resources/js/pages/console/consults/prescription.tsx`, `resources/js/kit/rx/*` (input) |
| C signing | `Actions/{SignPrescription,StartChange,CancelPrescription,CloseConsult,CloseForDoctor}.php`; `Support/{PrescriptionWords,WordsSeal,SigningReady,HiddenConflicts}.php`, `Support/Words/ReadFormat1.php`; `Console/{VerifySeals,ChaseUnsigned}.php` |
| Doors in other modules (only the owner uses its own models) | NEW: `Modules/Calls/Support/{ConsultState,ConsultStates}.php`, `Modules/Calls/Actions/WriteConsultEnd.php`, `Modules/Accounts/Actions/Profile/AddAllergyFromDoctor.php`, `Modules/Vault/Support/PapersForDoctor.php`, `app/Core/Audit/AuditSubjectReader.php`; `Modules/Booking/Support/BookingAccess.php` MODIFIED (one question more) |
| D paper and QR (17b) | `Jobs/MakePrescriptionPdf.php`, `Documents/PrescriptionPage.php`, `resources/views/documents/prescription.blade.php`, `resources/svg/rx/*`, `Http/Site/CheckPrescriptionController.php` and its page |
| E patient (17b) | `Reads/{ListPrescriptions,ShowPrescription}.php`, `Reminders/*`, `Actions/{SendReport,AnswerReport,ReadPrivateNote,ShowConflictToDoctor,MarkOpened}.php`, `resources/js/pages/app/prescriptions/*`, `resources/js/pages/console/reports/*`; in the Vault, with its owner's review: `Actions/CreateSystemVaultItem.php` NEW, `Support/VaultAccess.php` MODIFIED; `Modules/Accounts/Actions/Access/{HideItem,UnhideItem}.php` and `Modules/Accounts/Support/PrivacyFilter.php` MODIFIED (a paper with a version follows the rule of its prescription) |

## Order of work

**0. Before anything (lead).** WP-16a on `main`; Joy: "accept plan". The medical lead has seen the page "For the medical lead". The digest of the Chromium-only image is taken and the paper of "Measured" printed on one cheap printer and scanned with two phones.

**1. Lead alone (17a):** migrations, contracts, routes, words of the shared lists. `DosePlan` and `PrescriptionWords` with a fixed example file: these bytes never change again. Races R1 to R7 and R11 to R13 red with the wrong shape. **The tests freeze their clock, the database does not:** since the trigger uses its own clock, a test that signs sets the frozen clock to the real time first (one helper), and moves the doctor's papers, not the day of signing. **The list of forbidden names for the test is written by somebody who has not seen `never-remote.php`,** from the pictures of the gazette.

**2. Side by side,** each in an own worktree and test database: A `dorodi_test_wp17a_a`, B `..._b`, C `..._c`. B works against a stand-in of the checker, C against a stand-in of the draft.

**3. Stitching (lead),** in two browsers; the whole way from call to signature. `verify-WP-17a.md`, a verifier in a fresh context, pull request.

**4. 17b, cut from `main`:** D `dorodi_test_wp17b_d`, E `dorodi_test_wp17b_e`. Stitching, two real phones, a real printer, pull request.

Rules for every group: as in plan-WP-12 ("Rules for every group").

## Proof

| What | Test |
|---|---|
| Each CHECK and each guard alone, broken on purpose; back and up again | `tests/Feature/Prescriptions/SchemaTest` |
| Races R1 to R13 on two connections, both orders, at READ COMMITTED and REPEATABLE READ | `PrescriptionRaceTest` |
| **Every condition of the closed list; strongest wins; a mixture is refused for ONE of its contents** | `RuleCheckTest` |
| Every name of the **second list** (written by somebody else): alone, as a salt, in both spellings, in a mixture, as one text with "+", typed by hand, through the API; and straight into the database. An unknown content stops. A headache tablet with caffeine passes. **A name forbidden later: its salts and other names are forbidden with it, a line with the salt is refused** | `NeverRemoteTest` |
| Taken off by one person, by the same person twice, by two; **an old yes used again after "on" with an emptied decision, and after a second yes**; contents of a medicine changed; a line that hides a content of its medicine; a pair made milder, deleted, ended by one, woken up | `ContentsTwoPeopleTest` |
| A typed brand with another content in its name; "DIAZEPAM5", "MIXA FORTE", "MIXA" with a blank behind it, "MIXA" after it left the list; "INSULIN GLARGINE PEN" is signed; "stop taking diazepam" in the advice: tick, then signed | `WordsCheckTest` |
| Video 119 and 120 seconds; an audio call; a change uses the old number | `VideoRuleTest` |
| Allergy **from the profile and told today**, by name, other name, group; unmatched is named; "could not ask"; added to the profile with source `doctor` | `AllergyCheckTest` |
| Same content twice; still running elsewhere on Dorodi; "then" is no double; the box names the true numbers | `PairCheckTest` |
| **A hidden medicine: answers, warnings, record, log and time of the doctor's page are the same as without it; the patient's page has the line; a caregiver who may not see it does not.** A serious one: SMS only to who may see it; no ring of that line and of the steps behind it before the tap; after 2 hours the office's list, **with the same bytes as for an unopened change**; a quiet one: none of the three. After "show": a serious warning for this doctor, for no other. The line "Before the first dose ..." is on every page, with and without a note, for every reader | `HiddenConflictTest` |
| **For every kind of the table in 5: paper, page and reminder come to the same days, times and numbers over the whole length of the course, from every first day of one year;** both languages; half in words, zero, weekly on two days, every 5 hours without a reminder. **A course of three steps: the sum of every single day (4 five times, 2 five times, 1 five times, then 0); the first day moved: all steps moved; the same with weekly steps** | `DosePlanTest` |
| **The words, both parts: same input, same bytes, against the fixed file; another order of keys, Bangla in two spellings.** `"format": 1` stands in both parts and under the seal; one fixed file for each format, read by paper, page, QR page and API; an unknown format is refused in words and never guessed | `PrescriptionWordsTest` |
| The number: `RX`, the year in Dhaka at midnight of 31 December, 50 first saves at once without waiting and without a double; other letters in the setting; an old saved value without `prescription`; a number of another form refused by the database | `PrescriptionNumberTest` |
| **"pregnant", a warning, a reason: searched in the bytes of page, paper, API, export for parent, caregiver, phone, WP-21, WP-22: nowhere.** The general sentence stands in every export, with and without notes | `RecordPartTest` |
| One changed letter in either part: seal broken, QR says "cannot be confirmed", alarm; a cancel turned back by hand is found at night | `WordsSealTest` |
| Papers end yesterday, today, tomorrow at midnight in Dhaka; login 11:59 and 12:01 hours old; another doctor; staff; a session taken away | `WhoMaySignTest` |
| Double tap; answer lost, then asked; preview older than draft, than rules | `SignTest` |
| Each row of the table in 24; `closed_at` written once; `unable_to_complete` with the outcome `enough` and empty: refused; signed with the outcome `not_enough`: the debt stays; close for a doctor: who may, money once, with a debt there and without, the SMS; written anew after `no_prescription` (yes), after `unable_to_complete` and after money back (no); a doctor whose papers ran out can cancel and close | `CloseConsultTest` |
| Change: old valid until new signed; cancel by signer, after 14 days, by medical lead, by another doctor (refused); **a new prescription after a cancel on a closed consult**; cancelled with a change open: the draft is gone, signing it is refused; SMS without medicine or name; nobody who lost the right gets it | `ChangeAndCancelTest` |
| `rx.signing_enabled` = yes and `SigningReady` = no: refused | `SigningReadyTest` |
| Unsigned after 30 and 120 minutes; unopened change after 120, and at once while SMS is not live; the doctor's own look does not count | `ChaseTest` |
| The paper: 1 medicine on one page, 12 on more, each page numbered; no empty part; **a page with an outside address is refused by us**; text with HTML in it | `PrescriptionPageTest` |
| The PDF: Bangla letters looked at as a picture against a kept picture; words found in the file; made again carries "Printed again" | `PrescriptionPdfTest` |
| QR page: four answers, times alike for wrong and missing; no name, initials, medicine or diagnosis anywhere in the page's bytes; without script; call 121 says "too many checks"; right numbers do not count as tries; 30 wrong ones a day. **The address:** empty = our website; a new one stands on new papers in the QR and in letters; the old one still shows the page under its own name; a foreign name, `http` and a path are refused in the setting | `QrPageTest`, `PrescriptionPageTest` |
| Who may read: the whole matrix, both ways; child at 16; hidden through each of the two doors, from all and from one person; **a hidden prescription is changed: the new paper in the vault is hidden too, also from the next doctor**; caregiver with and without the scope; switched off | `PrescriptionAccessTest` |
| Reminders: each kind; before food; moved time; stopped by a change; "until the next visit" says so 7 days before and after its end | `MedicineRemindersTest` |
| One free report per consult; day 14 and 15; the setting changed in between; answered in writing; a visit offered | `SendReportTest` |
| No name, diagnosis or medicine in logs, queue payloads, notices | `PrescriptionPrivacyTest` |

By eye, in both languages: the whole way with a keyboard only, at 360 px and 1440 px, with a slow line; the printed page read by somebody of 65 years; the pictures shown to people who cannot read.

## Rollback

- **17a:** `rx.signing_enabled` (setting, "no" on a real website until `SigningReady` says yes) stops new signatures at once; what is signed stays readable. The migrations go back only when there is no prescription, not even a draft: `prescriptions:drop-drafts` deletes unsigned ones on purpose, with a yes; a signed one closes the way back for ever.
- **The address for checking** can be set back at once; papers printed in between keep the address they carry, so it must keep working too (31).
- **17b:** without the container nothing is lost: the words are there, the page shows them, the job tries again.
- **A bad list of medicines:** publish the list before; its members are known (15). **A bad rule:** publish the rule set before; drafts are checked again by themselves.
- **A bug that let a wrong prescription through:** the list "signed since (time) with (content or rule number)" comes from the lines; the medical lead cancels them one by one, and every patient gets the SMS.

## Growth

ASSUMPTION for the sums: 100 prescriptions a day at the start, 3 lines each, 40 KB of paper.

| | 10 times (1,000 a day) | 100 times (10,000 a day) |
|---|---|---|
| Rows | about 1.1 million lines a year | 11 million lines a year: split by year is then worth a look. Not now |
| Paper | 1 second each: nothing | about 3 hours of one worker spread over the day; two or three workers for the evening |
| Files | 15 GB a year | 150 GB a year, in the store, beside recordings that are far bigger |
| Search | fits in memory | the same; the list does not grow with the patients |
| Nightly seal check | seconds | after a year more than it is worth: then new ones every night, all once a month |
| **What breaks first** | the medical lead: questions about contents | **the office's list** of unsigned and unread changes: it needs people, not machines |

## Risks

1. **No real medicine list.** Everything works on 200 made-up brands. Without a list that a pharmacist answers for, no real patient.
2. **Allergy groups are empty.** The most dangerous everyday mistake (penicillin and amoxicillin) is only named, not caught, until the medical lead has filled them.
3. **The signature may not be enough in law** (C-09). Then a certificate for each doctor is needed. The seal has a place for it (`signature_method`), the work is not planned here.
4. **BMDC's lists.** Most medicines for blood pressure and sugar are on B-1, so for a patient who was never seen in person they are doubtful. That touches what Dorodi can offer at all, not only this package.
5. **Doctors are slow with it.** If a normal prescription of three medicines takes more than two minutes, they will write on paper and photograph it. Measure with two doctors before 17b.
6. **SMS is not live.** Until then every change stands on the office's list at once (26), so the office calls more often.
7. **The container is a second program that reads patients' words.** It keeps nothing, has no network and is thrown away with its memory; it must be updated every month.

## Where the documents disagree, and what this plan follows

| # | Says one | Says the other | This plan |
|---|---|---|---|
| D1 | BMDC: psychotropics never | BMDC's list A names tramadol, zolpidem, methylphenidate, phenobarbitone, list B-1 clonazepam, diazepam; the sample rules allow clonazepam and alprazolam as B-2 | never, until Question 1 is answered (10) |
| D2 | spec/08: B-1 and B-2 mean "follow-up on Dorodi" | BMDC: B-1 after a visit in person within six weeks; B-2 when a doctor or medical graduate is with the patient | sample stays, the doctor is asked in BMDC's words (12) |
| D3 | spec/08 and `MedicineRuleEntries`: label `report_follow_up` | `consults_label_check`: `first`, `follow_up`, `bmdc_follow_up` | the rule editor takes the three of the database; `report_followup` is a kind of booking |
| D4 | spec/05 line for the QR: initials and age group | spec/06 DOC-05 and threat T25: only doctor, number, date | spec/06: none on the open page; both only after the six digits (33, 35) |
| D5 | spec: "never the medicines" on the QR page | the brief: a true code on a false paper must be found | Question 2 |
| D6 | FL-17, FR-RX-12: send a report, free, the doctor answers with a note | plan-WP-12 decision 19: a kind of booking with the report fee | FL-17: sent, not booked (39) |
| D7 | spec/02: "1+0+1" | spec/02 elsewhere: "1-0-1" | "1+0+1" |
| D8 | spec/01, 03: the PDF is locked by the store and can be made again | plan-WP-13: sealed by us | sealed by us; made again only as a marked copy (30) |
| D9 | catalogue: 0 hours "turns signing sessions off" | spec/08: 0 = this guard is off | the guard is off; the text in the catalogue is corrected; on a real website 0 is refused |
| D10 | DOC-01: the doctor's contact on the paper | plan-WP-11 decision 47: the doctor's number is never public | Dorodi's address and number (27) |
| D11 | spec/08: `pregnancy` from the intake form | the form has no such question | the doctor is asked (7) |
| D12 | FL-12: precondition "checklist done" | FL-11: open points are possible with a reason | FL-11 (24) |
| D13 | spec/05: `video_only_drug` by consult mode | RT-32: by seconds of video | seconds (11) |
| D14 | spec/02: three marks, no unit | real directions: ml, "when needed", weekly, every second day, going down | extended (5) |
| D15 | the checklist CHECK of `consults` wants a time on every closed consult | FL-11: open points are possible with a reason | time OR reason (24) |
| D16 | FL-16: the reminder says "take MEDICINE" | privacy: phones are shared and lie on tables | "Time for your medicine" (37), told to Joy |

**Change requests (for the lead):** CR-17-01 the seven kinds of taking, units, "then", reminders with days (spec/02, 05). CR-17-02 contents, other names, groups, questions with two people and "never by telemedicine" as tables (spec/02). CR-17-03 the three facts and the two signed parts, each with `"format": 1` (spec/02, 06). CR-17-04 the address of the QR page with the version, without initials, 120 a minute; the word "valid" of the page becomes GENUINE (spec/03 T25, spec/05, plan-WP-10). CR-17-05 the check number (only with Question 2, answer a). CR-17-06 a PDF container also for WP-17 (build-readiness, with WP-13). CR-17-07 `cancelled_by`, `cancelled_at`, and on `consults` `close_reason_enc`, `closed_by`, `closed_for_doctor` with the changed CHECKs (spec/02 l.584); `prescription_warnings` with `detail_enc` and `override_reason_enc`; amounts as `numeric(5,1)`; `times_total`. CR-17-08 the number from a sequence, `prescription` as a fourth kind in `documents.number_prefix` (spec/02 l.656, spec/08 2.13). CR-17-09 `rx.check_address` and the rule for old addresses (spec/08, WP-25).

## Interfaces: what the next packages may rely on

- **WP-19 (console, templates, favourites):** the door is `SaveDraft(consult, lines)`. A template fills fields, never signs, and every line is checked as if typed. A favourite whose medicine is no longer active is shown but not taken. The list "my unsigned" is `UnsignedPrescriptions::for(doctor)`.
- **WP-20 (drafts by the computer):** gives proposals with their source line; `ai_draft_id`; never calls `SaveDraft`.
- **WP-21 (explaining a medicine):** `ShowPrescription::patientWords(version)` of the own signed version; no draft, no cancelled one, never the record part.
- **WP-22 (pharmacy, tests):** event `PrescriptionSigned`, `PrescriptionReplaced`, `PrescriptionCancelled` with ids only; `prescription_shares` needs a signed version (guard is there); gets the patient's part only; must tell the pharmacy of a change; its leaflet says "look at the address of the page".
- **WP-13:** owns `documents.number_prefix` for its three kinds; we add `prescription` to the setting and to its check, nothing else.
- **WP-13, 15:** `ConsultClosed` once, with `closed_at`; reviews may start. No money hangs on it.
- **WP-15, the three rows for `NoticeRules`** (the lead carries them there):

  | Notice | SMS | Mail | Pot | Held at night |
  |---|---|---|---|---|
  | 1. Prescription changed or cancelled (`prescription.changed`, `prescription.cancelled`) | yes, must arrive | | urgent | no |
  | 2. A note before the first dose (`prescription.note`) | yes, must arrive | | urgent | no |
  | 3. Closed for a doctor, no prescription (`consult.closed_for_doctor`) | yes, must arrive | | normal | no |

  - `{brand}` is the name of the app in the language of the text, never typed as letters (plan-WP-15 decision 5). With the name of today every SMS fits into one part: the Bangla ones have 63 to 65 letters (70 is the end), the English ones 91 to 107 (160). A new name that makes one longer than a part gets a warning with the number of parts, not a refusal.
  - Rows 1 and 2 stand on WP-15's fixed list: nobody can switch these SMS off. Row 3 has the key `consult_without_prescription` in `notifications.sms_by_notice`, on by default (plan-WP-15 decision 10).
  - **Row 1.** Circle: NEW word `side_prescriptions`: `PersonSide` with the scope `prescriptions`, without anybody from whom this prescription is hidden; asked again when it leaves. Written inside the transaction. `about`: the version. `StillTrue`: the version named is still the newest one.
  - SMS, English, one text for changed and for cancelled: "Important news from {brand}. Please open the app now."
  - SMS, Bangla: "{brand}: জরুরি খবর আছে। এখনই অ্যাপ খুলুন।" No medicine, no dose, no prescription: a phone in the family is read by everybody (plan-WP-15). It presses, and the app says it in full (decision of 30 Dec 2026).
  - In the app, English: "{person}: the prescription of {date} was changed. Look at it before the next dose." (or "was cancelled. Do not use it any more.") In the app, Bangla: "{person}: {date} তারিখের প্রেসক্রিপশন বদলানো হয়েছে। পরের ডোজের আগে দেখে নিন।" (or "বাতিল করা হয়েছে। এটি আর ব্যবহার করবেন না।")
  - **Row 2.** Circle: NEW word `side_hidden_item`: `side_prescriptions`, and without anybody who may not see the hidden prescription. `about`: the version, never the hidden medicine. `StillTrue`: the version is still the newest one and the note is unread. Only for a serious pair or a double content.
  - SMS: the same two texts as row 1, letter by letter, so that nobody who reads the phone can tell a private note from a change. In the app: the sentence of 17.
  - **Row 3.** Circle: `side`. `about`: the consult. `StillTrue`: always. No sum in the SMS.
  - SMS, English: "{brand}: there is news about your consult. Open the app: it shows your money and a new booking." SMS, Bangla: "{brand}: আপনার পরামর্শের খবর আছে। টাকা ও নতুন বুকিং অ্যাপে দেখুন।" No word about a doctor or a prescription: a phone in the family is read by everybody (plan-WP-15 "Nothing about illness on a lock screen"; `WhatWeSendTest` holds every SMS to it). The app says it in full.
  - **Rows 1 and 2, not opened within 2 hours** (`rx.changed_unread_minutes`, 120): a task for our people to call, with the words of 17 and never the reason (decision of 30 Dec 2026).
  - In the app, English: "{person}: after the call on {date} the doctor gave no prescription. Here you see your money and can book again." In the app, Bangla: "{person}: {date} তারিখের কলের পর ডাক্তার প্রেসক্রিপশন দেননি। আপনার টাকা ও নতুন বুকিং এখানে দেখুন।"
  - More notices, all only in the app: signed, a line about a private medicine from a quiet pair (17), end of "until the next visit" (37), a report was answered; to the doctor: a report was sent.
- **WP-12, one line for decision 19** (the lead carries it there): "`report_followup` is no kind of booking any more: a report after a consult is sent free and answered in writing (WP-17 decision 39, FL-17); `BookConsult` refuses this kind, its fee key stays unused, and a visit the doctor offers is a `follow_up`."
- **WP-08, 25:** `PrescriptionSummary::for(person)` for the export; erasing: words and PDF stay locked, reminders go.
- **WP-24, open:** a way for the office to clear up what the nightly check of the seals reports (a version that is explained, a list that was lost), by two people and with a reason. Until then the alarm comes every night (23).
- **WP-19, WP-24:** the button "close for the doctor" stands beside a row of `UnsignedPrescriptions::forOffice()`: on the console it posts to `/console/office/consults/{consult}/close-for-doctor`, in the admin area to `/admin/consults/{consult}/close-for-doctor`. Reading a prescription opens `/console/office/prescriptions/{prescription}` or `/admin/prescriptions/{prescription}`.
- **WP-24:** `UnsignedPrescriptions` and `NotOpenedYet` for the office's list. `NotOpenedYet` gives changes and notes together, in one form: person, number, since when. It has no field that says which of the two it is.
- **WP-25:** keeps every address that was ever printed alive, with its certificate (31); the list is in `setting_changes`.
- **WP-30, 31 (phone apps):** the patient's part as JSON with its own hash and its `format` (a number the app does not know: it shows the PDF and asks for an update), so that the phone can keep it locked and show it without a line, never the record part; beside it the line "Before the first dose ..." and, only for who may see it, the note; a waiting reminder does not ring; the buttons "taken, later, skip"; the optional finger print sends only "yes".

## For the medical lead

0. **Two qualified people are needed, not one:** contents, other names, groups and pairs are entered by one and confirmed by another. Before real patients, not before the build.
1. The list "never by telemedicine" in its three groups: psychotropic, chemicals (pseudoephedrine, ergotamine), under a condition (caffeine). In it: ordinary cough medicines, naloxone, naltrexone.
2. Which group of allergies belongs to which contents (first: penicillins, sulfa medicines, pain killers of the aspirin kind).
3. Every content: O, A, B-1, B-2. BMDC's list has gaps and contradictions.
4. The pairs that are "serious", first of all those that people like to hide (a medicine for potency and a nitrate). Which contents may only be weekly.
5. Up to which age the weight is asked; between which ages pregnancy; which contents need a rule for pregnancy; the upper numbers per unit.
6. One sentence about a forgotten dose, with its source, or none.
7. Whether medicines for blood pressure and sugar may be continued for a patient never seen in person.
8. Four sentences to sign: "Do not stop this medicine suddenly" (10); the two about private medicines (17); the end of "until the next visit" (37).
9. What a parent may learn of what a child under 16 told the doctor (with the lawyer).
10. **The answer "no" to "Did the patient see you in person?" (12).** As built it is written into the signed record and does not stop the signature; the doctor has ticked the warning. Shall "no" refuse the medicine instead? One line of the rules would change.
11. **Printing mistakes of the law whose meaning is not certain.** The printed word and the likely substance are both blocked until you decide:
    - "etrophine" (class ka item 4): etorphine? "hydromorphine" (ka 4): hydromorphone? "asscetrophine" (ka 6): acetorphine?
    - "etyptamine" (ka 6): etryptamine? "psilotsin" (ka 6): psilocin? "narcodeine" (ka 6): norcodeine?
12. **Two real medicines that the law names as chemicals** (ka 8): ergometrine (after a birth) and pseudoephedrine (for a cold), with ergotamine and ephedrine. Blocked until you decide.
13. **Alcohol.** Ethanol, the spirits for the skin and "all other alcohols" (kha 3, ga 2) are not blocked: they stand in harmless medicines as a solvent. Wood spirit (methanol) is blocked. Is that right?
14. **Reading for the own family (20).** Nobody of the office can read the prescription of their own side, also not in a hurry: a supervisor asks the medical lead, a medical lead needs a second medical lead. Is that right, and who is the second one? Until there are two, such a prescription is read by nobody of the office.
15. **A changed or cancelled prescription, and a private note before the first dose:** the SMS says only "Important news from {brand}. Please open the app now." It names no medicine, no dose and no prescription, because the family reads the phone. Whoever has not opened it within 2 hours is called by our people. Is that enough, and are 2 hours short enough for a dangerous medicine?

### What the list "never" catches, and what it does not

- **The sentence that ties the law to telemedicine:** BMDC, Telemedicine Guidelines 2020, table in 5.7.4, "Prohibited": "Any Narcotic and Psychotropic substance listed in the Narcotic Drugs and Psychotropic Substances Act" (`research/R5-BMDC-GUIDELINE-AUDIT-2026-12-03.md`, row 15). The schedule of the law itself does not speak of telemedicine. That BMDC means our Act of 2018 is our reading (for the lawyer, point 5).
- **Read twice.** Two readers read the pictures of the schedule without each other's list (385 lines in the second reading). `NamesOfTheLawTest` compares them both ways; every line is either forbidden or left out with a written reason.
- **It catches:** every substance the schedule names, as printed and as it is really called, by its British and American name; every salt, because the name of the substance stands in it ("fentanyl citrate"); the same words in a typed brand, and in advice, tests and own words (there the doctor ticks).
- **It does not know by itself:** ka 7, kha 5 and ga 4 also forbid isomers, derivatives and analogues without naming them. A derivative with a name of its own (for example esketamine, or methylergometrine) is not found by its name.
- **What stands behind that gap:** a content that is not on our list cannot be written at all. It comes on the list only when two people have looked at it, and one of their questions is whether the schedule means it. So an unknown derivative is stopped, not let through; the danger is a wrong yes of two people.

## For the lawyer, before real patients

1. Is the doctor's login enough as a signature, or is a certificate needed (ICT Act 2006, C-09)?
2. How long is a prescription good for, how long must it be kept?
3. Is Dorodi's address enough as the contact on the paper?
4. The schedule of the Narcotics Control Act as it is today, with every gazette since 2018, names added and taken off.
5. BMDC names a "Narcotic Drugs and Psychotropic Substances Act". Is our Act of 2018 meant? Do the chemicals of class ka item 8 count?
6. What a parent may learn of the record part, and who may ask for it with which right (export under the data law).

## Measured (25 Dec 2026, this PC, own container and own database, made-up data, both removed)

**The database part,** on `dorodi_test_p17` with PostgreSQL 18.7 and all 102 migrations of this branch:
- **Third round, after review R2, all three migrations in their new form.** Up, back, up: the schema after the way back was the same, line for line. With drafts the way back refuses with a sentence, with old lines the way up. The 66 wrong rows and steps of round two: all refused again. 42 more lines of trials with a refusal in them, each as it should be:
  - **Two people:** morphine off with yes 1, on again with the decision emptied, off with yes 1: refused. Off with yes 2, on, off with yes 1: refused. `used_at` wiped by hand: refused.
  - **Forbidden later:** "tapentadol" while "tapentadol hydrochloride" is free: refused. The salt first, then the name: goes. A line with the salt: refused.
  - **Typed brand,** content paracetamol: "DIAZEPAM5", "DIAZEPAM5MG TAB", "MIXA FORTE", "MIXA" with a blank behind it, "MIXA" after it left the list, a Cyrillic letter in "DIAZEPAM": all refused. "INSULIN GLARGINE PEN" with insulin glargine: signed; with insulin alone: refused.
  - **Pairs:** major to minor, made a sample, deleted, ended by one, woken up, a second living one: refused. Ended by two and written anew: goes.
  - **Cancelled:** cancelling while a change is open, and signing that change in the same step: refused. Race R6 on two connections, both orders, both levels: never a signed change of a cancelled one.
  - **Closing:** `unable_to_complete` with the outcome `enough` or empty, closed without a name: refused. A new prescription after "closed for a doctor" and after money back: refused; after `no_prescription`: signed.
  - **Clock:** a signature dated back by 5 days (papers ended 2 days ago) and by 1 day: refused.
  - **Amounts:** 200 ml goes, 9,999 tablets are refused.
  - **Number of times:** from every first day of 2027, "on the 5th, 3 times" rings 3 times, "on the 28th, 12 times" 12, "Monday and Thursday, 4 weeks" 8, "every 3rd day, 30 days" 10, and the last ring is the last day, 365 of 365. Weekly for 10 days, monthly for 5 days: refused.
  - **A course that goes down:** three reminders from the same first day: refused. One after the other: 4 4 4 4 4 2 2 2 2 2 1 1 1 1 1, then 0. Only the first step moved: refused; all moved: goes. Two weekly steps, 4 weeks each: 4 on four Mondays, then 2 on four Mondays.
- **From round two, not repeated:** a text of two contents and real medicines stop the way up; "Codeine Phosphate" in the list of medicines was linked to codeine by itself.
- **Everything that the reviewer had signed is refused now:** a mixture written as one text, codeine phosphate, morphine sulfate, the right spelling of methylphenidate, a line that hides the codeine of its medicine or carries another name, codeine taken out of a medicine, morphine taken off by one person (also by the same person twice, and with an old yes), 0.3 of a tablet once a week, a label "cancelled" over a signed version and the second living prescription. 99 tablets would go in, there only the question "Really?" stands before it.
- Honest ones went through: typed brand, medicine from the list, only advice (also one that names diazepam), a course of three steps with "then", weekly on Monday and Thursday.
- **Races, two connections, both orders, READ COMMITTED and REPEATABLE READ:** signing against the login taken away, against the doctor's suspension, against a content that becomes forbidden. The change first: nothing is signed (a sentence at the first level, a serialization error at the second). The signature first: the change waits until it is done. Two taps: the second changes 0 rows or gets the serialization error.
- Signing 20 typed lines beside 30,000 medicines and 3,000 contents: 0.03 seconds in the trigger; 20 lines from the list: 0.01 seconds. **The function that cuts a brand into groups of words must be PL/pgSQL:** as plain SQL the planner took it apart, read the whole list for each line, and it took 2 to 3 seconds.
- **First round** (first form of the tables): 22 wrong rows and steps, all refused, among them: two living prescriptions for one consult, marks all zero, "when needed" without a highest number, "weekly" without a day, no duration, two durations, spoons, an unread warning, a line without content, **codeine inside a mixture**, signing without the three facts, changing signed words, changing the contents of a signed line, half a cancel, waking up a cancelled version. The way back with a signed row: refused. The CHECK on the seal (none on a draft, all parts and 64 bytes when signed) was tried afterwards on a bare table of its own.
- **A hole found and closed.** The first form of the signing trigger looked only for forbidden contents. A content that became forbidden in the same second was missed and the prescription was signed. Now the trigger first locks every content of the version, then looks. Same race again: refused. It must be built in this form (race R4).
- Search in 30,000 made-up medicines: 30 ms straight after the import, 0.3 ms for four letters and 4 ms for two after `VACUUM ANALYZE`. So `PublishMedicines` runs `VACUUM ANALYZE medicines` after the switch, outside the transaction.

**The paper,** with Gotenberg 9.12.0 (Chromium 156) in a network without internet, no rights, read-only, 768 MB:
- **It crashed at the start** until its home folder was writable (`--tmpfs /home/gotenberg`). WP-13 needs to know this too.
- Bangla came out right, also the hard letter joins (ক্ষ, শ্ব, স্থ, ক্ত, র‍্য), looked at as a picture. Only our Hind Siliguri was in the file. The words can be found and copied; twice a small gap stood inside a word ("প্রচু র").
- One medicine: one page, 38 KB, 0.4 seconds. Six medicines: two pages in this first layout (four fit on one), 65 KB, 0.5 seconds; the very first call 1 second. Memory after that: 153 MB.
- A picture from an outside address and one from the container's own disk: both blocked. **The answer was still 200 with a paper,** although we had asked it to fail. Hence our own check before sending (28).
- The same page twice: the files differ in 24 places, the time of making. Setting the date afterwards does not help. Hence "made once" and the hash of the words (30).

## Pages read (25 Dec 2026)

Narcotics Control Act 2018 (act 1276) with its schedule, and Act 101 of 2026 (act 1730), both on bdlaws.minlaw.gov.bd. ISMP List of Error-Prone Abbreviations, 2024. Gotenberg's documentation: addresses it may open, security, image variants, paper size, dates. From search results only, not read in full: the review of overridden warnings (JMIR Medical Informatics 2020), ISMP on weekly methotrexate, the study of pictures in Dehradun (2011), The Financial Express on tapentadol. Our own `research/R1`, `R2`, `R5`.

## Not checked

- Everything of 17 that is not a table: the SMS only to who may see the note, the waiting reminder, the same words on the office's list. There is no code to try it on. The same for the hide rule that the vault asks of the prescription (36).
- Whether it can happen that NOBODY may see the hidden prescription (a person without a login, hidden from every manager). Then no SMS goes out and only the line on the page is left.
- The two deadlocks behind the rule in "Lock order" were found by the reviewer; I did not repeat them.
- The story of the potency medicine and the nitrate is general medical knowledge; the medical lead puts the pair on the list.
- The FDA's warning about sudden stopping was read by the reviewer, not by me.
- That GENUINE is understood better than VALID; the check with ten to fifteen people asks it too.
- The BMDC paper itself: today only through our research R5. A newer version was looked for and not found.
- The gazettes that changed the narcotics schedule after 2018.
- Printing on a cheap printer and scanning the QR with real phones (step 0). Its size is a calculation: about 60 letters, 30 mm.
- The Chromium-only image of Gotenberg; measured was the full one.
- A paper with 12 medicines, and one of 5 years ago, because there is none.
- How people who cannot read understand our pictures.
- The races R1 to R3, R5, R7 to R10 and R13; only R4, R6, R11, R12 and the double tap were tried, on bare tables with made-up parents, without real Actions.
- The Bangla words of the notices were written by me and made short for one SMS; somebody who speaks it as mother tongue reads them.
- The numbers of prescriptions a day in "Growth" are an assumption.
- The sequence, the form of the number and the reader by `format` came after the trial of the database and were not tried.

## Told to you (no answer needed)

1. **The app is no safety net for doses.** It never checks whether 500 mg is right. We have no source for that, and a wrong check is worse than none. The page says so every time.
2. **Without a real medicine list there is no real prescription.** The list must come from somewhere: a pharmacist types the 300 to 500 most used medicines from the boxes and the DGDA register and signs for them, or a licence is bought. The first is what I would do. It can start now, beside the build.
3. **Penicillin allergy:** the app does not know by itself that amoxicillin is a penicillin. Somebody qualified has to write that down first.
4. **The whole paper shows the illness,** because BMDC wants the diagnosis on it. The pharmacy reads it too.
5. **A changed prescription costs one SMS** to each person who may read it at that moment, and sometimes a phone call by the office. The SMS does not say for whom; the app does. The same for a note before the first dose, and when we close for a doctor who does not sign.
6. **We cannot see whether a paper was already used in another pharmacy.** No page will pretend it.
7. **Medicines from outside Dorodi are never checked.** The doctor sees them as the patient typed them.
8. **A medicine the patient hides is not shown to the doctor.** You said on 6 December, with the spec: hidden means hidden. When the new medicine may not go together with it, the patient is told, not the doctor: in the app and, when it is dangerous, by SMS. Has the patient not read it after two hours, our office calls and asks to open the app. The office does not learn why.
9. **You said on 5 December: only diagnosis and medicines are needed.** The page also asks about pregnancy and the weight of a child, but "not known" is always allowed; the app then warns as if the answer to pregnancy were yes. It asks the age only when the profile has none, because BMDC wants it. The allergy answer is Question 4.
10. **You said on 6 December: pictures of medicine, clock and meal.** They are all there, the clock with the minutes too. New beside them: sun and moon, words, and "1+0+1", because every pharmacy reads that.
11. **You said on 5 December: the doctor's contact stands on the paper.** There stands Dorodi's address and number, because the doctor's own number is private.
12. **You said on 6 December, with the flows: the reminder says "take MEDICINE", with taken, later, skip.** It says "Time for your medicine", without a name, because others see the phone. The three buttons need a phone that rings; they come with the phone app (WP-30).
13. **You said on 6 December, with the flows: the patient sends the report and the doctor answers.** So it is built. One plan had made a booking of it; that is taken back.
14. **You said on 5 December: no medical lead is needed now.** For building that is still true. **Before real patients two qualified people are needed:** one enters the contents, the groups of allergies and the dangerous pairs, the other confirms them. One alone cannot do it, the database refuses.

## Questions for Joy

**Question 1. Sleeping pills, calming medicines, strong pain killers and some medicines against fits. BMDC says: never by telemedicine. But its own lists name six of them: tramadol, zolpidem, methylphenidate and phenobarbitone for a video call, clonazepam and diazepam for follow-ups. What do we do?**
- a) **Never, for nobody.** A patient who already takes one must see a doctor in person. People with epilepsy are among them, and stopping suddenly can bring on fits. So the doctor gets a ready sentence: "Do not stop suddenly. See a doctor in person in the next days." (my advice, and what we build if you say "default")
  - Until the medical lead decides, this "never" also holds for ordinary cough medicines with noscapine or pholcodine.
  - It also holds for cold medicines with pseudoephedrine.
  - It also holds for ergotamine against migraine.
- b) Only as a continuation, when the doctor has seen the old prescription. For that the medical lead AND the lawyer must sign first.

**Question 2. Somebody can copy a true QR code onto a false paper. Should the pharmacy be able to compare the medicines?**
- a) **Yes, with a number of six digits that is printed on the paper.** Who scans only the code sees no medicine. Who types the number sees the medicines, the initials and the age group, no illness and no name. A photo of the paper shows the number too. (my advice; it changes the accepted rule "never the medicines")
- b) No. The page shows only valid or not, and how many medicines there are. A changed dose is then not found.

If you say "default": a.

**Question 3. The doctor wants a medicine that is not on our list. What then?**
- a) **The doctor may type the brand, but must choose what is in it** from our list of contents. Then all checks work. (my advice and the default)
- b) Only medicines from the list. Safest, but the doctor is stuck when one is missing.
- c) Type anything. Fast, but then nothing is checked, and forbidden medicines slip through. I advise against it.

**Question 4. Must the doctor answer the allergy question before signing? You said on 5 December: only diagnosis and medicines are needed.**
- a) **Yes, one tap:** "asked: none", "asked: these" or "could not ask". (my advice and the default)
- b) No. Then the app can miss an allergy that nobody asked about, and the page only reminds.

## Gate

- [x] Plan review R1 in a fresh context (25 Dec 2026), folded in
- [x] Plan review R2, the same reviewer on the changed places (25 Dec 2026), folded in
- [x] (read 26 Dec 2026) The lead reads the changed places
- [x] The line for plan-WP-12 (5a788cd0) and the three rows for plan-WP-15 are carried over (26 Dec 2026)
- [ ] The lead: CR-17-01 to CR-17-09; the word of the owners of Vault and Accounts on `CreateSystemVaultItem`, `VaultAccess`, `HideItem`, `UnhideItem` and `PrivacyFilter`
- [x] Joy: questions 1 to 4 as the default: all a (26 Dec 2026); "Told to you" stands
- [x] Joy: "accept plan" (Joy, 26 Dec 2026, on "default, accept plan 13, 14, 15, 16 and 17": "default, make sure in future scaleable and changeable")
- [x] Joy's condition: it must scale and stay changeable. A fresh reader checked the plan on 26 Dec 2026, every finding is folded in or stands in "When we grow", the lead has read the changed lines. No answer of Joy changed
- [ ] WP-16a on `main`
- [ ] Step 0: printer and two phones, answers in `verify-WP-17.md`

Before real patients (not before the build):

- [ ] The medical lead and a second qualified person: the points of "For the medical lead"; rules published by two people
- [ ] The lawyer: the six points
- [ ] A medicine list that a pharmacist answers for
- [ ] The pictures shown to ten to fifteen people who cannot read
- [ ] SMS is live; somebody in the office answers for the list of unread changes
- [ ] `RX_SEAL_LIST_DISK` is a bucket of its own with object lock and a key that cannot delete, not `local` (23); the first night's list has been read back

## Review R1 (25 Dec 2026): what became of each finding

All 40 were accepted. "Lead" means that the lead decided something else, or more narrowly, than the reviewer proposed.

| Finding | Where it is now |
|---|---|
| H1 allergy told in the call | 7, 16; `AllergyCheckTest` |
| H2 salts, spelling, unknown contents, mixtures as one text | "Database first", 10; second list for `NeverRemoteTest`; tried |
| H3 one person shortens the list | "Database first", 10; the trigger compares line and medicine both ways; tried |
| H4 medicines not taken daily | table in 5, 37; one function `DosePlan`; `DosePlanTest`; the database part tried |
| H5 pregnancy in the signed words | 20: two parts, two hashes, one seal; 27, 36, Interfaces; `RecordPartTest` |
| M1 free text | 4 (lead: advice and own words do not stop, they need a tick); typed brand tried |
| M2 new one after a cancel | 1, PUT route |
| M3 a doctor who cannot sign | 24, route `close-for-doctor`; 21: closing and cancelling do not ask `mayPractise` (lead) |
| M4 closing table | 24, `consults` in "Database first"; tried |
| M5 free report | 39 (lead: FL-17, no booking); line for plan-WP-12 |
| M6 message about a change | 22, 26, row for `NoticeRules` in "Interfaces", told 5 |
| M7 hidden through the other door | 36 |
| M8 what another doctor wrote | 17 (lead: the doctor sees nothing of a hidden one, the patient is told), told 8 |
| M9 box "Not checked" | 7, 17, "What you get" |
| M10 everyday directions | table in 5 (lead: "1+0+1" stays, for the pharmacies); tried |
| M11 import and way back | `medicine_batch_members`, 15, Rollback |
| M12 six digits, shared address | 33, 35, routes |
| M13 false code | 31, 33, threats |
| M14 the law | law table, 10, first filling |
| M15 Question 1 | Question 1, 10 |
| M16 changed answers | told 9 to 13, Question 4 (lead) |
| M17 two living prescriptions | check at the end of the transaction; tried |
| M18 the same second | 21, 22, trigger, R11, R12; tried at both levels |
| M19 the way back | "Database first", Rollback; tried |
| M20 "until the next visit" | 37 |
| L1 `content_hash` | used for the patient's part |
| L2 wishes, pairs | wishes left out (lead), pairs by the second file with two people (15) |
| L3 rules for contents | 13 |
| L4 indexes, whose look counts | Q8, Q9, 26 |
| L5 lost PDF file | 30 |
| L6 state not sealed, key lost or stolen | 23, threats |
| L7 words for an old paper | 33 |
| L8 initials | 33, 35, D4 (lead) |
| L9 "Stop it now" | 26 |
| L10 cancel after 14 days | 26 |
| L11 no-op UPDATE | "Lock order" |
| L12 wrong line, check number | promises table, "Database first" |
| L13 B-2 sample | 12 |
| L14 practice rows of 17a | 30 |
| L15 SMS not live | 26 |

## Review R2 (25 Dec 2026): what became of each finding

All 21 were accepted. "Lead" means that the lead chose or added something.

| Finding | Where it is now |
|---|---|
| H1 the steps of a course begin together | 5, 37; the database holds reminder and line together; `DosePlanTest`; tried |
| H2 the note about a hidden medicine waits where nobody looks | 17: SMS, the reminder waits, the office's list (lead: the same words as for a change; the line for every reader, 36); rows in "Interfaces"; `HiddenConflictTest` |
| M1 an old yes used again | `used_at`, 10; tried |
| M2 forbidden later, salts stay free | 10, `ingredients`; tried |
| M3 typed brand | 4, trigger; tried |
| M4 pairs changed by one person | `medicine_interactions`; tried |
| M5 closing and money | table in 24 (lead: one rule), 1, routes; the database part tried |
| M6 "3 times" and 4 rings | `times_total`, 5, 37; tried from every first day of a year |
| M7 a changed one comes out of hiding | 36 (lead: the vault asks the rule of the prescription), files |
| L1 cancelled comes back | 26, trigger, R6; tried |
| L2 honest typed line | 4; tried |
| L3 locks | 24, "Lock order" |
| L4 200 ml | `prescription_items`; tried |
| L5 dated back, closed without a name | trigger, `consults`; tried |
| L6 one SMS or two | shortened to one part each; counted, told 5 |
| L7 "not known" | told 9 |
| L8 Question 1, two people | Question 1, told 14, "For the medical lead" (lead) |
| L9 after "Show it to this doctor" | 17 |
| L10 old text | promises table, "Not checked", gate, CR-17-04 |
| L11 warnings in the open | `prescription_warnings`, files |
| L12 the patient of a doctor who never signed | 24, row 3 in "Interfaces" (lead: by SMS) |

**Left out by the lead's word, so that it stays buildable:** the page for importing, the monthly list of overridden warnings, "Ask for this medicine", two texts side by side.

**Also folded in, 26 Dec 2026, from the reading for "scaleable and changeable":** the number from a sequence with its letters in the setting (1, 017010), `"format": 1` in both signed parts (20), the address for checking as a setting with the rule for old ones (31, 33, 41), `{brand}` in the SMS (Interfaces). No answer of Joy changed.

## When we grow

The numbers are estimates (see "Growth"). "A day" means prescriptions a day; we start at about 100.

| What | Sign that it is time | About when | What to do |
|---|---|---|---|
| **The office's list** of unsigned and unread changes | something stands on it longer than an hour | 1,000 a day | more people, not machines; look at which reason comes most |
| **The medical lead:** questions about contents and pairs | questions wait longer than a week, medicines are missing on the list | 1,000 a day, or a large new list | a second and a third qualified person; the rule of two stays |
| The paper | a PDF is ready later than 5 minutes after the signature | 5,000 to 10,000 a day (one second each, most of them in the evening) | two or three workers and a second container |
| The nightly check of all seals | the run takes longer than an hour | 10,000 a day, after a year | new ones and all cancels every night, everything once a month |
| The lines of the prescriptions | more than 50 million rows | 10,000 a day, after some years | split by year; not before |
| The QR page | more than 120 pages a minute from one shared address (the counter of refused calls) | when large pharmacies scan everything | raise `rate_limits.qr_verify`; WP-22 gives pharmacies a login of their own |
