# Verify: WP-19 The doctor's portal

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
