# Verify: the end of a session keeps the page, a visitor of the website loads less, and the contact details of Dorodi

Branch `wp/join-4` on 16d8392e. It joins three branches, each with a merge commit of its own, and holds one repair of what the three did together. Every repair has a test that was red first, in a commit of its own.

| Branch | Head | Merge | What it brings |
|---|---|---|---|
| `wp/core-contact` | e2c17ee4 | b3b68c77, clean | CR-43: dorodi.app is the primary domain, with the contact details of Dorodi |
| `wp/core-site-weight` | c312ce80 | b2a3465f, clean | The pages, words and icons of the other areas are no part of the first script of a visitor |
| `wp/core-session-touch` | 69d97432 | fac83615, one conflict | The end of the session, the focus, busy buttons, another page after a write, an address of another area |

## What is there now

| Part | Where | Proof |
|---|---|---|
| Typing and choosing keep the session. At its end the page stays with what was typed, and the sign-in opens in a new tab | `kit/auth/session-timeout-dialog.tsx`, `lib/page-activity.ts` | `session-timeout-dialog.test.tsx`, `session-keeps-page.browser.test.tsx`, `vault/signed-out.browser.test.tsx` |
| A page keeps only the session of its own person alive, also when somebody else signed in in another tab | `IdleTimeout`, `session-timeout-dialog.tsx` | PHP through the whole route: the same person, another person, nobody named |
| A busy button keeps the focus, the whole row of a choice answers, a red question offers the way back first | the kit | `kit/forms/hand-and-keyboard.browser.test.tsx` |
| After a link the focus is on the heading, in every frame. On the first page of a visitor Tab begins with "skip to content" | `lib/heading-focus.ts` | `kit/layouts/link-focus.browser.test.tsx`, `site/site-shell.browser.test.tsx`, and a real browser on the real build, see below |
| Another page that answers a write opens at its top | the runs of the kit | `run-next-page.test.tsx` |
| An address of another area shows a page with words. The saved language and text size come with the sign-in | `EnsureSurface`, `UiPreferences`, `pages/error.tsx` | PHP `Foundation`, `Web` |
| A visitor of the website does not load the lists of the other areas. When the part does not come, the page stays and says so | `lib/other-areas.ts`, `EarlyFiles`, `vite.config.ts` | `site-weight.browser.test.tsx`, the journey "a part of another area that does not come" |

## Conflicts of the join

1. In the text, one: `css/site.css`, the line that names the files of `js/lib`. Both names stay, `heading-focus` and `other-areas`.
2. Without a mark in the text, one: weight had lowered the ceilings to what it reached, and touch adds to the start of every signed-in page. Together patient/home was 249,289 bytes against 248,032, and admin/home 250,067 against 248,881.

The cause of the second: a signed-in page used three small parts that stood in the group "site" (the top bar with its switches, the badge, the phone width), and so it loaded the whole group. They stand in the group "frame" now, which every page loads. In the same commit the address of the sign-in and `keepMyself()` moved from `lib/forget-history.ts` to `lib/page-activity.ts`, which only signed-in pages load. No ceiling was changed.

The rule for the next time: `page-weight.browser.test.tsx` says that the home pages of the patient, the console and the admin load no file "site" (c9288763, red before f30a9447).

## The numbers of the repair

Packed bytes, the build of the gallery, fac83615 before and f30a9447 after.

| What | Before | After | Ceiling | Room |
|---|---|---|---|---|
| Start of patient/home (21 > 20 files) | 249,289 | 239,459 | 248,032 | 8,573 |
| Start of admin/home (21 > 20 files) | 250,067 | 240,290 | 248,881 | 8,591 |
| **Start of the website home** | 175,638 | 175,727 | 176,000 | **273** |
| Start of the doctors of the website | 205,212 | 205,335 | 206,000 | 665 |
| First view of the videos at 360 px | 492,683 | 492,788 | 495,000 | 2,212 |
| The same with low data | 230,191 | 230,296 | 232,000 | 1,704 |
| First view of a patient at 360 px | 586,077 | 576,239 | 590,000 | 13,761 |

Every page of the website pays 89 to 151 bytes, in the same number of files.

**For the next package that touches the start of the website: the home page has 273 bytes of room.** One more sentence in the first script can make the test red. Take something out first; do not raise the ceiling.

**`wp/core-session-touch` never goes anywhere without `wp/core-site-weight`.** Alone it is red in `site-weight.browser.test.tsx`: home 190,442 against 190,000 and doctors 220,210 against 220,000. In the join before the repair the same two pages had 175,638 of 176,000 and 205,212 of 206,000.

## Checked on f30a9447

One head, nothing changed in the tree, every run ended with exit 0. No test ran a second time.

| Part | Result | Log |
|---|---|---|
| All unit tests, 408 of 408 files, in four runs | 5,763 passed, 0 failed | `u1` to `u4` |
| PHP `Architecture`, `Ui`, `Web` and `Foundation`, 144 of 144 files | 2,875 passed, 0 failed | `p01` to `p08` |
| Types, lint, format, build, Pint, Larastan | no error | `static-head`, `build`, `pint`, `stan` |
| The browser files that touch or weight changed, and their neighbours, 20 files | 283 passed, 0 failed | `b1`, `b2`, `b3` |
| Page weight and site weight | 7 passed, the numbers above | `w-head` |
| The journeys of the website on the real build | 12 of 13 say something; the 13th is the time on 4G, see below | `site` |

A visitor's first page, in a real browser on the real build (`site`): on `/bn`, `/en/faq`, `/en/doctors` and `/app/sign-in` the focus is on nothing, and the first Tab reaches "skip to content" in the language of the page. After a click on a link from `/en/faq` to the doctors the focus is on the heading "Find a doctor".

On `wp/core-session-touch` alone: PHP of booking (danger), doctors (review), Core, Web and Admin, 4,046 passed, 193 of 193 files; the browser files of the kit, the patient, the website, the console and the admin, `c4b` 358, `c5` 547 and `c6` 1,183 passed. Red there were the two ceilings named above, and one case in `site-shell` that began at the wrong place; it begins at the top of the page since 136f2af0 and is green.

## Not proven, and left as it is

- **The time on 4G (NFR-03) is not measured.** The journey for it ran with the rest, on a PC with other work, with the rule that a time over the limit is only a warning, and it did warn. It proves neither that the limit is met nor by how much it is missed. The timed run on a quiet PC is still to do.
- The other browser files (the rest of the kit, the console, the admin, the vault and booking) ran on touch alone, not on the joined head.
- Of the PHP suite only the four folders above ran on the joined head. Against touch the join adds one PHP file of the app, `EarlyFiles.php` from weight, and `EarlyFilesTest` ran.
- The two points that stood open here, the CHECK on `family_members.relationship` and the typed words, are closed in the part below.

# After the join: `wp/join-4-points`, on fe29bdbc

| What | Commits (red, repair) | Proof |
|---|---|---|
| `family_members.relationship` holds only the words of the enum `Relationship`. The migration 2026_12_28_003100 names the rows that do not fit and stops; it changes no row | 7bc9e3bd, 2b4aacbc, e5fe77db | `FamilyRelationshipSchemaTest`, 20 tests; one compares the words of both tables with the enum |
| A text field that is switched off while a write is on its way keeps the focus, and a second Enter sends nothing. One rule in the kit, `kit/forms/switched-off.ts` | c20abafa, e80fc9a2 | `hand-and-keyboard.browser.test.tsx` |
| The page of a video for the staff asks before typed words are lost | 61c5645e, 6c8caa75 | `pages/admin/videos/leave.browser.test.tsx` |
| The menu drawer of a phone is never wider than the screen | cb95328d, c1f32768 | `kit/navigation/drawer.browser.test.tsx` |
| A test closes its savepoints | 69b906c7 | `ReleasesSavepointsTest`, 8 tests |
| CR-44: the address of the trade licence | 3dabed61 | text only |

**For a local database with old sample data:** rows seeded before be164a99 can hold "child" or "relative". There the migration stops. Run `sample:reset` first.

## The menu drawer

The width was 22.5 times the size of the text. At 130 % that is 468 px, so on a phone of 360 or 390 px "Close" and "Sign out" stood beside the screen, in the areas of the patient, the doctor and the office. The drawer is now `min(22.5rem, 100vw - 30px)`: a strip of 30 px stays free, and a press on it closes the drawer.

- On a phone of 390 px at normal text nothing changes: the drawer was 360 px beside a strip of 30.
- On a phone of 360 px at normal text the drawer was as wide as the screen, without a strip. It is 330 px now.
- In the drawer long names wrap; before, they were cut. The bar of a wide screen still has one line for a name.

The test opens the real menus of the three areas at 360 and 390 px, 100 and 130 %, bn and en, with every group open.

## Savepoints in the tests

A test runs in one outer transaction, so every `DB::transaction()` of the app is a savepoint there, and Laravel never releases one. PostgreSQL looks through all the open ones for every row. The base of the tests (`Tests\Support\ReleasesSavepoints`, called in `TestCase::setUp`) releases the savepoint when its level ends, committed or rolled back. In a request or a worker the outermost `DB::transaction()` ends with a real COMMIT, which closes everything in it, so nothing piles up there and this says nothing about the speed of the app.

- Only a connection in the outer transaction of the test is touched. The race tests, with connections of their own, stay as they are.
- In an aborted transaction PostgreSQL refuses the release (25P02) and nothing changes: the test meets its error at the same place as before.
- The release goes straight to PDO, as Laravel's own SAVEPOINT does. `DB::listen` and the query log do not see it, and no counted number changed.
- `DORODI_KEEP_SAVEPOINTS=1` switches it off for one run, to tell a red test apart. `ReleasesSavepointsTest` is then red in 3 of 8, which is right.

| File | Savepoints open | Savepoints closed |
|---|---|---|
| `Sample/SampleDataTest` | not finished in 590 s | 36 passed, 404 s |
| `Sample/WebsiteSampleTest` | not finished in 590 s | 9 passed, 207 s |
| `Sample/Wp11SampleDoctorsTest` | 5 passed, 128 s | 5 passed, 100 s |
| Six files that had shared a list with them | 152 passed, 141 s | 152 passed, 128 s |
| `Core/Sample/SampleCommandsTest` | 7 passed, 5 s | 7 passed, 6 s |
| 30 files with small tests (list `c2`) | 693 passed, 462 s | 693 passed, 519 s |

The times are from a PC with other work. Long tests gain, small ones do not.

## Checked on `wp/join-4-points`

| Part | Code | Result | Log |
|---|---|---|---|
| Unit, all lists | the code of e80fc9a2 | 5,699 passed. 19 files failed on the full PC; alone, 322 passed. One of them was a real fault (a file not named in `site.css`), repaired before | `pt-u1` to `pt-u4`, `pt-again` |
| Browser: the touched files and their neighbours | the code of e80fc9a2 | 314, 82, 453 and 7 passed | `pt-green23`, `pt-n1`, `pt-n2`, `pt-w` |
| PHP: files that write or read a relationship | e80fc9a2 | 1,205 passed in 42 files; the ten others are in the table above | `pt-q05` to `pt-q13` |
| PHP with savepoints closed: nested transactions, afterCommit, locks, counted statements, races, `Architecture`, 249 files | the code of 69b906c7 | 5,811 passed, 4 skipped (they run by hand) | `sp-c1r`, `sp-c1x`, `sp-c1y`, `sp-c2` to `sp-c8` |
| Larastan and Pint | the code of 69b906c7 | no error | `sp-stan`, `pt-pint` |
| The drawer | the code of c1f32768 | 52 passed; 42 of them were red before | `dr-red`, `dr-green` |
| Unit tests of `kit/navigation`, `kit/layouts` and `site`, 18 files | the code of c1f32768 | 177 passed | `dr-unit` |
| Browser: keyboard, layouts, link focus, message under the bar, end of the session, both weight files | the code of c1f32768 | 81 passed | `dr-near` |
| Format, lint, types | c1f32768 | no error | `dr-static-head` |

The first run of the list `c1` was killed (signal 9), at the same place with the savepoints open and closed: `Architecture/RulesTest` and the races that fork stood in one process. Its 27 files are green in three runs. The likely cause is the 2 GB of the container; that is not proven. Keep `RulesTest` and the forking races in different runs.

Packed bytes on c1f32768. No ceiling was changed.

| What | Now | Ceiling | Room |
|---|---|---|---|
| **Start of the website home** | 175,718 | 176,000 | **282** |
| **Start of the doctors of the website** | 205,729 | 206,000 | **271** (was 665: the text fields) |
| Start of patient/home | 240,034 | 248,032 | 7,998 |
| Start of admin/home | 240,867 | 248,881 | 8,014 |
| First view of the videos at 360 px | 493,220 | 495,000 | 1,780 |
| The same with low data | 230,728 | 232,000 | 1,272 |
| First view of a patient at 360 px | 576,914 | 590,000 | 13,086 |

## Not proven after the join

- The whole PHP suite did not run on this branch. It is to run where 13a and 15a are joined.
- Two of the ten files never finished with the savepoints open, so for them there is no "before" to compare the result with. Of the 249 files, 57 ran both ways, with the same tests and results.
- The time on 4G is still not measured.
- Choices, switches and lists that are switched off during a write still lose the focus (noted in the README of the kit).

# Repairs of the payment path, taken over on 29 December 2026 (411c68cfc)

The payments (WP-13a) found four faults that were on this branch too. They were repaired there, and the commits were picked onto this branch one by one:

1. **A second press behind a window that has just closed.** For half a second a finger or the mouse reaches nothing where the window stood (`kit/feedback/nothing-behind.ts`). A key and a screen reader are never held back.
2. **A press on a button that waits.** It is no press: it ends no wish and starts none.
3. **A second answer to a question that fades away.** "Send it, then pay" and a moment later "Pay without it" would have paid without the recording. Now nothing is paid.
4. **An answer that got lost was called a failure.** The page now says in orange that nobody knows whether it arrived. This holds for the payment, the time let go, the recording, the form, the consent, a booking and the office.

What differs from WP-13a: the practice payment is still on this branch, so its button and its words stay. The news beside "Pay" stands in the steps page itself, so the line about the recording was written there (3fc846ca1).

## Checked

| What | Result | Commit |
|---|---|---|
| Unit, all files | 5,806 passed | 417d7154c |
| Browser, all 99 files without the weights | 2,549 cases: 2,519 passed, 30 red in three files | 417d7154c |
| The three files again after their repair | 41 passed | 411c68cfc |
| Weights, 2 files, no ceiling changed | 7 passed | 417d7154c |
| The PHP tests that read the word files | 161 passed | 3fc846ca1 |
| Build | clean | 417d7154c |
| Types, lint, format | clean | 411c68cfc |

After 417d7154c only tests changed. The 30 red cases were faults of the tests: two files pressed again within half a second after a window had closed, and one looked for a button that only WP-13a has. Eleven unit tests before that looked for a red box where an orange one stands now, or for words of WP-13a.

## Not proven

- The whole PHP suite did not run on this branch. No PHP file changed by these repairs. The whole suite was green on `wp/join-5`, which holds this branch as it was at 9737d1ce, with the same repairs in the form of WP-13a.
- Only Chromium was used.
