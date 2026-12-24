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

## Faults and open points

No fault of the program was found in this round. Found in the tests and the papers:

| Point | State |
|---|---|
| Nine assertions in seven committed files read stronger than they are: `->not->toContain('a', 'b')` passes as soon as one of the words is missing. Among them the phone numbers on the review pages, the reviewer's name in the copy of the data, and the two approval keys on a copied role. | Found by a mutant. The patch asks for each word by itself: `W12-DOC-lead.patch`, not committed, for the lead. Run with the patch: `4 failed, 111 passed (1608 assertions)` (`W12-lead-run`; the 4 are the reader's own masked number in the menu, no fault), and the privacy file again after a correction of the patch: `19 passed (245 assertions)` (`W12-lead-run-2`). |
| `Sample/DoctorsSampleTest`, "keeps a real picture in the vault for every document" | Green on this branch (`W12-sample`). Red on the join with the website (`N-j12-samA2`): 117 files too many. Their ids have the form that `FileStore` gives to files of the public bucket, so they are very likely the pictures of the website sample. The case should ask for the files of the vault only; to be repaired where the two meet. |
| "Rollback" and "Round 3" of the plan name 7 migrations, there are 8 | For the lead: the plan's words. |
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
