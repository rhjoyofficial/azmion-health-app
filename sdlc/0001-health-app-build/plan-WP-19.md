# Plan: WP-19 Doctor console: queue, consult workspace, history, emergency action, templates, chats, duty board, referral

- Change id: 0001-health-app-build, WP-19, tier T2 (reads build-readiness.md; requirements.md FR-DPT-01 to 09, FR-FND-14, FR-PAY-11, FR-BKG-09, FR-DOC-05, FR-VLT-09, FR-ADM-10, CR-08; spec/01 to 08, RL-01 to 03, 07, 08, FL-25, 35, 36, 42, 44, 57, 58; plan-WP-07, 08, 11 to 13, 15 to 18; the code at a75825170)
- Status: **ACCEPTED 29 Dec 2026** (Joy: accept plans 19, 20, 21, 22, 24 and 25 now with your recommended defaults). Given before this text was finished; main reads it before the build starts. Reviewed once by its own writer as an attacker (table at the end). The writes of a pass were tried on a database of their own
- Size: L, so **four pull requests**. In the order of building:
  - **19b, the doctor cannot come:** cancel, pass, another time, the patient's answer. **It needs only WP-12a, 13b and 15b, not the call.** So it can be built first, while WP-16 and 17 are still being built
  - **19a, the working day (the main way):** dashboard, queue, one page for the consult (call, history, notes, prescription, closing), templates, phone width. Needs WP-16a and 17a
  - **12c, referrals:** the doctor's form and the patient's yes. Needs 16a. Stays a part of WP-12 (its decision 43); built beside 19a
  - **19c, the duty desk:** live board, danger value call, emergency access, chats, own numbers, incident form. Needs 12b, 16a, 18b
- Code paths are under `apps/server` unless they say otherwise

## What you get at the end (plain words)

**The doctor opens one page in the morning.** It shows today's patients in order, who waits now, who is a follow-up, who was referred, what is not signed yet, danger values that wait, and the money of this month. It changes by itself when something happens.

**One page for the consult.** Video on the left; the patient's form, voice note, allergies, medicines and older consults beside it; notes and prescription below. The doctor never changes pages during a call. After the call the same page stays open until the doctor signs or says "no prescription".

**Notes save themselves.** When the power goes, the last saved words are still there. After closing they are locked. A correction is a new version with a reason, the old one stays.

**Templates and favourites.** "My usual advice for this" fills the prescription with one tap. It never signs, and each medicine is checked as if it was typed.

**The doctor cannot come.** Three buttons on a booked consult: cancel, give to another doctor who is free at the same time, or another time. A reason is needed. The patient is told at once, and your office gets a task to phone. Same price: the patient moves at once. Cheaper: the difference goes into their wallet. Dearer: the patient sees the new doctor and the new price first and says yes or no. After "no" or no answer nobody is moved; the patient takes another time or gets everything back.

**The patient always has a way out.** When the doctor changed something, the patient may cancel until the start and gets all the money back.

**The duty desk.** The supervisor sees who works now, who waits, how long, who is with whom. A danger value shows up at the desk, and the doctor calls the patient free of charge.

**Emergency access.** Only a doctor on duty, only for a patient of this shift, only with a written reason, for 30 minutes. You are told the moment it happens, the patient is told too, and somebody else must look at it within one day.

**Send to another doctor.** The doctor proposes, the patient decides. The second doctor reads the reason only after the patient has said yes and booked.

**On a phone.** Queue, answering a chat, notes and signing work on a small phone.

## What can be changed without a rebuild

- In settings: minutes to decide about a dearer doctor, whether a due is allowed, all emergency access rules, days for a referral, the number of emergency actions after which the office is told, answer hours of a chat
- In message texts: every word the patient gets. In roles: who holds which right
- By a small migration: a new kind of template, a new outcome of a danger value

## Requirements and where each is built

| Requirement | Part | Where |
|---|---|---|
| FR-DPT-01 queue, live | 19a | decisions 1 to 3 |
| FR-DPT-02 history, hidden papers never sent | 19a | 6 to 8 |
| FR-DPT-03 workspace; closes only with a signature or "no prescription" | 19a | 4, 5, 9. The closing itself is WP-17's |
| FR-DPT-04 templates and favourites | 19a | 10 |
| FR-DPT-05 earnings | 19a | only a tile and the link; the page is WP-13c |
| FR-DPT-06 own numbers | 19c | 25 |
| FR-DPT-07 chats | 19c | 24. Selling a chat to patients is WP-21 |
| FR-DPT-08 phone browser | 19a, 19c | 11 |
| FR-DPT-09, FR-PAY-11 the doctor cannot come | 19b | 12 to 19 |
| FR-FND-14 emergency access | 19c | 22, 23 |
| FR-DOC-05 board, FR-VLT-09 call | 19c | 20, 21 |
| FR-ADM-10 incident form DC-20 | 19c | 26. The log itself is WP-24 |
| FR-BKG-09 referral | 12c | 28, 29 |

**Not here:** the call itself and the recording (WP-16); medicine search, checks, signing, reports after a consult (WP-17); withdrawal page (WP-13c); computer drafts, transcript, prompts (WP-20: the workspace leaves a closed place, nothing is shown); chat with the helper (WP-21); incident log, exports (WP-24); the phone app (WP-31).

## What stands today and is used again

| What | Where | For us |
|---|---|---|
| Tables `consult_notes`, `doctor_templates`, `doctor_favourites`, `doctor_chats`, `doctor_chat_messages`, `booking_interventions`, `doctor_daily_stats` | migrations `2026_12_14_001300`, `001310` (WP-05) | first use; their guards stay |
| `emergency_accesses`, `referrals`, `critical_alerts` | WP-03, 05, 18 | first use of the first two |
| Doctor's list and one booking | `Booking/Actions/Console/{ListDoctorBookings,ShowDoctorBooking}` | the queue grows out of them; `BookingAccess::doctorMayRead()` stays the one rule for form and voice note |
| `SlotDesk`, `CannotCome`, `AddScheduleException`, `CalendarLock` | `Doctors/Support`, `Doctors/Actions/Schedule` | 19b |
| `CancelBooking`, `MoveRule`, `RefundRule`, `BookingNotices`, `TellPatientsDoctorIsOutJob` | `Booking` | 19b extends them, never copies |
| `PassMoney` (`offer`, `settle`, `credit`, `lapse`) | `Payments/Contracts`, bound by 13b | the only door to money |
| `OpenSupportTask` | WP-15b | care call |
| `kit/call/room`, `DoctorCallState`, `ServesConsult`, `ConsultCallEnded`, the binding of `ConsultAccessResolver` | WP-16 | put into our page; the basis of the history |
| `SaveDraft`, `UnsignedPrescriptions`, closing | WP-17 | put into our page |
| `KindProof::afterAlert`, `KindProof::referral` | `Booking/Support` | 21, 29 |
| `EmergencyAccessResolver`, today "nobody" | `Core/Auth` | bound in 19c |
| `PersonAccess`, `AccessLogger` | Accounts, Core | history |
| Kit: `DataTable`, `StateBlock`, `ConfirmDialog`, sheets, `ListQuery`, `ETag`, `Idempotency` | `resources/js/kit`, `app/Core` | every page |

`ConsultAccessResolver` is still bound to "no" at a75825170. plan-WP-12 decision 6 and plan-WP-18 give it to WP-16. If 16a lands without it, group B binds it by RL-01 a in its first commit.

## Database first

All new files sort after WP-17 and 18b; every `down()` is complete; times are `timestampTz(6)`; functions `CREATE OR REPLACE`.

| Migration | What | Guard |
|---|---|---|
| `019005_extend_booking_interventions` (19b) | `acted_by_user_id` NOT NULL FK users RESTRICT (the doctor, or the supervisor or the office for them); `once_key` text NOT NULL, UNIQUE (`acted_by_user_id`, `once_key`); `old_start` and `new_start` timestamptz | the table is empty today. The guard function keeps the new columns frozen |
| `019010_booking_moves_by_the_doctor` (19b) | `booking_moves_cause_check` gets `doctor_moved` and `doctor_passed`; NEW `agreed_at` timestamptz NULL, only for `doctor_moved` (Default 2) | append only stays; `agreed_at` may be set once, nothing else |
| `019015_notes_closed_unsigned` (19a) | `consult_notes.closed_unsigned_at`, for a consult that the office closed for the doctor | a row with it can never be signed or changed |
| `019020_doctor_chat_claims` (19c) | `doctor_chats`: `claimed_shift_id` FK duty_shifts NULL; `release_reason` text NULL; index (`claimed_shift_id`) WHERE status = 'assigned' | giving back moves `assigned` to `waiting`; the guard of today lets this through (read) |
| `019025_alert_calls` (19c) | `critical_alerts`: UNIQUE (`followup_booking_id`) WHERE NOT NULL instead of the plain index; the outcomes of spec/05 l.318 that 18b has not added: `called_in_app`, `phoned_outside_platform`, `not_reached`, `booked_doctor` | `called_in_app` needs `followup_booking_id` |
| `019030_emergency_access_rules` (19c) | guard: reviewer is not the opener; opener, person, context, reason, times never change; `patient_notified_at` once | no delete, no truncate |
| `extend_referrals` (12c) | exactly as plan-WP-12 decision 43: `expires_at` NOT NULL, `decided_at`, two partial indexes | one open referral per consult and kind |

**No new table.** A favourite, a template, a note, a chat and an intervention all have theirs.

### Real queries and their index

| Query | Index |
|---|---|
| The doctor's day | `bookings_doctor_queue_index` (doctor_id, scheduled_start), live states only: exists |
| Doctors with a free slot at exactly this time in this speciality | `slots_open_index` starts with the doctor. **NEW** `slots_open_at_index` (`speciality_id`, `starts_at`) WHERE status = 'open', in 019005: else the picker reads every open slot of every doctor |
| Offers that ran out | `booking_interventions_lapse_index`: exists |
| How often did this doctor act in 30 days | **NEW** (`doctor_id`, `created_at` DESC), replaces the plain one |
| Older consults of this person | `consults_person_started_index`: exists |
| Chats that wait; mine | `doctor_chats_inbox_index`, `doctor_chats_assigned_doctor_status_index`: exist |
| Emergency accesses not looked at | `emergency_accesses_review_queue_index`: exists |
| Is a window open for this login and person now | **NEW** (`user_id`, `person_id`, `expires_at` DESC), replaces the plain one on `user_id`: asked at each opened paper |

### Tried on a real database (own scratch database, everything rolled back)

`wp08-scratch/p19_pass.sql` and `p19_pass_leave.sql`; all triggers on, foreign keys to the invented people and the task taken off:
- A paid booking goes to another doctor's time in one transaction by way of `rescheduled`; **the consult follows by itself** (foreign key with cascade), the new slot is `booked`, the old one free. Passed.
- The first doctor cannot act a second time after the pass: refused by `booking_interventions_guard`. So the row of the intervention is written **before** the booking moves.
- Giving the booking another doctor without another slot is refused, before and during the consult.
- A dearer pass without the patient's word is refused by `patient_decision_kind_check`. A new cause of a move is refused today: 019010 is needed.
- With the mark of a leave on the old time (`release_to = 'void'`) the freed time becomes `void`. Without the mark it becomes `open`: the same time would be **on sale again** although the doctor is ill (decision 13).

Not tried: two sessions at once. That is a race test of the build (Proof).

**The way back.** 019010 and 019025: `down()` refuses while rows with the new words exist and names them. The others only take columns away. 19b without its pages is harmless: nobody else writes interventions.

## Decisions: the working day (19a)

1. **One reader for the queue,** `DoctorPortal\Actions\Queue\ReadMyDay(doctor, day)`: today (scheduled), follow-ups (kind `follow_up`), referrals, instant (own open offer or assigned entry, from 12b's reader), passed in, unsigned (`UnsignedPrescriptions::for`), reports that wait (17), danger values (count of 18b), chats that wait. Each block asks the module that owns it through its Action. At most 50 rows for each block, then "show all".
2. **Live with a net under it.** Channel `private-doctors.{doctor_id}` (made by 12b) says only "queue changed" with ids. The page then asks the server. Channel gone: it asks every 10 seconds, with `X-Dorodi-Poll`, so that waiting does not count as work. A strip says "not live, asking every 10 seconds".
3. **A row shows** time, first name and age, "for whom", kind, mode, "assisted by", new or returning, form filled or not. No reason of the visit in the list: somebody may look over the shoulder. The day picker of 12a stays; there is no search for patients.
4. **One address for the consult:** `/console/consults/{consult}/work`. The page has four parts: call (`kit/call/room`), patient, notes, prescription (WP-17's builder as a component). The plain pages of 16 and 17 lead here. The states: before (pre-brief, "start"), running, ended and not closed, closed (read only, "correct" by 17 and 9).
5. **Leaving the page never ends the call for the patient.** "End" is a button of the call. Closing goes through WP-17's `close` and nothing else. While anything is unsaved the browser asks before leaving.
6. **History has one reader,** `DoctorPortal\Actions\History\ReadPatientHistory(doctor, person, basis)`. Basis is one of two: the consult (`ConsultAccessResolver`, from booking until `access.consult_window_days` after closing) or an open emergency window. Papers that were only shared stay on WP-18's page. No basis = 404, the same as for somebody who does not exist. A person who is switched off answers nothing (`SwitchedOffPeople`).
7. **What it shows:** profile (age, sex, conditions, allergies), this form and voice note, medicines now, prescriptions that are signed, **signed** notes of older consults, papers of the vault that are not hidden from this doctor. Hidden ones are left out in the query, with no count and no sentence that something is missing (RL-02, plan-WP-18). Newest first, 20 each, cursor.
8. **Every opening writes one line in the access log** with the basis, before the answer leaves; one line for each opened paper as well. The patient sees it under "who opened my record".
9. **Notes (`consult_notes`).** Four fields, encrypted. Saved 2 seconds after the last key and when leaving, with an ETag. Two open tabs: the second gets `stale_write` with both texts next to each other, nothing is thrown away. They may be written while the call runs.
    - **They are locked when the doctor closes the consult**; the dialog says so. Signing is an UPDATE by the consult's own doctor in the transaction of WP-17's `close`, through a small contract `Prescriptions\Contracts\LockNotes` with an empty default, so that WP-17 does not need us. Empty notes: no row.
    - The office closing for a doctor locks nothing in the doctor's name: `closed_unsigned_at` stands and everybody reads "not signed by the doctor".
    - A correction after closing: version 2 with a reason, at once locked. The patient does not see the notes; the sentence for the export is WP-17's (its decision 17).
10. **Templates and favourites.** Kinds: prescription, advice, set of tests, note. "Save as template" from a prescription takes medicines, doses, advice, never the patient, never the diagnosis text. Taking one: rows go into the draft through `SaveDraft`; a medicine that is no longer active or is refused for this patient stands there in red and is not taken. At most 200 templates and 300 favourites for each doctor (technical limit). `use_count` orders the list. An empty list shows how to make the first one, no ready-made medical content.
11. **Phone width 360:** queue as cards; consult as four tabs with the call as a small picture on top; sign and chat without sideways scrolling. **Signed out by idle time:** a dialog over the page (DC-32), the text stays in the page's memory, never in the browser's store; the same login goes on, another login gets an empty page. During a call the idle clock is WP-16's decision 18.

## Decisions: the doctor cannot come (19b)

12. **One Action, three ways:** `Booking\Actions\DoctorOut\ActForDoctor(booking, cancel | pass | reschedule, reason, by, onceKey, version)`. Only before the start, only `confirmed`, only when the consult has not begun. After the start it is a no-show (12b) or a broken call (16).
13. **The time is taken out of the calendar first.** In the same transaction a leave for exactly this time is added (`AddScheduleException`, unless one covers it). Three things follow by themselves: the freed time is not sold again, `CannotCome` says yes, and if the rest does not work out the patient is in the way that exists since 12a (free move, all money back, office list). A doctor who only wants to see a patient at another time does the same: the old time is gone.
14. **Who may:** the doctor of the booking; the duty supervisor and the office. All with a reason (`booking.doctor_emergency.act`, letter R for each), written as `acted_by_user_id`, with `StillSignedIn` under the locks. The office never acts for a booking of its own side (as `OwnMoney`). The leave of 13 is then written in the name of the staff member, as WP-11 allows.
15. **Cancel:** `CancelBooking` with NEW `CancelBy::doctor(user, reason)`: reason word `doctor_unavailable`, everything back. No second place works out a debt.
16. **Pass.** The picker lists only doctors who are on the list, approved, not in leave, same speciality, a free slot with the same start and the same way (video or audio), not the patient's own login or side, with price and difference from the fee table of today. The same is asked again under the lock (`SlotDesk::hold`).
    - **Same or cheaper: at once.** Leave, row, task, notices, move, then `PassMoney::credit` when cheaper.
    - **Dearer: the patient decides.** The new time is held until the earlier of now + `pass.decision_minutes` and the start. The booking stays with the first doctor. `TellPatientsDoctorIsOutJob` keeps quiet while an offer is open, else the patient gets two messages that contradict each other.
    - The fee on the booking becomes the new one only when the move is done; `feeKind` of the booking stays (a follow-up pays the new doctor's follow-up price). Payment, form and number stay.
    - **The consent for the consult does not go along.** Its text says "a consult with this doctor" and "the doctor sees my health information" (`ConsentDocumentSeeder` l.56). So after a pass it is asked again: with the "yes" to a dearer doctor, else on the page that tells of the pass, at the latest on the way into the call. **Until then the new doctor sees time, first name and age, not form, voice note or history.** A consent given before `decided_at` of the last pass (or the pass itself) does not count; the same question is asked in one place, `Booking\Support\ConsentHolds`, by the form, the history and the gate of the call.
17. **The patient's answer** (WB-32): new doctor with name, BMDC number and picture; old price, new price, difference, wallet, time left. "Yes": wallet first, then pay now or later as a due (only when `offer()` allows it). "Pay now": the booking moves when the bank has confirmed. Too late at the bank: the difference goes back alone, the old booking stands (`too_late`, WP-13). "No" or no answer: the row ends as `declined` or `lapsed`, `PassMoney::lapse`, the held time is free, the patient is on 12a's page "your doctor cannot come": other time or all money back.
    - **The new doctor may come to the patient's side between the offer and the yes** (the care of the patient, the family, a second login). `NotTheirDoctor` is asked at the offer and again at each yes, before the bank page opens and when the money arrives, with the person held. One rule in one place: it also asks whoever pays and the logins of the same phone number, so it says no wherever `DoctorOfOwnSide` does. Then the offer ends as when its time runs out, a difference that was paid goes back in full, and nobody is told why.
    - Known limit, accepted 30 Dec 2026: an adult who joins the family in the very moment of the yes does not wait for it. The end is the same as "first the yes, then joined", which is allowed.
18. **Another time.** The doctor picks one of the own free times. The table does not know a proposal for this case (`patient_decision` must be `not_needed`), so the booking moves at once with the cause `doctor_moved`. The patient reads old and new time and three buttons: "fits me", "another time", "cancel, all money back". Does the new time clash with another consult of the person, it is refused. **`RefundRule`: after a move or pass by the doctor everything goes back until the new start,** and such a move never counts for the patient (12a counts only `patient`: true today). When the patient then moves by themselves to a time of their choice, the usual rule counts again.
19. **Each way, always, in the same transaction:** one care-call task (source = the intervention, due at once inside office hours, else at opening; late, so that the admins hear of it, after 15 minutes as a danger message), notices to the patient's side, the new doctor and the first doctor, an audit row without the words of the reason. The patient reads a fixed sentence, never the reason: it may be the doctor's own illness. After more than `doctor_emergency.tell_office_after` actions in 30 days the office gets one line; nobody is blocked (Default 3).

## Decisions: the duty desk (19c)

20. **Board DC-19.** Reader of 12b plus NEW channel `presence-duty-shifts.{shift}`: join only for a member of this **published and running** shift or its supervisor. Payload: ids and counts. A supervisor sees name, kind, wait, doctor (RL-08); a duty doctor sees counts and the own offer only (RL-07). Giving a patient to a doctor by hand is 12b's button. **A right that ends:** a channel asks only when somebody joins (Laravel docs), so each event carries nothing that needs a right, and the page is refused at its next question.
    - **Form and voice note for the supervisor and the medical lead** (`booking.intake.read`, letter R; plan-WP-12 decision 6 leaves the page to us): a reason of 20 letters, only a patient of the running shift, the medical lead any booking from the admin page; access log with the reason. Nothing else of the record.
21. **Call after a danger value:** `POST .../critical-alerts/{alert}/call`. In one transaction: lock the alert, make a booking of kind `alert_followup` with `KindProof::afterAlert`, price 0, doctor = who calls, confirm it, open the consult. Then the ring of WP-16. **It is free** (spec/05 l.317, FL-44): the zero price comes from the proof, not from the fee table; a consult the patient books alone afterwards costs the follow-up price as everybody's. A second tap gets the same consult. The patient ticks the consent on the ring screen before the talk. No answer: outcome `not_reached`, 18b escalates. Outcomes go through `RecordAlertOutcome`.
22. **Emergency access.** `OpenEmergencyAccess(user, context, reason)`: login with a **fresh second step**, role on this shift now, context (consult, line, alert, chat) belongs to this shift and is open: else 404. Window from the settings, no extension; a second one needs a new reason. Written before anything is shown: the row, an audit row, a notice to every admin and the medical lead. If the notice cannot be written nothing opens. Read only, no download, no print button. Hidden papers: Default 1.
23. **Review page AD-30:** list of accesses not looked at, with who, for whom, reason, what was opened (from the access log). Three answers and a note. Never by the opener. Late after `access.emergency_review_days`: red on the admin home and one notice a day. `needs_followup` opens an incident (26). The patient is told when the window has ended (`access.emergency_notify_patient`).
24. **Chats.** One inbox: mine and those of the shift. Claim = one UPDATE `WHERE status = 'waiting'`; the second doctor reads "Dr X has it". End of the shift, or the supervisor with a reason, gives it back. An answer carries name and BMDC number (the table demands it) and cannot be changed. Order by `sla_due_at`, late ones red. Reports after a consult stay on WP-17's page and are counted here. WP-21 sells the first chats; until then the page is quiet and says so.
25. **Own numbers** (DC-25): consults, length, wait, no-shows, stars when `reviews.ratings_enabled`. Table `doctor_daily_stats`, written at 01:30 by `DailyStatsJob` (this half here, `daily_metrics` in WP-24), always for the last 3 days anew (late closings), upsert. Today is counted live. Stars only from `reports.min_cell_size` (5) ratings on, or the doctor knows who gave which.
    - **31 Dec: replaced by plan 15 decision 37, a live average gives single stars away.** "My numbers" and the office page of the same numbers show the public number of plan 15 decision 38, from `reviews.min_to_show` on.
26. **Incident form** DC-20: kind, how bad, what happened (encrypted), the consult if one. NEW `Admin\Actions\Incidents\ReportIncident`, the first half of WP-24's log; WP-24 builds the rest on it. Same Action from the console and the admin panel.
27. **"Please correct my record"** (carried from WP-08): a request that touches a signed note or prescription of this doctor stands in the queue. The doctor answers with a correction (9, or WP-17's) or a no with a reason; the request itself stays WP-08's.

## Decisions: referral (12c)

28. **As written in plan-WP-12 decision 43,** nothing changed. Here only what the form adds: DC-28 is a sheet in the workspace, offered while `ServesConsult` says yes. The doctor picks a speciality or a doctor on the list (never themselves), writes the reason, sees "the patient decides". One open referral of a kind for each consult.
29. The patient reads who, whom, the reason, the text of the consent `referral_share`, and says yes or no. Yes leads to the time picker of 12a. The second doctor reads the reason in the pre-brief, only when the booking is confirmed. The first doctor sees only "said yes", "said no", "no answer", never what the second doctor writes.

## Settings (nothing of the business in the code)

Used: `pass.decision_minutes`, `dues.allowed`, `dues.max_open_taka`, `access.*`, `reviews.ratings_enabled`, `reports.min_cell_size`, `sessions.*`. **NEW:** `doctor_emergency.tell_office_after` (3), `referral.valid_days` (30, 12c), `doctor_chat.answer_hours` (24), `noshow.free_after_doctor_move` (yes, Default 2), limiters `rate_limits.consult_write` (120 a minute: saving while typing) and `rate_limits.emergency_access` (5 an hour). Each with words in both languages and its place on the settings page.

## Routes: who may call each one

Console: `auth, device-session, surface:console, idle`, then the right, then the policy for this one row. Everything not listed is refused. P = `/app/people/{person}`, the person's side by `PersonAccess`.

| Route | Right and scope | Limit | Log |
|---|---|---|---|
| GET `/console`, `/console/queue` | `doctor_portal.queue.read_own`, own | api | |
| GET `/console/consults/{consult}/work` | same, `ServesConsult` | api | access |
| GET `.../history`, `.../history/papers/{file}` (signed link, 5 min) | `doctor_portal.patient_history.read`, basis of 6 | api, `vault_files` | access, each |
| PUT `.../notes`, POST `.../notes/correct` | NEW `doctor_portal.notes.write` (DOC, DUT: S), doctor of the consult | `consult_write` | audit without words |
| GET, POST, PUT, DELETE `/console/templates`, `/console/favourites` | NEW `doctor_portal.templates.manage_own` (DOC, DUT: O) | api | |
| GET `/console/bookings/{booking}/pass-doctors` | `booking.doctor_emergency.act`, own booking | api | |
| POST `/console/bookings/{booking}/cannot-come` | same; idempotency key, ETag | `booking_write` | audit |
| GET, POST the same two under `/admin/bookings/{booking}` | same right, SUP (running shift) and OPS | `booking_write` | audit |
| GET P`/bookings/{booking}/new-doctor` | scope `bookings` | api | |
| POST P`.../new-doctor/accept` | scopes `bookings` and `payments`; idempotency key | `booking_write` | audit |
| POST P`.../new-doctor/decline`, P`.../new-time/ok` | scope `bookings` | `booking_write` | audit |
| GET `/console/duty/board` | member or supervisor of the running shift | api | |
| POST `/console/duty/bookings/{booking}/form`, `/admin/bookings/{booking}/form` | `booking.intake.read`, SUP own shift, ML; reason | api | access |
| POST `/console/critical-alerts/{alert}/call` | `vault.critical_alerts.acknowledge`, this shift | `booking_write` | audit |
| POST `/console/emergency-access` | `foundation.emergency_access.open`, own shift; second step | `emergency_access` | audit, access |
| GET `/admin/emergency-access`, POST `.../{access}/review` | `foundation.emergency_access.review`, not the opener | api | audit |
| GET `/console/chats`, POST `.../claim`, `.../reply`, `.../release` | `doctor_portal.chats.answer`, `doctor_portal.chat_cases.claim`; release also SUP with a reason | api, `consult_write` | access |
| GET `/console/performance`; `/admin/doctors/{doctor}/performance` | `doctor_portal.performance.read`; own; ML, ADM, APR all | api | |
| POST `/console/incidents` | `admin.incidents.report` | `booking_write` | audit |
| 12c routes | plan-WP-12 decision 43 | api | audit |

API twins under `/api/v1` for `pass-offer` and its decision (spec/05 l.334, 335) come with 19b; the rest of the API with WP-31.

## Pages and their states

| Page | States |
|---|---|
| DC-04 home with queue | loading, empty day, full, not live, not approved yet, leave today |
| DC-05/06/08 workspace | before, running, weak line, patient away, ended, unsaved, stale, closed, not my patient (404) |
| DC-13 history, emergency dialog | empty, full, window open with a clock, window over |
| DC-21 the doctor cannot come | choose, reason missing, nobody free (then cancel or another time), dearer: "waits for the patient until 14:10", done |
| PA-37 and WB-32 patient | cancelled, same price, cheaper, dearer with a clock, due not allowed, wallet covers all, time over, new time |
| DC-22, 14, 19, 16, 20, 25, 28, 31, 32, AD-30, PA-38 | empty, full, loading, error each; DC-19 also "no shift now"; DC-25 "too few ratings" |

Every state is a sample in the browser test, light and dark, 360 and 1440 wide, Bangla and English.

## Two at once

Lock order of plan-WP-12, one lock put in: **family and person, login, NEW calendar lock of the first doctor, slots by id, seat, booking, entry, consult, new rows, money, support task.** `AddScheduleException` takes the same calendar lock and then the slots of that doctor; a dead lock with somebody who holds a slot is thrown out by the database and started again. Everything in `DB::transaction(..., 3)`, read again inside.

| Who against whom | What happens |
|---|---|
| Doctor taps twice, answer lost | `once_key`: same answer, one task, one notice |
| Two doctors pass to the same free time | one `hold()` wins, the other reads "just taken" and a new list |
| Patient cancels while the doctor passes | both lock slot, then booking; the second reads the state and is refused politely |
| Patient says yes when the time runs out | both lock the booking; `pending` ends once (guard of the table) |
| Paying at the bank when the time runs out | WP-13 `too_late`: difference back alone |
| Held offer against `freeForgotten` | that job frees 5 minutes after the hold ends; `PassOfferLapseJob` runs each minute and ends the offer first. "Yes" always checks that the hold is still ours |
| Consult starts while an offer is open | the offer ends at the start at the latest; WP-16 is told to refuse a start while an offer is open |
| Two tabs with notes | ETag, both texts side by side |
| Closing while notes are saved | both lock the consult; a late save gets "closed", its text stays on the page to copy |
| Two duty doctors tap "call" on one alert | lock on the alert; the second sees who calls |
| Emergency window ends while a paper is open | the next question is 404; the page closes the paper by its own clock |
| The doctor's login is locked in the middle | `StillSignedIn` inside each write |

## Safety

- **Who:** deny by default; each row asked by policy; another doctor's consult is 404, also for the first doctor one second after a pass
- **What comes in:** reason 5 to 500 letters; notes 20,000 each field; no HTML anywhere; ids must be uuid; the doctor to pass to is checked again on the server
- **What must never be told:** an SMS says "your consult changed, open the app"; no illness, no kind of doctor; channel and log only ids; notes, reasons and chat words never in the audit, not even as a hash
- **Personal data map:** the open rows with owner WP-19 (`doctor_chats`, `doctor_chat_messages`, `emergency_accesses`) become `implemented`. Rows are added where missing: `consult_notes` and `booking_interventions` hang on the consult and the booking (export of an intervention: what happened and when, without the reason), `referrals` with 12c. **Erasing** a person follows the map: health records stay for their time. **The typed reason of an emergency goes at once** (decision of the lead, 30 Dec 2026, as for the words of the office in 12b, 13a and 13b): `booking_interventions.reason` becomes `(erased text)`; which way was taken, when and by whom stays. The guard of the table opens for this column alone, for this person alone, and nothing else in the row may change with it. While a deletion waits, for a complaint for example, the words wait with it. A doctor who leaves keeps name and number on signed notes and answers; templates and favourites are deleted

## When we grow

| | 10 times | 100 times |
|---|---|---|
| Queue page | fine: one doctor's day is at most some 40 rows | fine, same reason |
| Asking every 10 seconds without a live channel | 200 doctors = 20 questions a second: fine | 2,000 doctors: raise the seconds in the kit |
| Presence channel | one for each shift | several shifts at once have their own channels already |
| History | 20 rows a page | the index by person carries it |
| `DailyStatsJob` | seconds | goes doctor by doctor in pieces; own queue |

## Order of work and who has which files

1. **19b first,** as soon as 13b and 15b are on `main`. Lead: 019005, 019010, `ActForDoctor` with the races red first, `RefundRule`, `CancelBy::doctor`, lapse job. Then **D** doctor's pages (`pages/console/bookings`, admin twin, picker), **E** patient's pages (`pages/patient/bookings/{new-doctor,new-time}`, API twin). Databases `dorodi_test_wp19b`, `_d`, `_e`, `_race`
2. **19a.** Lead: 019015, contracts, types, the empty workspace, permission keys, settings. Then at the same time: **A** queue and home (`DoctorPortal/Actions/Queue`, `pages/console/home`, `queue`), **B** history (`Actions/History`, `pages/console/work/patient`), **C** notes (`Actions/Notes`, `pages/console/work/notes`), **F** templates and favourites (`Actions/Templates`, `pages/console/templates`). F can start before 17a: only "take it" waits for `SaveDraft`. The lead joins the page. Databases `dorodi_test_wp19a_a` to `_f`
3. **12c** beside 19a, one builder: files as plan-WP-12 decision 43, plus `pages/console/work/referral`. Database `dorodi_test_wp12c`
4. **19c.** Lead: 019020 to 019030, channel, `OpenEmergencyAccess` with its policy red first. Then **G** board, form with a reason, alert call; **H** emergency access and review; **I** chats and corrections; **J** numbers and incident form

**If the date is near, these may follow later in the same package, in this order:** own numbers (a "should"), incident form, chats (nobody can buy one before WP-21), board (12b's plain list works). **Never cut:** 19b, workspace, history, notes, templates, phone width.

## Proof

| What | How |
|---|---|
| Three actions: patient told, task there, money right, new doctor sees it | `tests/Feature/Booking/DoctorOut`: each way with same, cheaper, dearer; wallet, due, paid now, too late |
| The first doctor's time is not on sale after a pass or cancel | one test that looks for it in the public finder |
| Who sees what | matrix test: every role x every route; other doctor, former doctor, off shift, other shift: 404 |
| Hidden paper in no byte of the answer | history and emergency access, searched as WP-17 does |
| Races of the table above | `DoctorOut`, `Notes`, `AlertCall`: two real connections, at least 200 turns each |
| Emergency access: no reason, off shift, notice fails, own review | refused, nothing shown |
| Closing without signature or "no prescription" | refused (WP-17's test runs again through our page) |
| Full way | browser: form, call with practice video, notes, template, sign; and a pass to a dearer doctor with the stand-in of the bank; phone 360 |
| Speed | queue under 200 ms with 500 bookings a day; history under 300 ms with 200 older consults; no N+1 |

Local gate of the repo, nothing on GitHub. After each part a verifier who did not build it.

## Spec changes this plan carries

CR-19-01 a doctor's new time is a move with a way out, not a proposal (spec/04 FL-25 3b). CR-19-02 the doctor's emergency takes the time out of the calendar. CR-19-03 two new rights, four new settings, two limiters. CR-19-04 emergency access also tells the medical lead. CR-19-05 "the reviewer is not the opener" stands in the database. CR-19-06 19b before WP-16 (build-readiness has WP-19 behind 16 and 17).

## What others must know

- **WP-16:** the start of a call asks `ConsentHolds` and refuses while an offer of a pass is open. **WP-17:** calls `LockNotes` inside `close`; an empty default until 19a
- **WP-12a, changed by us:** `TellPatientsDoctorIsOutJob` keeps quiet while an offer is open; `RefundRule` reads the two new causes; `CancelBy::doctor`; `BookingAccess::doctorMayRead` asks `ConsentHolds`
- **WP-20, 21:** places in the workspace and the inbox stand there closed. **WP-24:** builds the incident log on `ReportIncident`, `daily_metrics` beside `DailyStatsJob`. **WP-31:** the same Actions behind `/api/v1`

## Defaults taken (accepted in advance; each can be changed later without a rebuild)

1. **Emergency access and hidden papers.** A patient has hidden a paper from doctors. A doctor on duty opens the record in an emergency. **Default: the paper is not shown, and nothing says that something is hidden.** Before real patients a lawyer and the medical lead confirm this; the other way would be a sentence "some papers are hidden". (This one is a line of code with a test, not a setting.)
2. **The doctor moved the time and the patient does not come.** Perhaps they never read the message. **Default: all money back, unless they tapped "fits me".** From that tap on the usual no-show rule counts. Setting `noshow.free_after_doctor_move`.
3. **A doctor who often cannot come.** **Default: after more than 3 times in 30 days the office gets a line; the computer blocks nobody.** Setting `doctor_emergency.tell_office_after`.

Decided from the documents: difference of price (CR-08); same time and field only (RT-26); the call after a danger value is free (FL-44); who may open in an emergency (RT-04); who sees the queue (RL-07, 08).

## Not checked

No test of this plan ran. Checked by reading at a75825170: the names in "What stands today" but those of WP-12b, 13b, 13c, 15b, 16, 17, 18b, which are plans or half built; their doors may be named differently when they land. Tried: the SQL above, one session only, on two schemas (before 13a, and with the money tables of 13a and 13b); on the newer one also the new indexes on `slots`, `emergency_accesses` and `critical_alerts` were made without an error (not the one on `booking_interventions`).

## Attack on this plan (own review, folded in)

| # | How it breaks | How bad | Folded where |
|---|---|---|---|
| A1 | The doctor falls ill and cancels; the freed time is sold to the next patient a second later | HIGH | 13: leave first; the mark was tried on the database |
| A2 | Dearer offer open, and the 12a job tells the patient "your doctor cannot come, choose": two messages against each other | HIGH | 16: the job keeps quiet |
| A3 | After a pass the first doctor still reads the record | HIGH | access asks `consults.doctor_id` of now; 404 test for the former doctor |
| A4 | The intervention is written after the move: the guard refuses and every pass fails | HIGH | order fixed by the trial |
| A5 | The patient cancels after the doctor's move and gets half, because the start is near | HIGH | 18: everything back until the new start |
| A6 | The patient never saw the new time, does not come, and pays | HIGH | Default 2, `agreed_at` |
| A7 | Emergency access as a convenient way around consent | HIGH | 22: shift, open case, second step, admin told first, no extension, review by another person |
| A8 | The notice to the admins fails, the record is open and nobody knows | HIGH | 22: no notice, no access, same transaction |
| A9 | The doctor's reason ("my cancer treatment") is shown to the patient or stands in the audit | MED | 19: fixed sentence, no words in the audit |
| A10 | A template saved from a patient carries the diagnosis to the next patient | MED | 10: only medicine, dose, advice |
| A11 | A template with a medicine that is dangerous for this patient is taken in one tap | HIGH | 10: `SaveDraft` checks every line, refused ones are not taken |
| A12 | The office closes a consult and unsigned notes look like signed ones | MED | 9: `closed_unsigned_at` |
| A13 | A doctor or the office passes a patient of the own family, or to themselves | MED | 14, 16: own side is left out |
| A14 | A supervisor leaves the shift and the page still gets events | LOW | 20: ids only, the next question is refused |
| A15 | Stars with one rating tell the doctor who it was | MED | 25: from 5 on |
| A16 | The free call after a danger value is used to give friends free consults | MED | 21: needs an open alert of this shift, one booking for each alert, audit |
| A17 | The pass list reads all open slots of the country | MED | new index `slots_open_at_index` |
| A18 | A doctor is out for a week: 100 patients, one picker each | MED | leave for the days (WP-11) puts all on 12a's way at once; a pass stays one by one, because each patient's price differs |
| A19 | "Hidden papers: 2" tells the doctor (perhaps the husband) that there is something | HIGH | 7 and Default 1: no count, no sentence |
| A20 | Danger value, patient does not answer, doctor closes the alert as "called" | HIGH | 019025: `called_in_app` needs the booking; `not_reached` escalates |
| A21 | The consent names "this doctor", and after a pass a stranger reads the form | HIGH | 16: asked again, nothing to read before |
| A22 | A caregiver who may book but not pay accepts a dearer doctor as a due | MED | route needs both scopes |

## Gate

- [x] The owner's word: accepted in advance with the defaults, 29 Dec 2026
- [ ] Main has read this plan; four pull requests, 19b before 16
- [ ] Before real patients: a lawyer reads `referral_share` and Default 1; the medical lead signs the danger list (WP-18)
