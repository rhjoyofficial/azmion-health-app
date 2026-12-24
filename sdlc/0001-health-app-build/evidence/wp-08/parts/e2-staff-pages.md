### Step 2, group E2: admin screens

Each pair: the failing tests committed and pushed alone, shown red with the code moved aside, then the code with the test files unchanged.

| Part | Red | Code |
|---|---|---|
| Pair 1: account look-up AD-09, number moves list and detail (decisions 36, 37) | 8369d88, 49 failed | c04e141 |
| Pair 2: data requests AD-23, list and detail | 2c8b1b0, 36 failed and the kit piece missing | cdc9162 |
| Stale version: data request, staff detail, CMS editor | 1fb91f2, 3 failed; 698e25c, 12 failed and the kit piece missing | 2cb7f19 (README dddde0b) |
| Pair 3: consent texts AD-36, consent log AD-57, legal holds | db42fc7, 73 failed | b16cf22 |
| Pair 4: display choices of staff on both security pages (DC-30) | 4aba0a5, 6 failed and the kit piece missing | beb90e3 |
| Lint fix in two pages | no test, 79 passed after | 95a75048 |
| A patient reads "We answer by" | 21c0ea03, 2 failed | 4a1dc114 |
| CR-33, from when a number move can be approved | 56aa6efc, 5 failed | ce761cc7 |

Final run of the group at beb90e3: all of pages/admin, console/settings, kit/data, kit/accounts, kit/i18n and the raw colour and raw HTML checks: 67 files, 614 passed (out/W8E2-final.txt). After it only the files of the last three rows changed: their folders with the words tests 200 passed, phone-move 28 passed after the last edit, types and lint exit 0.

Not proven here: a real browser and the real server (the controllers of these pages were stubs in this branch); the group's screens still need the browser suite after the merge.

#### Fix round W8E2F (review RW8E2), 22 and 23 Dec 2026

| Part | Red | Code |
|---|---|---|
| Cases confirmed by the reviewer (final.diff) | 51dd6897 | tests only |
| Contract of the person ids, alone | none | 8d0ccebb |
| Contract of the consent text versions, alone | none | 3dc171e2 |
| Person ids, holds, look-up, number move, refusals without a field | 06f9888e | bf9ced2b |
| Consent texts on their versions | a06fc2ce | 390af3bc |
| Data requests: refusals, words of the patient, birth date, stale save, unknown status | ccf9ede2 | 5190192d |
| Table: day filter, keyboard on a wide table; consent log in words | 10dc3a11 | dc1c5726 |
| Roles, brand, settings, Save order (pages of WP-09) | 047277c8 | 13daa32f |
| A used-up limit is a toast | e84ff957 | 7d229373 |

The red of all pairs was shown in one run before the code was in the tree: 24 files, 22 failed; 268 tests, 105 failed (out/W8E2-red-all.txt). In the first green run 3 of 376 failed, all three by a wrong expectation of a name or a description ("Loading" and "Error:" are read out too). They were corrected before the first commit; two of the three corrected cases were seen red again with the guard out (M13, M23); the third, a day that does not exist, was red on the old code only with its first wording.

Browser (Chromium, 360 and 1280, both languages, both looks, dialogs too, axe, nothing past the edge, no table that scrolls at 1280): 72 of 72 (out/W8E2-f-browser.txt), run on the working tree just before the commits; after it only three test expectations and the label of one filter changed.

Final run at 7d229373: all of pages/admin, kit/data, accounts, auth, layouts, feedback, forms, i18n, settings, admin and hooks: 111 files, 1180 passed (out/W8E2-f-final.txt); pages/console, pages/dev, kit/rules, theme, content and the raw colour and raw HTML checks: 28 files, 158 passed (out/W8E2-f-neighbours.txt). Types and lint exit 0 (out/W8E2-f-types2.txt, W8E2-f-lint2.txt).

Guards out, one at a time: 17 of 17 seen: M08, M10, M12, M13, M15, M19, M20, M22, M23, M26, M27, M27b, M28, M29, M30, M31, M32 (out/W8E2-f-mutants.txt). The tree was clean after it.

Not run here: LangPlaceholdersTest and every other PHP test (this worktree has no vendor folder; the placeholder rule was checked with a script over all language files, nothing found). Not proven: the real server.
