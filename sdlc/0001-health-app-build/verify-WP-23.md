# Verify: WP-23 Health videos

Reads `plan-WP-23.md`, section "Proof". This document speaks of 23a, "making a video", on the branch `wp/23-videos`, 25 to 27 Dec 2026. PHP ran in one-off containers on a copy of the branch, on the test databases of this work package only. Output files are named without their folder: `H:/WORK/AZMION/wp08-scratch/w23a/out/<name>.txt`. Each part ran once on the joined branch; where a later commit touched what a part reads, that part ran again.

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

## The fresh walk of 26 Dec, and what was repaired after it

Somebody who had not built it walked the head 391d8c0d on a fresh database: one HIGH, one MEDIUM, ten LOW. Every one was repaired on the same day, each with its tests first and seen red, except the two at the end of this section. Later on the same day the automatic review of the repair found one more (last row).

| Finding | Now | Proven where |
|---|---|---|
| HIGH. The doctor's no to the website was overwritten by "Send it" | Only the switch writes the answer (`AllowWebsite`); sending says nothing about it, and what an old page still sends is ignored. The switch shows that it waits, keeps the last press, and goes back to what the server has when it fails, with words | `SubmitVideoTest`, `MyVideosTest`; `Wp23OwnReviewRaceTest` (send and switch at once, both orders, both isolation levels); `edit.test.tsx` and `console/videos/videos.browser.test.tsx` with a slow answer |
| MEDIUM. "Nobody can play it" while the same film was live elsewhere | The review names the live twins before the decision, with links; after the mark the reviewer comes to the page that lists them, from the review and from the library | `KnownFilmTest`, "names the live twins"; `review.test.tsx`, `show.test.tsx` |
| After a refused file "a part of it is here already" | only the refusal | `film-upload.test.tsx` |
| "Try again a little later" when our side lost the work | the doctor reads that nothing is to be done; the library of the staff marks the row | `VideoLibraryTest`, "says of a film that" |
| The company's limit came after the form, in words of a doctor | said before the form, in words that fit | `VideoLibraryTest`, "says before the form"; `index.test.tsx` |
| The note of the reviewer went with "save and open it again" | stays until the next send; so does the reason of a taking off | `MyVideosTest` |
| A topic that is switched off could not be found in the library, and its switch did not say what it does | both put right | `VideoLibraryTest`, `topics.test.tsx` |
| Two topics with one name; a refusal in words of the code; a button half hidden at 360 px | refused in both languages without looking at case and spaces, in the database too; plain words; both buttons in view | `VideoTopicsTest`, `EducationSchemaTest`, `topics.test.tsx` |
| Limits not named | the largest file and the longest film, as the settings have them | `FilmUploadTest`, `film-upload.test.tsx` |
| "Show it again" did not say that the website is another matter | it does | `show.test.tsx` |
| The focus fell to the top of the page | after a send to the button or the heading of the next page, in the upload field to its next button, in the review to the heading of the video; a missing tick is said at its box | `edit.test.tsx`, `film-upload.test.tsx`, `review.test.tsx` |
| Small words; signed out during an upload | put right; the words and the link of the health records, in a new tab | the same files |
| The reviewer lost a warning: film A taken off, film B approved in the same video, film A sent again | "Staff took this same film off this video on (date)", once and only when no other line says it; every round says whether it was about the film of now; the queue marks the video as sent again; the staff page says the same | `KnownFilmTest`, seven tests from "tells the reviewer when the very film" on; `review.test.tsx`, `show.test.tsx` |

A video with the mark "a person is shown" takes no film at all any more, so the same film cannot come back into it: `KnownFilmTest`, "keeps a marked video closed". In another video it is stopped as before (section above).

Not repaired here, on the list of 23b in the plan: subtitles cannot be removed, an own cover cannot be set back.

Checks (`out/<name>.txt`), at 066d3459; what came after it is one changed test and one tidied condition, and what reads those ran again:

| Part | Output | Result |
|---|---|---|
| Education, without the film cutter (it did not change) | `edu71a`, `edu71b`; again after the last change `my74` | 354 and 391 passed, 1 skipped (it needs the cutter); 76 |
| Races of the package, two connections, both isolation levels | `race71` | 98 |
| Schema without races | `schema72` (`schema71` never started, its database was in use) | 2,806 |
| Architecture; words and the history page | `arch71`; `words71` | 91; 31 |
| Sample data and the contracts of the website | `near71` | 67, 1 red: see below |
| Everything else outside the module that touches videos | `web72` | 203 |
| Larastan, Pint, whole tree | `stan74`, `pint74` | clean (`pint71` had one file, put right) |
| Format, types, lint, build, page weight | `js71`, `build71`, `weight71` | clean; 3 |
| Unit tests of the kit; pages of the staff, of the doctor, of patients and website with `lib` | `junit71b`; `junit74a`, `junit74b`, `junit74c` (`junit71a`, all pages in one run, met the time limit without a red) | 1,891; 1,137, 283, 1,049 |
| A real browser: staff, doctor, the upload field, page weight | `bstaff71`, `bdoctor71`, `field71`, `weight71` | 139, 90, 7, 3 |

The red one was `Wp10VideoQueryPlanTest`: it publishes 500 videos with one and the same film in a single statement. Since the database refuses closed films (the section above) a video that becomes published touches the others with its film, and one statement cannot do that for all of them. No page and no job publishes more than one video in a statement. It was missed then, because that round did not run this file. The test gives every video its own film now (1e521a4a).

Walked once by the script (`w23-walk/self.mjs`, pictures in `w23-walk/shots/self`), by pressing, on a fresh database: a refused file, upload, cancel and upload again with the keyboard, one missing tick, the switch and "Send it" at once, the review by keyboard, the note after opening again, and the whole way of film A, film B, film A. Nothing wider than the screen, no error in the browser but the refused file.

### For the second round of the walker

1. The switch for the website: no, then "Send it" at once; yes, then "Send it" at once; two presses while it waits; with a slow line and with the line cut.
2. The same film live elsewhere: what the reviewer reads before the decision, and where the mark leads to, from the review and from the library.
3. Film A approved and taken off; film B in the same video, approved; the doctor takes it off and sends film A again (the same file from the PC). The reviewer reads "Staff took this same film off this video on (date)" once, the rounds about film A carry "The same film as now", the library page says the same. With a third film nothing of it stands there.
4. A video taken off and sent again as it was: one line about it, not two.
5. A video with the mark: no film can be put in, no "approve", the page says why.
6. Every LOW of the first round, with the keyboard for the focus.

## The second walk of 26 Dec, and what was repaired after it

All twelve points of the first walk were gone. The second walk found seven new ones. Each has a test that was red first, and a commit of its own.

| Point | What was wrong | What happens now | Proven where |
|---|---|---|---|
| N1 | A write the server failed at said that it had worked. The repair for the whole app is `wp/core-failed-writes`, not in this package | A write of a video page says success only after a success. After a 5xx it says that nobody knows whether it went through, and what was typed stays | `video-send.test.tsx`, "the server has a problem" |
| N2 | Two buttons quickly one after the other: the second ended the first in the browser and read "Someone else changed this" | One line of writes for each page. The second press waits, its button shows it, and it goes with the fresh version. When the first is refused, the second is not sent and says so | `edit-line.test.tsx` |
| N3 | The maker of a company video took it off, and the page said it twice | Once | `KnownFilmTest` |
| N4 | The limit was reached in another tab: the form closed and the words were gone | The form stays, with its words and the reason | both `videos/index.test.tsx` |
| N5 | The wrong film, cancelled: no other one without a reload, and the other videos were held up | Cancel ends the upload on the server too. When a part has arrived a question comes first. A page that was loaded with another film under way offers "Take another film" | `FilmUploadTest`, "the wrong film"; `Wp23UploadRaceTest`; `film-upload.test.tsx`; `film-upload.browser.test.tsx` |
| N6 | "Try again" of staff said its message twice | Once | `FilmRunTest`, `show.test.tsx` |
| N7 | After a lost answer the switch for the website showed the old value as if it were certain | It says that nobody knows, asks by itself (at once when the line is back) and then says which value counts | `edit.test.tsx`, "nobody knows whether the press arrived"; `MyVideosTest` |

**Committed tests that were changed**, each in a commit that begins with `test:` or says so:

- `FilmRunTest`: the server says nothing itself after "Try again", the page does.
- `video-send.test.tsx`: a press after a used key waits for the fresh page, so the test lets that page arrive.
- `film-upload.test.tsx`, `film-upload.browser.test.tsx`: cancel throws the film away after a question. Before, the server kept it.
- `edit.test.tsx`: the test of the lost answer described the old behaviour.

### The checks

They ran at 31564921. After it only one browser test changed (4917b118), and that file ran again.

| What | Output | Result |
|---|---|---|
| Education, without the real cutter (nothing of it changed) | `edu90a`, `edu90b` | 359 and 395 passed, 1 skipped (it needs the cutter) |
| Races of this package, both isolation levels | `race90` | 102 passed |
| Architecture; words | `arch90`; `words90` | 91; 31 passed |
| Larastan, Pint, types, lint, format | `stan90`, `pint90`, `js90` | clean |
| Unit tests: pages of the staff, of the doctor, kit and lib | `junit90a`, `junit90b`, `junit90k` | 1139, 306, 1901 passed |
| Real browser: doctor, staff, upload field | `bdoctor90`, `bstaff90`, `field91` | 90, 139, 4 passed |
| Build, page weight | `build90`, `weight90` | done; 3 passed, under the limits |

The first run of the upload field (`field90`) was red in all 4: the test let no piece arrive, so there was nothing to ask about. The test was wrong, not the field.

Not run again: the folders of other packages, the schema tests and the film cutter. No migration, no table and nothing of the cutter changed in this round.

### Walked once by the script

`w23-walk/self2.mjs`, `self4.mjs` and `self5.mjs`, on a fresh database, with the build of 31564921:

- N2, line slowed to 1.2 seconds: text and subtitles, subtitles and "Send it", text and "Send it", text with the switch and subtitles, and text, subtitles and "Send it" at once. Six of six: every write went through, in its order, and nobody read "Someone else changed this". A first press that is refused was not walked, only tested.
- N3: one line about the taking off, read by the maker.
- N4, a doctor, 360 wide, Bangla: the form stays, with title, text and reason. The form of the company was not walked, only tested.
- N5: cancelled after a quarter of a second, and after 8 MB (with the question). Each time another film could be chosen at once, the focus was on that button, and another video of the same doctor took a film. After loading the page with another film under way, "Take another film" is there.
- N6, after the cutter was stopped three times: one message, one new run.
- N7: without a line the page says that nobody knows. When the line came back it said within 2.5 seconds that the press had not arrived, and the switch went back. With a lost answer it said "Saved" after some seconds.

### For the walker: N2 to N7

1. N2: "Save the text", then at once "Send it"; "Save the text", "Save the subtitles" and "Send it" at the same moment, on a slow line; the first one refused.
2. N3: a company video that its maker takes off, seen by the maker and by the medical lead.
3. N4: the third video made in another tab while the form is open, for a doctor and for the company.
4. N5: a film cancelled in the first second and after some pieces; after that another film here, or in another video; the page loaded again with the wrong film under way.
5. N6: "Try again" after the cutter was lost three times.
6. N7: the switch without a line, and with an answer that gets lost.

## The third walk of 27 Dec, and what was repaired after it

N2 to N7 were gone, and the walk said "ready for the pull request". It found six small new things. The lead ordered five of them; the sixth, the words of a limit in Bangla on an English page, belongs to the whole app and is repaired in `wp/core-failed-writes`. Each has tests that were red first.

| Point | What was wrong | What happens now | Proven where |
|---|---|---|---|
| 1 | The page was left while a press waited: the press was lost, and the next page said nothing. The cause: the new visit ends the running write; the line took that for a refusal and dropped the waiting press on the old page, half a second before that page went | Link, menu, "Back", loading again and closing the tab ask first. Everything through meanwhile: the person goes where they wanted. A press refused: the page stays and says why. Left all the same: the next page says once what became of it | `leave.browser.test.tsx`, 9 cases with the real Inertia client |
| 2 | "Cancel" in a second tab threw away what the first tab had sent, without the question, and the first tab read "The time is over" | The stop says what the page believes to be there. When more is there the server throws nothing away and says how much, and the page asks. The first tab reads "This upload was cancelled" | `FilmUploadTest`; `Wp23UploadRaceTest`, a stop against a piece in both orders, with and without earlier pieces, at both isolation levels; `film-upload.test.tsx` |
| 3 | After a stop the server never heard, another video was refused, without a word about which film was in the way | The refusal names the video and leads to it | `FilmUploadTest`, `film-upload.test.tsx` |
| 4 | Staff were asked whether to throw away the film of a colleague, nothing happened, and the card asked for statements that were not on the page | No question about bytes of a colleague. The statements stand on the page, and a refused stop says that the film of the colleague goes on | `film-upload.test.tsx`, `show.test.tsx`, `FilmUploadTest` |
| 6 | A film cancelled in the first second took one of the 20 of the month, and nobody was told | Nothing had arrived: the upload is removed and does not count. A part had arrived: it counts, and the question says so to a doctor | `FilmUploadTest`, `film-upload.test.tsx` |

**Committed tests that were changed**, in commits that begin with `test:`:

- `FilmUploadTest`: a stop now sends what the page believes; an upload without a piece is gone after it; whoever sends into a stopped upload, or without one, reads `upload_stopped` instead of `upload_ended`.
- `Wp23UploadRaceTest`: the same new word in three tests.

The stand-in server of the upload tests (`film-server.ts`) compares the number as well. It changed together with the new red tests.

### The checks

They ran at a3266e33. Two small code commits came after it (e68b7eb3, a type for Larastan; ba807bee, one yes is enough); what they touch ran again, those are the outputs with 112.

| What | Output | Result |
|---|---|---|
| Education, without the real cutter (nothing of it changed) | `edu110a`, `edu110b`, `upl112` | 370 and 395 passed, 1 skipped (it needs the cutter); 114 passed |
| Races of this package, both isolation levels | `race110` | 110 passed |
| Architecture; words | `arch110`; `words110` | 91; 31 passed |
| Larastan, Pint, types, lint, format | `stan112`, `pint112`, `js110`, `fmt112` | clean (`stan110` had one error, repaired in e68b7eb3) |
| Unit tests: pages of the staff, of the doctor, kit and lib | `junit110a`, `junit110b`, `junit110k`, `g112j` | 1140, 306, 1912 passed; the upload field again, 44 passed |
| Real browser: doctor, staff, upload field, leaving | `bdoctor110`, `bstaff110`, `field112`, `leave110` | 90, 139, 4, 9 passed |
| Build, page weight | `build112`, `weight110` | done; 3 passed, under the limits |

Not run again: the folders of other packages, the schema tests and the film cutter. No migration, no table and nothing of the cutter changed. The leave guard touches `kit-root.tsx`, which every page loads: one line that listens to "Back" and does nothing while no page asks for it.

### Walked once by the script

`w23-walk/self6.mjs`, fresh database, writes slowed to 3.5 seconds. Points 1, 3 and 4 with the build of a3266e33, point 2 again with the build of ba807bee.

- 1, at 360 in Bangla and at 1,280 in English, text and subtitles pressed one after the other: the link asks; "Stay here" and both are saved; "Leave" and the list says once that the press was not sent; no answer to the question and everything went through, then the list came by itself; "Back" asks on the same page, and after "Leave" the list says it once; loading again: the browser asks, and the page that comes says it once.
- 2: the first tab had two pieces there. "Cancel" in the second within a second: nothing thrown away, the question named 24.0 MB. **The first try showed a fault of the new code:** the first tab went on sending, so the question came again after every piece. Repaired: one yes is final. After it the upload ended, and the first tab read "This upload was cancelled. If the film should be sent, choose it again."
- 6: cancelled at once with nothing there: no row is left.
- 3: the stop was cut off on its way. Another video named the first one and led to it.
- 4: the medical lead opened the video while the editor's film was under way: the three statements were there. Another film chosen: "A colleague is sending the film of this video. It goes on.", no question, and the pieces of the editor kept coming. A stop that is refused because of a colleague was not walked, only tested.

## Joined with doctors, website, vault, booking and failed writes, 27 Dec 2026

Branch `wp/23-r2-join`: base `wp/12a-r2-join` (b84241bb, later 1c8b1a0f and 44ae8d07) and `wp/23-videos` (fb052bed). Outputs: `wp08-scratch/join23/out`. First the touched areas, then the whole suite (at the end of this section).

What git did not show, and what was done:

- The sweep of the vault deletes files that no row names, and did not know the four columns of the films. `FilesPointedAt` knows them now. Test: `FilmsAndVaultSweepTest`, red first.
- `health_video_upload_pieces` has no `id`. The same query of `FilesPointedAt` asked for one and would have stopped the sweep, the purge and the erasure with an SQL error. It asks for it only when there are exceptions.
- Four film jobs carried more than ids in clear text in the queue. They are encrypted now, as `QueuesTest` asks.
- A send that was cut off spoke twice, once by the note of the frame and once beside the button. The page of the videos says it alone now. Tests: `one-voice.test.tsx`, seven red first.
- The guard against leaving a page has one form for both. Booking hands in its own words, and the stop of a payment (`cancelFirst`) stayed.
- The set of sample data has one new version, `wp11-wp12a-wp23-wp18-1`.

| Check | Output | Result |
|---|---|---|
| Education (the films) and the unit tests of files | `a01`, `a02`, `cutter` | 548, 1508; the 42 that need the film cutter ran in `cutter` |
| Vault | `a03`, `a04`, `m1`, `sweep` | 432; 586 and 1 red (`VaultMenuTest`, repaired in the base, green in `m1`); 50; 30 |
| Settings, health page, files, HTTP, notices | `a05`, `th` | 898; 13 |
| Website | `a07` | 1357 |
| Export, erasure, own account, legal hold | `a08` | 951, 3 skipped |
| Admin and UI | `a09` | 942 |
| Schema, races of the films | `a10a`, `a10b`, `r1` | 1306, 1610, 110 |
| Architecture | `a11` | 151 (before: `a-arch`, 2 red, both repaired) |
| Sample data, in parts of ten minutes | `s1`, `s2a`, `s2b`, `s3a` to `s3e`, `s4c` to `s4g`, `s5`, `s6a` to `s6c` | 98; 7, 6; 8, 4, 2, 3, 19; 4, 3, 3, 2, 4; 4; 5, 6, 3 |
| Fresh database, seed, sample twice, reset, sample | `seed` | clean |
| Unit tests of the kit and all pages | `u0` to `u6`, again `u0b`, `u4b`, `u5b`, `u6b` | 572, 1402, 674, 586, 565, 741, 1030; the files that met the 5 second limit or did not start on the full PC ran again alone: 92, 8, 45, 211 |
| Pages in a real browser: booking with its payment, films, failed writes, page weights | `b1` to `b7` | 3, 9, 78, 90, 139, 116, 112 |
| Larastan, Pint, types, lint, format, build | `stan2`, `pint2`, `pint4`, `pint5`, `types`, `lint`, `fmt2`, `build` | clean (`pint2` named one import order, repaired) |

### The whole suite, on one commit

Everything ran on 2575989f, the merged head. After it only this file changed. Outputs: `wp08-scratch/join23/B/out`; `B/count.py` counts them and checks that each test file stands in exactly one list and has run (881 PHP files, 404 unit files, 91 browser files).

| Check | Result |
|---|---|
| PHP | 18497 passed, 0 failed, 46 skipped |
| of these: Accounts, Admin, Booking, Doctors | 2609, 698, 840, 1953 |
| Education, Vault, Website, Payments, Prescriptions | 771, 1019, 1357, 155, 38 |
| Schema with all races, Foundation, Core, Units, Architecture | 4083, 1152, 1313, 1960, 99 |
| Sample data, UI, Support, Health, Dev, routes, example | 91, 244, 54, 38, 17, 5, 1 |
| Skipped: 42 need the film cutter and passed in `cutter`; 3 step aside because the person sections are built; 1 measures the machine and is run by hand | |
| Unit tests | 5717 passed. Six files did not start on the full PC and passed alone (`x01`): `app-doctor-words`, `app-styles`, `kit/accounts/health-lists`, `kit/accounts/limit-line`, `kit/auth/code-step`, `kit/auth/two-step-panel` |
| Browser, with the page weights | 2440 passed |
| Build, types, lint, format, Larastan, Pint | clean |
| Fresh database, seed, sample twice, reset, sample | clean |
| Journeys on the website | 11 of 12. Red: the time until the menu answers on 4G, 3542 ms on `/bn` and 3729 ms on `/bn/doctors`, limit 3000, on a busy PC. To be measured again on a quiet one |

`Families::managersOf` took up to 35 seconds inside the sample tests. On a seeded database with fresh statistics it takes 1.1 ms (`explain`), so nothing is changed: inside the open transaction of a test PostgreSQL does not know yet how many rows there are.

Not checked here: the six presses of the walk with the server stopped, and films of real phones.

## Seen, and not repaired now

- Text that is typed and not saved is not guarded on the doctor's video page. The guard that asks for it stands around that page now, so it is a small step.

- The cutter finishes a film while the doctor types: that makes a new version of the video, so the first save after it still reads "Someone else changed this". What was typed stays, and the second press saves it.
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

# 23b, watching a video (branch `wp/23b-watch`, 31 Dec 2026)

| What | Where | Result |
|---|---|---|
| Education, the API contract, the pages of the patient, Larastan, Pint, layout, types | GitHub, run 52891251474, commit 6b5af6471 | green: 865 PHP tests, 20 page tests; 42 skipped |
| The same, and the website, the files that rows point at, own data, settings, menus, history, schema and way back of the three migrations, indexes, sample data, routes, architecture, all page tests of the kit, the website and the video pages | GitHub, run 52887722446, commit 328c570ed | 3,000 PHP and 3,546 page tests green, 6 red: five times one fault of the menu test itself, once a cover without a file in a test. Only tests and the layout of two files changed after it; the six are green in the run above |
| The pages of the patient in Chromium: 360 and 1440 px, Bangla and English, light and dark, large text, the keyboard alone, low data | this PC, commit ac61faf70, before join-10 was merged | 36 green |
| The other video pages in Chromium, with the page of the reports | this PC, commit 01c5b712c, before join-10 was merged | all green |

Seen red first for the right reason: a reported film that its doctor took offline before the office answered (four tests of `KnownFilmTest`). `FilmCoverTest` (a film that shows a person leaves no row, no file and no small copy, own cover or not) is green.

Found by the tests and repaired: the videos of a doctor who left never came off, because the database wants to know who took them off. It is the system now, as decision 27 says.

A doctor suspended while a film plays: the next piece answers 404, on the website and in the app (`VideoDoctorRuleTest`, `VideosApiTest`), and the page says in plain words that the video is no longer available (`patient/videos/videos.test.tsx`).

## The privacy read of `site-videos.d.ts` and `patient-videos.d.ts`, again for doctors' videos

Read by the lead of the package, not by a fresh reader. Nothing found that must be repaired.

- On a public page a doctor's video needs the doctor's yes: the CHECK `health_videos_switch_doctor_yes_check` refuses `is_public` without `public_allowed`, whatever the code does. Taking the yes back takes the video off.
- What the pages say about a doctor is what the public list of doctors says: name with title and BMDC number. The page of a signed-in patient has the id of the doctor in the address of the booking page; that id is public there.
- Neither has: a count of views, a state, who checked it, a note, the id of a file, that a hidden video exists. The website has no reports and no way to report.
- A view is written with an empty `user_id`; the mark of the day in the cache is a keyed code and not the id of the person.

## The walk, for the fresh verifier after the merge

It needs a stack of its own and two browsers (P: a patient, 360 px; S: the medical lead, 1280 px). Nobody has walked it yet.

| No | Who | What | What must be seen |
|---|---|---|---|
| 1 | P, Bangla | menu, "Health videos", another language, a topic, a word, "older" | the list stays in the language chosen; nothing wider than the screen |
| 2 | P | press Play, look at the requests | first the two addresses, then pieces of at most 1 MB (206); the low version on a phone |
| 3 | P plays a film of several minutes; S suspends the doctor | after the piece already loaded | the film stops, "no longer available" in plain words, a way to all videos; the list and the page of the video no longer have it; also on the public website |
| 4 | S makes the doctor active again; P loads the page | | the video is there, and plays |
| 5 | P, low data on | list and film | small covers or a plain tile; the low version plays first; the size stands beside each version |
| 6 | P | "Report this video" twice: "Somebody is shown who did not agree", then again | thanks; the second time it says that it was reported already |
| 7 | the doctor | takes the reported video offline before S answers | possible |
| 8 | S | Reports: agrees, with a reason | the report is closed; the doctor gets a notice and reads the reason; the same film sent again waits for a person |
| 9 | S with the page of 8 open since before 7 | answers | "it has changed since", and nothing happens |
| 10 | S as content editor | puts a doctor's video on the website: without the yes, without subtitles, with both | the first two say what is missing; then it stands on the public list |
| 11 | S | takes the subtitles away from that video when somebody speaks | it leaves the public website |
| 12 | P | everything of 1, 2 and 6 with the keyboard alone, and with large text | each control is reached and seen |
