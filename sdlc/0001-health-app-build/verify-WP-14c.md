# Verify: WP-14c The office side of earning

- Reads `plan-WP-14.md` with its "Departures of WP-14c". The shop is not in it.
- **No real taka was used.** PHP ran on `dorodi_test_wp14b_a` and on GitHub on throwaway branches.

## Open before real money

| What                                        | Why it is open                                    | Who closes it                       |
| ------------------------------------------- | ------------------------------------------------- | ----------------------------------- |
| How much a taka earns, and every rule       | business numbers                                  | finance and the owner               |
| The link with the Bionic shop and its feeds | the shop has no feeds yet, nobody there was asked | the lead, then a package of its own |
| The new Bangla                              | not read by a native reader                       | a person                            |

## What each rule is shown by

| The rule                                                                                                                                 | Shown by                               |
| ---------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------- |
| A new rule is off. It goes on only when a second person agrees, who is not the asker and may change settings; then a consult earns by it | `EarnRuleOfficeTest`                   |
| The database refuses a rule that goes on, moves in the order or lasts longer without exactly that agreement in the same transaction      | `Wp14cSchemaTest`                      |
| A rule for one doctor names the approved doctor, never an application that carries the same number; the second person reads the name and everything else that narrows the rule | `EarnRuleOfficeTest` |
| Off is alone and at once, and to go on again it is asked again                                                                           | `EarnRuleOfficeTest`                   |
| A press on an old page changes nothing                                                                                                   | `EarnRuleOfficeTest`                   |
| Finance looks, an admin changes, others see nothing                                                                                      | `EarnRuleOfficeTest`, `PerkRoutesTest` |
| Open, used and ended tokens come from the token book; the page names nobody                                                              | `PerkNumbersTest`                      |
| No page reads a whole table                                                                                                              | `PerksIndexTest`                       |
| The pages have all words in both languages, are axe clean and send what they should                                                      | `perks.test.tsx`                       |
## Red first, and red without its protection

The new tests ran on the code of before: all red, because the addresses and the page did not exist (404). Two of them were red for a mistake of their own (a sample number and an old day that the database refuses) and were repaired in commits of their own.

Each protection was taken out once (`locks14c.py`, log `out/w14c-locks.txt` and `out/W14B-out-database.txt`):

| Taken out | What turned red |
|---|---|
| the trigger of `014030` | `Wp14cSchemaTest`, two tests |
| the trigger and the question to a second person | `EarnRuleOfficeTest`: the rule was on at once |
| the version at "switch on" | `EarnRuleOfficeTest`: an old page could ask |
| the version at "switch off" | `EarnRuleOfficeTest`: an old page could switch off |

No race of its own was written: a rule goes on only out of one request, and `TwoPeople` locks the row of the request (two answers at one moment: `Wp13MoneyRaceTest`).

## Runs

| Commit | What | Result |
|---|---|---|
| 5159a0de4 | `w14c1a` (52932918611): Perks, Payments, Admin, Core, Services, the pages of the office, style, static check, lint, types | 4,289 passed, 12 skipped; 137 files of page tests; checks clean |
| 5159a0de4 | `w14c1b` (52932951844): Schema, Accounts, Foundation, Sample, Architecture | 9,988 passed, 3 skipped, 4 failed: three of 14c (two module rules, the hidden table name of the version guard), repaired in the next commit; one of WP-19 (`Wp19SchemaTest`, which index the planner takes on an empty table) |
| eec86e05d (with the base 11f26ee14) | `w14c2` (52939550381): Perks, Schema, Architecture, Doctors, Notify, two tests of Support, ErasureTest, the pages of discounts, checks | 8,161 passed, 1 failed: `Wp19SchemaTest` again, also red now and then on branches without 14c; repaired on `wp/test-slots-plan`. Checks clean |
| 2f686c047 (the last code) | `w14c3` (52940683759): Perks, Payments, Schema, Architecture, Doctors, Notify, Settings, the list tests, the pages of discounts and money, checks | 10,485 passed, 12 skipped, 1 failed: only `Wp19SchemaTest`, the same red as above, which the lead counts as green because its repair comes on `wp/test-slots-plan`. 8 files of page tests passed. Checks clean |

Not run: `perks.browser.test.tsx` with the new pages (360 and 1440 wide, large text, the form on a phone).
