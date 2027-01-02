# Verify: WP-19 The working place of the doctor

- Change folder: `sdlc/0001-health-app-build/`. Reads plan-WP-19.md.
- This file holds part 19a. 19b (cancel, pass, reschedule) and 19c (duty board, danger value, emergency access, incident form) add their own blocks.
- Date: 31 Dec 2026. Branches `wp/19a-workspace` (main a12fa727c merged in) and `wp/19d-referral` (on wp/join-9 f9e4427b2). Where a check ran stands beside it.

## What 19a holds

| Part | Address |
|---|---|
| The workspace: call, patient, notes, prescription | `/console/consults/{consult}/work` |
| Notes that save themselves, are signed with the consult and are corrected with a reason | `.../notes` |
| The record of the patient: profile, medicines now, earlier prescriptions, notes, papers | `.../history` |
| Today, and what is not finished | `/console` |
| Templates and favourites | `/console/templates`, `/console/favourites` |
| Send the patient on, or to a second opinion (DC-28, FR-BKG-09) | a sheet in the workspace, `.../referral` |
| Chats | `/console/chats` |
| The own numbers, and those of a doctor for the office | `/console/performance`, `/admin/doctors/{doctor}/performance` |
| What a doctor left open, for a supervisor ("close for the doctor") | `/console/office/unfinished` |
| The chats with a doctor in "my data" | section `doctors.chats` |

## Where it differs from the plan

- **Audit of notes:** a line at the first save, at the signing and at a correction, and not at every automatic save (every two seconds while a doctor types).
- **A template with a medicine this patient must not get:** the line comes into the draft with its stop, and the prescription cannot be signed with it. A medicine that left the list is not taken and is named.
- **Referral:** the button stands only where `ProposeReferral` would not refuse: the call is over, the doctor serves the consult and is not of the patient's own side. A kind that still waits is not offered. The list offers only specialities where the patient finds a doctor.
- **Before the yes of the patient** (after a pass) the workspace, the call page and the list of bookings show first name and age by one rule, `PersonNames::first()`. The call page showed the full name before.
- **Home page:** no block of its own for follow-ups; the label of the visit says it.
- **Own side:** a consult of the supervisor's own side is not in the list of open consults, not only without its button. A line without a button would tell that somebody of the family saw a doctor.
- **Money in the numbers:** counted and stored for the reports, shown on no page of the doctor (plan-WP-13 decision 37).
- **A chat after a consult about a report** (`report_followup`) is not in this inbox; it has the page of WP-17b.

## Open

- Nobody can buy a chat before WP-21. The page of the patient, the notice of an answer (`DoctorChatAnswered`) and a sound for a new chat come with it.

## Checks

| What | Where, on which commit | Result |
|---|---|---|
| PHP: portal, Core, Booking, Foundation, Prescriptions, Calls, Vault, Architecture | GitHub, c689fb52e | 5,705 passed, 6 failed |
| PHP: Schema, Accounts, Doctors | GitHub, c689fb52e | 9,746 passed, 2 failed |
| All page tests, build, Pint | GitHub, 9ae67ec70 | 7,371 passed, 1 failed; no lint warning |
| PHP: Booking, portal with its race tests, Calls, Foundation, Core, `ExportTest`, Architecture | GitHub, 9ae67ec70 | 4,444 passed, 1 failed |
| The form DC-28 without its code | GitHub, 8d8b86058 | red, as it must be: 6 PHP tests, 2 page test files |
| Workspace in a real browser: phone and desktop, bn and en, light and night | developer PC, 2bb522850 | 20 passed |
| The other pages of the doctor in a real browser | developer PC, 64fecfcd7 | 50 passed |
| The workspace and its open sheets (DC-28, templates, an older paper) in a real browser | developer PC, wp/join-10 | 40 passed; before the repair 20 failed |

What the failures were:

- `NumbersTest` (4), `ExportTest`, `RecoveryCodeNoticeKeptTest`: faults of 19a, repaired, green in the later run.
- `SettingsReadInCodeTest`: the list changed when 15c joined; green in the later run.
- `ErasureAndSendingTest`: rows that another test had left in the same database. Main has a repair for that (af928bcc0), which c689fb52e did not hold. Not run again here.
- `app-pages.test.ts` (a page of 15c) and `DutyApiTest` (doors of 18b): repaired in wp/join-9 2756a920b.
- Larastan, one type in `ReferralOffer`: repaired in 2bb522850; the code checks and the tests of the referrals are green on e778c02d3 (GitHub).
- `sheets.browser.test.tsx` (20): in the three sheets of the workspace every field touched the edge of the sheet. Found when the open form was looked at for the first time; repaired in wp/join-10.

Not checked: anything with a real patient, doctor or phone.

# Part 19c: the duty desk

Reads `plan-WP-19.md`, section "Proof". This document speaks of the rest of 19c, the duty desk (decisions 20 to 23, 26, 27), on the branch `wp/19c-duty`, 31 Dec 2026. PHP ran in one-off containers on a copy of the branch, on test databases of its own, and on the machines of the trial. Output files: `H:/WORK/AZMION/wp08-scratch/out/w19c-*.txt`.

## What was built, and which test speaks for it

| Decision | Proof |
|---|---|
| 21 Call after a danger value | `Vault/AlertCallTest`, `Schema/Concurrency/Wp19AlertCallRaceTest` |
| 22 Emergency access | `DoctorPortal/EmergencyAccessTest`, `DoctorPortal/EmergencyRoutesTest` |
| 23 Review, late reviews, the patient's side is told | `Admin/EmergencyReviewTest` |
| 22, 23 two presses, two readers, two runs of the job at once | `Schema/Concurrency/Wp19EmergencyRaceTest`, two connections that commit, READ COMMITTED and REPEATABLE READ |
| 20 Board of the shift, its live line, the form with a written reason | `Booking/Duty/BoardTest`, `Booking/BookingDoorsTest` |
| 26 Something went wrong | `Admin/ReportIncidentTest`, `Admin/IncidentFormTest` |
| 27 Please correct my record | `Accounts/CorrectionByDoctorTest` |
| The pages, both languages, Light and Night, axe | 96 files, 1877 tests of the console, the queue, the incidents and the data requests |

## Every wall taken out once

`wp08-scratch/w19c/walls.sh <database> <group>` takes one protection out in the copy of the code, runs its test, and puts it back. Red is right.

| Group | Walls | Result |
|---|---|---|
| Opening | the right, the reason, the fresh second step, switched off, the own side (any login of the same phone), does not grow, the notice, nobody to tell, the opener is not "told", nor a login of the same phone, the audit row | 11 of 11 red |
| The window | of this login, of this patient, its end, its last second, an active login, the right taken away, an approved doctor, each look in the access log | 8 of 8 red |
| Review | the right, the note, the severity, never the own one, nor of a login of the same phone, once, only after the end, late ones without the own, the reading of the list, the audit row | 10 of 10 red |
| Incident | the right, whose consult, supervisor only, of this shift, the words, deleted data | 6 of 6 red |
| Board and form | supervisor only, of this shift, still in the line, the own side (shift and lead), medical lead only, the reading, the reason in the audit log, the voice note, the live line of this shift only | 10 of 10 red |
| Correction | whose request, an approved doctor, corrected first, since the request, given by operations, a correction only, of this patient, the doctor has left | 8 of 8 red |

In the first round eight of them stayed green, because a test was missing (six) or the wall stands twice (two, asked now at the step itself): the right to open for a doctor who sits on the shift, the opener without a phone number, the consult of another shift, a supervisor who sits as a duty doctor, the medical lead, the two of the correction step, the signed paper of another patient. Each has a test now. One wall is not taken out here: the second look at the shift and the place behind the lock (`OpenEmergencyAccess`), which only a race can show.

Two faults were found by the tests of this round and mended: the policy of the bookings asked for a class that was not imported (every page of a booking answered 500 on the branch), and the reviewer's own row in the list named the patient when another row had the same one.

## The last trial, on 880217c23 (main 16dc32022, wp/kept-words 5b3585db3 and wp/hidden-consult-items 9020757fe are in it)

| What | Run | Result |
|---|---|---|
| The whole folder Feature/Schema with its races | 53015328382 | 5793 passed |
| Unit, Architecture, Accounts, Foundation | 53015328546 | 6298 passed, 3 skipped |
| Booking, Calls, DoctorPortal, Admin, Support | 53023916797 | 3475 passed, 8 skipped |
| Vault, Sample, Prescriptions, AI, Web | 53023916718 | 3988 passed, 7 skipped |
| Core, Notify, Ui, the files directly in tests/Feature | 53012654268 | 2506 passed, 3 skipped |
| Style, static analysis, lint, types, all page tests | 53012614128 | green, 517 files |

The four yardsticks of the specification are green. Not run on this commit: Doctors, Education, Payments, Perks, Services, Health, Dev (they come with the full round). The walls were taken out before main was merged in, not again after it. No page was walked in a real browser.
