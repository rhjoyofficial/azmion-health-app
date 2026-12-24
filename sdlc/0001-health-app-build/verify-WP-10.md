# Verify: WP-10, the public website (home, services, doctors, blog, questions, legal texts, health videos)

- Change folder: `sdlc/0001-health-app-build/`. Reads `plan-WP-10.md` ("Order of work", round 3; "Proof"; "Rollback").
- Branch `wp/12-r3-site`, cut from the joined branch `wp/12-website-doctors` at 9cb03875: WP-08 (accounts) and WP-11 (doctors) are in, so the pages were tested with the real sign-in and the real doctor directory.
- Checked on 24 Dec 2026 on the owner's PC. PHP ran in one-off containers of this worktree, on a copy of the code, on the databases `dorodi_test_wp10_images`, `_cms` and `_doctors`; no other database was touched.
- "Output" names a file: `x` stands for `evidence/wp-10/round-3/x.txt`. Other files are named in full. The proof texts of the parts are in `evidence/wp-10/parts/`; their numbers are of their own day and branch, before the join.
- **State: round 3 is not finished. Read "Not proven yet" before this file is used for a release.**

## 1. What this round added

| Commit | What |
|---|---|
| c1c09e1c | `SiteCacheTest`: a published version is sent at once, with a new ETag, on the page, in the list and on the home page; a draft that is only saved changes nothing |
| 6d11b67c | `SitePagesContractTest` with `Support/SitePagesContract`: every page of the website against `types/site-pages.d.ts` and `types/site-videos.d.ts`, keys and values, bn and en, normal and low data; ids and hidden marks in the body |
| 79fb7ca9 | `site-weight.browser.test.tsx` (decision 33, measure 1): it was named in the plan and did not exist |
| 5860220b | `SitePageBytesTest` (decision 33, measure 2): the home page and the video list, HTML and pictures |
| 4ea28ee9 | `tests/site/page-journeys.mjs`: nine more journeys of the served run (decision 42, 1 to 9, and the 304 of decision 7); before this only the bare address and the film were walked |
| 0fcf3ff1 | the repair of fault 1 below (`config/inertia.php`); it touches no test |

The first four commits test finished code and found no fault in it. So each test was shown to fail on code broken on purpose and put back afterwards (output `plants`):

| Broken on purpose | Literal result |
|---|---|
| a publish leaves the old version live | `SiteCacheTest`: `Failed asserting that 304 is identical to 200.` |
| the site shows the newest saved draft | `SiteCacheTest`: `Failed asserting that 200 is identical to 304.` |
| low data gets the large pictures | `SitePageBytesTest`: `Failed asserting that 44713 is equal to 33525 or is less than 33525.` |
| an unknown prop with the id of a user on the home page | `SitePagesContractTest`: 2 failed (the keys, the ids) |
| videos that nobody made public are listed | `SitePagesContractTest`: 1 failed (an id that is not public) |
| no low-data font rule in `app.css` | `site-weight.browser.test.tsx`: `AssertionError: website/home: expected true to be false` (a Bangla font was fetched in low data) (output `plantjs`) |
| 13 single faults in the props (a user in `auth`, a file id in a block, a moment where a day belongs, the sex of a doctor, a missing key and others) | cases of `SitePagesContractTest` itself, each finds its fault |

Already there and not written again: the copies case of `WebsiteSampleTest`; the video cases of `SiteHomeTest`, `SiteLinksTest`, `SitemapTest` and `SiteFrameTest`.

## 2. The lines of "Proof": kernel tests

Each file ran alone (`php artisan test --compact <file>`), all on this branch.

**The frame: no session, routes, language, cache, host, limits**

| Test file | Result | Output |
|---|---|---|
| `tests/Feature/Web/SiteGroupTest.php` | `106 passed (472 assertions)`, exit 0 | proof1 |
| `tests/Feature/Web/SiteRoutesTest.php` | `111 passed (625 assertions)`, exit 0 | proof1 |
| `tests/Feature/Web/SiteLocaleTest.php` | `31 passed (71 assertions)`, exit 0 | proof1 |
| `tests/Feature/Ui` | `100 passed (1367 assertions)`, exit 0 | proof1 |
| `tests/Feature/Web/SiteCacheTest.php` | `23 passed (139 assertions)`, exit 0 | proof1 |
| `tests/Feature/Schema/Concurrency/SiteCacheCommittedTest.php` | `1 passed (3 assertions)`, exit 0 | proof1 |
| `tests/Feature/Web/SiteHostTest.php` | `52 passed (74 assertions)`, exit 0 | proof1 |
| `tests/Feature/Web/StoreAddressTest.php` | `70 passed (159 assertions)`, exit 0 | proof1 |
| `tests/Feature/Web/SiteNotFoundTest.php` | `86 passed (425 assertions)`, exit 0 | proof1 |
| `tests/Feature/Web/SiteInputTest.php` | `112 passed (420 assertions)`, exit 0 | proof1 |
| `tests/Feature/Web/SiteDoctorInputTest.php` | `115 passed (602 assertions)`, exit 0 | proof1 |
| `tests/Feature/Web/SiteRateLimitTest.php` | `23 passed (165 assertions)`, exit 0 | proof1 |
| `tests/Feature/Web/SiteFrameTest.php` | `42 passed (140 assertions)`, exit 0 | proof1 |

**The pages from the CMS, the reader, the consent texts**

| Test file | Result | Output |
|---|---|---|
| `tests/Feature/Web/SiteHomeTest.php` | `14 passed (68 assertions)`, exit 0 | proof2 |
| `tests/Feature/Web/SiteCmsPagesTest.php` | `41 passed (123 assertions)`, exit 0 | proof2 |
| `tests/Feature/Web/SiteFaqTest.php` | `3 passed (11 assertions)`, exit 0 | proof2 |
| `tests/Feature/Web/SiteBlogTest.php` | `31 passed (141 assertions)`, exit 0 | proof2 |
| `tests/Feature/Web/SiteLegalTest.php` | `10 passed (39 assertions)`, exit 0 | proof2 |
| `tests/Feature/Web/SiteLinksTest.php` | `13 passed (124 assertions)`, exit 0 | proof2 |
| `tests/Feature/Web/Wp10QueryPlanTest.php` | `10 passed (26 assertions)`, exit 0 | proof2 |
| `tests/Feature/Admin/ReadLiveCmsListTest.php` | `26 passed (66 assertions)`, exit 0 | proof2 |
| `tests/Feature/Accounts/PublishedConsentTextsTest.php` | `4 passed (6 assertions)`, exit 0 | proof2 |

**Blog topics and the admin panel**

| Test file | Result | Output |
|---|---|---|
| `tests/Feature/Schema/Wp10SchemaTest.php` | `40 passed (115 assertions)`, exit 0 | proof2 |
| `tests/Feature/Admin/CmsTopicTest.php` | `99 passed (466 assertions)`, exit 0 | proof2 |
| `tests/Feature/Admin/CmsTopicRoutesTest.php` | `7 passed (31 assertions)`, exit 0 | proof2 |
| `tests/Feature/Schema/Concurrency/Wp10RaceTest.php` | `10 passed (20 assertions)`, exit 0 | proof2 |
| `tests/Feature/Admin/AdminNavTest.php` | `43 passed (756 assertions)`, exit 0 | proof2 |
| `tests/Feature/Admin/RecordHistoryTest.php` | `22 passed (435 assertions)`, exit 0 | proof2 |
| `tests/Feature/Admin/AdminPagesWiringTest.php` | `14 passed (184 assertions)`, exit 0 | proof2 |

**Doctors, the head, sitemap and robots, pictures, bytes, contract**

| Test file | Result | Output |
|---|---|---|
| `tests/Feature/Web/SiteDoctorsTest.php` | `27 passed (272 assertions)`, exit 0 | proof2 |
| `tests/Feature/Core/Directory` | `99 passed (320 assertions)`, exit 0 | proof2 |
| `tests/Feature/Web/SiteSeoTest.php` | `142 passed (902 assertions)`, exit 0 | proof1 |
| `tests/Feature/Web/SitemapTest.php` | `23 passed (396 assertions)`, exit 0 | proof1 |
| `tests/Feature/Web/RobotsTest.php` | `7 passed (31 assertions)`, exit 0 | proof1 |
| `tests/Feature/Admin/CmsImageVariantTest.php` | `41 passed (175 assertions)`, exit 0 | proof2 |
| `tests/Feature/Schema/FilesPictureSizeSchemaTest.php` | `12 passed (24 assertions)`, exit 0 | proof2 |
| `tests/Feature/Web/SitePageBytesTest.php` | `1 passed (73 assertions)`, exit 0 | proof1 |
| `tests/Feature/Web/SitePagesContractTest.php` | `16 passed (954 assertions)`, exit 0 | proof1 |

**Videos: data, pages, bytes on real Garage**

| Test file | Result | Output |
|---|---|---|
| `tests/Feature/Schema/Wp10VideoSchemaTest.php` | `17 passed (42 assertions)`, exit 0 | proof3 |
| `tests/Feature/Schema/EducationSchemaTest.php` | `125 passed (330 assertions)`, exit 0 | proof3 |
| `tests/Feature/Schema/SpecColumnsTest.php` | `4 passed (4 assertions)`, exit 0 | proof3 |
| `tests/Feature/Education` | `70 passed (203 assertions)`, exit 0 | proof3 |
| `tests/Feature/Web/Wp10VideoQueryPlanTest.php` | `9 passed (29 assertions)`, exit 0 | proof3 |
| `tests/Feature/Web/SiteVideosTest.php` | `75 passed (355 assertions)`, exit 0 | proof3 |
| `tests/Feature/Web/SiteVideosContractTest.php` | `4 passed (235 assertions)`, exit 0 | proof3 |
| `tests/Feature/Core/Files` | `178 passed (632 assertions)`, exit 0 | proof3 |
| `tests/Feature/Foundation/RateLimitTest.php` | `49 passed (231 assertions)`, exit 0 | proof3 |

**Sample content, route coverage, settings, architecture, the neighbours of the contract reader**

| Test file | Result | Output |
|---|---|---|
| `tests/Feature/Sample/VideoSampleTest.php` | `6 passed (106 assertions)`, exit 0 | proof3 |
| `tests/Feature/Sample/WebsiteSampleTest.php` | `9 passed (105 assertions)`, exit 0 | proof3 |
| `tests/Feature/Sample/SampleDataTest.php` | `33 passed (469 assertions)`, exit 0 | proof3 |
| `tests/Feature/Core/Sample/SampleCommandsTest.php` | `7 passed (53 assertions)`, exit 0 | proof3 |
| `tests/Feature/RouteCoverageTest.php` | `5 passed (7 assertions)`, exit 0 | proof3 |
| `tests/Feature/Core/Settings` | `287 passed (40097 assertions)`, exit 0 | proof3 |
| `tests/Feature/Accounts/AccountsPagesContractTest.php` | `6 passed (110 assertions)`, exit 0 | proof3 |
| `tests/Architecture` | `90 passed (1696 assertions)`, exit 0 | proof3 |

All of them passed. They ran before the repair 0fcf3ff1, which changes one switch of the configuration; the kernel tests run with `APP_ENV=testing`, where the dev tools were off already.

## 3. Weight, bytes and time (decision 33)

| Measure | Page | Normal | Low data | Ceiling | Output |
|---|---|---|---|---|---|
| 1. scripts, words, styles, fonts | home, bn, 360 px | 479,535 | 217,043 | 585,000 and 283,000 (until 25 Dec: 680,000 and 430,000) | `evidence/wp-10/site-weight.json`; `js`: `Tests  1 passed (1)` |
| | video list | 508,513 | 246,021 | the same | |
| | one video | 485,050 | 222,558 | the same | |
| 2. HTML and pictures | `/bn` | 44,318 | 26,872 | low data at least 25 % less | `bytes` |
| | `/en` | 40,839 | 23,393 | | |
| | `/bn/videos` | 114,605 (12 covers) | 56,231 (10 covers) | | |
| | `/en/videos` | 36,540 | 22,770 | | |
| 3. NFR-03: "Fast 4G", processor 4 times slower, until the menu answers, middle of five | `/bn` | 4,315 ms on the busy PC; **2,614 ms** with the lighter pages, below | | 3,000 ms | `journeys`, `journeys-first` |
| | `/bn/doctors` | 4,222 ms on the busy PC; **2,873 ms** with the lighter pages, below | | 3,000 ms | |

**NFR-03 was not met in the first measure.** The PC was busy with other work, so the numbers may be too high, by an unknown part. Three loads each, same day (output `time`), show where the time goes:

| `/bn`, until the menu answers | Seen, ms |
|---|---|
| no limits at all | 906, 1,244, 605 |
| 4G only | 2,737, 2,702, 2,673 |
| slow processor only | 3,995, 4,340, 4,127 |
| both | 4,789, 4,577, 4,718 |
| both, answers packed with gzip (the test server does not pack) | 4,595, 8,116, 4,154 |

The server answers in about 0.2 s. The slow processor alone goes over the ceiling: the page starts 1,088,831 bytes of script (335,549 packed). The journey stands as the plan words it, so the served run, the gate and the CI job are red until this is measured on a quiet PC and decided.

**What was done about it (24 Dec 2026).** The weights of measure 1 until then (619,396 for the home page) and the 335,549 above were those of a build with the React of a developer: the weighing build took over `NODE_ENV=test` from Vitest. That is repaired, and these are bytes of a production build:

| Script a page starts, packed, without its words | Before | Now |
|---|---|---|
| `/bn` | 247,564 in 36 files | 182,052 in 7 files |
| `/bn/doctors` | 255,313 in 36 files | 211,891 in 10 files |

- Gone from the start: the live connection (no page listens today; `lib/echo.ts` starts it for the first one that does), the toast and its library, the tooltip, the player outside the page of one video, the menus of the work areas.
- The words and the fonts a page uses anyway are named in its head (`Core/Ui/EarlyFiles`), in low data no font. Before, each font that came after the text made the phone lay out the whole page again.
- Processor time of the page until the menu is open, no throttling, medians of five, the two builds in turn, on a busy PC: `/bn` 379 to 282 ms, `/bn/doctors` 348 to 323 ms. An earlier run of the same measure, with a slightly older build and one font more: 476 to 323 and 478 to 317.
- `content-visibility` was tried and left out: 28 ms on `/bn`, nothing on `/bn/doctors`.
- `kit/test/site-weight.browser.test.tsx` holds a ceiling for every page of the website (220,000 bytes, home 190,000, 14 files) and what may never be in the start; `site/site-start.test.ts` holds the same on the imports.

**NFR-03 is met now.** Until the menu answers, middle of five:

| Measure | `/bn` before | `/bn` now | `/bn/doctors` before | `/bn/doctors` now |
|---|---|---|---|---|
| quiet PC (24 to 54 % busy), captured pages from a small server, the two builds in turn | 2,852 ms | 2,140 ms | 2,846 ms | 2,201 ms |
| the journey on the served app, PHP server, PC in use | not measured in the same minutes | 2,614 ms | not measured in the same minutes | 2,873 ms |

- The first line does not hold the time of the PHP server. That server needs 110 ms for `/bn` and 104 ms for `/bn/doctors` (middle of 40 answers, asked inside its container). Added: about 2,250 and 2,305 ms.
- On the quiet PC the old pages were under 3,000 ms too: the misses of the first measure were for a large part the busy PC. The lighter pages take about 700 ms off.
- Single loads of the journey still went over: 3,569 and 3,029 on `/bn/doctors`. On a busy PC this journey can fail again.
- The build of the first line (`d1`) is file for file that of f54d18d0. Its page named one font more.

Low data fetches no font file. Its largest picture is 13,514 bytes; the limit is `low_data.image_max_kb`. The HTML of measure 2 is counted without its script tags.

## 4. The served run

The app was served from a container (PHP's own server, 4 workers, `APP_ENV=local`, a fresh database with the sample) and walked from Windows with Chromium, the film with Google Chrome. The official starter `scripts/site-journeys.ps1` was NOT used: it needs a database that this round was not given.

| Plan | Journey | Result | Output |
|---|---|---|---|
| | the bare address opens the Bangla home page | ok | `journeys` |
| 1 | a chosen language holds, and the site can always change it, also after `POST /locale` on the sign-in page | ok | `journeys` |
| 2 | the back button shows the page, never raw data | ok | `journeys` |
| 3 | one title, one address and one description, also after a click | ok | `journeys` |
| 4 | low data asks for no font and only the smallest pictures; switched off, the font comes back without a new load | ok | `journeys` |
| 5 | large text goes on and off | ok | `journeys` |
| 6 | no host but the served one (checked in every journey) | ok | `journeys` |
| 7 | no answer of the website sets a cookie | ok | `journeys` |
| 8 | home, list, profile, book, sign-in, with the real directory | ok, with the correction below | `journeys` |
| 9 | NFR-03 | **FAILED**, section 3 | `journeys` |
| decision 7 | a page that did not change is not sent again | red `200 !== 304`, then `ok` with the repair | `304` |
| 10 | the film: piece by piece, small file for a phone and in low data | ok | `304` |

- **24 Dec 2026, on f54d18d0: `Site journeys: 11 of 11 passed`, in one go.** The table is the first run.
- That run stopped at the first failure: `Site journeys: 8 of 11 passed`. The last two were therefore walked by themselves.
- **One line of the committed journeys is wrong** (my fault; a committed test is not edited here): the phone menu holds two links to `/bn/doctors`, the menu line and the button "Book a doctor", so journey 8 stops at the first click. The results above are WITH the one-word correction in `round-3/journeys-test.patch` (`nav` in the locator of `openFromMenu`). Without it journey 8 fails.

## 5. The round trip

On `dorodi_test_wp10_images` only, on the repaired code. Output `round-trip`.

| Step | Seen |
|---|---|
| schema without the migrations of WP-10 | `7763 lines a4f42a7c4dac507cae25354affa8e130` |
| `migrate:fresh --seed` | `7816 lines 26f56ff69b526384f8b59da4537bd4b5` |
| rolled back by name, the three of the plan | `diff exit 1`: one line left, the index `files_live_key_index` |
| and the fourth, `2026_12_24_010020_add_live_key_index_to_files.php` | `without against back4: diff exit 0` |
| `migrate` again | `new against again: diff exit 0` |
| rows of `cms_entries`, `health_videos`, `files`, `doctors` before and after the way back | 38, 19, 161, 25, the same |

By an editor's Actions (not by clicks in the admin panel) and read over HTTP from the served app:

```
ok      the 16 pages in bn: all 200
ok      the 16 pages in en: all 200
ok      / without a cookie: [302,"http://127.0.0.1:58031/bn"]
ok      a new page before it is published: 404
ok      the page at the next load: 200
ok      the same page asked with its tag: 304
ok      after the next version, with the old tag: [200,true]
ok      taken back: 404
ok      a post two minutes ahead: 404
ok      it appeared by itself, after 110 to 130 seconds: true
ok      the draft mark: published, made final, published again: [true,false,true]
ok      the services after a new order: ["sample-health-worker","sample-video-consult"]
ok      a new picture and its copy: [200,200]
ok      the picture and its copy after it is deleted: [404,404]
ok      the list of the topic: [200,["/bn/blog/round-trip-post"]]
ok      the topic switched off: 404
ok      a second page of videos: 200
ok      a topic of the videos: 200
ok      two bytes of the film: [206,2]
ok      the next piece, and the page, after is_public went off: [404,404]
ok      videos switched off: list, video, menu line: [404,404,false]
ok      and on again: [200,true]
ok      the store address before and after: [null,"https://play.google.com/store/apps/details?id=com.example.roundtrip"]
ok      closed, sample mode on: [false,404,"noindex, nofollow"]
ok      the switch on, sample mode on: [false,404,"noindex, nofollow"]
ok      closed again: [false,404,"noindex, nofollow"]
ALL OF THE WALK IS AS THE PLAN SAYS
walk exit 0
refused by the guard: system.sample_mode cannot be switched off while these active rule sets are sample versions: critical_values, danger_signs, helplines, hospitals, medicine_rules
ok      the switch on, sample mode off: robots opens, the sitemap answers, no header: [true,200,null]
```

- Sample mode could not be switched off through its setting, not even after `sample:reset`: `system.sample_mode cannot be switched off while these active rule sets are sample versions`. That guard is right; the last line was read after the value was written past it, in this test database only.
- The final publish of a legal text needs a fresh second look of a signed-in administrator. Here the flag it clears was cleared by hand; `CmsLegalDraftTest` holds the real way.
- Not walked: search in the video list by hand, and a film that stops while it plays. The next piece answering 404 was seen; the words of the player are held by its jsdom tests.

## 6. The browser and script tests of the joined branch

Not run again in this round, but for the weight test. Seen in the outputs of the join (24 Dec; `out/` is `H:/WORK/AZMION/wp08-scratch/out/`):

| Run | Literal line | Output |
|---|---|---|
| jsdom | `unit1 exit 0 Tests  2009 passed (2009)`, `unit2 exit 0 Tests  1768 passed (1768)` | `out/N-j12-summary.txt` |
| Chromium | `browser exit 0 Tests  1278 passed (1278)` | `out/N-j12b-summary.txt` |
| format, lint, types | `10:42 fmt 0 lint 0 types 0` | `out/N-j13-summary.txt` |
| format, lint, types with the files of this round | `fmt check 0`, `lint 0`, `types 0`, `types browser 0` | `js` |
| Pint, Larastan | `10:57 pint 0 stan 0` | `out/N-j13-summary.txt` |

## 7. The requirements

| Requirement | Proven by | Seen |
|---|---|---|
| FR-WEB-01 the website from the CMS, no ad pixels | `SiteHomeTest`, `SiteCmsPagesTest`, `SiteFaqTest`, `SiteDoctorsTest`, `SitePagesContractTest` | served run (hosts), round trip |
| FR-WEB-02 the health blog | `SiteBlogTest`, `CmsTopicTest`, `ReadLiveCmsListTest` | round trip (publish, a post by itself, topics) |
| FR-WEB-03 legal texts marked draft | `SiteLegalTest`, `PublishedConsentTextsTest`, `CmsLegalDraftTest` (not run in this round) | round trip (the mark goes and comes back) |
| FR-WEB-06 low data | `SitePageBytesTest`, `site-weight.browser.test.tsx`, `CmsImageVariantTest` | served run |
| FR-WEB-07 large text, plain words | `SiteCacheTest` (large text), the browser tests of the pages | served run; the Bangla words are not read yet |
| FR-DOC-07, FR-BKG-01, FR-BKG-04 doctor list and profile | `SiteDoctorsTest`, `SiteDoctorInputTest`, `Core/Directory` | served run with the real directory |
| FR-EDU-01, FR-EDU-04, FR-EDU-06 public videos, health note, stream only | `SiteVideosTest`, `Education`, `Core/Files`, `Wp10VideoSchemaTest` | served run, round trip |

Pictures of the pages were made by the parts and lie in the scratch folder only (`out/W10-E1-shots`, `w10e2/shots`, `w10kf/shots`), of the days before the join. None is in the repo.

## 8. Found in this round

| # | What | State |
|---|---|---|
| 1 | With `APP_ENV=local` Inertia's dev tools were on. Every page held a new id, so no ETag ever matched, and the props of every request, signed-in pages too, were written to `storage/inertia-devtools`. Other environments were not touched by it | repaired in 0fcf3ff1; red and green in `304` |
| 2 | NFR-03 is missed (section 3) | repaired: 2,614 and 2,873 ms in the journey, less on a quiet PC |
| 3 | WP-10 has a fourth migration, `2026_12_24_010020_add_live_key_index_to_files.php`. "Rollback" and "When WP-08 merges" in the plan name three | the plan names all four since dc5750eb |
| 4 | After a rollback and `migrate`, `sample:seed` alone leaves all sample videos private (`public videos=0`); `sample:reset` and `sample:seed` bring the 17 back | to know; the plan says the flag is forgotten |
| 5 | The page's script writes the cookie `appearance` on the first visit, though nobody chose a theme (`hooks/use-appearance.tsx`). No answer sets a cookie | repaired in f1d24534: without a choice nothing is written; the journey asks for no cookie at all |
| 6 | One wrong line in the committed journeys (section 4) | repaired in the committed journeys |
| 7 | The flash of the first page could come before the page listened, and a toast said before its region stood was lost | repaired in 5b769fbe, red first |
| 8 | The page weights were those of a developer's build (section 3) | repaired in d14609c5; it has a mark in the test |

## 9. Not proven yet

| What | Who, what is needed |
|---|---|
| The test clip on a real iPhone (24a), and the number of `rate_limits.site_video` from it | the owner |
| The native read of the Bangla words (the list is in `parts/verify-W10-E1.md`) | the owner or a Bangla reader |
| The speed of the doctor list on the real directory, 200 runs, p95 against 50 ms (decision 27) | the lead, on a quiet PC |
| The full gate `scripts/check.ps1` on the final commit, the time the served run adds to it, and CI (with the WebP test of `ImageVariantsTest` there) | the lead |
| The fresh verifier rounds against the plan | the lead |
| The screenshot rounds beside the Figma frames, `screens.md`, the ticked usability checklist per page (round 3, step 2) | the lead |
| The privacy review of the two contracts. `site-pages-privacy.md` says CLEAR (22 Dec 2026) for sha256 469a637a..., and `site-pages.d.ts` has changed since; `site-videos-privacy.md` was not found | a new review of both files |
| The served run through its own starters (`site-journeys.ps1`, `ci-site-journeys.sh`) | the lead |
