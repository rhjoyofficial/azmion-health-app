# Verify: WP-23 Health videos

Reads `plan-WP-23.md`, section "Proof". This document speaks of 23a, "making a video", on the branch `wp/23-videos`, 25 and 26 Dec 2026. PHP ran in one-off containers on a copy of the branch, on the test databases of this work package only. Output files are named without their folder: `H:/WORK/AZMION/wp08-scratch/w23a/out/<name>.txt`. Each part ran once on the joined branch; where a later commit touched what a part reads, that part ran again.

## The walk through the real pages, 26 Dec 2026

A stack of its own (`dorodi-w23`) with a fresh database, the sample data, a real Horizon worker, the schedule, the real file store and the real cutter. Chrome was led by a script that signs in and then only presses what is on the page. Pictures: `H:/WORK/AZMION/wp08-scratch/w23-walk/shots/<run>/`. The PC was busy with other work all the time, so the times are long rather than short.

| Point | What happened | Result |
|---|---|---|
| Upload in pieces of 8 MB, 360 px, Bangla (before the repairs of the review, which did not touch the sending) | line cut in the middle: the page says so within a second and goes on by itself about a second after the line is back; page closed: the same film chosen again, only the missing pieces are sent; another film is refused with words | good |
| A small film (47.5 MB, 70 s) | whole after 44 s, cut in 62 s, watched in the preview, subtitles added, three statements ticked, sent | good |
| An old page | saved in one tab, sent from another: refused (409), the page says that it was changed, comes fresh, the ticks are empty | good |
| Approval | the medical lead watches it with subtitles; "approve" without the six ticks is refused with words; approved: published | good |
| On the public website (a company video) | plays; after "take it off" the page and the address of the film answer 404; "show again" brings it back for patients, not to the website, until somebody decides that anew | good |
| "A person is shown" | asked twice; seconds later no file of the film is left, the doctor reads why, no player anywhere | good |
| A made-up HDR film with everything a phone may say about light (PQ, HDR10, room light, Dolby Vision box), 4K, upright | whole after 12 s, cut in 101 s, first try, upright, right hues | good; white comes out at about three quarters |
| One film of 1,984 MB, 14:40 min | sent in 8 min in 249 pieces without a repeat; 1 min 27 s to fetch it for the cutter; cut in 9 min 7 s; ready 19 min 44 s after the choice | good |
| ... and its room | file store: 2.1 GB at the top, 2.4 GB after with the original and both versions; shared folder of the cutter: 1,985 MB in, 276 MB out, empty again a minute later; memory: cutter up to 1.6 of 2.5 GB, app 0.23 and worker 0.52 of 1 GB, Garage below 0.1 GB | inside every limit |
| A company video by the content editor, 360 px, Bangla | no film can be chosen before the three ticks; whole, cut and to be seen by patients 2 min 11 s after the choice; history shows the four steps | good |
| The film that was removed because "a person is shown", sent once more by the content editor as a company video | it was published at once and nobody was told. A doctor's video with that film waits for a person; a company video was not asked | **wrong, repaired the same day** (plan decision 18, second part; see below) |
| Every video page by pressing from the first page after sign-in: doctor (360 Bangla and English, 1280 English), content editor and medical lead (360 Bangla, 1280 English), approver (360 English, only the library is theirs) | nothing wider than the screen, no word missing, no error in the browser but the refusals above. Once Chrome itself lost a page while the PC was full; the same way went well a minute later. Two poor words found and repaired (see below) | good for the script and one pair of eyes; a fresh walker has not looked yet |

## Films of real phones: only the owner can send them

No film of a real phone was tried. The made-up ones carry the same boxes and tags, but no person and no Dolby Vision data inside the pictures. Each film: half a minute to a minute, one person's face and hands in it (somebody who agrees), no patient, no patient's paper. Keep the phone's own settings, send the film as it is, not through WhatsApp or Messenger, which make it small.

| No | Film | How | What we look at |
|---|---|---|---|
| 1 | iPhone, HDR | camera set to HDR video on, 4K, held upright, speaking | taken at all; skin looks like a person, not grey and not glowing; upright; at most 8 tracks in the file |
| 2 | iPhone, ordinary | HDR video off, held sideways, speaking | colours as on the phone, not lying on its side |
| 3 | iPhone, without sound | any film with its sound taken out in Photos | ready; the player does not wait for a sound |
| 4 | Android, as it comes | the phone's own settings, held upright, speaking | taken, upright, sound and lips together |
| 5 | Android, HDR10+ or 4K, when the phone has it | the switch stands in the camera's video settings | as number 1 |
| 6 | One of these, longer than 5 minutes, over mobile internet | flight mode on for a minute, twice, while it is sent; the second time close the page too | goes on by itself; after closing: choose the same film again, and only the rest is sent |

Where to press: sign in as a doctor on the phone, the menu, "My videos", "New video", title and topic, "Make the video", then the green field, choose the film. The page says when it has the whole film. A few minutes later "Look again", watch it in "How patients see it", in both versions.

What to send back: the number of the film, the phone and its year, "good" or a picture of the screen, and the words on the page when it was refused. A white wall in an HDR film comes out a little darker than white (about three quarters); that is the way the cutter brings very bright films down, and the owner's eye decides whether it stays so.

## After the security review and the walk

| Repair | Test | Output |
|---|---|---|
| H1: a film that says how bright it is was refused by our own reader | `FilmCutterTest`, eight films, brightness as before | red `cutter-red`, green in `cutter51` and `cutter54` |
| L1 to L4: a refused film is known again; an upload outlives its video until the end of its month; the reason of a mark; the way back of a marked film | `KnownFilmTest`, `FilmUploadTest`, `EndOldUploadsTest`, `DoctorVideoSampleTest`, `MarkShownPersonTest`, `Wp23VideoSchemaTest` | red `sec-red1`, `sec-red2`; green `sec-green1`, `edu50a`, `edu50b` (344 and 346, 1 skipped) |
| The cover of an HD film had slightly wrong colours (a red of 200 came out as 187) | `FilmCutterTest`, "the cover has the colours of its film" | red `cutter-red2`, green in `cutter51` and `cutter54` |
| Staff saw an empty card while a doctor sends a film; the doctor read "no film yet" beside a running upload | `show.test.tsx`, `edit.test.tsx` | red `jred54`, green `js55` (329) |

Neighbours again after these: `arch50` 91, `race50` 86, `schema50` 2,801, `own51` 57 (own account moved), `near52a` 96 (erasure and data rights), `near53-*` and `near52c` (sample data) 30 and 50, `stan50` and `pint53` clean.

The cutter as a whole: `cutter51` looked at it from inside and cut every film, 34 passed; its eight reds compared the brightness with numbers measured on covers of the old colours. The numbers were measured again with the old cutter and the new cover, and the same nine films passed in `cutter54` with the final test file and the same `cut.sh`. After the last code change: `build56` and `words56` (8) are green; the browser tests ran again with the next change (below). `stan53` is not a result: it asked Larastan for test files, which the project does not check.

## A film that shows a person is never published again (plan decision 18, second part)

The walk found the gap; the lead decided the rule the same day. The tests were written first and seen red (`red57a`, `red57b`, `red57c`, `red57j`).

| Rule | Proven where |
|---|---|
| A film with the mark is not published for the company nor for another doctor: the run fails with `film_closed`, no version and no cover stays, no promise is written, "Try again" is not offered and refused | `KnownFilmTest`, "never publishes a closed film again" (both) |
| Staff read why; the doctor reads only that this film cannot be shown here | the same, and "does not tell a doctor why" |
| The database refuses it by itself, from every state that leads to `published` | `Wp23VideoSchemaTest`, "is not published with a film that shows a person" (4) |
| A video that was ready or in review when the mark came: the reviewer reads why, "approve" is 409, "send back" works; also with approval switched off it goes to a person | `KnownFilmTest`, "tells the reviewer"; `review.test.tsx` |
| A film only sent back or taken off is published for the company, with a warning, a link and both facts in the audit row; a title its doctor works on is not shown | `KnownFilmTest`, "lets the company publish" (both); `show.test.tsx` |
| "Publish again" of a marked film is refused (`film_gone`), and of a video whose film was marked in another one (`film_closed`) | `KnownFilmTest`, "does not publish a closed film again by the button" |
| After the mark the page lists the videos with the same film that can still be watched; none goes by itself | `KnownFilmTest`, "lists after the mark"; `show.test.tsx` |
| A mark and the end of a run at the same moment, both orders, both isolation levels: the later one waits and sees the earlier one | `Wp23ClosedFilmRaceTest` (4) |
| A film that is gone offers no switch for the public website | `VideoIsLiveTest`, `VideoLibraryTest`, `edit.test.tsx` (three tests that expected the switch were changed in a commit of their own) |
| The history of a video has words for every field, in both languages | `RecordHistoryTest`, `history.test.tsx` |

The original of a stopped film stays in the store like that of every refused film, until its owner chooses another film or 23b cleans up. Nobody can play it.

Checks on the head with this change: `edu60a`, `edu60b` 344 and 355 passed (1 skipped), `schema60` 2,805, `race60` 90, `arch60` 91, `words60` 31, `near60` 116 (audit), `junit60a`, `junit60b` 1,395 and 1,796, `bstaff60`, `bdoctor60`, `field60` 139, 89 and 4 in a real browser (with three new pages about a closed film), `weight60` 3, `build60`, `js60` (format, types, lint), `stan60`, `pint60` clean. The film cutter itself did not change and was not checked again from inside.

Walked again on a fresh database (`w23-walk/closed.mjs`, pictures in `w23-walk/shots/closed`), one film of 70 s, by pressing: a doctor's video approved; the same film for the company, published without a word; the doctor's video taken off; the same film for the company, published with the warning and both facts in the audit row; the mark on the doctor's video, whose page then listed both company videos as still to be watched; the same film for the company again: failed, the reason in words, no version left; the same film from the doctor: failed, neutral words; the first company video taken off: no "Show again" any more. No error in the browser, nothing wider than the screen.

## Seen, and not repaired now

- The tile on the first page of the staff could say how old the oldest waiting video is.
- The folded menu shows no number of the videos that wait; it stands only at the open entry.
- The log of the cutter names no seconds.
- The banner "you are offline" speaks of booking, also on the video pages.
- The history shows the values as they were written (`published`, `taken_off`, an id), only the names of the fields are words.
- At the join with booking: `CollectFilmJob` and `FetchFilmJob` go into `jobsStartedElsewhere()` of `JobsAreStartedTest` (`StartFilmRunsJob` makes them and hands the finished job on to be sent, which the reader of the code in that test cannot see).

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
