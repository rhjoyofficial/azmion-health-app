# Verify: WP-11 Doctors (sign-up, documents, review, plan and free times, fees, duty shifts and swaps, recovery)

- Reads `plan-WP-11.md`, section "Proof". Branch `wp/11-r3-proof`, made from `wp/11-doctors` at 3c156983 (accounts, WP-08, are in it). Checked on 24 Dec 2026.
- PHP ran only in one-off containers on a copy of this branch, on test databases whose names begin with `dorodi_test_wp11_`. No other database was touched.
- Output files are named without their folder: `H:/WORK/AZMION/wp08-scratch/out/<name>.txt`. The proof texts of the parts, written while each part was built, are in `evidence/wp-11/parts/`.
- Two sources of numbers. **A** = run on this branch for this document (files `W12-*`). **B** = the lead's runs of the same day (files `N-j12*`, `N-j13*`); N-j13 ran in the folder `healthcare-app-wp10`, where the doctors and the website are joined, and N-j12 on the databases of that folder, so they say less about this branch alone.

## State in one look

| Part of the plan's Proof | State |
|---|---|
| Schema guards | proven (A) |
| Races 1 to 40 | proven at both isolation levels (A) |
| Behaviour, named tests | proven (A), with the gaps closed in this round |
| Journeys across the groups, on the server side | proven (A) |
| Round trip | proven (A), 8 migrations |
| Speed of the doctor list | NOT proven, see "Not proven yet" |
| Screens, Bangla, full gate, independent rounds | NOT proven, see "Not proven yet" |

## The one table: every point, where it is proven, or open (UNFINISHED)

Unfinished on 24 Dec 2026: the work was paused. Made on `wp/11-r4-rest`, from the joint branch `wp/11-r4-join` at 9cf84ceb. "Proven" means that the log named here was opened and its last line read. The `W12-*` runs are older than the repairs of review R4 and than the join with the PDF check; a run of the same parts on the joint branch was started and stopped before any part had ended, so it proves nothing yet.

| Point | Proven where | State |
|---|---|---|
| Schema guards, indexes, foreign keys, row versions | `W12-schema` 544 passed | proven before the join; run again |
| Races 1 to 40 at both levels | `W12-races` 316 passed; the red runs `W11-C-naive`, `W11-B-race-37-red`, `W11-B-race-40-red`, `W11-1C-race-naive-*`, `W11-E2-php-mutants1`, `W11-R3-red2-race` | proven before the join; run again |
| Plan, free times, roster, swaps, jobs, notices, public list | `W12-doc1` 831 passed; after the repairs of R4 `r4d-race2` 837 and `r4d-own2` 382 passed (chosen files) | proven before the join; run again |
| Sign-up, application, erasing, catalogue, privacy | `W12-doc2` 447 passed | proven before the join; run again |
| Review, status, recovery, fees and offers | `W12-doc3` 597 passed | proven before the join; run again |
| Journeys on the server side, menu, routes, pinned lists | `W12-lists` 249 passed | proven before the join; run again |
| Sample | `W12-sample` 58 passed; the picture case is red on the join with the website (`N-j12-samA2`) | open there: look whether the website branch has repaired it |
| Round trip of the 8 migrations | `W12-roundtrip`, two comparisons with exit 0 | proven; 011040 was changed in place after it, run again |
| Architecture, static analysis, style, build | `W12-arch` 83 passed, `W12-stan`, `W12-pint-1` to `-3`, `W12-build` | proven before the join |
| Failures in the lead's runs that this document did not tell | `N-j12`: `CrossSettingChecksTest` 1, `SiteFrameTest` and `SiteRoutesTest` 2 (website, later 153 passed), `AccountsOpenApiTest` and `ConsentOneWriterTest` 2, `StaffLookupsTest` 1; `N-j13`: `StaffLookupsTest` 1 | open: to be run again on the joint branch |
| Fee pages, how they look at 390 and 1440, bn and en, light and night | `fees.browser.test.tsx`; its log `W11-D2-7` 20 passed | proven |
| Fee pages, the steps by hand (offer, answer, set a price, the table) at 360 and 1440, bn and en | `fee-steps.browser.test.tsx`, written, NEVER RUN | open |
| Every page of WP-11 at 360 wide with 130 % text | no test | open |
| The list of doctors (AD-12) in a browser | no test | open |
| Speed with 20,000 doctors | `speed-doctors.sh` is written for it, NEVER RUN, its database is not filled | open: needs a quiet PC |
| Numbers of the plan against the code | read so far: 188 permission keys, 246 settings, 20 limiters in the pinned tests of the joint branch; the plan's table says 186, 242 with the shared base, 20 | open: find the reason of each difference, then correct the plan; routes not compared |
| Look-up by phone number, unlock | with the builder of `wp/11-r4-signup` | open, not in this branch |
| Browser walk over all groups | with another tester | open |
| Screens beside the Figma frames | given out by the lead | open |
| Bangla by a native reader | needs a person | open |
| Full gate and CI | needs the pull request | open |
| Independent rounds | the reviews R4 of duty, money, pages, PDF, sign-up and site exist; which of their findings are closed is not listed here yet | open |

## Runs on this branch (A)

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

- **The plan's number is out of date.** "Rollback" says `--step=7`; the files are 8 (011060 came later). With 7 the oldest one, 011000, would stay.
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
| `Sample/DoctorsSampleTest`, "keeps a real picture in the vault for every document" | Green on this branch (`W12-sample`). Red on the join with the website (`N-j12-samA2`): 117 files too many. Their ids have the form that `FileStore` gives to files of the public bucket, so they are very likely the pictures of the website sample. The case should ask for the files of the vault only; to be repaired where the two meet. |
| "Rollback" and "Round 3" of the plan name 7 migrations, there are 8 | "Rollback" says 8 now; "Layers touched" and "Size" still say seven. Open, with the other numbers of the plan. |
| Finding a doctor by phone number | The plan has no route for it, only the rule that such a search is a POST. The event name `doctor.looked_up` has its words and its place in the history tab, and nothing writes it. Open: build it, or take the words out. |
| A notice without its template is skipped in silence (`DoctorNotices`) | By design; `NoticeTemplatesTest` is what keeps the 38 texts complete. |
| Staff save a weekly plan without the numbers of a preview | For the owner. The doctor sees before the save how many free times go and how many come; staff on the tab "Weekly schedule" of a doctor do not. The plan names the preview address for the console only (`POST /console/schedule/preview`), so nothing is missing against it. What staff change is safe: the save itself keeps every held and booked time and lists it. Open: give the tab the same preview, or leave it. |
| An open free time inside a cancelled shift | Shown by an UPDATE to `open`; the plan speaks of an INSERT. The same trigger answers both. |

## Not proven yet

| What | Why, and what is ready |
|---|---|
| Speed of the doctor list, p95 of 200 runs under 50 ms | Needs a quiet PC. Ready and never run: `H:/WORK/AZMION/wp08-scratch/speed-doctors.sh` (20, 200 and 1,000 doctors, with EXPLAIN ANALYZE). An earlier measure on a busy PC with 1,000 doctors (`W11-C-measure2`): first page p95 34.5 ms, second page p95 **50.3 ms, over the budget**, by fee 33.5 ms, by name 20.5 ms. |
| Bangla read by a native reader | Not done. |
| Screenshot rounds beside the Figma frames, `evidence/wp-11/screens/` | Not done. |
| Browser journeys over all groups on the WP-06 harness | Not done; the same journeys pass on the server side. |
| The full gate (`scripts/check.ps1`) and CI | Not run on this branch. |
| Independent rounds | Not started. |
