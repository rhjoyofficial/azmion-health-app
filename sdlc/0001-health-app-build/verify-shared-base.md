# Verify: shared base of WP-08 and WP-09 (six Core and kit pieces)

- Change folder: `sdlc/0001-health-app-build/`. Reads plan-WP-08.md and plan-WP-09.md, section "Shared base" of each. Where the two differ, the wording of plan-WP-09 was followed (it is the more exact one); every choice is listed under "Choices and departures".
- Branch checked: `wp/08-09-shared-base`, cut from `d91c3c4`, worktree `H:/WORK/AZMION/healthcare-app-wp08`. The gate ran on code head **66f9708**. This file is in the commit after it (a document only). The branch is pushed. It is not merged into `wp/08-accounts` or `wp/09-admin-core`, and no PR is open.
- Checked on Joy's PC on 17 Dec 2026. PHP ran only in one-off containers of this worktree (`run --rm --no-deps`), on the test database `dorodi_test_shared` (the parallel run makes `dorodi_test_shared_test_N`). The dev database `dorodi`, the databases `dorodi_verify07_*` and the container `verify07-http` were not touched.
- Every piece was built test first: the failing test committed (Pint run on it first), then the code with no test file changed. Proof, for every code commit, the number of test files (`apps/server/tests/**`, `*.test.ts`, `*.test.tsx`) it changes:

```
5ae1f25 test files changed: 0
4309349 test files changed: 0
737c498 test files changed: 0
cde592f test files changed: 0
425a566 test files changed: 0
62d651c test files changed: 0
089821e test files changed: 0
d084820 test files changed: 0
66f9708 test files changed: 0
```

- Two test-only corrections were made BEFORE their code commit, each still failing when committed: `859affd` (piece 4: the Bangla case looked for the menu by its English name) and `3811436` (piece 6: the tests named no language, and used `assertSessionHasErrors()` between two requests). Neither changed what is tested.
- No commit carries an AI line or trailer (`git log` of the branch searched for "co-authored", "claude", "anthropic", "generated with": 0 hits), and no commit message holds an em dash (0 hits).

## The gate (literal output)

Command: `pwsh -NoProfile -File scripts/check.ps1 -ServerPath H:/WORK/AZMION/healthcare-app-wp08 -EnvFile H:/WORK/AZMION/healthcare-app-2026-12-03/infra/local/.env -TestDatabase dorodi_test_shared`, exit code read from `$LASTEXITCODE` after the run ended. One run, no rerun needed.

Summary lines of the run, in order:

```
161 tables, 1384 columns: apps\server\tests\Schema\spec02-columns.json matches spec/02
196 spec rows, 209 keys: apps\server\tests\Schema\spec08-settings.json matches spec/08
16 modules, 172 spec rows: apps\server\tests\Schema\spec03-permissions.json matches spec/03
Finished in 1045ms on 295 files using 4 threads.
 Test Files  70 passed (70)
      Tests  680 passed (680)
 Test Files  7 passed (7)
      Tests  226 passed (226)
✓ built in 30.94s
    PASS   ......................................................... 983 files
 [OK] No errors
OK: composer dump-autoload --no-dev has no Database\Sample; the dev autoloader has it.
```

Last lines of the run:

```
  Tests:    4307 passed (32586 assertions)
  Duration: 414.31s

  Parallel: 12 processes


ALL CHECKS PASSED
GATE_EXIT=0
```

Test counts, before (the same gate on `d91c3c4`, green, exit 0) and after:

- PHP (Pest, PostgreSQL 18, parallel): 4030 passed (31545 assertions) before, **4307 passed (32586 assertions)** after: 277 more.
- JS (jsdom): 69 files, 668 tests before; **70 files, 680 tests** after.
- Browser (Chromium): 7 files, 226 tests before and after (two existing files changed, no new test).
- Pint 958 files before, 983 after. Larastan level 7: no errors, before and after.

## Each piece: its tests, run once serially (literal output)

All in the app image on `dorodi_test_shared`, one command after the other, after the gate.

1. Acting-for with a scope. `php artisan test --compact tests/Unit/Core/Auth tests/Architecture`

```
  Tests:    71 passed (130 assertions)
  Duration: 89.82s
```

2. `ImageReencoder`. `php artisan test --compact tests/Unit/Core/Files` (the three new files `ImageReencoderTest.php` 31, `ImageReencoderHostileTest.php` 70, `ImageReencoderExifTest.php` 61, and the older Files tests)

```
  Tests:    499 passed (891 assertions)
  Duration: 92.63s
```

3. Display names. `php artisan test --compact tests/Feature/Core/Auth/DisplayNamesTest.php`

```
  Tests:    11 passed (38 assertions)
  Duration: 7.24s
```

4. Admin menu registry. `php artisan test --compact tests/Feature/Admin/AdminNavTest.php`

```
  Tests:    19 passed (271 assertions)
  Duration: 8.17s
```

and `pnpm exec vp test run --project unit resources/js/kit/navigation/admin-nav.test.tsx resources/js/kit/i18n/i18n-keys.test.ts`

```
 Test Files  2 passed (2)
      Tests  30 passed (30)
```

5. `AreaTree`. `php artisan test --compact tests/Feature/Core/Areas`

```
  Tests:    12 passed (45 assertions)
  Duration: 6.55s
```

6. `ETag` and `stale_write`. `php artisan test --compact tests/Unit/Core/Http tests/Feature/Core/Http/ETagTest.php tests/Feature/Core/Http/StaleWriteTest.php tests/Feature/Schema/Concurrency/StaleWriteRaceTest.php` (10 + 24 + 11 + 5)

```
  Tests:    50 passed (151 assertions)
  Duration: 16.30s
```

The race test forks two processes, each with its own database connection and real commits, at READ COMMITTED and at REPEATABLE READ: of two saves from the same page exactly one passes (`['ok', 'stale_write']`). Its last case is a counter-proof: the same two saves comparing before the lock both pass, and the second writes over the first.

## The planted violations

Piece 1, the rule "nobody asks acting-for without a scope" (`tests/Architecture/RulesTest.php`). A file `app/Modules/Accounts/Policies/PlantedScopePolicy.php` was added with one call without a scope and one with `'*'`, the rule was run, and the file and its folder were removed again:

```
   FAILED  Tests\Architecture\RulesTest > nobody asks "acting for" without a…
  Failed asserting that two arrays are identical.
  -Array &0 []
  +Array &0 [
  +    0 => 'app/Modules/Accounts/Policies/PlantedScopePolicy.php:15 ->actingFor() has no scope argument',
  +    1 => 'app/Modules/Accounts/Policies/PlantedScopePolicy.php:15 ->actingFor() has an empty or wildcard scope ('*')',
  +]

  Tests:    1 failed, 1 passed (3 assertions)
```

After removing it: `Tests:    2 passed (3 assertions)`. The rule also proves itself on every run against the fixture `tests/Fixtures/Architecture/ScopelessActingFor.php` (13 planted bad lines, all must be found).

Piece 4, the menu against the routes (not asked for by the brief, done to see the test has teeth). Two items were added under `reports` in `admin-nav.ts`, one showing with a weaker key than its route asks, one pointing at a route that does not exist; the file was put back with `git checkout`:

```
   FAILED  Tests\Feature\Admin\AdminNavTest > it points every item at a page…
  reports > planted-weaker: the item shows with foundation.menus.read_own, the route asks for accounts.devices.manage_own
   FAILED  Tests\Feature\Admin\AdminNavTest > it lists exactly the pages of…
  Tests:    2 failed, 17 passed (289 assertions)
```

(The run stops at the first bad item of that test, so the missing route of the second planted item is not in this output; the list test names both.)

## Security review of piece 2, `ImageReencoder` (four points)

Each point was a claim from a review, settled the same way: try to reproduce with a crafted file, commit the failing test, then the fix with the test unchanged. The post-decode check of the decoded size was kept throughout. The probes are small PHP scripts run in the app image against GD itself (kept outside the repo).

**1. Two readers, two sizes (parser differential). REPRODUCED.** Probe output, raw GD, no re-encoder:

```
A tem       header=64x64 decoded=6000x6000 peak=140.7 MB
B two sofs  header=64x64 decoded=false peak=0.0 MB
C gap       header=6000x6000 decoded=6000x6000 peak=140.7 MB
big plain   header=6000x6000 decoded=6000x6000 peak=140.7 MB
```

- A JPEG with a marker that has no length (TEM) before its real frame header shows PHP 64 x 64 and makes GD allocate for 6000 x 6000. RST0 and RST7 behave the same in the test.
- "Two frame headers, small then large" did NOT reproduce: libjpeg refuses a second frame header itself (`decoded=false`). The test is kept as a guard.
- Test `2c485d1` (failing: 18 failed, 36 passed), fix `737c498`: `JpegStructure` walks the markers strictly; its size must equal PHP's header size; the decoded size is still checked afterwards.

**2. Memory the budget did not count. REPRODUCED by measurement.** Recorded during the build on 4000 x 3000 (probe not re-run for this file): baseline JPEG, PHP +46.9 MB, outside PHP 1.0 MB; progressive JPEG, PHP +46.9 MB, outside PHP 35.4 MB (3.09 bytes a pixel at 4:2:0); PNG, PHP +81.3 MB, outside PHP 0.5 MB. Before the fix the tests saw 129, 154 and 200 MB allocated where the header should have refused.

- Fix `737c498`: frame type, sampling and first scan are read and the coefficient memory is counted; a lower ceiling for multi-scan JPEGs (`MAX_MULTISCAN_PIXELS`, 4096 x 4096); `MAX_DECODE_PIXELS` lowered to 6144 x 4096; one working budget `MAX_WORKING_BYTES` of 256 MiB for inside plus outside PHP; a JPEG with four colour components (CMYK) is refused as `type`, because no caller needs one.
- Found while answering it: a PNG with compressed text chunks. Probe output:

```
file 0.44 MB, 60 zTXt chunks of 7.9 MB each when inflated
decoded=16x16 php peak=+0.0 MB process high-water=+467.1 MB (hwm 502.5, rss before 35.5)
```

Fix in the same commit: `PngStructure` gives the decoder only `IHDR`, `PLTE`, `tRNS`, `IDAT`, `IEND`, each with its checksum verified.

**3. CPU through the number of scans. REPRODUCED.** Probe output:

```
1024x1024 real file: 6734 bytes, 10 scans; last scan 12 bytes; hostile: 30.0 KB with 2010 scans
  real     decoded=1024x1024 wall=0.01s cpu=0.00s
  hostile  decoded=1024x1024 wall=1.88s cpu=1.88s
4096x4096 real file: 99002 bytes, 10 scans; last scan 33 bytes; hostile: 106.3 KB with 310 scans
  real     decoded=4096x4096 wall=0.15s cpu=0.08s
  hostile  decoded=4096x4096 wall=4.42s cpu=4.35s
```

- Test `6133a23` (failing: 9 failed, 61 passed), fix `cde592f`: the walk goes on to the end marker, scan data is skipped by the rules of the format, at most `MAX_JPEG_SCANS = 32` scans for a multi-scan JPEG and exactly one for a single-scan JPEG, only table, comment and application segments between scans, a JPEG cut short is refused, and the decoder gets the bytes only up to the end marker.
- Why 32: real encoders write 10 to about 14 scans; 32 scans of the largest allowed multi-scan picture (16.8 megapixels) is about half a second at the measured 0.85 ms a scan and megapixel. No separate "scans times pixels" cap: the scan limit and the pixel ceiling already bound the product.
- After the fix: hostile and original tests together `Tests:    101 passed (391 assertions)`; the thousand-scan file is refused in 0.18 s.

**4. Hostile EXIF block. REPRODUCED in part.** The re-encoder gave the upload to PHP's exif extension to learn the orientation. Probe output, the extension alone (time, memory inside PHP, memory of the process, warnings, what it reports):

```
case                                                                  ms    php MB   proc MB  warn  Orientation
A normal, orientation 6                                              0.3       0.0       0.3     0  6
B IFD0 offset far outside the block                                  0.0       0.0       0.1     1  none (array of 7)
C next-IFD points back at IFD0 (loop)                                0.0       0.0       0.0     0  6
D Exif sub-IFD pointer points at IFD0 (recursion)                    0.0       0.0       0.0     1  6
E claims 65535 entries in a 40 byte block                            0.0       0.0       0.0     1  none (array of 7)
F 400 tags sharing one 60000 byte value (64836 byte block)          27.6      47.1      46.9     0  6
G the F block 200 times (12.4 MB of APP1)                           41.9      71.8      70.6     0  6
H a BYTE value with count 0xFFFFFFFF                                 0.0       0.0       0.0     1  6
I1 Orientation as ASCII text                                         0.0       0.0       0.0     0  "6"
I2 Orientation as two SHORTs                                         0.0       0.0       0.0     0  [6,8]
I3 Orientation as a RATIONAL at a bad offset                         0.0       0.0       0.0     1  none (array of 7)
I4 Orientation 9 (not a value)                                       0.0       0.0       0.0     0  9
I5 Orientation twice: 6 then 3                                       0.0       0.0       0.0     0  3
K thumbnail offset and length far outside                            0.0       0.0       0.0     0  6
L1 Exif header and nothing else                                      0.0       0.0       0.0     1  none (array of 7)
L2 wrong TIFF magic                                                  0.0       0.0       0.0     1  none (array of 7)
M 60 nested sub-IFDs                                                 0.0       0.0       0.0     1  6
N 5000 small EXIF blocks of 101 tags (5.9 MB)                        7.4      12.2      10.4     0  6
O Canon MakerNote and UserComment with bad offsets                   0.0       0.0       0.0     1  6
```

- NOT reproduced: an exception (the call was silenced and wrapped), a hang or a long run (42 ms for 12 MB of EXIF blocks; loops and nesting are cut by the extension's own limits).
- Reproduced: memory nobody budgeted. One 64 KB block of 400 tags that all point at the same 60000 bytes made PHP hold 47 MB; with 1000 tags the failing test measured **101.8 MB** for a 32 x 16 picture. It did not grow with more blocks (200 such blocks: 72 MB) and it is inside `memory_limit`, so it is waste and a way to push one request over its limit, not a way to take the server down. Where the extension's own upper bound lies was not looked for.
- Reproduced: nine of the blocks raise a warning; on a host that turns every warning into an exception the orientation was lost; with two Orientation entries the last one won.
- Test `3c4e7aa` (failing: `Tests:    26 failed, 35 passed (91 assertions)`), fix `66f9708`: `JpegStructure` reads the one number itself, from the first `APP1` segment that starts with the EXIF name, its first directory only, the Orientation entry as one SHORT from 1 to 8, in either byte order. No offset is followed, no value is copied, the extension is no longer called by the class. A bad block means "no orientation", never a refusal. After the fix the same files cost under 4 MB and raise no warning (`tests/Unit/Core/Files`: 499 passed).

Chosen not to do, with the reason:

- Fill bytes (`FF FF`) between JPEG segments are refused although the format allows them. Strictness is the protection; no real camera file with fill bytes was seen. If one turns up, the walk can skip them the way libjpeg does.
- The cost of the most expensive possible single scan was not measured (the measurement repeats a cheap scan). The pixel ceiling bounds it.
- `gd.jpeg_ignore_warning` is left at its default.
- No global limit on how many re-encodes run at once. The README gives the deploy rule (workers times 256 MiB); the repo has no container memory limit or worker count to size against (`infra/` holds only the local stack).
- An EXIF block split over several segments, or an orientation that lives only in a sub-directory, is read as "no orientation". Cameras do not write it that way.

## Choices and departures

Piece 1:

- `BasePolicy::actingFor()` answers false for a scope that is not a plain lower-case word before it asks the resolver (a runtime guard on top of the source scan).
- The source scan accepts a variable or a constant as the scope; it refuses a missing, empty or `'*'` scope.

Piece 2 (plan-WP-09 wording):

- The type comes from the 8 signature bytes only. A picture that carries a PDF or a script further in is re-encoded (only pixels come out), not refused; `FileStore::store()` still refuses it.
- The output type is the input type. JPEG quality 85.
- Ceilings and the working budget as in the security section; CMYK refused as `type`; a JPEG cut short refused.
- New refusal reasons on `FileRefused`: `image_too_small`, `image_too_large`, `image_unreadable`.
- The class no longer needs the `exif` extension; the tests still use it to check their own fixtures, so it stays in the image and in CI (the CI extension list did not name it; added on this branch).

Piece 3:

- Two resolvers for one account kind: the last one registered wins (no exception), and a test holds that the app's own tags name each kind once. Reason: a work package's test fake for `patient` must not collide with another work package's real resolver after the merge.
- `labels()` costs one `users` query plus one `namesFor()` a kind. The plan said "one query per kind"; the extra query finds the kinds.
- The fallback for the trail is the short id text, not null.
- The `#[Bind]` attribute on `AuditActorLabels` was removed; the binding is in `CoreServiceProvider` with the other one.

Piece 4:

- `NavNode` gains `permissions` (any one of the keys shows the item; an empty list shows to nobody). The single `permission` field of the other menus stays.
- An item's key must be exactly what its route asks with `can:` (stricter than "never weaker"). A page guarded another way has to be taught to `adminNavRouteKeys()`; until then the test fails for it.
- The first-level groups of CR-15 are in the tree with no items; an empty group is not shown. Home and Security stay on the first level, as in WP-07.
- `AdminNavTest` reads `admin-nav.ts` as text, so the tree must stay plain data. Ten negative cases hold the reader.
- `admin_nav.security` is a new word (the WP-07 menu used `auth.security.title`). 33 words moved from `nav.admin.*`.
- A kit readme did not exist; `resources/js/kit/README.md` is new and holds the contract.

Piece 5:

- `inCoverage` is the stored flag on every level, a plain bool. A district or a division carries whatever WP-09 keeps there; the reader does not work it out.
- `AreaNode` and `UpazilaPlace` turn into plain arrays and back, so WP-09's cache can hold them.
- One test line names the bound class (`PlainAreaTree`); WP-09 changes that line when it binds its cached reader.

Piece 6 (plan-WP-09 wording):

- `ETag::touch()` is an addition: one way to move `updated_at` forward in SQL, at least one microsecond, so no Action writes the time through the query builder.
- `key:` names the key column when it is not `id` (`staff_profiles.user_id`).
- `check()` refuses a missing version as stale. The 428 `precondition_required` of plan-WP-08 decision 8 is NOT in the base: `ETag::sent()` gives null and the API route answers 428 itself.
- An Inertia form gets 409 with `X-Inertia-Redirect` to its own page (checked in the Inertia v3 client source: a 409 with that header makes the client visit the URL), with the words flashed as `errors.stale_write` and a toast. The plan said "409 with the fresh values"; this is how the fresh values arrive.
- The row version covers the table name as well as the id and the time.
- `StaleWrite` has its own small same-site check of the Referer, a copy of the one in `InvalidListQuery` (private there); the two were not merged, to keep the change inside the six pieces.

## Found in WP-07 code or the environment (reported, not fixed unless a piece needed it)

- A fresh worktree fails the gate at `tsc` until `php artisan wayfinder:generate --with-form` has run once.
- `kit/theme/kit-root-fallback.test.tsx > does not throw from preloadMessages` timed out once under load in a baseline run (5501 ms) and passes alone. During piece 4 one JS run made beside a PHP run showed 1 failed of 680 that was not identified; the rerun and the gate were 680 of 680.
- The browser test count is 226, not 223.
- CI did not name the `exif` extension (now added).
- plan-WP-08 says WP-07 left a patient binding of `AccountDisplayName` in Accounts. There is none.
- `SignUpController`, `SignUpDetailsRequest` and `ConsentPages` in Accounts mention areas. Not inspected; WP-09's rule "no module reads `areas` except through `AreaTree`" will meet them.
- `TestResponse::assertSessionHasErrors()` between two requests empties the error bag for the next request when session serialisation is `json` (the test session is started twice). A test trap, not an app bug.
- The app answers in Bangla when a request names no language, and the API has no language of its own yet.

## Not checked

- No stale save was run end to end in a real browser: no form uses `ETag` yet. The server answer and the follow-up page are tested through HTTP; that the Inertia client follows `X-Inertia-Redirect` was read in its source, not seen in a browser.
- `ETag` was run against `areas`, `users` and a temporary table. Not against `roles`, `persons` or `staff_profiles` (the last does not exist yet), and not against a table with an UPDATE trigger that refuses a no-op.
- The working budget of the re-encoder was not sized against a real server: there is no container memory limit or worker count in the repo.
- The memory probe of point 2 was not re-run for this file; its numbers are from the build.
- Every test picture is made by GD or by hand in the tests. No file from a real phone was run through the re-encoder.
- `AreaTree` was run on the seed (9 rows) plus 5 test rows, not on the full list of about 500 upazilas; no timing.
- The admin menu was not opened in a browser by hand. The browser suite renders the admin pages with it (226 passed).
- The GitHub CI run of the pushed branch was not looked at.
- Neither work package was merged or rebased onto this base, so "WP-08 and WP-09 build on it without change" is not proven here.
- The whole suite was not run serially, only the new tests (as the brief asked); the gate ran it in 12 processes.
