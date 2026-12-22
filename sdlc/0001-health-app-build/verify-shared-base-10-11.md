# Verify: shared base of WP-10 and WP-11 (five Core and kit pieces)

- Change folder: `sdlc/0001-health-app-build/`. Built from plan-WP-10.md, section "Shared base", decisions 5, 12 and 27, and "Interfaces with WP-11" item 5.
- Branch `wp/10-11-shared-base`, cut from `main` ee81972, worktree `H:/WORK/AZMION/healthcare-app-base10`, test database `dorodi_test_base10`. Checked on Joy's PC on 22 Dec 2026.
- Every piece was built test first: the failing tests committed alone, then the code with no test file changed.
- The builder ran the steps below. The whole PHP suite, the whole `test:browser` and the production build are the lead's gate and were NOT run here. `main` 256bd38 (PR #20) was merged in before the final run.

## The pairs

| Pair | Red commit (tests alone) | Code commit |
|---|---|---|
| 1 Indexing rule, robots header, site mark, `site.indexing_enabled` | bbb9591 | b0dd22d |
| 2 `ImageVariants` | f73e757 | 85aded6 |
| 3 Doctor read contract, value objects, contract test, empty default | 556717e | 74dcbe4 |
| 4 Kit doctor card, words, gallery entry | fc54c49 | ba157ee |
| 5 Where `SiteRobotsHeader` may stand (plan review R2-16) | 74f3259f | c7b77dd2 |
| 6 `site.indexing_enabled` is class `role` (lead decision, 22 Dec) | aaad27bc | 00f0d1b9 |
| 7 The card stays inside a 360 px phone | 0f85d32 | 4d98171d |

Test files changed by each code commit (`apps/server/tests/**`, `*.test.ts`, `*.test.tsx`):

```
b0dd22d test files changed: 0
85aded6 test files changed: 0
74dcbe4 test files changed: 0
ba157ee test files changed: 0
c7b77dd2 test files changed: 0
00f0d1b9 test files changed: 0
4d98171d test files changed: 0
```

## Why each red run was red

Red runs 1 to 4 were made with the code of all four pairs taken out of the tree. The same test files had been green with the code just before, so every fixture was proven valid first.

| Run | Result | Reason |
|---|---|---|
| 1 | 36 failed, 19 passed | `SiteRobotsHeader` and `IndexingRule` do not exist; no definition for `site.indexing_enabled`; 216 rows, not 217; 77 step-up rows, not 78. The 19 are the untouched rules of `SettingCatalogueTest` |
| 2 | 21 failed, 1 passed | `ImageVariants` not found. The one that passes is the WebP check: it tests this PHP, not our code |
| 3 | 153 failed (56, 37 and 60) | the interface and its value objects do not exist, nothing is bound |
| 4 | both files failed | `./doctor-card` cannot be resolved; the gallery has no card |
| 5 | 1 failed, 12 passed; the planted run 1 failed | the doc block does not start with the site mark. The scan of today's routes is green by nature (no route carries the middleware yet), so it was shown red by a copy of it with a planted route: `GET _test/site-placement/planted: StartSession, Authenticate, SetActiveRole`. The copy was thrown away; ten planted routes stay in the test |
| 6 | 6 failed, 34 passed | class is `brand`, not `role`; counts 6 and 29; "cannot be scheduled"; the settings route answers 403 to an admin with a fresh step-up; the list links to `/admin/brand`. The refusals (no step-up, other roles) were true before and stay |
| 7 | 2 failed | a name without spaces pushes the card to 665 px (bn) and 719 px (en) on a 360 px phone |

## Piece by piece: rule, and the test that holds it

| Piece | Rule | Test |
|---|---|---|
| Indexing rule | yes only with sample mode off AND `site.indexing_enabled` on: the four cells | `IndexingRuleTest` |
| Indexing rule | a database without the definition answers no | `IndexingRuleTest` |
| Setting | off by default, global, `settings.edit`, class `role`, words in bn and en; a scheduled switch opens at its time only | `IndexingRuleTest`, `SettingCatalogueTest` |
| Setting | the settings routes: an admin with a fresh step-up switches it on and off; without the step-up refused; ML, FIN and CE get 404 (they may not see the key), APR 403 | `IndexingSettingRoutesTest` |
| Robots header | on a 200, 302, 404, 429, 500, a JSON answer and a HEAD answer while the rule says no (three cells), on none in the fourth | `SiteRobotsHeaderTest` |
| Site mark | set before the next middleware runs; only the middleware's own `true` counts | `SiteRobotsHeaderTest` |
| Site mark | the first line of the doc block says it marks an anonymous request; no registered route carries it with a session or any sign-in middleware; ten planted routes are each named | `SiteRobotsPlacementTest`, scan in `tests/Support/SiteRouteRules` |
| Image copies | WebP is there, or a failure that says NO WEBP | `ImageVariantsTest`, first test |
| Image copies | one copy per width not wider than the picture; 80, 60, 40 to meet the size; a width that cannot is left out | `ImageVariantsTest` |
| Image copies | no fatal error at any memory limit from 16 MB to 112 MB (17 processes of their own); a copy over the working budget is left out | `ImageVariantsTest` |
| Doctor contract | the four methods, the six read-only value objects and their exact fields, nothing from the "never" line | `DoctorDirectoryValuesTest` |
| Doctor contract | BR-03, null for hidden and unknown alike, the order and its tie-break, both cursors, crafted cursors, `q` as a literal, no query per row, no filter option that only a hidden doctor has | `DoctorDirectoryContract`, run whole against the in-memory `ArrayDoctorDirectory` |
| Empty default | bound; four empty answers with no query; a later `bind` wins, and so does an earlier one | `EmptyDoctorDirectoryTest` |
| Doctor card | every field, the missing ones, low data, bn and en, both digit styles, axe in Light and Night, the field names equal the server's `toArray()` | `doctor-card.test.tsx` |
| Doctor card | contrast in a real browser, Light and Night, bn and en | `ui-kit.browser.test.tsx` through the gallery entry |
| Doctor card | at 360 px with large text, in a grid without columns, nothing reaches past the edge; axe | `doctor-card.browser.test.tsx` |

## Existing test lines changed

In the red commit of pair 1, all in `SettingCatalogueTest.php`:

- `CATALOGUE_DEPARTURES`: one line for `site.indexing_enabled` (no spec row).
- NEW list `CATALOGUE_STEP_UP_BRAND` with that one key, and one arm in `catalogueStepUpClass()` that reads it (without it a row with no spec row is class `none`).
- 216 to 217: two test names, and the counts of the file rows, the unique keys, the classified rows and the stored rows.
- Class `brand` 5 to 6. Step-up rows 77 to 78.
- Not moved: the "not read yet" count (178), because `IndexingRule` reads the setting by its literal name; the visibility table, because the key is an ordinary admin-only row (`SettingsVisibilityTest` checks every key and is green unedited).

In the red commit of pair 6 (lead decision of 22 Dec), `SettingCatalogueTest.php`:

- `CATALOGUE_STEP_UP_ROLE`: `site.indexing_enabled` joins, with a comment of two lines.
- `CATALOGUE_STEP_UP_BRAND` and its arm in `catalogueStepUpClass()` go again (pair 1 had added them).
- Class `brand` 6 to 5, class `role` 29 to 30, and the comment line above them. The 78 step-up rows and the 217 rows do not move.

And in `IndexingRuleTest.php` (new in pair 1): the test name and the pin say class `role`; the test "refuses to schedule the switch" is now "opens a scheduled switch only at its time", because only `brand` and `spec` are never scheduled; the clock is kept in `$this->clock` and one import goes.

## Numbers of the final run

| Check | Result |
|---|---|
| `tests/Feature/Core/Http`, `Core/Settings`, `IndexingSettingRoutesTest`, `AdminSettingsRoutesTest` | 437 passed (40,540 assertions) |
| the rest of `tests/Feature/Core` | 568 passed (2,854 assertions) |
| `tests/Architecture` (with the queue test of PR #20) | 54 passed (867 assertions) |
| Larastan, whole project | 0 errors |
| Pint | 0 changes |
| `ui-kit.browser.test.tsx` and `doctor-card.browser.test.tsx` | 46 passed |
| format, lint, types | clean |
| vitest: `kit/display`, `pages/dev`, `kit/i18n`, no raw colours | 13 files, 115 passed |
| `tests/Unit/Core` (before pairs 5 to 7) | 1049 passed |
| `AdminSettings*` and `Brand*` (before pairs 5 to 7) | 66 passed |
| `LangPlaceholdersTest`, `RouteCoverageTest` (before pairs 5 to 7) | 9 passed |
| the three spec yardsticks, `no-dev-autoload.sh` (before pairs 5 to 7) | match, clean |

## Choices and departures

- B10-1: `ImageReencoder::DECODE_BYTES_PER_PIXEL` and `SPARE_BYTES` went from private to public (two words), so `ImageVariants` counts a decode by the same numbers instead of a copy of them.
- B10-2: `IndexingRule` answers no when a setting definition is missing (`UnknownSetting`), never an error.
- B10-3: the card itself follows the low-data preference (initials, no photo asked for), so no page can forget it. "Bangla" and "English" are words of the kit; any other language code is named by the browser (`Intl.DisplayNames`), and a code nobody knows is shown as it is.
- Memory numbers of `ImageVariants` were measured on 2048 x 2048 noise in the app image (PHP 8.5.13, bundled GD): the encoder holds 16.2 bytes a pixel for an opaque picture and 33.6 with noise in the alpha, outside `memory_limit`; the densest file was 1.58 bytes a pixel at quality 80. The class counts 20, 40 and 3.
- Names the plan left open: `IndexingRule::allowed()`; `SiteRobotsHeader::isSiteRequest()`, `HEADER`, `CLOSED`, `SITE_REQUEST = 'core.site_request'`; `ImageVariant` (`bytes`, `width`, `height`, `quality`), `ImageVariants::MIME`, `QUALITIES`; `PublicDoctorDirectory::MIN_LIMIT`, `MAX_LIMIT`; `DoctorPage::empty()`, `DirectoryOptions::none()`, `DoctorFilters::isEmpty()`; the words `data.doctor.*`; the card's props `doctor`, `href`, `headingLevel`, `actions`.

## Finding, now fixed: nobody could switch indexing on from the admin panel

The plan gives `site.indexing_enabled` the step-up class `brand`, and pair 1 built it so. On main that class also means "not through the settings editor":

- `SettingsController::refuseBrand()` (`:167`) answers 403 for every key of the class; `preview`, `update`, `clear` and `cancel` (`:92, 106, 123, 138`) all call it.
- `SettingPages::writable()` (`:46`) is false for the class, and `listRow()` (`:76`) links the row to `/admin/brand`. The pages do the same: `settings/show.tsx:56` and `settings/index.tsx:29`.
- `/admin/brand` cannot write it either: `SaveBrandRequest::values()` and the key list of `SaveBrand` (`:27` to `:31`) know the five `brand.*` keys only.
- Those are the only callers of `SettingsService::set()` and `clear()` in `app/` (`SaveBrand.php:78`, `SettingsController.php:110, 127`).

Read in the code, not clicked in a browser. The state is safe: the site stays closed to search engines. 

Decided by the lead on 22 Dec, and built here as pair 6: `site.indexing_enabled` has step-up class `role`, so the settings page AD-33 writes it with a fresh step-up. Checked for other rules of that class: the only code that asks for a class by name asks for `brand`, `spec` (never scheduled) or `money` (who may read), so `role` brings no rule of its own. One rule goes away with class `brand`: the switch may now be scheduled. The step-up is asked when the change is saved, and sample mode still closes the site.

The two store addresses of decision 36 are class `role` in the WP-10 plan since then (lead, 22 Dec).

## Not tested here

- CI: whether its `gd` has WebP is seen on the first CI run (the first test of `ImageVariantsTest` is red by name if not).
- The contract against real rows: WP-11's adapter runs `DoctorDirectoryContract` with its own world. The rules for `availableFrom`, the speciality, language, sex and fee filters are held for the in-memory reference only; the adapter tests its own.
- The Bangla words of the card need the native read of Joy's answer W12, like the rest of the glossary.

## Second round: base privacy (branch `wp/10-11-base-privacy`, cut from `main` ea370d9f)

Why: the privacy review of the page contract, points P2 and P3, accepted word for word (plan-WP-10 "Lead decisions on the page contract", T9). Same worktree and test database as above.

| Pair | Red commit (tests alone) | Code commit | Test files in the code commit |
|---|---|---|---|
| P1 Ids that hold no time (review P2) | 2f52afde | ada239f2 | 0 |
| P2 No sex on the card, `other` never offered (review P3) | 0dc08499 | 82320d81 | 0 |

What changed:

- `FileStore::keep()`: a file of `public-media` gets a version 4 id; every private bucket keeps version 7 made from the Clock.
- `Doctor::newUniqueId()`: a version 4 id. The column default stays `uuidv7()`.
- `DoctorCard::toArray()` and the kit's `DoctorCardData` have no `sex`. The value object keeps the field and the filter works as before.
- `options()` offers the sexes in use among `female` and `male`. The rule stands in the doc block of the contract and in `DoctorDirectoryContract`.

### Does anything rely on the order of these ids as the order in time? Checked before the code: no

- Files: `FileStore::duplicates()` sorts by `created_at`; the id only breaks a tie. `DeleteCmsImage` and `PublishCmsVersion` sort ids only to lock rows in one fixed order. All other readers look a file up by its id.
- Doctors: `DoctorScopeTargets` sorts by name, the directory by free time and name; the id only breaks a tie. There is no "newest" and no keyset on a doctor id.
- Routes (`whereUuid`), `Str::isUuid`, `ObjectPath` and the route binding take every version. No constraint, trigger or test asked for version 7 on these two tables, except that `SchemaConventionsTest` pins the column default.

### Why each red run was red

Both red runs had all the new tests in the tree and the code of both pairs held outside it; the same files were green with the code right after.

| Run | Result | Reason |
|---|---|---|
| PHP: `FileStoreTest`, `DoctorsSchemaTest`, both Directory folders | 11 failed, 241 passed | 3 public files and 1 doctor had a version 7 id; 5 cases found `sex` in `toArray()`; 2 rules were not in the doc block |
| `doctor-card.test.tsx` | 1 failed, 18 passed | the server sent one field more (`sex`) than the card's type |
| The two new contract cases, with the old `options()` of the fake put back | 2 failed | the fake offered `other` |

The fake `ArrayDoctorDirectory` is a test file, so its new rule went into the red commit and the third run proves the two cases. "Private files keep a version 7 id" is a guard: green before and after.

### Existing test lines changed (all for P3, all in 0dc08499)

- `DoctorDirectoryValuesTest`: the keys of `toArray()` are the fields without `sex`; the expected card loses its `sex` line; two rules join the list held against the doc block.
- `doctor-card.test.tsx`: the fixture and the field list lose `sex`. `doctor-card.browser.test.tsx`: the fixture loses it.
- `ArrayDoctorDirectory::options()` offers `female` and `male` only. `DoctorDirectoryWorld::publicDoctor()` and `ArrayDoctorWorld` take an optional third argument `$sex`; WP-11's own world must take it too.

### Final numbers

| Check | Result |
|---|---|
| `tests/Unit/Core/Directory`, `tests/Feature/Core/Directory`, `Core/Files`, `Core/Ids`, `CmsImageTest`, `LiveCmsImageTest`, `PublicFileTest`, `BrandLogoTest`, `BrandSaveTest`, `SettingScopeTargetsTest`, `DoctorsSchemaTest`, `SchemaConventionsTest` | 372 passed (1,244 assertions) |
| `tests/Architecture` | 54 passed (867 assertions) |
| Larastan, whole project | 0 errors |
| Pint, whole project | 0 changes (1,329 files) |
| vitest: `doctor-card.test.tsx`, `pages/dev` | 6 files, 37 passed |
| `doctor-card.browser.test.tsx` | 2 passed |
| types, lint, format | clean |

The first try of the PHP run was cut by its own limit of 7 minutes on a full PC, with no failure up to there. It ran again whole, in two calls; the numbers are of that run, on 82320d81.

### Left as it is

- Rows written past the model take the column default, so they keep a version 7 id: the sample doctors (`SamplePart::doctor()` inserts with the query builder) and raw SQL. They are no real people. WP-11's sign-up must create the doctor through the model.
- Files and doctors that exist already keep their ids. There is no real data yet.
- The sentence for spec/02 section 1 (F1) that the review asks for is not in this branch; it belongs to the lead's CR list.
- The whole PHP suite, the whole `test:browser` and the build are the lead's gate and were not run.
