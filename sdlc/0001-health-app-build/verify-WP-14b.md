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
| The step follows the consults of the last `loyalty.window_days`, and goes at night when they are too old | `CountPerksTest` |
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

