# verify W11-1SF: R10 in the six migrations 011000 to 011050

Branch `wp/11-1s-fix`, from 37c8c0be. Red 8d2dfbcf (tests and two factories alone), code 9b5519d8 (the six migrations alone), index 72284405 (011050 alone; its red is IndexUseTest in `out/W11-1SF-green-A.txt`).

## Runs

| What | Output | Result |
|---|---|---|
| Red: Wp11SchemaTest + Wp11SampleDoctorsTest on the old migrations | `out/W11-1SF-red.txt` | 75 failed, 156 passed |
| Code: the same two + DoctorsSchemaTest + BookingSchemaTest, unpatched | `out/W11-1SF-try.txt` | 361 passed, 6 failed, all 6 in the two last files (below) |
| Neighbours part A (Doctors, Booking, Calls, DoctorPortal, Approval grants, Vault, Concurrency, FK coverage, IndexUse, SpecColumns, RowVersion, Conventions), patch laid on | `out/W11-1SF-green-A.txt` | 636 passed, 1 failed: IndexUseTest "first free duty doctor", caused by the key of F8, see "The index of the duty query" |
| Neighbours part B (Sample, StaffBmdc, ApplicantLanding, SettingScopeTargets, Payments, Prescriptions, Services, Support, both cross-key files), patch laid on | `out/W11-1SF-green-B.txt` | 773 passed |
| The first try of all neighbours in one run | `out/W11-1SF-green-timeout.txt` | cut off at 10 minutes, no result, repeated as A and B |
| Up, down, up; planted rows; stops; 100,000 slots | `out/W11-1SF-updown.txt` | sample data: 14 tables, 0 changed over two rounds; schema shape: 0 gone, 0 new, up and down; every stop names its rows; 011030 with 100,000 slots 18.2 s (reviewer 15.9 s before), 79 MB; again after VACUUM FULL 32.9 s, 79 MB |
| Mutants, one at a time on a copy | `out/W11-1SF-mutants-1.txt`, `-57.txt` | 86: 85 caught; 57 survived the committed tests and is caught with `out/W11-1SF-own-test.patch`. A first run is void: its copy was not green before any mutant |
| Up, down, up again after 72284405 | `out/W11-1SF-updown-2.txt` | the same: 0 rows changed, 0 gone, 0 new, the same stops |
| 011050 with the new index | `out/W11-1SF-index.txt` | 333 passed (IndexUse, FK coverage, Conventions, SpecColumns, Wp11Schema) |
| Pint, Larastan, Architecture | `out/W11-1SF-static.txt` | clean, no errors, 48 passed |

## Where each point is built, and its case in Wp11SchemaTest

| Point | Built | Case |
|---|---|---|
| F1 | six-column key from the offer to the fee, one offer per fee, a withdrawal only while the fee is ahead | "only the fee it made" (6), "one fee to one offer", "withdrawn once it has started" |
| F2 | five-column key of the thread, maker <> answerer | "keeps a thread with", "answered by another user" (3), "taken back by the one who made it" |
| F3 | the release clears booking_id and hold_expires_at and reads OLD.release_to; a free slot names no booking | "is clean when it is let go" (3), "by the mark that stood there", "names a booking only while it is taken" (3), stop |
| F4 | WP-03's check also at publish and at un-cancel; release inside a live shift ends blocked; the window guard fires on doctor and times too | "not published over a time" (2), "does not come back from cancelled", "lets a patient go" (2), "not moved into a live shift" |
| F5 | the seat trigger writes the duty_shifts row first | "never pass side by side" (2 levels) |
| F6 | CHECK on the number | "only a number it can compare" (5), "ways a real number is written" (4), stop |
| F7 | code and row of a document type fixed | "keeps every type and its code" |
| F8 | two-column key of the seat, two CHECKs | "a seat of its own shift", "only after the yes" |
| F9 | booking, block, primary, in this order | "speciality of its booking" |
| F10 | nothing in the schema, E1's rule | "changes the supervisor who was on duty by a second seat" |
| L1 | no TRUNCATE of doctor_credentials (the architecture test is 1K-b's) | "refuses TRUNCATE, which" |
| L2 | two pair CHECKs | "recovery mark" (2) |
| L3 | doctors_erased_guard | "freezes a tombstone" |
| L4 | CHECK applied has submitted_at; old rows get created_at | "day of an application", "day its row was made" |
| L5 | four word lists | "words of the two status lists" (4) |
| L6 | four CHECKs, four stops (rings, swapped pages, public bucket: group B) | "says who checked it", stops |
| L7 | registration keeps has_expiry, names not blank | "would loosen a rule" (3) |
| L8 | an open offer has no answer | "no answer while it is open" (3) |
| L9 | extra hours: 5-minute marks, whole consults, at most 24 hours, each mode once | "rules of a weekly block" |
| L10 | void is never taken; a taken slot is never deleted | "never taken once it is void", "not deleted while a patient" |
| L11 | published_by, cancelled_by, closed shift frozen | "values outside its rules" (2), "frozen once it is closed" |
| L12 | nothing: the index serves the foreign key (SchemaConventionsTest asks for it) | none |
| L13 | terminal line with the ids | "names in the terminal" and "says nothing" |
| L14 | rate from setting_changes, else the stored default | "by the settings that stand" |
| L15 | down() of 011030 stops at extra hours | stop on the way down |
| L16 | stops: two renewals, two blocks over one hour, 09:07, half a consult, 367 days | stops |
| L17 | key and index of slots.speciality_id after the backfill | measured below |
| page_count | smallint NULL, CHECK > 0 | "counts the sheets" |

## Proposals of fix.sql that were changed

- F7 of fix.sql (window guard) turned every held slot inside a live shift into `blocked`, also one that is MOVED there: the patient would have lost the time without a word. Now only a release ends blocked, a move is refused. Case "is not moved into a live shift of its doctor, free or held".
- L4: the report asks for a stop for old rows. submitted_at is a new column, so every old application would stop the migration. Old `applied` and `under_review` rows take created_at instead.
- L11: old published shifts take created_by as published_by, the only actor the older schema knows.
- L9: "at most 24 hours" is my reading of "schedule_templates has these rules"; the request rule in the plan says 366 days for every kind.

## Old test lines changed (red commit)

Confirmed by the brief: final.diff; `wp11SchemaOffer` (made_by = the doctor's login), `wp11SchemaAcceptedOffer` and the fee of two cases agree with the offer; the three document type cases (two became inserts, one expects the new message); made_by in Wp11SampleDoctorsTest.
Not named by the brief, in the piece's own test file or its factories, asked for by R10: `wp11SchemaOffer` takes the speciality of its thread (F2); `wp11SchemaDoctor` submitted_at for applied and rejected (L4); `wp11SchemaCredential` verified_by, verified_at, check_note (L6); `wp11SchemaShift` and the race fixture published_by, cancelled_by (L11); `wp11SchemaAllDown` returns the terminal (L13); `DoctorFactory::applied()` (L4); `DoctorCredentialFactory::verified()` (L6).

Not edited, a finding: 1 case of DoctorsSchemaTest (raw `applied` doctor with no submitted_at, L4) and 4 cases of BookingSchemaTest (5 runs; they write booking_id on an OPEN slot, F3). `out/W11-1SF-other-tests.patch` puts them right.

## The index of the duty query (72284405)

IndexUseTest "first free duty doctor (FR-BKG-03)" went red: the query asks NULLS FIRST, the WP-03 index keeps NULLS LAST, so its plan had to sort and only tied with the new key (id, duty_shift_id) of F8. 011050 now builds that index again, same name and columns, last_assigned_at NULLS FIRST; down() puts the WP-03 order back. Plan before and after, empty and with 40,000 seats: `out/W11-1SF-index.txt` (one row read, no sort). R10 does not ask for this, it is a consequence of F8.

## The survivor

57: with consults of 8 minutes a start at 09:02 and an end at 09:10 pass the end mark and the whole consults, so only the start mark refuses them, and no case said so. The guard is there; the missing line is `out/W11-1SF-own-test.patch` (the committed test is not edited).

## Not tested

- The stop "a free slot still names a booking" on planted data in the up/down script: the old guard of slots refused my planted row; the stop itself is proven by its case and its mutant.
- The other test files of the suite (whole gate), browser, any Action.
