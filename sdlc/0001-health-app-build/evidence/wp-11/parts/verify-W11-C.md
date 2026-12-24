# Verify W11-C: specialities, fees and offers, the public read of doctors

Branch wp/11-c-fees. Money is whole taka end to end.

## Red, then code
| Pair | red | code | red run |
|---|---|---|---|
| 1 prices, races 14/15/39 | 8a06a754 | 2943c623, 177941f2 (columns named for Larastan) | W11-C-1-red.txt |
| 2 offers, races 19/38/39 | b88e130d | 2c4d31ac | W11-C-2-red.txt (pairs 2 to 5: 292 red, 10 green) |
| 3 departments, specialities | d5be2192 | 815cd1b4 | same |
| 4 routes, page props | 8a38b36d | ab9382c6 | same |
| 5 public directory, API, photo | a1166b90 | a4ac7e3c, 8dadaad6 | same |
| 6 React pages | da52aa48 | c9c2f621 | W11-C-6-red.txt |

The code of pairs 2 to 5 was written before the red run, kept outside the tree, and put in after it.
Ten cases were green in the red run: refusals that also hold when nothing exists, and rules of files that stood already.

## Green (with out/W11-C-tests.patch in the tree)
- W11-C-1-green2: 69 passed. W11-C-3a: 173 passed, 1 red (below). W11-C-3b: 148 passed; after the last fix W11-C-last2 with tests/Architecture: 215 passed, 1 red (below). Pages W11-C-7-browser: 44 unit, 20 browser with axe, types:check 0.
- W11-C-patched.txt: both lead patches in the tree for one run, 135 passed. So these reds wait for the lead only:
  RouteCoverageTest (5 public addresses), DoctorDirectoryBoundTest (the bind), DoctorPoliciesTest (viewOwn), RecoveryCodeNoticeKeptTest (2 pages),
  OwnFeeOfferRoutesTest "without the typed words in the session" (needs dontFlash of `note` and `reason`; WP-08 has it in bootstrap/app.php, main has not).
- Larastan: 69 errors before, none after (W11-C-stan2.txt, W11-C-stan3.txt). Pint pass.

## Test corrections, not committed (out/W11-C-tests.patch), one line each
1. RacePair: a deadlock comes as DeadlockException with code 0; the driver's 40001 is read instead.
2. FeeTest: the PIN was an hour old in the second round; the admin signs in again.
3. FeeOfferTest: jsonb gives its keys back in its own order; compared without order.
4. FeeRoutesTest: a 403 of a web address has no `code`.
5. OwnFeeOfferRoutesTest: a validation refusal of a form is a 302, not 303.
6. CatalogueTest: PATCH of a speciality by a role that may not see it is 404 by the route binding, not 403.
7. PublicDoctorsTest: a NUL at the END is trimmed before the check; the case now has it in the middle.
8. Three page tests: the kit writes 1,500 and the taka sign without a space; the browser test was right.

## Races (W11-C-naive.txt): the locks of FeeRows and the "still open" tests of OfferRows taken out for one run
- 26 red, 22 green: 19 red 12 times, 39 red 12 times (both files), 38 "a moment apart" red twice.
- 14 and 38 "at one instant" stay GREEN without the locks: there the database constraint fee_schedules_no_overlap decides, not my lock.
- 15 needs no lock of mine and stayed green.
- With the real code: all green at READ COMMITTED and REPEATABLE READ (W11-C-last.txt).

## Faults my tests and the guards found in my own code
- sort by name failed (ORDER BY 0 is a column number in SQL): fixed before the commit.
- the public API built its next link from the address of the caller: now PublicUrl.

## Screens
No Figma folder for wp-11: built from kit parts. Pictures looked at: AD-13 list, fees, edit, set a fee; AD-12 fees; the doctor's own offers; accept. bn and en, light and night, 390 and 1440.
Changed after looking: Save stays in view in the sheets; the answer buttons stand below the open talk, not below all old ones.

## Measured
Budget p95 under 50 ms. Busy PC, one run (W11-C-measure.txt, with the plan of the query):
- doctors 1000, open slots 425440
- free, page 1: 200 runs with the details of 20 cards, median 40.2 ms, p95 82.7 ms, max 110.7 ms
- free, page 2: 200 runs with the details of 20 cards, median 38.0 ms, p95 55.2 ms, max 80.9 ms
- fee, page 1: 200 runs with the details of 20 cards, median 36.3 ms, p95 55.5 ms, max 96.9 ms
- name, page 1: 200 runs with the details of 20 cards, median 36.9 ms, p95 60.9 ms, max 93.7 ms

That missed the budget, so 4efef866 chooses the page first and works out the fee for the page alone (W11-C-measure2.txt, 200 runs each):
- free, page 1: p95 34.5 ms. free, page 2: p95 50.3 ms (on the line). fee, page 1: 33.5 ms. name, page 1: 20.5 ms.
- Part of the gain is a quieter PC: the fee sort got faster too, and its choice did the same work as before.
After it: tests/Architecture, Directory and Privacy 215 passed, 1 red (the bind), Larastan clean (W11-C-last3.txt, W11-C-stan4.txt).

## Not proven
- The page with a real PHP server and a real login in a browser. The step-up dialog in a browser.
- Photo copies stored by group A: the small photo is found by the same rule, tried with my own fixture only.
- More than 1,000 doctors.

## W11-C2 (head a05f13ab): green NOT PROVEN, the runs wait (runs-W11-C2.sh)
- Red seen (out/W11-C2-red.txt, finished 23 Dec 15:27, 83 passed, 2 red; pages 12 passed, 1 red): the menu link is missing; a price whose speciality is switched ON between the two reads gives "Undefined array key" in PublicDoctor (API) and in DoctorDirectoryAdapter (website).
- First price of a later day: FeeTest "the night run of that day makes the times, and none before it" passed in that run. It runs ReconcileDoctorSlotsJob itself; that the night job queues it for every approved doctor is group D's code and test (SlotHorizonTest), read by me, not run together with mine.
- Known gap: on that day there are no free times from 00:00 until the night run at 01:00.
