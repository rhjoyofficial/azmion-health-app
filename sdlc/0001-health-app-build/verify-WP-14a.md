# Verify: WP-14a What a patient pays less: steps, codes and tokens

- Reads `plan-WP-14.md` with its "Departures of WP-14a". 14b (earning, loyalty by itself, invites, the shop) gets its own file.
- Everything was checked on the practice bank. **No real taka, no real code and no real shop customer was used.**
- PHP ran on test databases whose names begin with `dorodi_test_wp14a`, and on GitHub on throwaway branches.
- Logs: `H:/WORK/AZMION/wp08-scratch/out/W14A-<name>.txt` and `out/try/<name>.log`.

## Open before real money

| What | Why it is open | Who closes it |
|---|---|---|
| The book of the tokens stays right when a waiting row is deleted after five years | nothing deletes these rows yet, and no test shows it | 14b, with a test |
| The accounts 5100, 5105, 5130 and the token book | plan-WP-14, "Law and tax": nobody has asked an accountant | the accountant |
| When a doctor is shown in red (5 consults, half of the price, 30 days) | a guess, so it is a setting | finance, after the first months |
| Tokens reach a purse only by hand or by samples | the counting is 14b | 14b |
| The new Bangla | not read by a native reader | a person |
| Safari and Firefox | only Chromium was used | a person |

## What each rule is shown by

| The rule | Shown by |
|---|---|
| Step, then code, then tokens; tokens pay at most their part; the bank gets at least its smallest sum | `DiscountPriceTest` |
| The page, the app and the payment say the same sum; another sum than the one shown is asked for again | `PayWithDiscountDoorsTest`, `DiscountMoneyTest` |
| The doctor has the share of the list price; the discount is our cost | `DiscountMoneyTest`, `MoneyStoriesTest` (random stories with codes, steps and tokens) |
| What is put aside while the bank page is open is used by nobody else, and is free again when the try ends | `Wp14SchemaTest`, `DiscountMoneyTest`, `Wp14PerksRaceTest` (R1, R2, R5) |
| Money that comes late takes the code and the tokens again, or goes back whole | `DiscountMoneyTest`, `Wp14PerksRaceTest` (R6) |
| Money back brings the same part of each discount back, once; the code only when all of it comes back | `DiscountMoneyTest`, `Wp14SchemaTest`, `Wp14PerksRaceTest` (R4) |
| Nobody pays with a code or tokens at themselves, also with a second login on the same number | `DiscountPriceTest`, `Wp14SchemaTest` |
| Codes above the limit in 30 days, all of one person together, and every step that goes on or up, need a second person | `CouponOfficeTest`, `StepTermsTest`, `Wp14SchemaTest`, `Wp14PerksRaceTest` (R15, R16) |
| A yes covers only the cost it was given for | `CouponOfficeTest`, `Wp14SchemaTest`; red first |
| Ten wrong codes in ten minutes stop the codes of that login, never the payment; guesses at one moment are all counted | `CouponGuessTest`; the last part red first |
| The terms of a used code never change | `Wp14SchemaTest` |
| One finished consult that was paid with money gives one waiting row, also when two finish it at one moment | `ConsultCreditTest`, `Wp14CreditRaceTest` |
| Finance sees a doctor in red at a withdrawal; it decides nothing | `DoctorSignalTest` |
| The copy of a person's data, and how long tokens and used codes stay | `PerksDataTest`, `ConsultCreditTest`; the years red first |
| Who may call each route, and a 404 for a stranger | `PerkRoutesTest`, `PayWithDiscountDoorsTest` |
| Each new query uses its index | `PerksIndexTest`, `IndexUseTest` |
| Pages at 360 px with large text, both languages, Light and Night, every rule of axe | `perks.browser.test.tsx`, `looks.browser.test.tsx` |

## The runs of 31 December 2026

| Part | Commit | Result | Log |
|---|---|---|---|
| The tests alone, before the repairs | `f7fe4917b` | 9 red, 193 green. 7 for the holes that the code then closed, 2 a faulty scene of the new credit race | `w14ared` |
| Architecture, Core, Payments, Perks, Sample, routes | `577d0d1fc` | 3,554 passed, 12 skipped, none red | `w14agreen` |
| Pint and Larastan of the whole app | `577d0d1fc` | no error | `w14agreen` |
| Races R1, R2, R4, R5, R6, R15, R16, two real connections, both levels | `577d0d1fc` | 20 passed | `head-race` |
| The credit race, both levels | `5177e1dcf` | 2 passed | `head-race7` |
| Browser tests of the two office pages and the payment pages | committed as `b3564d9ac` | 60 passed | `browser` |
| Schema with all races, Accounts, Calls, Ui, Perks | `5177e1dcf` | 8,893 passed, 7 skipped, 7 red from two causes, repaired in `930fd1f9e` and `e2488be01` | `w14apart2` |
| Unit tests of the kit, the office pages and the payment pages | `5177e1dcf` | 4,652 passed, 2 red from one cause, repaired in `288146cf1` | `w14apart2` |
| Pint and Larastan of the whole app, again | `5177e1dcf` | no error | `w14apart2` |
| The repaired files, and the data rights of Core | `e2488be01` | 109 passed; the help lines 10 passed | `data-green` |

**What the runs found, all repaired:** 19 functions of the four migrations could not be made a second time, so `migrate:fresh` failed on a database that had them already; one Bangla word for a consult that we do not use; two codes switched on at one moment ended in an error of the database instead of asking a second person; the largest earning share had no help line in percent; a used code was kept five years and not seven, as the plan says; the reasons why rows stay at a deletion named no plan.

**Not run for this branch:** the whole PHP suite in one round, the journeys through the real website, the weights of the pages, the load test. The new tests of this package were written in one stretch with the first code; only the rules marked "red first" were seen red for their own reason before their code.
