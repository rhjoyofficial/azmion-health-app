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
- `family_members.relationship` has no CHECK in the database, though the comment of the enum `Relationship` says so. It needs a migration.
- Text fields that are off while a write is on its way lose the focus on Enter. The page of a video for the staff (`pages/admin/videos/show.tsx`) does not guard typed words as the page of the doctor does now.
