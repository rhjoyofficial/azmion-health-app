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

## Independent verification, round 1 fixes (17 Dec 2026)

An independent verifier checked the base at `c068922` and reported NOT VERIFIED: 1 HIGH (B-1), 2 MEDIUM (B-2, C-1), 15 LOW (its report: `H:/WORK/AZMION/shared-base-scratch/verify-independent/REPORT.md`, probes beside it). This section is what was done about each finding. Work log, probes and every output quoted here: `H:/WORK/AZMION/shared-base-scratch/fix-r1/` (`PROGRESS.md` first).

- Checkout `H:/WORK/AZMION/healthcare-app-basev`, branch `wp/08-09-shared-base`, from `c068922` to code head **458846d**. This section is in the commit after it (a document only). Pushed after every finding.
- PHP ran only in one-off containers of this checkout (`run --rm --no-deps`), on the database `dorodi_test_basefix` (the parallel run makes `dorodi_test_basefix_test_N`). No other database and no other checkout was touched.
- Every fix was made test first: the failing test committed (Pint run on it first), its red output kept, then the code with no test file changed. Test files changed by each code or document commit, and files outside the tests changed by each test commit:

```
1e457dc test files changed: 0     (B-1 fix)
79ff1e1 test files changed: 0     (B-2 fix)
14e84a9 test files changed: 0     (B-2, README numbers)
7391d5a test files changed: 0     (C-1 fix)
6ca9899 test files changed: 0     (C-3 fix)
458846d test files changed: 0     (README, C-2 and F-1 to F-3)
3285b56 files outside tests: 0    (B-1 test)
db09892 files outside tests: 0    (B-2 test)
8055df6 files outside tests: 0    (C-1, a test helper corrected before the fix)
74e6b7e files outside tests: 0    (C-1 test)
a6f9a17 files outside tests: 0    (LOW: two unheld lines, the em dash)
f880b46 files outside tests: 0    (C-3 test)
```

- No commit carries an AI line or trailer (`git log c068922..HEAD` searched for "co-authored", "claude", "anthropic", "generated with": 0 hits). Added lines since `c068922`: 1761, with an em or en dash: 0; commit messages: 0.

### B-1 (HIGH). A picture file that carries more than its picture is refused, and the refusal costs the same whatever the junk

- Test `3285b56` (`tests/Unit/Core/Files/ImageReencoderJunkTest.php`, 32 cases). Red before the fix: `19 failed, 13 passed` (the files were accepted; the one-row PNG allocated 128 MB before it was refused). Fix `1e457dc`.
- The whole class of file, not the one file. A PNG: its pixel data is ONE zlib stream that must inflate to exactly the rows the header declares. `PngStructure::checkPixelStream()` inflates it once, 2 KiB of input at a time, before any decoder sees the file, and refuses at the first byte past the last row, at data after the end of the stream, and at a stream that is cut short. Before that, the structure read refuses pixel data that is larger compressed than the rows can need (rows + a quarter + 1 KiB) and a file that does not pay for its chunks in bytes (1024 chunks free, then one for each KiB of file), so thousands of empty or tiny chunks stop the read. A JPEG: the scans together get 4 bytes for each sample the frame declares (and 1 KiB), and the search for the next marker never looks further than that; segments are paid for like PNG chunks.
- Refusals for these files are `image_unreadable`. Cost of a refusal: 3 to 5 ms of CPU and no memory to speak of, for 1 MB, 2 MB, 8 MB and 20 MB of junk alike.
- Before and after, measured with the verifier's own files and runner (`probes/one.php`, a process for each file, CPU from `getrusage`, PHP peak on top of the upload, process high-water mark), "photo" limits, `memory_limit` 1G. Before: the verifier's numbers on `c068922`. After: this branch at the end (`after-b2-all.jsonl`).

```
file (photo limits, memory_limit 1G)           bytes | before     cpu ms  php MB  hwm MB | after                     cpu ms  php MB  hwm MB
x_png_idat_bomb_1024mb_out.png               1043707 | ok          2162       4     3.3 | refused image_unreadable       4       0     0.3
x_png_idat_bomb_2gb.png                      2087330 | ok          4314       6     6.1 | refused image_unreadable       3       0     0.3
x_png_idat_bomb_8192mb_out.png               8349065 | ok         17125    23.9    23.8 | refused image_unreadable       3       0     0.3
x_png_16x16_then_bomb_2048mb.png             2087413 | ok          4306       6     6.1 | refused image_unreadable       4       0     0.3
x_png_16x16_stream_end_then_2mb_idat.png     2087432 | ok            14       6     6.1 | refused image_unreadable       3       0     0.3
x_png_many_empty_idat.png                    9600558 | ok           608     9.2     9.5 | refused image_unreadable       5       0     0.3
x_png_4096x4096_one_row.png                       69 | refused image_unreadable      64     126    61.3 | refused image_unreadable       4       0     0.4
x_com_spam_10mb.jpg                         10000709 | ok          1300       0     0.8 | refused image_unreadable       3       0     0.3
x_jpeg_20mb_rst_in_scan.jpg                 20000634 | ok          1020       0     0.8 | refused image_unreadable       3       0     0.3
x_jpeg_20mb_ff00_in_scan.jpg                20000634 | ok            93       0     0.8 | refused image_unreadable       3       0     0.3
x_jpeg_20mb_zeros_in_scan.jpg               20000634 | ok            36       0     0.8 | refused image_unreadable       3       0     0.3
x_sof_says_64_data_640.jpg                     74744 | ok             6       0     0.8 | refused image_unreadable       3       0     0.3
h_6000x4000.jpg                               375630 | ok          1539     136   134.6 | ok                          1395     136   134.8
x_png_4096x4096_rgba8.png                      65299 | ok          1564     126   125.8 | ok                          1573     126   125.7
x_gray_6144x4096_data_16.jpg                     373 | ok          1505     138   136.1 | ok                          1161     138   136.3
h_noise_4096.jpg                            48140728 | ok           970     126   125.7 | ok                           830     126   125.7
```

- Nothing honest was lost. All 174 files of the verifier, under "photo" and "strict" limits (348 runs): 0 processes died; the only outcomes that changed after B-1 are 15 runs of 11 hostile files, all in the table above (some under both limits; `compare-b1.txt`). One of them is a new refusal of another kind: `x_sof_says_64_data_640.jpg`, a 640 x 480 scan under a header that says 64 x 64, is refused because its scan is larger than its declared picture can need.
- New rule a caller can meet: a real PNG or JPEG whose compressed data is larger than these bounds is refused as `image_unreadable`. No encoder writes such a file: deflate grows data that does not compress by 5 bytes in 64 KiB, and a JPEG of noise at quality 100 was measured at 2 bytes a pixel, where the bound is 4 bytes a sample (6 a pixel and more). Every honest file of the verifier has the outcome it had.

### B-2 (MEDIUM). The memory promise, restated honestly: the class works out its real peak before it starts and refuses what cannot fit

- Test `db09892` (`tests/Unit/Core/Files/ImageReencoderMemoryTest.php`, 5 cases; the child script `tests/Fixtures/Files/reencode-under-limit.php` runs one re-encode in a process of its own under a given `memory_limit`). Red before the fix: `4 failed, 1 passed`: 9 fatal errors in the sweep of limits (in `PngStructure` and in `pngPixelsOnly()`), 281 MB held for a 3800 x 3800 PNG of noise against 256, `image_unreadable` where `image_too_large` is due, 45.8 MB held to read a 16 MB file. Fix `79ff1e1`, README numbers as measured `14e84a9`.
- What changed in the promise. `MAX_WORKING_BYTES` stays 256 MiB, and it is now said plainly that it is what one re-encode uses ON TOP of the upload the caller holds. The plan now counts what it left out: the class's own copy of the file that the decoder reads from, that copy while it grows, and the new file while GD writes it. All of it is worked out from the header and the file size before anything is decoded; what does not fit the budget, or the memory the request has left, is `image_too_large`. Before the file is even read, twice its size and 4 MiB must be free.
- The lower ceiling for PNG, taken as the honest fix: for a PNG the size of the file counts (13 bytes a pixel + the file + 4 MiB must fit 256 MiB). A 4096 x 4096 PNG passes up to about 44 MiB of file, a 12 megapixel one up to about 100 MiB, a PNG of noise up to about 3900 x 3900. The verifier's two PNGs of noise (70.8 MB and 53.1 MB, 4096 x 4096) were accepted before and are refused now. A JPEG is as before, except one with bytes after its end marker (those are cut off into a copy, and the copy counts).
- The real use was brought down too, so that the plan is above what is held: `PngStructure` checksums and copies a kept chunk in pieces of 1 MiB (it held a one-chunk file three times); the class lets go of its copy as soon as the decoder is done; the new file goes from GD through `Files\PixelsOnly` in pieces of 64 KiB and exists once (it stood in an output buffer, was copied out, and copied again while it was cut down).
- Before and after, the verifier's files and runner again:

```
file (photo limits)                            bytes | before     cpu ms  php MB  hwm MB | after                     cpu ms  php MB  hwm MB
h_noise_4096.png      memory_limit 1G       70800429 | ok          4872   325.7     326 | refused image_too_large      193     124   124.1
h_noise_4096.png      memory_limit 365M     70800429 | DIED  Fatal error: Allowed memory size exhausted, ImageReencoder.php line 322 | refused image_too_large      200     124   124.1
h_noise_4096.png      memory_limit 380M     70800429 | DIED  the same                    | refused image_too_large      204     124   124.1
h_noise_4096.png      memory_limit 395M     70800429 | DIED  the same                    | refused image_too_large      226     124   124.0
h_noise_4096.png      memory_limit 350M     70800429 | refused image_too_large  195  124   124.1 | refused image_too_large      215     124   124.1
h_noise_4096_rgb.png  memory_limit 1G       53093042 | ok          5320   268.7   268.2 | refused image_too_large      130      77    75.3
h_noise_4096.jpg      memory_limit 1G       48140728 | ok           970     126   125.7 | ok                           917     126   125.7
h_noise_4096_prog444.jpg  memory_limit 1G   27670001 | ok          1486     126   157.4 | ok                          1505     126   157.5
```

- No fatal error at any limit. The verifier's five noise pictures at twelve limits from 150M to 1G: 60 runs, 0 died (`after-b2-memlimit.txt`). Fine sweeps of `memory_limit` in steps of 1 or 2 MiB across the edge between refusal and success, five pictures (PNG 700, 1536 and 2048 square, JPEG 1024 and 2048 square): 0 died, and the answers are only `refused:image_too_large` below the edge and `ok` from it (`after-b2-sweep.txt`). Before the fix a 1024 x 1024 PNG died at every limit from 16M to 26M and a JPEG at 12M (`before-b2-sweep.txt`), and the test's own sweep met 9 fatal errors.
- What is accepted stays inside the plan (noise PNG, the worst case; `after-b2-edge.txt`), and well inside 256 MiB:

```
2048 x 2048 noise PNG: file 16.0 MiB, planned  72.0 MiB, ok,      held  48.3 MiB on top of the upload
3000 x 3000 noise PNG: file 34.3 MiB, planned 149.9 MiB, ok,      held 105.0 MiB
3800 x 3800 noise PNG: file 55.1 MiB, planned 238.1 MiB, ok,      held 174.2 MiB   (before the fix: 281.5 MB held, accepted)
3900 x 3900 noise PNG: file 58.0 MiB, planned 250.6 MiB, ok,      held 180.3 MiB
3960 x 3960 noise PNG: file 59.8 MiB, planned 258.3 MiB, refused image_too_large, held 60.8 MiB
```

- The pictures themselves did not change: of the verifier's 174 files, the 183 runs that write a picture write byte for byte the file they wrote before B-2 (`compare-b2.txt` and the hashes of `out-after/` against `out-after-b2/`); only the two noise PNGs changed, to `image_too_large`.
- Sizing rule in the README, restated: PHP workers x (256 MiB + the largest upload); with less memory large pictures are refused, no request dies.
- Known and left: the refusal of a PNG that is too large for the budget is made after the structure read, so it costs one copy of the file (124 MB and 0.2 s for the 70.8 MB file; inside the budget). Refusing from the header and the file size alone, before the copy, would be cheaper; not done.

### C-1 (MEDIUM). A writer cannot forget the row version: the database moves it

- A test helper was corrected first, `8055df6` (`etagRow` in `tests/Feature/Core/Http/ETagTest.php` set a row's time by an UPDATE after the insert; it now puts it in with the INSERT; the same 45 tests passed before the fix). Test `74e6b7e`: `tests/Feature/Schema/RowVersionTest.php` (18 cases), four new cases in `tests/Feature/Schema/Concurrency/StaleWriteRaceTest.php`, `SourceScan::rowVersionCalls()`, the planted fixture `tests/Fixtures/Architecture/RowVersionCalls.php`. Fix `7391d5a`.
- The verifier's scenario S7, with real commits on two connections, at READ COMMITTED and at REPEATABLE READ (the test asserts the level with `SHOW transaction_isolation`): a query-builder write without `ETag::touch()`, committed, then a save from the page that was opened before it; and two writes that set `updated_at` from Carbon 0.7 s apart inside one second. Red before the fix (`red-c1.clean.txt`, 18 failed, 9 passed), the four S7 cases among them:

```
   FAILED  Tests\Feature\Schema\Concurrency\StaleWriteRaceTest > it refuses a save from a page older than a committed write that never called touch()   (READ COMMITTED, REPEATABLE READ)
  Expecting 'W/"a293bf2cea0af168e5095a9270766a88"' not to be 'W/"a293bf2cea0af168e5095a9270766a88"'.
   FAILED  Tests\Feature\Schema\Concurrency\StaleWriteRaceTest > it gives a new version to each of two writes that set updated_at from Carbon inside one second   (READ COMMITTED, REPEATABLE READ)
  Expecting 'W/"f7c5f4e801cbcfb28490d127596e66e7"' not to be 'W/"f7c5f4e801cbcfb28490d127596e66e7"'.
  Tests:    18 failed, 9 passed (37 assertions)
```

  Green after the fix (`green-c1.clean.txt`): `Tests:    27 passed (69 assertions)`: the version moves, the save from the older page is `stale_write`, the row keeps what the first writer wrote, at both levels.
- The choice taken (the lead's leaning, with two refinements). One helper that a migration calls, `App\Core\Database\RowVersion::guard($table, $columns = [])`. It puts the trigger `zz_row_version` on the table (BEFORE UPDATE, for each row, named to fire after every other BEFORE UPDATE trigger) with the shared function `core_row_version()`: when an UPDATE changes the row and did not move `updated_at` forward itself, `updated_at` becomes `greatest(clock_timestamp(), old value + 1 microsecond)`. A row never has a version again that it had before.
    - Refinement 1: an UPDATE that changes nothing does not move the version (`WHEN (OLD *<> NEW)`). `ETag::check()` locks the row with such an UPDATE; so do WP-08 before it computes the sharing version (the person row) and WP-09 before the staff-roles version (the user row), and the two-step guard of WP-07 (`UPDATE users SET id = id`). A trigger that moved the time on every UPDATE would make `check()` refuse every save and make those locks turn open forms stale.
    - Refinement 2, for the cost the lead named: `guard($table, ['col', ...])` fires only when one of the named columns changes, for a table that is written often for other reasons. It narrows only what the trigger adds: a writer that sets `updated_at` itself (every Eloquent save) still moves the version, so that writer must also leave `updated_at` alone.
- The check that fails the gate: `RowVersionTest` reads every `ETag::check(`, `ETag::touch(` and `ETag::of(` call in `app/` and fails when the table is not a plain string literal, when a named table has no trigger, when the trigger is switched off, or when another BEFORE UPDATE trigger sorts after it. Proven on the planted fixture (8 calls read with their table, 8 calls that hide it, at their lines) and on a scratch table for each of the four failures.
- Which tables the two plans guard, which are hot, and what the owners do:
    - `areas` (WP-09; cold): guarded by the base, migration `2026_12_16_002100_guard_areas_row_version`. Nothing to do.
    - `persons` (WP-08, the two profile routes; written by the profile save and by whatever else WP-08 and later packages write on a person): WP-08 calls `RowVersion::guard('persons')` in its own migration and names in its plan the other writers of a person row; each of them now makes an open profile form stale. If one of them is frequent and writes columns the form does not show, guard with the columns of the form.
    - `roles` (WP-09; cold): `RowVersion::guard('roles')`. The form also shows the role's grants, which are rows of another table: the trigger does not see them, so whoever writes grants (the save, and the catalogue seeder of plan-WP-09 decision 33) calls `ETag::touch('roles', $id)`.
    - `staff_profiles` (WP-09, new table, key `user_id`; cold): `RowVersion::guard('staff_profiles')` in the migration that creates it.
    - `cms_entries` (WP-09, the row version is for the order number; the hot one: publish, schedule and unpublish also write this row): guard with the columns the order form shows, and make those other writers leave `updated_at` alone, or accept that a publish makes an open order form stale.
    - `users`: no row version in either plan (its forms use set versions after a no-op lock, which the trigger lets through). It gets no trigger; a sign-in costs nothing more.
- Options not taken: a trigger on every table that has `updated_at` (171 of the 212 tables, the hot ones included; it changes what `updated_at` means everywhere to close a hole that five tables have); a separate integer version column (it changes the form of the version both plans quote, and every guarded table); a check of the catalogue inside `ETag::check()` at run time (a query on every save; the gate test says the same thing before release).
- Consequences to know: on a guarded table `updated_at` can no longer be set back or kept still while the row changes (a test puts a wanted time in with the INSERT); `touch()` stays in the save (it gives the answer its new version and writes the `Clock`'s time); a table with a generated column cannot be guarded as a whole row (PostgreSQL refuses the trigger: name the columns).
- The migration's `down()` and `up()` were rehearsed on the scratch database (`rollback-c1.txt`: trigger and function present, gone after rollback, present after migrate).

### The 15 LOW findings

- B-3 (key-colour transparency of a true-colour PNG lost when scaled down): carried to WP-09 (CMS images are the only pictures that are scaled and may be RGB with a key). The fix needs a second full-size canvas before the resample, which changes the memory plan of B-2: a design choice, not a 20-line fix.
- B-4 (cheap ways to make the class work for nothing): four of the six files are fixed by B-1 (comment flood, restart-marker flood, 800 000 empty chunks: refused in 3 to 5 ms; the 69-byte one-row PNG: refused in 4 ms with no allocation, 126 MB before). The other two are honest pictures that compress very well (373 bytes decode as 25 megapixels: 1.2 s, 138 MB, inside the budget): accepted in the class, carried to WP-08 and WP-09 as "every upload route has a rate limit".
- B-5 (a JPEG whose scan is cut short but ends with an end marker comes out grey): accepted. No safety issue; telling it from a very well compressed picture needs libjpeg's warnings, and refusing on those would also refuse real photos with harmless ones.
- B-6 (colour profile dropped, EXIF orientation read only as one SHORT, every PNG written as 8 bit RGBA, libpng's own limit on very long strips): accepted, each is by design and listed under "Choices and departures".
- C-2 (at REPEATABLE READ a save can end in SQLSTATE 40001 after both attempts): accepted for the base, written into the README (commit `458846d`). The save is made for READ COMMITTED, the server default, where the verifier measured 0 errors in 150 saves; an Action that raises the level catches the last 40001 and throws `StaleWrite` itself. Mapping every 40001 of the app to `stale_write` in the exception handler would be a design choice (other transactions fail that way too). Carried to WP-08 and WP-09 only if one of their saves raises the level; none is planned to.
- C-3, the NUL accepted after the hex: fixed. Test `f880b46` (red: 3 failed, `Failed asserting that true is false`), fix `6ca9899` (`ETag` takes only space, tab and line ends off a sent version). The other three notes of C-3: a lock taken inside a savepoint that rolls back is gone (PostgreSQL; the README already puts the save on the outermost transaction): accepted; a missing `If-Match` answers 409 and the route answers 428 itself: carried to WP-08 (its decision 8); a list of versions or `*` in `If-Match` is refused: accepted, no client of ours sends one.
- D-1 (a direct call of the resolver with a wildcard scope that is not a literal skips the guard of `BasePolicy`): carried to WP-08. The resolver it binds must answer false for every scope that is not a Scope value (its decision 3 says so), with a test that asks it `*` and `vault_*` directly. A rule that keeps `actsFor()` inside `BasePolicy` would be a design choice for both plans.
- A-2, no test held the backslash and control-character check of the Referer in `StaleWrite`: fixed, test `a6f9a17` (four cases; with the check taken out all four fail, `low-mutation2.txt`).
- A-2, no test held "a resolver may only name users of its own kind" in `KindRoutedDisplayName`: fixed, test `a6f9a17` (with the condition taken out it fails, `low-mutation.txt`).
- E-1 (a menu item pushed after the list with a weaker key than its route passes both menu tests): accepted for the base, carried to WP-09 as the owner of the menu. Display only; the server still answers 403.
- F-1 (`AccountDisplayName::for()` has no batch form): README (`458846d`): a list is named with `labels()`, never with `for()` in a loop. Carried to WP-08 and WP-09 for their list pages.
- F-2 (the router never looks at `users.status`): README (`458846d`): a resolver itself leaves out a user whose name must no longer show, and its module tests that. Carried to WP-08 (patient names) and WP-09 (staff and partner names).
- F-3 (an account nobody names and without a phone is `''`; a resolver that throws takes the page with it): README (`458846d`): the page shows its own word for an empty name, and a resolver never throws for a row that is gone. Accepted in the base.
- H, the em dash literal in `AdminNavTest.php`: fixed, `a6f9a17` (written as the escape `"\u{2014}"`; the test forbids the same character as before).
- H, the two plans are not in this branch: accepted. They live on the branches of their work packages (`plan-WP-08.md` on WP-08's, `plan-WP-09.md` on WP-09's) and meet this file when the base is merged there; a copy here would be a second version of each plan to keep in step.

### Public names, constants and limits that changed (both plans quote the old ones)

- New: `App\Core\Database\RowVersion` with `guard(string $table, array $columns = []): void`, `unguard(string $table): void`, `guards(string $table): bool`, `RowVersion::TRIGGER = 'zz_row_version'`, `RowVersion::FUNCTION = 'core_row_version'`; migration `2026_12_16_002100_guard_areas_row_version` (it sorts before the `2026_12_16_003000` of both plans).
- New rule for both plans: a table used with `ETag::check()`, `touch()` or `of()` in `app/` needs `RowVersion::guard()` in a migration, and those calls name the table as a plain string literal; else the gate fails.
- New: `PngStructure::checkPixelStream(ImageShape $shape): void`; `ImageShape::$pixelBytes` (last constructor argument, default 0); `Files\PixelsOnly` (`@internal`).
- Changed limit: `ImageReencoder::MAX_WORKING_BYTES` is still 256 MiB but now counts the class's copy of the file and the written file, and is on top of the upload. For a PNG the file size counts: plan-WP-09 must not promise that any PNG up to 4096 x 4096 passes; one above about 44 MiB of file is `image_too_large`.
- New refusals as `image_unreadable`: a PNG whose pixel stream does not end exactly with its last row, has data after it, or is larger compressed than its rows can need; a PNG or JPEG with more chunks or segments than its size pays for; a JPEG whose scans are larger than 4 bytes a declared sample.
- Changed behaviour: `ETag` no longer takes a NUL or a vertical tab off a sent version (space, tab and line ends only). On a guarded table `updated_at` only moves forward.
- Unchanged: every signature of `ETag`, `StaleWrite`, `ImageReencoder::reencode()`, `ImageLimits`, `FileRefused` and its reasons; `MAX_SIDE`, `MAX_DECODE_PIXELS`, `MAX_MULTISCAN_PIXELS`.

### The gate after the fixes (literal output)

Command: `pwsh -NoProfile -File H:/WORK/AZMION/healthcare-app-basev/scripts/check.ps1 -ServerPath H:/WORK/AZMION/healthcare-app-basev -EnvFile H:/WORK/AZMION/healthcare-app-2026-12-03/infra/local/.env -TestDatabase dorodi_test_basefix`, on code head `458846d`, exit code read from `$LASTEXITCODE` after the run ended: **0**. ONE run, at the very end (it ended on 18 Dec 2026 at 01:40), no step rerun; `kit-root-fallback.test.tsx` did not time out. Full output: `H:/WORK/AZMION/shared-base-scratch/fix-r1/gate.clean.txt`, the exit code in `gate-exit.txt`.

Summary lines of the run, in order:

```
161 tables, 1384 columns: apps\server\tests\Schema\spec02-columns.json matches spec/02
196 spec rows, 209 keys: apps\server\tests\Schema\spec08-settings.json matches spec/08
16 modules, 172 spec rows: apps\server\tests\Schema\spec03-permissions.json matches spec/03
Finished in 1368ms on 295 files using 4 threads.
 Test Files  70 passed (70)
      Tests  680 passed (680)
 Test Files  7 passed (7)
      Tests  226 passed (226)
✓ built in 30.34s
    PASS   ......................................................... 991 files
 [OK] No errors
OK: composer dump-autoload --no-dev has no Database\Sample; the dev autoloader has it.
```

Last lines of the run:

```
  Tests:    4374 passed (32770 assertions)
  Duration: 534.23s

  Parallel: 12 processes


ALL CHECKS PASSED
GATE EXIT CODE (LASTEXITCODE): 0
```

Test counts, before (the gate of this file's first part, on `66f9708`) and after:

- PHP (Pest, PostgreSQL 18, parallel): 4307 passed (32586 assertions) before, **4374 passed (32770 assertions)** after: 67 more (B-1 32, B-2 5, C-1 18 + 4, the Referer 4, display names 1, C-3 3).
- JS (jsdom): 70 files, 680 tests, before and after. Browser (Chromium): 7 files, 226 tests, before and after. No JS file was changed.
- Pint 983 files before, 991 after. Larastan level 7: no errors, before and after.

### Found on the way (reported, not fixed)

- `tests/Feature/Core/Database/PartitionsTest.php > it bounds each month` fails when it runs in ONE process after the concurrency tests of `tests/Feature/Schema` (they leave committed `audit_logs` rows of the current month, and the test expects none). Seen once, with a hand-made order (Schema before Core/Database; `neighbours-c1.clean.txt`); alone, and in the gate's order, it passes. The new race cases of this round leave no row behind (checked: 0 rows in `audit_logs` and no test area after their run).
- `tests/Feature/Core/Files/FileStoreTest.php` has 5 cases that render a page and so need the Vite manifest: in a checkout that was never built they fail with "Vite manifest not found" when run by hand; the gate builds first.

### Not checked in this round

- The fixes were not looked at by the independent verifier again; this section is the builder's own account.
- Neither work package was merged or rebased onto this base: `RowVersion::guard()` was run on `areas` and on scratch tables only, not on `persons`, `roles`, `staff_profiles` or `cms_entries`, and no real save of WP-08 or WP-09 ran against the trigger.
- The trigger's cost on a bulk UPDATE of many rows was not timed.
- `pg_dump` and restore of a database with the trigger were not run; only that the definition PostgreSQL prints for both forms of the trigger creates the same trigger again (`probe-roundtrip.txt`).
- No file from a real phone or camera was run through the re-encoder; every picture is made by GD, by hand in the tests, or by the verifier's generator. The bounds of B-1 (compressed size against declared size) were not tried against files from many real encoders.
- The memory numbers are from one PHP build (8.5.13, bundled GD, libpng 1.6.48, libjpeg-turbo, zlib 1.3.1) at `memory_limit` 1G and the limits named above; no container memory limit was set, and no two re-encodes ran at once.
- The whole suite was not run serially, only the test files each finding touches and their neighbours; the gate ran it in parallel.
- The GitHub CI run of the pushed branch was not looked at.
