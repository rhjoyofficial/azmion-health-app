# Plan: WP-12 Find and book, instant queue, pre-visit form, danger check, referrals, no-show

- Change id: 0001-health-app-build, WP-12 (reads build-readiness.md sections 3 to 9; requirements.md M04 and CR-01 to CR-35; spec/01 to spec/08; plan-WP-03, 04, 07, 08, 09, 10, 11, 18; the repo CLAUDE.md; the built code at `wp/11-r4-join` 5c0dea68)
- Status: ACCEPTED 24 Dec 2026 (Joy, 24 Dec 2026: "all default, accept plan 12 and 23"). Reviews R1 and R2 are folded in. The answers stand as CR-36 and CR-37, the changes to the spec as CR-42 in requirements.md. The build starts when WP-11 is on `main`
- Branches: `wp/12a-booking` and `wp/12b-queue`, cut from `main` after WP-11 is merged. The names `wp/12-r3-*` and `wp/12-r4-*` on origin are repairs of the website work (WP-10) and have nothing to do with this package
- Size: L (build-readiness.md l.102). Too big for one review, so **two pull requests, and a small third one later**:
  - **12a, a booked time:** danger check, find a doctor, book a free time, pre-visit form, voice note, consent, a practice payment, my consults, move, cancel, "your doctor cannot come", the office list, the doctor's own list, data rights
  - **12b, a doctor now:** the instant queue with live waiting, the doctor's yes or no, the supervisor's list, no-show rules. 12b stands on 12a
  - **12c, referrals:** small, built when a doctor can propose one (after the call of WP-16, together with the doctor's form of WP-19). It stays a part of WP-12, so FR-BKG-09 keeps its owner
- Code paths below are under `apps/server` unless they say otherwise. "l." is a line number in the file at 5c0dea68

## What you get at the end (plain words)

Your two answers stand near the end under "Questions for Joy". Under them stands what we settled without asking. Say no where you disagree.

**Danger first.** A patient who wants a doctor first sees a short list of danger signs, in Bangla. If one is ticked, booking stops. The screen shows 999, the helplines and the hospitals of the patient's own upazila. It also works in areas we do not cover yet. 999 and the helplines are always shown, also when somebody tapped too often. The same page for people without an account comes with WP-15.

**Book a time.** If we do not cover the patient's area yet, the first page says so, before anything is picked. With no danger sign, the patient picks a doctor. The list shows who is free soonest. They pick a day, a time, and video or audio. That time is now kept for them for 10 minutes. Nobody else can take it. A clock on the page shows how long is left.

**Tell the doctor why.** They write what is wrong, since when, and which medicines they take. They can also speak it in Bangla, up to two minutes, listen to it and record it again. If the browser has no microphone, typing is enough.

**See the rules before paying.** The page shows the price, what happens on a late cancel, and the consent for the call. The rules shown are the rules that count for this booking, even if you change the settings later.

**Pay.** Real payment comes with the next package (WP-13). Until then, on our test machines only, two buttons say "practice: paid" and "practice: failed". On a real website booking stays shut and says "booking opens soon". No real money can move in this package.

**My consults.** The patient sees coming and past consults for each person they care for. They can move a booking to another free time of the same doctor, or cancel it. Before they press the button, the page says how much comes back.

**When the doctor cannot come.** If a doctor goes on leave, is suspended, or loses a registration, every patient with a booking in that time is told inside the app, and the office calls them. SMS and push come only with WP-15, so the office has a call list with a "called" mark. The patient chooses: another time, or cancel with all the money back. If nobody decides, the booking is cancelled at its start and all the money is owed back. A changed plan, a new price or a doctor who is hidden from the list cancels nothing: that doctor still comes.

**A doctor now (12b).** The patient sees if a doctor is on duty and how long the wait is. If the wait is longer than we allow, we do not sell it. After paying they stand in line and see their place. The computer offers the patient to one free doctor at a time. The doctor has 30 seconds to say yes, then the next doctor is asked. The patient sees the doctor's name and BMDC number before the call. If nobody takes them in 20 minutes, all the money is owed back. If a doctor said yes and then nothing happens, the supervisor is told and decides; a doctor who does not come costs the patient nothing.

**For the doctor.** A list of own bookings, with the form and the voice note. For a duty doctor: one page with the patient who is offered now, and yes or no.

**For the office.** A list of all bookings with their state, who booked, and the ones whose doctor cannot come. The office never sees the form or the voice note.

**A doctor sends the patient on (12c, later).** The patient sees which doctor asks for which other doctor or field, and says yes or no. Only after a yes can the second doctor read the reason, and the patient picks a time.

**Said plainly, what still waits after this package.** There is no call yet (WP-16), so a booking ends at "your doctor is ready". There is no real money yet (WP-13): we write down what is owed back, WP-13 sends it. Reminders before the consult come with WP-15.

## Requirements and layers

- **12a builds:** FR-BKG-01 (in the patient's own pages; the website list is WP-10), 02, 04 (free times), 05, 07, 08, 11, 13; the booking half of FR-ACC-04, 05, 07, 18; FR-ADM-04 at booking; BR-02, 03, 06, 08, 10, 12, 14; the patient half of CR-24
- **12b builds:** FR-BKG-03, 04 (live waiting), 12; the queue half of FR-DOC-05
- **12c builds:** FR-BKG-09 (FL-42, patient's side PA-38 on the web; the doctor's form DC-28 is WP-19's)
- **Screens:** WB-18, 19, 21, 22 (spec/06 l.290 to 294, without join and replay), the practice form of WB-20, AD-15 and the booking half of AD-16 (l.374, 375); two plain console pages that WP-19 grows into DC-04, 05 and 19
- **Flows:** FL-05 (steps 1 to 7, 9b as a rule, 10), FL-06 (steps 1 to 7, 9), FL-07, FL-08 (steps 1 to 4, 6), FL-25 steps 4 and 7 from the patient's side
- **Layers:** 5 migrations (a sixth with 12c), module `Booking` (first Actions, policies, routes, jobs), small doors in Doctors, Accounts, Calls, Support and Payments, web and API controllers, patient, console and admin pages, sample data, tests

### Not in WP-12, and who builds it

| What | Owner |
|---|---|
| Real checkout, the bank page, sending money back, wallet, dues, receipt (FR-PAY-*) | WP-13 |
| Coupons, tokens, tier discount on the price step | WP-14 |
| Reminders before the consult (FR-BKG-06), push and SMS texts, care calls (AD-18), the public emergency page WB-11 for people without an account | WP-15. WP-12 gives it `UpcomingBookings` and the two readers of decision 9 |
| The call, "join", who was in the call, recording, spoken consent (FL-09, FL-10) | WP-16. WP-12 opens the consult row and asks `CallPresence` |
| Follow-up and free report follow-up (FR-RX-11, 12) | WP-17 calls `BookConsult` with its kind; the price rule is ready (decision 19) |
| Doctor emergency: cancel, pass to another doctor, new time (FL-25 steps 1 to 3, FL-57, 58), the call from a danger value | WP-19 with WP-13 |
| AI summary of the form and the voice note | WP-20 |
| In-person visit at a partner clinic (FR-BKG-10) | WP-22 |
| Health worker who books for a patient (FR-BKG-14): look-up, code, `/hw` pages, AD-64 to 66 | WP-24 (build-readiness.md l.114 "health worker lite"; `database/data/person-data-map.php` l.148 names it too). WP-12 leaves one closed door for it (decision 4). plan-WP-07 l.239 gave the codes to WP-12: see "Where the documents disagree" |
| Patient app and doctor app screens | WP-29, WP-33. The API of this package is theirs |

## What stands today (read in the code)

| Piece | State | What WP-12 does with it |
|---|---|---|
| Module `Booking` | only `Models/` (10 plain models). No provider, Action, route or policy | first code of the module |
| `bookings` | `database/migrations/2026_12_12_000400_create_booking_tables.php` l.37 to 71. No time to pay by, no fee row, no place for the rules or for what is owed back | migration 012000 |
| One live booking per time | partial UNIQUE `bookings_one_live_per_slot_unique`, same file l.130 to 131 | the last wall against double booking; kept as it is |
| `bookings_slot_guard` | l.151 to 190: writes the slot row, checks doctor and start, refuses a live booking on a `void` slot. It accepts one on an `open` slot (plan-WP-03 l.161, carried here) | closed in 012000 (decision 15) |
| `slots_booking_guard` | l.192 to 224: a slot with a live booking cannot be opened, voided or moved | gives the order "booking first out of the live states, then the slot" |
| `slots_release_guard` | `2026_12_22_011030_extend_schedule_tables.php` l.145 to 169: "open" on a held or booked slot becomes what `release_to` says; the booking id and the hold end are cleared | WP-12 always says "open" and never assumes the slot is open afterwards |
| Slot indexes | `slots_open_index` and `slots_hold_expiry_index` (`2026_12_12_000320` l.93, 95), `slots_taken_index` (011030 l.141) | used; one more index (012020) |
| `SlotRule`, `ReconcileSlots` | a hold does not take the calendar lock; the two meet on the slot row (`ReconcileSlots.php` l.24 to 41) | the hold is one UPDATE on the slot row |
| `SlotOffer` | `Doctors/Contracts/SlotOffer.php`: a value with no reader behind it | `Doctors\Support\FreeSlots` (new) returns it |
| `ListedDoctors::rule()` | `Doctors/Support/ListedDoctors.php` l.20 to 23: bookable and registration in date. **It does not ask for a locked login at 5c0dea68.** That repair is commit 81cdb07e on the local branch `wp/11-r3-proof`: same method, one more condition (`users.status = 'active'`) | the hold asks this one method inside its UPDATE, so the write follows the list, today and after every later change (decision 14) |
| `DoctorsOnDuty` | `now()` l.38, `query()` l.48 for a caller that locks. It asks the live shift by the clock, `available`, approved, in date, role, `users.status` (l.72); longest without an offer first (l.75) | the only source of "who can be offered a patient" |
| `DutyAvailabilityPort` | `markBusy` from available only, `markFree` from busy only, `markAway` | the only writer of a seat from WP-12 |
| `FeeLookup::for()` | needs a doctor id (`Payments/Support/DatabaseFeeLookup.php` l.23) | an instant patient has no doctor yet: one more method (decision 37) |
| Fee kinds | `Payments/Support/FeeKey.php` l.15, 16: scheduled, instant, follow_up, report_followup; "a referral or an alert follow-up has no price of its own" | mapping of Joy's D14 in `BookingKindRule` (decision 19) |
| `consults` | `2026_12_13_000600` l.40 to 100: `booking_id` UNIQUE; `consults_guard` l.113 to 146: `cancelled` is final; doctor may change only while `pending_payment` or `waiting`; recording mode and AI listening NOT NULL | WP-12 opens the row through a door of Calls. **An unpaid booking that runs out leaves its consult at `pending_payment`**, or a late payment could never bring it back (decision 21) |
| `PersonAccess`, `PersonGuard` | `Accounts/Support/PersonAccess.php` l.79 to 154; `PersonGuard::lock` l.71 locks the family rows, then the person | who may act for whom (decision 2) |
| `RecordConsent` | the one writer; the caller hands over the `ConsentDocument` (`Actions/Consent/RecordConsent.php` l.61 to 81), but only Accounts may use its models (`tests/Architecture/RulesTest.php` l.162) | a small door in Accounts (decision 25) |
| Consent texts | `database/seeders/Accounts/ConsentDocumentSeeder.php` l.28 to 48: six keys, none for one consult and none for a referral. `RecordConsent.php` l.131 refuses a text that is not `published` | one new text in 12a, one in 12c, both seeded `published` with "draft, not read by a lawyer" in the text itself, as the six are (decision 25) |
| `ConsentStatus::isCurrentFor`, `AiListeningStatus::allowed`, `SwitchedOffPeople::isOff`, `StillSignedIn::assert`, `CheckCoverage::covers` | built | asked at every booking (decision 13) |
| Danger signs, helplines, hospitals | rule data with an editor in the admin; the models belong to the module Support; no reader for a patient exists | two readers in Support (decision 9) |
| `danger_sign_checks` | `2026_12_12_000410` l.70 to 84: `person_id` and `checked_by_user_id` NOT NULL | a guest's answer is judged and not stored (decision 7) |
| `intake_form_templates`, `intake_forms`, `voice_notes`, `no_show_records` (`referrals`: 12c) | same file l.38 to 118; plain | first use |
| Settings | the hold, move, refund, no-show, queue, voice note and upload values are all in `database/data/settings-catalogue.php` (l.269 to 430, 561 to 593, 947) | read for the first time; 8 new keys (decision 47) |
| Permission keys | `booking.*` (10 keys used here), `doctor_portal.offers.respond`, `doctor_portal.queue.assign`, `doctor_portal.queue.read_own`, `calls.consult_consent.give` in `database/data/permission-matrix.php` | used; ONE new key for the office list (decision 46) |
| `FileStore`, `ContentType` | sound is known as OGG, AAC and MP4 (M4A). WebM is not known | decision 24, first check of step 0 |
| Queues | `Core/Queues/QueueName.php`: default, maintenance, reports; the comment says `critical` comes next | added by WP-18b or by 12b, whoever is first (decision 45) |
| Live channels | `routes/channels.php`: none. `laravel-echo`, `@laravel/echo-react` and `pusher-js` are in `package.json` | the first two channels (decision 44) |
| Website | on `origin/wp/12-r4-join`: `Web/Support/SiteLinks.php` waits for `app.book.doctor` and `app.instant.start`; `tests/Feature/Web/SiteLinksTest.php` lists both as pending | 12a and 12b register one each and take their line off the list |
| Data rights | `person-data-map.php` l.98 to 101: four rows with owner WP-12, `implemented => false`; the Core default `NothingLive` | decision 48 |
| Tests that stand in for WP-12 | `tests/Support/CalendarFixtures.php` l.139 to 163 (`hold`, `release`, `book`, `cancel`) | the same statements move into `SlotDesk`; the stand-ins then call it |

## Database first

### What is added (5 migrations and one with 12c, all sorted after WP-11 and WP-18; every `down()` complete; every time is `timestampTz(..., 6)`; every function `CREATE OR REPLACE`)

**`2026_12_24_012000_extend_bookings.php` (12a)**

- Sequence `booking_number_seq`. A number is `BK-<Dhaka year>-<at least 6 digits>`. The count never starts again in a new year; gaps are allowed (plan-WP-03 l.42).
- `bookings`, new columns:

| Column | Type and rule | Why |
|---|---|---|
| `pay_by` | `timestamptz(6) NULL`; CHECK `status <> 'pending_payment' OR pay_by IS NOT NULL` | the end of the hold, also for an instant booking that has no slot |
| `fee_schedule_id` | `uuid NULL`, FK `fee_schedules` RESTRICT, indexed | which price row this price came from. plan-WP-11 l.644 leaves this choice to us |
| `platform_fee_bp` | `integer NULL`, CHECK 0 to 10000 | our share as it was on the day of the booking (`FeeQuote` gives it). WP-13 must not work it out later from a setting that has moved |
| `rules` | `jsonb NOT NULL DEFAULT '{}'`, CHECK it is an object | the cancel, move and no-show rules that were shown to the patient. The settings say "effect: new records" (catalogue l.262 to 372), so an old booking keeps its old rules |
| `doctor_out_since` | `timestamptz(6) NULL` | the doctor cannot come and the patient was told (decision 31) |
| `doctor_out_called_at`, `doctor_out_called_by` | `timestamptz(6) NULL`, FK users; set together or not at all | the office has called this patient (decision 31), until WP-15 brings SMS and push. Emptied when `doctor_out_since` is set anew |
| `refund_bp`, `refund_reason`, `refund_decided_at`, `refund_settled_at` | `integer NULL` 0 to 10000; `text NULL` from the 8 words of decision 29; two times. CHECK: the first three are set together or not at all (written with `IS NOT NULL` on both sides, a NULL does not slip through). CHECK: settled needs decided | what is owed back, written in the same transaction as the cancel. WP-13 reads the open rows and settles them. Nothing is lost if a worker dies (decision 29) |
| `refund_to` | `text NULL`: `original_method`, `wallet`. CHECK: only on a row with `refund_decided_at` | where the patient wants the money: back to the card or bKash they paid with, or into the wallet. Empty = the way it was paid. Written by `CancelBooking`, read by WP-13 |

- `bookings_kind_slot_check`: `kind IN ('instant','alert_followup') OR slot_id IS NOT NULL`. It closes "one doctor, two bookings without a slot" (plan-WP-03 l.165). `BookingSchemaTest` l.62 accepts a `follow_up` without a slot today: the lead changes that line and says why.
- `bookings_slot_guard` gets one more rule: a live booking needs a slot that is `held` or `booked`. It closes plan-WP-03 l.161. `BookingFactory` then holds an open slot before it writes a live booking.
- NEW table `booking_moves` (append-only through `core_refuse_change()`): `id`, `booking_id` FK CASCADE, `from_start`, `to_start`, `moved_by` FK users, `cause` CHECK IN (`patient`, `doctor_out`), `moved_at`. Index (`booking_id`, `moved_at`).
- Indexes: `bookings_pay_by_index (pay_by) WHERE status = 'pending_payment'` (it takes the place of `bookings_pending_payment_index`, `2026_12_12_000400` l.137 to 138, which is dropped; no test names it); `bookings_newest_index (person_id, created_at DESC, id DESC)`; `bookings_office_index (scheduled_start DESC, id DESC) WHERE scheduled_start IS NOT NULL`; `bookings_refund_due_index (refund_decided_at) WHERE refund_decided_at IS NOT NULL AND refund_settled_at IS NULL`; `bookings_noshow_index (scheduled_start) WHERE status = 'confirmed'`.

**`012010_extend_intake.php` (12a)**

- `intake_form_templates`: at most one published template per speciality (partial UNIQUE on `speciality_id` `NULLS NOT DISTINCT WHERE status = 'published'`) and a guard that freezes a published one, as for consent texts.
- `intake_forms`: row version for "somebody saved in between" (`RowVersion::guard`).
- `voice_notes`: UNIQUE (`booking_id`): one note per booking, a new recording takes its place.

**`012020_add_slots_unkept_index.php` (12a, table of the Doctors module, written by the lead):** `slots_unkept_index (starts_at) WHERE status IN ('held','booked') AND release_to <> 'open'`.

**`012030_extend_queue_entries.php` (12b)**

- Status list plus `done` (the consult ended), column `ended_at`, CHECK `status <> 'done' OR ended_at IS NOT NULL`. Without `done` an old patient would stay "assigned" for ever.
- `queue_entries_one_offer_unique (offered_doctor_id) WHERE status = 'offered'` and `queue_entries_one_patient_unique (assigned_doctor_id) WHERE status = 'assigned'`: the database itself refuses a second offer or a second patient for one doctor.
- CHECKs: `offered` needs `offered_doctor_id`; `assigned` needs `assigned_doctor_id`, `assigned_at` and `assigned_how`. Today only the offer end is asked (`2026_12_12_000400` l.233).
- NEW columns `offered_by uuid NULL` FK users (the supervisor who sent this offer; empty = the runner) and `attention_at timestamptz(6) NULL` (the supervisor was told about this patient; emptied when the state changes).
- `queue_entries_assigned_index (assigned_at) WHERE status = 'assigned'`: an assigned patient has a clock too (decision 41).
- On `bookings`: `bookings_one_instant_unique (person_id) WHERE kind = 'instant' AND status IN ('pending_payment','in_queue','assigned','in_call')`. One patient stands in the line once (decision 34).

**`012040_extend_no_show_records.php` (12b):** `overridden_at`, `overridden_by` FK users, `override_reason` (10 to 500 characters), set together or not at all. Index (`party`, `detected_at`).

**With 12c, dated when it is built:** `extend_referrals`: `expires_at NOT NULL`, `decided_at NULL`; index (`expires_at`) `WHERE status IN ('proposed','patient_consented')`; partial UNIQUE (`from_consult_id`, `kind`) `WHERE status IN ('proposed','patient_consented')`, so a double click makes one referral. Built as `2026_12_30_012050`, with a CHECK that no agreed or booked referral stands without its consent, and with a small partial index on `users` for the daily look at staff logins without a phone number (main, 30 Dec).

**Rows that exist already.** No code writes these tables today, and no file of `database/sample` or `database/seeders` names `bookings`, `queue_entries` or `referrals`. A developer's own database may still hold rows.

| Migration | Up | Down |
|---|---|---|
| 012000 | `pay_by` of unpaid rows = `created_at` plus the hold minutes. A live booking on an `open` slot, or a booking without a slot whose kind is neither `instant` nor `alert_followup`, stops the migration with the ids | puts the old guard and the old index back, drops the columns. It stops when a debt is open (`refund_decided_at` set, not settled) |
| 012010 | two published templates of one speciality, or two notes of one booking: stops with the ids | drops the rules |
| 012020 | nothing to fill | drops the index |
| 012030 | an `offered` entry without its doctor, an `assigned` one without doctor, `assigned_at` or `assigned_how`, or two live instant bookings of one person: stops with the ids | drops the unique indexes, turns `done` into `assigned` (what the old list would have said), then puts the old list back |
| 012040 | nothing to fill | drops the columns |

Each one runs up, down, up on a database WITH rows of every state (`Wp12SchemaTest`).

### Every real query and its index

Measured with EXPLAIN (ANALYZE) on `dorodi_test_r4_money`, in one transaction that was rolled back. Fill: 1,000 doctors, 540,000 slots, 60,000 people, 362,846 bookings, 100,000 queue entries. Script `H:/WORK/AZMION/wp08-scratch/p12_explain.sql`, output `out/p12-explain.txt`. The builders repeat it in `IndexUseTest` style for their own SQL.

| # | Query | Index | Measured |
|---|---|---|---|
| Q1 | free times of one doctor, 7 days | `slots_open_index` | 31 rows, 0.7 ms |
| Q2 | my consults, newest first, 21 rows | `bookings_newest_index` | 9 rows, 5 pages of `bookings`, 5.7 ms * |
| Q3 | unpaid bookings whose time is over | `bookings_pay_by_index` | 177 rows, 0.2 ms |
| Q4 | unpaid and lapsed bookings of one login in 24 hours; since 26 Dec also what was given up, through `booking_status_history (booking_id, changed_at)` | `bookings_booked_by_index` | 2 rows, 5 pages, 4.2 ms * |
| Q5 | taken times that no longer fit the plan (candidates, decision 31) | `slots_unkept_index` | 200 rows, 0.2 ms |
| Q6 | next in line | `queue_entries_waiting_index` | under 0.1 ms |
| Q7 | my place in the line | `queue_entries_waiting_index` | 0.1 ms (it adds `queue_entries_max_wait_index`) |
| Q8 | offers that ran out; waits that are over | `queue_entries_offer_expiry_index`; `queue_entries_max_wait_index` | under 0.1 ms each |
| Q9 | the office list of one day, 51 rows | `bookings_office_index` | 51 rows, 0.6 ms |
| Q10 | bookings to look at for a no-show; assigned patients whose clock has run | `bookings_noshow_index`; `queue_entries_assigned_index` | 200 rows, 2.2 ms; the second not measured |
| Q11 | did this person see this doctor before (the label) | `bookings_newest_index` | 5 pages, 5.0 ms * |
| Q12 | another live booking of this person whose time overlaps | `bookings_person_index`, then the slot by its key for the end | measured for an equal start: 3 pages, 4.4 ms *. The overlap shape is not measured |
| Q13 | the doctor's own coming bookings | `bookings_doctor_queue_index` (exists) | not measured; same shape as Q1 |

\* These times include a walk through a 60,000-row helper table of the script (512 pages), which the app does not have. The pages named are the ones of `bookings`. Also not measured: the hold statement (it goes by the primary key) and `DoctorsOnDuty` (measured by WP-11). The builders measure both.

### What breaks as we grow

Assumption for the numbers: 200 bookings a day at the start.

- **10 times (2,000 a day, 730,000 a year).** Nothing in this package breaks. The doctor list is the first to get slow; plan-WP-11 decision 48 already names the step (a stored next free time).
- **100 times (20,000 a day, 7 million a year).**
  - The live pages. If 2,000 patients wait at once and each page asks every 10 seconds, that is 200 questions a second. Then the live channel carries the news and the page asks once a minute.
  - One runner that makes all offers one after the other. Then it is split by speciality. The unique rules above keep two runners safe already.
  - `bookings` itself stays fine: every list goes through one person, one doctor or one day. `booking_status_history` is the table to split by month.
- **What never scales away:** two patients who want the same time at the same second. One wins. The other sees "just taken" and the times again.

## Decisions

### The way the package is cut

1. **12a and 12b, and later 12c.** 12a is useful alone, holds the riskiest money-like piece (one time, one patient) and is reviewed alone. 12b needs live channels, a fast queue and the doctor's page. Referrals (12c) cannot be used before a doctor can propose one, so they are built then and not now. Reason: plan-WP-18 was cut the same way after its review.

### Who may do what, and for whom

2. **The person stands in the address, and one class decides.** Every patient route is `/app/people/{person}/...`. `Booking\Support\BookingAccess` asks `PersonAccess` with scope `bookings` and lets through: the person, a manager of the family for a dependant, a caregiver with the scope `bookings`. A person with whom the bookings were only shared may read and never write (`PersonAccess.php` l.166 to 175 leaves `Shared` out as well). Everybody else gets 404, never 403. **Corrected 25 Dec (privacy reading H1, L3):** a consult that the person hid from a viewer (plan-WP-08 decision 18) is not in the list, and its page, form, recording and every write are the 404 of an unknown id, also for the caregiver who booked it; a reader sees only what was confirmed at least once.
3. **A child books only through an adult** (BR-06, FR-ACC-05). A dependant has no login, so the booker is always the adult. A person of `accounts.own_account_age` or more with an own login books alone. The rule "no child in the call without an adult" is WP-16's.
4. **The health worker door is there and shut.** `bookings.assisted_by_user_id` exists. `BookConsult` takes an `Assist` value that only WP-24 can make. No route of WP-12 accepts an assist session.
5. **A booking is always read through its person.** `BookingAccess::find($user, $person, $bookingId)` loads by both ids. A booking id of somebody else is 404, with the same body as an id that does not exist.
6. **The doctor's side.** The doctor of a booking reads it, its form and its note in these states and in no other (RL-01, RL-07):

| State | The doctor reads |
|---|---|
| unpaid, expired | no |
| confirmed; assigned after the yes | yes, before the start and until `access.consult_window_days` after it. **Corrected 26 Dec (security review):** before WP-16 nothing closes a consult, and a plain yes here stayed open for ever |
| in the call | yes, as long as the call runs |
| completed | yes, until `access.consult_window_days` after the consult is CLOSED (RL-01 counts from there). A consult that nobody closed counts from its start |
| moved to another time, same doctor | yes, it is the same booking |
| cancelled, no-show, back in line, given to another doctor | no, from that moment |

So a patient who cancels because this doctor should not know is obeyed at once. The rule is asked at every read, also behind a signed link. **Corrected 26 Dec (security review):** the doctor must also be `approved` at that moment, the same rule as for shared papers (plan-WP-18 decision 42): suspended, left or erased reads nothing on the next request, and "My patients" opens with one sentence and no rows. A registration that has ended closes nothing here: that doctor sells no time any more, but reads what was theirs inside the days above. One place: `Doctors\Support\ApprovedDoctor`. Operations and finance never read form or note. The matrix lets a shift supervisor and the medical lead read a form with a written reason (`permission-matrix.php` l.357 to 360); this package builds no page for that, WP-19 does. `ConsultAccessResolver` stays unbound here: it answers for the whole record of a person and belongs to WP-16.

### Danger check

7. **The server judges, the page only shows.** `CheckDangerSigns` takes the ticked ids and the id of the list version the page showed. An unknown id, or a list that was replaced meanwhile, gives 409 and the new list. One tick or more = `emergency_shown`. For a signed-in person the row is stored. A guest is answered and nothing is stored, because the table needs a person (l.70 to 84), and a guest's health answer without a name is worth nothing and is still health data. **Corrected 25 Dec:** a known sign ticked on an OLDER list that was really published once is an emergency at once, stored with that older list, because a person with chest pain is never sent back to answer again. An older list never makes a clear check: with nothing ticked, or only unknown signs, it is the 409 with the new list. Every refusal shows 999 and the helplines too.
8. **A clear check counts for 30 minutes** (NEW setting `booking.danger_check_minutes`), for that person and that login. So a patient can look at three doctors without ticking again. After a ticked sign there is no way back into booking with that check: "I am safe" goes home (FL-07 step 6). **Corrected 25 Dec:** a clear check of this login counts only while no check of this PERSON, by any login, ended in an emergency after it; the answer is the ordinary `danger_check_due`.
9. **Two readers, built in the module Support, used by us, by WP-15 and by WP-21:** `Support\Actions\DangerSignsNow` (the active list for an age and sex) and `Support\Actions\EmergencyHelp` (999, helplines, hospitals of one upazila). The Support module owns the models (`tests/Architecture/RulesTest.php` l.162). **Corrected 25 Dec (M3):** a caregiver without the scope `act_for` gets no home area and no hospitals until a place is picked; 999 and the national helplines always come first and at once.
10. **If the list cannot be read, help still shows.** `RuleSetService::active()` throws when no version is active (`RuleSetService.php` l.85). Then the page shows 999 from a fixed text and a button "continue" (FL-07 step 1). The server writes "list not available" into the audit row of that booking; the browser cannot claim it. **Corrected 26 Dec (security review):** "no list" lets nobody through for whom a check of this PERSON, by any login, ended in an emergency in the last `booking.danger_check_minutes`: the answer is the ordinary `danger_check_due`, with 999 and the helplines, and the first page offers no way on and never says why. After those minutes it works as before.
11. **No tick is sent anywhere.** Not in a notice, not in an SMS, not in a log line. The duty doctor sees the ticked signs after the yes.
    - **The check has a limiter of its own** (NEW `danger_check`: 60 a minute for each login, or for each address of a guest; the web and the API route both use it, never `public`, whose count is used up by reading free times). `booking_write` allows 10 an hour, and a parent who booked for three children would have used it up when the fourth cannot breathe. Whatever goes wrong (429, 500, no connection), the page still shows 999 and the helplines, because they came with the page. The API puts them into the 429 answer as well.
    - **Without a published danger list no time is sold.** `PaymentDoor::isOpen()` also asks whether a list is published. Decision 10 is for a list that fails during the day, not for a website that never had one.

### Booking a time

12. **`FreeSlots::of(doctor, from, to, mode)` in the Doctors module** returns `SlotOffer` rows: status `open`, start later than now plus the hold time, inside `booking.max_days_ahead`, doctor listed now. A time that starts before the patient could finish paying is not offered. `GET /api/v1/doctors/{id}/slots` is the public read (spec/05).
13. **`BookConsult` is one transaction and asks everything again, under locks.** The locks come in the order of the section "Lock order": the person's rows, the login's row, the slot. Under them it asks: may this login still act for this person; is the login still signed in and active (`StillSignedIn::assert`, it writes the user row); may this person still be booked for (NEW small door `Accounts\Support\BookablePerson`, used by `BookConsult`, `ConfirmBooking` and `MoveBooking`: not removed from the family, which sets only `persons.deleted_at`; not erased, `SwitchedOff::presentSql`; not on the way to deletion, `SwitchedOffPeople`); the sign-up consent is current; the person's upazila is known and covered (the first page has said so already; here it is asked again); a clear danger check; not too many unpaid bookings (decision 17); no other live booking of this person whose time overlaps this one (10:00 to 10:30 and 10:15 to 10:45 clash); then the hold; then the price; then booking, consult, history, audit.
14. **The hold is one statement and carries the rule of the list.** `SlotDesk::hold()` runs `UPDATE slots s SET status = 'held', hold_expires_at = ? FROM doctors d WHERE s.id = ? AND s.status = 'open' AND s.starts_at BETWEEN ... AND d.id = s.doctor_id AND <ListedDoctors::rule()> RETURNING ...`. No row = 409 `slot_taken`, with the free times of today again. So a doctor who left the list a second ago (locked login, ended registration, hidden) cannot be booked from an old page. The rule is never copied.
    - What can still slip through: the doctor is suspended in the same moment. Then the reconcile marks the held slot (`release_to`), and decision 31 finds it within minutes.
15. **The database refuses a live booking on a slot nobody holds** (012000). The Actions never need it. It is there for the next developer.
16. **10 minutes from the pick, no extension.** `booking.hold_minutes`, one number for slot and booking. The page counts down with the server's time. Reason: an extension on every step would let one tab keep a time for an hour.
17. **One login cannot empty a doctor's day.** At most 2 unpaid bookings at once (NEW `booking.max_unpaid`), at most 5 that ran out in 24 hours (NEW `booking.max_lapsed_per_day`), and the limiter `booking_write` (10 an hour, catalogue l.947). The count is safe because `StillSignedIn` holds the login's row. **Corrected 26 Dec (security review):** an unpaid booking that was given up counts like one that ran out, against the same 5 in the same 24 hours, for the login that held it, whoever of the patient's side cancelled it; else hold, cancel after nine minutes and hold again keeps a time off sale for ever. What the office or the system ended does not count, and a booking that was confirmed once never does. It is read from the history (`pending_payment` to `cancelled`, reason `patient_cancel`). The refusal has its own words: from when it is possible again (`again_at`), and the phone of the office.
18. **The price is the one the patient saw.** The form sends the amount it showed. The server asks `FeeLookup` with the time of the booking, not of the slot. Another amount = 409 `price_changed` and nothing is held. No price = the time is not sold. `fee_taka`, `fee_schedule_id` and `platform_fee_bp` are stored; a later fee change never touches the booking (CR-26).
19. **Which price for which kind** (`BookingKindRule`, one table in code): `scheduled` and `referral` pay the scheduled fee, `alert_followup` pays the follow-up fee (Joy, D14 of 19 Dec), `follow_up` the follow-up fee, `report_followup` the report follow-up fee, `instant` the instant fee. **Changed by WP-17 (accepted 26 Dec 2026):** `report_followup` is no kind of booking any more: a report after a consult is sent free and answered in writing (WP-17 decision 39, FL-17); `BookConsult` refuses this kind, its fee key stays unused, and a visit the doctor offers is a `follow_up`.
    - **The browser never names a kind that sets a price.** The routes for a time sell `scheduled` and nothing else (12a); the route of the queue sells `instant` (12b). A field `kind` with another word is refused with 422, on the web and in the API.
    - The other kinds are made only by an Action that hands `BookConsult` a proof, and the package that creates the right to it owns the question "who may buy this, and at what price": `follow_up` and `report_followup` WP-17 (the parent consult), `alert_followup` WP-19 (the alert), `referral` 12c (the referral). Without a proof `BookConsult` throws.
20. **The label** (FR-BKG-13): `follow_up` when this person has a completed booking with this doctor, else `first`. `bmdc_follow_up` goes with a visit in person before (spec/02 l.504 has the word, l.747 a medicine rule that asks for such a visit); we cannot know that. It is not given until the medical lead says how to ask for it.

### Between booking and paying

21. **The states of a booking** (`HasStateMachine` on `Booking`, history in `booking_status_history`):

| From | To | Who moves it |
|---|---|---|
| `pending_payment` | `confirmed`, `in_queue` | `ConfirmBooking` only |
| `pending_payment` | `expired` | the clean-up job; the consult stays `pending_payment` |
| `pending_payment` | `cancelled` | the patient; the consult becomes `cancelled` |
| `expired` | `confirmed`, `in_queue` | `ConfirmBooking`, a payment that came late (RT-09) |
| `confirmed` | `rescheduled`, then `confirmed` again | `MoveBooking`, both in one transaction (decision 28) |
| `confirmed` | `cancelled`, `no_show_patient`, `no_show_doctor` | cancel; no-show job |
| `in_queue` | `assigned`, `cancelled` | the queue |
| `assigned` | `in_queue`, `cancelled`, `no_show_*` | the queue; no-show job |
| `confirmed`, `assigned` | `in_call`, then `completed` | WP-16 |

22. **`ConfirmBooking` is the only door to "confirmed".** It takes the booking id and what paid for it, locks the person, the slot, then the booking, and answers one of five words:
    - `confirmed`: the hold was still ours, also when the job was a few seconds late;
    - `already`: this booking has had its answer: it is paid, or what it owes is decided. Nothing changes. The same payment told twice is no news. **A different payment buys nothing and goes back alone** (WP-13);
    - `retaken`: the hold was gone, the time was still free, it is ours again;
    - `too_late`: the time is gone or has started; or the person may not be booked for any more (removed child, erased, on the way to deletion; decision 13, asked under the lock of the person); or, for a booked time, the person has meanwhile another live booking whose time overlaps; or, for an instant booking, another instant booking in one of the four states of `bookings_one_instant_unique`. Standing in the line today does not spoil a paid time tomorrow. All of it is owed back, reason `hold_expired_paid`, and the page offers the next free times;
    - `cancelled_before`: the patient had cancelled before anything was paid. All of it is owed back, with the same reason word. **This is the moment the debt is written.** The cancel of an unpaid booking writes none (decision 29), so no job can have closed it before the money came.
    A payment is never refused and never forgotten: every answer either gives the consult or writes what is owed.
    **`too_late` and `cancelled_before` send a notice** to the patient's side (decision 49): the payment came too late, there is no consult, all the money is owed back, with a link to the free times. The person whose phone lost the net is exactly the one who is not on our page (spec/01 l.295, spec/03 l.645). For a person who may not be booked for any more there is no notice; the office list shows the row.
23. **While WP-13 does not exist** (the contract `Booking\Contracts\PaymentDoor`: `isOpen()`, `next(bookingId)`):
    - The door is open only when a danger list is published AND `APP_ENV` is local or testing AND sample mode is on (the same two locks as the log-only SMS sender, `Core/Notify/Sms/SmsBinding.php`). There `PracticePayments` shows "practice: paid" and "practice: failed". No checkout, no ledger row. The history row says `practice`. A price of 0 has no payment step: `ConfirmBooking` runs at once.
    - Everywhere else `isOpen()` is no, for every price, 0 as well: without a call nobody should hold a booking on a real website. The page says "booking opens soon" BEFORE a time is held, and `BookConsult` answers 409 `payments_not_open`. So no held time can wait for a payment that cannot come.
    - A held time that is not paid is freed by `ReleaseUnpaidBookingsJob` every minute: slot row first, the booking read again under the lock, `expired`, slot "open". A second pass frees a held slot that no live booking names (a safety net; it should find nothing, and a find is logged).
    - WP-13 binds its own `PaymentDoor`. One test fails when `PracticePayments` answers yes under `APP_ENV=production`.

### The form, the voice, the consent

24. **Voice note.** Recorded in the browser, at most `intake.voice_note.max_seconds` (120), at most 3 MB (NEW `intake.voice_note.max_mb`), stored encrypted under `ObjectPath::vault($personId)`. **Corrected 25 Dec:** the app plays it at `GET /bookings/{booking}/voice-notes/{note}/sound` with its token, because the signed page address needs a web session; the access is asked again at every play.
    - Browsers differ in what they can record; the page must ask `MediaRecorder.isTypeSupported()` (MDN). It asks for MP4 first, then OGG. The server knows an MP4 sound today only when its first brand is one of `ContentType::M4A_BRANDS`; a browser may write another brand. **Step 0 tries this on the real Chrome, Firefox and Safari.** If a browser we support gives only WebM, or an MP4 the server does not know, the lead teaches `ContentType` that type, with its own hostile files as tests, and adds it to `uploads.allowed_types`. No converter program is added to the server.
    - The length is read by the server from the file (MP4 header, OGG page times, AAC frames). A file whose length cannot be read is refused.
    - Microphone refused = the typed form is enough; nothing asks again.
    - Played through a signed link of `files.url_minutes`, with the rule of decision 6 asked again at every play.
25. **Consent for the consult** (FR-ACC-07). NEW text `consult_consent` (Bangla and English, purpose `consult` only: AI listening is asked at sign-up and never per call, BR-01), seeded `published` with "draft" in the text until a lawyer has read it. NEW Accounts Action `GiveConsultConsent(user, personId, consultId, version)`: reads the text under a shared lock, picks the method from the basis (`in_app_tick` for the person and a manager; `caregiver_on_behalf` only with that scope), calls `RecordConsent`, gives back the row's id.
    - The person or a manager must tick before paying. **Corrected 26 Dec (security review):** the server asks it too, before a payment STARTS, of whoever may say yes, a caregiver with `consult_on_behalf` included: 409 `consult_consent_due`, and the page shows the tick (`YesBeforePaying`). Never at the confirm: once money has come in, no booking is refused for a missing yes. A price of 0 is confirmed at once, and WP-16 asks at the start of the call.
    - A caregiver without `consult_on_behalf` sees no tick. The page says "the patient says yes at the start of the call" (RL-16 d, WP-16).
26. **The consult row is opened by Calls, not by us.** NEW `Calls\Actions\OpenConsult`, `MoveConsult` (changes its state and its doctor, never the time) and `Calls\Support\RecordingModeFor` (rule for speciality and kind, then speciality, then kind, then the setting; an audio consult is always audio only: the CHECK `consults_audio_consult_check`). AI listening is copied from `AiListeningStatus`. WP-16 owns these files afterwards and asks both answers again when the call starts.
27. **The form.** Questions come from the published template; one general template is seeded as published, with "draft" in its title for the medical lead. What is wrong is required (3 to 2,000 characters). Answers are encrypted (`IntakeForm.php` l.34). It can be changed until the start of the consult; two tabs that save at once: the second gets 409 and sees the newer text. Every question id and answer type is checked against the template, so nothing else can be stored. There is no editor for templates in this package. **Corrected 25 Dec:** the second of two tabs goes back to its form with the reason, and the typed words stay in the boxes beside the saved version. A booking that ran out unpaid may give its words to the next form: only to the login that wrote them, only for the same person, only while the new form was never saved, and nothing is saved before the viewer says so.
    - Sharing vault papers with this doctor (FL-08 step 4) is a button that calls WP-18's `ShareItemsWithDoctor`. It is stitched in only if 18a is on `main` by then; else it is the first line of "What the next one picks up".

### Move, cancel, and what is owed back

28. **A move keeps the same booking.** Same number, same consult, same consent, same form, same payment. Only the time changes, and `booking_moves` remembers the old one.
    - Why not a new row, as spec/02 has it (`rescheduled_from_id`): a checkout belongs to one booking (composite foreign key, `2026_12_13_001100` l.28 to 47) and a consult has one booking for ever. A new row would leave the money, the consent and the form behind on the old one.
    - How, with every guard on, in one transaction: hold the new slot; booking to `rescheduled` (not a live state); old slot "open"; booking to `confirmed` with the new slot and time; new slot `booked`. **Tried on the scratch database, all triggers on, rolled back (`p12_move.sql`, `out/p12-move2.txt`):** this order goes through; the two shorter ways (change the booking first, or open the old slot first) are both refused by the guards. The try had no consult row and left out the foreign keys to people and doctors; `BookingMoveSchemaTest` repeats it with full rows. It also showed that a booked slot keeps its old `hold_expires_at`, so `SlotDesk::take()` clears it, and the clean-up job looks at `held` slots only.
    - Same doctor, same type, same price. Another doctor is a cancel and a new booking. At most `booking.max_reschedules` (2) with the cause `patient`, until `booking.reschedule_min_hours` (6) before the start.
    - **A move asks what a booking asks.** It takes the person and the login first, as `BookConsult` does, and asks again under the locks: may this login still act for this person, is it still signed in, may this person still be booked for (`BookablePerson`), is there another live booking of this person that overlaps the new time.
    - **A move must not wash away a late cancel.** Without a rule, a patient who is 7 hours away moves to next week and then cancels with everything back. So `RefundRule` reads `booking_moves`: after a move with the cause `patient` made inside the last 24 hours before the old start, a cancel never gives more than the late share. A move because the doctor cannot come does not count.
29. **`RefundRule` answers in basis points from the rules stored on the booking**, and the cancel of a PAID booking writes `refund_bp`, `refund_reason`, `refund_decided_at` in the same transaction. The cancel of an unpaid booking writes none of the three. The page asks the same class for "you get back 500 of 500 taka" before the button. WP-13 turns it into taka (half up), a refund row and ledger lines, then writes `refund_settled_at`. Nobody but `ConfirmBooking` writes a debt for money that comes after the end of a booking, and it does so once: when a debt was decided before, for an earlier payment, it is not opened again, or the first payment would go back a second time at 100 %. **Where the money goes is asked in the same dialog:** when the patient cancels a paid booking, something comes back and the setting `refunds.destination` is `patient_choice`, they choose "card or bKash" or "wallet", and `CancelBooking` writes the answer into `refund_to`. In every other case (the office or the system ends it, nothing comes back, the setting takes the choice away) it stays empty. In WP-12 the answer is only kept; WP-13 moves the money.

| Case | Owed back | Reason word |
|---|---|---|
| Cancel before paying | nothing is written | none |
| Cancel at least 24 hours before | all | `patient_cancel` |
| Cancel later | 50 % (`refunds.patient_cancel_late_bp`) | `patient_cancel` |
| Cancel in the last 6 hours | nothing (CR-36); the time is free at once | `patient_cancel` |
| The doctor cannot come (decision 31) | all | `doctor_unavailable` |
| Office cancels | what the office picks: the rule, or all | `office_cancel` |
| Nobody took the patient in time | `refunds.instant_queue_timeout_bp` (all) | `instant_queue_timeout` |
| Patient leaves the line | All while no doctor has said yes; after a yes half (CR-37). All of it in every case once the doctor's grace minutes after `assigned_at` have passed and we do not know that the doctor was there | `queue_left` |
| Paid after the hold, time gone | all | `hold_expired_paid` |
| The doctor did not come | all (`refunds.doctor_no_show_bp`) | `doctor_no_show` |
| The patient did not come | what `noshow.patient_fee_kept_bp` leaves (nothing today) | `patient_no_show` |

`refunds_reason_code_check` knows today `doctor_no_show`, `patient_cancel`, `instant_queue_timeout`, `hold_expired_paid` and others, but not `doctor_unavailable`, `queue_left`, `office_cancel`, `patient_no_show`: WP-13 widens it (`2026_12_13_000910` l.252).
30. **A booked time can be cancelled until its start.** After it only the no-show rule, the office or WP-16 end the booking, so nobody loses a share by cancelling three minutes after a start at which no doctor came. **Cancel frees the time at once.** Slot first, booking `cancelled`, slot "open", consult `cancelled`. If the doctor has left meanwhile, the database turns "open" into "blocked"; that is right. **The cancel asks the rule of decision 31 itself**, not only the mark: a patient who cancels in the minutes between the doctor's leave and our notice gets everything back.
31. **"Your doctor cannot come" is decided for each booking by its cause.** WP-11's list (future slots, held or booked, with `release_to <> 'open'`, plan-WP-11 l.648, query Q5) only says that a time no longer fits the plan. `ReconcileSlots::BECOMES` (l.52 to 57) sets that mark also when the consult length, a mode or the speciality changed or when the doctor is hidden (`RecomputeBookability.php` l.52), and plan-WP-11 l.125 says: "For `plan_edit` and `hidden` the consult still stands and the doctor is expected to hold it." So the list finds candidates, and the door `Doctors\Support\CannotCome` (one statement, written by the lead) decides:

| Cause | Can the doctor come? |
|---|---|
| suspended, left, erased, registration ended (`mayPractise` is no) | no |
| the registration ends before the Dhaka day of the slot. `mayPractise` answers for today only | no |
| a leave (`leave`) or a block by the staff (`blocked`) touches the slot | no |
| plan edit, a break, hidden, first or last price, speciality or mode changed | **yes, the booking stands.** The office list shows a mark "plan changed" and nobody is told |

- `TellPatientsDoctorIsOutJob` runs every 5 minutes, and at once after `DoctorScheduleClashFound`. For a confirmed booking whose doctor cannot come it sets `doctor_out_since` and tells the patient's side and the office, once.
- The booking page then shows two buttons: another time of the same doctor (this move does not count and has no hour limit), or cancel with everything back.
- **Until WP-15 the patient learns it only inside the app. So the office calls.** The filter "doctor cannot come" of the office list is a call list: name, phone, time, soonest first, with a button "called" (who and when are written). When the doctor is out again for a new reason, `doctor_out_since` is set anew and the mark "called" is emptied; a move empties both. **The office tells the patient how to move, it does not move for them.** It can cancel with everything back.
- If the doctor can come after all, the mark goes away and the page shows the booking as standing. A row that was called already stays on the call list as "stands again", so the office can call once more. No notice.
- No answer by the start: cancelled by the system, everything owed back. That is the last step and not the plan. It does not count as a no-show of the doctor, and the no-show job skips every booking whose doctor cannot come.
- A doctor whose login is locked can come (a lock is often a lost phone and over in an hour). The office list marks the booking "login locked" from 24 hours before.
32. **Shift swaps, the patient's half (Joy, D8, CR-24): nothing to build, and a test that proves it.** A shift and a booked time of one doctor can never overlap (the guard of plan-WP-11 decision 41, both ways), and an instant patient has no doctor before the shift runs. `SwapTouchesNoPatientTest` builds every state a swap can meet and finds no booking. If that guard is ever loosened, the test goes red, and then `DutyMemberReplaced` gets a listener that takes the way of decision 31.
33. **Bookings already made stay** when an area is switched off (plan-WP-09 l.385), a fee changes (CR-26) or a doctor is hidden.

### The instant queue (12b)

34. **When it is open.** `InstantDesk::state()` answers one of four:

| Word | When | Can it be bought? |
|---|---|---|
| `open` | a shift runs, a doctor is there, the wait fits | yes, with the expected wait |
| `busy` | the wait is longer than `queue.instant.max_wait_minutes` | no |
| `no_doctor` | a shift runs, but every doctor is away or off | no |
| `closed` | no shift runs | no; the page shows the start of the next published shift |

A patient who is told 45 minutes and gets their money back after 20 was sold nothing. The wait is worked out for the priority of the person who asks, so a danger patient who would stand first is not sent away by a full line.

**One patient stands in the line once** (partial UNIQUE of 012030). A patient and their caregiver who both tap get one booking: the second is shown the running one and can go on with it (409 `already_in_line` with its address).
35. **Expected wait** = (people before me + 1) x typical minutes / doctors who are `available` or `busy`, rounded up to a minute. A doctor who is `away` does not count. Zero doctors = `no_doctor`, nothing is divided. Typical minutes: the middle value of the last 50 ended consults of this queue; until there are 50, NEW setting `queue.instant.typical_minutes` (8). Shown as "about N minutes".
36. **Which speciality.** The first active speciality with `is_gp`, by its sort number. None = closed. Shifts of kind `instant_gp` only.
37. **Which price.** The patient pays before a doctor is known, so it is the speciality's instant price. NEW `FeeLookup::forSpeciality(specialityId, kind, mode, at)`, which reads only rows without a doctor. An instant price that belongs to one doctor is never used here (told to Joy, T5).
    - **Added 30 Dec (when it is offered):** the button of the website, the entry in the patient's menu, the one on the emergency page and the address itself ask one place, `DoctorNowOffer`: a price of the speciality counts now, and consults can be paid. Without that there is no button anywhere and the address leads to the usual booking. Whoever stands in the line already keeps their pages. A missing shift does not take the button away: the page says when the next one begins.
38. **One runner, every 5 seconds, on the queue `critical`** (`TickInstantQueueJob`, unique), and again at once when somebody joins or a doctor becomes free. It replaces three jobs of spec/01 (l.280 and the two beside it). In this order: offers that ran out; waits that are over; if no shift runs any more, everybody still waiting is told at once with everything owed back; then offers.
    - An offer: read the first in line (`priority DESC, entered_at`); take the first free seat with `DoctorsOnDuty::query(InstantGp)` and `FOR UPDATE OF m SKIP LOCKED`, without doctors who said no to this patient and without doctors who hold an offer or a patient; then `UPDATE queue_entries SET status = 'offered' ... WHERE id = ? AND status = 'waiting'`; `last_assigned_at` on the seat.
    - No answer in `queue.instant.accept_seconds`: the doctor's seat goes to "away" (`markAway`), so the next patient does not lose 30 seconds too. The doctor switches back on with one tap.
    - A no: that doctor is not asked again for this patient. If nobody else is left, the supervisor is told.
    - **Patients wait and no doctor is `available` or `busy`** (the only doctor of the night missed one offer and went away): the supervisor and the office are told at once, one time (`attention_at`), and not only after a no.
    - **The runner must not hang the line.** Unique for 15 seconds, stopped after 10, one try: a worker that was killed costs at most 15 seconds. Every entry has its own transaction and its own catch, so one broken row is reported and the next patient still gets an offer. Each run writes its time; the health page has a line "last run of the queue", red after 60 seconds while a shift runs.
39. **Accept** (`AcceptOffer`): seat row, booking, entry, consult, in this order. The doctor is asked again (approved, in date, role, login). Then booking `assigned` with the doctor and the shift, consult gets the doctor, seat `busy`, `assigned_how = 'offer_accepted'`. One second too late = 409 `offer_expired`. The patient sees name, degree and BMDC number at once, for at least 5 seconds before "start" (WP-16).
    - The seat goes off before the call starts (suspension, shift end, the doctor stops): the patient goes back to the first place of the line and keeps the time already waited; the consult loses its doctor. `max_wait_until` is set to at least now plus three times the accept seconds. Without that, a patient accepted at minute 15 whose doctor drops out at minute 21 would be sent away by the next run although a doctor is free. Heard through `DutyStatusChanged` and checked by the runner.
    - Until WP-16 there is no call. On a practice machine the doctor's page has "practice: end", which ends the entry and frees the seat. It does not exist elsewhere (same two locks as decision 23).
40. **Danger goes first, once.** A patient who ticked a sign and taps "talk to a duty doctor" joins with priority 10. The entry needs a stored check of the last 30 minutes with a ticked sign; the browser cannot send a priority. The doctor sees the ticked signs after the yes. The emergency numbers stay on the waiting page. They pay first, like everybody (told to Joy, T3).
    - **One door ends a patient and frees the seat:** `Booking\Support\PatientLine` with `end()` and `backInLine()`, written by the lead in step 1 of 12b. `end()` makes the seat `available`; `backInLine()` makes it `away`, also when the supervisor taps it, or the runner would offer the same patient to the same absent doctor again. It reads the seat without a lock, then takes seat, booking, entry, consult in this order and reads again. Leaving, cancelling, no-show, the end of the consult, the end of a shift and the supervisor all go through it. Nobody else calls `markFree`.
    - **The supervisor sends an offer, not a patient** (FL-06 step 6b): `OfferByHand` offers this patient to a chosen doctor who is available and holds nothing. The doctor has the same 30 seconds and says yes or no. `offered_by` remembers who sent it, and after a yes `assigned_how` is `supervisor`.

    - **Added 29 Dec (own side):** "a doctor now" is never offered to a doctor who is the patient, the payer or whoever booked, or on their side; also not by hand, and it is asked again at the yes. On their side is: the same login or the same phone number (a doctor has a second login as a patient); one family, today or once; an access of a private person that is not revoked. A paper that was shared with somebody AS A DOCTOR excludes nobody: that is ordinary care. It names too many rather than too few, because whoever is named gets no offer and the next doctor does. Limit: a doctor who uses another number as a patient and is linked to nobody is not found.

### No-show (12b)

41. **The rule judges only when we know who was there.** `NoShowCheckJob`, every minute, has two questions: confirmed bookings past their start plus the grace minutes stored on the booking, and assigned instant patients past `assigned_at` plus the same minutes. An instant booking has no start (`BookingFactory.php` l.58), so without the second question a doctor who said yes and closed the laptop would hold the patient until the shift ends. It asks `Booking\Contracts\CallPresence` who was there.
    - **Nobody knows** (`unknown`, the answer of the default `PresenceUnknown` until WP-16): **nobody is ever judged absent.** For an assigned patient the supervisor and the office are told once (`attention_at`), and a person decides on the supervisor's list: "back in line", or "did not take place" (everything owed back, `office_cancel`). A confirmed booking whose time is over shows in the office list as "started, not ended". So this package can never charge a patient for a call that could not take place.
    - **We know** (WP-16). The doctor is judged first, whatever the two numbers are: doctor not there after 5 minutes = `no_show_doctor`, owed back `refunds.doctor_no_show_bp` (all). Patient not there after 10 minutes while the doctor was = `no_show_patient`, the kept share is `noshow.patient_fee_kept_bp` (all kept). Nobody there = the doctor was not there, everything back (told to Joy, T4).
    - For an instant patient whose doctor does not come: not a no-show at first. The seat goes `away`, the patient goes back to the first place (`PatientLine::backInLine`). Only when nobody else takes them is everything owed back.
    - A booking whose doctor cannot come (decision 31) is skipped, so one consult never gets two reasons.
    - **Added 30 Dec (the call before runs late):** a doctor who is still in the call with the previous patient is not missing. WP-16 says so inside its `CallPresence`: `unknown` for up to 15 more minutes. Nothing changes here: `unknown` ends nothing and counts nothing, and the next look after the answer changes judges.
    - `no_show_records` keeps the rule values that were used.
42. **A person may overrule it** (`OverrideNoShow`, office or finance, with a reason): it writes who and why, and a new `refund_bp`. It is refused once WP-13 has settled the money; then it is a normal refund there. A doctor with 3 no-shows in 30 days (`noshow.doctor_flag_after_count`) is shown to the office once.

### Referrals (12c)

43. **A doctor proposes, the patient decides.** `ProposeReferral` (kind, a doctor or a speciality, a reason that is stored encrypted) needs a doctor who serves that consult. That question can only be answered after WP-16 (`Calls\Contracts\ServesConsult`), and the form is WP-19's. So 12c is cut after WP-16 and built beside WP-19's form. 12a and 12b hold only the price rule for the kind `referral` (decision 19).
    - The patient's side sees who asks, for whom, and the reason, and says yes or no. The yes is a consent row of a NEW text `referral_share` (purpose `sharing`, context `referral`, target the referral). A caregiver cannot give it (matrix `booking.referrals.consent`: own and own dependants).
    - After the yes the patient books as usual, kind `referral`, scheduled price. The second doctor reads the reason only after the booking is confirmed.
    - No answer in 30 days (NEW `referral.valid_days`): `expired` (`ExpireReferralsJob`).
    - 12c brings with it, so nothing is lost: the notice "a referral waits for your answer", that job, the setting, the rows of `referrals` in the person-data map and in "my data" (the map has none today, so no test would ask), and the papers the patient shares with the second doctor (FL-42 step 2, FR-VLT-04, through WP-18's `ShareItemsWithDoctor`).

    - **Built 30 Dec, and changed while building:**
        - Seen and answered by the person and a manager of the family only. A caregiver, also with every scope of a consult, does not see that there is one: it says why another doctor should look. They can book that doctor as a normal consult.
        - Asked by whoever serves the consult now (`Calls\Contracts\ServesConsult`, answered by the class behind `ConsultAccessResolver`: after a pass only the new doctor), once the call is over. Refused: to themselves, to a doctor nobody can book, to a doctor on the patient's own side (one neutral sentence), and by a doctor who stands on that side themselves. A speciality is checked again at the booking: `BookConsult` refuses the own side, and `BookReferral` refuses the doctor who asked.
        - The server knows the referral, the browser never names a kind: the page of the times posts to `/referrals/{referral}/bookings` when an agreed one leads to this doctor. The price is that of a normal consult.
        - The second doctor reads the reason on the page of the booking, only when it is confirmed, only when the yes was for them, and only while they serve it.
        - A no may follow a yes as long as nothing is booked; then the consent is withdrawn. A booking that ended without a consult counts as none, so the patient may book again within the days.
        - **Not built, on purpose:** sharing single papers with the second doctor through `ShareItemsWithDoctor`. A confirmed booking already opens the record to its doctor (`access.consult_window_days`), so a share would add nothing and would outlive the consult.
        - **Left to others:** the form DC-28 and DA-31 (WP-19); the tab "referrals" of the queue (DA-11); reading a referral and booking it in the app, for which spec/05 has no address.

### Shared pieces

44. **Live news.** The first two private channels: `private-bookings.{id}` (state, place in line, doctor found) and `private-doctors.{id}` (offer, offer withdrawn). Who may listen is asked of `BookingAccess` and of the doctor row. An event says only "something changed" with the id of the booking; for the doctor "an offer" or "offer gone" with the id of the entry. The page then asks the server, which asks for the access again. A channel asks for the access only once, when the page subscribes; so a caregiver whose access ended hears at most that something changed, and the question after it is answered with 404. Every page also asks the server every 10 seconds, so a lost connection costs seconds and not the consult. `tests/Feature/Foundation/BroadcastChannelsTest.php` has three tests that forbid any channel, any broadcast and any listener (l.13 to 45); the lead changes all three in step 1 of 12b to "these two and no other".
45. **Queue `critical`** with a supervisor of its own in `config/horizon.php`, so a long export can never hold up an offer. If WP-18b has added it already, 12b uses that one. `ReleaseUnpaidBookingsJob` and the runner go there.
46. **Permissions.** The existing keys, and NEW `booking.bookings.read_office` (operations and finance; the matrix has no key for the list of AD-15). It opens name, phone, times, state, price; no form, no voice, no ticked signs. Opening one booking writes an access log row. **Corrected 25 Dec (M2, L7):** a search by number or phone writes one access-log row for each person found; the name behind a number stands only beside a number shown in full.
47. **Eight new settings:** `booking.max_unpaid` 2, `booking.max_lapsed_per_day` 5, `booking.danger_check_minutes` 30, `intake.voice_note.max_mb` 3, `rate_limits.danger_check` [60, 1] (12a; its name goes into `RateLimitShape::LIMITERS`); `queue.instant.typical_minutes` 8, `refunds.queue_leave_bp` 10000, `refunds.queue_leave_after_doctor_bp` 5000 (12b). One more with 12c: `referral.valid_days` 30. The two refund settings need a fresh PIN to change, as every refund rule does. The description of `booking.reschedule_min_hours` ("rescheduled or cancelled up to this many hours before the start", catalogue l.371) is changed in the same pull request to what Question 1 decides.
48. **Data rights.**
    - `LiveBookingBlocker` answers `live_booking` while a booking of the person is unpaid, confirmed, in line, assigned or in a call. So an account is not switched off with a doctor waiting (plan-WP-08 l.155, 199).
    - `LiveBookingRemoval` stops the removal of a dependant in the same case.
    - `BookingSection` puts bookings, form answers, checks and the voice note file into "my data". The four rows of the person-data map are switched on.
    - Erasure keeps the row (a health record with its years) and removes the voice note file and the form when those years are over. The file is named to WP-18's list of files in use (`Vault\Support\FilesPointedAt`), so the vault's clean-up never deletes it. WP-18 owns that list.
    - No sale and no notice for a person on the way to deletion (`SwitchedOffPeople`).
49. **Notices.** In-app only here, each with a Bangla and an English text. Without a health word, without the speciality, without a reason. Patient's side: confirmed, paid too late (with a link to book again; for `too_late` and `cancelled_before`), moved, cancelled, doctor cannot come, doctor found, nobody found, back in line, no-show. Doctor: new booking, moved, cancelled. Office: bookings without a doctor, a doctor with many no-shows, a danger patient nobody can take. Supervisor and office: patients wait and no doctor is there; a doctor said yes and nothing happened. **Corrected 25 Dec (H1):** nobody gets a notice about a consult that is hidden from them, asked when it leaves; `time_clash` tells everybody but the person one neutral sentence.
    - **Who "the patient's side" is, is asked at the moment of sending**, never read from `booked_by_user_id`: NEW door `Accounts\Support\PersonSide::userIds(personId, scope)`: the person's own login, the managers of the family, the caregivers with the scope `bookings`, each asked through `PersonAccess::basis()` (corrected 24 Dec 2026: `allows()` binds the request to one person and throws for a second one). Only the answers own login, manager and caregiver count; `Shared` is a no, so a parent with whom a grown child shares some papers gets no notices. A caregiver whose access ended, or a parent whose child has an own account now, hears nothing. Today `PersonAccess` answers for one login at a time and `Families::managersOfId()` (l.175) knows only managers, so this list is new.
50. **A doctor is never on both sides of a booked consult** (added 30 Dec; decided by the lead of the build, not yet by the owner or the medical lead). One login cannot sit on both sides of a call.
    - **Refused:** the doctor themselves, and everybody whose patient side the doctor holds: a child in the family they manage, a person they are the caregiver of, whatever the link opens, also when it opens nothing (no scope ticked; decided by main on 30 Dec: the rule asks for closeness, not for access). The doctor is every login with the phone number of the doctor, because a doctor is a patient with a second login.
    - **Allowed:** other adults of the family. They choose their doctor knowingly. A paper that was shared changes nothing. For "a doctor now" the stricter rule of decision 40 stays.
    - **Asked** (`DoctorOfOwnSide`): when the times are shown, at the booking, at a move, before money leaves, and again when the money arrives, because the care may have been given while the time was held. Then everything is owed back and the time is free. The question comes after the lock of the person, and the accept of a care link writes the same row, so whoever comes second reads what the first one did.
    - **Words:** the doctor reads the reason. Everybody else reads one neutral sentence, so nobody learns from it who acts for whom. The API answers 409 `own_doctor`.
    - **After the payment:** when the doctor is given the care of the patient only then, the booking stands. It can be cancelled, a move to another time of that doctor is refused, and the call asks again when it opens (WP-16).

## Threat model

| # | What could go wrong | What stops it | Test |
|---|---|---|---|
| T1 | A patient books, reads or cancels for somebody who is not theirs | person in the address, scope `bookings`, both ids in the query, 404 (decisions 2, 5) | `BookingIdorTest`: every route of the package x stranger, ex-caregiver, caregiver without the scope, shared reader, other doctor, other duty doctor |
| T2 | Two patients get one time | the hold is one UPDATE; one live booking per slot in the database; the hold asks `status = 'open'` in the same statement | races R1, R2 |
| T3 | One person blocks a doctor's day with unpaid bookings | 10 minutes, no extension, 2 unpaid, 5 lapsed a day, 10 writes an hour (decision 17) | `HoldAbuseTest`, race R3 |
| T4 | A held time is never paid and never comes back | the job every minute; the safety pass; the booking read again under the lock | `ReleaseUnpaidTest`, races R4, R5 |
| T5 | A payment arrives after the hold and is lost | `ConfirmBooking` always ends in a consult or in a written debt (decision 22) | `ConfirmBookingTest`: five answers, each twice; the order cancel, settle, pay; a second payment after a settled debt |
| T6 | A crafted page books a doctor who left the list | the rule of the list stands inside the hold (decision 14) | `HoldAsksTheListTest`: hidden, suspended, ended, locked login, ended registration. It changes `ListedDoctors::rule()` with a stand-in and expects the hold to follow |
| T7 | A crafted page sends a lower price, or a kind with a lower price | the amount in the form is only compared, never used (decision 18); no route takes a kind (decision 19) | `PriceChangedTest`; `KindIsNotForSaleTest`: a sent `follow_up`, `report_followup`, `alert_followup` and `referral` are each refused, on the web and in the API |
| T8 | A patient jumps the line | priority only from a stored check with a ticked sign, once per check; the doctor sees the signs; entries with priority are counted for the office (decision 40) | `PriorityTest` |
| T9 | A doctor picks the patients they like | one offer, no list, a no is written in the audit log, no answer = away (decision 38); `GET /duty/queue` gives a duty doctor counts only | `OfferTest`, `DutyQueueViewTest` |
| T10 | Two doctors get one patient, or one doctor two | two partial UNIQUE indexes; `UPDATE ... WHERE status = 'waiting'` | races R7 to R10 |
| T11 | A danger answer or a form leaks into a notice, a log, a live event or the office list | templates without health words; events carry one id and nothing else; field lists of every answer are written down and tested | `BookingNoticeWordsTest`, `BookingLogTest`, `BookingEventFieldsTest`, `OfficeSeesNoHealthTest` |
| T12 | The danger list is down and a patient in danger is sent into booking | 999 and "continue" on the page, the reason in the audit row (decision 10) | `DangerListDownTest` |
| T13 | A hostile file as a voice note | sound found by its bytes, size and length read by the server, stored encrypted, played by a signed link with `nosniff` through `FileStore::serve()` | `VoiceNoteTest`: HTML with a sound name, picture, 10-minute file with a false header, empty file |
| T14 | A caregiver gives a consent the patient never gave | method from the basis, never from the browser (decision 25) | `ConsultConsentTest` |
| T15 | The practice button works on the real website | two locks, and a test under `APP_ENV=production` (decision 23) | `PracticePaymentTest` |
| T16 | A patient is charged for a call that could not take place | presence `unknown` changes nothing (decision 41) | `NoShowRuleTest` |
| T17 | Somebody listens to another patient's channel | `Broadcast::channel` asks `BookingAccess` | `BookingChannelTest` |
| T18 | Staff read bookings out of curiosity | own key, no clinical field, access log row | `OfficeBookingsTest` |
| T19 | A patient in danger gets "too many requests" | own limiter; the numbers are part of the page and of the 429 (decision 11) | `DangerCheckLimitTest`: ten bookings, then a danger check, a cancel and leaving the line still work; the 61st check still shows 999 |
| T20 | Patients lose a consult because an office page was edited | decided by the cause (decision 31) | `CannotComeTest`: one test for each of the seven causes of WP-11, a break, a changed mode, and "the first audio price of a speciality tells nobody" |
| T21 | A doctor reads the form after the patient cancelled | the table of decision 6 | `DoctorReadsTest`: one line for each state, also through an old signed link |
| T22 | Somebody without access learns of a consult from a notice | `PersonSide` at the moment of sending | `NoticeRecipientsTest`: caregiver removed after booking, child with an own account since |
| T23 | The queue stands still and nobody sees it | 15 seconds, own catch, health line (decision 38) | `QueueRunnerTest`: one broken row, one killed run, the red line |

What this package cannot stop, said openly: somebody who ticks a danger sign that is not true stands first once. The doctor sees it. We accept that; the other way round (a true danger that waits) is worse.

## Lock order

**The one order of this package. Every write takes its rows in this order and skips what it does not need:**

1. family rows of the person, then the person (`PersonGuard::lock`, WP-08's order: families, persons, users; plan-WP-08 l.172, 737)
2. the booker's user row (`StillSignedIn::assert`)
3. slot rows, by id when there are two
4. the seat (`duty_shift_members`)
5. the booking
6. the queue entry
7. the consult
8. new rows: history, consent, move, no-show, notices
9. WP-13 later: checkout, payment, ledger. It calls `ConfirmBooking` first and writes its own rows after. **Whoever inserts a checkout takes the person first:** the foreign key takes a key lock on `persons`, and a "start payment" that locks the booking and then inserts would stand 5 then 1 against `ConfirmBooking` 1 then 5

No write of this package ever takes a slot and a seat together: a scheduled booking has no seat, and an instant booking has no slot.

| Write | Rows it takes | Held against |
|---|---|---|
| `BookConsult` | 1, 2, 3, then new booking and consult | WP-08's accept of a deletion takes 1 then 2 as well: same order. WP-11's reconcile takes `doctor_calendars`, then slots; we never take the calendar: no circle |
| `ConfirmBooking` | 1, 3, 5, 6, 7 | the accept of a deletion (row 1), so money that comes late never wakes up a booking of a person who is leaving. For the rest as the next line |
| `ReleaseUnpaidBookingsJob`, `TellPatientsDoctorIsOutJob`, `CancelBooking` of a scheduled booking | 3, 5, 7 | each other: slot first, always (plan-WP-03 l.162). The booking id is read without a lock to learn the slot, then everything is read again under it |
| `MoveBooking` | 1, 2, 3 (both slots by id), 5 | the same; two moves of one person meet at row 1 |
| `TickInstantQueueJob` (offer; offer ran out, which writes the seat to `away`), `OfferByHand` | 4, 6 | WP-11's `SetDutyStatus` takes `doctors`, then the seat. We take no `doctors` row by hand; writing `bookings.doctor_id` takes only a key share on it, which does not stand against its no-op UPDATE |
| `AcceptOffer`; `PatientLine::end()` and `backInLine()`, which carry `LeaveQueue`, `CancelBooking` of an instant booking, `FinishPatient`, the no-show of an instant patient, "did not take place" and the end of a shift | 4, 5, 6, 7. The seat is read first without a lock; after the locks everything is read again, and another seat than expected starts the transaction anew | WP-11's `TakeWorkAway` (`doctors`, calendar, slots, seats): it reaches the seat last and holds none of ours |
| Seat went off, patient back in line (`backInLine()` after the event of WP-11) | 4, 5, 6, 7, in its own transaction | nothing held from WP-11: the event comes after its commit |
| `DeclineOffer` | 6 only: the seat stays `available` | the runner and `AcceptOffer`: both write the entry with the old state in the WHERE |
| `GiveConsultConsent` | 1, then the text (shared), then 7 | WP-08's consent writes: person, then text |
| `NoShowCheckJob` for a scheduled booking, `OverrideNoShow` | 3, 5, 7 | as cancel |

**Two rules from the repo CLAUDE.md that bind here:** a row that is only locked and never written does not stop a second writer at REPEATABLE READ, so person, slot, booking and entry are always written (`BookConsult`, `ConfirmBooking` and `MoveBooking` write the person's row, because the question about a clash reads other bookings under it; an UPDATE with the old status in its WHERE, or a no-op UPDATE). Every write runs in `DB::transaction(..., 3)` as the outermost transaction, reads again inside, and sends nothing outside before the commit.

**Races, each on two connections, at READ COMMITTED and at REPEATABLE READ, in both orders, seen red first with the wrong shape:**

| # | Race | What must be true |
|---|---|---|
| R1 | two patients, one time | one booking, one 409 |
| R2 | hold against WP-11's reconcile (leave saved in the same second) | the slot is held and marked, or not sold. Never sold and unmarked |
| R3 | one login opens three bookings at once | two live, one 409 |
| R4 | paid against ran out | `confirmed` with the slot booked, or `retaken`. Never paid without a slot and without a debt |
| R5 | late payment against another patient who takes the time | one has the slot, the other is `too_late` |
| R6 | cancel against confirm | cancelled with a debt, or confirmed and then cancelled |
| R7 | two runners offer at once | one offer |
| R8 | accept against the end of the 30 seconds | assigned to this doctor, or offered to the next. Never both |
| R9 | accept against the patient leaving | one wins; the other gets a clear answer |
| R10 | an offer by hand against an offer of the runner | one offer, one doctor |
| R11 | accept against suspension of the doctor | assigned and then back in line, or refused |
| R12 | move against cancel; two moves | one booked slot, the others free |
| R13 | booking against "delete my account" accepted | the booking stops the deletion, or the deletion stops the booking |
| R14 | the last fee of the day changes while a booking is written | the price shown or 409 |
| R15 | leaving or cancelling against accept, and against an offer that runs out | one end, the seat is free or away, no deadlock |
| R16 | a patient and their caregiver both join the line | one booking, one 409 `already_in_line` |
| R17 | a late payment against the accept of "delete my account", and against "remove this child" | the consult stops the deletion, or `too_late` with everything owed back |
| R18 | two bookings of one person moved to overlapping times | one move, one 409 `time_clash` |

(12c brings its own, `Wp12ReferralRaceTest`: two clicks on "yes" of a referral, one consent row; yes against the end of its days, one end; two clicks of the doctor, one referral.)

## Routes: who may call each one (deny by default)

Patient web routes carry `auth`, `device-session`, `surface:app`, `idle`, `consent-current`, `auth-page`, `person:bookings`, `throttle:api` unless another limiter is named, and `whereUuid` on every id. P = `/app/people/{person}`. "Side" = the person, a manager, a caregiver with the scope. No route of this package asks for the PIN again: nothing here moves money, and a cancel shows its result before the button.

**12a, patient**

| Route | Permission | Input checked | Limiter | Writes |
|---|---|---|---|---|
| GET `/app/book`, `/app/bookings` (added 25 Dec, the patient menu) | `booking.consults.book`, `booking.bookings.change` | none | `api` | none; send on to the chosen person when the viewer may book for them, else to the own person |
| GET `/app/book/{doctor}` (`app.book.doctor`) | `booking.doctors.search` | uuid | `api` | none; sends on to the chosen person's page |
| GET P`/book` | `booking.consults.book` | doctor (optional) | `api` | none: is this area covered, danger check, then doctors |
| POST P`/danger-checks` | `booking.danger_check.answer` | list version, ids (at most 50, all known) | `danger_check` (NEW) | check row, audit; 429 with 999 and the helplines |
| GET P`/emergency` | same | upazila (optional, covered or not) | `api` | none |
| POST P`/danger-checks/{check}/left` | same | own check | `api` | `continued_to` |
| GET P`/book/doctors`, GET P`/book/doctors/{doctor}` | `booking.doctors.search` | the filters of the shared directory, cursor, day | `api` | none |
| POST P`/bookings` (sells `scheduled` only) | `booking.consults.book` | slot, mode in list, amount shown, check id, `Idempotency-Key` on the API | `booking_write` | decision 13; 409 `slot_taken`, `price_changed`, `too_many_unpaid`, `time_clash`, `consent_due`, `payments_not_open`; 422 `outside_coverage`, `danger_check_due` |
| GET P`/bookings` (tabs), GET P`/bookings/{booking}` | `booking.bookings.change` or shared reader | tab, cursor | `api` | access log when not own |
| PUT P`/bookings/{booking}/intake` | `booking.intake.fill` | answers against the template, version | `api` | form, audit without content |
| POST, DELETE P`/bookings/{booking}/voice-note` | same | one sound file | `upload` | file, note |
| GET `/app/bookings/voice-notes/{file}` (signed) | `booking.intake.read` + rule of decision 6 | signature | `api` | access log when not own |
| POST P`/bookings/{booking}/consent` | `calls.consult_consent.give` | text version | `api` | consent row |
| POST P`/bookings/{booking}/pay` | `payments.checkout.pay`; a caregiver needs the scope `payments` too (`person:payments`) | practice: `paid` or `failed` | `booking_write` | `ConfirmBooking` |
| POST P`/bookings/{booking}/move` | `booking.bookings.change` | slot, version | `booking_write` | decision 28; 409 `too_late_to_move`, `no_moves_left`, `slot_taken`, `time_clash` |
| POST P`/bookings/{booking}/cancel` | same | the share shown, `refund_to` (one of the two words, only when the dialog asked), version | `api` | decision 29; 409 `share_changed` when the clock passed a limit meanwhile, and when no share is sent for a booking that is paid by now: this one comes before the version is compared (412 `stale_write`), so that "let this time go" can say why |

**12a, doctor and office**

| Route | Who | Input | Writes |
|---|---|---|---|
| GET `/console/bookings`, GET `/console/bookings/{booking}` | own bookings, `booking.intake.read` | day, cursor | access log (`consult`) at the second |
| GET `/console/bookings/voice-notes/{file}` (signed) | same rule | signature | access log |
| GET `/admin/bookings`, GET `/admin/bookings/{booking}` | NEW `booking.bookings.read_office` | day, state, type, "doctor cannot come", number or phone (exact), cursor | access log at the second |
| POST `/admin/bookings/{booking}/cancel` | `booking.bookings.change` (operations, reason 10 to 500) | rule or all | as cancel |
| POST `/admin/bookings/{booking}/called` | `booking.bookings.change` (operations) | none; only while the doctor cannot come | who called and when, audit |

**12b**

| Route | Who | Input | Limiter | Writes |
|---|---|---|---|---|
| GET `/app/instant` (`app.instant.start`), GET P`/instant` | `booking.queue.join` | none | `api` | none |
| POST P`/instant` (sells `instant` only) | same | mode, amount shown, check id, `urgent` yes or no | `booking_write` | booking; after paying the entry |
| GET P`/bookings/{booking}/queue` (page and its question every 10 seconds) | side | none | `api` | none |
| DELETE P`/bookings/{booking}/queue` | side | the share shown | `api` | left, debt |
| GET `/console/duty` | duty doctor on a running shift | none | `api` | none: counts, own offer, own patient |
| POST `/console/duty/offers/{entry}/accept`, `/decline` | `doctor_portal.offers.respond`; the offered doctor only, else 404 | none | `api` | decision 39; 409 `offer_expired` |
| GET `/console/duty/queue`; POST `/console/duty/queue/{entry}/offer`, `/back`, `/not-taken-place` | supervisor of that shift; `doctor_portal.queue.assign` | doctor (offer), reason | `api` | an offer to that doctor; decision 41; audit |
| POST `/admin/bookings/{booking}/no-show` | `booking.no_shows.override`, reason | party, share | `api` | decision 42 |

**API `/api/v1`**, the names of spec/05 (l.209 to 226, 396 to 401), same Actions, same rules, same limits: public `GET /doctors/{id}/slots` and `GET /emergency-help` (limiter `public`) and `POST /danger-checks` (limiter `danger_check`), all three with `no-store`; `/bookings` with `/reschedule`, `/cancel`, `/intake`, `/voice-notes`, `/consent`; `/instant-queue/entries`; `/duty/queue`, `/duty/offers/...`; `/admin/...` stays web only. `Idempotency` on book, move, cancel, join, pay. `/hw/*` is not registered (decision 4). 12c adds P`/referrals`, P`/referrals/{referral}` with `/accept` and `/decline` (`booking.referrals.consent`; the person or a manager; limiter `api`) and `/referrals/{id}/consent` in the API.

## Files that change (all NEW unless marked)

- `database/migrations/2026_12_24_012000` to `012040` (names above)
- Everything with "Referral" or "referrals" in its name below is 12c
- `app/Modules/Booking/`: `BookingServiceProvider.php`, `README.md`
  - `Enums/{BookingStatus,BookingKind,RefundReason,QueueStatus,ReferralStatus}.php`; `Models/*` MODIFIED (states, casts, audit fields)
  - `Actions/Danger/{CheckDangerSigns,LeaveEmergency}.php`
  - `Actions/Booking/{BookConsult,ConfirmBooking,MoveBooking,CancelBooking,ListBookings,ShowBooking}.php`
  - `Actions/Intake/{SaveIntake,ReadIntake,SaveVoiceNote,RemoveVoiceNote}.php`
  - `Actions/Queue/{JoinQueue,LeaveQueue,RunQueue,AcceptOffer,DeclineOffer,OfferByHand,FinishPatient,ReadQueue}.php`
  - `Actions/NoShow/{CheckNoShows,OverrideNoShow}.php`; `Actions/Referrals/{ProposeReferral,AnswerReferral,ExpireReferrals,ListReferrals}.php`
  - `Contracts/{PaymentDoor,CallPresence}.php`, `Defaults/{PracticePayments,PresenceUnknown}.php`
  - `Support/{BookingAccess,BookingKindRule,BookingNumber,BookingLabel,RefundRule,RuleSnapshot,DangerGate,InstantDesk,WaitEstimate,GpSpeciality,UpcomingBookings,BookingNotices,PatientLine,SoundLength}.php`; `Core/Health/Checks/QueueRunnerCheck.php`
  - `Policies/{BookingPolicy,QueueEntryPolicy,ReferralPolicy}.php`; `Broadcasting/{BookingChannel,DoctorChannel}.php`
  - `Jobs/{ReleaseUnpaidBookingsJob,TellPatientsDoctorIsOutJob,TickInstantQueueJob,NoShowCheckJob,ExpireReferralsJob}.php`; `Listeners/{LookForClash,SeatChanged}.php`; `Events/{BookingConfirmed,BookingMoved,BookingCancelled,DoctorFound,QueueMoved,OfferMade,OfferWithdrawn}.php`
  - `DataRights/{BookingSection,LiveBookingBlocker,LiveBookingRemoval}.php`
  - `Http/*`; `routes/{web-book,web-bookings,web-queue,web-referrals,console,admin,api}.php`
- Doors in other modules (the lead writes them, the owner of the module keeps them): `Doctors/Support/{FreeSlots,SlotDesk,CannotCome}.php`; `Accounts/Support/{PersonSide,BookablePerson}.php`; `Payments/Contracts/FeeLookup.php` and `Support/DatabaseFeeLookup.php` MODIFIED (12b, `forSpeciality`), with `tests/Support/FakeFeeLookup.php`; `Accounts/Actions/Consent/{GiveConsultConsent,GiveReferralConsent}.php`; `Calls/Actions/{OpenConsult,MoveConsult}.php`, `Calls/Support/RecordingModeFor.php`, `Calls/Contracts/ServesConsult.php` (12c); `Support/Actions/{DangerSignsNow,EmergencyHelp}.php`
- `resources/js/pages/patient/booking/{start,emergency,doctors,times,steps,list,show}.tsx`, `pages/patient/instant/{start,wait}.tsx`, `pages/patient/referrals/{index,show}.tsx`, `pages/console/bookings/{index,show}.tsx`, `pages/console/duty/{index,queue}.tsx`, `pages/admin/bookings/{index,show}.tsx`
- `resources/js/kit/booking/{slot-picker,hold-clock,voice-recorder,refund-line}.tsx`, each with a test and a gallery entry; used as they are: `display/doctor-card`, `doctors/doctor-identity`, `stepper`, `emergency`, `person-picker`, `acting-for-bar`, `use-list`, `versioned-form`
- `resources/js/types/booking-pages.d.ts`; words `lang/json/{booking,booking_errors,booking_find,booking_mine,booking_steps,booking_office,queue,referrals}/{bn,en}.json`
- MODIFIED shared lists: `database/data/{settings-catalogue,permission-matrix,person-data-map}.php`, `database/seeders/Accounts/ConsentDocumentSeeder.php` (one text, a second with 12c), `app/Core/Settings/Checks/RateLimitShape.php`, `app/Core/Http/RateLimits.php`, `database/seeders/Core/NotificationTemplateSeeder.php`, `NEW database/seeders/Booking/IntakeTemplateSeeder.php`, `NEW database/sample/BookingSample.php`, `database/factories/Booking/BookingFactory.php`, `tests/Support/CalendarFixtures.php`, `routes/{console,channels}.php`, `config/horizon.php`, `config/core.php` (`seed_version`), `resources/js/kit/navigation/*`, `tests/Architecture/*` rows, `tests/Feature/Web/SiteLinksTest.php`, `tests/Feature/Foundation/BroadcastChannelsTest.php`

### Shared files and their one owner

A group never edits a file of another group and never waits for its code. What two groups need is made by the lead in step 1.

| File | Owner | When |
|---|---|---|
| Migrations, enums, models, factories, all doors in other modules, `BookingAccess`, `RefundRule`, `RuleSnapshot`, contracts with their defaults | lead | step 1 |
| Route files with names and empty controllers, rows of `RouteCoverageTest` and `PolicyScopeTest`, OpenAPI rows | lead | step 1 |
| `booking-pages.d.ts` and the field list of every answer (a fresh reviewer reads it for privacy before a page is built) | lead | step 1 |
| `Support/{BookingNotices,BookingLabel,UpcomingBookings,BookingNumber,GpSpeciality}`, `CannotCome`, `PersonSide`, the shared words `lang/json/booking` | lead | step 1 of 12a |
| Settings, permission matrix, consent texts, notice templates, `lang/json/booking_errors`, `horizon.php`, `console.php`, `channels.php`, menus | lead | step 1 |
| `BookConsult`, `ConfirmBooking`, `ReleaseUnpaidBookingsJob`, `SlotDesk` | lead, or one builder whose code the lead reads line by line | step 1 of 12a |
| `RunQueue`, `AcceptOffer`, `PatientLine`, `InstantDesk` | the same way | step 1 of 12b |
| Words of one group: `booking_find` (A), `booking_mine` (B), `booking_steps` (C), `booking_office` (D), `queue` (F and G: F owns the file, the lead adds G's words in step 1) | the group | step 2 |
| `person-data-map.php`, `BookingSection`, `BookingSample` | group E of 12a | last |
| Index checks | each group in its own `tests/Feature/Booking/Index/<Group>IndexTest.php` | step 2 |

## Order of work

**0. Before anything (lead).** WP-11 is on `main` with the repair 81cdb07e; Joy has said "accept plan"; the medical lead has the questions. Then three quick tries, answers into `verify-WP-12.md`: which sound format the real browsers record (decision 24); the live connection works from a page behind the local web server; the scheduler runs a job every 5 seconds (`everyFiveSeconds`; the Laravel docs say `schedule:run` then stays alive for the whole minute, so a release script needs `schedule:interrupt`).

**1. Lead alone: database, doors, the core.** Everything the table gives the lead. Failing tests first: the schema tests, then R1 to R6 with the wrong shapes, then the code. Booking time is measured under load (plan-WP-03 l.99): 50 patients at once on 10 times; the slowest 5 % stay under 300 ms on the test machine, and the number is written down.

**2. Side by side, each in its own worktree with its own test database:**

| Group | Builds | Files it owns | Test database |
|---|---|---|---|
| A `danger-and-find` | danger check, emergency, doctors and times, public reads | `Actions/Danger`, `web-book.php` controllers, `pages/patient/booking/{start,emergency,doctors,times}`, `kit/booking/slot-picker` | `dorodi_test_wp12a_a` |
| B `my-bookings` | list, detail, move, cancel, doctor cannot come, the proof that a swap touches nobody | `Actions/Booking/{MoveBooking,CancelBooking,ListBookings,ShowBooking}`, two jobs, listeners, `pages/patient/booking/{list,show}`, `kit/booking/refund-line` | `dorodi_test_wp12a_b` |
| C `steps` | form, voice, consent, practice payment | `Actions/Intake`, `SoundLength`, `pages/patient/booking/steps`, `kit/booking/{voice-recorder,hold-clock}` | `dorodi_test_wp12a_c` |
| D `console-office` | doctor's list, office list, the call list with its "called" button | `pages/console/bookings`, `pages/admin/bookings`, their controllers, `lang/json/booking_office` | `dorodi_test_wp12a_d` |
| E `rights-sample` (after A to D) | export, erasure, blockers, sample data | `DataRights`, `person-data-map.php`, `BookingSample` | `dorodi_test_wp12a_e` |

**3. Stitching (lead).** Menus, `SiteLinks` names, the vault button if 18a is there, the tests that cross groups (T1, T11).

**4. Two browsers on sample data.** Patient: danger sign, stop, 999; then a clean check, a doctor, a time, form, voice, consent, practice payment, move, cancel. A parent for a child. Doctor: reads the form, plays the note. Office: sees the booking, not the form. A leave is saved: the patient is told and gets the choice. Phone width and Bangla first, each state of every page.

**5. Verify:** `verify-WP-12a.md`, the verifier in a fresh context, pull request.

**12b, the same steps,** cut from `main` after 12a:

| Group | Builds | Files it owns | Test database |
|---|---|---|---|
| lead, step 1 | migrations 012030 and 012040, `critical`, channels, the three tests of `BroadcastChannelsTest`, `RunQueue`, `AcceptOffer`, `PatientLine`, `FeeLookup::forSpeciality`, R7 to R11, R15, R16 | as in the table above | `dorodi_test_wp12b` |
| F `patient-queue` | start, wait, leave, place and wait, priority | `Actions/Queue/{JoinQueue,LeaveQueue,ReadQueue}`, `WaitEstimate`, `pages/patient/instant`, `lang/json/queue` | `dorodi_test_wp12b_f` |
| G `duty-desk` | offer page, yes, no, supervisor's list with its three buttons | `Actions/Queue/{DeclineOffer,OfferByHand,FinishPatient}`, `pages/console/duty` | `dorodi_test_wp12b_g` |
| H `no-show` | rule, record, overrule, doctor's count | `Actions/NoShow`, its job, the block on the office page of a booking | `dorodi_test_wp12b_h` |

Then stitching, two browsers (patient and duty doctor, a third for the second doctor who gets the next offer; one doctor says yes and closes the laptop), verify, pull request.

**12c** is one builder and one small pull request, cut after WP-16: `Actions/Referrals`, its routes, `pages/patient/referrals`, `lang/json/referrals`, the text `referral_share`, one migration, two races, test database `dorodi_test_wp12c`.

Rules for every group: tests are committed failing first, after Pint; tests stay unchanged in the commit that makes them pass; `X-Inertia: true` on web form tests; time only from `Clock`; helper names with the group's letters (`wp12a_`, ...); every run through `slot.sh`; no group edits an existing test, the lead does.

## Proof

Failing test first, for every line. "Whole" runs are the lead's alone, through `slot.sh heavy`; a builder runs own files through `slot.sh light`. `PHP <files>` below stands for `php artisan test <files>` in the Docker image on the builder's own database.

| Check | Command |
|---|---|
| Each new rule of the database refuses one bad row and lets one good row through; the way back works with data in it | `PHP tests/Feature/Schema/Wp12SchemaTest.php` |
| The move of decision 28 with every trigger on | `PHP tests/Feature/Schema/BookingMoveSchemaTest.php` |
| R1 to R6, R12 to R14, R17, R18 | `PHP tests/Feature/Schema/Concurrency/Wp12BookingRaceTest.php` |
| R7 to R11, R15, R16 | `PHP tests/Feature/Schema/Concurrency/Wp12QueueRaceTest.php` |
| Every query of the table uses an index that serves it | `PHP tests/Feature/Booking/Index` |
| Danger check: each age and sex, guest, stale list, list down, list never published, no way back into booking, the limit | `PHP tests/Feature/Booking/Danger` |
| Booking: every refusal of decision 13 alone, price, label, limits, the list inside the hold, number | `PHP tests/Feature/Booking/Book` |
| Confirm: five answers, each twice; cancel, settle, pay; a second payment; practice locks; freeing unpaid times | `PHP tests/Feature/Booking/Pay` |
| Move and cancel: each row of the refund table, one second before and after each limit, with settings changed after the booking; move late, then cancel early; `refund_to` is kept, and refused when nothing comes back or the setting takes the choice away | `PHP tests/Feature/Booking/Change` |
| Doctor cannot come: each cause alone, the first audio price tells nobody, cancel in the gap before the mark, back again, the "called" mark, silence until the start; a swap touches nobody | `PHP tests/Feature/Booking/DoctorOut` |
| Form and voice | `PHP tests/Feature/Booking/Intake` |
| Consent texts and methods | `PHP tests/Feature/Booking/ConsultConsentTest.php` |
| Strangers, on every route | `PHP tests/Feature/Booking/BookingIdorTest.php` |
| No health word in notice, log, live event, office page; what a doctor reads in each state; who gets a notice | `PHP tests/Feature/Booking/Privacy` |
| Queue with a test clock: three doctors, one missed offer, one no, nobody left, nobody available, end of shift, 20 minutes over, back in line after minute 20, priority with a full line, one broken row, accepted and never started | `PHP tests/Feature/Booking/Queue` |
| No-show: both, one, nobody, unknown (nobody is judged), the two numbers swapped, doctor cannot come is skipped, overruled | `PHP tests/Feature/Booking/NoShow` |
| Referrals (12c) | `PHP tests/Feature/Booking/Referrals` |
| My data, erasure, blockers | `PHP tests/Feature/Booking/Rights` |
| Rules of the house | `PHP tests/Architecture` |
| Types and static checks | `npm run types:check`; `vendor/bin/phpstan analyse`; `vendor/bin/pint --test` |
| Pages, each state, phone width, keyboard, Bangla | `npx vp test run --project browser resources/js/pages/patient/booking` (and `instant`, `console/bookings`, `console/duty`, `admin/bookings`) |
| 50 bookings at once | `PHP tests/Feature/Booking/Load/BookingLoadTest.php` (own group, not in the daily run) |
| Everything | `check.ps1`, by the lead |

Existing tests that change, by the lead, each with its reason in the commit: `BookingSchemaTest` l.62 (a follow-up needs a time now), `BroadcastChannelsTest` (all three tests: no channel, no broadcast, no listener), `SiteLinksTest` (two names have landed), the pinned counts of settings, permissions, templates and seed version, and the tests that write a live booking on an open slot (the red list is pasted into verify).

## Rollback

- **Before real patients:** revert the pull request, `migrate:rollback --step` back to 012000 (each `down()` is tested with rows in the tables), reload the workers, take the scheduler lines out.
- **With real patients:** never roll the tables back while live bookings exist. Shut the door first: `PaymentDoor` answers no (new bookings stop, all others go on), then the fixed version goes out. Columns stay; old code ignores them.
- **12b alone:** take `TickInstantQueueJob` out of the scheduler and answer `closed` in `InstantDesk`. Whoever waits is told and owed everything (`queue:close`, a command of `RunQueue`). 12a goes on.
- **What cannot be undone:** a notice that was sent, and a time that another patient has taken meanwhile.

## Risks

1. **No real payment and no call.** After this package nobody can have a real consult. Guard: the real website says "booking opens soon"; the launch list names WP-13 and WP-16.
2. **The queue stands on doctors who are really at the screen.** "Available" means they tapped it. Guard: a missed offer puts them away; the supervisor sees it. Better proof of presence is WP-19's.
3. **Sound formats** (decision 24). Guard: step 0 tries it before anybody builds; the typed form is always enough.
4. **Danger words in the free text are not read by anybody at booking.** A patient may tick nothing and write "strong chest pain". Guard now: the line above the box says "if you have one of these signs, call 999", with the signs. A check by rules or by AI is a question for the medical lead and WP-21.
5. **A past booking that nobody closes** (before WP-16 every booking ends so) would block the deletion of an account for ever. Guard: `LiveBookingBlocker` counts a confirmed booking only until 24 hours after its start; a test holds it.
6. **`ListedDoctors` changes under us.** The repair for locked logins is not on the branch this plan was read on. Guard: decision 14 calls the method; the test puts another rule in and expects the hold to obey.
7. **The tightened guard makes old tests red** (a live booking on an open slot). Guard: the lead does it in step 1, with the list pasted, before any group starts.
8. **One big transaction in `BookConsult`** holds the login row, the person row and the slot. Guard: nothing slow inside (no file, no message, no outside call); measured in step 1.
9. **Two packages may add the queue `critical`** (WP-18b, 12b). Guard: decision 45; `QueuesTest` fails when a name has no worker.
10. **A sub-minute job keeps the scheduler busy for the whole minute** (Laravel docs, sub-minute tasks). Guard: the job is only sent, never run, by the scheduler; `schedule:interrupt` goes into the release steps.
11. **Money is owed before anybody can pay it back.** Guard: `refund_settled_at` stays empty and the office list has the filter "owed back"; WP-13 cannot be called done while an old row is open.
12. **Size.** Referrals are out (12c), and so are the listener for swaps and the notice "can come after all". Two more cuts lose no safety: the supervisor's offer by hand, and the browser voice recorder (typed form only).
13. **Until WP-15 the office is the only one who can reach a patient outside the app.** Guard: the call list with its mark; the launch list says that booking does not open for real patients before SMS or push works.

## Where the documents disagree, and what this plan follows

| Point | Says one | Says another | Followed |
|---|---|---|---|
| Health worker booking | plan-WP-07 l.239: codes in WP-12 | build-readiness l.114: WP-24 "health worker lite"; person-data map: WP-24 | WP-24 |
| Free call after a danger value | spec/05 l.317: kind `report_followup`, fee 0 | spec/01 l.463 and spec/02: kind `alert_followup`; Joy's D14: an alert follow-up pays the follow-up fee | The kind is `alert_followup`. A follow-up that the patient books pays (D14). Whether the call that the duty doctor starts is free, as the accepted spec says, is WP-19's; this package builds no way to make that booking |
| A move makes a new booking | spec/02 `rescheduled_from_id`, state `rescheduled` | the built keys of checkout, consult and consent | same booking, `booking_moves` (decision 28) |
| Live states on one slot | spec/02 l.460: four | built: six (`2026_12_12_000400` l.130) | the built one; it is stricter |
| Offers: three timed jobs and one for the wait | spec/01 l.278 to 283 | | one runner (decision 38) |
| Consent before the call | RL-16 has four ways | matrix note l.141 | three ways here; the spoken one is WP-16's |
| The guest's danger check is "all patient-side roles" and public | spec/05 l.209 | table needs a person | judged, not stored (decision 7) |
| `payments.late_after_hold` | spec/01 l.295: also on a payment that got its time back (`retaken`) | the built guard (`2026_12_13_000910` l.142): only for money outside the basket | the built one |
| "A booking can be rescheduled or cancelled up to 6 hours before" | setting text, catalogue l.371 | refund settings give 50 % for every later cancel | CR-36: cancelling stays possible until the start, in the last 6 hours nothing comes back; the text of the setting says so |
| WP-11's list of taken times that no longer fit | plan-WP-11 l.648 calls it "when a doctor can no longer attend" | plan-WP-11 l.125: after a plan edit or a hide the consult stands; `ReconcileSlots.php` l.52 marks both | l.125 (decision 31) |

## Spec changes this plan carries

CR-12-01 one runner for the queue, 5 seconds. CR-12-02 a move keeps the booking; `booking_moves`; `rescheduled_from_id` stays unused by patients. CR-12-03 new columns of `bookings` (012000). CR-12-04 queue state `done`. CR-12-05 a guest's danger check is not stored. CR-12-06 permission `booking.bookings.read_office`. CR-12-07 eight settings (a ninth with 12c), and a limiter for the danger check. CR-12-08 texts `consult_consent` and, with 12c, `referral_share`. CR-12-09 a slot is needed for every kind but instant and alert follow-up. CR-12-10 one voice note per booking. CR-12-11 health worker booking to WP-24. CR-12-12 referrals (FR-BKG-09) as 12c after WP-16; still WP-12's. CR-12-13 the doctor's reading by state (decision 6). CR-12-14 an assigned instant patient has a clock. The lead writes them into spec/01, 02, 03, 05 and 08 after "accept plan".

## Interfaces: what the next packages may rely on

- **WP-13 (payments).** Bind `PaymentDoor` (and keep its question for a published danger list). Before you open a checkout call `Booking\Support\YesBeforePaying::assertGiven($payer, $booking)`: 409 `consult_consent_due`. The order at the start of a payment: is the time still held (else your own reason, and no payment begins), then the yes, then the payment. Never when a payment is reported. Call `ConfirmBooking(bookingId, paidBy)` first, inside your transaction, then write your rows; it takes the person, then the slot. Act on its five answers.
  - `already` with ANOTHER payment than the one that paid: that payment buys nothing. Record it (`payments.late_after_hold`) and send it back alone. The booking does not change.
  - Owed money: `bookings` rows with `refund_decided_at` set and `refund_settled_at` empty. **The hand-over, word for word (plan-WP-13 says the same):**
    - The base of `refund_bp` is the payment that `ConfirmBooking` accepted: the one it answered with `confirmed`, `retaken`, `too_late` or `cancelled_before`. Never a payment marked as extra.
    - `refunds.cause_ref` is the booking id for the debt, and the payment id for an extra payment. With the booking in both, `refunds_one_live_per_cause_unique` would refuse the second one.
    - `refund_settled_at` is written in the same transaction as the refund row, with the booking row locked and `refund_bp` read under that lock. A refund that the bank refuses is tried again from the refund row, never from the booking.
    - For a person who may not be booked for any more the money goes to the original method, never to the wallet, and the office list shows the row.
  - **An unpaid booking that was cancelled is not on this list and must not be stamped** (the CHECK "settled needs decided" refuses it). The debt appears when the money comes. Test on your side too: cancel, settle, pay.
  - A debt that was decided once is never opened again by a second payment.
  - Prices: `fee_taka`, `platform_fee_bp`, `fee_schedule_id` on the booking. Widen `refunds_reason_code_check` by four words (decision 29). The patient's choice "bank or wallet" stands in `refund_to`; WP-13 only reads it. One checkout per booking, also after a move.
- **WP-15 (notices).** Recipients come from `PersonSide` at the moment of sending. When SMS or push works, the call list stays as a second way. `UpcomingBookings::between(from, to)`; events `BookingConfirmed`, `BookingMoved`, `BookingCancelled`; the readers `EmergencyHelp`, `DangerSignsNow` for WB-11.
- **WP-16 (calls).** The consult exists from the first minute with recording mode and consent row. Bind `CallPresence`. Move the booking to `in_call` and `completed`; end an instant patient only through `PatientLine::end()`. Remove "practice: end".
  - **Take the slot row before the booking.** Every UPDATE of `bookings.status` fires `bookings_slot_guard`, which writes the slot (`2026_12_12_000400` l.151 to 190). Booking first would meet a cancel in the wrong order.
  - **When you know who was there**, the second half of decision 41 comes alive. An assigned instant patient counts from `assigned_at`: the doctor is not there after `noshow.doctor_grace_minutes` = seat `away`, patient back to the first place, one offer round more to wait; the patient is not there after `noshow.patient_grace_minutes` while the doctor was = `no_show_patient`, the seat is free. The doctor is always judged first. Until you bind it, people decide.
  - Close the consult: the doctor's reading window counts from there (decision 6). Answer `ServesConsult` for 12c.
- **WP-17.** Owns the question who may buy a `follow_up` or `report_followup` and at what price (decision 19). It calls `BookConsult` with that kind and the parent consult as proof; one free report follow-up per consult is yours to check.
- **WP-18.** `Doctors\Support\ApprovedDoctor` is the one rule "approved now": `Vault\Support\ApprovedDoctor` gives way to it at the join. Add `voice_notes.file_id` to `FilesPointedAt`. We call `ShareItemsWithDoctor`.
- **WP-19.** The two console pages are plain on purpose. 12c is built beside your form DC-28. `CannotCome` is the one rule for "the doctor cannot come"; ask it, never `release_to`. A pass takes its slot through `SlotDesk` and moves the booking in the order of decision 28.
- **WP-21, WP-24, WP-26, WP-29, WP-33.** Danger readers; the `Assist` door; the journey of step 4; the API of spec/05.

## For the medical lead

Nothing clinical is live before these are signed. Until then the pages use the sample list and say "sample".

1. Is the danger list right and short enough for a phone? Which signs show for a child, for a pregnancy, for an old person?
2. From which age and for whom is "pregnant" asked?
3. How long does a clear check count? We take 30 minutes.
4. The words on the stop screen, in Bangla. Who may say "I am safe"?
5. A patient with a danger sign who still wants our duty doctor: what must the doctor do first? Is there a sign where we must not offer our doctor at all, only 999?
6. The questions of the general form. Which ones must be answered? Which speciality needs its own form (children, pregnancy, skin, mind)?
7. Danger words in the free text (Risk 4): show the emergency numbers again when certain words are written? Which words?
8. Under which age do we not take a child into the instant queue (for example newborns)?
9. How should the page ask about a visit in person before, so that "BMDC follow-up" is right (decision 20)?
10. For which specialities is audio alone not enough for a first consult?
11. How long may the doctor before the call and after it read the form and hear the note? We take 14 days after.
12. May a doctor treat close family at all? Today a doctor cannot be booked by themselves, nor for a child or a person in their care (decision 50); a husband, a wife, a parent or a grown-up child may book them for a normal time. In "a doctor now" nobody of the family is offered to them. Should the same hold for booked times?

## Questions for Joy

**Answered on 24 Dec 2026: both as the default, (a).** CR-36 and CR-37.

Two. Each has an answer we use if you say "default". Everything else was already answered in your forms of 19 and 22 December and is followed here.

1. **A patient cancels in the last 6 hours before the consult. What happens?** Your settings today: 24 hours before = all back, later = half back. And one more sentence stands there: "can be rescheduled or cancelled up to 6 hours before the start". Read word for word, that is answer (b), "they cannot cancel". The default changes it.
   - (a) They can still cancel, nothing comes back, and the time is free for another patient.
   - (b) They cannot cancel.
   - (c) They can still cancel and get half back.
   - **Default: (a).** With (b) the doctor sits there and waits for nobody.
2. **A patient who paid leaves the instant queue. What comes back?**
   - (a) All, as long as no doctor has said yes. All, too, if a doctor said yes and does not come in time. Otherwise half.
   - (b) All, always.
   - (c) All before, nothing after.
   - **Default: (a).** Both shares are settings, you can change them later.

**Told to you. Say no if you disagree:**

- T1. Booking stays shut on the real website until payments (WP-13) are built. On our test machines a practice button stands in for the money.
- T2. Your rule for shift swaps ("the patient may keep the booking or cancel with full refund") needs nothing in this package: a duty shift and a booked time never overlap for one doctor, so a swap touches no patient. A test proves it. The rule works in full when a doctor goes on leave, is suspended or loses a registration, which is where patients are really hit. There the choice is "another time, or all the money back". "Keep it with another doctor" comes with the doctor's pass in WP-19.
- T3. **A patient with a danger sign who wants our duty doctor pays first**, the same price, and stands first in the line. 999, the helplines and the hospitals are always free and always shown first. Settled in the accepted plan of the app: `spec/06-screens.md` l.689 (G5, "pay before joining"), and FL-07 sends this patient into the same line with priority.
- T4. **Neither the patient nor the doctor comes: everything goes back to the patient.** It follows from your settings: the doctor has 5 minutes, the patient 10, and a doctor who does not come gives everything back. We look at the doctor first (decision 41).
- T5. **"A doctor now" has one price per speciality.** The patient pays before we know which doctor comes (G5), so an own price of one doctor cannot be shown. The own prices from the fee offers are for booked times only (plan-WP-11 decision 30).
- T6. **When a doctor cannot come, the patient is told inside the app, and the office calls.** SMS and push come with WP-15. Only if nobody decides is the booking cancelled at its start, with everything owed back.
- T7. Sending a patient on to another doctor (referral) is built a little later, when a doctor can do it from the call (12c).
- T8. A patient may hold 2 unpaid times at once and let 5 run out, or cancel them unpaid, in a day. Both are settings.
- T9. The office can see who has a booking and when, but not why.

## Gate

- [x] Plan review R1 in a fresh context (1 blocker, 3 high, 13 medium, 14 low); folded, table below
- [x] Second reading of the changed places by the same reviewer (R2: 0 blocker, 0 high, 5 medium, 8 low); folded, table "Review R2"
- [x] The lead confirms: two pull requests and 12c; the health worker goes to WP-24 (CR-12-11); a move keeps the booking (CR-12-02); one runner; a guest's danger check is not stored; the new permission, settings and texts
- [x] Joy: questions 1 and 2, both (a); "Told to you" was shown in short in the chat, with the plan
- [x] Joy: "accept plan" (Joy, 24 Dec 2026: "all default, accept plan 12 and 23")
- [ ] WP-11 on `main`, with the repair for locked logins (81cdb07e)
- [ ] Step 0: the three tries, answers in `verify-WP-12.md`

Before real patients (not before the build):

- [ ] Medical lead: the eleven points
- [ ] A lawyer has read `consult_consent` and `referral_share`. For `referral_share` this box stood before 12c; moved to "before real patients" on 30 Dec 2026, decided by main: the text says in itself that it is a draft, and nobody real sees it before that
- [ ] WP-13, WP-15 (reminders, SMS) and WP-16 are live
- [ ] Two real duty doctors have worked one practice shift with the queue

## Review R1

Review of 24 Dec 2026 at 3a18d406 (`wp08-scratch/review-PLAN-12-R1.md`): NOT READY, 1 BLOCKER, 3 HIGH, 13 MEDIUM, 14 LOW. Every finding was read again in the code. None was wrong. One is folded with a change (H2).

| Finding | What was done | Where |
|---|---|---|
| B1 "cannot come" told to patients whose doctor comes | confirmed (`ReconcileSlots.php` l.52 to 57, `RecomputeBookability.php` l.52, `FeeRows` first price, plan-WP-11 l.125). WP-11's list only finds candidates, `CannotCome` decides by the cause | decisions 31, 33; T20; interface WP-19 |
| H1 accepted and then nothing | clock from `assigned_at`, own index and query; with unknown presence nobody is judged, people decide | 012030, Q10, decision 41, routes 12b, interface WP-16 |
| H2 money after a settled cancel | the cancel of an unpaid booking writes no debt; `ConfirmBooking` writes it; CHECK "settled needs decided"; the order cancel, settle, pay is a test. **Changed:** `ConfirmBooking` does not empty `refund_settled_at`. With the first rule and the CHECK the case of the review can no longer arise. And emptying would do harm: paid, cancelled late, half sent back, then a second payment comes; an opened debt at 100 % would send the first payment back again. The second payment goes back alone (L4) | 012000, decisions 22, 29; interface WP-13 |
| H3 one limit for danger check, cancel and booking | limiter `danger_check`; its 429 shows 999; cancel and leaving on `api` | decision 11, T19, routes |
| M1 seat missing in the lock table | one door `PatientLine`, lead, step 1 of 12b; rows and race added | decision 40, lock order, R15 |
| M2 the runner hangs | unique 15 s, timeout 10 s, one try, own transaction and catch per entry, health line | decision 38, T23 |
| M3 shift without a doctor | only `available` and `busy` count; state `no_doctor`; supervisor and office told once | decisions 34, 35, 38 |
| M4 back in line and thrown out | `max_wait_until` at least three offer times ahead | decision 39 |
| M5 twice in the line | partial UNIQUE, 409 `already_in_line`. A late payment that would break it is `too_late` | 012030, decisions 22, 34; R16 |
| M6 late payment and deletion | `ConfirmBooking` always takes the person first (simpler than only for an expired booking, and the state cannot change in between) | decision 22, lock order, R17 |
| M7 a move asks too little | rows 1 and 2, access, login and clash again | decision 28, R18 |
| M8 the doctor keeps the form | table by state, clock of RL-01 | decision 6, T21 |
| M9 who gets a notice | `PersonSide` at the moment of sending | decision 49, T22 |
| M10 "without an account" | the sentence is changed; the page is WP-15's | first part, "Not in WP-12" |
| M11 told only inside the app | said in the first part; call list with a "called" mark | first part, 012000, decision 31, T6 under Told |
| M12 rows that exist | up and down per migration, rehearsed with rows | "Rows that exist already" |
| M13 files without an owner | owners named, one word file per group | "Shared files and their one owner" |
| L1 text not published | seeded `published`, "draft" in the text | decisions 25, 27 |
| L2 `BroadcastChannelsTest` | all three tests, lead, step 1 of 12b | decision 44, order of work |
| L3 slot before booking | written for WP-16 | interface WP-16 |
| L4 a second payment | `already` with another payment = send it back alone | decision 22, interface WP-13 |
| L5 no-show meets "doctor out" | skipped | decisions 31, 41 |
| L6 the gap before the mark | the cancel asks the rule itself | decision 30 |
| L7 list never published | `PaymentDoor` stays shut | decisions 11, 23 |
| L8 full line and danger | the wait for the priority of the person | decision 34 |
| L9 clash as overlap | done | decision 13, Q12 |
| L10 hand assignment | the supervisor sends an offer (FL-06 6b) | decision 40, routes |
| L11 coverage first | on the first page, and again at booking | first part, decision 13, routes |
| L12 channels | "something changed" only; the page asks | decision 44 |
| L13 text of the setting | changes as CR-36 says | decision 47 |
| L14 references | l.648, l.233, and l.504 beside l.747 | decision 31, 012030, decision 20 |
| Questions | two stay, three are told with the place that settles them | "Questions for Joy" |
| Cuts | referrals to 12c, no listener for swaps, no cause `office`, no notice "can come after all" | decisions 1, 31, 32; 012000 |

## Review R2

Second reading of 24 Dec 2026 at 9e9e3810 (`wp08-scratch/review-PLAN-12-R2.md`): 0 BLOCKER, 0 HIGH, 5 MEDIUM, 8 LOW. The change to H2 and the order "person first" were found right. All 13 are folded with the repair of the reviewer; the lead checks them, no third reading.

| Finding | What was done | Where |
|---|---|---|
| M1 the hand-over to WP-13 | base, cause and stamp written word for word; `late_after_hold` as the built guard has it | interface WP-13; disagreement table |
| M2 paid too late, told nothing | a notice for `too_late` and `cancelled_before` with a link to book again | decisions 22, 49 |
| M3 removed child, erased person | door `BookablePerson` asks three things under the lock | decisions 13, 22, 28; R17 |
| M4 the browser names the kind | no route takes a kind; owners WP-17, WP-19, 12c; one test for each kind | decision 19, routes, T7 |
| M5 leaving because the doctor never came | everything back after the grace minutes; a booked time is cancelled until its start only | decisions 29, 30; Question 2; first part |
| L1 the person row is only locked | it is written | lock order |
| L2 "stands in the line" | overlap for a booked time, another instant booking for an instant one | decision 22 |
| L3 checkout and person | whoever inserts a checkout takes the person first | lock order |
| L4 limiter of the guest; a sentence that was not true | `danger_check` on every way; the sentence is changed | decision 11, routes, first part |
| L5 call list | "called" is emptied on a new reason and on a move; the office explains, the patient moves | 012000, decision 31 |
| L6 two cases of old rows | the migrations stop with the ids | "Rows that exist already" |
| L7 12c not complete | notice, job, setting, data map, shared papers, `ServesConsult` | decision 43, files |
| L8 back in line and the seat | the seat goes `away` | decision 40 |
