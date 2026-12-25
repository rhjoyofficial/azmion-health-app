# Verify: WP-11 Doctors (sign-up, documents, review, plan and free times, fees, duty shifts and swaps, recovery)

- Brought up to date on `wp/11-r4-rest` (24 Dec 2026, evening): "The one table" and "Findings of the fourth review" speak of that branch, the sections between them of `wp/11-r3-proof`.
- Reads `plan-WP-11.md`, section "Proof". Branch `wp/11-r3-proof`, made from `wp/11-doctors` at 3c156983 (accounts, WP-08, are in it). Checked on 24 Dec 2026.
- PHP ran only in one-off containers on a copy of this branch, on test databases whose names begin with `dorodi_test_wp11_`. No other database was touched.
- Output files are named without their folder: `H:/WORK/AZMION/wp08-scratch/out/<name>.txt`. The proof texts of the parts, written while each part was built, are in `evidence/wp-11/parts/`.
- Two sources of numbers. **A** = run on this branch for this document (files `W12-*`). **B** = the lead's runs of the same day (files `N-j12*`, `N-j13*`); N-j13 ran in the folder `healthcare-app-wp10`, where the doctors and the website are joined, and N-j12 on the databases of that folder, so they say less about this branch alone.

## The one table: every point, where it is proven, or open

24 Dec 2026, on `wp/11-r4-rest`, which holds the joint branch `wp/11-r4-join` at 88383cef (duty, money and PDF repairs of review R4). The PHP parts `r4e-*` ran at 1f794833 to 3c408ef8: between those commits only pages and browser tests changed, no PHP file. Each log was opened; each PHP log ends with a list of every file and every case it ran.

| Point | Proven where | State |
|---|---|---|
| Schema guards, indexes, foreign keys, row versions | `r4e-schema` 361 passed | proven |
| Files, the PDF check, data rights | `r4e-files` 1342 passed | proven |
| Races 1 to 40 at both levels, and the races of the repairs | `r4e-racesA` 188, `r4e-racesB` 142 passed; the red runs `W11-C-naive`, `W11-B-race-37-red`, `W11-B-race-40-red`, `W11-1C-race-naive-*`, `W11-E2-php-mutants1`, `W11-R3-red2-race` | proven |
| Plan, free times, roster, swaps, jobs, notices, public list, catalogue | `r4e-doc1A` 354, `r4e-doc1B` 592 passed | proven |
| Sign-up, application, erasing, privacy | `r4e-doc2` 461 passed | proven |
| Review, status, recovery | `r4e-doc3A` 443 passed | proven |
| Fees and offers, architecture | `r4e-doc3B` 238 passed | proven |
| Journeys on the server side, menu, routes, settings, roles, limits | `r4e-lists` 474 passed | proven |
| Sample | `r4e-sample` 61 passed; the picture case was red on the join with the website and is repaired there (556e8ac5) | proven |
| Round trip of the 8 migrations | `r4e-roundtrip`: down 8, up 8, sample in, way back stops over the sample as planned, `sample:reset`, down, up; both comparisons `diff exit 0` | proven |
| Static analysis and style of PHP | `r4e-stan`: Pint 2336 files clean, PHPStan no errors | proven |
| Types, lint and format of the pages | `r4e-types`, `vp lint` and `vp fmt` on the changed files | proven for the changed files; all of it is for CI |
| Fee pages by hand: offer, yes, another amount, no, set a price, answer of staff, the table; 360 and 1440, bn and en | `fee-steps.browser.test.tsx` in `r4e-narrow4`, 20 cases; it can fail: `r4e-mut-0`, `-1`, `-2c`, `-3`, `-4`, `-5` | proven |
| Every page of WP-11 at 360 wide with 130 % text, bn and en | `r4e-narrow4` 368 passed (10 files); red before the repair in `r4e-narrow2` (10 failed) | proven, three faults repaired |
| The list of doctors (AD-12) and the sign-up pages in a browser | `list.browser.test.tsx`, `sign-up.browser.test.tsx` in `r4e-narrow4` | proven |
| The seven old failures of `N-j12` and `N-j13` | next section | explained |
| Numbers of the plan against the code | "When WP-08 merges" and the routes table of the plan | corrected: 99 routes, 188 keys, 246 settings (16 of WP-11), 28 cross checks (3), 20 limiters, 8 migrations |
| Findings of review R4 | the table "Findings of the fourth review" | the open ones are named there |
| Speed of the doctor list, p95 of 200 runs under 50 ms, at the plan's 1,000 listed doctors (20,000 in the database, 1,466,800 free times) | `r4e-speed`, `r4e-speed-first`, two runs of the lead on a quiet PC, 24 Dec: first page 19.4 and 18.9 ms, second 19.1 and 19.3, by fee 18.0 and 17.7, by name 10.1 and 10.0, free from a day on 19.1 and 20.5 | proven |
| The same list with all 20,000 listed, twenty times the plan's number | the same two logs: first page 156.5 and 127.6 ms, second 134.0 and 153.9, by fee 213.9 and 219.6: OVER 50 ms; by name 23.4 and 22.7. The slow orders did fewer than 200 runs (29 to 45). Cause: every listed doctor is probed for the next free time (20,000 probes, 125 of 152 ms in the EXPLAIN) to show 21 | known limit, no code now: decision 48 names the step (`doctor_next_free`) and when to take it, 3,000 listed doctors or 50 ms |
| The roster week, 63 shifts of five doctors | the same two logs: p95 128 to 150 ms | measured, the plan has no budget for it |
| A PDF of 100,000 pages | the lead's measure, three times the same, no log named: 1.7 s to check, 2.2 s to count | told by the lead |
| Look-up by phone number, unlock, help for a forgotten PIN | merged into `wp/11-r4-join`; in the whole suite of 25 Dec; tried by hand in `verify-W11-WALK3.md` (unlock by another admin, PIN of an applicant) | proven |
| Browser walk over all groups | `verify-W11-WALK.md`, `verify-W11-WALK3.md` on e7e3b945: from the first code to the approved swap, no 5xx, both failures of the first walk pass | walked; P1, P2 and the word of L6 repaired and joined, P3 to P7 below |
| Screens beside the Figma frames | given out by the lead | open |
| Bangla by a native reader | needs a person | open |
| Full gate and CI | needs the pull request | open |

### The seven old failures

| Test | Cause | Now |
|---|---|---|
| `CrossSettingChecksTest`, order of the checks (`N-j12-settings`) | The test held the order of the providers from before the join with the website. | Test changed in f90c2ae0 on the website join; on this branch green in `r4e-lists` |
| `SiteFrameTest`, `SiteRoutesTest` (`N-j12-web`) | They said that the sign-up link and the two photo routes do not exist yet; the join brought them. | Changed in 0d0d3153; `N-j12-web2` 153 passed. Website tests, not on this branch |
| `AccountsOpenApiTest` (`N-j12-acc1`) | Ten routes of WP-11 were not in `openapi.yaml` yet. | Described since; green in `r4e-lists` |
| `ConsentOneWriterTest` (`N-j12-acc1`) | It looked for the name of a class and met `RecordDoctorConsent`, the doctors' agreement, which writes another table. | Test made exact in 4b8d18e8; green in `r4e-lists` |
| `StaffLookupsTest`, "ends with the session" (`N-j12-acc4` and `N-j13-acc3`, twice the same) | It asks that the session is encrypted. The `.env` of that test folder did not set `SESSION_ENCRYPT=true`; it does since 24 Dec, 12:34, after both runs. Concluded from the code and from the time of that change; the old file is gone. Only a real `false` in the environment gives this answer; without the line the program encrypts (`SessionEncryptDefaultTest`). | Green in `r4e-lists` |

### The whole suite, 25 Dec 2026, on e7e3b945

Run by the lead in parts at the same time, logs in `out/f11/`.

| Part | Result |
|---|---|
| PHP, 12 parts | 13,015 passed, 3 skipped, 2 failed |
| Unit tests of the pages | 3,211 passed |
| Browser tests | 1,093 passed, 1 failed |
| Build, types, lint, format, Larastan, Pint | clean |

| Red | Cause | Now |
|---|---|---|
| `AdminNavTest`, "points every item at a page" | The page of the own security asks `own_login.pin` since N13; the test read only the plain key. No applicant gets into the panel (`ApplicantReachTest`). | the test reads the ability by its key (d54b5053) |
| `LockedDoctorNotListedTest`, the index | Two doctors in the table: PostgreSQL may take any index. | 2,000 doctors in the test (d54b5053) |
| `page-weight.browser.test.tsx`, 711,665 of 680,000 bytes | Every page loaded the words of all areas, and the test weighed the developer version of React. | words by area, taken over from WP-10 and joined: 571,866 bytes; the ceiling is unchanged |

### Again after the three last joins, 25 Dec 2026

On c87ec7f3 (repairs of the walk, words by area), logs in `out/f11b/`. The PHP classes changed since e7e3b945 are the two tests above and `AdminNavRules`; so the PHP run is a choice, not the whole suite.

| Part | Result |
|---|---|
| Build, types, lint, format, Larastan, Pint | clean |
| PHP: Ui, Admin, Directory, Apply, Architecture | 1,124 passed |
| Unit tests of the pages, all 291 files | 3,403 passed |
| Browser tests, all 36 files | 1,124 passed |

Four browser tests were red first: a test in the folder of the patient opened a staff page and now gets the words of the patient only. The four stand beside the staff page now (9bdc8604), unchanged in what they ask. One part of the browser tests broke because two runs wrote the same build folder; it ran again alone.

### Found by the last walk and left

P3: a locked login still shows "Bookable" on the staff side. P4: choosing a tab on the admin pages loses the keyboard focus. P5: a changed PIN says nothing on the page. P6: two buttons with one name when two swap requests wait. P7: the security page of an applicant still names the phone number. All LOW, none loses data or shows it to the wrong person; they go into the next repair round.

## Earlier runs on `wp/11-r3-proof`, before the repairs of R4 (A)

| What | Output file | Result line |
|---|---|---|
| Build of the pages | W12-build | exit 0 |
| Journeys across the groups, menu, routes, step-up list, roles and keys, limits, settings lists | W12-lists | `249 passed (4102 assertions)` |
| Doctors: plan, free times, roster, swaps, jobs, notices, own documents, public list, `Unit/Doctors` | W12-doc1 | `831 passed (4932 assertions)` |
| Doctors: sign-up, application, erasing, catalogue, privacy | W12-doc2 | `447 passed (2690 assertions)` |
| Doctors: review, status, recovery; Payments: fees and offers | W12-doc3 | `597 passed (3027 assertions)` |
| Every race file `Wp11*` | W12-races | `316 passed (1182 assertions)` |
| Schema of WP-11, indexes, foreign keys, row versions, PDF page count, link end, data map | W12-schema | `544 passed (1668 assertions)` |
| Sample | W12-sample | `58 passed (947 assertions)` |
| Architecture tests | W12-arch | `83 passed (1616 assertions)` |
| Static analysis (Larastan) | W12-stan | `[OK] No errors` |
| PHP style of the new files | W12-pint-1, W12-pint-2, W12-pint-3 | `PASS` |

`Tests\Feature\Doctors` with all its folders and `Tests\Feature\Payments\Fees` ran complete, in three parts and the journeys.

## The Proof list, line by line

The full table (each line of the plan, the file and the case) was made by reading the cases. In short:

| Proof line | Test |
|---|---|
| Schema guards, each refused and its allowed case | `Schema/Wp11SchemaTest`, `Schema/DoctorSignUpCodeSchemaTest`, `Schema/DoctorApprovalGrantsMigrationTest`, `Schema/DoctorApprovalGrantsAgainTest` |
| Each new index serves its query; every reference has one; row versions | `Schema/IndexUseTest`, `Schema/ForeignKeyCoverageTest`, `Schema/RowVersionTest` |
| Races 1, 2, 16, 17, 21, 22, 27, 30, 37 | `Wp11BRaceTest` |
| Race 3 | `Wp11SignUpRaceTest` |
| Races 4 to 9, 13, 20, 36 | `Wp11RaceTest`; 4, 5 and 7 again with the real Actions in `Wp11DRaceTest` |
| Races 8 to 12, 17, 18, 21 to 26 | `Wp11E1RaceTest` |
| Races 14, 15, 19, 38, 39 | `Wp11CRaceTest`, `Wp11COfferRaceTest` |
| Races 28, 35, 40 with the real publish; 29 in its second order at both levels | `Wp11StitchRaceTest` (new) |
| Races 29, 37 | `Wp11EraseRaceTest` |
| Race 31 | `Wp11RecoveryRaceTest` |
| Races 32, 33, 34, 36 | `Wp11E2RaceTest` |
| Sign-up and application | `Doctors/SignUp`, `Doctors/Apply`, `Foundation/DoctorSignUpCodeTest`, `Foundation/ApplicantLandingTest` |
| Review, documents, status, recovery | `Doctors/Review`, `Doctors/CredentialFileAnswerTest`, `Core/Files/PdfPageCountTest`, `Core/Files/FileLinkEndTest` |
| Erasing and the copy of the data | `Doctors/Erase`, `Core/DataRights/PersonDataMapTest` |
| Plan and free times | `Unit/Doctors/SlotMathTest`, `Doctors/SlotRuleAgreesTest`, `ReconcileSlotsTest`, `SaveWeeklyPlanTest`, `PruneSlotsJobTest`, `SlotHorizonTest`, `JobsTwiceTest` (new) |
| Fees and offers, both state tables | `Payments/Fees/FeeTest`, `FeeOfferTest`, `BookedPriceTest` (new) |
| Public list | `Doctors/Directory` |
| Roster, duty, swaps | `Doctors/RosterTest`, `ShiftTickJobTest`, `DutyRolesTest`, `DutyStatusTest`, `CancelShiftTest`, `ShiftSwapTest` |
| Routes, menu, pinned lists | `RouteCoverageTest`, `Admin/AdminNavTest`, `Doctors/StepRoutesTest` (new), `Core/Settings/SettingCatalogueTest`, `SettingsReadInCodeTest`, `SettingsVisibilityTest`, `Foundation/PermissionCatalogueTest`, `Foundation/RateLimitTest` |
| Notices | `Doctors/NoticeTemplatesTest` (new): 38 notices, each in bn and en |
| Sample | `Sample/DoctorsSampleTest`, `Sample/Wp11Sample*Test`, `Sample/SampleDataTest` |

Names of the plan that live under another name: `ResetDoctorSecondStepTest` = `RecoveryPairTest` and `ResetNoticeTest`; `NotSelfTest` = `NotSelfReviewTest`, with the fee cases in `FeeTest` and `FeeOfferTest`; `MarkLeftTest` = `DoctorStatusTest` and `LeftDoctorDataTest`.

## What this round added, and that each can fail

The code was finished, so a new test could be green at once. Each guard below was taken out in the container's copy for one run; the committed code was never changed.

| Test | Taken out for one run | Seen |
|---|---|---|
| `Wp11StitchRaceTest`, race 28, duty roles | the `users` row is taken before the `doctors` row | `2 failed, 6 passed` |
| race 28, number | the same order in `RecoveryPairRule` | `2 failed, 6 passed` |
| race 29, second order | a submit does not take an erased row | `2 failed` |
| race 35 | the calendar lock of the free times | `4 failed` |
| race 40, publish first | "mark as left" looks at the published shifts | `2 failed, 2 passed` |
| race 40, left first | the publish reads the seats again under the locks | `2 failed, 2 passed` |
| `Wp11RecoveryRaceTest`, race 31 (test of an earlier part) | the locks before the look for the other action | `4 failed, 4 passed` |
| `JobsTwiceTest`, reminders | the mark that a reminder was sent | `1 failed` |
| `JobsTwiceTest`, duty roster | a running shift is not started again | `1 failed` |
| `NoticeTemplatesTest` | one template taken away | `3 failed, 40 passed` |
| `NoticeTemplatesTest` | `{{number}}` put into one text | `1 failed, 42 passed` |
| `OwnDocumentWindowTest` | the Policy asks for the time | `1 failed, 2 passed` |
| `StepRoutesTest` | the PIN on one write; the limiter of the photo | `2 failed, 1 passed`; `1 failed, 2 passed` |
| `BookedPriceTest` | the price of the asked instant, not of now | `2 failed` |
| `ClosedNumberTest` | no code for a number that is taken | `3 failed, 1 passed` |

Output: `W12-mut-page`, `W12-mut-page-2`, `W12-mut-race`. Race 35 shows a wait and not a guard of its own; the run without the lock shows that the wait comes from the calendar lock.

Earlier red runs of the races that the plan wants to see red first, each without its guard: `W11-1C-race-naive-*` (5, 7, 13, 20, 36), `W11-C-naive` (19, 38, 39), `W11-B-race-37-red`, `W11-B-race-40-red`, `W11-E2-php-mutants1` (32, 33, 34, 36). 31 was red before its code existed (`W11-R3-red2-race`). Honest limit: 14, and 38 at one instant, stay green without the lock, because a constraint of the database decides there.

## Round trip (`W12-roundtrip`)

On `dorodi_test_wp11_k1` alone, functions dropped first.

| Step | Seen |
|---|---|
| Migrations of WP-11, counted in the files | `migrations of WP-11: 8` |
| Schema without WP-11 | `schema, before: 7345 lines c7fafec517b2010e81b444ccb5f08604` |
| Schema with WP-11, seeded | `schema, new: 7763 lines a4f42a7c4dac507cae25354affa8e130` |
| Sample in | `doctors=25 doctor_credentials=41 ... slots=2408 duty_shifts=14 ... files=41`; `objects: listed 41, in the storage 41` |
| Way back over the sample | stops, as planned: `2026_12_22_011010 stops: a credential has a document type the older schema does not know` ... `On a local database run sample:reset first.` |
| `sample:reset`, then `migrate:rollback --step=8` | exit 0; `schema, back: 7345 lines c7fafec517b2010e81b444ccb5f08604` |
| `migrate` again | exit 0; `schema, again: 7763 lines a4f42a7c4dac507cae25354affa8e130` |
| Sample again, reset again | `doctors=0 ... duty_shifts=0 ... files=0`; `objects of the sample: listed 41, in the storage 0` |
| The two comparisons | `diff exit 0` and `diff exit 0` |

- **The plan's number was out of date and is corrected.** "Rollback" said `--step=7`; the files are 8 (011060 came later). With 7 the oldest one, 011000, would stay.
- The way back that stopped had already undone the files after 011010, one by one. `migrate` brought them up again without loss.
- After the reset 4 sample logins and 3 sample persons stay. That is the rule of the sample (the author of a published rule set, and consent evidence), not a leftover of WP-11: no doctor row and no file stays.

## The lead's runs (B), on the join with the website

| What | Output file | Result line |
|---|---|---|
| Format, lint, types, build | N-j13-summary | `fmt 0 lint 0 types 0`, `build 0` |
| PHP style, static analysis | N-j13-summary | `pint 0 stan 0` |
| JS tests, first and second half | N-j12-summary | `Tests  2009 passed (2009)`, `Tests  1768 passed (1768)` |
| JS browser tests | N-j12b-summary | `Tests  1278 passed (1278)` |
| Schema folder | N-j12-schA, N-j12-schB | `1086 passed (2958 assertions)`, `1526 passed (4685 assertions)` |
| All races of the product | N-j12-conA, N-j12-conB | `458 passed (1642 assertions)`, `461 passed (1424 assertions)` |
| Architecture | N-j12-arch | `90 passed (1693 assertions)` |
| Sample, first half | N-j12-samA2 | `1 failed, 12 passed (343 assertions)`: see "Faults and open points" |

## Repairs after review R4 of the duty part (24 Dec 2026)

Each repair has its test first, seen red for the reason named, in a commit of tests only.

| Finding | What was repaired |
|---|---|
| M1 | A suspension, an ended registration and "mark as left" put a doctor off duty the same way as the own switch does: audit row `duty_status.changed` and, after the commit, `DutyStatusChanged` (`Support/DutyMove`). |
| M2, L1 | A seat whose doctor cannot work counts as empty on AD-14 and on the duty tab of AD-12, in words and with a mark. Operations get one notice for one event (`staff.duty_seat_empty`), also when a supervisor takes the last duty doctor off. Two doctors of one shift stopped at the same moment: told once, by a race test at both levels. |
| L4, L6 | Words only: the comment of `SeatRules`, and the answers 429, 409 and 422 in `openapi.yaml`. |
| L7 | It was possible: a planner approved a swap that gave the seat to the same person's doctor login. Now 403 `own_record` for yes and for no, on both sides, and no button. |
| Lead, after L7 | A planner cannot go around that rule by adding themselves: 403 `own_record` while a request is open on the shift, seen also when it is made at the same moment (race test at both levels). Without an open request planners may step in, with a reason and an audit row (plan, decision 45). |
| Security review, after L7 | The other side: a planner cannot end their own seat while the request for that seat is open, neither by taking themselves off nor by naming another supervisor: 403 `own_record`, the request stays open. Withdrawn first, or done by another planner, it is allowed. |
| L8 | A seat that has ended holds the doctor no longer: other shifts, own free times and "mark as left" pass it by, in the code and in the triggers of 011040. |
| L9 | `no-store` on the roster, the own shifts, the swaps and the two addresses of the app (`auth-page`). |
| Website review | A doctor whose sign-in is locked or closed is out of every public read until it is unlocked (`ListedDoctors`). |

Migration 011040 was changed in place, because WP-11 is on no server: a database that ran it before 24 Dec 2026 is made again, not migrated.

**Moved to WP-33 (cut line, item 4).** Two addresses of decision 46 are not built: `/api/v1/doctor/me/credentials` and `/api/v1/doctor/me/consents`, GET and POST of each. No doctor app exists yet that could call them. The consents must come before the app gets the duty switch: after a new text of the doctors' consent, `POST /api/v1/duty/status` answers 422 `doctor_consent_required`, and the only place that takes the yes today is the web page `/console/consent/doctor`. The consent address of Accounts cannot stand in: it lets in the patient app only and writes the consents of a person, not of a doctor.

Known and left as it is:

| Point | Why |
|---|---|
| L2: copying a closed week brings back a doctor who was taken off half way | Nothing in the row tells such a seat from one whose doctor went off early; it needs a column of its own. The copy is a draft, and the planner reads it before it is published. |
| L3: a swap request that is still open when the shift starts ends without a notice | The words of "closed" say that nothing is to be done, which is wrong for a doctor who still has the shift, and at the start it is too late to help. A warning some hours before is a decision of its own. |
| L5: one small read of the version for each shift and each request on a page | Bounded by the week and stated by `RosterRoutesTest`; `ETag::of` has no form for many rows. |
| A login that is locked empties a seat on the pages, but sends no notice | The lock is an Action of Foundation, which knows no roster; the event would have to be added there. |

Runs of 24 Dec 2026, chosen files only; the whole suite is for GitHub:

- After M1 and L8: 605 passed (2574 assertions).
- M2 and L1, before the code of the later groups: 319 passed; the 17 that failed were the red tests of L7, L9 and the locked sign-in.
- L7, L9, L4, L6 and the locked sign-in with their neighbours, the route, contract, index and architecture tests: 708 passed, 1 failed (4399 assertions). The one was a fault of the test: it expected a 2xx where a web form answers 303. Repaired, and green in the next run.
- The race of two last duty doctors and the planner who adds themselves, with the race files of the roster, the swap, roster and console tests, the reviews of doctors and the architecture tests: 837 passed (5383 assertions). Both rules taken out first: 9 failed, for the reason named.
- The planner's own seat that goes, with the swap, roster, console, own-seat and race files and the architecture tests: 382 passed (3121 assertions). The rule taken out first: 5 failed, 303 instead of 403.
- Pages: 222 unit tests passed and 1 red test of L7; after its code the roster pages and the words 135 passed. Types, lint and format clean.
- Pint and Larastan clean on the Doctors module.
- The public list read with 20,000 doctors, 2,000 of them listed: still through `doctors_bookable_index`, 10 ms instead of 3.5 ms, because it now reads the sign-ins too; one doctor by id stays below 0.1 ms.

## Faults and open points

No fault of the program was found in this round. Found in the tests and the papers:

| Point | State |
|---|---|
| Nine assertions in seven committed files read stronger than they are: `->not->toContain('a', 'b')` passes as soon as one of the words is missing. Among them the phone numbers on the review pages, the reviewer's name in the copy of the data, and the two approval keys on a copied role. | Found by a mutant. Repaired: the patch that asks for each word by itself is committed (422ce692). Run with the patch: `4 failed, 111 passed (1608 assertions)` (`W12-lead-run`; the 4 are the reader's own masked number in the menu, no fault), and the privacy file again after a correction of the patch: `19 passed (245 assertions)` (`W12-lead-run-2`). |
| `Sample/DoctorsSampleTest`, "keeps a real picture in the vault for every document" | Repaired on `wp/12-r4-join` (556e8ac5). Green on this branch (`W12-sample`). Red on the join with the website (`N-j12-samA2`): 117 files too many. Their ids have the form that `FileStore` gives to files of the public bucket, so they are very likely the pictures of the website sample. The case should ask for the files of the vault only; to be repaired where the two meet. |
| "Rollback" and "Round 3" of the plan named 7 migrations, there are 8 | Corrected in the plan. |
| Finding a doctor by phone number | Built on `wp/11-r4-signup` (2763e2f6), not in the joint branch yet. |
| A notice without its template is skipped in silence (`DoctorNotices`) | By design; `NoticeTemplatesTest` is what keeps the 38 texts complete. |
| Staff save a weekly plan without the numbers of a preview | For the owner. The doctor sees before the save how many free times go and how many come; staff on the tab "Weekly schedule" of a doctor do not. The plan names the preview address for the console only (`POST /console/schedule/preview`), so nothing is missing against it. What staff change is safe: the save itself keeps every held and booked time and lists it. Open: give the tab the same preview, or leave it. |
| An open free time inside a cancelled shift | Shown by an UPDATE to `open`; the plan speaks of an INSERT. The same trigger answers both. |

## Findings of the fourth review (R4) and where each is closed

The reviews are `H:/WORK/AZMION/wp08-scratch/review-R4-<part>.md`. "Joint" is `wp/11-r4-join` at 88383cef; a repair on another branch counts as open here until that branch is merged.

| Finding | State | Repair, and the test that was red first |
|---|---|---|
| Duty M1, M2, L1, L4, L6, L7, L8, L9 | closed, joint | be1b3554, 05ad8197, 263ce2d2, 98904258; tests c397bc2d, 57e59b99, f3fdbe75, 7c11b349. See "Repairs after review R4" |
| Duty, the own seat of a planner (lead and security review) | closed, joint | 938bb88b, 601afd7e; tests c1b593f0, 2088ce25 |
| Duty M3, two addresses of the doctor app | moved to WP-33 | written under "Moved to WP-33" |
| Duty L2, L3, L5 | known, left | reasons under "Known and left as it is" |
| Money M1, a last day that cannot be read | closed, joint | 11729dcb; tests 281db032, df4da558 (`schedule-editor.test.tsx`) |
| Money M2, a speciality taken away while hours in it are saved | closed, joint | 72f423aa; test 50fa4a12 (`Wp11BRaceTest`, `SlotMathTest`) |
| Money L1, a leave some seconds too long | closed, joint | 72f423aa; test 50fa4a12 (`ScheduleApiTest`) |
| Money L2, hours in a switched off speciality | closed, joint | 11729dcb; test 281db032 (`SchedulePagesTest`) |
| Money L3, a waiting fee of a speciality the doctor no longer has | closed, joint | eac77929; test 4cef84af (`FeeRoutesTest`, `fees.test.tsx`) |
| Money L4, staff save a plan without a preview | for the owner | follows the plan; under "Faults and open points" |
| PDF F1 to F7 | closed, joint | c037c749; test 3fff07ba |
| PDF F12, F13 | closed, joint | 9100e363, 7d279988; tests 8bd976b3, 01a81841 |
| PDF F8, F9, F10, F11 | open, LOW | F8: about 10 s for a file made for it. F9: a wrong word in a refusal. F10 and F11: suspected, not built. No honest file meets them |
| Sign-up M1, an applicant who forgot the PIN | repaired, NOT in joint | `wp/11-r4-signup`: 2763e2f6; test 22f6f86e |
| Sign-up M2, a login locked by the link cannot be unlocked | repaired, NOT in joint | `wp/11-r4-signup`: af346078, 330c207b; tests 4f4f2377, 09162d5f |
| Sign-up L1, L2, L3 | repaired, NOT in joint | `wp/11-r4-signup`: 24e94897; test d07ccb5f |
| Website M3, a locked doctor stays in the public list | closed, joint | 81cdb07e; test 7eff0e84 |
| Website M1, "Next" after a long Bangla name | repaired, NOT in joint | `wp/12-r4-join`: 5030a4fa; test a35b6010 |
| Website M2, gates of the plan that are missing | open, WP-10 | only `SiteRealDoctorsTest` is on `wp/12-r4-join`; `SitePagesContractTest` and `SitePageBytesTest` are on `wp/12-r3-site` only; `verify-WP-10.md` and the privacy file are on neither |
| Website L1, L2, L3 | repaired, NOT in joint | `wp/12-r4-join`: 89cc6355, 40ad3434, 407c81c8; tests 83211cd4, 0faa23dc, bc5825b2 |
| Pages M1, the words about consent | repaired, NOT in joint | `wp/12-r4-join`: 930eb4e7; test e7b0891c |
| Pages M2, L3, L4, what goes online | repaired, NOT in joint | `wp/12-r4-join`: d79c2ef5; test 55675948 |
| Pages L1, L2, L5, focus and spoken words | repaired, NOT in joint | `wp/12-r4-join`: 1484e644; test bb42ddc7 |

The findings of the browser walk (`verify-W11-WALK.md`) are repaired on `wp/11-r4-walk` and are not in this table.

### Findings of the browser walk that stay open, all LOW

| Point | Why it stays |
|---|---|
| N7. On a phone the row of tabs does not move to the open tab ("Duty", "History", "Documents missing"). | The tabs are a part of the kit that every package uses. Moving the row must not move the page, and needs its own look on every page with tabs. The page itself opens on the right content. |
| N10. With two reviewers the first approval is taken although the BMDC number belongs to another doctor too, and the dialog of the first reviewer says that the doctor can be booked at once. | Nothing wrong can be approved: the second approval is refused and the red box warns both reviewers. Whether the first approval should be refused already changes the rule of decision 22, so it is a decision and not a repair. The words of the dialog go with it. |
| N17. The first page of a suspended doctor says nothing about the suspension. | The page is the console home of WP-07 and gets its content in WP-19. "My shifts" and the duty switch say it since L4. |
| N18. Words that differ: "Credentials" and "My documents", "KB" and "কেবি", "সেভ করুন" and "সংরক্ষণ করুন". | Both words are understood. The last two are used by all packages, so one choice belongs in the word list of the whole program and not in one package. |
