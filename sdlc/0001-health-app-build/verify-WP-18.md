# Verify: WP-18 Vault (uploads, timeline, values, critical value alerts, sharing with a doctor)

- Change folder: `sdlc/0001-health-app-build/`. Reads plan-WP-18.md.
- This file is opened by step 0. It holds only what step 0 proves: the baselines that can be counted from files, and the names of WP-08 checked against the built code. Later steps add their blocks.
- Branch read: `wp/18-step0`, cut from `wp/08-accounts` at **bab79119** (WP-08 finished, not merged; main is 5b574b5a and is inside the branch).
- Date: 24 Dec 2026. Step 0 was done by reading and by `git grep`. No test was run, no container was started, no database was read.

## Review of the uploads (25 Dec 2026): what was repaired on `wp/18a-review`

One line for each finding of the independent review. Findings 1 (a title in the log) and 7 (launch list) are not repaired here.

| Finding | What stands now | Where | Test |
|---|---|---|---|
| 2a, open uploads | one login has at most `vault.max_open_uploads` (10) open in the vault of one person; one more ends the one that has been quiet for 15 minutes or longer, or is a 409 `too_many_open_uploads` (N2 below). Counted under the person lock for each login alone (lead, 26 Dec 2026), so a caregiver never blocks the owner; one whose day is over does not count | `Actions/Uploads/OpenUpload.php` | `UploadCeilingsTest`, `UploadCeilingRaceTest` (both isolation levels) |
| 2b, stored bytes | a vault of `vault.max_stored_mb` (2048) opens no new upload: 409 `vault_full`. Papers stay readable and deletable, and an open upload may be finished, so a vault can end above the number by what was open | the same; index `files_vault_owner_size_index`, migration `2026_12_23_018001` | the same, `Index/CeilingIndexTest` |
| 3, read behind a save | the app's save and edit answer with the whole paper, so they write one row in `access_logs` for everybody but the person, like opening it | `Http/Controllers/Api/VaultItemsController.php` | `AppSaveReadLogTest` |
| 4, repeated answers | every repeated answer of `Idempotency` carries `Cache-Control: no-store` | `app/Core/Http/Middleware/Idempotency.php` | `IdempotencyNoStoreTest`, `AppSaveReadLogTest` |
| 5, hidden colours | a page of the vault is laid on white before it is stored (`ImageLimits::$onWhite`); so are the papers and photo of a doctor and the identity photo of a number move (N4 below); the logo and the pictures of the website keep their transparency. A PNG with a colour key is redrawn at its own size before it is made smaller, for every area: GD forgot the key and showed the hidden colour. A key GD cannot compare whole (16 bit, or above the bit depth) is refused as unreadable | `app/Core/Files/ImageReencoder.php`, `Actions/Uploads/StoreUploadPage.php` | `PageOnWhiteTest`, `ImageReencoderOnWhiteTest`, `ImageReencoderColourKeyTest` |
| 6, file of another person | a file whose owner is not the person of the item is a 404, with an error line that holds the two ids | `Support/ItemPages.php` | `FileOwnerTest` |

The count of finding 2a needs no new index: for one person with 2,000 uploads among 101,800 the planner joins the indexes that
exist (person, login, expiry), reads 10 blocks and takes 0.27 ms.

The sum of finding 2b on PostgreSQL 18.7 with 203,000 rows in `files` (200 people, one of them with 4,000 files, vacuumed): the
planner takes the new index by itself and reads no row of the table. Without the index it reads 87 blocks through the index of
the owner, and here the rows of one person lie together; spread over months they do not.

```
Aggregate (actual rows=1.00 loops=1)
  Buffers: shared hit=6 read=14 written=13
  ->  Index Only Scan using files_vault_owner_size_index on files (actual rows=3600.00 loops=1)
        Index Cond: (owner_person_id = '00000000-0000-7000-8000-000000000001'::uuid)
        Heap Fetches: 0
Execution Time: 0.648 ms
```

### The second look (26 Dec 2026)

The reviewer read 28af58ed again: findings 1 to 6 are closed, nothing HIGH or MEDIUM is open. Four LOW ones, decided by the lead:

| Finding | What stands now | Where | Test |
|---|---|---|---|
| N1, one login can pass 2 GB | **accepted, no code.** Somebody fills the vault of a child, removes the child and adds the next one. It needs a real family that is signed in, the hourly limits allow about 14 GB a day at most (by arithmetic, not tried), and the alarm on free storage, which is on the list of the server package, sees it | | |
| N2, ten uploads that broke off | at the ceiling the upload of this login in this vault that has been quiet the longest is ended and makes room, one for one, when nothing (opening, page, original) has arrived for it for 15 minutes. The audit row says why, its files go after the commit. When something arrived for all of them just now, it is a 409 whose words ask to try again in a few minutes | `Actions/Uploads/OpenUpload.php`, `AbandonUpload.php` | `UploadQuietTest`, `UploadQuietRaceTest` (both isolation levels), `UploadCeilingsTest` |
| N3, "hidden" told from "deleted" | a page sent again for an upload that has ended is always a 409 `upload_closed`; while the upload is open a second try is still a 200. `AddOriginalPdf` had this order already | `Actions/Uploads/AddUploadPage.php` | `UploadClosedAnswerTest`, `OrphanPageFileTest` |
| N4, hidden colours outside the vault | the papers and the photo of a doctor and the identity photo of a number move are laid on white. The logo and the pictures of the website are not: staff choose them, and see-through is wanted there. Pictures stored before this change stay as they are | `UploadCredential.php`, `DoctorPhotoFiles.php`, `StartSupportNumberMove.php` | `PicturesOnWhiteTest` |

When the office makes `vault.max_open_uploads` smaller, a login above the new number goes on with one ended for one opened, so its count does not grow and falls as uploads finish or their day ends.

### The fresh walk (26 Dec 2026)

Somebody who had not built it walked the package with two browsers: nothing HIGH, 4 MEDIUM, 13 LOW, and one wish of the lead. All are repaired on `wp/18a-join`, each with a test that was red before.

| Finding | What stands now | Test |
|---|---|---|
| M1, a sign-in page counted as "arrived" | the sign-in page, 401 and 419 mean "You are signed out" in every call of the vault. Sign in opens in a new tab, the pictures stay on the page, and the same press goes on. Taken over from `wp/12a-booking` | `forget-history.test.ts`, `UploadSignedOutTest`, `add-signed-out.browser.test.tsx` |
| M2, a new paper opened in the middle of the page | it opens at the top and says once that it was added, the focus is on that word | `item.test.tsx`, `add-signed-out.browser.test.tsx` |
| M3, no way by pressing for an adult with a family share | "Health records" at the person on the Family page and on the person's page, exactly when `PersonAccess` says `vault_all`; the vault page has the way back | `WayToSharedRecordsTest` |
| M4, the forms had no list of what is missing | both forms use `ErrorSummary` with the focus, each line leads to its field | `add.test.tsx`, `share-new.test.tsx`, `forms-answer.browser.test.tsx` |
| L1, a deleted paper stayed under "Hidden" | the deletion takes the line away, and lines that are left from before are not shown | `HiddenPaperDeletedTest` |
| L2, a button on a paper that is gone ended on the 404 page | back to the records with one sentence, the same for a deleted, hidden, foreign and unknown paper. After deleting, Back asks the server. An address typed by hand keeps its 404, and so does a reader who can open the paper but may not change it | `GonePaperTest`, `VaultItemTest` |
| L3, the words of a limit in the wrong language | Laravel ran `auth` and `throttle` before the language was set. This was so for every route of the app, not only here. The language comes first now | `LimitLanguageTest` |
| L4, "press again" where it cannot help | only after a break, a busy server or no answer | `add.test.tsx` |
| L5, a later end with a suspended doctor | the words say that the end given before stays, and speak of no search | `ShareExtendTest` |
| L6, sideways scroll with large text | list and paper wrap at 360 px and 200 percent | `large-text.browser.test.tsx` |
| L7, the papers were not named in "My data" | "health records" is in both texts | `data-rights.test.tsx` |
| L8, the offline bar promised what the website cannot do | one new wording, in the shared kit, for all pages | `global-feedback.test.tsx` |
| L9, "Done" before every paper of the timeline | the kit's timeline has a state `event` that says nothing | `timeline.test.tsx` |
| L10, the focus fell away after choosing a doctor | the focus goes to the chosen doctor, the number found is said | `share-new.test.tsx` |
| L11, no name was offered | the kind and the day, until the person writes a name (decision 17) | `add.test.tsx` |
| L12, "From" later than "To" | it says so | `index.test.tsx` |
| L13, settings without unit, raw keys in a refusal | MB and KB; a refusal names the setting as the page does. The rest of that sentence is still English on the Bangla page, as for every setting | `value-view.test.tsx`, `SettingRefusalNamesTest` |
| The end of a share while the paper is open | the page closes at that moment (decision 42) | `item.test.tsx` of the console, `DoctorShareTest` |

**The checks after the repairs (26 Dec 2026, code of 8a1c13d8).** Every PHP test file ran once, counted from the logs: 690 files, none missing.

| Part | Files | Result |
|---|---|---|
| Vault, Accounts, Foundation, Admin, Ui, Health, Architecture, and 67 others that look at limits, language or settings | 405 | 6,794 green, 3 red, 3 skipped |
| All the others, because the order of the language reaches every route: Schema, Unit, the rest of Doctors, Core, Payments, Prescriptions, Sample, Dev, Support and the single files | 285 | 7,450 green |
| Unit tests of the pages | all | 3,999 green, 1 red |
| Browser tests | all, some twice | 1,416 and 1,144 green |

The 3 red were `VaultRoutesTest`, whose table did not name the new way back on the three routes of one paper (8a1c13d8). The 1 red was `kit/test/vault-pages.test.ts`, whose list of addresses did not know the way back to the Family page (fd7f7b41). Both are green since. The 3 skipped are in `DeletionChecksTest`: they guard the state before the person sections were built. The first page of a patient is 583,816 bytes, the ceiling is 680,000. Types, format, Larastan, Pint and the build are clean. Lint had 5 old warnings, and warnings count as errors here (`denyWarnings`), so it was not clean; it is since 6be0fd7d.

**For the join with the website (L3).** `SetLocale` stands before `throttle` on every route now, and it may ask for the own language of the signed-in person. On the public website nothing may wake the session. So at that join run the tests of session, cookies and language of the website (`tests/Feature/Web`), and look once at the order of the website's own middleware, with `route:list -v` or a test.

**Known.** When the idle time ends on the add page, the dialog offers "Sign in again" on the same page only, so the chosen pictures are lost there; "sign in in a new tab, this page stays" comes with the package "session end and touch".

### The second walk (26 Dec 2026)

The same walker looked again, on the build of 8a1c13d8. Everything of the first walk is gone. New were two MEDIUM and four LOW. All six are repaired, each with a test that was red before, and so is one raw key the lead saw on the Family page.

| Finding | What stands now | Test |
|---|---|---|
| N1, the doctor's page stayed open after the end when the clock of the device was set back | the time that has gone is read from two clocks (`lib/time-gone.ts`): the date, and the one that nobody can set but that may stand still in sleep. At every look the larger step of the two is added, so a clock set back does not hide a sleep, as long as the two do not fall between the same two looks. If they do, the page closes late by the length of the sleep, and the question before the links end (4 minutes) limits it. It is used for the end, for the question before the links end, for coming back to the tab, and for the picture links of the patient's own page. A clock set forward only asks too early | `time-gone.test.ts`, `item.test.tsx` and `share-check.test.tsx` of the console |
| N2, signed out and then Hide, Save, Delete or "Yes, share": the sign-in page opened far down | another page opens at its top with the focus on its heading, the same page keeps its place (`lib/next-page.ts`, taken over from `wp/12a-booking`). It holds for hide, show, change, delete, share, later end, stop, and add. A page that only asks for its own props again opens another page at the top too (`lib/open-at-top.ts`) | `signed-out.browser.test.tsx` with the real client, 7 ways at 360 and 1,280 px |
| N3, the error list led under the page head | a field and its label stand below the head, for every page of the vault from one place (`vault-frame.tsx`) | `forms-answer.browser.test.tsx` at 360 and 1,280 px |
| N4, "press again" after a 404 while adding | "This paper cannot be added here now": the right has ended, or somebody else is signed in. The server gives one answer for both, so the page says both. What was typed stays. A 404 in the middle of the sending opens the upload anew once, because it can also mean that only the upload is over | `add.test.tsx` |
| N5, a link on Family that led to a 404 | the list asks for the same permission as the page (`PersonGuard::mayActForOthers`). The sample account PAT has the family role now, as real heads of a family do | `WayToSharedRecordsTest`, `SampleDataTest` |
| N6, a refused setting named the wrong one | "Longest share window" cannot be 48 hours: "Share window choices" would offer a longer one | `SettingRefusalNamesTest` |
| Found while N1 was repaired: "24 hours" counted from the clock of the device | both share pages get the time of the server (`now`) and count from it with the clock nobody can set (`lib/server-clock.ts`), so when in doubt a share ends too early; they ask for a new time when the page is seen again: the lengths, the first and the last own day, and the end the question names | `server-clock.test.tsx`, `share-new.test.tsx`, `shares.test.tsx`, `SharesPageTest` |
| `accounts.relationship.child` on Family | no word was missing: the sample data wrote relationships the app does not know. They are son, daughter and sibling now. A database that was seeded before keeps the old rows | `SampleDataTest` |

**The checks after the second walk (26 Dec 2026, code of 2017a037).**

| Part | Files | Result |
|---|---|---|
| Vault, Accounts, Architecture, Admin, Ui, Health, Sample, Core, and a part of Doctors and Foundation | 325 | 5,449 green, 3 skipped (the same three) |
| Of these once more, because the first two lists ran before the share pages got the time of the server: every file that opens a share page or reads the contract | 10 | 321 green |
| Unit tests of the pages | all | 4,054 green |
| Browser tests | all, some twice | 1,414 and 299 green, 2 red |

The 2 red are in `pdf-pages.browser.test.tsx`, which nothing here touches: one ran over its 60 seconds while the PC was full, the next one failed after it. The file alone is green, 22 of 22. The first page of a patient is 583,982 bytes, the ceiling is 680,000. Types, lint (no warning), format, Larastan, Pint and the build of the head are clean. The other 365 PHP files (Schema, Unit, Prescriptions, most of Payments, Doctors and Foundation) were not run again: they were green on 8a1c13d8. What changed on the server since is one permission question moved into a function of its own, the list of links on Family, one prop, one sentence of a setting, and the sample data; the tests of all five ran.

**Known after the second walk.**
- Whoever is signed out and presses "Yes, share" finds the sign-in page at its top, but what was chosen is lost. Adding a paper keeps everything; sharing gets the same in a later package.
- The pages under "Account" use the same shared sends and still open the sign-in page at the old place; the same one argument cures them.
- A phone that slept while the share form was open, without the network when it wakes: the time of the server is old then, and the share ends earlier than the words of the choice say, never later. The question names the end before anything is sent.

### The third walk (26 Dec 2026)

The same walker, on the build of 8c69ed2b: N1 to N6 are gone. One MEDIUM and one LOW were new, and both are repaired with tests that were red before.

| Finding | What stands now | Test |
|---|---|---|
| W1, "Extend" with a length ended later than the form said (up to 3 minutes 46 seconds) | what is shown is what is sent. A form has one end (`useShareEnd` in `parts/share-end.tsx`): it is shown, the question names it, and it is sent as a moment (`ends_at`), never as a length. It is counted anew once a minute while somebody can see the form, stands still while the question is open or the answer is on its way, and is counted anew after a refusal, whose words stand beside the field. A slow line gives an earlier end, never a later one. The API still takes a length; the web routes would take one too, because both use the same request class, but no page sends it | `shares.test.tsx`, `share-new.test.tsx`, `ShareExtendTest`, `ShareWindowTest` |
| W2, a wrong PIN was told by the dialog and by the page behind it, which also moved to its top | the answer to the second step is marked as the dialog's before the page is shown (`keepInDialog` in `kit/auth/code-step.tsx`), so the page says nothing and keeps its place, also after "Cancel" and after the right PIN. It holds for the pages of the vault, for every page under "Account" and for the security page | `wrong-pin.browser.test.tsx` with the real client |

**The checks after the third walk (26 Dec 2026, code of e4ef8076).** No PHP code of the app changed, only pages and tests. PHP: Vault, Architecture, Health, and a part of Accounts, Admin, Ui and Doctors, 1,734 green. Unit tests of the pages: all, 4,062 green. Browser tests: the vault, the shared records of a doctor, the Account pages, the sign-in parts and the PDF pages, 443 green; the other browser tests were not run again. The first page of a patient is 583,996 bytes, the ceiling is 680,000. Types, lint (no warning), format, Pint and the build of the head are clean. Larastan was not run again, because no PHP code of the app changed.

**Looked at in Chrome, the page beside the database (1,280 px English, 360 px Bangla).** The database held the end of the page to the second in every case: a new share after the form lay open for 150 seconds and the question for 70; a later end by a length, sent at once, after 150 seconds, and with an answer that came 180 seconds late; and an own last day. A wrong PIN at "Delete this upload": the words stood in the dialog, the page did not move and said nothing, also after "Cancel"; after the right PIN the paper was deleted.

**Closed after the third walk: a paper that the doctor can read until later already (code of 3c1fa055).** Such a paper keeps the later end when it is shared again with an earlier one (decision 39, unchanged), but the question named the earlier end. Now:

- The question names the real end of every chosen paper. New papers stand under the chosen end; papers with a later end stand under their own, with "That stays. To end it earlier, stop that share" and the way to My shares. When it is so for all of them the title is "Already shared for longer", nothing can be sent, and the button opens My shares.
- When "Look over and share" is pressed, the page asks `GET /app/people/{person}/vault/shares/doctors/{doctor}`: behind the same right, middleware and `ShareGuard` as the form, only this doctor, only papers of this person, ids and ends, `no-store`. Without an answer the question does not open and the page says why. The end that the form shows stands still from the press on.
- After the send My shares says what the server did (`justShared`, from `SharedPapers`), also when another window changed the share meanwhile: how many papers keep which later end, or "Nothing new was shared". Counts and ends only, no title and no name, because it waits in the session for the next page. If another window of the same login opens a page in just that moment, that window takes it, and the page says only "The papers are shared", without an end.
- Compared to the minute that is shown: later by seconds is not later.
- API: `POST .../shares` answered with the real ends already; a test holds it now and the README of the module says it.
- Found on the way: with the text at 200 percent "Choose another doctor" pushed the form to 411 px on a phone of 360 px. Its words wrap now.

Tests: `ShareFormTest` (the new address; caregivers, a family share, a doctor, a stranger), `SharesPageTest` (none, some, all later, one minute, given in another window, the API), `share-new.test.tsx`, `share-answers.test.tsx`, `share-again.browser.test.tsx` (360 px, both languages, large text, the focus comes back), and the security page in `wrong-pin.browser.test.tsx`.

The checks: PHP 1,750 green (Vault, Architecture, Health, and a part of Accounts, Admin, Ui and Doctors), 782 more in the files that read the list of routes, 292 in the files that read the language files. Unit tests of the pages 4,079 green. Browser tests of the vault, the shared records, the Account pages, the sign-in parts and the PDF pages 452 green; in the first run the browser closed in the middle of the PDF pages, and the batch is green in the second. The first page of a patient is 584,782 bytes, the ceiling is 680,000. Larastan, Pint, types, lint, format and the build of the head are clean. After these runs only one Bangla sentence changed; the share pages, the language files and the build ran again after it.

Looked at in Chrome, the page beside the database (1,280 px English, 360 px Bangla): none, some and all later, and the race of two windows in both directions. The words and the stored ends were the same every time, and nothing was written when nothing was new. A wrong PIN on the security page is told in the dialog only; the page keeps its place and the number that was typed.

## Step 0: baselines

Paths are under `apps/server/`. "Pinned" = the test that goes red when the number changes.

| Baseline | Today | After 18a | After 18b | Where it was counted | Pinned in |
|---|---|---|---|---|---|
| Setting definitions | **230** | 236 (+6) | 244 (+8) | `database/data/settings-catalogue.php`, rows with `'key' =>` | `tests/Feature/Core/Settings/SettingCatalogueTest.php` lines 333, 334, 460, 699 |
| Settings nobody reads yet | **177** (limit 177) | 175 | 174 | `SETTINGS_NOT_READ_YET` | `tests/Feature/Core/Settings/SettingsReadInCodeTest.php` line 31 |
| Limiter names | **19** | 21 | 22 | `app/Core/Settings/Checks/RateLimitShape.php` lines 21 to 27 | the catalogue test |
| Migrations | **94**, last `2026_12_22_003090_add_deletion_wait.php` | 95 | 97 | `database/migrations` | none found |
| Permission rows | **186** (172 of the spec, 14 added) | 186 | 186 | `database/data/permission-matrix.php`, rows with `'spec_action' =>` | `tests/Feature/Foundation/PermissionCatalogueTest.php` lines 85, 107 |
| Permission keys of the vault | **8** | 8 | 8 | the same file, lines 529 to 577 | the same |
| Person-data map rows | **110** (53 built, 57 open; 6 open ones are the vault's) | 6 more built | no change | `database/data/person-data-map.php`, rows with `'implemented' =>`; the vault's are lines 123 to 128 | no fixed number (`PersonDataMapTest` counts for itself) |
| Queues | **3**: `default`, `maintenance`, `reports` | 3 | 4 (`critical`) | `app/Core/Queues/QueueName.php` | `tests/Architecture/QueuesTest.php` (every named queue has a supervisor) |
| Horizon supervisors | **3**: `supervisor-1` (`default`), `supervisor-maintenance`, `supervisor-reports` | 3 | 4 | `config/horizon.php` lines 201 to 241 | the same |
| References to `files` | **18** foreign keys and 1 array column (`insurance_claims.document_file_ids`) | 21 (`vault_item_pages.file_id`, `original_file_id` twice) and 1 | the same | `database/migrations` | `FilesPointedAtTest` (to be built) |
| Sample seed version | `wp09-1` | gains `wp18-1` | bumped again | `config/core.php` line 65 | `tests/Feature/Core/Sample/SampleCommandsTest.php` line 85; `tests/Feature/Sample/SampleDataTest.php` line 340 |
| PHP test files | 429 | | | `git ls-files`, `*Test.php` under `tests` | none |
| JS test files | 245, of them 15 browser files | | | `git ls-files`, `*.test.ts(x)` under `resources` | none |

The numbers after 18a and 18b hold only if nothing else is merged in between.

New limiter names, no clash with the 19: `upload_pages`, `vault_files` (18a), `vault_values` (18b). The 19: `otp_send`, `otp_verify`, `pin_verify`, `second_step`, `two_factor`, `api`, `public`, `qr_verify`, `booking_write`, `upload`, `ai_helper`, `hw_lookup`, `webhooks`, `exports`, `media`, `invites`, `invite_sms`, `nid_save`, `patient_lookup`.

Who holds the vault keys that matter here (letters of the matrix): `vault.records.read` PAT, FAD, CG, DOC, DUT, HW (S) and SUP, ML (R); `vault.critical_alerts.acknowledge` DUT and SUP only.

## Step 0: open for the lead

- [ ] Test counts of main after WP-08 is merged: PHP, JS (jsdom), JS (Chromium). Not counted here: they need a run.
- [ ] EXPLAIN: does the person index of `access_grants` serve "My shares", also with the shares that ended in the last 30 days? The index is there (`database/migrations/2026_12_12_000220_create_access_tables.php` line 22). Not run here: it needs a database.
- [ ] After the merge: `git diff bab79119..main -- apps/server/app`, read over the files of the table below.
- [ ] The points in plan-WP-18.md, "Step 0: for the lead".

## Step 0: the names, one by one

Every row was found with `git grep` and read. "As planned" = the name and the shape the plan was written with. "Other shape" = built, and the plan was corrected. Nothing on the list of step 0 is missing.

`A/` = `app/Modules/Accounts/`. All paths under `apps/server/`.

### The list of step 0

| Piece | Verdict | Where | What the plan has to know |
|---|---|---|---|
| Privacy filter | other shape | `A/Support/PrivacyFilter.php` 41, 58, 71, 85; registered in `A/AccountsServiceProvider.php` 107 | the scope takes TWO arguments, `withoutHiddenFor($viewer, $personId)`, and comes last; `hiddenIds()`, `hides()`; it knows four tables (`A/Support/HiddenItemType.php` 18) and gives nothing on any other, `timeline_entries` included |
| `HideItem` | as planned | `A/Actions/Access/HideItem.php` 42 | asks `manage`; holds family, then person (48); a rule that already stands comes back with no event (53) |
| Its event | as planned, no actor | `A/Events/ItemHidden.php`; fired inside the transaction, `HideItem.php` 66 | `personId`, `itemType`, `itemId`, `hiddenFromUserId` (null = everyone); its twin is `ItemShown` |
| `UnhideItem` | other shape | `A/Actions/Access/UnhideItem.php` 33 | asks a fresh step-up and the cool-off |
| Its routes | as planned | `A/routes/web.php` 183, 184; `A/routes/api.php` 113, 114 | `app.people.hidden-items.store`, `.destroy` (the second with `step_up`); the API parameter is `{person}` |
| `ErasureContext` | as planned | `app/Core/DataRights/ErasureContext.php` 11 | `run`, `personId`, `userId` |
| `ErasureReport::files` | as planned | `app/Core/DataRights/ErasureReport.php` 48, 56 | `files(list): self`, `fileIds()` |
| `DeleteErasedFilesJob` | as planned | `A/Jobs/DeleteErasedFilesJob.php` 29, 48; queued by `A/Support/Erasure/ErasedRecord.php` 63 | 100 files a job (30), queue `maintenance`, one `deletion_logs` row per file |
| Loud refusal of the export | as planned | `A/Support/Export/ExportFile.php` 33, 67; job `A/Jobs/ExportDataJob.php` 53, 63 | refuses files, unknown keys, a name given twice |
| Queue `reports`, worker, `retry_after` | as planned | `app/Core/Queues/QueueName.php`; `config/horizon.php` 232 to 241; `config/queue.php` 82 | connection `redis-reports`, timeout 300, `retry_after` 330; `A/Support/ExportJobs.php` 76 starts no running export twice |
| `SectionPart` | other shape | `A/Support/Sections/SectionPart.php` 16 | a word in a line is `SectionPart::word(name)`, not an `@` word |
| `SwitchedOffPeople::isOff` | as planned | `app/Core/People/Contracts/SwitchedOffPeople.php` 16; bound in `A/AccountsServiceProvider.php` 73 | Core default: nobody |
| `SwitchedOff` (SQL text) | as planned | `A/Support/SwitchedOff.php` 26, 38, 49, 60, 69 | `openSql(alias)` covers removed, erased and switched off; `tests/Architecture/RulesTest.php` 365 refuses a filter written by hand |
| `Families::managersOfId` | as planned | `A/Support/Families.php` 175 | also gives the own login of a switched-off person |
| `PersonFacts::forDuty` | as planned | `A/Support/PersonFacts.php` 22; `A/Support/DutyFacts.php` | `name`, `birthDate`, `sex`, `phone`, `loginId` |
| `PersonFacts::birthDate` | other shape | `A/Support/PersonFacts.php` 44 | the danger check uses this one, not `forDuty`; two lists of allowed files, `RulesTest.php` 417, both empty |
| `AcceptDeletion` | as planned | `A/Actions/DataRights/AcceptDeletion.php` 61 | 409 `erasure_blocked` with a sentence, never the bare word |
| `KeepAccount` | as planned | `A/Actions/DataRights/KeepAccount.php` 57 | at the sign-in gate, on a ticket |
| `KeepDependant` | as planned | `A/Actions/DataRights/KeepDependant.php` 35 | by a manager |
| `UndoDeletionAccept` | as planned | `A/Actions/DataRights/UndoDeletionAccept.php` 39 | by an admin, with a reason |
| `RunDeletion` | as planned | `A/Actions/DataRights/RunDeletion.php` 38; caller `A/Jobs/EraseDuePersonJob.php` | calls `EraseAccount` or `EraseDependant` |
| Column `stopped_by` | as planned | `database/migrations/2026_12_22_003090_add_deletion_wait.php` 56, 66 | any word of the shape; `open_critical_alert` is known already (`A/Support/StopReasons.php` 18) |
| `ActingFor` | as planned | `tests/Support/ActingFor.php` 34, 54, 77 | `asCaregiver`, `asFamilyManager`, `assertAuditedActingFor` |
| `LegalHolds` | as planned, no SQL twin | `A/Support/LegalHolds.php` 19, 39 | the twin for lists is WP-18's (plan-WP-08 Interfaces 21) |
| `NestedIdTest` | other shape | `tests/Feature/Accounts/NestedIdTest.php` | cases written by hand; it does not scan all routes, so the vault adds its own cases |
| `PolicyScopeTest` | as planned | `tests/Architecture/PolicyScopeTest.php` 44 | a new policy needs a row in `policyScopeRows()` |
| `config/horizon.php` reads every named queue | yes | `config/horizon.php` 201 to 241 | proven by `tests/Architecture/QueuesTest.php` when it runs; here by reading: 3 names, 3 supervisors |

### The other rows of "What stands today" and the assumptions

| Piece | Verdict | Where | What the plan has to know |
|---|---|---|---|
| Vault tables and models | as planned | `app/Modules/Vault/Models` (6 models); migrations `2026_12_13_000800`, `000810` | still no Action, policy or route |
| `FileStore` | as planned | `app/Core/Files/FileStore.php` 85, 125, 178, 200, 221, 296 | line numbers of the plan hold; new since: `servePublic()` 268, not for the vault |
| `ImageReencoder` | as planned | `app/Core/Files/ImageReencoder.php` 51, 58, 79, 90 | constants as written |
| `ObjectPath` | as planned; `vaultPage` not built | `app/Core/Files/ObjectPath.php` 25, 114 | the path of identity evidence is built (114) |
| `PersonAccess` | as planned | `A/Support/PersonAccess.php` 118, 154, 160, 230, 309 | a live `doctor_share` answers `shared`; `doctors.status` is not read |
| `Scope`, `PersonBasis`, `BindPerson`, `PersonGuard` | as planned | `A/Support/Scope.php` 21, 22; `A/Http/Middleware/BindPerson.php` 56, 64; `A/Support/PersonGuard.php` 32 | 13 scopes; sets the audit role `PAT`, `CG` or `FAD` |
| `GrantAccess`, `RevokeAccess` | other shape | `A/Actions/Access/GrantAccess.php` 30; `A/Actions/Access/RevokeAccess.php` 24 | `RevokeAccess` takes the Accounts model: point 1 for the lead |
| `SensitiveAction`, `PinResetCooloff` | as planned | `A/Support/SensitiveAction.php`; `app/Modules/Foundation/Support/PinResetCooloff.php` 25, 35 | `active()` and `endsAt()` |
| `ExportBundle` | as planned | `app/Core/DataRights/ExportBundle.php` 22, 37 | `addFile` has no name yet |
| `ZipWriter` | as planned | `A/Support/Export/ZipWriter.php` 16 | one string in memory; its head (12) says a large zip can reach a temp file |
| `ErasureBlocker` | as planned | `app/Core/DataRights/ErasureBlocker.php` 15; tag `app/Core/DataRights/PersonDataRegistry.php` 20 | asked at the accept, before the last notice and at the end (`A/Support/DeletionChecks.php` 144) |
| Map rows not built stop a deletion | not in the plan | `app/Core/DataRights/PersonDataMap.php` 20, 134 | point 2 for the lead (`files.owner_person_id`) |
| Doctor shares in the export | not in the plan | `A/Support/Sections/CaregiverSection.php` 92 | point 3 for the lead (`not_in_copy`) |
| Danger list handler | as planned | `app/Modules/Vault/RuleData/CriticalValueEntries.php` 50, 72, 158 | `allowed` is null today |
| Settings | as planned, new lines | `database/data/settings-catalogue.php` 467, 557, 565, 573, 581, 589, 1233 | `uploads.allowed_types`, `uploads.max_original_mb` and `files.url_minutes` are read already |
| Notifier | as planned | `app/Core/Notify/Notifier.php` 47; `app/Core/Notify/DeliverNotification.php` 42, 81 | no `queue` argument yet; names `default` itself; holds back text, push and e-mail for a switched-off person |
| SMS | as planned | `app/Core/CoreServiceProvider.php` 184; `app/Core/Notify/Sms/SmsSender.php` 15 | no gateway; `available()` |
| Access log | other shape | `app/Core/Audit/AccessLogger.php` 23; `app/Modules/Foundation/Http/Middleware/SetActiveRole.php` 41 | wants a model as subject: point 7 for the lead; the web role is set for every web route |
| `BasePolicy` | as planned | `app/Core/Auth/BasePolicy.php` 62, 68, 74 | `hasConsultWith`, `hasShare`, `isEmergencyAccess` |
| Poll header | as planned | `app/Modules/Foundation/Http/Middleware/IdleTimeout.php` 61 | `X-Dorodi-Poll` |
| Health checks | as planned | `config/health.php`; `app/Core/Health/HealthCheck.php` 11 | 7 checks today |
| Doctor directory | second contract exists | `app/Core/Directory/PublicDoctorDirectory.php` 65; default bound in `app/Core/CoreServiceProvider.php` 161 | point 4 for the lead |
| Broadcast channels | as planned | `routes/channels.php` | none |
| Kit `FileUpload`, `reduceImage` | as planned | `resources/js/kit/forms/file-upload.tsx`; `resources/js/kit/forms/reduce-image.ts` | as quoted in the plan |
| A1 (built as plan-WP-08 decisions 18, 31, 33 say) | holds | rows above | |
| A2 (names of the migrations) | holds | last is `2026_12_22_003090` | `2026_12_23_018000` sorts after it |
| A3 (person index of `access_grants`) | the index exists | `database/migrations/2026_12_12_000220_create_access_tables.php` 22 | whether it is enough: EXPLAIN, open |
| A4, A5, A6 (screens, sample values, shift kind) | not a question to the code | | stay as written |

## 18a group E: how long one deletion takes

Asked by plan-WP-08 line 730 and point 9 of plan-WP-18: under 3.5 seconds on average on the one `maintenance` worker, timed with 100 papers of two pages.

**Result: 3.76 s on average, over the 3.5 s of the plan. Accepted by the lead as a deviation on 25 Dec 2026.** Four runs: 3.02, 3.13, 3.89 and 5.00 s. A fifth, after the last repair (57c0701f) and after the acceptance, took 4.88 s; with it the average is 3.98 s. Condition: a full PC, with the runs of several builders beside it; the objects lie in the object storage of the same PC. The time is `RunDeletion` plus every `DeleteErasedFilesJob` it queues. Logs in `H:/WORK/AZMION/wp08-scratch/w18e/out/`: `green1`, `names`, `grow`, `fix`.

| Papers of two pages | Files | Erasure | Files deleted | Together |
|---|---|---|---|---|
| 1 | 2 | 0.37 s | 0.03 s | 0.40 s |
| 10 | 20 | 0.25 s | 0.23 s | 0.49 s |
| 50 | 100 | 0.40 s | 1.42 s | 1.82 s |
| 100 | 200 | 0.45 and 0.72 s | 2.58 and 3.18 s | 3.02 and 3.89 s |
| 200 | 400 | 0.98 s | 5.92 s | 6.90 s |
| 400 | 800 | 1.60 s | 11.74 s | 13.34 s |

- What grows is the files, in a straight line: six queries and one delete in the storage for each, about 15 ms. A paper adds one query to the erasure.
- 3.5 s is a number for planning, nothing in the app stops at it: slower deletions make the queue of the one worker longer.
- What does stop a job is the 60 seconds of the worker (`config/horizon.php`). **Read in the code, not tried:** an erasure that is cut off rolls back as a whole, is tried three times, is then marked `failed` with a word to staff, and is tried again the next morning at 10:00; so a vault too big for 60 seconds would never be erased (an estimate from the table: above 15,000 papers). A job of files that is cut off keeps what it has deleted, because each file has its own transaction, and the next try does the rest.
- Tried: a job of files that is lost, and a storage that refuses a page. The purge and the sweep finish both (`VaultErasureTest`).

### Open before launch

- Measure again on the server, with its own storage.

## 18a join: page tests that are slow under load

Three unit test files run past the limit of 5 seconds for one test when other work fills the PC. Alone, with a limit of 60 seconds, all 16 tests pass (26 Dec 2026), so it is no fault of the pages, and their limit is not changed in this package:

- `resources/js/pages/admin/accounts/phone-move-words.test.tsx`
- `resources/js/pages/admin/brand/index-stale.test.tsx`
- `resources/js/pages/admin/data-rights/open-request.test.tsx`

In the whole run of 26 Dec 2026 five more files ran past a limit, some with followers in the same file. When a check is cut off, axe is still running, so the next ones in the file fail with "Axe is already running". Each file was run again with less beside it and the usual limits, and is green; no limit was changed:

| File | In the whole run | Run again |
|---|---|---|
| `resources/js/kit/schedule/extra-hours.test.tsx` | 1 red, over 5 s | 7 of 7 green |
| `resources/js/pages/patient/account/family-member.test.tsx` | 8 red: one over 5 s, seven followers | green, the three files of these rows together 38 of 38 |
| `resources/js/pages/patient/home.picker.test.tsx` | 4 red: one over 5 s, three followers | green, see above |
| `resources/js/pages/dev/ui-kit/sections/forms.test.tsx` | 2 red: one over 5 s, one follower | green, see above |
| `resources/js/lib/pdf-pages.browser.test.tsx` | 2 red: the memory test over 60 s, and "cancel" after it | 22 of 22 green |

On the same afternoon, on a fuller PC, 120 of 820 page tests in 15 files went red at once: seven files of `resources/js/pages/patient/vault`, six of `resources/js/kit/accounts`, `kit/i18n/surfaces.test.ts` and `kit/test/vault-titles.test.tsx`. The errors are the limit of 5 seconds and what follows from it. Run again with a limit of 60 seconds, all 529 tests of these 15 files are green.

## 18a join: the consent gate in the route table

No fault for any user. The rule of `ConsentGateRoutesTest` is that every signed-in route names the gate `consent-current` or stands on its open list with a reason. The three routes under `api/v1/doctor/shared-with-me` did neither, so the test was red in the whole run. They name the gate now (377ef540), and `VaultRoutesTest` says the same (0dbd3ef2).

The message of 377ef540 says more than is true: it speaks of a doctor who is held back. `EnsureConsentCurrent` holds patient accounts only, so a doctor passes as before.

## 18b: measured values and alerts (30 Dec 2026)

Branch `wp/18b-values`, cut from `wp/17b-paper`. Built after decisions 25 to 38 and 48 of the plan. The table of runs stands at the end of this block.

### Who sees a dangerous value

| Who | What | What holds it |
|---|---|---|
| The person, and the managers of their family | the value everywhere, marked in words; the message once no doctor has answered in time, or one has | `VaultAccess::values()`, `ShowPatientAlert` |
| A caregiver with the health record | the same, but nothing of a value or a report hidden from them; no hospitals near by, because they tell where the person lives | the same; `HiddenValueTest`, `EscalationTest` |
| An adult with a family share | the value; no message and no banner | `ValuesPagesTest` |
| A doctor with a share of the report | its numbers, without one hidden from them, and nothing that says so | `ListValues::ofPaperForDoctor()`, `HiddenValueTest` |
| Every doctor on duty | the list: kind of value, time, state. No name, no number | `DutyAlertPagesTest` |
| A doctor on duty who opens it | name, age, sex, the value, the latest one that joined it, the limits. Also when the person has hidden it (decision 32). No way to the report or the record. Each look is in the access log | `ShowDutyAlert` |
| The one doctor who has the alert | one phone number after a press: the person's own, or a family manager's. Never a caregiver's. Each look is in both logs | `ShowAlertPhone`, `AlertOutcomeTest` |
| The office, a doctor off duty, any other login | nothing | `DutyAlertPagesTest` |

### What happens when nobody answers

1. No doctor on duty: the alert is escalated in the same moment, and the page of the save shows 999, the helplines and the hospitals at once.
2. Nobody takes it in `alerts.critical_ack_minutes`, or a doctor takes it and writes no outcome in `alerts.critical_outcome_minutes`: a command of the scheduler escalates it, every minute, without a queue or a worker in between.
3. Escalated means: a message in the app and an SMS to the person's side and to the caregiver who typed the value (also one that only joined the alert). The words name no illness and no number.
4. It stays before every doctor on duty, in this shift and in every later one, until one writes how it ended. "Not reached" does not end it.
5. When the app could tell nobody, the doctors read "The app reached nobody: please call".
6. When the escalation itself stands still, or an alert is open for a day, the health page of the system turns red (`AlertWatchTest`). Nobody's record can be erased while an alert is open.

Not covered: nobody is called by a machine, and no person of the office is asked. If no doctor of a later shift opens the desk either, the red health page is the last guard.

### The privacy readings

A reader who had not written the code read it twice (`d0621a792`, `24f3d7f7f`). First: 2 medium and 5 low points. Second: clear. The repairs: 767c600c5 and 85549bde1, 8f98a87ea and ae7c283f3.

### Where the build leaves the plan

- The messages of an alert go by the queue `critical`, which has a worker of its own.
- WP-11 has the roster, so the module asks it through a class (`DutyRoster`), not through a contract.
- The form names a kind of value by its id, and so does the address of its history; the plan had the code there.
- `GET /observation-types` tells the app which kinds there are; the route table did not have it.
- The history of one kind is a list, not a table.

### Decided while building, to be confirmed

- A supervisor without a seat sees escalated alerts and those whose shift is over.
- A doctor on duty who belongs to the person's own side may take the alert; the audit line says so (`is_own_side`).
- The clock of a phone may run 5 minutes ahead; that is taken as now.
- For the medical lead: every limit of the danger list and the 11 kinds of values are samples; whether a doctor from whom the value is hidden should leave the alert to another.

### A fault of the work itself

4d377b1a8 emptied the file of the Bangla refusals (`vault_errors/bn.json`): a script opened it for writing before it had read it. Found by the lead and by the tests of the word files, back in e623b97c1. The keys of all Bangla and English word files were compared afterwards: equal.

### A hidden value on its own paper

`ListValues::ofPaper()` asks who is looking since 745c09df0; before that a number hidden from a caregiver still stood on the page of its report. A doctor with a share goes by `ofPaperForDoctor()`, which leaves out what is hidden from exactly this doctor. The tests, all in `HiddenValueTest`:

- "sends a hidden value to no caregiver it is hidden from, at any door, and still to the own side"
- "sends it to an adult of the family from whom nothing is hidden, and not to the one it is hidden from"
- "sends it to no doctor it is hidden from, and to another doctor with the same share"
- "says to nobody that something is missing: the page is the one of a paper without that number"
- "keeps a hidden dangerous value before the doctor on duty, who has to answer it, and takes the alert from a caregiver it is hidden from"

### The runs

| What | Result | Where and on which commit |
|---|---|---|
| Outcome of an alert, escalation, the words of every refusal | 48 passed | this PC, ebcd29f19 |
| The races of an alert, two real connections, both orders, both levels | 18 passed | this PC, ebcd29f19 |
| Values, alerts and roster without their code | 126 red, 8 green | this PC, 07557b995 |
| The points of the first privacy reading without their code | 19 red (some by faults of the tests, repaired in 2d394f547), 60 green | this PC, 767c600c5 |
| The low points without their code | 8 red, 119 green | this PC, 8f98a87ea |
| The five cases of a hidden value on its paper, with the question taken out of `ofPaper()` and `ofPaperForDoctor()` | 5 red, each because the hidden potassium stays on the page of the paper; green with the question. A first red run (52802474041) had proved one of five only: the others failed on English names on a Bangla page | GitHub, run 52820808089, 50a5bce37 (a commit for this run only); green in run 52820696542, d04b6716b |
| Page tests of the values and alerts, Pint, Larastan, lint, format, types | green | GitHub, run 52798609927, 762ad26d5 |
| The neighbours: architecture, core, accounts, doctors, notices, health, foundation | 8126 passed, 10 red, all ten repaired | GitHub, run 52798587304, 762ad26d5 |
| Rule sets, settings, admin, samples, schema | 6448 passed, 3 red (faults of the tests), repaired | GitHub, run 52803857294, e56d58c58 |
| All PHP tests of the module, with prescriptions, support, schema, settings | 8218 passed, 4 skipped, 26 red: two real faults, see below; the rest faults of the tests. All repaired | GitHub, run 52798609927, 762ad26d5 |
| The two real faults without their repair | red for the right reason: error 500 in the app; no escalation and no worker in maintenance mode | GitHub, run 52821350671, 8d5a74417 (a commit for this run only) |
| After the repairs: vault, prescriptions, support, the page tests, Pint, Larastan, lint, format, types | 2324 passed, 4 skipped, 1 red: the test of the two logs expected one line too few, repaired in 303d0abcf; the checks without an error | GitHub, run 52821962957, eeae8f41e |
| Architecture, health, notices, core, foundation, shared parts of the pages, the route table, and the repaired test of the two logs | 3429 passed, 3 skipped | GitHub, run 52849751004, 96913695c |
| Schema with all races, and the samples | 5159 passed | GitHub, run 52849768327, 96913695c |
| The same two in one run | no result: PostgreSQL ran out of connections, then the run was cut off after 40 minutes. The race tests kept their own connections open; no fault of 18b. The repair is on `fix/race-connections` | GitHub, run 52822384744, 303d0abcf |

Not checked: a browser journey, a real phone, a real SMS, a native reader of the Bangla words, and the limits of the danger list, which are samples until the medical lead has signed them.

### What the first whole run found

- **The doctor app got an error 500 for every alert it opened.** A look into a record is written down with the role of the reader. On the console a middleware names the role, in the app nobody did. `AlertDesk::find()` names it now for both, by the seat of the doctor: `DUT` on duty, `SUP` for the supervisor. The test "writes into both logs as whom each doctor acted" covers show, take, take over, phone and outcome in the app.
- **In maintenance mode nothing was escalated.** The command runs then too now, and the workers of the queue `critical` go on (`force` in `config/horizon.php`); without the second the SMS would have waited for the end of the maintenance. The whole queue goes on, so sign-in codes, rings and the ticks of the waiting line too.
- Two alarms were false. "No worker for `critical` on a local machine": Horizon puts `defaults` under every environment, and the test had not. "Nobody on duty, and the alert was not escalated": the test typed potassium as measured at home; that is a value of a laboratory, so it was refused. With a blood pressure the alert is escalated in the same moment.
