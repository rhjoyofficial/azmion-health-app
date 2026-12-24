# W10-E2: doctor list, doctor profile, home strip (WP-10 round 2, wave 1)

Existing tests changed
- `pages/website/stubs.test.tsx` (red commit): `doctors` and `doctor` leave STUBS, the file's own rule. On the merge no stub is left: the stub part and `site/stub-page.tsx` are gone, the file check stays.
- `pages/website/titles.test.tsx`: on the merge it is the join's version, word for word.

Test corrections as patches (out/), not committed
- `W10-E2-doctors-test-lint.patch`: `doctors.test.tsx`, 9 lint warnings (unbound method, needless void); no check changes.
- `W10-E2-doctor-titles-test.patch`: `doctor-titles.test.tsx`, its mock had no `usePage`, so it failed for a wrong reason.

Logs: out/W10-E2-red-*, -green-*, -green2-*, -join-*, -title-*. Pictures: w10e2/shots.
