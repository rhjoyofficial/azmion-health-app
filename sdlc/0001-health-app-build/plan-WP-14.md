# Plan: WP-14 Perks, tokens, loyalty, coupons, invites

- Change id: 0001-health-app-build, WP-14 (reads build-readiness.md l.104; requirements.md FR-PAY-12, FR-BNC-01 to 06, CR-04, CR-09; spec/01 to spec/09; plan-WP-03, 05, 09, 11, 12, 13, 15, 16; the repo CLAUDE.md)
- Status: DRAFT for review. The money rules were played by a model, the repairs tried on a database with a real way back (`H:/WORK/AZMION/wp08-scratch/p14/`)
- Hangs on plan-WP-13 as of 8304d4d5 (release rule, `EarningHolds`)
- Paths are under `apps/server` unless they say otherwise. "l." is a line number in the built code on `plan/wp-14`; the files named here are the same on origin/wp/11-r4-join f0a44c75. A migration is named by its number (001700 = `2026_12_14_001700`)
- Size M (build-readiness l.104), **two pull requests**, branches `wp/14a-price` and `wp/14b-rewards`, each cut from `main` after the one before is merged:
  - **14a, what a patient pays less:** tier, coupon and tokens on the price step, putting aside, everything that comes back, pages for coupons and tiers. Needs 13a and the pass of 13b
  - **14b, what a patient gets for it:** earning, loyalty, invites, gifts by hand, the link to the shop and its feed, pages for tokens

## What you get at the end (plain words)

- On the price step a patient sees the list price, their discount, a field for a code, and "use my tokens: 2,400 tokens = 20 taka". Then the sum.
- Whoever has a discount and gets money back also gets back their tokens and, when everything comes back, the use of their code.
- About a week after a consult that took place the tokens arrive. Nobody ever stands below zero.
- A friend who was invited comes, pays and is treated; then the inviter gets 6,000 tokens (50 taka), once.
- The office makes coupons and steps, sees what a coupon costs before saving it, and can give tokens as an apology, two people above 200 taka.
- A customer of the Bionic shop links the account and gets the shop's step. Nothing about health ever goes to the shop.
- **No real taka moves in this package,** as in WP-13.

### Not in WP-14, and who builds it

| What | Who |
|---|---|
| The perks home, token history and invite page in the app | WP-31 (the API for them is here) |
| Packages and plans as a discount | WP-22. The place before the tier is kept |
| Fraud page with names, device scan | WP-25. We leave the rows |
| Reports and exports | WP-24. The sums are here |
| Deleting after 7 years | WP-26 |

## What others promise to WP-14 or expect from it

| Where | Sentence | Answer |
|---|---|---|
| plan-WP-13 l.223, l.730 | discounts go between the lines of `PriceLines`; extend P2 and P6 with 5100, 5105, 5130 and the token book; put aside like the wallet; "the fraction of a refund stands on the refund row" | 1 to 4. The last one is not followed: one row in `perk_returns` (5) |
| plan-WP-12 l.54 | coupons, tokens, tier on the price step | 14a |
| plan-WP-15 l.403 (origin/plan/wp-15 17bea0aa) | no gift, point or discount for a review; no key in WP-14 may name one | test on the list of token sources |
| plan-WP-11 l.614, l.617 | coupons and free consult offers | 14a; a free consult is a coupon of 100 percent |
| plan-WP-09 l.349 | perk tiers, customer types, coupons, token value, loyalty pages; reuse `SettingEditor`, `SettingConfirmDialog` | 14a, 14b |
| plan-WP-05 l.65, l.95, l.260, l.363, l.367, l.377 | device rule, settings check, first to end is spent first, upper bound on earned tokens, a paid basket gives its coupon back, corrections make a new lot | 7, 2, 6, 5, 9 |
| plan-WP-03 l.28 | token accounts need the accountant | question to the accountant |
| plan-WP-16 | nothing | |

## What stands today (read in the code)

- **Tables with their guards** (001700, 001710): `perk_tiers`, `customer_types`, `bionic_customers`, `bionic_links`, `coupons`, `coupon_redemptions`, `invite_codes`, `invite_redemptions`, `token_earn_rules`, `token_lots`, `loyalty_tiers`, `loyalty_status`. Plain models in `app/Modules/Perks/Models`. **No Action, no route, no page, no job.**
- **The token book** is kept by the database: the lots of a login hold exactly its `T2000` balance (001710 l.184), a paid basket has one redeem of `tokens_spent` (l.209), an ending takes exactly what was left (l.254).
- **The basket** has the columns for every discount and `tokens_spent = token_discount_taka x tokens_per_taka_snapshot` (000900). A loyalty tier is pinned and checked (001900 l.83 to 131).
- **Accounts** 5100, 5105, 5130 and T1000 to T3100 are there (`app/Core/Ledger/ChartOfAccounts.php`).
- **Settings:** `database/data/settings-catalogue.php` l.1486 ff (`tokens.*`, `invite.*`, `perks.enabled`, `loyalty.*`) and l.1067. **Rights:** `database/data/permission-matrix.php`, `perks.*` and `payments.balances.adjust`. Sample tiers and one earn rule in `database/sample/CatalogueSample.php` l.39 ff.

### Holes in what is built, each one seen on a database

| # | What happens today | Where | Repair |
|---|---|---|---|
| V1 | the same tokens can stand on two baskets at the bank | no table for it | NEW `token_holds` |
| V2 | a lot that ends while the patient is at the bank makes the settle fail: the bank has the money, our books do not | 001710 l.449 | only a hold makes a lot shrink; a held lot does not end |
| V3 | a code cannot be taken off an open basket, and a paid basket never gives its use back | 001700 l.295, l.222 | `reversed_as` (`let_go`, `returned`), one live use per basket |
| V4 | a used coupon of 400 taka can be turned into 100 percent | no guard on `coupons` | terms frozen after the first use |
| V5 | tokens come back only after the bank has finished, and never for a consult that cost no money | 001710 l.385; refunds need more than 0 taka | NEW `perk_returns` |
| V6 | after a part refund nothing can be earned; 500 taka may earn 10,000,000 tokens | 001710 l.354 | NEW `perk_credits` |
| V7 | a gift by hand has no source | 001710 l.165 | NEW `token_gifts` |
| V8 | a shop discount does not say which tier | 000900 | `checkouts.perk_tier_id` |
| V9 | an invite counts without any purchase | 001700 l.478 | the counted basket stands on the row |

## Database first

The rule of this chapter: the page and the Action are polite, the database is strict. Whatever a program forgets, two baskets never share a token, and nothing comes back twice.

### What is added (5 migrations, sorted after those of WP-13)

| Migration | Holds |
|---|---|
| `2026_12_25_014000` price side (14a) | `token_holds`, the new rule for lots, `reversed_as`, the coupon guards, `coupons_terms_guard`, `checkouts.perk_tier_id` with its guard |
| `2026_12_25_014005` what comes back (14a) | `perk_returns`; `refunds.coupon_released_taka` and `token_released_taka` stay 0 by a CHECK; the two old refund triggers go |
| `2026_12_25_014010` what counts (14b) | `perk_credits`; the cause of a lot asks them; `invite_redemptions.qualified_checkout_id`; index for the device rule |
| `2026_12_25_014015` gifts (14b) | `token_gifts`, lot source `hand`, entry kind `token_gift` |
| `2026_12_25_014020` shop (14b) | `shop_purchases` (`shop_order_ref` UNIQUE, link, amount above 0, `final_at`, `state`), `bionic_feeds` (UNIQUE feed number against a second play), code purpose `bionic_link` as 011090 did for doctors |

014000 writes the cause of a lot without gifts and credits, because those tables come with 14b; 014010 and 014015 write the same function again. The draft of the first four stands, as one piece, in `p14/repair.sql`, their way back in `p14/down.sql`. The fifth has only plain tables and was not tried.

### The rules that the database holds

| Table | Rule |
|---|---|
| `token_holds` | the lot is the payer's and has not ended; live holds together never above what the lot has; closed once, as `spent` or `let_go`; at commit a basket at the bank holds exactly `tokens_spent`, a settled one has spent exactly that, every other one holds nothing |
| `token_lots` | shrinks only by a hold that is spent in the same transaction, also after its last day; does not end while a part is held |
| `coupon_redemptions` | at commit: at the bank and settled = the coupon discount of the basket; open, ended or cancelled = no live use. `returned` only when all of the coupon discount came back |
| `perk_returns` | only added; one row per basket, kind and cause; never more back than the basket's own tier, coupon and tokens; tokens = taka x the number on the basket; exactly one lot with that amount |
| `perk_credits` | one per basket, of its payer; counted once, after `ready_at`, at most the money that is still here; tokens between 0 and `most_tokens`; the lot has the same number |
| `token_gifts` | never to the asker or the decider; a second person where needed; decided once; given = one lot |
| `invite_redemptions` | counts only with a counted basket of the invited person with money above 0; that basket once |

### Every real query and its index

| # | Question | Index |
|---|---|---|
| Q1 | is this code there | `coupons_code_unique` |
| Q2 | how often used, how often by this login | `coupon_redemptions_coupon_user_index` |
| Q3 | open lots of a login, first to end first | `token_lots_fifo_index` |
| Q4 | what is put aside of a lot | NEW `token_holds_live_lot_index` |
| Q5 | lots whose last day is over | NEW `token_lots_due_index` (expires_at) WHERE remaining > 0. The built index begins with the user and cannot serve this |
| Q6 | baskets whose money may be final now | NEW `perk_credits_due_index` (ready_at) WHERE waiting |
| Q7 | spend and consults of a login in the window | NEW `perk_credits_user_window_index` with `base_taka` inside |
| Q8 | what came back for a basket | `perk_returns_cause_unique` |
| Q9 | gifts of 24 hours, per receiver and per giver | NEW `token_gifts_user_index`, `token_gifts_asked_by_index` |
| Q10 | rewards of an inviter in the window | `invite_redemptions_invite_code_id_index` |
| Q11 | one reward per phone in the window | NEW `invite_redemptions_device_index` |
| Q12 | token history of a login | `journal_lines_account_entry_index` |
| Q13 | issued, spent, ended, open | `ledger_balances`, four rows |

### What breaks as we grow

Measured on made-up rows in the trial. Small tables were read whole, so these times show the shape only.

| Size | What happens | What we do |
|---|---|---|
| today | a coupon with 1,000 uses is counted in 0.3 ms, a balance of 1,000 lines in 0.2 ms | nothing |
| 10x | one coupon with 10,000 uses: 2.1 ms, counted while its row is locked, so its payments queue one behind the other | fine; the start of a payment is short and calls no bank inside |
| 100x | one coupon with 100,000 uses: 18.9 ms under the lock, so about 50 starts a second is the ceiling for that one code | a counter on the coupon row, kept by the same guard. Not built now |
| 100x | the job that ends lots, 200,000 open lots | the new index finds them at once; 500 at a time |
| 100x | `perk_credits` and `coupon_redemptions` grow with the consults | every list is per person or per coupon with a cursor; no partitions before a hundred million rows |

The other hot row is the `T2000` balance of one login: only that person waits for it. The four sums of the token book are touched by every token entry, at commit, for a moment.

## Decisions

### The price and the money

1. **Order of the price:** tier (the better of shop tier and loyalty tier while `loyalty.stack_with_perk` is off), coupon (percent of the list price, at most what is left), tokens (at most `tokens.max_redeem_bp` of what is left, rounded down, only the tokens needed), wallet, bank. Dues are never discounted and never paid with tokens. The bank takes no less than 10 taka: the wallet gives way first, then tokens, coupon, tier. A coupon that gives 0 is not used up.
2. **Put aside** when an attempt starts: the coupon use is a row in `coupon_redemptions`, tokens are rows in NEW `token_holds`, first to end first. No entry in any book until the bank confirms (C-22). Let go together with the wallet part. Tokens put aside in time may be spent after their last day; the job does not end a lot that is put aside. **Late money takes everything again under the rules of today, or nothing and all goes back** (S6, `basket_changed`).
   - A lot shrinks only through a hold. The number of tokens for one taka is written on the basket when they are put aside, so a new token value never touches a payment that is under way.
   - `StartPayment` does it in its first step, `LetGoOfBasket` and `SettlePayment` do the rest; no new way in or out of a basket.
3. **Two books that agree.** `tokens = taka x number of tokens of that basket`, always. Example: fee 500, our share 20 percent, tier 50, coupon 50, tokens 20 (2,400), wallet 30, card 350:
   - P2: debit 1100 350, 2220 30, 5100 50, 5105 50, 5130 20; credit 4110 500. Token book: T2000 2,400 to T3000. P3 unchanged (400)
   - half back (price 380): debit 2100 200, 4110 50; credit 2210 190, 5130 10, 5105 25, 5100 25; 1,200 tokens as a new lot
   - all back: debit 2100 400, 4110 100; credit 2210 350, 2200 30, 5100 50, 5105 50, 5130 20
   - our line in every way back is the rest, as in plan-WP-13 decision 17: from `4110` what this booking leaves to us, then from `5150`. Example with rounding: 95 of 380 by hand as the rule: debit 2100 100, 4110 26; credit 2210 95, 5130 5, 5105 13, 5100 13
   - a consult that costs the patient nothing (coupon 300, tokens 200): debit 5105 300, 5130 200; credit 4110 500; the basket ends as `free`
   - `Postings` stays the only writer; the money entry and the token entry stand in one transaction
4. **Who pays a discount:** we do (`payments.discount_borne_by` = `platform`); the doctor's share runs on the list price. With `shared` the share is worked out once on the price after discounts. With `pass_through` always we.
5. **What comes back** is one row in NEW `perk_returns`, written with the decision, not when the bank is done. It works for a basket that cost no money and has no refund row.
   - A rule works on the patient's own price: they pay price minus half up (price x share). Doctor's part, tokens, coupon and tier run on the list price with the same share, counted together, so splitting wins nothing.
   - By hand "as the rule" and "we alone" give back the same part of our discounts. When the last taka of the patient goes back, every discount goes back.
   - Cheaper doctor: money first, never more than was paid; then tokens; then our own discounts shrink. Dearer doctor: the difference of the list prices, no discount again.
   - Tokens come back as a new lot at the old number of tokens, good until the last day of the lots spent, at least 30 days (NEW `tokens.returned_min_days`). A coupon use is free again only when everything came back.

### Earning

6. **Tokens, loyalty and the invite count only when the money is final** (NEW `perk_credits`, one row per basket). It is the sentence of plan-WP-13 decision 37, without its two lines about people who did not come: the consult has `ended_at` and a `service_outcome` that is not empty; 7 days (`payouts.earnings_hold_days`); no debt open; `EarningHolds::of(bookingId)` is empty. It counts card and wallet money that we kept, without dues. So nothing is ever taken back and no balance goes below zero. Not for a no-show, a cancel, a due or the difference of a pass. NEW ceiling `tokens.max_earn_bp` (1000), checked when a rule or the token value changes and once more for each credit.
   - The first rule that fits wins (highest `priority`, then the narrower one), else `tokens.default_earn_per_taka`. 500 taka give 500 tokens = 4 taka.
   - An instant consult has no earning row of a doctor, so we ask the booking, never `doctor_earnings`.
   - `CountPerksJob` runs every hour. A row that is not ready is asked again the next day; a consult that was not held is `dropped`.
   - A refund by hand after the counting takes no tokens back: the loss is small and known (at most a tenth of the money given back, and an invite reward that was paid stays).
   - A complaint that is open holds the tokens too. The page then says only "still waiting", never why, because the payer may be another person than the patient.
   - **Loyalty** adds up the counted rows of `loyalty.window_days` per paying login, every night and after each count. A tier is asked when the price is made and stands on the basket.
7. **Invites:** the friend types the code at sign-up (8 random characters). The inviter is paid once, after the friend's first counted consult whose kept money is worth at least the rewards. NEW `invite.max_rewards` (10) in NEW `invite.reward_window_days` (90). The inviter sees numbers only, never a name, a date or that a friend saw a doctor. The friend is told on the page: "your friend gets a reward later; they do not see what you do here".
   - A code may be given until the login has its first basket. A wrong code never stops the sign-up.
   - The reward is paid in the transaction that counts the friend's consult.
   - **The phone rule works only in the app.** The hash comes from the header `X-Device-Id` (`app/Modules/Foundation/SignIn/DeviceInfo.php` on origin/wp/11-r4-join, in `fromRequest`; its own comment says "never a proof"). The website never sends it: the server reads it, and `resources/js` does not contain that name, so on the website the rule catches nobody. Question 1 is about coupons only; the invite reward stays at one per phone in `fraud.rewards_per_device_days`, and the second one is simply not paid, without a fraud mark.

### Rules for the office

8. **Coupons** are never tied to an illness, a speciality or a doctor; the code and name are checked against the names of specialities. Terms are frozen after the first use. Pages show counts; names only on the fraud page, with an access log. Token history shows amount and date, never the rule, doctor or speciality. The receipt says "discount", not the code.
   - A code of ours has 8 random characters or a word of 6 or more. Wrong, ended and switched off give the same answer, and NEW limiter `coupon_check` allows 10 tries in 10 minutes per login and per address.
   - The page shows before saving what the coupon costs us on a consult of 500 taka together with the best tier and the largest share in tokens, in red when it is more than our share.
   - An earn rule may name a doctor or a speciality (the owner asked for it, CR-09). The patient never reads its name.
9. **Gifts by hand** (NEW `token_gifts`): only up, never to oneself or one's own side, a second person above NEW `tokens.gift_two_person` (24,000 = 200 taka) counted over 24 hours per receiver and per giver. Taking tokens away by hand is refused. Right: `payments.balances.adjust` (finance), PIN, a reason of 10 characters or more, a notice to the patient.
   - **A new token value** changes what every open token is worth (AS-05). The dialog shows the old and the new sum; making tokens worth less needs a second person.
10. **Shop:** the link needs a code by SMS and a consent. Only after the code does the page say whether there is a shop customer, so nobody can test a number. The feed is hashed with a key of its own, signed, answered with 202 and nothing else. NEW signed feed of final shop orders (NEW `shop_purchases`); purchases of people who are not linked are not stored.
    - A shop tier may change its percent. The basket keeps its own sum and the tier it came from.
    - The shop is off or silent: the last known tier counts for 30 days, then none; the price page never waits for the shop.
11. **Refused to build:** a running clock, "only today", "N more consults to the next step", push or SMS about tokens that end (one quiet line in the app, 30 days before), rewards for reviews, cancels or no-shows, coupons by illness.

## The model: played before a line of code

`p14/make_model.py` makes `model.py` out of the unchanged model of plan-WP-13 (exact replacements; a text that is not found stops it). It adds tiers, four coupons, token lots with a last day, a token value that changes, an invite, consults that count. After every step the two books are compared: the taka of discounts that still stand on 5130, 5105 and 5100, and the tokens that are gone for good.

- **New rules: 0 broken of 50,000 stories** (seeds 20261224 to 20261233, 5,000 each, about a minute).
- **Each of 18 old rules alone breaks** (2,500 stories). Those that teach most:

| Old rule | Broken | What went wrong |
|---|---|---|
| tokens are earned at the payment (`EARN`) | 129 | the refund wants tokens that are spent: the patient stands at minus 360 |
| nothing is put aside (`ATPAY`) | 133 | the money is here, the code or the tokens are gone |
| tokens end by the clock, at the bank too (`LOTEXP`) | 24 | the money is here, the books refuse it |
| tokens come back when the bank is done (`BANKDONE`) | 191 | the two books disagree for days |
| no refund row, no tokens (`FREE`) | 66 | 4,800 tokens never come back |
| a rule works on the list price (`LISTBASE`) | 402 | half of 290 should come back, only 124 did |
| the difference of a pass is the list difference (`PASSMONEY`) | 222 | more goes back than was paid |
| tokens come back at the value of today (`LIVERATE`) | 89 | 10,400 tokens out of nothing |
| the use of a code is free again after a part refund (`COUPONBACK`) | 464 | one use, two discounts |
| each part refund is rounded alone (`ROUND`) | 6 | 2 taka stay with us for ever |
| the invite is paid at the first payment (`INVITE`) | 1,072 | friends who cancel |

- `FREE` broke 0 stories at first, because no story had a consult that was covered in full. It breaks since the largest share in tokens varies. `cover.py` counts that the stories really use each thing.
- **It does not play:** two transactions at once (that is what the races on the database are for), more than one login, the cap on invites, gifts by hand, the shop, packages.

## The trial on a database

Own database `dorodi_test_p14`, PostgreSQL 18, 102 built migrations, then the draft repairs of plan-WP-13, then ours, each as a real migration. Real commits. Output: `p14/trial2.txt`.

- **The built schema, 12 cases, all as expected.** Six honest things are refused (the free consult whose tokens cannot come back, tokens that end at the bank, a code that cannot be taken off, a part refund that earns nothing). Five holes are open: the same 2,400 tokens on two baskets; 500 taka earn tokens worth 83,333 taka; a used coupon of 400 taka becomes 100 percent; a shop discount with no tier; an invite without a purchase.
- **With the repairs, 73 cases, all as expected.** 65 single cases: what is honest goes through, what is not is refused with the words of the guard that should refuse it. 8 races: R1 to R4 below, each at both isolation levels; the second one really waited, then was refused.
- **The way back.** With rows of the new kind it refuses and says how many ("8 token holds; 7 perk returns; ..."), and takes nothing away. With ordinary rows it goes back; 7,814 objects of the schema were compared with the schema before, 0 differ. Up a second time works. A waiting gift alone and a shop tier alone each stop it.
- **What the trial found in our own draft:** the question before the way back used a name twice and died, so nobody could have gone back. The first run also said "exit 0" while no case had run; now the number of parts that ended clean is counted.

## Threat model

| # | Somebody | What stops them | Proof |
|---|---|---|---|
| T1 | tries codes until one works | `coupon_check`; one answer for wrong, ended and off; random codes | `CouponGuessTest` |
| T2 | uses the last use of a code on two phones, or the same tokens in two baskets | guards with a written row | races R1, R2 |
| T3 | pays with tokens, cancels, keeps both | tokens back only through `perk_returns`, never above what was spent | model, schema test |
| T4 | splits refunds to win by rounding | counted together | model `ROUND` |
| T5 | invites own second numbers | a real consult that was held and paid, 7 days, worth at least the reward; 10 rewards in 90 days; in the app one per phone | `InviteCheatTest` |
| T6 | an invited friend pays and cancels | does not count | `CountPerksTest` |
| T7 | earns on a consult, then complains and gets the money | the open complaint holds the credit; after counting the loss is at most a tenth of that money | `CountPerksTest` |
| T8 | staff give tokens to themselves or their family | the database refuses the asker and the decider as receiver; `PersonAccess` for the family; second person over 24 hours per giver | `TokenGiftTest`, schema test |
| T9 | staff make a code of 100 percent for friends | only the admin right, PIN, audit row, `max_uses` must be set above 50 percent; finance reads every coupon with its cost | `CouponOfficeTest` |
| T10 | staff make tokens worth ten times more | PIN, old and new sum, ceiling `tokens.max_earn_bp`, audit; worth less: second person | `TokenValueTest` |
| T11 | reads an illness out of a coupon, a rule or a list of users | no coupon by illness; names of specialities refused; rule names are never sent to a patient; lists show counts | `PerksPrivacyTest` |
| T12 | learns that a friend sees a doctor | numbers only, a week late | `PerksPrivacyTest` |
| T13 | asks the link page whether a number is a shop customer | the answer comes after the code by SMS | `BionicLinkTest` |
| T14 | sends a false shop feed, or an old one again | HMAC over the body and the time, 5 minutes, feed number UNIQUE, 1 MB, own key, own limiter | `ShopFeedTest` |
| T15 | asks our side for health data as the shop | there is no answer with a body; an architecture test looks at the two routes | `PerksPrivacyTest` |
| T16 | opens the tokens or baskets of somebody else | own login only, 404; a caregiver spends their own tokens, never the patient's | `PerksIdorTest` |
| T17 | is pushed to buy more care | decision 11; a test on the words | `NoPressureTest` |

## Lock order

The order of plan-WP-13 stays. Ours goes between its numbers:

- **9b** the coupon row, **9c** token lots by id with their holds: after the baskets (9), before the dues (10). The guard of a coupon use writes coupon, then basket: no circle, because our code holds the basket already. An architecture test looks for a coupon use or a hold written without its basket.
- **13b** `perk_credits`, **13c** `invite_redemptions`, **13d** `loyalty_status`, **13e** `token_gifts`: after the earning rows, before the ledger (15). Lots of two people are written in the order of their user ids.
- At commit the check of the token book writes the `T2000` row of the login: always last.

| Write | Rows |
|---|---|
| `StartPayment` | as in plan-WP-13, plus 9b, 9c |
| `SettlePayment`, `LetGoOfBasket` | plus 9b, 9c. Late money: the same rows are asked again before S6 is judged |
| `SettleBookingDebts`, refund by hand, `PassMoney::credit` | plus 9b when a use comes back; `perk_returns` with its lot |
| count a basket | 5, 9, 13b, 13c, 15 |
| end lots | 9c, 15; one transaction per 100 lots |
| gift | 2 (receiver, then giver, by id: the sums of 24 hours are read under them), 13e, 15 |
| shop feed | link, purchase, 15 |

| # | Race (two connections, READ COMMITTED and REPEATABLE READ) | What must be true |
|---|---|---|
| R1 | one coupon, one use left, two phones | one gets it (tried) |
| R2 | the same tokens in two baskets | one gets them (tried) |
| R3 | a lot ends while a basket takes it | held, or ended; never both (tried) |
| R4 | two people give back the same discount | never above it (tried) |
| R5 | the bank confirms while the time runs out | spent once or let go once |
| R6 | late money against somebody who takes the last use | paid with it, or all money back |
| R7 | two workers count one basket | one lot, one reward |
| R8 | two friends of one inviter count at the tenth reward | ten, not eleven |
| R9 | the token value changes while a payment starts | the basket has one number |
| R10 | two gifts for one receiver just below the sum | the second one waits for a second person |

## Routes: who may call each one (deny by default)

**Patient, web (14a).** Middleware and P as in plan-WP-13. Discounts are fields of the pay step, not pages.

| Route | Right | Input | Limiter |
|---|---|---|---|
| GET P`/bookings/{booking}/pay` MODIFIED | `payments.checkout.pay` | shows tier, own tokens, wallet | `api` |
| POST P`/bookings/{booking}/pay/quote` | the same and `perks.rewards.use` | code, tokens yes or no, wallet; writes nothing | `coupon_check` when a code is in it, else `api` |
| POST P`/bookings/{booking}/pay` MODIFIED | the same | the same, and the total that was shown | `booking_write` |
| GET, POST `/app/sign-up/details` MODIFIED (14b) | guest with a ticket | `invite_code`, may be empty | as today |

**API `/api/v1`** (names of spec/05 l.522 ff, same Actions; own login only): POST `/coupons/validate`; GET `/me/perks`, `/me/reward-tokens/ledger` (cursor), `/me/loyalty` (step and discount, **no progress**), `/me/invite-code` (code and two numbers); POST `/invites/redeem` (until the first basket); POST and DELETE `/me/bionic-link` (`perks.bionic_link.create`; code by SMS, consent).

**Shop:** POST `/integrations/bionic/tier-feed`, NEW POST `/integrations/bionic/purchases`: signed, no session, limiter `webhooks`, 202 without a body.

**Office, web only:**

| Route | Right | PIN |
|---|---|---|
| GET, POST, PATCH `/admin/perks/coupons` | `perks.settings.manage` (finance reads) | yes |
| GET, POST, PATCH `/admin/perks/tiers` (shop tiers, customer types), `/admin/perks/loyalty` | same | yes |
| GET, POST, PATCH `/admin/perks/earn-rules`; GET `/admin/perks/tokens` (sums per source; value through the settings page) | same | yes |
| GET `/admin/perks/invites` (numbers) | same | |
| GET `/admin/perks/links`; POST `/{link}/end` (reason) | same | yes |
| GET, POST `/admin/money/token-gifts`; POST `/{gift}/give`, `/refuse` | `payments.balances.adjust` | yes |

Every id has `whereUuid`; every list a cursor. The office pages cannot be opened by a doctor, a health worker or a partner (matrix; one test per role).

## Files that change (all NEW unless marked)

- `database/migrations/2026_12_25_014000` to `014020`
- `app/Modules/Perks/`
  - `Support/{Discounts,TokenPurse,CouponDesk,PerkReturns,EarnRuleFinder,TokenAmount}.php`; `Models/*` MODIFIED, NEW `TokenHold`, `PerkReturn`, `PerkCredit`, `TokenGift`, `ShopPurchase`
  - `Actions/{CountPerks,EndLots,RecountLoyalty,RedeemInvite,GiveTokens,DecideGift,SaveCoupon,SaveTier,SaveLoyaltyTier,SaveEarnRule,LinkShop,EndShopLink,TakeTierFeed,TakePurchaseFeed}.php`
  - `Jobs/{CountPerksJob,EndLotsJob,RecountLoyaltyJob}.php`; `Http/*`, `Policies/*`, `routes/{web,admin,api,integrations}.php`, `DataRights/PerksSection.php`, `README.md` MODIFIED
- `app/Modules/Payments/`: `Contracts/Discounts.php` (`quote`, `putAside`, `letGo`, `spend`, `giveBack`) with an empty default, bound by Perks, so Payments never names Perks. MODIFIED: `Support/{PriceLines,Postings,RefundParts}.php`, `Actions/Checkout/{QuoteCheckout,StartPayment,SettlePayment,LetGoOfBasket}.php`, `Actions/Refunds/{SettleBookingDebts,RefundByHand}.php`, `Support/PassMoneyDesk.php`, `Jobs/{SweepMoneyJob,NightlyCompareJob}.php`
- `app/Modules/Accounts/`: `Contracts/InviteDoor.php` with an empty default; MODIFIED `Actions/RegisterPatient.php`, `Http/Requests/SignUpDetailsRequest.php`, `Http/Controllers/Web/SignUpController.php`
- `app/Core/Ledger/EntryKind.php` MODIFIED (`token_gift`); `app/Core/Http/RateLimits.php` and its shape MODIFIED (`coupon_check`)
- `resources/js/kit/money/{discount-lines,token-slider,code-field}.tsx`; `pages/patient/payments/pay.tsx` MODIFIED; `pages/patient/auth/sign-up-details.tsx` MODIFIED; `pages/admin/perks/*.tsx`, `pages/admin/money/token-gifts.tsx`; words `lang/json/{perks,perks_admin,perks_errors}/{bn,en}.json`
- MODIFIED shared lists: settings (seven new), person-data map (`bionic_links`, `coupon_redemptions`, `invite_codes`, `loyalty_status`, the new tables), notices, `routes/console.php`, menus, architecture rows, `database/sample/PerksSample.php`

**New settings:** `tokens.returned_min_days` 30, `tokens.max_earn_bp` 1000, `tokens.gift_two_person` 24000, `tokens.end_note_days` 30, `invite.max_rewards` 10, `invite.reward_window_days` 90, `coupons.one_per_phone` off (question 1).

### Shared files and their one owner

| File | Owner | When |
|---|---|---|
| Migrations, models, factories, `Discounts` contract, `PriceLines`, `Postings`, `RefundParts`, the five checkout and refund Actions, `TokenPurse`, `PerkReturns` | lead | step 1 of 14a |
| `CountPerks`, cause of a lot, `InviteDoor`, `RegisterPatient` | lead | step 1 of 14b |
| Routes with empty controllers, types, settings, rights, words for errors, menus, console | lead | step 1 of each part |
| Each other file | the one group below | step 2 |
| Person-data map, `PerksSection`, `PerksSample` | last group of each part | last |

## Order of work

**0. Before anything.** Joy's "accept plan"; 13a and 13b on `main` for 14a; the accountant has the questions. Read plan-WP-13 again as it was built.

**1. 14a, lead alone:** 014000 and 014005, each hole red first; put aside, settle, let go, give back; the entries of decision 3; `MoneyStoriesTest` of WP-13 with discounts; R1 to R6. After this a consult can be paid with a code and tokens and paid back, without a page.

**2. 14a, side by side:**

| Group | Builds | Files it owns | Test database |
|---|---|---|---|
| A `price-step` | quote, pay step, code field, tokens | `Http` for patients, `pages/patient/payments/pay.tsx`, `kit/money/{discount-lines,token-slider,code-field}` | `dorodi_test_wp14a_a` |
| B `coupon-office` | coupons and tiers with their cost | `Actions/{SaveCoupon,SaveTier,SaveLoyaltyTier}`, `pages/admin/perks/{coupons,tiers,loyalty}` | `dorodi_test_wp14a_b` |
| C `rights-sample-a` (after A, B) | data rights, sample, nightly sums | `DataRights`, `PerksSample`, the lines in `NightlyCompareJob` | `dorodi_test_wp14a_c` |

**3.** Stitching, verify, pull request (lead): pay with each discount and with all; fail and pay again; late; half back; all back; free consult; dearer and cheaper doctor.

**4. 14b, lead alone:** 014010 to 014020, `CountPerks` with factories for the end of a consult, R7 to R10.

**5. 14b, side by side:**

| Group | Builds | Files it owns | Test database |
|---|---|---|---|
| D `earn-loyalty` | rules, value, ending, loyalty, token page | `Actions/{EndLots,RecountLoyalty,SaveEarnRule}`, their jobs, `pages/admin/perks/{tokens,earn-rules}` | `dorodi_test_wp14b_d` |
| E `invite-gift` | code, sign-up field, numbers, gifts | `Actions/{RedeemInvite,GiveTokens,DecideGift}`, `pages/admin/perks/invites`, `pages/admin/money/token-gifts` | `dorodi_test_wp14b_e` |
| F `shop` | link, two feeds | `Actions/{LinkShop,EndShopLink,TakeTierFeed,TakePurchaseFeed}`, `routes/integrations.php`, `pages/admin/perks/links` | `dorodi_test_wp14b_f` |
| G `api-rights-sample` (after D to F) | API answers, data rights, sample | `Http` for the API, `DataRights`, `PerksSample` | `dorodi_test_wp14b_g` |

**6.** Stitching, verify, pull request (lead). Rules for every group: as in plan-WP-12.

## Proof

`PHP <files>` = `php artisan test <files>` in the Docker image on the builder's own database, through `slot.sh light`.

| Check | Command |
|---|---|
| V1 to V9 red on the old schema, green after; one bad and one good row per rule; up, down, up with rows | `PHP tests/Feature/Schema/Wp14SchemaTest.php` |
| R1 to R10, both levels, both orders | `PHP tests/Feature/Schema/Concurrency/Wp14PerksRaceTest.php` |
| Every example of decision 3: accounts, sums, both books; second call refused | `PHP tests/Feature/Perks/DiscountPostingsTest.php` |
| Random stories with discounts; after each step `5130` in taka and the tokens gone for good agree, basket by basket | `PHP tests/Feature/Payments/MoneyStoriesTest.php` |
| By name: the last day at the bank; free consult and all back; half, then by hand; three thirds; cheaper doctor below the discounts; late after the last use is gone; new token value between paying and paying back | `PHP tests/Feature/Perks/NamedCasesTest.php` |
| Counting: held, not held, no outcome, open debt, open complaint, part refund, instant | `PHP tests/Feature/Perks/CountPerksTest.php` |
| Cheating: T1, T5 to T10 | `PHP tests/Feature/Perks/Cheat` |
| Words, lists and answers without health data; no word that presses | `PHP tests/Feature/Perks/{PerksPrivacyTest,NoPressureTest}.php` |
| Strangers and roles on every route | `PHP tests/Feature/Perks/PerksIdorTest.php` |
| Link and feeds | `PHP tests/Feature/Perks/Shop` |
| Each query uses its index | `PHP tests/Feature/Perks/PerksIndexTest.php` |
| No token source may name a review, a cancel or a no-show | `PHP tests/Architecture` |
| Types, static checks, style | `npm run types:check`; `vendor/bin/phpstan analyse`; `vendor/bin/pint --test` |
| Pages in each state, phone width, Bangla | `npx vp test run --project browser resources/js/pages/patient/payments resources/js/pages/admin/perks` |
| Everything | `check.ps1`, by the lead |

**Existing tests that change, by the lead, each with its reason:** `tests/Feature/Schema/PerksSchemaTest.php` l.295, l.349, l.364, l.373 (they pin V3) and the default basket of `CouponRedemptionFactory` (open, now at the bank); l.571 (V2); `TokenBookTest.php` l.292, l.308, l.369 and the whole block from l.582 (V5, V6), and its helpers that spend without a hold; the pinned lists of kinds, settings and limiters.

## Rollback

- **The first step is a switch:** `perks.enabled` and `loyalty.enabled` off, `tokens.max_redeem_bp` 0. The price step shows no discount; what was put aside is still settled or let go; what must come back still comes back.
- Code may go back while the tables stay. The old code of WP-13 would settle a basket with tokens without spending the holds, and the database refuses that. So: switch off, wait until no basket at the bank has a discount (a query says so), then go back.
- `down()` first counts holds, returns, credits, gifts, uses that were let go or came back, and baskets with a shop tier, and refuses with those words. Tokens and entries are never taken back.

## Risks

1. **Tokens as a way to lose money.** Tier, coupon and tokens together can pass our share. Guard: the cost on the coupon page, the ceiling, the sums per source.
2. **WP-16 is late.** Then nothing counts in real life. Guard: factories; 14a does not need it.
3. **WP-13 is built a little differently.** Guard: step 0; the `Discounts` contract is the only seam.
4. **People do not understand why the tokens come later.** Guard: one sentence on the receipt page: "your tokens arrive about a week after the consult".
5. **The shop has no such feeds yet.** Guard: sample data and a signed test sender. Nobody at the shop was asked.
6. **Size.** What can be cut without losing safety: customer types with an extra, the page of links, the note 30 days before tokens end.

## Law and tax: not checked, for others

I am not an accountant or a lawyer; nothing here was looked up.

- **Accountant:** must open tokens stand as a debt in the money books (account 2400 is there, not active), and from which day? Today they are a figure in a report: open tokens / tokens per taka, rounded down (C-22). Is a discount a cost (as booked: 5100, 5105, 5130) or less income? Does VAT run on the price before or after it? Who books tokens that were earned in the shop (question 3)?
- **Lawyer:** are discounts, coupons and rewards for inviting allowed for medical care, and may an inviter be paid at all? May tokens end after a year?

## Where the documents disagree, and what this plan follows

| Point | Says one | Says another | Followed |
|---|---|---|---|
| One use per phone | RT-49 and the setting: "family or not" | FR-FND-12 and the owner: family on one phone is no fraud | question 1 |
| When tokens are earned | spec/04 FL-29 step 6, FL-59 step 3: payment done | a refund would take back spent tokens | when the money is final (6) |
| When the invite pays | CR-04: first paid purchase | a paid consult can be cancelled | after the first paid consult that was held (7) |
| Progress to the next step | spec/05 `/me/loyalty`, spec/06 PA-79, FL-59 step 4 | no pressure on sick people | not built (11) |
| Invite list "joined, purchased, rewarded" | spec/06 PA-81 | that is health data of the friend | two numbers (7) |
| Where perks live | JQ-07: app only | CR-13: website first; WB-19 shows coupon and tokens | price step and sign-up field on the web, the rest is API |
| `bionic_links` | person-data map l.145: WP-22 | spec: module M14 | WP-14 |
| Tokens back | 001710 l.385: refund has succeeded | plan-WP-13: booked at the decision | at the decision (5) |
| Part of a refund | plan-WP-13 l.730: on the refund row | a free consult has no such row | `perk_returns` (5) |
| Base of a refund | spec/02 rule 5: the whole basket | plan-WP-13 decision 22: without dues | plan-WP-13 |
| Tokens by hand | spec/05 l.352: both ways | nothing below zero by surprise | only up (9) |
| Shop purchases | FR-BNC-06 needs them | spec/05 has no route | new feed (10) |
| Feed | spec/05: "hashed phone" | the key of our own phone index must not leave the house | a key of its own (10) |
| Coupon uses kept | person-data map l.107: perks, 5 years | spec/02 l.1301: finance, 7 years | 7 years, it is part of a money record |
| Erase | person-data map l.108, l.110: delete | 001710 l.665 and the foreign key refuse it | numbers to zero, a new random code |
| Terms of tiers | loyalty tiers frozen (001710) | shop tiers free (001700) | as built; the basket keeps its own sum |

## Spec changes this plan carries

CR-14-01 discounts are put aside with the attempt. CR-14-02 `perk_returns`; tokens and code come back at the decision. CR-14-03 tokens, loyalty and invites count when the money is final. CR-14-04 no progress, no clock, no push about ending. CR-14-05 the inviter sees numbers. CR-14-06 gifts only up, `token_gifts`. CR-14-07 purchase feed, own key. CR-14-08 the shop tier stands on the basket; coupon terms frozen. CR-14-09 seven settings, one limiter. CR-14-10 what the person-data map says about four tables.

## Interfaces: what the next packages may rely on

- **WP-13:** we bind `Payments\Contracts\Discounts`; without us it answers "no discount". We read `EarningHolds` and never `doctor_earnings`.
- **WP-15:** the events `TokensArrived`, `TokensGiven`, `TokensEndSoon` (in the app only); sums only. No key for a review.
- **WP-16:** we need `consults.ended_at` and `service_outcome`, nothing else.
- **WP-19:** a pass gives discounts back through `PassMoney`; do not touch them.
- **WP-22:** packages come before the tier: `entitlement_discount_taka` is yours; add your purpose to `applies_to` and to `CountPerks`.
- **WP-24:** the reader `TokenSums` (issued, spent, ended, open, per source).
- **WP-25:** `coupon_redemptions` and `invite_redemptions` with the hash of the phone.
- **WP-31:** the routes above; the app sends `X-Device-Id`.

## Questions for Joy

Three. Each has an answer we use if you say "default".

1. **May a coupon be used once per person, or once per phone?** A story: Rahim, his wife and his mother share one phone. Each has an own number and an own account. You give out the code WELCOME, 50 taka off, once for each. Rahim uses it. Next week his mother sees a doctor and types it.
   - (a) Once per phone, as the spec says: she reads "this code was used on this phone" and pays 500, not 450. We save 50 taka and she feels like a cheat.
   - (b) Once per person: all three get it. We give 150 taka and have three patients who paid 1,350. Somebody who wants to cheat needs a new phone number for every 50 taka, and can never take more than the number of uses you set: 100 uses are 5,000 taka.
   - **Default: (b).** On the website we cannot see the phone at all, so (a) would only hit families who use the app. **The reward for inviting stays at one per phone in 90 days,** because there we pay somebody.
2. **Which loyalty steps do we start with?**
   - (a) None. The page is ready, you switch steps on when you have seen real numbers.
   - (b) The two from the sample: 2,000 taka in 90 days gives 3 percent (at most 100 taka), 5,000 taka gives 5 percent (at most 200).
   - **Default: (a).** On a fee of 500 our share is 100. Five percent is 25 taka, a quarter of what we earn.
3. **Who pays for tokens that were earned in the Bionic shop and are spent here?** A purchase of 12,000 taka in the shop gives 12,000 tokens = 100 taka off a consult.
   - (a) The health app. A page shows the sum that came from the shop.
   - (b) The shop pays it back to the health app every month by that same page.
   - **Default: (a).**

**Told to you. Say no if you disagree:**

- T1. Tokens arrive about a week after the consult, not when the patient pays. Else somebody could earn, spend, and take the money back.
- T2. Whoever cancels or does not come earns nothing, also when we keep the money.
- T3. The inviter is paid when the friend has really seen a doctor and paid at least 50 taka, at most 10 times in 90 days. They see only how many, never who.
- T4. We pay for discounts, the doctor gets the share of the full fee (your setting).
- T5. Step, code and tokens together can be more than our share. Then we lose money on that consult. The page shows it in red before you save a code.
- T6. When half of the money goes back, half of the tokens go back. The code can be used again only when everything went back. If the code has ended by then, finance can give tokens instead.
- T7. A cheaper doctor: the patient gets money back first, never more than they paid, then tokens.
- T8. Tokens that come back are good for at least 30 more days.
- T9. Finance can give tokens as an apology. Above 200 taka a day, per patient or per giver, a second person must agree. Nobody can take tokens away by hand.
- T10. If you make a token worth less, a second person must agree, because it takes something from every patient.
- T11. We do not build: a clock that runs, "only today", "two more consults to the next step", messages that tokens end soon, rewards for reviews, coupons for an illness.
- T12. Money that comes too late: if the code or the tokens are gone by then, there is no consult and all the money goes back.
- T13. A dearer doctor after a pass: no second discount on the difference, and the difference earns no tokens.
- T14. Tokens of a deleted account are lost on their last day. The person reads that before they delete.
- T15. A refund by hand after the tokens have arrived leaves the tokens with the patient. It costs us at most a tenth of that money, and an inviter keeps their 50 taka.

## Not proven

- The repairs were tried in one migration, not split into four, and as SQL, not through the Actions, which do not exist yet. R5 to R10 were not tried. The fifth migration (shop) was not tried.
- The measured times come from this PC while other work ran, on made-up rows. They show the shape, not the speed of the server.
- Nothing was asked at the Bionic shop. Nothing about tax or law was looked up.
- That the app sends `X-Device-Id`: the app is not there yet.

## Gate

- [ ] Plan review in a fresh context
- [ ] The lead confirms: two pull requests, V1 to V9, `perk_returns`, counting when the money is final
- [ ] Joy: questions 1 to 3, and a look at "Told to you"
- [ ] Joy: "accept plan"
- [ ] 13a and 13b on `main` before 14a; 14a on `main` before 14b
- [ ] Before real money: the accountant and the lawyer have answered
