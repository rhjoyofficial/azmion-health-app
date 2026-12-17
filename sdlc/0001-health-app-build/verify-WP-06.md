# Verify: WP-06 Web UI kit (tokens, i18n, 54 kit components, five layouts, dev gallery)

- Change folder: `sdlc/0001-health-app-build/` · reads plan-WP-06.md, accepted in advance by delegation (Joy, 13 Dec 2026: "complete all the works as a owner and take decision with all roles necessary and always verify yourself"); a fresh-context plan reviewer stood in for his read, R1 to R24 folded in before the build.
- Branch checked: `wp/06-web-ui-kit` in the worktree `H:/WORK/AZMION/healthcare-app-wp06`, code head 3bc4e32, gate run on it; this file and the refreshed evidence in the commit after it (not pushed yet; PR to `main` after the verifier). Verifier round 1 (NOT VERIFIED) fixes on top of e793246: see "Verifier round 1" below.
- Checked on Joy's PC, 13 Dec 2026. PHP ran in one-off containers of this worktree (`run --rm --no-deps`, DB `dorodi_test_wp06`), never in the shared `app` container (WP-05 runs there). Departures from the plan: plan-WP-06.md "Departures during the build" (28 items) and "Carried to later plans".
- Built by the lead plus four parallel groups (F forms, B feedback, T data and display, N navigation and layouts); the lead read every group's code before committing it (nothing rejected: no raw colours, no unescaped values, no client-side full loads, no fetch/axios/innerHTML).

## Checks run

| Check | Command | Expected | Result |
|---|---|---|---|
| All checks, one command | `pwsh scripts/check.ps1 -ServerPath H:/WORK/AZMION/healthcare-app-wp06 -EnvFile H:/WORK/AZMION/healthcare-app-2026-12-03/infra/local/.env -TestDatabase dorodi_test_wp06` | exit 0 | `ALL CHECKS PASSED`, `EXIT=0` (on 3bc4e32, 9 steps) |
| JS format | `pnpm check:fmt` (4 threads) | clean | `Finished in 1133ms on 243 files using 4 threads.` |
| JS lint, type-aware, jsx-a11y, no-danger | `pnpm check:lint` (4 threads) | 0 warnings | exit 0, no warning printed |
| TypeScript | `pnpm types:check` (two programs: app + jsdom tests, browser tests) | succeeds | exit 0 |
| JS tests (jsdom, Testing Library, axe) | `pnpm test` (project `unit`) | all pass | `Test Files 34 passed (34)`, `Tests 386 passed (386)` |
| JS browser tests (Chromium) | `pnpm test:browser` (project `browser`) | all pass | `Test Files 5 passed (5)`, `Tests 77 passed (77)` |
| Production build | `pnpm build` | succeeds, no gallery, no test file | exit 0; manifest: 0 `pages/dev` entries, 0 `.test.` entries |
| Gallery build (R11) | `VITE_DEV_UI_KIT=true pnpm build` | succeeds | exit 0; manifest: 12 `pages/dev` entries, 0 `.test.` entries |
| PHP style | `vendor/bin/pint --test` | clean | `PASS ... 581 files` |
| Static analysis | Larastan level 7 | 0 errors | `[OK] No errors` |
| Tests on PostgreSQL 18, parallel | `php artisan test --parallel` | all pass | **`Tests: 2210 passed (22864 assertions)`** (WP-04 ended at 2,082) |
| vp exit crash (Windows) | `vp test run` 50 times | 0 crashes | 0 of 50 (recorded in CLAUDE.md) |
| CI (GitHub) | `ci` workflow on the PR | green | PR #10, run 49156413359: all steps passed; JS 418, browser (Linux Chromium) 93, PHP `2254 passed (23035 assertions)` |

Per file (PHP, DB `dorodi_test_wp06_f`):

| File | Result |
|---|---|
| `tests/Feature/Ui/BrandStyleTest.php` | 6 passed (45 assertions) |
| `tests/Feature/Dev/UiKitRouteTest.php` | 10 passed (149 assertions) |
| `tests/Feature/Dev/UiKitDemoTest.php` | 6 passed (52 assertions) |
| `tests/Feature/Ui/SharedPropsTest.php` | 18 passed (72 assertions) |
| `tests/Unit/Core/Ui/FormatParityTest.php` | 3 passed (44 assertions) |
| `tests/Feature/Ui/ErrorPagesTest.php` | 9 passed (67 assertions) |
| `tests/Feature/Ui/ValidationMessagesTest.php` | 6 passed (443 assertions) |
| `tests/Feature/Ui/TranslationsTest.php` | 4 passed (14 assertions) |
| `tests/Feature/Core/Audit/AuditTrailReaderTest.php` | 10 passed (31 assertions) |
| `tests/Unit/Core/Color/ContrastTest.php` | 15 passed (27 assertions) |
| `tests/Unit/Core/Ui/BrandTokensTest.php` | 15 passed (88 assertions) |

## Proof items from the plan

1. **Tokens and contrast** (`resources/js/kit/theme/tokens.test.ts`, 12 passed), literal lines:
   - `figma-tokens.json > holds exactly the counts the export read from Figma`
   - `tokens.css > declares every primitive with its exported value`; `declares every Theme variable in Light and in Night, pointing at the aliased primitive`; `is the current output of build-tokens.mjs (no hand edit)`
   - `AA overrides (owner decision 13 Dec) > are exactly the approved values`; `still differ from the Figma export (delete an entry once Figma carries it)`; `fix the pairs that failed in Figma` (three since departure 27)
   - `contrast of every theme pair (WCAG 2.2 AA) > meets 4.5:1 for text and 3:1 for graphics in both modes, except the listed open pairs` (the open list is now empty)
2. **AA owner decision** (departure 24): primitive `ink/500` #667085 to #636D82 (Light text/muted on surface/sunken 4.42 to 4.61:1); new primitive `danger/400` #E5484D, Night `border/danger` points at it instead of `danger/600` (on surface/raised 2.71 to 3.89:1). Values in `design/tokens/aa-overrides.json`; Figma to be updated by the coordinator.
3. **Injection string** (`BrandStyleTest`): `it never lets a stored value out of the style element (refused, des...`; `it puts one brand style in the head, holding only "--name: #RRGGBB;...`; `it never writes a raw appearance cookie into the page (R23)`.
4. **Dev routes 404** (`UiKitRouteTest`): `it has no dev route in testing, as the app booted`; `it registers nothing unless all three locks are open` (4 datasets); `it answers 404 from the controller too when the environment is no longer local (second lock)`; `UiKitDemoTest > it has no validation route when the locks are closed`.
5. **Shared props allow-list** (`SharedPropsTest`): `it shares exactly the allow-listed keys and nothing else`; `it shares only five user columns: no phone, PIN, password hash or two-factor secret`.
6. **Format parity, both sides:** PHP `FormatParityTest` 3 passed (44 assertions) on `format-cases.json`; TS `format-parity.test.ts`: `formatters match the server exactly > formats money`, `> formats whole numbers`, `> formats moments in Dhaka time`, `money stays whole taka > refuses fractions and unsafe integers instead of rounding`.
7. **DataTable never above 100, never all:** `a page size change sends limit and goes back to page 1; no size above 100 and no "all"`; `never asks the server for more than 100 rows, whatever the URL says`; server side `UiKitDemoTest > it pages the real setting definitions on the server, filtered and sorted` (`limit=500` gives `meta.limit` 100).
8. **R6 list errors:** `UiKitDemoTest > it sends a bad sort back with the list error, not a 422 modal (R6)`, `> it sends an empty filter back with the list error too (R6)`, `> it starts at the low-data page size when low data is on and the URL has no limit (R6 e)`.
9. **R15 error pages:** `ErrorPagesTest` renders 403, 404 (outside every route), 500, 503 with the shared props and in the page language; 419 goes back with a toast; a 403 in a partial reload stays plain; JSON and local-with-debug untouched. In place: `data-table.test > a 403 shows the "no permission" block in place (R15)`.
10. **Brand end to end, no rebuild:** server side `BrandStyleTest > it shows an admin colour in the style of the next page load, with n...`; the server's alt-brand variables are pinned by `UiKitBrandFixtureTest > it keeps the browser brand fixture equal to the server brand of the alt switch` (1 passed, 9 assertions), and in Chromium `brand.browser.test.tsx > alternative brand (purple primary), end to end > light` / `> dark`: Light paints the brand primary (#6B3FA0), Night keeps the design primary/400 (#34B5A9), axe with contrast on passes in both. Screenshots: [brand-alt-light.png](evidence/wp-06/brand-alt-light.png), [brand-alt-night.png](evidence/wp-06/brand-alt-night.png).
13. **Page weight baseline** (`page-weight.browser.test.tsx > weighs the first Bangla patient-web page view`): production gallery build, patient layout in Bangla at 360 px: JS 328,527 bytes gzip (65 files), CSS 20,294 gzip, fonts 263,640 (six Hind Siliguri woff2: bengali and latin, 400/500/600), **total 612,461 bytes over the wire** (1,415,727 raw) in the last gate run (first measurement 612,032). Record: [page-weight.json](evidence/wp-06/page-weight.json). Test ceiling 680,000 bytes.
11. **Bangla validation messages:** `ValidationMessagesTest` 6 passed (443 assertions), every English rule has a Bangla line; live form `UiKitDemoTest > it runs the live validation form and answers in the page language`.
12. **Audit trail:** `AuditTrailReaderTest` 10 passed: one query per page, hashes and `<changed>` shown as "changed" on both sides, labels resolved once per page.

## Accessibility

- axe-core in jsdom (contrast rule off: jsdom has no layout; contrast is proven by the token test) on every gallery section, every layout demo in all six page states, and the error page, in bn and en: 0 violations (`gallery.test.tsx`, `layouts.test.tsx`, `pages/error.test.tsx`, `sections/*.test.tsx`).
- Keyboard, scripted with userEvent: dialogs and confirm dialog (focus trap, Escape, focus return), tooltip (focus shows, Escape hides), fields (OTP arrows, stepper, segmented control, PageDown in the calendar), sidebar (fold to rail, drawer opens from the menu button, traps focus, closes on Escape and on its close button, focus returns), skip link first in every layout.
- **`pnpm test:browser` (R16, verifier round 1):** Vitest browser mode, `@vitest/browser-playwright` 5.1.1, `playwright` 1.66.0, headless Chromium 160 (chromium-headless-shell v1259), real CSS and fonts. In `check.ps1` and the CI workflow (Chromium cached by the lockfile hash). 77 tests:
  - `pages/dev/ui-kit.browser.test.tsx` (40): axe-core, every rule on and **the contrast rule on**, over the gallery (all five sections), the five layout pages and the error pages 403/404/500/503, each in Light/Night x bn/en. First run: 16 tests failed (Night text pairs, label in name, landmarks); fixed in the kit and one token (departure 27, below); now 40 passed.
  - `kit/keyboard.browser.test.tsx` (4), keys through Chromium: `sidebar, three levels > Tab reaches each level in order; Enter and Space open the groups`; `dialog > opens with Enter, traps Tab and Shift+Tab, closes on Escape, focus returns`; `DataTable sort headers > Tab reaches the sort buttons; Enter and Space ask the server for the order`; `ErrorSummary links > a failed submit moves focus to the summary; each link takes focus to its field`.
  - `kit/layouts/layouts.browser.test.tsx` (30): each layout at 360 px, normal and 130 % text, has no element past the right edge and no sideways scroll (first run: the patient top bar at 130 % reached 399 px; fixed); at 360 px with 130 % text, in bn and en, `<layout> shows the first word of its title in full, on at most two lines` and `<layout> never splits the first word of its title across lines` (owner decision, departure 28: failing tests 33e2925 and 337f7ad, fix 3bc4e32; before it the patient title showed "হো." and the admin title "Applications" was cut). Screenshots: [website-360](evidence/wp-06/layout-website-360.png), [website-360-text130](evidence/wp-06/layout-website-360-text130.png), [patient-360](evidence/wp-06/layout-patient-360.png), [patient-360-text130](evidence/wp-06/layout-patient-360-text130.png), [console-360](evidence/wp-06/layout-console-360.png), [console-360-text130](evidence/wp-06/layout-console-360-text130.png), [admin-360](evidence/wp-06/layout-admin-360.png), [admin-360-text130](evidence/wp-06/layout-admin-360-text130.png), [lite-360](evidence/wp-06/layout-lite-360.png), [lite-360-text130](evidence/wp-06/layout-lite-360-text130.png).
  - `kit/theme/brand.browser.test.tsx` (2) and `kit/test/page-weight.browser.test.tsx` (1): proof items 10 and 13.

## Screenshot loop (Joy's Chrome, gallery on 127.0.0.1:58100, run by the coordinator)

**Round 1** (whole gallery): three bugs, each fixed test first (failing tests 6092f53, fix 312f4ee, departure 26):
- HIGH: an Inertia visit to `?lang=bn` changed the server side but the kit words stayed English until a reload. Cause: the React Compiler memoised KitRoot's read of the module-level messages map. Fix: words held in React state. Proof: `kit-root-visit.test.tsx > shows the new language and digits after the visit, with no reload` and `> turns the gallery into Bangla when its language switch is followed`.
- MEDIUM: toolbar Language, Theme and Digits showed no selected option. Fix: marked from the shared prefs; Device option added (`theme=device`). Proof: `ui-kit.test.tsx` "gallery toolbar" (3 tests), PHP `it lets the theme switch pick the device setting (round 1 bug 2)`.
- MEDIUM: the page jumped to the sample ErrorSummary on load. Fix: focus only after a submit brings errors. Proof: `forms.test > does not take focus on the first render of a page`, `> takes focus when a submit brings errors, and again on the next submit`, `ui-kit.test > does not move focus to the sample error summary`.
- Found by the lead while rebuilding: `*.test.tsx` files beside pages shipped in both builds (tests 7953b28, fix f5f59c1); now 0 in both manifests.
- Confirmed by the coordinator in Joy's Chrome after the fix: selections show, no jump, in-place Bangla shows "এখানে এখনও কিছু নেই".

**Round 2** (admin layout, Light and Night, against Figma Sidebar 163:3225): structure, three levels, active bar, count badges and indent lines match. One difference: Figma's sidebar footer has a sign-out icon button right of the user block (expanded; the rail shows only the avatar). Added test first (tests e5c86ab, fix c929d69): `sign-out.test.tsx > is an icon button named in en / bn, posting to the logout route`, `> runs the page action instead when one is given (the gallery)`, `> is not on the rail, which shows only the person`, `> is in the admin layout sidebar footer with no extra prop`. Demo-menu differences (chevrons, names) are sample data only.

## Verifier round 1 (13 Dec): NOT VERIFIED, fixed

Owner decision: R16 is delivered, not dropped. Each behaviour fix went test first (failing test commit, then the fix; the failing tests were not edited in the fix).

| Finding | Failing tests | Fix | Proof (pasted) |
|---|---|---|---|
| MEDIUM 1, R16 not built | 8ddd3b7 (browser suite: 19 failed, 38 passed on its first run), ae94351 (token pin) | c6b7c0a (kit fixes, warning/700 override), 6df2fbb (check.ps1, CI) | `Tests 57 passed (57)` then, `Tests 77 passed (77)` with the title tests (browser), token test `12 passed`; see Accessibility |
| MEDIUM 2, R2 shared props type | n/a (types) | 9c59741: no index signature in `types/global.d.ts`; `User` = id, name, email, email_verified_at, account_kind; `Auth.user` nullable, `Auth.permissions`; `profile.tsx`, `app-header.tsx`, `user-info.tsx` fixed; kit reads typed props without casts | Proof run: `sampleMode` line deleted from `global.d.ts`, `pnpm types:check` gave `resources/js/kit/navigation/bars.tsx(94,11): error TS2322: Type 'unknown' is not assignable to type 'boolean'.`; file restored, exit 0. Same check per key: without `prefs` 20 errors, `brand` 1, `sidebar` 1, `auth` 7 |
| LOW 3, spec trace | n/a (doc) | 1530dcc: `spec/_trace.md` "Build trace: WP-06" (11 FR rows with path and proof) | file read back |
| LOW 4, error page without the database | 7a0f141 (`ErrorPagesTest`: the run hung on the renamed table) | 3dd1302: `UiSettings` and `SharedUiProps::sampleMode` fall back to the design defaults on any read failure and log a warning | `ErrorPagesTest > it renders the error page with design defaults when the settings cannot be read` (HTML 500, component `error`, `brand.name_en` Dorodi, warning logged) |
| LOW 5, signed-in error page | 7a0f141 | (passed as written: guard) | `ErrorPagesTest > it shares exactly the allow-listed user keys on an error page`: keys `id, name, email, email_verified_at, account_kind` |
| LOW 6, `t()` numbers | 7a0f141 (2 failed) | 3dd1302: only `count` (safe integer) is grouped; other numbers keep their digits; never throws | `i18n.test > groups only count; other numbers keep their digits, never grouped`, `> never throws on a number it cannot group` |
| LOW 7, `ListQuery::defaultLimit` | 7a0f141 | 3dd1302: returns a copy; `defaultSort` docblock back above it; `UiKitController` reassigns | `ListQueryTest > it returns a copy from defaultLimit, like every other setter` |
| LOW 8, raw problem+json in a browser | 7a0f141 (2 failed) | 3dd1302: a plain web GET redirects to the same path without the bad parts, with the list error; `api/*` and JSON keep 422 | `ListQueryTest > it sends a plain browser visit back to the list without the bad sort, keeping the rest`, `> it drops only the unknown filter of a plain browser visit`, `> it keeps the 422 problem for a JSON client of the same list` |
| LOW 9, case file and "007" | 7a0f141 (leading zeros failed) | 3dd1302: digit strings drop leading zeros | `format-parity.test > the case file > ...` minimum counts (money 14, number 6, moment 8), `> digit strings with leading zeros`; PHP `FormatParityTest` case-count guard |

Per file after the fixes (DB `dorodi_test_wp06_f`): `ErrorPagesTest` 11 passed (93 assertions), `ListQueryTest` 34 passed (567), `FormatParityTest` 4 passed (50), `UiKitBrandFixtureTest` 1 passed (9), `SharedPropsTest` 18 passed (72), `UiKitDemoTest` 6 passed (52).

Found by the browser run and fixed (c6b7c0a, departure 27): Night danger buttons had dark ink text on danger/600 (3.33:1), now white (5.62:1); raw primary/700 on the themed subtle surface in Night (2.02:1), now `text-text-link` (primary/300, 8.51:1); Night AI badge 1.79:1, now ai/100 (10.95:1); partial state raw ink on the Night warning surface (1.25 and 1.31:1), now theme text; Light banner "sandbox" warning/700 on warning/100 4.08:1, token override warning/700 = #A64C08 (4.67:1) **for Joy and the Figma file** (third entry in `aa-overrides.json`, like departure 24); disabled field prefixes marked inactive (WCAG 1.4.3 exemption, `aria-disabled`); menu buttons' visible initials not in their names (2.5.3), initials now painted by CSS; content outside landmarks (sidebar brand and person block, sample ribbon), now named regions; two tables' page links with the same name, now named per table; patient top bar 39 px too wide at 360 px with 130 % text, the switcher now shrinks.

## Verifier round 2 (13 to 14 Dec, head 7230700): NOT VERIFIED, fixed

Test first: failing tests 4cf72ac (PHP 11 failed; JS unit 13 failed; browser 6 failed), two test-only corrections before the fix (559606d: an X-Inertia 422 is read as JSON; 6eb00a5: the footer button is found by `data-test`, still failing on the old code with "Cannot read properties of null (reading 'trim')"), then the fix 3ff7947, which touches no test file (`git diff --cached --name-only | grep -iE "test|browser-|fixtures"` printed nothing). Departure 29.

| Finding | Fix (3ff7947) | Proof (pasted) |
|---|---|---|
| MEDIUM A, dotted filter loop | Bad parts removed by array key; target compared with the request after sorting; Inertia previous URL equal to the request falls through to the cleaned URL; no different target gives the kit error page, status 422 | `ListQueryTest` 56 passed (668): `drops a dotted filter name` (6 cases: dotted, dotted beside a good filter, nested arrays, array value, nested array value, filter as a string), `never redirects ... to the URL it came from, and the redirects end on the list` (13 cases, every hop a new URL, ends 200), `never sends an Inertia visit back to the same bad URL`, `renders the list error page when no redirect can drop the bad part` (plain and Inertia, 422, component `error`) |
| MEDIUM B, status chip hidden on phones | `StatusChip` drops `max-md:hidden`; lite header gives the status its own row under 768 px | browser `360 px phone, en/bn: the status chip stays visible` 6 passed (console, admin, lite; innermost chip element `checkVisibility()` true, inside 0 to 360 px); shots `layout-console-360.png` ("কলের জন্য অনলাইন"), `layout-lite-360-text130.png` ("স্যান্ডবক্স") read back |
| R2, nullable name and email | `User.name`, `User.email` = `string \| null`; `UserInfo` shows name, else email, else `nav.account.no_name` with a person icon; header avatar and profile form fixed | `user-info.test.tsx` 4 passed (footer bn/en, open menu, email-only gives "R"); `tsc` both programs clean |
| LOW 3, trace | `spec/_trace.md` WP-06 block: FR-ADM-09 row | file read back (`grep -c FR-ADM-09` = 2: the plan row and the build row) |
| LOW 1, 419 locale | `ErrorPages::handle` sets the locale from `UiPreferences` (cookie allow-list, then setting) | `ErrorPagesTest` 14 passed (105): `words the expired-page notice in the cookie language on a real token failure` (APP_LOCALE bn / cookie en and the reverse; real `PreventRequestForgery`, environment production, POST without token, X-Inertia), `ignores a locale cookie outside the allow-list` |
| LOW 3b, evidence | Harness: real mark `/brand/dorodi-mark-full-colour.svg`, every image `complete && naturalWidth > 0`, full-page shots (viewport grown to the page height) | browser `website/lite shows the brand logo picture (it loads)` passed; `layout-website-360.png` shows the mark and the whole footer (1516 px tall) |
| LOW 4, gate dirties the tree | No run timestamp in `page-weight.json`; a normal run writes to `node_modules/.cache/dorodi-evidence`; `KIT_RECORD_EVIDENCE=1` records | after the full gate `git status --short` printed nothing; evidence then refreshed with `KIT_RECORD_EVIDENCE=1 PAGE_WEIGHT_REUSE=1 pnpm test:browser` (85 passed) |
| LOW 5, failed language load | `createMessageLoader`: one retry, failure not cached; `preloadMessages` never throws, falls back to the other language; KitRoot built-in notice `role="alert"` | `messages.test.ts` 4 passed (retry once; rejects after 2 calls and the next call makes 2 more; success fetched once), `kit-root-fallback.test.tsx` 5 passed (no throw, other language plus notice, both failed still renders, later language failure, no notice on success) |

Full gate on 3ff7947 (`scripts/check.ps1`, DB `dorodi_test_wp06`): `ALL CHECKS PASSED`, EXIT=0; fmt 246 files, lint clean, types clean, JS unit 37 files / 399 tests, JS browser 5 files / 85 tests, production build, Pint 581 files, Larastan `[OK] No errors`, PHP `2235 passed (22977 assertions)`. Page weight 613,285 bytes over the wire (JS 329,351 gzip, CSS and fonts unchanged), under the 680,000 ceiling (+824 bytes: the 422 page words, the fallback notice, the loader retry).

## Verifier round 3 (14 Dec, head f64333e): NOT VERIFIED on one MEDIUM, fixed

Test first: failing tests a76d518 (PHP 8 failed; JS unit 6 failed; the notice browser test failed to import `WordsFailedNotice`). Test-only commits before each fix: 6ccadd4 (round 1 and 2 redirect tests now expect kept parts as sent, not re-encoded), d46c74b (the round 1 banner test pinned fixed ink on a fixed tint; now it requires theme tokens, failing on the old banner), 1d670dd (a bare-path Referer stays on the site, a backslash host is refused). Fix commits 2f43a6b (departure 30), 4947859 (app.css format), 77700a3 (bare-path Referer on this host, found by `TranslationsTest` in the gate); none touches a test file (`git diff --cached --name-only` read before each).

| Finding | Fix | Proof (pasted) |
|---|---|---|
| MEDIUM, notice 1.09:1 in Night | `WordsFailedNotice`: `bg-surface-warning-subtle`, `border-border-warning`, `text-text-primary` | `kit-root-notice.browser.test.tsx` 4 passed (Light/Night x bn/en, axe contrast on) |
| Owner: raw-colour guard | `no-raw-colours.test.ts` (palette steps on every colour property and variant, white/black, arbitrary hex, palette variables; empty exception list); about 80 raw uses in 20 kit files moved to tokens; new tokens in `app.css` with Light and Night values (departure 30) | `raw colours` 3 passed (glob not empty, rule catches 8 raw and passes 4 token forms, `findings()` = `[]`); browser suite 93 passed with Night axe over the whole gallery; `brand-alt-night.png` read back |
| LOW 1, Referer trusted | Inertia goes back only to a same-origin Referer (scheme, host, port) or a bare path; else the cleaned URL | `never sends an Inertia visit to a previous URL on another site` 5 cases (other host, other port, `//evil.example`, `javascript:`, `/\evil.example`), `still sends ... same-site previous URL`, `reads a bare-path previous URL` |
| LOW 2, dotted names renamed | Cleaned URL built from the raw `QUERY_STRING`; `filter[]` matched to PHP's numbered key | `keeps every untouched query part exactly as sent` 6 cases (`utm.source=fb`, `q=a%20b+c`, order and repeats, encoded brackets, `sort[]`, only bad parts) |
| LOW 3, 422 page tests | (tests only) | `error.test.tsx` 10 passed (422 in bn/en, axe), gallery browser axe `error page 422` in four combinations |
| LOW 4, exact fallback | (test only; behaviour was right) | `ignores a locale cookie outside the allow-list`: toast is the Bangla 419 message, `app()->getLocale()` = `bn` |
| LOW 5, blank name | name and email trimmed; blank counts as missing | `user-info.test.tsx` 7 passed (`""`, `"   "`, both blank gives the placeholder) |
| LOW 6, retry from cache | Retry fetches each file's built URL with `?retry=<time>` and `cache: 'no-store'` (URLs from a `?url` glob); the notice stays | `messages.test.ts` 6 passed (`/build/assets/en-abc123.json?retry=...`, still uncached after a failed fetch) |

Full gate on 77700a3: `ALL CHECKS PASSED`, EXIT=0; fmt 248 files, lint, types, JS unit 38 files / 409 tests, JS browser 6 files / 93 tests, build, Pint 581 files, Larastan `[OK] No errors`, PHP `2248 passed (23011 assertions)`; `git status --short` empty after the gate. Page weight 613,994 bytes (JS 329,763 gzip, CSS 20,591), under 680,000. Evidence refreshed with `KIT_RECORD_EVIDENCE=1`.

## Round 4 (14 Dec, head cd9a2b6): VERIFIED with 3 LOW and a contrast note, fixed before the PR

Test first: failing tests 1922780 (JS unit 5 failed: appearance 3, control boundaries 2; guard 2; PHP 4 failed), a test-only lint fix 265f19a, then the fix 6b5e409 (departure 31), which touches no test file (`git diff --cached --name-only | grep -iE "test|browser-|fixture"` printed nothing).

| Finding | Fix (6b5e409) | Proof (pasted) |
|---|---|---|
| LOW 1, Light written over a Night cookie | `initializeTheme()` with empty storage keeps the allow-listed cookie and copies it into storage; Light only when neither holds a choice | `use-appearance.test.ts` 6 passed (dark and system cookies kept and copied, Night painted at once, `purple` ignored, nothing gives Light, stored choice kept); the server side `SharedPropsTest > lets ... the theme cookies win` already proves `prefs.theme` = dark from the cookie |
| Contrast note, switch off track 2.58:1 | `surface-control-off` Light ink/500, Night ink/300; new `border-control` (Light ink/500, Night night/300) on checkbox, radio, field and OTP outlines and the starter `--input`; `border-hover` Light ink/700, Night ink/100 | `tokens.test.ts > kit control boundaries (app.css) meet 3:1` Light and Night passed (two boundaries on page, card and raised); `brand-alt-light.png` read back (field and checkbox outlines visible) |
| LOW 3, look-alike Referer | Same-site only when the URL begins with this exact origin plus "/" or "?", with no backslash or control character | `refuses a Referer that only looks like this site` 6 cases (`evil.example\@host`, userinfo, this host as userinfo, `\x01`, backslash in the path, other scheme); round 3 cases still pass |
| LOW 4, guard bypasses | Palette names from `tailwindcss/theme.css` and tokens.css; shorthand, bracket values (hex, 148 named colours, colour functions), arbitrary properties, `var()` fallbacks, shadow and inset-ring utilities, inline styles, SVG paint; scope = app.tsx, the kit, pages and layouts that use it, and every import; runtime-built classes documented as a limit. 14 findings fixed: `user-info` avatar, `sheet` overlay (new `surface-scrim`), `ui/button` destructive text, `app-logo`, `nav-footer`, `auth-simple-layout`, Inertia progress colour | `raw colours` 4 passed (palette names include mauve and taupe; scanned files include `components/ui/sheet.tsx` and `components/user-info.tsx` and no harness file; 27 raw forms caught, 11 token forms pass; `findings()` = `[]`) |

Full gate on 6b5e409: `ALL CHECKS PASSED`, EXIT=0; fmt 249 files, lint, types, JS unit 39 files / 418 tests, JS browser 6 files / 93 tests, build, Pint 581 files, Larastan `[OK] No errors`, PHP `2254 passed (23035 assertions)`; `git status --short` empty after the gate. Page weight 614,426 bytes (JS 329,776 gzip, CSS 21,010), under 680,000. Evidence refreshed with `KIT_RECORD_EVIDENCE=1` (brand shots changed: control outlines).

Not changed: `components/app-header.tsx` (imported only by the starter `layouts/app/app-header-layout.tsx`, which nothing imports, so outside the guard's scope) still holds raw classes; it goes when the work-area layouts replace the starter shell.

## Problems found and fixed during the build

1. The plan reviewer's R1 to R24 folded in before code (gallery out of the production build, no false green from check.ps1 in a worktree, R6 list errors, R15 error pages, accessibility as failing commands, and more).
2. Two Figma theme pairs failed WCAG AA: fixed by the owner decision (proof item 2).
3. R6 needed the exception's own `render()` (Laravel calls it before handler callbacks).
4. Inertia test requests got 409 until they sent the middleware's version header.
5. tailwind-merge kept conflicting classes in order; the kit merge config knows the type, shadow and radius utilities.
6. The first full PHP run of step 6 had 11 failures (names cut off in the output); a clean rerun passed 2,201. Likely cause: both builds ran during that run and rewrote the Vite manifest the page tests read. Every later full run passed.
7. Group tests had local jsdom stubs and a duplicated Inertia mock: moved into `kit/test/setup.ts`.
8. Screenshot rounds 1 and 2 (above).

## UI

Dev gallery `/dev/ui-kit` (three locks: APP_ENV local, APP_DEBUG, DEV_UI_KIT) with switches for language, theme, digits, large text, low data and brand; five layout pages in six states each. Served for review with the gallery build, the database `dorodi_wp06` (migrated, CoreSeeder) and `run --rm --no-deps -p 127.0.0.1:58100:8000`.

## Verifier subagent (fresh context)

VERIFIER_RESULT: to be filled after the fresh-context verifier runs against plan-WP-06.md.

## Not checked

- The 360 px drawer opened in a real browser: the layouts are shot at 360 px with the drawer closed; opening it is proven in jsdom (`sidebar.test.tsx > NavSidebar, drawer under 768 px > opens from the menu button, traps focus, closes on Escape`).
- Screenshot pairs for every component section (rounds 1 and 2 covered the whole gallery and the admin layout; the other layouts against their Figma frames are not compared one by one).
- The brand from a real settings row in a served page (the browser test uses the server's own variables through the pinned fixture, not a database row).
- The page weight counts no server HTML and measures the gallery's patient layout, not a real patient page (none exists before WP-07).
- R19 (no Hind Siliguri file on an English page): not automated; on Linux CI there is no local Bengali font, so the result would differ from a Windows or Android phone.
- The browser suite on GitHub CI (Linux): green, 93 passed (run 49156413359).
- CI on GitHub: green on PR #10 (run 49156413359).
