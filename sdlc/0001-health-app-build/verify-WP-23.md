# Verify: WP-23 Health videos

Reads `plan-WP-23.md`, section "Proof". This document speaks of 23a, "making a video", on the branch `wp/23-videos`, 25 and 26 Dec 2026. PHP ran in one-off containers on a copy of the branch, on the test databases of this work package only. Output files are named without their folder: `H:/WORK/AZMION/wp08-scratch/w23a/out/<name>.txt`. Each part ran once on the joined branch; where a later commit touched what a part reads, that part ran again.

## Open until done: the walk by hand

| Point | Why no test says it | State |
|---|---|---|
| A film through the real page: upload in pieces, a real Horizon worker, the schedule, the real cutter, "ready", watched in the preview | the tests run each job by hand and send the pieces of a small film | open |
| One film near 2,000 MB, by the same way | time, disk and memory at the real size | open |
| One real film from a phone with an HDR picture of a person | the test films are drawn; whether skin looks right is for an eye | open |
| A film from a real Android phone and one from a real iPhone (4K, held upright) over a mobile line that is cut twice; the number of tracks looked at (limit 8) | plan, end of "Proof" | open |
| Every video page reached by pressing, from the first page after sign-in, never by typing an address: doctor, content editor, medical lead | the tests open addresses | open |

The local stack of this PC runs the main checkout, an older commit without these tables. The walk needs the code of this branch and a database with its migrations behind the web server, Horizon and the scheduler.

## The points of the plan and where they are proven

| Point | Proven where | Result |
|---|---|---|
| States of a video by raw SQL, way back of the migrations, indexes, columns | `schema30` | 298 passed |
| Upload: pieces, going on, limits, end of time, waiting for room, promises, whose upload it is | `edu30a`, `edu30b` | 384 and 297 passed, 1 skipped |
| Runs, boxes of a hostile film, moves, approval, pages, policies, notices, topics, menus | the same two | the same |
| Races with two connections at both isolation levels: upload, take-over, runs, approval, marks | `race30` | 86 passed |
| Real films through the real cutter, and the cutter looked at from inside | `cutter30` | 32 passed, every look from inside ok |
| Architecture, queues, doors of the modules | `arch30` | 103 passed |
| Routes, limiters, permissions, shared props, words, website, menus | `misc30`, `words32` | 618 and 233 passed |
| Whoever sees a menu entry gets the page, whoever would be refused does not see it; the number that waits | `VideoMenuTest` in `edu30a/b` and `words32` | green |
| Larastan and Pint, whole tree; Pint again over the tests changed later | `stan30`, `pint30`; `pint36`, `pint39` | no errors; no file outside `tests` changed in PHP since |
| Types, lint, format | `js31` | clean |
| Unit tests of the kit and the pages | `junit31a`, `junit34a`, `junit34b`, `junit34c` | 1796, 398, 993 and 1015 passed, some files in two parts |
| Pages in a real browser: the field with a cut line, the doctor's pages, the pages of the staff | `field31`, `bdoctor30`, `bstaff30` | 4, 89 and 109 passed |
| Build and page weight, with the longer menu | `build31`, `weight31` | 3 passed, under the limits |

## The neighbours: the rest of the suite on the joined branch

The package adds tables, settings, menus and a shared prop, so the tests of the other packages ran too. In the first pass seven tests were red. Six stood on four lists that did not know the new things yet: composite keys (1), shared props (2), menus of the sample logins (1), tables without a patient (2). The seventh was not made by this package: `BroadcastChannelsTest` forbids every file to name `useEcho`, and `lib/echo.ts`, which came in with WP-12 (13b59d97), hands it on. For all seven the test was changed, not the code, each time in a commit of its own that begins with `test:`, and the changed files ran again green.

| Folder | Output | Result |
|---|---|---|
| Core: settings, HTTP, files; the rest of Core; core units | `core30a`, `core30b`, `unit30` | 660; 594 and 1 red (composite key of the pieces, green in `echo36`); 866 |
| Routes, UI, website parts, health, permissions; again after the last words | `misc30`, `words32` | 618; 233 |
| Schema without the races of other packages | `schema33` | 2497 |
| Admin; website | `admin33`; `web33a`, `web33b`, `web33c` | 690; 397, 413, 545 |
| Foundation | `found33`, `echo36` | 1136 and 1 red (the file `lib/echo.ts`, green in `echo36`) |
| Doctors; applications | `doc33a`, `doc33b`, `doc33c`; `apply32` | 469, 611, 576; 287 |
| Accounts, in six parts, the first three met the time limit without a red | `acc37a`, `acc37b`, `acc38a`, `acc38b`, `acc40a`, `acc40b`, `erase39` | 392 and 2 red (tables without a patient, green in `erase39`, 55), 523, 478, 388, 255, 445 with 3 skipped |
| Sample data | `sample35a`, `sample35b`, `sample33c` | 13, 33, 5 |
| The smaller modules and units | `conv33` | 416 |
| Unit tests of the kit and of all pages | `junit31a`, `junit34a`, `junit34b`, `junit34c` | 1796, 398, 993, 1015 |

What these numbers do not say: most PHP parts ran at 76795d74 or 47750aa0, before the last merges and test changes, not at the final head; since 76795d74 no PHP file outside `tests` changed. The skipped tests: in `edu30b` one that needs the cutter and ran in `cutter30`; in `acc40b` three that step aside because the person sections are built.

Not run again here: the race tests of the packages WP-02 to WP-11 (nothing they lock was changed; `Wp11ARaceTest` ran in `apply32`), and the browser tests of pages this package does not touch.
