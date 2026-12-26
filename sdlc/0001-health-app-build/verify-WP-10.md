# Verify: WP-10, the public website (home, services, doctors, blog, questions, legal texts, health videos)

- Change folder: `sdlc/0001-health-app-build/`. Reads `plan-WP-10.md` ("Order of work", round 3; "Proof"; "Rollback").
- Branch `wp/12-r3-site`, cut from the joined branch `wp/12-website-doctors` at 9cb03875: WP-08 (accounts) and WP-11 (doctors) are in, so the pages were tested with the real sign-in and the real doctor directory.
- Checked on 24 Dec 2026 on the owner's PC. PHP ran in one-off containers of this worktree, on a copy of the code, on the databases `dorodi_test_wp10_images`, `_cms` and `_doctors`; no other database was touched.
- "Output" names a file: `x` stands for `evidence/wp-10/round-3/x.txt`. Other files are named in full. The proof texts of the parts are in `evidence/wp-10/parts/`; their numbers are of their own day and branch, before the join.
- **Brought up to date on 25 Dec 2026** on `wp/12-r4-join`, after the final doctors package (`wp/11-r4-join`, 1cedf1c1) was merged into it (a708a9db). What ran again on that branch is section 10. Sections 1 to 6 are the round of 24 Dec, except where a line names another day.
- **State: ready for the pull request. Not ready for a release: read "Not proven yet" (section 9).**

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

The server answers in about 0.2 s. The slow processor alone goes over the ceiling: the page starts 1,088,831 bytes of script (335,549 packed). The journey stands as the plan words it, so the served run was red until the pages were made lighter, below.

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
- Single loads of the journey still went over: 3,569 and 3,029 on `/bn/doctors`. On a busy PC this journey can fail again, and on 25 Dec it did: 6,265 ms, when every journey took about ten times as long as on 24 Dec (section 10).
- The build of the first line (`d1`) is file for file that of f54d18d0. Its page named one font more.

Low data fetches no font file. Its largest picture is 13,514 bytes; the limit is `low_data.image_max_kb`. The HTML of measure 2 is counted without its script tags.

## 4. The served run

The app was served from a container (PHP's own server, 4 workers, `APP_ENV=local`, a fresh database with the sample) and walked from Windows with Chromium, the film with Google Chrome. The official starter `scripts/site-journeys.ps1` was not used in that round; it ran on 25 Dec (section 10).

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
- **One line of the committed journeys was wrong and is repaired** (5c762085, a "test:" commit): the phone menu holds two links to `/bn/doctors`, the menu line and the button "Book a doctor", so journey 8 stopped at the first click. The locator of `openFromMenu` now asks for the link in the list of the menu (`nav`), the same one word as in `round-3/journeys-test.patch`. The run of the table above had that correction by hand; the runs on f54d18d0 and of section 10 have it from the commit.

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

Not run again on 24 Dec, but for the weight test; the parts the last merge touches ran again on 25 Dec (section 10). Seen in the outputs of the join (24 Dec; `out/` is `H:/WORK/AZMION/wp08-scratch/out/`):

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

Pictures of the pages, beside the drawings, with the usability checklist: `evidence/wp-10/screens.md` (25 Dec, made from the served app of the final branch).

## 8. Found in this round

| # | What | State |
|---|---|---|
| 1 | With `APP_ENV=local` Inertia's dev tools were on. Every page held a new id, so no ETag ever matched, and the props of every request, signed-in pages too, were written to `storage/inertia-devtools`. Other environments were not touched by it | repaired in 0fcf3ff1; red and green in `304` |
| 2 | NFR-03 is missed (section 3) | repaired: 2,614 and 2,873 ms in the journey, less on a quiet PC |
| 3 | WP-10 has a fourth migration, `2026_12_24_010020_add_live_key_index_to_files.php`. "Rollback" and "When WP-08 merges" in the plan name three | the plan names all four since dc5750eb |
| 4 | After a rollback and `migrate`, `sample:seed` alone leaves all sample videos private (`public videos=0`); `sample:reset` and `sample:seed` bring the 17 back | to know; the plan says the flag is forgotten |
| 5 | The page's script writes the cookie `appearance` on the first visit, though nobody chose a theme (`hooks/use-appearance.tsx`). No answer sets a cookie | repaired in f1d24534: without a choice nothing is written; the journey asks for no cookie at all |
| 6 | One wrong line in the committed journeys (section 4) | repaired in 5c762085 |
| 7 | The flash of the first page could come before the page listened, and a toast said before its region stood was lost | repaired in 5b769fbe, red first |
| 8 | The page weights were those of a developer's build (section 3) | repaired in d14609c5; it has a mark in the test |

## 9. Not proven yet

| What | Who, what is needed |
|---|---|
| The test clip on a real iPhone (24a), and the number of `rate_limits.site_video` from it | the owner |
| The native read of the Bangla words (the list is in `parts/verify-W10-E1.md`) | the owner or a Bangla reader |
| The owner's eye on the last pictures (`evidence/wp-10/screens/`), the two video pages above all | the owner |
| Shall a doctor have a Bangla name beside the one name of today? Without it the Bangla pages show the name as the doctor wrote it, mostly in English letters (`screens.md`, R2-5) | the owner; new work if yes |
| **A hard upper limit for NFR-03 on GitHub.** There over 3,000 ms is a warning for now, not a failure (section 10, "Where NFR-03 is judged"). After the first two rounds on GitHub the limit is set from their numbers | the lead, after two rounds |
| All PHP tests and all page tests on the final head. On 27384d76 and on f7111119 the parts that the last changes can touch ran (sections 12 and 13); the whole 2,993 and 865 of section 10 are from before e23069cd | GitHub, on the final head |
| The full gate `scripts/check.ps1` on the final commit, and CI on it (with the WebP test of `CmsImageVariantTest` there) | the lead |

Closed since 24 Dec:

| What was open | Closed by |
|---|---|
| The fresh verifier round against the plan | 26 Dec, on a2d55c1a: no HIGH, no MEDIUM, nine LOW. Section 13 |
| NFR-03 with a margin, and all eleven journeys in one go | 26 Dec, quiet PC, 27384d76: 11 of 11. `/bn` 2,719 ms, `/bn/doctors` 2,672 ms, each of the ten measurements under 3,000 (section 12). The aim of 2,500 ms, which was our own and not the requirement, is not reached |
| The speed of the doctor list on the real directory, 200 runs, p95 against 50 ms (decision 27) | measured with the doctors package, two runs on a quiet PC: at 1,000 listed doctors the first page 19.4 and 18.9 ms, all orders 21 ms or less; at 20,000 listed 128 to 220 ms, over the limit, with the next step named (`verify-WP-11.md`, "The one table") |
| The privacy review of the two contracts | both CLEAR, section 11 |
| The screenshot rounds, `screens.md`, the usability checklist | `evidence/wp-10/screens.md`: six findings, one of them repaired |
| The served run through its own starters | `site-journeys.ps1` ran on 25 Dec, `ci-site-journeys.sh` on GitHub on 24 Dec, section 10 |

## 10. Again on the joined branch, 25 Dec 2026

`wp/12-r4-join` at a708a9db: the website with the final doctors package. Three files were in conflict (`app.tsx`, `site-words.json`, `surfaces.test.ts`: the words by area, which this branch already held whole); the website's side was taken. Output files: `H:/WORK/AZMION/wp08-scratch/out/W10J-<name>.txt`.

**The 2,993 PHP tests and the 865 page tests (jsdom) of this table are from before e23069cd**, the repair of `hooks/use-mobile.tsx`. No PHP file changed after them. Of the page tests, those of the website, `site`, the navigation, layouts and data of the kit ran again after the repair and passed (`last-unit`, `last-unit2`, `br-mobile`); the others did not. GitHub runs all of them again on the final head.

| What ran | Result | Output |
|---|---|---|
| PHP: `tests/Architecture`, `Core/Directory`, `Core/Files`, `Core/Http`, `Education` | `611 passed (3899 assertions)`, exit 0 | `php-core` |
| PHP: `tests/Feature/Admin`, the CMS and picture files | `427 passed (2321 assertions)`, exit 0 | `php-admin1` |
| PHP: the other files of `tests/Feature/Admin`, `RouteCoverageTest`, `RateLimitTest` | `317 passed (2664 assertions)`, exit 0 | `php-admin2` |
| PHP: `tests/Feature/Ui`, `Doctors/Directory`, the consent texts, `AccountsPagesContractTest` | `283 passed (2030 assertions)`, exit 0 | `php-ui` |
| PHP: `tests/Feature/Web`, all 36 files in two halves | `677 passed (2902 assertions)` and `678 passed (4854 assertions)`, exit 0 | `php-web1`, `php-web2` |
| production build, types | `build 0`, `types 0`, `browser types 0` | `build`, `types` |
| jsdom: pages of the website, `site`, `app` | `28 passed` files, `329 passed` tests, exit 0 | `u-site` |
| jsdom: words, theme, messages, layouts, hooks, lib | `31 passed` files, `536 passed` tests, exit 0 | `u-kit` |
| Chromium: page weight and site weight | `3 passed`, exit 0. Home 479,807 bytes and 217,315 in low data, video list 508,869 and 246,377, one video 485,369 and 222,877 (ceilings 585,000 and 283,000); the patient page 561,652 of 680,000. The two json files hold these numbers now, not those of section 3 | `last-build`, `last-weight`, `evidence/wp-10/site-weight.json` |
| Chromium: pages of the website and `site`, 5 files, with the repair of R2-1 | `287 passed`, exit 0, after the repair of the width (below) | `last-website` |
| Chromium: head, low-data font, toasts, menu, layouts, display, theme, 12 files | `189 passed`, exit 0, after a repair of the test configuration (below) | `last-kit` |
| Pint of the whole tree, Larastan, format, lint, the three spec checks | exit 0, each of them | `static` |

**The browser tests could fail by the order of loading, and this is repaired.** `app-head.browser.test.tsx` was red in the first run (`br-frame`): it plays the package `@laravel/echo-react` with `vi.mock`, the look for packages before the first test does not see that, so Vite bundled the package in the middle of the test and loaded the page again, with two copies of React. In `vite.config.ts` the package is now named under `optimizeDeps.include`. No line of the product or of a test changed. After it the file passed alone and with the others, and nothing was bundled late (`br-head`, `br-frame2`, and again in `last-kit`).

**A small fault of the page, found by a committed test and repaired.** `site-shell.browser.test.tsx`, "every control of the footer is 44 px on a phone, the switches at every width", was red in the first run (`br-website`) and in three runs after it (`br-shell`): after the change from 360 to 1280 px the footer kept its folds. All parts shared one media list in `hooks/use-mobile.tsx`. The toast region mounts a moment after the page (it is loaded since the lighter start, not carried); when it read that list after the change and before the browser had reported it, the report was used up and no part was told. For a visitor this needs a change of width in the first moment of a page. Now each listener has its own list, which nobody reads. The test is unchanged and green in three runs of three (`br-mobile`).

**The official starter, `scripts/site-journeys.ps1`, ran for the first time** (output `ps1`). It took port 58010, made its own database `dorodi_test_wp10_cms_site`, which did not exist before, filled it in 51 s, and its container was gone at the end. No other container was touched. Result: `Site journeys: 8 of 11 passed`, stopped at NFR-03 with 6,265 ms on `/bn` and 6,127 ms on `/bn/doctors`. The PC was full of other work: opening the home page took 7.7 s, on 24 Dec 0.7 s. The two journeys after the stop were walked by themselves on the same build and database, from the committed files: `a page that did not change is not sent again` ok, `a health video plays piece by piece, and a phone gets the small file` ok (output `shots`).

A second run, this time with the build the starter makes itself, ended the same way (output `ps2`): `8 of 11 passed`, NFR-03 12,291 and 8,839 ms on a PC still fuller. These two numbers say nothing about the pages, and they do not prove NFR-03 on the final branch either.

**A third run, on the quiet PC, 26 Dec 09:05** (output `quiet`, started by the lead): 8 journeys passed, then NFR-03 was red: `/bn` 2,947 ms (2,745 to 3,016), `/bn/doctors` 3,056 ms (2,714 to 3,467). The two journeys behind it did not run, because the script stopped at the first red one. Since then it goes on: a broken journey stops there, all the others run and are reported, and the exit code is 1 as before. Shown with a server that does not answer: 11 of 11 `FAILED`, exit 1 (`goon`). A foreign host is now charged to the journey that asked it, not to those behind it.

**A fourth run, on the quiet PC after the pages were made faster, 26 Dec 11:56, on 27384d76** (output `ps4`, started by the lead, PC 4 to 27 % in use): `Site journeys: 11 of 11 passed`. NFR-03: `/bn` 2,719 ms (2,637 to 2,805), `/bn/doctors` 2,672 ms (2,617 to 2,858). What was changed is in section 12.

**The starter of CI, `scripts/ci-site-journeys.sh`**: `ci.yml` calls it as the last step of the job "server". It ran on GitHub on 24 Dec for 050f12ef (run 51542321304): `Site journeys: 2 of 2 passed`, 54 s for the step, 24 minutes for the job of 40 allowed. So the missing database, the sample, the keys, the test buckets and Google Chrome are proven there. The nine page journeys came after that run and are new to GitHub; only NFR-03 depends on the speed of the machine.

**Where NFR-03 is judged (decision of the lead, 25 Dec).** The requirement is not changed: 3,000 ms, measured as in decision 33 (five first visits, the middle value, "Fast 4G", processor four times slower). A departure from decision 33 is only that GitHub does not fail on it.

- Why: the slow processor of the measure is "four times slower than this machine". The machines of GitHub are shared and have no known speed, and no number from there exists yet. The same pages needed 2,614 ms on this PC on 24 Dec and 12,291 ms on 25 Dec when it was full. A round on GitHub should not fail for that.
- On GitHub: over 3,000 ms is a warning at the top of the run. The numbers stand in the summary of the job and in `nfr03.json`. What does not depend on the machine stays hard there: the ceilings in bytes and files (`site-weight.browser.test.tsx`), which fail when the website gets heavier.
- Everywhere else, `scripts/check.ps1` included: over 3,000 ms is red, as before.
- Under both rules a page that does not open, or has no number, is red. "Only slow" is never said of a broken page.
- The switch is one variable, `SITE_READY_RULE`, which `ci.yml` sets to `warn`. Without it the rule is `fail`; an unknown word is refused. The output names the rule that was used.
- Proof: `ready-rule.test.ts`, 12 cases, 7 of them red on the rule as it was (`rule-red`), all green after (`rule-green`). The journey itself was tried on a page of three lines without the app: slow with `warn` is green with a warning, slow without the variable is red, a page without a menu is red also with `warn` (`rule-proof`).
- Open: until the hard limit for GitHub is set, a website that answers more slowly without getting heavier shows there only as a warning.

`site-start.test.ts` has a time limit of its own now, 20 s in place of 5: one case took 7.3 s on the full PC (`last-unit`). What it checks is the same.

## 11. Privacy of the two contracts (decision 39)

Both files on this branch have the sums that were read (`sha256sum`, 25 Dec). The reader wrote neither the files nor the pages. The whole texts are in `evidence/wp-10/`.

`site-videos-privacy.md`, first lines:

```
CLEAR
24 Dec 2026, sha256 of site-videos.d.ts: 35432580d33417c1fd1085511724691111663138204ad5d55a7c932317ab6898
```

0 BLOCKER, 0 HIGH, 0 MEDIUM, 2 LOW, both accepted: `SiteVideoPlay.expiresAt` is sent and no page reads it (to take out at the next change of the file); the title and the description of a video are free words of staff, which no test can judge. It holds for videos of the company only: a doctor's video needs a new read, with three duties named for WP-23.

`site-pages-privacy-2.md`, first lines:

```
CLEAR
24 Dec 2026, second read, sha256 of site-pages.d.ts: e22aa3a565f07fddaf63417b73e9efa961b15f18fca3a6795edb32e8d1d3972d
```

0 findings. It covers the three keys that changed since the first review (`site-pages-privacy.md`, 22 Dec, CLEAR for 469a637a): the width and height of a public picture, and the link "See a doctor now", which is null until the queue exists.

## 12. Faster, 26 Dec 2026 (NFR-03)

The run on the quiet PC had no margin (`/bn` 2,947 ms, `/bn/doctors` 3,056 ms), so the pages were made faster. The measure is the same as before: nothing is shown that does not answer yet. Target 2,500 ms for both pages.

**Where the time went** (`where1`, `where`: the page as measured, and in turn with one thing taken away). The answer of the server 1.2 to 1.8 s, the slow processor 0.7 to 1.7 s, the slow line 0.6 to 1.4 s on a full PC; fonts and pictures gave no steady gain.

**1. The server.** Every question to the database and the time of every part were listed (`q`, `q2`, and `q3` with a sampler):

| | `/bn` | `/bn/doctors` |
|---|---|---|
| Questions to the database | 13 in 55 to 70 ms | 9 in 30 to 55 ms |
| The texts of the page: Laravel read all 34 word files of the language with the first text | 589 ms of 1,561 | 639 ms of 1,530 |
| The rest | PHP looks for and loads about 920 files | the same |

So the database was not the cost, the words were. `WordFiles` (669d16a5) reads a word file when a text of it is asked for. Nothing is kept between two requests, so nothing has to be cleared, and no data of doctors is cached. It serves the whole app, not only the website.

It changes the translator for everything, so more than the website was run on it: `tests/Feature/Ui` 110 passed (the 10,532 texts of both languages one by one, the language switched again and again in one process), the notices, mails and SMS (`tr-notify`, `tr-accounts`) 330 and 174 passed, `tests/Architecture` 90, the website 730, the CMS 424.

**2. The stylesheet.** `css/site.css` (8c258123) is `app.css` with the utilities of the website's own files only: 74,678 bytes in place of 128,796, packed about 8 kB less (home 472,002 in place of 479,807 for the whole page).

- A class of a shared part cannot go missing unseen: `site-styles.test.ts` follows every import of every page of the website and holds the list against it, both ways. `SiteStylesTest` fails when a page of the website loads the styles of the other areas.
- Compared with ce419295 on two servers side by side: 14 pages of the website and the freeze page, Bangla and English, Light and Night, 1440 and 390 px, large text, low data, the open menu, print. 162 views, about 40,000 elements: every computed value and every pixel is the same (`pair-bn`, `pair-bn2`, `pair-en`). Six views of the first Bangla round differed: three prints read before the browser had switched to paper, one page with a relative time, two pixels of a cover twice. All six were the same in the repeat.
- From the website into the sign-in inside the page: the whole stylesheet comes before the page is shown. Watched in every frame with the stylesheet held back by 1.5 s: no frame with the sign-in and without it, also with Back and Forward; it is asked for once. The sign-in then has the same values as when it is opened by itself, and so has the website after Back. The sign-in of patients and of doctors and the error pages of the patient and staff areas are unchanged (`flash6`).

Before and after, always in one round on two servers side by side, in turn (`pace1`, `pace2`); the PC was in use, so only the difference counts:

| Middle, ms | Before (ce419295) | After step 1 | Before (ce419295) | After steps 1 and 2 |
|---|---|---|---|---|
| Answer of the server, `/bn` | 1,050 | 739 | 1,116 | 708 |
| Answer of the server, `/bn/doctors` | 934 | 631 | 1,013 | 659 |
| Until the menu is open, `/bn` | 4,050 | 3,560 | 3,909 | 3,480 |
| Until the menu is open, `/bn/doctors` | 5,106 (one slow outlier) | 3,210 | 3,786 | 3,329 |
| PC in use | 75 % | | 79 % | |

**The result on a quiet PC**, the official starter, five first visits, the middle value (26 Dec, `quiet` 09:05 and `ps4` 11:56):

| Until the menu is open, ms | Before | After steps 1 and 2 (27384d76) |
|---|---|---|
| `/bn` | 2,947 (2,745 to 3,016) | 2,719 (2,637 to 2,805) |
| `/bn/doctors` | 3,056 (2,714 to 3,467) | 2,672 (2,617 to 2,858) |

The ceiling of 3,000 ms holds in every single measurement. Our own aim of 2,500 ms is not reached.

**Tried and left out:**

- Drawing the lower parts of a page later (`content-visibility`): while they wait, a screen reader misses their headings (6 of 23 were in the accessibility tree of Chrome). Not worth it now that the ceiling holds.
- One question to the database less on the home page: about 3 ms.
- A lighter opening of the menu: the condition was 150 ms on both pages. Measured first was a menu that is not modal: no scroll lock, no focus trap, no dark layer, and the page behind it not hidden from a screen reader. That is more than may be taken away. The opening alone then took 145 in place of 270 ms on `/bn` and 152 in place of 350 on `/bn/doctors` (15 first openings each, PC 95 % in use, `open1`); in the whole measure no gain was seen (9 rounds, `menu1`). `/bn` stays under 150 ms even so, and a menu that keeps all of it would gain less, so the menu stays as it is.

**The last round, on 27384d76** (26 Dec), the parts that steps 1 and 2 can touch:

| What ran | Result | Output |
|---|---|---|
| PHP: `tests/Feature/Web`, all files in two halves | `677 passed (2902 assertions)`, exit 0; `680 passed (4884 assertions)`, exit 0 | `f-web1`, `f-web2` |
| PHP: `tests/Feature/Ui`, with the messages of the form checks in both languages | `108 passed (1413 assertions)`, exit 0 | `f-ui` |
| PHP: `Core/Notify`, the language and the errors of the API, mails and SMS | `333 passed (5065 assertions)`, exit 0 | `f-notify` |
| PHP: the notices of the accounts | `174 passed (1424 assertions)`, exit 0 | `f-accounts` |
| PHP: `tests/Feature/Admin`, the CMS files, then the three other files with CMS cases | `408 passed (2266 assertions)`, exit 0; `31 passed (161 assertions)`, exit 0 | `f-cms`, `f-cms2` |
| PHP: `Doctors/Directory`, `Education`, `Core/Http`, `Core/Directory` | `516 passed (2107 assertions)`, exit 0 | `f-dir` |
| PHP: `tests/Architecture` | `90 passed (1708 assertions)`, exit 0 | `f-arch` |
| jsdom: pages of the website, `site`, `lib`, `hooks`, `app` | `36 passed` files, `365 passed` tests, exit 0 | `f-usite` |
| jsdom: the kit parts of the website | 951 of 956 passed in 54 files, exit 1: two tests went over their limit of 5 s on the full PC, three more failed because the check of the first one was still running. The two files again, unchanged and with the same limit: `2 passed` files, `38 passed` tests, exit 0 | `f-ukit`, `f-ukit2` |
| Chromium: page weight and site weight, with a production build of their own | `2 passed` files, `3 passed` tests, exit 0 | `f-weight` |
| Chromium: pages of the website and `site` | `5 passed` files, `287 passed` tests, exit 0 | `f-bsite` |
| Chromium: head, navigation, layouts, display, theme, actions, toasts, keyboard, sign-in, patient pages | `17 passed` files, `453 passed` tests, exit 0 | `f-bkit` |
| Pint, Larastan, format, lint, types, the three spec checks | exit 0, each of them | `f-static` |

**Conditions for the release server (WP-25).** The test server stays as it is: it is slower than a release server, and nothing in the repository sets up a release server yet. Three servers with the same page, before step 1, middle of 7 answers in ms on a PC in use (`srv`):

| Server | `/up` | `/bn` | `/bn/doctors` |
|---|---|---|---|
| A, as the starter runs it: PHP asks each file on each request whether it changed | 845 | 1,351 | 1,421 |
| B, as A without that question (`opcache.validate_timestamps=0`) | 328 | 901 | 846 |
| C, as B, with config, routes and events cached | 155 | 740 | 680 |

WP-25 sets up, and then measures the real server with the same script (`apps/server/tests/site/page-journeys.mjs`):

1. PHP does not check its files on each request (`opcache.validate_timestamps=0`), so a release has to restart PHP or clear opcache.
2. `config:cache`, `route:cache`, `event:cache` and `view:cache` run in each release.
3. The class list of Composer is made for a release (`--optimize-autoloader`). Not measured here; the sampler saw 100 to 140 ms in the search for class files.
4. Scripts, styles and word files are sent packed (gzip or brotli). On this PC gzip saved 508 and 736 ms on `/bn` in two rounds, on `/bn/doctors` 634 in one and nothing in the other.
5. A page with a form token is not sent packed without a look at BREACH first (packing a secret together with text a stranger can choose lets the secret be guessed). The pages of the website have no session and no token; those of the sign-in and of the areas have.

## 13. After the fresh check, 26 Dec 2026

The fresh verifier found nothing HIGH or MEDIUM and nine LOW points. Seven are answered here, the time in the ids of sample doctors is known and kept (plan, "Departures during the build"), and the length badge over the sample covers stays as it is. Code: bb605756 (tests first, red: 6 PHP and 14 browser tests), ba43d155, 2f37375e, b1701011, ec498cac. Tested on f7111119.

**A page whose scripts never come** (`app.blade.php`, `css/app.css`, which `css/site.css` takes in). Beside the empty app stands a block from the server in the language of the page, in every area: it could not be loaded, a link to the same address, 999. Its words were there already, so there is no new text to read. No style and no script stands in it. Watched in Chromium on the served app at 360 px (`ps5`, `r5-proof6`):

| Case | Seen |
|---|---|
| all script files blocked: `/bn`, `/en/doctors?q=rahman`, `/app/sign-in` | the block after 8 s, both links 44 px high; with the line back, the link opens the same address and the page is there |
| scripts 6 s late | never in any frame |
| a normal page | never in any frame, and not in the accessibility tree |
| the stylesheet blocked too | it stands there at once |
| JavaScript switched off, website | the `<noscript>` block alone, 999 once |
| JavaScript switched off, sign-in page (it has no `<noscript>` block) | the block after 8 s in place of a white page |
| ETag | the second question is answered 304, as before |

It is journey 12 of `page-journeys.mjs` (there the scripts are 5 s late, so that a full PC does not fail it), and `not-loaded.browser.test.tsx` holds the rule of both stylesheets. It costs no time: 9 rounds side by side with 27384d76, the menu open on `/bn` after 3,297 and 3,297 ms, on `/bn/doctors` after 3,355 and 3,171 (PC 63 % in use, `r5-pace`).

**44 px at every width.** The links of the footer (32 px for a mouse before) and the calendar button of the date field (40 before), one class each in the kit. The footer is 60 px taller at 1440 px. Everything else is the same picture, pixel by pixel, date field included: five pages, two widths, Light and Night (`r5-look`). The areas behind a sign-in were not compared this way; the date field is the same part there.

**An empty `topic=`** opens the whole list in the blog too, 200, and is no page of its own for a search engine. A word that is no topic stays 404.

| What ran on f7111119 | Result | Output |
|---|---|---|
| PHP: `tests/Feature/Web` in two halves | 679 and 679 passed | `g-web1`, `g-web2` |
| PHP: `tests/Feature/Ui`, `tests/Architecture` | 203 passed | `g-ui` |
| jsdom: website, `site`, `lib`, `app`, navigation, forms, words, theme, layouts | 1,017 passed | `g-unit` |
| Chromium: the block, website, `site`, navigation, forms | 416 passed | `g-br1` |
| Chromium: layouts, keyboard, theme, roster, patient, sign-in, the kit page | 421 passed | `g-br2` |
| Page weight | 3 passed | `g-weight` |
| Pint, Larastan, format, lint, types, the three spec checks | exit 0, each | `g-static` |
| Production build | exit 0 | `r5-build` |
| Site journeys | 11 of 12. NFR-03 was red on a PC in use: `/bn` 2,940 ms, `/bn/doctors` 3,305 ms. The quiet run of section 10 was before this change | `ps5` |

**The iPhone try is ready** (24a). The first dry run on the address of the Wi-Fi failed: the app keeps the browser history encrypted (WP-08), which a browser can do only over https or on localhost, so on plain http no click of a page ends. The script of the try switches that off in its own container; after it the dry run passed, 16 pieces, all 206, none over 1 MB (`phone-dry2`). For WP-25 this means: no page of the app works over plain http, so https has to be there before anybody opens it from another machine.
