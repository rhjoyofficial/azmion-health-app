# Verify: WP-06 Web UI kit (tokens, i18n, 54 kit components, five layouts, dev gallery)

- Change folder: `sdlc/0001-health-app-build/` · reads plan-WP-06.md, accepted in advance by delegation (Joy, 13 Dec 2026: "complete all the works as a owner and take decision with all roles necessary and always verify yourself"); a fresh-context plan reviewer stood in for his read, R1 to R24 folded in before the build.
- Branch checked: `wp/06-web-ui-kit` in the worktree `H:/WORK/AZMION/healthcare-app-wp06`, head c929d69 (not pushed yet; PR to `main` after the verifier).
- Checked on Joy's PC, 13 Dec 2026. PHP ran in one-off containers of this worktree (`run --rm --no-deps`, DB `dorodi_test_wp06`), never in the shared `app` container (WP-05 runs there). Departures from the plan: plan-WP-06.md "Departures during the build" (26 items) and "Carried to later plans".
- Built by the lead plus four parallel groups (F forms, B feedback, T data and display, N navigation and layouts); the lead read every group's code before committing it (nothing rejected: no raw colours, no unescaped values, no client-side full loads, no fetch/axios/innerHTML).

## Checks run

| Check | Command | Expected | Result |
|---|---|---|---|
| All checks, one command | `pwsh scripts/check.ps1 -ServerPath H:/WORK/AZMION/healthcare-app-wp06 -EnvFile H:/WORK/AZMION/healthcare-app-2026-12-03/infra/local/.env -TestDatabase dorodi_test_wp06` | exit 0 | `ALL CHECKS PASSED`, exit 0 (on c929d69) |
| JS format | `pnpm check:fmt` (4 threads) | clean | `Finished in 896ms on 232 files using 4 threads.` |
| JS lint, type-aware, jsx-a11y, no-danger | `pnpm check:lint` (4 threads) | 0 warnings | exit 0, no warning printed |
| TypeScript | `pnpm types:check` | succeeds | exit 0 |
| JS tests (jsdom, Testing Library, axe) | `pnpm test` | all pass | `Test Files 34 passed (34)`, `Tests 382 passed (382)` |
| Production build | `pnpm build` | succeeds, no gallery, no test file | exit 0; manifest: 0 `pages/dev` entries, 0 `.test.` entries |
| Gallery build (R11) | `VITE_DEV_UI_KIT=true pnpm build` | succeeds | exit 0; manifest: 12 `pages/dev` entries, 0 `.test.` entries |
| PHP style | `vendor/bin/pint --test` | clean | `PASS ... 580 files` |
| Static analysis | Larastan level 7 | 0 errors | `[OK] No errors` |
| Tests on PostgreSQL 18, parallel | `php artisan test --parallel` | all pass | **2,202 passed (22,811 assertions)** (WP-04 ended at 2,082) |
| vp exit crash (Windows) | `vp test run` 50 times | 0 crashes | 0 of 50 (recorded in CLAUDE.md) |
| CI (GitHub) | `ci` workflow on the PR | green | CI_RESULT: to be filled after the push |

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

1. **Tokens and contrast** (`resources/js/kit/theme/tokens.test.ts`, 16 passed), literal lines:
   - `figma-tokens.json > holds exactly the counts the export read from Figma`
   - `tokens.css > declares every primitive with its exported value`; `declares every Theme variable in Light and in Night, pointing at the aliased primitive`; `is the current output of build-tokens.mjs (no hand edit)`
   - `AA overrides (owner decision 13 Dec) > are exactly the approved values`; `still differ from the Figma export (delete an entry once Figma carries it)`; `fix the two pairs that failed in Figma`
   - `contrast of every theme pair (WCAG 2.2 AA) > meets 4.5:1 for text and 3:1 for graphics in both modes, except the listed open pairs` (the open list is now empty)
2. **AA owner decision** (departure 24): primitive `ink/500` #667085 to #636D82 (Light text/muted on surface/sunken 4.42 to 4.61:1); new primitive `danger/400` #E5484D, Night `border/danger` points at it instead of `danger/600` (on surface/raised 2.71 to 3.89:1). Values in `design/tokens/aa-overrides.json`; Figma to be updated by the coordinator.
3. **Injection string** (`BrandStyleTest`): `it never lets a stored value out of the style element (refused, des...`; `it puts one brand style in the head, holding only "--name: #RRGGBB;...`; `it never writes a raw appearance cookie into the page (R23)`.
4. **Dev routes 404** (`UiKitRouteTest`): `it has no dev route in testing, as the app booted`; `it registers nothing unless all three locks are open` (4 datasets); `it answers 404 from the controller too when the environment is no longer local (second lock)`; `UiKitDemoTest > it has no validation route when the locks are closed`.
5. **Shared props allow-list** (`SharedPropsTest`): `it shares exactly the allow-listed keys and nothing else`; `it shares only five user columns: no phone, PIN, password hash or two-factor secret`.
6. **Format parity, both sides:** PHP `FormatParityTest` 3 passed (44 assertions) on `format-cases.json`; TS `format-parity.test.ts`: `formatters match the server exactly > formats money`, `> formats whole numbers`, `> formats moments in Dhaka time`, `money stays whole taka > refuses fractions and unsafe integers instead of rounding`.
7. **DataTable never above 100, never all:** `a page size change sends limit and goes back to page 1; no size above 100 and no "all"`; `never asks the server for more than 100 rows, whatever the URL says`; server side `UiKitDemoTest > it pages the real setting definitions on the server, filtered and sorted` (`limit=500` gives `meta.limit` 100).
8. **R6 list errors:** `UiKitDemoTest > it sends a bad sort back with the list error, not a 422 modal (R6)`, `> it sends an empty filter back with the list error too (R6)`, `> it starts at the low-data page size when low data is on and the URL has no limit (R6 e)`.
9. **R15 error pages:** `ErrorPagesTest` renders 403, 404 (outside every route), 500, 503 with the shared props and in the page language; 419 goes back with a toast; a 403 in a partial reload stays plain; JSON and local-with-debug untouched. In place: `data-table.test > a 403 shows the "no permission" block in place (R15)`.
10. **Brand end to end, no rebuild:** `BrandStyleTest > it shows an admin colour in the style of the next page load, with n...` (server side). The screenshot before and after in the gallery is not taken (see Not checked).
11. **Bangla validation messages:** `ValidationMessagesTest` 6 passed (443 assertions), every English rule has a Bangla line; live form `UiKitDemoTest > it runs the live validation form and answers in the page language`.
12. **Audit trail:** `AuditTrailReaderTest` 10 passed: one query per page, hashes and `<changed>` shown as "changed" on both sides, labels resolved once per page.

## Accessibility

- axe-core in jsdom (contrast rule off: jsdom has no layout; contrast is proven by the token test) on every gallery section, every layout demo in all six page states, and the error page, in bn and en: 0 violations (`gallery.test.tsx`, `layouts.test.tsx`, `pages/error.test.tsx`, `sections/*.test.tsx`).
- Keyboard, scripted with userEvent: dialogs and confirm dialog (focus trap, Escape, focus return), tooltip (focus shows, Escape hides), fields (OTP arrows, stepper, segmented control, PageDown in the calendar), sidebar (fold to rail, drawer opens from the menu button, traps focus, closes on Escape and on its close button, focus returns), skip link first in every layout.
- `pnpm test:browser` (R16: Vitest browser mode, axe with contrast ON in Light/Night x bn/en) was **not built**; see Not checked.

## Screenshot loop (Joy's Chrome, gallery on 127.0.0.1:58100, run by the coordinator)

**Round 1** (whole gallery): three bugs, each fixed test first (failing tests 6092f53, fix 312f4ee, departure 26):
- HIGH: an Inertia visit to `?lang=bn` changed the server side but the kit words stayed English until a reload. Cause: the React Compiler memoised KitRoot's read of the module-level messages map. Fix: words held in React state. Proof: `kit-root-visit.test.tsx > shows the new language and digits after the visit, with no reload` and `> turns the gallery into Bangla when its language switch is followed`.
- MEDIUM: toolbar Language, Theme and Digits showed no selected option. Fix: marked from the shared prefs; Device option added (`theme=device`). Proof: `ui-kit.test.tsx` "gallery toolbar" (3 tests), PHP `it lets the theme switch pick the device setting (round 1 bug 2)`.
- MEDIUM: the page jumped to the sample ErrorSummary on load. Fix: focus only after a submit brings errors. Proof: `forms.test > does not take focus on the first render of a page`, `> takes focus when a submit brings errors, and again on the next submit`, `ui-kit.test > does not move focus to the sample error summary`.
- Found by the lead while rebuilding: `*.test.tsx` files beside pages shipped in both builds (tests 7953b28, fix f5f59c1); now 0 in both manifests.
- Confirmed by the coordinator in Joy's Chrome after the fix: selections show, no jump, in-place Bangla shows "এখানে এখনও কিছু নেই".

**Round 2** (admin layout, Light and Night, against Figma Sidebar 163:3225): structure, three levels, active bar, count badges and indent lines match. One difference: Figma's sidebar footer has a sign-out icon button right of the user block (expanded; the rail shows only the avatar). Added test first (tests e5c86ab, fix c929d69): `sign-out.test.tsx > is an icon button named in en / bn, posting to the logout route`, `> runs the page action instead when one is given (the gallery)`, `> is not on the rail, which shows only the person`, `> is in the admin layout sidebar footer with no extra prop`. Demo-menu differences (chevrons, names) are sample data only.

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

- `pnpm test:browser` (R16): axe with the contrast rule ON in a real browser in Light/Night x bn/en, and scripted keyboard walks in a real browser. Not built; contrast is proven by the token test, axe ran in jsdom with contrast off.
- The 360 px drawer and 130% text in a real browser: the Chrome window could not be resized in the loop. The jsdom drawer tests stand as the proof (`sidebar.test.tsx > NavSidebar, drawer under 768 px > opens from the menu button, traps focus, closes on Escape` and `> closes with its close button and on choosing a page`).
- Screenshot pairs for every component section (rounds 1 and 2 covered the whole gallery and the admin layout; the other layouts against their Figma frames are not compared one by one).
- Bytes of the first Bangla patient-web page view (the baseline for later WPs): not measured.
- Brand end to end in the browser (setting row in `dorodi_wp06`, screenshot before and after): proven server side only (proof item 10).
- R19 (no Hind Siliguri file on an English page): no network log taken.
- CI on GitHub: CI_RESULT placeholder above.
