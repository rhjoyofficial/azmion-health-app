# W11-D, a doctor's schedule (branch wp/11-d-schedule)

## 1. What others build on

| Piece | Signature of `handle` |
|---|---|
| Actions\Schedule\SaveWeeklyPlan | `(string $doctorId, string $effectiveFrom, list $blocks, ?string $sentVersion, User $actor, ?string $reason = null)` |
| Actions\Schedule\PreviewWeeklyPlan | `(string $doctorId, string $effectiveFrom, list $blocks): {removed, added, kept}`; writes, then rolls back |
| Actions\Schedule\AddScheduleException | `(string $doctorId, array $values, User $actor, ?string $reason = null)` |
| Actions\Schedule\RemoveScheduleException | `(string $doctorId, string $exceptionId, User $actor, ?string $reason = null)` |

- Each opens its own transaction, takes the calendar lock first, ends in ReconcileSlots and raises the version of the calendar.
- For the show page of AD-12 (group B / lead): `WeeklyPlanProps::staffTab()` gives the data of the tab `schedule`.
- The console menu, the two nightly jobs, the command, the notice words, the five API lines and the gallery section are in `out/W11-D-lead.patch`.

## 2. What was run (23 Dec, all with the lead patch in the tree unless it says otherwise)

| Check | Result | File in out/ |
|---|---|---|
| My 8 PHP test files | 116 passed, 561 assertions | W11-D-green3.txt, part 1 |
| Larastan, app/Modules/Doctors | no errors | W11-D-green3.txt, part 2 |
| Red: the same tests on the code of b69803fd | 116 failed | W11-D-red-php.txt |
| Architecture, RouteCoverage, LangPlaceholders, Translations, ValidationMessages, SettingsReadInCode | 89 passed | W11-D-green3.txt, part 6 |
| Races with a guard taken out | red each time: plan save without lock 2, reconcile on free slots only 4, add without lock 2, remove without lock 1 | W11-D-race-proof.txt |
| Without the lead patch | only the 4 cases of ScheduleApiTest are red | W11-D-green2.txt, part 5 (2 more there were errors of the tests, corrected since) |
| Red: the screen tests without the screens | 6 files failed | W11-D-js-red.txt |
| Red: main button of both sheets at 390 x 900 | 4 failed, button ends at 957 of 900 | W11-D-browser-red.txt |
| Screens, final code: vitest, 6 files | 45 passed; vp lint, tsc (both configs) clean | W11-D-js3.txt |
| Real browser, bn/en, Light/Night, 390 and 1440, axe | 16 passed | W11-D-browser2.txt, sheets in W11-D-sheets.png |

## 3. Limits and choices nobody decided in the plan

- An identical entry a second time is refused (409 already_there); at most 200 coming entries (409 too_many); note up to 300, reason up to 500 letters.
- Extra hours carry no speciality (the contract has no field): a doctor with two gets the main one.
- A suspended doctor may still edit; the times wait blocked. An applicant or a doctor who left gets 409 not_practising.
- A row of another doctor answers 404 before the key is asked (the binding of ScheduleException looks at whose row it is), so a DELETE by a stranger is 404, the other routes 403.
- The notes of a doctor are not shown to staff and the other way round; the log keeps only that there was a note.

## W11-D2 (extra hours for a speciality, consent banner, digits)

Not verified yet: no run was allowed. Runs: runs-W11-D2.sh, results in out/W11-D2-*.txt.
