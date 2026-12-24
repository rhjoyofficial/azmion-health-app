# W10-B, the doctor list and the doctor profile: how to check it

Branch wp/10-b-doctors, worktree H:/WORK/AZMION/healthcare-app-wp10-rev, database dorodi_test_wp10_doctors.
Red 35bc9b1e (three new test files alone) > code a2932338 (three files) > merge of wp/10-join a212abfb = 60e1b52b.
`git diff 35bc9b1e 60e1b52b -- <the three test files>` is empty.

## Files
- app/Modules/Web/Http/Requests/DoctorSearchRequest.php (new), Controllers/DoctorDirectoryController.php, Controllers/DoctorProfileController.php (the stubs filled in).
- tests/Support/SiteFixturesDoctors.php (the fake), tests/Feature/Web/SiteDoctorsTest.php, SiteDoctorInputTest.php.

## Runs (folder wp08-scratch/out)
- W10-B-red.txt: 132 failed, 10 passed on the stubs. Reasons: no props, 200 where a 302 is due, the contract never asked. The 10 that pass hold for a stub too (the common 404, unknown parameters, nothing private on an empty page).
- W10-B-green.txt: my 142 tests on the code, before the merge.
- On the merge: n1a 174 passed, n1b 209 passed (tests/Feature/Web, first half), n2 436 passed and 1 failed (second half, Core/Directory, SettingsReadInCodeTest: the failure is that test, expected until W10-B-lead.patch), n3 159 passed (Architecture, RouteCoverage, Ui).
- Pint (72 files) and Larastan (app/Modules/Web) green on the merge: seen in W10-B-neighbours.txt, whose test part was cut by the PC restart.
- W10-B-n1.txt and the empty lines of W10-B-mutants.txt are no result (Docker was paused); n1a, n1b and mutants2 replace them.

## Mutants (w10b-mutants.sh, w10b-mutants2.sh)
All 12 killed, each by the test written for it (reasons in out/W10-B-mutants2.txt and mutants3.txt): sex "other" accepted, body read, last day one later, UTC day instead of Dhaka, fee order unchecked, control characters pass, InvalidListQuery not caught, always indexed, low data ignored, address from the typed id, BMDC number in the head, refused cursor kept.

## Lead patch
out/W10-B-lead.patch is made against wp/10-join 56927086 (181 to 179), not against my head (189 there).

## Choices, confirmed by the lead
- A refused filter also drops the cursor: it is a place in the list of the old filters. Wider than decision 8 word for word.
- A lowest fee above the highest drops both.
- The description of a profile's head equals its title ("Dr. Name, Speciality"); group C words it.

## Not proven
- The real directory of WP-11: only the fake was asked. The private marks (contact phone, waiting bio) are kept beside the fake, so that test has its real weight only once the binding is in; run SiteDoctorsTest's list of marks against it in the PR that merges second.
- No browser was opened on the pages with these props; the props were held against types/site-pages.d.ts by the contract reader (key sets, not values).
