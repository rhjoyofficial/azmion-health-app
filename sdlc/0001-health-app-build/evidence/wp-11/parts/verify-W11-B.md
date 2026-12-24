# Verify W11-B, the review of a doctor's application, and the PDF viewer

Branch wp/11-b-review, joined with wp/11-doctors (6efa0c68) in 5b0d5b1f. The lead's own files are changed only by out/W11-B-lead.patch; every run below had it in the tree.

## Red, then code
- Viewer: 8b1d4169 + 9329bbdb > 7ab85476. Fault found by the security check: a lost picture was forgotten when the page was drawn again. 93c5922e (3 of 5 red) > 2439b3b7. Out: W11-B-viewer-loss-red.txt, -green.txt (browser 42), -types.txt, -types2.txt (unit 30, lint, types).
- Actions, jobs, words: a58ea5bb (180 cases) > b7693fb3. 175 green; 5 cases were wrong, not the code: W11-B-test-corrections.patch (3 files), green with it (W11-B-actions-green2.txt 66, W11-B-http-red.txt first part 92).
- React pages: 305398b6 > f07ae1c4. Unit 170, types, lint (W11-B-pages-green.txt); pictures and contrast 0962b42d, 116 (W11-B-pages-browser1.txt).
- Routes: 2324a41f. Code 4a92272c. Red run in the table below (404, and the small copy of a photo that stays).
- Both files of a photo, races: a11d3583. What a reviewer did not see: 923ad743. Results in the table below.

## The independent review (review-W11-B/REPORT.md) and the repair
Red: cc3c9baf (server, races), f6f4e775 (pages), 6492cf8b (renewal with another number, tabs, races with the real Actions). Code: 4a92272c, 8a069a9f.
- H1: nobody is approved, and no renewal of a working doctor is accepted, with a registration that shows another number than the claimed one. One rule, RegistrationNumber::differs(), asked of the registration that stands AFTER the choices, and on an approval once more after they are written. On an application the words ask the doctor to correct one of the two, on a working doctor they ask the reviewer to correct the BMDC number first. A registration sent WITHOUT a number is not refused; the page says it in words. Status alone counts as "accepted": verified_by and verified_at stay on a document that waits again, the page says "accepted before".
- H2: doctors.document_max_valid_years (6, an ASSUMPTION Joy has to confirm) holds for every end. The dates of an accepted document can be corrected (same key, second step, reason, version, audit of both sides); a day that is over ends the document in the same transaction; the tab lists what is left after the last day. An ended document is not brought back, that takes a new one.
- M1 the list "documents missing" shows the documents. M2 the expiry job runs every hour, a failure is an error line and one notice a day to OPS and ADM. The public list asks for the date itself since C3. M3 the correction of the number needs the version; the answer and the tab say when the accepted registration shows another number. M4 a first approval counts only while its giver is active and holds the key; the decision and the page ask ApprovalRound. M5 a new speciality other than general practice needs the documents the list asks for it, accepted and not over; one held already is not asked again. M6 one test reads both entries of the schedule.
- L1 the primary speciality is held by a shared lock in the approval and in RecomputeBookability. L2 the second person sees the dates the first one typed. L3 and L5 every choice is checked before the first of two approvals is kept, and only one registration or NID can be accepted. L4 an accepted document that is over never counts for an approval. L6 and L7 a clash is told only when the last day came nearer, and only for the times after it. L8 the key is asked again from the tables behind the lock, in every Action of the review. L9 "You have not opened this document" beside the choice, no refusal. L10 no address to save on the own record or a doctor who left, no file of an erased application. L11 old documents are folded away; the number of questions does not grow with them.
- L1 holds at READ COMMITTED, the level of the app; a shared lock writes nothing, so REPEATABLE READ would not see it. The catalogue takes the speciality and then the doctors, the review the other way round: a deadlock ends one of them and its transaction runs again (3 attempts).

## Found by the first runs and repaired
- In the code: the types of the review pages (ffd4c732), and a role looked up through the model of another module, which the architecture rule forbids (658b99f9).
- In the tests, not the code: a page read as JSON, a refused statement without a savepoint, a number typed with a space, a renewal of another number from before that rule, no published text for the consent in the races, the SQLSTATE behind a nested transaction, one pinned count of the settings (151 of class none).
- Race 22 with the real duty switch: a doctor who goes on duty first cannot be marked as left (`on_shift_now`), and stays on duty. Before, a stand-in hid that the other order needs a shift that has not begun.
- Without its own lock in the expiry job race 21 stays green (the trigger of the documents locks the row too); race 16 is the red one of that run.

## Release conditions and open points
- **M8 is a release condition of group 3b**: the page promises a day of erasure and nothing erases yet (PruneRejectedApplicationsJob, PruneDoctorDraftsJob). No release before both run.
- M7 (a page added while the reviewer has the document open): met by the merge of A2, PageAddedLaterTest is green with it.
- Race 17, 21 and 22 use the real SetDutyStatus, race L1 the real SaveSpeciality, race 30 the real SubmitProfileChange. A stand-in: the publish of E1 (its locks and versions) and the WIPE, open until group 3b.
- Whether 6 years is the right limit: Joy or the medical lead.

## Runs (runs-W11-B.sh, out/W11-B-*.txt)
<!-- runs -->
- unit-red: Tests 19 failed | 111 passed (130), exit 1, commit c3272059
- http-red: Tests: 109 failed, 15 passed (141 assertions), exit 1, commit c3272059
- open-red: Tests: 4 failed, 1 passed (48 assertions), exit 1, commit 5088f1a0
- repair-red1: Tests: 29 failed, 26 passed (165 assertions), exit 2, commit 658b99f9
- repair-red2: Tests: 28 failed, 173 passed (967 assertions), exit 2, commit 99f632c4
- race-1-27-red: Tests: 10 failed (25 assertions), exit 1, commit 99f632c4
- race-2-red: Tests: 2 failed (4 assertions), exit 1, commit 99f632c4
- race-16-21-red: Tests: 1 failed, 7 passed (46 assertions), exit 1, commit 99f632c4
- race-17-22-red: Tests: 5 failed, 3 passed (24 assertions), exit 1, commit 99f632c4
- race-30-red: Tests: 2 failed, 2 passed (12 assertions), exit 1, commit 99f632c4
- race-37-red: Tests: 1 failed, 3 passed (20 assertions), exit 1, commit 99f632c4
- race-40-red: Tests: 1 failed, 3 passed (13 assertions), exit 1, commit 99f632c4
- race-L1-red: Tests: 3 failed (3 assertions), exit 1, commit 99f632c4
- race-L8-red: Tests: 8 failed (20 assertions), exit 1, commit 99f632c4
- http-green: Tests: 124 passed (1024 assertions), exit 0, commit 99f632c4
- page-green: Tests: 7 passed (63 assertions), exit 0, commit c576f9a0
- repair: Tests: 55 passed (304 assertions), exit 0, commit 99f632c4
- actions1: Tests: 109 passed (530 assertions), exit 0, commit 99f632c4
- actions2: Tests: 99 passed (237 assertions), exit 0, commit 84c57d68
- races: Tests: 51 passed (231 assertions), exit 0, commit 99f632c4
- joined1: Tests: 258 passed (1407 assertions), exit 0, commit 99f632c4
- joined2: Tests: 208 passed (2270 assertions), exit 0, commit a353c195
- joined3: Tests: 198 passed (709 assertions), exit 0, commit 99f632c4
- rules: Tests: 80 passed (1216 assertions), exit 0, commit a353c195
- larastan: [OK] No errors, exit 0, commit 99f632c4
- types: types 0, browser types 0, exit 0, commit 99f632c4
- lint: lint 0, fmt 0, exit 0, commit 99f632c4
- unit: Tests 205 passed (205), exit 0, commit 99f632c4
- pint: PASS ......................................................... 414 files, exit 0, commit 99f632c4
- browser: Tests 114 passed (114), exit 0, commit 99f632c4
- build: BUILD CHECK OK, exit 0, commit 99f632c4
<!-- /runs -->

## The seam with group A (a page added while a reviewer has the document open)
- DecideApplication compares the version of the `doctors` row in the UPDATE that takes the lock (ETag::check, after the lock on the login), and the upload moves that row: refused. Test in ChangedWhileOpenTest.
- DecideCredential compares the version of the `doctor_credentials` row in the same way, but the upload of a next picture did not move it. A2 has it now.
- My own fault, found by the check: AD-11, AD-12, the documents tab and the document types read the version AFTER the row or the pages, so a change in that gap came with a new version under old facts. Now the version is read first. Tests write in the middle of the request.
- A refused save brings the page anew, with "This changed while you had it open. Nothing was saved."

## Merge with group A, what met
- A photo is two files now: a decision about a new one left the small copy of the losing photo behind. DecideProfileChange uses DoctorPhotoFiles::removeAfterCommit.
- The languages come from SpokenLanguages. Race 30 uses the real SubmitProfileChange.

## Patch for the lead
W11-B-lead.patch: RecoveryCodeNotice, CredentialFileAnswer (a PDF for staff goes out as octet-stream), schedules (hourly at :05, 08:00 Dhaka), 13 notice texts, menu and its test, `patch` in step-up-dialog, the setting with its words and pinned numbers (233), the page types, and the new reader app/Core/Audit/AuditViewReader.php (the branch does not run without it).

## Left out
- Wait for group 3b: PruneDoctorDraftsJob, PruneRejectedApplicationsJob, the last step of "mark as left" (LeftDoctorData); the button is not offered.
- Wait for the lead's round 3: account card, look-up by phone, reset of the second step (sent as null). HistoryTab names `doctor.second_step_reset`, a guess at that audit name.
- No Figma frames exist for these pages; they are built from kit parts. Bangla for a native read: out/W11-B-bangla-native-read.txt.
