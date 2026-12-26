# Verify: WP-12 Booking and the queue

- Reads `plan-WP-12.md`. This is the part 12a (danger check, booking, form, consent, payment door, doctor and office pages); 12b and 12c add their own parts.
- Branch `wp/12a-booking`. PHP runs only in one-off containers on a copy of the branch, on test databases whose names begin with `dorodi_test_wp12a`.
- Output files are named without their folder: `H:/WORK/AZMION/wp08-scratch/out/<name>.txt`.

- Brought up to date on 26 Dec 2026. In this order: what is still open, the first tries, notes for the join, the one whole run, the load test, the speed package, where we depart from the plan, the threat model with its tests, the findings of the reviews.
- "The lead" is the lead of the project, who reads and joins the packages. "WP-18a" is the vault and the data rights, "WP-23a" the videos; both are built beside this package.
- Decisions with a number stand in `plan-WP-12.md`.

## Open before real patients

| What | Why it is open | Who closes it, and how one sees that it is closed |
|---|---|---|
| The voice recording in "my data" (decision 48) | On this branch `ExportBundle::addFile()` makes the whole export fail; the way that carries files is built in WP-18a (`addFile(section, fileId, name)` and `CarriedFiles`, branch `wp/18a-rights`). Until then the copy holds date and length of the recording and one sentence that says where it can be heard. | Whichever of WP-12a and WP-18a reaches `main` second. In one commit: the file goes in under a plain name without the name of a person; a test shows that the zip holds the recording, and that a recording removed by the patient, or after the years of the health record, is not in it; the interim sentence goes away. |
| `voice_notes.file_id` in the list of files in use | The clean-up of WP-18's vault deletes files that `Vault\Support\FilesPointedAt` does not name; without this row it could delete a recording. The class is on WP-18's branch only. | The same package as above, in the same pull request, with a test that the clean-up leaves the recording. |
| Words that were typed and not saved, when an idle session ends | The window warns two minutes before the end. After it "Sign in again" leaves the page, and what was typed is gone. Typing does not count as activity today, only a visit does. It is the window all pages share, so this package changes nothing. | The lead, in a small package of its own after WP-12a and WP-23a are both on `main` (WP-23a brings `lib/page-activity.ts`, which knows when somebody typed): typing counts as activity, and the end of a session clears the history everywhere. A browser test types, waits and still has its words. |
| Words that were typed and not saved, when the cookies of the session are gone | A save is then refused with 419, and `app/Http/Errors/ErrorPages.php` turns that into a way back to the page. Nobody is signed in there, so the browser ends on the sign-in page, which takes the place of the form. The earlier pages are forgotten as they must be, but the words are gone. `steps-back.browser.test.tsx` does not show this: it plays a bare 419, which the browser gets only from an answer that is no page. | The same small package. A browser test sends the form, gets the way back and the sign-in page as the real server answers them, and still has its words. |
| Old error texts on a server that ran before these repairs | Rows of `failed_jobs`, Horizon's failed list and log files of the app and of PostgreSQL keep what they have | Whoever sets up the real website, before the first patient: empty `failed_jobs`, Horizon's failed list and the old log files once |
| An error about a value itself (SQLSTATE class 22) | PostgreSQL names the value in the first line, with terse as well: `invalid input syntax for type integer: "..."`. Our own texts cut it off, the log of the database server does not. The app checks what it is given before it writes, so it takes a fault of ours | Stays open, known. Who reads the log of the database server is part of the set-up of the real website |
| "Back" while nobody asks the server | One rule for the whole app forgets the earlier pages as soon as an answer says that the session is over (`lib/forget-history.ts`, 81923723). As long as no request is made after the end, "Back" still shows them, every page of the app and not only these | The lead |
| The price of `report_followup` on the fees page | Nobody can book this kind any more (decision 19, changed on 26 Dec): a report after a consult is sent free and answered in writing. The page still offers its price, which nothing reads | WP-17, together with the free answer to a report |
| The sentence under the title of an admin page at 360 px | Older than this package: `kit/layouts/admin-page.tsx` presses it into about 60 px beside two buttons, one word per line. Seen on the brand page (`W12A-brandline.png`), and every admin page with a sentence and buttons has it | The lead, once for all admin pages with new pictures, in the small package after booking and videos |
| A booking and a danger check, with the signs that were ticked, after the years of the health record | The form and the recording go every night at 04:25 (`PurgeIntakeAfterYearsJob`); decision 48 keeps the booking and says nothing of an end for the check. A ticked sign is a word about health and has no last day | A decision of the owner before real patients; then one more table in the same job, with its test |
| Notices to real staff about sample bookings | `sample:reset` takes the bookings and leaves the notices the office got about them. On a computer for trying out only: the sample data exists nowhere else | Known, stays |
| The danger signs, the helplines and the questions of the form | Sample lists; they need the signature of the medical lead (plan, "Nothing clinical is live before these are signed"). | The medical lead |

| The database's own log on the real website | The same three settings on another machine. Without them `/health` answers 503 | Whoever sets up the real website |
| A walk through the pages by hand, 360 px wide | The browser tests open every page alone; nobody has walked the whole way yet | Somebody who built nothing here |
| Recording on Firefox, on an iPhone and on Android | Never tried (see the next part). A kind of sound the server does not know is refused with "write it instead" | A person with the phones, before the first patient |
| Headers of the pages | When the website gets strict headers they must allow `microphone=(self)` and `media-src 'self' blob:`, or recording and listening stop | WP-25 |
| The text of the consent for a consult | Seeded with "draft" in the text | A lawyer (plan, "Gate") |
| The new Bangla | Written here, not read by a native reader | A person |

## The first tries (step 0 of the plan)

- **Sound (decision 24).** Measured on 25 Dec with the real browsers, files in `H:/WORK/AZMION/wp08-scratch/sound/`: Chrome 159 and Edge 159 on Windows record MP4 (AAC or Opus) and WebM, no OGG. The MP4 begins with the brand `isom`, which `ContentType::M4A_BRANDS` knows, so no new type was needed. The files come in pieces and their header does not tell the true length; `SoundLength` therefore adds up the pieces.
- **The live connection and a job every 5 seconds** belong to the queue: 12b tries them.

## Notes for the join with main

- `lib/forget-history.test.ts` allows one `clearHistory` in the whole app and no `fetch()` that skips `noteAnswer(response)`. The vault (`wp/18a-join`) and the videos (`wp/23a-*`) have calls of their own: the package that reaches `main` second sees this test red and puts `noteAnswer` into them.
- The repair of the error text is a branch of its own, `wp/core-error-text`, from `main`; the vault takes the same commits. A module that writes an exception into a log, a table or a notice uses `ErrorText::message()`.
- `tests/Architecture/JobsAreStartedTest.php`: every class that is `ShouldQueue` stands in `routes/console.php` or is dispatched somewhere under `app/`. The jobs of the vault and of the videos meet this rule for the first time when the packages come together. It found one forgotten job, `PurgeIntakeAfterYearsJob` (`W12A-red-years`).
- A package that adds a row to `person-data-map.php` runs `OwnAccountMoveTest` and `tests/Architecture` too. A column of words is passed over only beside a `person_id` of the same table that is asked; before that repair `bookings.cancel_reason` stopped every young person from taking over their own record.
- This branch stands on the doctors (WP-11), which are not on `main` yet. WP-11 goes first.
- The website's links to "book this doctor" (`SiteLinks`, route `app.book.doctor`) are not on this branch. The route is here; `SiteLinksTest` is changed when both meet.
- `sample:reset`: a consent to a consult (`consent_records` with a `consult_id`) of a sample PERSON may be deleted while `dorodi.sample_reset` is on (migration 2026_12_24_012030, function `consent_records_guard`, used by this one trigger only). No UPDATE, no TRUNCATE, no consent without a consult, no consent of a real person, also not to a sample doctor. `ConsentSampleDoorTest`.
- Two classes say "an approved doctor": `Vault/Support/ApprovedDoctor` (`wp/18a-join`) and `Doctors/Support/ApprovedDoctor` (here, with `ids()` for lists, and an erased row is nobody). At the join the vault uses the one of Doctors and its own goes.

## The one whole run, 26 Dec 2026

Started at 12:10 on 86b6dc2d, in independent parts, logs `W12A-w-*`. The repairs it asked for are in the same branch; each repaired file ran again on its own. Nothing that decides what the app does changed after the start, except one list of pages (below).

| Part | Result | Log |
|---|---|---|
| PHP, 672 test files: every file of `tests/` but the load test | 14,126 passed, 0 failed, 3 skipped | `p01`, `p02`, `r01` to `r38`, `s1` to `s4` |
| Unit tests of the pages, 314 files | 3,796 passed | `u1` to `u8` |
| Browser tests, 43 files | 1,305 passed | `b00` to `b04`, `b03-00`, `b03-01` |
| Weight of the first page of a patient | 1 passed: under the ceiling of 680,000 bytes | `weight` |
| Build of the pages | exit 0 | `build` |
| Larastan, types, lint, format | no error | `stan`, `types` |
| Sample data | in the PHP number: `tests/Feature/Sample`, `BookingSampleTest` | `r21`, `r37` and others |

The three skipped tests are older than this package: "it erases nobody with the map of today", three cases, one file. They belong to the time when the data map still had a gap in it and skip themselves since ("the person sections are built").

Files that ran a second time, and why:

| File | Why | The second time |
|---|---|---|
| `ReconcileSlotsTest` | red: the test lowered the number of days first and then held a time beyond it, so nothing was held | a56140ad, test only; 66 passed |
| `AccountsEraseRaceTest` | red: a person with a live, unpaid booking is not deleted since 1aee7e18, and the test had made one | b46f7d3b, test only; 34 passed |
| `Wp11RaceTest` | red: the helper of the test did not see the 40001 behind a `DeadlockException` | 5a349f3b, test only; 37 passed |
| `RecoveryCodeNoticeKeptTest` | red, **a fault of the app**: the 11 pages of booking draw the banner of a sign-in with a recovery code, but the server did not know that and never sent the number | 502ee81f, code only; 11 passed |
| `IndexUseTest` | red once, one of 101 cases ("current state of each consent"). On an empty table whose indexes still have pages every index costs the planner the same, and a race test before it had left the table so. The index of the app is right | made red on purpose in 5 of 63 states (`W12A-probe2`); the repaired test 0 of 63, and the file three times 101 passed (`W12A-probe3`) |
| `SecondStepLimitTest`, `ApiErrorContractTest`, `RuleSetServiceTest`, `RouteCoverageTest`, `DoctorsSampleTest`, `AccountsD2RaceTest` | cut off by the ten minutes a run may take, no red | passed |
| The 8 browser files of part `b03` | cut off by the ten minutes, 280 of 302 passed, no red | 307 passed |

The three red tests had been wrong since the first days of this package. They were not in the smaller runs before, because those runs named the files of booking and not every file that uses `CalendarFixtures` or `BookingFactory`. A throw-away copy then wrote down every `CalendarFixtures::hold()` that takes nothing: only the four race tests that expect it (`W12A-hold-1` to `-3`).

## The load test of WP-12a: the rule holds, the time was MISSED

50 patients want 10 times in the same moment, each a process of its own (`BookingLoadTest`, run by hand on this PC, 12 processors). The plan asks: the slowest 5 % within 300 ms. The product asks (NFR-03): API 95 % under 500 ms.

| Run, 26 Dec | The PC just before | Half | 95 % | Slowest | Ten booked, forty refused |
|---|---|---|---|---|---|
| 14:25, no other test, two people in browsers (`W12A-load`). Each process booked for the first time | 11 to 43 % busy | 406 ms | **432 ms** | 434 ms | yes |
| 14:50, the same, but each process had booked once before (01817e8c, `W12A-load2`). The last patient began 133 ms after the bell, so the PC was not free enough for this run to count | 42 to 62 % busy | 504 ms | **560 ms** | 600 ms | yes |
| A try of the changed test beside other work (`W12A-loadtry`). All began within 8 ms | not looked at | 405 ms | **438 ms** | 446 ms | yes |
| 14:54, the same again, because 14:50 did not count. All began within 13 ms (`W12A-load3`). **This is the number that counts** | 11 to 24 % busy | 281 ms | **348 ms** | 349 ms | yes |

- **The rule holds in every run:** never an eleventh booking.
- **The 300 ms of the plan were missed in every run of WP-12a.** The limit stayed; the speed package below holds it in eight of nine runs. It runs by hand and is not part of the daily run.
- The 500 ms of the product (NFR-03) are held in three runs and missed in the one on the busiest PC.
- It is not a lock but the processor. Each patient with a time of their own: 1 patient 64 ms, 12 patients 107, 25 patients 241, 50 patients 696. 50 patients on one single time: 309 ms. The losers wait about 40 ms for the winner.

## The speed package (branch `wp/core-settings-speed`, merged after WP-12a)

One booking asks **32 statements instead of 62**, and the load test is inside its limit of 300 ms in eight of nine runs; before it was so in one of six. Design: `SPEED-DESIGN.md` of the lead's scratch folder; the words that matter stand in the classes.

Everything below: the same PC, 26 Dec, `quiet.sh` (no other test runs), ten booked and forty refused in every run. The local copies of the app for trying out kept running, and they make the PC more or less busy.

| Version | When, log | Half | 95 % | Slowest |
|---|---|---|---|---|
| Before (WP-12a), 62 statements | 16:44, three runs (`SPEED-loadold`) | 221, 247, 263 ms | **315, 341, 362 ms** | 318, 342, 367 ms |
| Before the review, 30 statements | 16:40, three runs (`SPEED-load1`) | 166, 114, 157 ms | 254, 183, 192 ms | 262, 191, 195 ms |
| **Now, 32 statements** | 18:30, three runs (`SPEED-load2`) | 222, 164, 149 ms | 295, 236, 219 ms | 304, 238, 224 ms |
| **Now, 32 statements** | 18:36, three runs, the PC 29 to 43 % busy before (`SPEED-load3`) | 209, 308, 205 ms | 237, **390**, 287 ms | 238, 396, 291 ms |

One run of the six was over the limit. To see whether the two statements more or the PC is the cause, the three versions ran in turn in one window, three rounds (18:43, `SPEED-loadmix`), 95 %:

| Round | Now, 32 | 30 | Before, 62 |
|---|---|---|---|
| 1 | 276 ms | **306 ms** | **341 ms** |
| 2 | 235 ms | 245 ms | **437 ms** |
| 3 | 259 ms | 226 ms | 299 ms |

So the two statements cannot be told from the noise of the PC, the package can: it is faster in every round. How near the limit is on the real server only a run there can say.

One booking alone, warm, in a slot beside other work, two series of 40 (`SPEED-old1`, `-2`, `-new1`, `-2`): 62 statements 47 and 42 ms, 30 statements 22 and 32 ms. Not measured again with 32.

What was changed:

- **Settings:** a reading is one statement (it was two), in the whole app. `SettingsService::readAhead()` reads all the keys an Action names in one statement and remembers them for that transaction only (`TransactionSettings`). Decision 5b of plan-WP-09 stays: inside a transaction nothing comes from the shared cache and nothing goes into it. The booking names its keys twice, each time after the wait for a lock. The share of the platform is still read with `fresh()`, because it is money.
- **Who may act for a person (`PersonAccess`):** who managed a REMOVED person is a statement of its own, asked only about a removed person. It was two thirds of the planning of a question that every page asks: 4.3 ms with it, 2.0 without. `PersonAccessSameAnswerTest` compares the old statement with the new one for 14 viewers, 17 people, every scope and four moments, and counts how often each answer came out.
- **Left as it is:** the booking is read once more after the commit. It brings the columns the database fills.

What is different now, on purpose: a value the office saves in the few milliseconds between the naming and its use counts from the next booking. What it saves while the booking waits for the slot still counts for what is read after the wait.

The new tests were tried against nine faults put in on purpose (the locked login, the condition "removed", who managed, each way the memory ends, the scope, the other person, a write): each one made at least one test red (`SPEED-mut`). That was on ecebd15c, before the review; the fault "the other person" belonged to `CurrentConsent`, which is gone.

`BookConsultStatementsTest` pins the 32, names the two that are asked twice with the reason, and says when the number may change. The whole PHP suite ran on ecebd15c, before the review: 677 files, 14,166 passed, 3 skipped (the same three as before), 0 failed (`SPEED-s-r00` to `-r47`).

**The independent review** (26 Dec, on 6909a114, by somebody who built nothing here): may be merged, nothing high, nothing medium, three low.

| Finding | What could have happened | What was done |
|---|---|---|
| The booking asked for the consent once, before the wait for the slot, and handed the answer on to the consult (`CurrentConsent`) | A sign-up text published during the wait makes the consent due, and the consult still said that the AI may listen. Nothing reads that value before WP-16 | `CurrentConsent` is gone. The consult asks for itself, after the wait, as in WP-12a: two statements more. `Wp12BookingWaitTest` publishes a text and saves settings while a booking waits; the text case was red before (`SPEED-red-r2`) |
| `PersonAccess`: whether the login is active came from the first statement, who managed from the second | A manager comes back into the family and the login is locked, both between the two statements: one yes that was never true. The same with an accepted deletion of the person | The second statement asks for everything a yes needs, these two as well: a yes is true at one moment. `PersonAccessBetweenTest` commits nine changes exactly between the two; four were red before |
| A `CurrentConsent` could be made for anybody with `unserialize()` | Nothing today; a later job could have carried one | Gone with the class |

After the repairs, on cfbb2049: every file about booking, access, consent, the settings and the rules of the code, with their races: 141 files, 2,782 passed, 0 failed, 0 skipped (`SPEED-s-f00` to `-f11`). Larastan and Pint without an error (`SPEED-stan4`, `SPEED-pint`). The whole suite did not run again.

**For later, not built:** `CancelBooking` and `MoveBooking` could name their settings ahead as the booking does. Read, not measured: they read few settings themselves (where a refund goes; how long a time is held and how far ahead one may book), because the other rules are frozen in the booking. So count their statements first; it may not be worth it.

## Where 12a departs from its plan

- **Missed at first, since the speed package held in eight of nine runs on this PC:** "the slowest 5 % stay under 300 ms" (order of work, step 1). See above.
- **Open:** the voice recording in "my data" and the other rows of "Open before real patients".
- **More than the plan says:** row versions on bookings and forms; the rule "money is given back only after somebody decided" as a CHECK; guards in the database for the history of a booking, the consent records and a published form; the danger list keeps the same answer for 60 seconds when it is sent twice; the change of the texts of errors in the log (Core).

## The threat model, and what proves each line of 12a

| # | Proven by |
|---|---|
| T1 somebody else's person | `BookingIdorTest`: 30 doors times a stranger, an ended caregiver, a caregiver without the scope, a relative who only reads, another doctor; the same bytes as for an id that does not exist, nothing written; a new route with an id turns it red. Office and console: `WhoMayLookTest`, `DoctorBookingsTest` |
| T2 one time, two patients | races R1, R2, R5 in `Wp12BookingRaceTest`, both isolation levels |
| T3 blocked days | `BookConsultTest` (unpaid and lapsed limits), `GivenUpTimesTest`, race R3 and the race of cancel and hold |
| T4 a held time that never comes back | `ConfirmBookingTest` (the clean-up and its safety pass), race R4 |
| T5 a late payment | `ConfirmBookingTest`, races R4 to R6 |
| T6 a doctor who left the list | `BookConsultTest`, `MoveBookingTest` |
| T7 a lower price or kind | `BookConsultTest`, `BookingDoorsTest`, race R14 |
| T11 words about health in a log, a notice, a table | `BookingLogTest`, `BookingNoticesTest`, `BookingPrivacyTest` |
| T12 the danger list is down | `BookConsultTest`, `EmergencyPageTest`, `NoListAfterEmergencyTest` |
| T13 a hostile sound file | `VoiceNoteTest` |
| T14 a consent nobody gave | `BookingDoorsTest`, `BookingPartsTest`, `YesBeforePayingTest` |
| T15 practice payment on the real website | `BookConsultTest` |
| T18 staff out of curiosity | `WhoMayLookTest`, `OfficeListTest`, `OfficeSearchLimitTest` |
| T19 "too many requests" in danger | `DangerCheckTest`, `DangerApiTest` |
| T20 a lost consult after a change by the office | `BookingRulesTest`, `DoctorIsOutJobTest`, `DoctorOutWiredTest` |
| T21 the form after a cancel | `DoctorBookingsTest`, `IntakeApiTest` |
| T22 a notice to somebody without access | `BookingRulesTest`, `BookingPrivacyTest`, `DoctorIsOutJobTest` |
| T8 to T10, T16, T17, T23 | the queue: built and proven in 12b |

## Findings of the reviews while it was built

| Finding | What could have happened | State |
|---|---|---|
| The danger check and the times hold back the answer "sign in again" (`use-booking-visit.ts`), and with it the order to clear the history of the browser | On a shared phone "Back" could show the page of the patient before | Repaired in 4f32789d: the earlier pages are forgotten when the answer is held back, and on 401 and 419. Red test first (30dbde9b), which presses "Back" in a real browser: `booking-find.browser.test.tsx` |
| The same phone, one step further: a patient page, then the emergency page, the session ends under the numbers, another place is chosen | "Back" could show the patient | Accepted at a05383cc: the numbers, 999 and the helplines stay, and the page says that another place needs a sign-in. After "Back", and "Forward" after it, nothing of the patient is drawn, not even for a moment; the app asks the server and ends at the sign-in page. `pages/patient/booking/emergency-back.browser.test.tsx`, a real Inertia client and a real step back, red without the repair; `kit/booking/use-booking-visit.test.tsx`: a visit that does not count any more, 401 and 419 forget the earlier pages too, 429 and 500 do not |
| A write that fails puts its values and the whole row into the log and into `failed_jobs` (older than this package, for every package) | The reason the office typed, a name, an answer in plain words in a log file | Repaired in edb7b058. `BookingLogTest` lets the form, the recording and the office cancel fail in the middle and reads the real log file and every table; red in `W12A-red-log2`, green in `W12A-log3` |
| Horizon keeps a copy of its own of every failed job for 7 days in Valkey, and shows it on its page | The same words, past the log and past the table | One builder for all three places, `Core/Logging/ErrorText`: class, code, broken rule, statement with question marks, file, calls. `FailedJobTextTest` sends jobs through a real worker and reads the table, the keys in Valkey and the log file, also for a full disk (53100) and a search that fails; red in `W12A-et-red` |
| A write that loses against another one (40001) comes wrapped as `DeadlockException`, and its text is ONE line with the values in it | The typed word stayed in the log after the first repair | The text is made from the inside out; the wrapper's own message is never used. Two real connections at REPEATABLE READ, one line and two lines |
| PHP keeps the first 15 characters of every argument in an exception (`zend.exception_ignore_args` was Off) | A whole PIN, a phone number, the beginning of a reason in `failed_jobs` and in Horizon | Two walls, each tested alone: the stored text has no arguments whatever PHP kept, and `bootstrap/app.php` tells PHP to keep none (request, artisan, worker; `infra/local/php/php.ini` says it too) |
| PostgreSQL writes a log of its own, past the app: "DETAIL: Failing row contains (...)" | The same row in plain words in the log of the database server | `log_error_verbosity=terse` and no bound values, in the command of `infra/local/compose.yaml`. Proven by the lead on 25 Dec, 11:22, with a probe word: by default the row stands in the server's log, with terse only the rule and the statement with $1. The health page asks the server for the three settings (`DatabaseLogCheck`), because the database of the real website is another machine. On this PC the three settings are active since 25 or 26 Dec (`ALTER SYSTEM`, read by the lead on 26 Dec, 12:28) |
| Security review 26 Dec, MEDIUM: hold, cancel after nine minutes, hold again. Only what ran out was counted | One login keeps a time off sale for a whole day | What the patient's side gave up unpaid counts too, for the login that held it. `GivenUpTimesTest`, `Wp12BookingRaceTest` |
| Security review 26 Dec, MEDIUM: a suspended doctor still read the form and the recording | Health words of patients open to somebody we have just stopped | `doctors.status` is asked at every read: list, booking, form, recording, web and app, also behind a link made before. `ApprovedDoctorTest`, `DoctorBookingsTest`, `IntakeApiTest` |
| Security review 26 Dec, LOW: the practice payment went through without the tick for the consult; only the page asked | A paid consult without the yes of somebody who could have given it | The server asks before a payment starts, web and app; `ConfirmBooking` never. `YesBeforePayingTest`; written into `PaymentDoor` for WP-13 |
| Security review 26 Dec, LOW: a sign was ticked, then the list was withdrawn, and the booking went through as "no list" | A person with a danger sign slides into a booking | A fresh emergency of the person closes this way, whoever ticked it. `NoListAfterEmergencyTest` |
| Security review 26 Dec, LOW: a consult that nobody closed stayed open to its doctor for ever (`confirmed` was a plain yes) | The form and the recording open for years | `confirmed` and `assigned` end with the same days as a finished one, counted from the start: list, page, form, recording, web and app. `DoctorBookingsTest`, `IntakeApiTest` |

The final word of the security review (26 Dec, by somebody who built nothing here): no blocker, no high, two medium and three low, all five repaired above. Races, idempotency keys, foreign ids, the reader of the sound files, the money and the branch of the data rights were found right.

Notes of the review that need no code in 12a:

- **For the owner:** there is no upper number of PAID bookings per login. All the money comes back until 24 hours before the start, so somebody with money could keep many times for a while.
- **For WP-12b:** "a doctor is never the doctor of themselves, of the payer or of their own side" is built there, in one place, and for booked times as well.
- **For WP-13:** the database does not freeze the fee, the rules and the refund columns of a booking; only the code leaves them alone. Look at it when real money comes.
