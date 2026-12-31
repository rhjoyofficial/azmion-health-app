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
| Off is alone and at once, and to go on again it is asked again                                                                           | `EarnRuleOfficeTest`                   |
| A press on an old page changes nothing                                                                                                   | `EarnRuleOfficeTest`                   |
| Finance looks, an admin changes, others see nothing                                                                                      | `EarnRuleOfficeTest`, `PerkRoutesTest` |
| Open, used and ended tokens come from the token book; the page names nobody                                                              | `PerkNumbersTest`                      |
| No page reads a whole table                                                                                                              | `PerksIndexTest`                       |
| The pages have all words in both languages, are axe clean and send what they should                                                      | `perks.test.tsx`                       |
