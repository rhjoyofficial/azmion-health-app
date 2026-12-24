# Plan: WP-14 Perks, tokens, loyalty, coupons, invites

- Change id: 0001-health-app-build, WP-14 (CR-04, CR-09; FR-PAY-12, FR-BNC-01 to 06)
- Status: **being written.** It holds the decisions, so that no thinking is lost. Finished: the reading, the model. Not done: the guard trial on a database (written, never run), and the sections named under "Still to write"
- Hangs on plan-WP-13 as it stood at 4da65ee6. **`plan/wp-13` has moved to 8304d4d5 (release rule, `EarningHolds`): not taken in yet; decision 6 must be read against it**
- "l." is a line number in the built code on `plan/wp-14` (4da65ee6); paths are under `apps/server`. 001700 = `database/migrations/2026_12_14_001700`, 001710 the same way
- Size M, two pull requests: **14a** price step, putting aside, everything that comes back, coupon pages (needs 13a and the pass of 13b). **14b** earning, loyalty, invites, gifts by hand, shop link and feed, token pages (real life needs `consults.ended_at` of WP-16; until then tested with factories)

## What others promise to WP-14 or expect from it

| Where | Sentence | Answer |
|---|---|---|
| plan-WP-13 l.223, l.730 | discounts go between the lines of `PriceLines`; extend P2 and P6 with 5100, 5105, 5130 and the token book; put aside like the wallet; "the fraction of a refund stands on the refund row" | 1 to 4. The last one is not followed: one row in `perk_returns` (5) |
| plan-WP-12 l.54 | coupons, tokens, tier on the price step | 14a |
| plan-WP-15 l.368 | no gift, point or discount for a review; no key in WP-14 may name one | test on the list of token sources |
| plan-WP-11 l.614, l.617 | coupons and free consult offers | 14a; a free consult is a coupon of 100 percent |
| plan-WP-09 l.349 | perk tiers, customer types, coupons, token value, loyalty pages; reuse `SettingEditor`, `SettingConfirmDialog` | 14a, 14b |
| plan-WP-05 l.65, l.95, l.260, l.363, l.367, l.377 | device rule, settings check, first to end is spent first, upper bound on earned tokens, a paid basket gives its coupon back, corrections make a new lot | 7, 2, 6, 5, 9 |
| plan-WP-03 l.28 | token accounts need the accountant | question to the accountant |
| plan-WP-16 | nothing | |

## Decisions

1. **Order of the price:** tier (the better of shop tier and loyalty tier while `loyalty.stack_with_perk` is off), coupon (percent of the list price, at most what is left), tokens (at most `tokens.max_redeem_bp` of what is left, rounded down, only the tokens needed), wallet, bank. Dues are never discounted and never paid with tokens. The bank takes no less than 10 taka: the wallet gives way first, then tokens, coupon, tier. A coupon that gives 0 is not used up.
2. **Put aside** when an attempt starts: the coupon use is a row in `coupon_redemptions`, tokens are rows in NEW `token_holds`, first to end first. No entry in any book until the bank confirms (C-22). Let go together with the wallet part. Tokens put aside in time may be spent after their last day; the job does not end a lot that is put aside. **Late money takes everything again under the rules of today, or nothing and all goes back** (S6, `basket_changed`).
3. **Two books that agree.** `tokens = taka x number of tokens of that basket`, always. Example: fee 500, our share 20 percent, tier 50, coupon 50, tokens 20 (2,400), wallet 30, card 350:
   - P2: debit 1100 350, 2220 30, 5100 50, 5105 50, 5130 20; credit 4110 500. Token book: T2000 2,400 to T3000. P3 unchanged (400)
   - half back (price 380): debit 2100 200, 4110 50; credit 2210 190, 5130 10, 5105 25, 5100 25; 1,200 tokens as a new lot
   - all back: debit 2100 400, 4110 100; credit 2210 350, 2200 30, 5100 50, 5105 50, 5130 20
4. **Who pays a discount:** we do (`payments.discount_borne_by` = `platform`); the doctor's share runs on the list price. With `shared` the share is worked out once on the price after discounts. With `pass_through` always we.
5. **What comes back** is one row in NEW `perk_returns`, written with the decision, not when the bank is done. It works for a basket that cost no money and has no refund row.
   - A rule works on the patient's own price: they pay price minus half up (price x share). Doctor's part, tokens, coupon and tier run on the list price with the same share, counted together, so splitting wins nothing.
   - By hand "as the rule" and "we alone" give back the same part of our discounts. When the last taka of the patient goes back, every discount goes back.
   - Cheaper doctor: money first, never more than was paid; then tokens; then our own discounts shrink. Dearer doctor: the difference of the list prices, no discount again.
   - Tokens come back as a new lot at the old number of tokens, good until the last day of the lots spent, at least 30 days (NEW `tokens.returned_min_days`). A coupon use is free again only when everything came back.
6. **Tokens, loyalty and the invite count only when the money is final** (NEW `perk_credits`, one row per basket): the consult was held, `payouts.earnings_hold_days` are over, no open debt, on card and wallet money that we kept. So nothing is ever taken back and no balance goes below zero. Not for a no-show, a cancel, a due or the difference of a pass. NEW ceiling `tokens.max_earn_bp` (1000), checked when a rule or the token value changes.
7. **Invites:** the friend types the code at sign-up (8 random characters). The inviter is paid once, after the friend's first counted consult whose kept money is worth at least the rewards. NEW `invite.max_rewards` (10) in NEW `invite.reward_window_days` (90). The inviter sees numbers only, never a name, a date or that a friend saw a doctor.
   - **The phone rule works only in the app.** The hash comes from the header `X-Device-Id` (`app/Modules/Foundation/SignIn/DeviceInfo.php` on origin/wp/11-r4-join, in `fromRequest`; its own comment says "never a proof"). A browser is not known to send it, so on the website the rule catches nobody.
8. **Coupons** are never tied to an illness, a speciality or a doctor; the code and name are checked against the names of specialities. Terms are frozen after the first use. Pages show counts; names only on the fraud page, with an access log. Token history shows amount and date, never the rule, doctor or speciality.
9. **Gifts by hand** (NEW `token_gifts`): only up, never to oneself or one's own side, a second person above NEW `tokens.gift_two_person` (24,000 = 200 taka) counted over 24 hours per receiver and per giver. Taking tokens away by hand is refused.
10. **Shop:** the link needs a code by SMS and a consent. Only after the code does the page say whether there is a shop customer, so nobody can test a number. The feed is hashed with a key of its own, signed, answered with 202 and nothing else. NEW signed feed of final shop orders (NEW `shop_purchases`); purchases of people who are not linked are not stored.
11. **Refused to build:** a running clock, "only today", "N more consults to the next step", push or SMS about tokens that end (one quiet line in the app, 30 days before), rewards for reviews, cancels or no-shows, coupons by illness.

## Holes in the built schema, read in the code

Read, **not yet proven on a database.** The trial that should prove them stands in `p14/guards.php`.

| # | Hole | Where | Repair in the draft |
|---|---|---|---|
| V1 | the same tokens can stand on two baskets | no table for it | `token_holds` |
| V2 | a lot that ends while the patient is at the bank makes the settle fail: the bank has the money, our books do not | 001710 l.449 to 453 | only a hold makes a lot shrink |
| V3 | a coupon cannot be taken off an open basket, and a paid basket never gives its use back | 001700 l.295 to 300, l.222 | `reversed_as`, one live use per basket |
| V4 | the terms of a used coupon can change | no guard on `coupons` | guard |
| V5 | tokens come back only after the bank has finished; never for a basket that cost no money | 001710 l.385 to 388; 000910 (refund above 0) | `perk_returns` |
| V6 | after a part refund nothing can be earned; no upper bound on a lot | 001710 l.354 | `perk_credits` |
| V7 | a gift by hand has no source | 001710 l.165 | `token_gifts` |
| V8 | the shop tier does not stand on the basket | 000900 | `checkouts.perk_tier_id` |
| V9 | an invite can count without any purchase | 001700 l.478 | the counted basket stands on the row |

## The model

`H:/WORK/AZMION/wp08-scratch/p14/make_model.py` makes `model.py` from the unchanged model of plan-WP-13; output in `model.txt`. New rules: **0 broken of 50,000 stories** (seeds 20261224 to 20261233, 5,000 each). Each of 18 old rules alone breaks in 2,500 stories, from 4 (`HELDEXP`) to 1,590 (`SHARE`). `FREE` broke 0 at first; it breaks since the largest share payable in tokens varies in the stories. Of the old rules of WP-13, `OVER` did not break in its 700 stories. It does not play: two transactions at once, more than one login, the cap on invites, gifts by hand, the shop feed.

## Questions for Joy (draft)

1. **One coupon per phone, also inside a family?** (a) yes, as spec RT-49 says; (b) no for coupons, yes for the invite reward. **Default: (b).** You said a family on one phone is not fraud, a second account needs a second phone number, and the website cannot see the phone.
2. **Which loyalty steps do we start with?** (a) none until you have real numbers, the page is ready; (b) the two sample steps: 2,000 taka in 90 days gives 3 percent (at most 100 taka), 5,000 gives 5 percent (at most 200). **Default: (a).**
3. **Who pays for tokens earned in the shop and spent here?** (a) the health app, and a report shows the sum per source; (b) the shop pays it back. **Default: (a).**

## Told to you (draft)

- Tokens arrive about a week after the consult, not at the payment.
- Whoever does not come, or cancels, earns nothing.
- Tier, coupon and tokens together can be more than our share of a fee; then we lose money on that consult. The coupon page shows the sum before saving.
- If we were at fault and the coupon has ended meanwhile, support can give tokens by hand.
- Tokens left in a deleted account end by their own clock; the person is told before.
- The perks home stays in the app (JQ-07). The website gets the price step, the code field at sign-up and the office pages.

## Where the documents disagree

| Point | One | Another | Followed |
|---|---|---|---|
| Phone rule | RT-49, setting `fraud.rewards_per_device_days`: "family or not" | FR-FND-12, owner: family on one phone is no fraud | question 1 |
| When tokens are earned | spec/04 FL-29 step 6: payment done | a refund would take back spent tokens | when the money is final (6) |
| Progress to the next tier; invite list "joined, purchased, rewarded" | spec/05 `/me/loyalty`, spec/06 PA-79, PA-81 | no pressure on sick people; privacy | not built (7, 11) |
| Where perks live | JQ-07: app only | CR-13: website first | see "Told to you" |
| `bionic_links` | person-data map l.145: WP-22 | spec: module M14 | WP-14 |
| Tokens back | built 001710: refund has succeeded | plan-WP-13: booked at the decision | at the decision (5) |
| Part of a refund | plan-WP-13 l.730: on the refund row | a basket without money has no such row | `perk_returns` |
| Base of a refund | spec/02 rule 5: the whole basket | plan-WP-13 decision 22 | plan-WP-13 |
| Tokens by hand | spec/05 l.352: both ways | nothing below zero by surprise | only up (9) |
| Shop purchases | FR-BNC-06 needs them | spec/05 has no route | new feed (10) |
| Coupon uses kept | person-data map l.107: perks, 5 years | spec: finance, 7 years | open |
| Erase | person-data map l.108, l.110: delete `invite_codes`, `loyalty_status` | the triggers and foreign keys refuse a delete | zero the numbers, new random code |

## Not checked

- The repairs and the way back on a database; the races.
- Whether open tokens must stand as a debt in the money books (account 2400), and tax on discounts: for the accountant. Whether rewards for health services are allowed: for the lawyer.
- Whether any page of the website sends `X-Device-Id`: only the word "fingerprint" was searched, in the server code and `resources/js`.

## Still to write

What stands today; tables, real queries and indexes, what breaks at 10 and 100 times; threat model; lock order (coupon, then lots by id, right after the baskets of plan-WP-13; `perk_credits` after its earning rows) with the races; routes with who may call them; files NEW and MODIFIED (the existing `PerksSchemaTest` and `TokenBookTest` change); groups with their own test database; proof; rollback; risks; CR-14 list; interfaces; gate.
