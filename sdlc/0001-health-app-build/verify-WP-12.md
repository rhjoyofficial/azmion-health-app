# Verify: WP-12 Booking and the queue

- Reads `plan-WP-12.md`. This is the part 12a (danger check, booking, form, consent, payment door, doctor and office pages); 12b and 12c add their own parts.
- Branch `wp/12a-booking`. PHP runs only in one-off containers on a copy of the branch, on test databases whose names begin with `dorodi_test_wp12a`.
- Output files are named without their folder: `H:/WORK/AZMION/wp08-scratch/out/<name>.txt`.

## Open before real patients

| What | Why it is open | Who closes it, and how one sees that it is closed |
|---|---|---|
| The voice recording in "my data" (decision 48) | On this branch `ExportBundle::addFile()` makes the whole export fail; the way that carries files is built in WP-18a (`addFile(section, fileId, name)` and `CarriedFiles`, branch `wp/18a-rights`). Until then the copy holds date and length of the recording and one sentence that says where it can be heard. | Whichever of WP-12a and WP-18a reaches `main` second. In one commit: the file goes in under a plain name without the name of a person; a test shows that the zip holds the recording, and that a recording removed by the patient, or after the years of the health record, is not in it; the interim sentence goes away. |
| `voice_notes.file_id` in the list of files in use | The clean-up of WP-18's vault deletes files that `Vault\Support\FilesPointedAt` does not name; without this row it could delete a recording. The class is on WP-18's branch only. | The same package as above, in the same pull request, with a test that the clean-up leaves the recording. |
| Words that were typed and not saved, when an idle session ends | The window warns two minutes before the end. After it "Sign in again" leaves the page, and what was typed is gone. Typing does not count as activity today, only a visit does. It is the window all pages share, so this package changes nothing. | The lead of the project, in a small package of its own after WP-12a and WP-23a are both on `main` (WP-23a brings `lib/page-activity.ts`, which knows when somebody typed): typing counts as activity, and the end of a session clears the history everywhere. A browser test types, waits and still has its words. |
| Words that were typed and not saved, when the cookies of the session are gone | A save is then refused with 419, and `app/Http/Errors/ErrorPages.php` turns that into a way back to the page. Nobody is signed in there, so the browser ends on the sign-in page, which takes the place of the form. The earlier pages are forgotten as they must be, but the words are gone. `steps-back.browser.test.tsx` does not show this: it plays a bare 419, which the browser gets only from an answer that is no page. | The same small package. A browser test sends the form, gets the way back and the sign-in page as the real server answers them, and still has its words. |
| The danger signs, the helplines and the questions of the form | Sample lists; they need the signature of the medical lead (plan, "Nothing clinical is live before these are signed"). | The medical lead |

## The threat model, and what proves each line of 12a

| # | Proven by |
|---|---|
| T1 somebody else's person | `BookingIdorTest`: 30 doors times a stranger, an ended caregiver, a caregiver without the scope, a relative who only reads, another doctor; the same bytes as for an id that does not exist, nothing written; a new route with an id turns it red. Office and console: `WhoMayLookTest`, `DoctorBookingsTest` |
| T2 one time, two patients | races R1, R2, R5 in `Wp12BookingRaceTest`, both isolation levels |
| T3 blocked days | `BookConsultTest` (unpaid and lapsed limits), race R3 |
| T4 a held time that never comes back | `ConfirmBookingTest` (the clean-up and its safety pass), race R4 |
| T5 a late payment | `ConfirmBookingTest`, races R4 to R6 |
| T6 a doctor who left the list | `BookConsultTest`, `MoveBookingTest` |
| T7 a lower price or kind | `BookConsultTest`, `BookingDoorsTest`, race R14 |
| T11 words about health in a log, a notice, a table | `BookingLogTest`, `BookingNoticesTest`, `BookingPrivacyTest` |
| T12 the danger list is down | `BookConsultTest`, `EmergencyPageTest` |
| T13 a hostile sound file | `VoiceNoteTest` |
| T14 a consent nobody gave | `BookingDoorsTest`, `BookingPartsTest` |
| T15 practice payment on the real website | `BookConsultTest` |
| T18 staff out of curiosity | `WhoMayLookTest`, `OfficeListTest`, `OfficeSearchLimitTest` |
| T19 "too many requests" in danger | `DangerCheckTest`, `DangerApiTest` |
| T20 a lost consult after a change by the office | `BookingRulesTest`, `DoctorIsOutJobTest`, `DoctorOutWiredTest` |
| T21 the form after a cancel | `DoctorBookingsTest`, `IntakeApiTest` |
| T22 a notice to somebody without access | `BookingRulesTest`, `BookingPrivacyTest`, `DoctorIsOutJobTest` |
| T8 to T10, T16, T17, T23 | belong to 12b |

## Findings of the reviews while it was built

| Finding | What could have happened | State |
|---|---|---|
| The danger check and the times hold back the answer "sign in again" (`use-booking-visit.ts`), and with it the order to clear the history of the browser | On a shared phone "Back" could show the page of the patient before | Repaired in 4f32789d: the earlier pages are forgotten when the answer is held back, and on 401 and 419. Red test first (30dbde9b), which presses "Back" in a real browser: `booking-find.browser.test.tsx` |
| A write that fails puts its values and the whole row into the log and into `failed_jobs` (older than this package, for every package) | The reason the office typed, a name, an answer in plain words in a log file | Repaired in edb7b058 (`Core/Logging/DatabaseErrorText`). `BookingLogTest` lets the form, the recording and the office cancel fail in the middle and reads the real log file and every table; red in `W12A-red-log2`, green in `W12A-log3` |
