# Verify text of WP-08 group E1 (patient screens), for the lead to merge into verify-WP-08.md

Branch `wp/08-e1-patient-pages`. Host runs from `apps/server`, all through slot.sh. Outputs in `H:/WORK/AZMION/wp08-scratch/out/`.

## Checks run
| Check | Command | Result |
|---|---|---|
| Red, consents + consent of a dependant + corrected cases (page stubs in place) | `vp test run --project unit` on 6 files | 145 failed, 1 passed of 146 (`E1T-red-corrected.txt`; "Element type is invalid": the page does not exist) |
| Red, fixes of the takeover (inherited code) | 4 new files | 19 failed, 2 passed of 21 (`E1T-red-fixes.txt`) |
| Red, two corrected cases (old account-page.tsx) | refusals + profile.stale | the phone case failed as it must (box empty after a refusal); the step-up case is a guard and passes (`E1T-red-twins.txt`) |
| Browser red | `vp test run --project browser account.browser.test.tsx` + patient + kit | 19 failed, 106 passed of 125 (`E1T-browser1.txt`): 17 axe `region` (the acting-for bar stood outside every landmark), 2 overflow (identity button 361 px at 130 %) |
| Browser green | same file | 75 passed of 75 (`E1T-browser2.txt`) |
| Words | `python H:/WORK/AZMION/wp08-scratch/e1t_wordcheck.py` | 589 keys in en and bn, same keys, same placeholders, no `:word`, no long dash |
| Red, group A round (group-a-round.test.tsx) | one file | 5 failed, 4 passed of 9 (`E1T-red-merge.txt`); the corrected full-list case failed on "called 1 times, but got 0" with the old account-page.tsx (`E1T-red-twin2.txt`) |
| Own unit files on the last code (0bc33f7) | kit/accounts, pages/patient, number-move-object, no-raw-colours | 684 passed, 19 failed of 703 (`E1T-green4.txt`): the 19 are the wrong red cases of the hand-back, each with a passing corrected case beside it |
| Neighbours, before the merge of group A | all of kit, pages, lib | 1762 passed, 19 failed of 1781 (`E1T-green2.txt`): 18 wrong red cases and no-raw-colours, fixed since in 669dce7 |
| Whole unit project after the merge | `vp test run --project unit` | NOT finished: stopped by its time limit; no other failure up to that point (`E1T-green3.txt`) |
| Browser, last code | `--project browser resources/js/pages/patient` | 75 passed of 75 (`E1T-browser3.txt`) |
| Lint, format | `check:lint`, `check:fmt` | clean (`E1T-lint3.txt`, `E1T-fmt3.txt`); the one case added after that was formatted, not linted |
| Types | `types:check` | 4 errors, all in the two wrong `row` cases of caregivers.test.tsx (`E1T-types3.txt`) |
| tests/Architecture | dcw.sh, no database | 48 passed, 978 assertions (`E1T-arch.txt`) |

## Proof items
- 360 px, Bangla, 130 % text, long names: 25 shots of the 19 pages, no element past the edge, no sideways scroll; English too.
- axe with the contrast rule on real colours: Bangla in Night and English in Light for all 25 shots; jsdom axe in bn and en, Light and Night per page and kit piece.
- Pictures looked at by eye (bn, 360 px, Light, 100 % text): `E1T-shots/*.png`.
- Row version: profile.stale.test.tsx, family-member.test.tsx, sharing.test.tsx. Consent text version: consent-version.test.tsx.

## Fix round W8E1F (5c0fff68 to abe96f27)
| Check | Command | Result |
|---|---|---|
| Red, tab words | snapshot of 9b60f4d0 | 4 failed of 113 (`E1F-red-tabs.txt`) |
| Red, open tab in view (browser) | 9b60f4d0, then 3977451e (large text comes on later) | 10 failed of 85 (`E1F-red-tabs-browser.txt`), 6 failed of 88 (`E1F-red-tabs2-browser.txt`) |
| Red A (H1 H3 H4 H5 M5 M6 B1, point e, LOW 1 and 4) | e760c48e | 40 failed of 57 (`E1F-red-a.txt`) |
| Red B (M1 to M4, M8 to M11, LOW) | 33ceae36 | 27 failed of 660 (`E1F-red-b.txt`); the "saved" cases of M8 passed there wrongly, tightened in 3977451e, seen red with the note taken out (`E1F-mut-4.txt`) |
| Red C (H6, M7, lead additions) | 65aa4743 | 14 failed of 104 (`E1F-red-c.txt`) |
| Red D (moved, lost-number) | 7c62b321 | 10 failed of 76 (`E1F-red-d.txt`) |
| Red E (shownLocale) | 1b3b335c | 4 failed of 8 (`E1F-red-e.txt`) |
| Red F (end of the last caregiver link kept) | 3977451e | 1 failed of 29 (`E1F-red-f.txt`) |
| Red G (hand-over sentence) | cf195228 | 2 failed of 37 (`E1F-red-g.txt`) |
| Red PHP (toast after change and removal, way back) | 77f40d93 | 2 failed of 2 (`E1F-php-red3.txt`) |
| Breaks | `review-W8E1/e1f_mut.py` in a snapshot | all seen (`E1F-mut-1..5.txt`); confirm-open: 12 places |
| Whole unit project | 2 shards, b81814c7 | 905 of 905 (`E1F-unit-1.txt`), 978 of 981 (`E1F-unit-2.txt`): the 3 were wrong expectations, corrected, green in `E1F-last-2.txt` and `E1F-last-3.txt`; family.test after the last pair 37 of 37 (`E1F-green-g.txt`) |
| Browser | account + auth browser files, 4b1f355e | 221 of 221 (`E1F-browser3.txt`) |
| Types, lint, format | abe96f27 | clean (`E1F-static-g.txt`) |
| tests/Architecture | dcw.sh | 54 passed (`E1F-arch.txt`) |
| PHP CaregiverLink + Invitation (+ Contract) | this branch alone | 87 passed, 3 failed of 90 (`E1F-php-green2.txt`): only props that B (`formerCaringFor`) and C (`locale`) send. With C merged only the B prop is missing, with B merged only the C prop (`E1F-php-with-*.txt`) |
| Throwaway merge with accounts, B, C | unit files of pages/patient + kit/accounts; types | 755 of 755; 5 type errors, all `agreeOptional` of C missing in fixtures (`E1F-merged.txt`) |
| Words | e1t_wordcheck.py | 608 keys, en = bn |
| Red H (optional consent given back, AI listening refused), after C e80cf6a5 | 285a98f1 | 5 failed of 46 (`E1F-red-h.txt`) |
| Green, pages/patient + kit/accounts; browser; types, lint, format | e8048601 | see `E1F-green-h.txt`, `E1F-browser4.txt`, `E1F-static-h.txt` |
