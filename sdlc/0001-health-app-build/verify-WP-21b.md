# Verify: WP-21b The second half of the AI helper

- Reads `plan-WP-21.md`, points 17 to 20, with "Departures while building the second half". What 21a does stands in `verify-WP-21a.md`.
- Everything ran with made-up people, the practice bank, the practice AI and "Sample" texts. **No real money, no real AI company and no real medical text was used.**
- PHP and the page tests ran on GitHub (`try.yml`). Only the runs in the last table count as proof.

## Open before real people use it

| What | Why it is open | Who closes it |
|---|---|---|
| The test sets of point 20: 200 danger phrases, 200 near ones, 100 refusals, 100 ordinary questions | They must come from people who did not write the matcher. **None were made** | owner, clinician |
| Rewording is switched off (`helper.rewording`) | The check does not see every "not" that is turned round; it may go on after the test phrases were passed | medical lead |
| A set of reworded answers, read by a doctor | Only the practice AI has answered | medical lead, before a real AI |
| The fee of a talk | It stands at 0, so nothing costs money until the office sets one | owner |
| Reading values is switched off (`helper.report_reader`) | As the plan says | medical lead |

## What each rule is shown by

| The rule | Shown by |
|---|---|
| A talk with a fee waits for its money, and no doctor sees it before | `PaidChatTest`, `DoctorPortalSchemaTest` |
| A danger costs nothing and never waits; it ends an unpaid case of the same talk | `PaidChatTest` |
| Money and the end of the time to pay, or money and a danger, in the same second: paid or over, never both, and late money goes back | `Wp21PaidChatRaceTest`, two real connections, both orders, each isolation level |
| Only the person, or a caregiver with `act_for` and `payments`, may see the price and pay; everybody else gets a 404 | `PaidChatTest`, `PaymentRoutesTest` |
| A value is read out with the number and the range of the paper, and no word about its meaning | `ReadValueTest` |
| Only a value that was checked and is not dangerous is read out; one nobody checked goes to a doctor, also in an old line | `ReadValueTest`; red first |
| Without the right to the vault: no button, no value, neutral words in old lines | `ReadValueTest`; red first |
| Name and number of a value stand in no stored line and not in what goes to a doctor | `ReadValueTest` |
| Words of the AI are shown only when they pass; otherwise the approved text itself | `RewordedTextTest`; red first |
| With the switch off no text goes to the AI, and words on their way are not shown | `RewordedTextTest`; red first |

"Red first" means: the test ran without the code and failed for the reason it is there for.

## Taken out once

| Taken out | Result |
|---|---|
| The lock of the paying side (`DoctorChatPurpose`) | 2 of 8 race tests red: the database refuses the late change |
| The lock of the ending side (`HelperChats::endUnpaid`) | 2 of 8 race tests red |
| All rules of `RewordedText` | 23 of 30 tests red: each wrong wording would have been shown |

## Not run

- The new states of the pages (price before sending, waiting for money, values to press) were not looked at by eye in a browser. The page tests cover them.
- The pages against a running server with a real login, and a payment at a real bank.
- The new Bangla was not read by a native reader.
- What the check of the wording cannot see: a medicine written in Bangla letters, and a Bangla "not" that is grown into its verb.

## The runs

| Run | Commit | What | Result |
|---|---|---|---|
| 52971301202 | `6afc8e6c4`, paid chat alone | doctor portal, AI, payments, schema, settings | 8,870 passed, 15 skipped, 15 failed: 14 faults of the tests, 1 of a database rule; one missing import found by Larastan |
| 52976183190 | `c9642e7ec` | the repaired files, before the merge | 489 passed, 2 failed (faults of the tests) |
| on this PC | `b81fc15e3` | the AI service: ruff, mypy, pytest | 158 passed |
| 52977384495 | `4f619a076`, `wp/join-13` `8330178a9` merged | vault, bookings, pages of the interface, architecture, unit tests; all page tests | 480 page files passed; 5,352 passed, 1 skipped, 4 failed: one migration that could not be written twice (repaired), one right that was missing in the base (repaired there), two in `RefundWaysTest` of the base, which fails when the architecture folder runs alone |
| **52977231215** | `4f619a076` | doctor portal, AI, payments, perks, schema, settings, erasure, legal hold, sample, limits, jobs, notices; page tests; checks | **9,297 passed, 15 skipped; 85 page files passed; Larastan, Pint, types, lint and format clean** |
| **52982068837** | `4da1ffba3`, with `a1f4881bf` merged | doctor portal, AI, schema, routes, the migration rule; checks | **6,659 passed, 3 skipped; checks clean** |
| 52985507717 | `c2c68f62a`, the switch `helper.rewording` | AI, settings, office; checks | 1,690 passed, 3 skipped, 2 failed: two lists that count the settings (repaired); checks clean |
| **52986578327** | `2e6a3af54`, the last code | the helper, settings; checks | **596 passed; checks clean** |

The switch ignored once (52986532019): the two tests of the switch red, 30 passed. Between 52977231215 and 52982068837 only one word of migration `021100` and four commits of the base came in. Red runs before the code: 52970598004 (paid chat), 52972425511 (values), 52972809663 (the two gaps in the values), 52973154522 (wording).
