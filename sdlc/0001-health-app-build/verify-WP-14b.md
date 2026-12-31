# Verify: WP-14b What a patient gets for it: tokens, steps and invites

- Reads `plan-WP-14.md` with its "Departures of WP-14b". The shop and the office pages for earning are 14c.
- **No real taka, no real invite and no real shop customer was used.** PHP ran on `dorodi_test_wp14b_a` and on GitHub on throwaway branches.
- Logs: `H:/WORK/AZMION/wp08-scratch/out/W14B-<name>.txt` and `out/try/<name>.log`.

## Open before real money

| What | Why it is open | Who closes it |
|---|---|---|
| The accounts of the token book | nobody has asked an accountant | the accountant |
| How much a taka earns, what an invite brings, ten invites in ninety days | guesses, so they are settings | finance, after the first months |
| Rules for one doctor, one kind or a day can be read but not written on a page | the office pages are 14c | 14c |
| Nothing deletes a waiting row after five years yet | the job of the retention is not built | the work package of the retention |
| The new Bangla | not read by a native reader | a person |

## What each rule is shown by

| The rule | Shown by |
|---|---|
| A finished consult earns tokens after `payouts.earnings_hold_days`, once, for the money we kept: not for old debts, not for what went back | `CountPerksTest`, `Wp14bSchemaTest`, `Wp14PerksRaceTest` (R7, R14) |
| It waits another day while a complaint is open or money is owed back; the patient reads only that something is on its way | `CountPerksTest` |
| The narrower rule wins, then the setting; never more than `tokens.max_earn_bp` | `CountPerksTest` |
| Tokens end after their last day, except what is put aside for a payment | `CountPerksTest`, `Wp14PerksRaceTest` (R3, R11) |
| **The book of the tokens stays right when a row of `perk_credits` is deleted after five years** (condition of the lead): the tokens are spent and end as all others, nobody earns twice, the invite stays paid | `CountPerksTest`, `PayInvitesTest` |
| The step follows the consults of the last `loyalty.window_days`, and goes at night when they are too old | `CountPerksTest`, `Wp14PerksRaceTest` (R18) |
| The inviter is paid on the first days of a month, for a friend whose consult was final before it and whose money is still here | `PayInvitesTest`, `Wp14bSchemaTest`, `Wp14PerksRaceTest` (R17) |
| At most so many invites for one inviter, one for a phone, never two people for each other, never the own code | `PayInvitesTest`, `Wp14bSchemaTest`, `Wp14PerksRaceTest` (R8, R10, R12) |
| The inviter sees one line for a month: no day, no name, no number of friends in it | `PayInvitesTest` |
| Invites off: no new code is taken, friends of before are still paid | `PayInvitesTest`, `TokenApiTest` |
| Balance and the first last day on the price step, without what another payment holds | `PayWithDiscountDoorsTest`, `pay-discount.test.tsx` |
| The answers for the app belong to one login; ten wrong codes stop the guessing | `TokenApiTest`, `PerkRoutesTest` |
| The copy of a person's data names no friend; a deletion leaves no step and no known code | `PerksDataTest` |
| A reset of the sample data clears the tokens of sample people and leaves those of real ones | `MoneySampleTest`, `Wp14SchemaTest` (down and up) |

## Red first

The new tests ran on the code of before (b28b29891): all 37 red, because the classes and the addresses do not exist there (404). The schema tests of WP-05 that made tokens and invites without a reason were red against the new guards and now give a reason.

## Runs

| Commit | Where | What | Result |
|---|---|---|---|
| c9b748b89 | GitHub, run 52894874181 (`w14b1`) | Perks, Payments, Accounts, Core, Sample, Foundation, Architecture, schema and races | 7869 passed, 19 failed, 15 skipped; page tests, lint and types green, static check with 2 errors |
| 18dd35307 | GitHub, run 52904028737 (`w14b2a`) | Perks, Payments, Sample, the four schema files, `Wp14PerksRaceTest`; page tests of paying and signing in; style, static check, lint, types | 2414 passed, 12 skipped; 304 page tests passed; all checks clean |
| 18dd35307 | GitHub, run 52904038244 (`w14b2b`) | Core, Accounts (with `ErasureTest`), Foundation, Architecture, `RouteCoverageTest` | 5477 passed, 3 skipped |
| 1a06cc083 (two races sharper, nothing else) | this PC (`earn2`) | the races of earning | 22 passed |
| af28adb03 (join-11 merged) | GitHub, run 52924721121 (`w14b3a`) | Perks, Payments; page tests of paying and signing in; style, static check, lint, types | 2046 passed, 12 skipped; all page tests and checks green |
| af28adb03 | GitHub, run 52924732147 (`w14b3b`) | the whole Schema folder with its races, `ErasureTest`, `LegalHoldTest`, `RateLimitTest`, `RecoveryCodeNoticeKeptTest`, `SampleDataTest`, Core/Settings, Services, Architecture | 6480 passed, 1 failed: `SpecColumnsTest` did not know the three new columns of `invite_redemptions`; they are named there since |

Not run for this package: the browser tests of the sign-up (`auth.browser.test.tsx`) and the test files of the other modules. The whole round on GitHub does both.

## What the first trial found

- The new races stood in January 2027, while the database asks its own clock: 15 of the 19 red ones. Once they ran at the real time they found two mistakes of ours:
  - the second of two workers that count one consult got an error of the database, and now finds nothing to do;
  - the second of two people who take the code of each other got an error of the server, and now gets the normal answer for a wrong code.
- A reset of the sample data would have failed for every sample person with tokens: the book is checked at the COMMIT, when the door for samples is shut again. It is now checked while the door is open.
- `014025` made its function without OR REPLACE, so a second `migrate:fresh` on one database stopped.

## Each lock taken out once

| Lock out | Race | What happened |
|---|---|---|
| the basket, in the counting | R14 | red |
| the basket, the booking and the waiting row, in the counting | R7 | red: refused by the guard of the database |
| the row of the step | R18 | red: 400 taka and one consult instead of 900 and two |
| the rows of one phone | R10 | red: refused by the guard |
| the basket, in the paying of invites | R14 and R17 | red |
| the token lot, at its end | R3 | red: refused by the guard |
| the normal answer for two who invite each other | R12 | red |
| the row of the invite code | R8 | **still green**: the baskets of the same friends keep two workers apart already. It stays as a second line and for the order of the locks |

In each case one of the two isolation levels turned red.
