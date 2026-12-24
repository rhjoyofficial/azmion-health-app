# verify-W10-V: the public health videos (plan-WP-10 decisions 24, 24a, 24b)

Branch wp/10-v-videos, cut from wp/10-join a212abfb. Database dorodi_test_wp10_videos. Outputs: wp08-scratch/out/W10-V-*.txt.

## Checked
1. **Sample clips** (`scripts/make-sample-videos.ps1`, exit 0, out/W10-V-make-videos.txt): the script itself fails a file that is not H.264 High or Main, yuv420p, a key frame every 2 s, AAC-LC or silent, index in front, of the right length. 29 sample files, 3.0 MB together (limit 8). Test clip 9,207,008 and 3,495,472 bytes (at least 8 and 3 MB). Clip frames and all 19 covers looked at: Bangla letters joined right. Git stores the mp4 files as binary (numstat `-`).
2. **Ranged read on the local Garage** (out/W10-V-range-probe.txt): `getObject` with `Range` gives 206, the right `Content-Range`, the right bytes: 0-1 (17 ms), 1048570-2097145 (17 ms), 4999999-4999999 (7 ms) of a 5,000,000 byte object. CI's Garage is the same version (v2.6.0 in scripts/ci-garage.sh), read, not run.
3. **V-a red** (6633d0e9, tests alone): 267 failed, 222 passed; every failure names missing code: column `is_public`, ByteRange, playLink, play, the ObjectPath rows, ReadPublicVideos, VideoSample, the routes, the counts 231/234 and 17/18 (out/W10-V-a-red2.txt). An earlier red (W10-V-a-red.txt) had a wrong fixture column of mine; repaired before the commit.
4. **V-a green** (95c9fa7e): 575 passed, the 14 test files of V-a with LangPlaceholders, Translations, SiteFrame, SiteCache, SiteLimiterKeys (out/W10-V-a-green.txt). Larastan 0 on Education, Web, Core and VideoSample (W10-V-a-stan.txt). Pint clean on app, database, lang, tests.
5. **V-b red** (9be7c2dc, tests alone): 6 files failed, the modules and the words not there (W10-V-b-red.txt).
6. **V-b** (881cafb5, repaired in 4b2f5c5f): types 0, lint 0, format 0 (W10-V-b-green2.txt); browser test 57 passed (W10-V-browser.txt); production build exit 0 (W10-V-build.txt, before the colour repair).
7. **Served journey in the installed Chrome** (W10-V-journey.txt, exit 0): list, page, press, jump, quality; wide, phone upright, phone sideways, low data. 16 pieces, all 206, none over 1,048,576 bytes; a jump asked from byte 7,766,016; the phones and low data got the small file; no piece before the press; one host only.

## Found on the way
- `tests/site/test-clip.php` inserted no `status` and still ended with 0 (the handler of the app swallows the error): both repaired, the first journey run failed on it.
- The player used black and white classes: the existing no-raw-colours test caught it, now theme tokens.
- One wide vitest run under load gave time-outs in home, doctors, forms and videos (axe over 5 s, then "Axe is already running"): to be repeated (runs-W10-V.sh, 1).
- After the join: SampleDataTest and WebsiteSampleTest count `files` rows, VideoSample left them after a reset: repaired in 323308c1, NOT RUN yet.

## Repair after the review (review-W10-V/REPORT.md) and the join, 23 Dec
8. **Red** (d2ab37ce without the code, out/W10-V-r0.txt): 11 vitest, 25 PHP, for the missing code.
9. **Website and rules** (out/W10-V-full-Web2.txt, state of 4ed57ddf): 1336 passed (tests/Feature/Web and tests/Architecture), types 0, lint 0, raw HTML guard 3 passed; format 0 (W10-V-full-fmt2.txt).
10. **Groups** (out/W10-V-full-small.txt): Education 70, Ui 93, Unit 1178, RouteCoverage with Health and Dev 53, all passed. Unit of the pages (W10-V-full-unit.txt): 1725 passed, 1 failed (raw HTML guard, repaired, see 9).
11. **Browser tests** of the video pages 57 passed (W10-V-browser3.txt), build 0.
12. **All journeys of the website** (W10-V-journeys-all.txt): 2 of 2, the film reached through the menu. **The phone script** on the network address of the PC with Chrome (W10-V-phone-dry.txt): 16 pieces, all 206, none over 1 MB; waiting for ENTER and ending by itself (W10-V-phone-enter.txt), no container left.
13. **L3** (W10-V-explain.txt, 19,998 rows): covers 8.9 ms as it is, 0.16 ms with exact keys; CmsImageCopies 18.0 ms and 0.32 ms.

14. **More groups**: Admin 675, Schema 2292, Sample 50 passed. Core 1035 passed, 3 failed (two tests of storage corrected in a3f50c19; Core/Files again: 94 passed, W10-V-full-bFoundation.txt). Foundation 1031 passed, 1 failed: RecoveryCodeNoticeKeptTest, a line missing on wp/10-public-website, not repaired here. Pint 0 and Larastan 0 on the whole tree (W10-V-full-static.txt).

## Found by the full check, repaired
- The page of one video made eight reads with the menu's question: the plan allows seven. The cover copies now come with the video.
- gmdate() in VideoController against the clock rule; clips.json and videos.json not in the format of the project; the journey looked for the menu link in the bar, where the last link never stands.
- The phone script named a database that does not exist (its own ending twice): found by the dry run.

## Not proven
- A real iPhone.
