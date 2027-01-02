# Plan: WP-14 Perks, tokens, loyalty, coupons, invites

- Change id: 0001-health-app-build, WP-14 (reads build-readiness.md l.104; requirements.md FR-PAY-12, FR-BNC-01 to 06, CR-04, CR-09; spec/01 to spec/09; plan-WP-03, 05, 09, 11, 12, 13, 15, 16; the repo CLAUDE.md)
- Status: **ACCEPTED 26 Dec 2026** (Joy, 26 Dec 2026, on "default, accept plan 13, 14, 15, 16 and 17": "default, make sure in future scaleable and changeable"). What follows is the state before that word. DRAFT, third version, after the reviews R1 (27 findings) and R2 (19 findings, "READY"); all are taken, tables at the end. The money rules were played by a model, the repairs tried on a database with a real way back (`H:/WORK/AZMION/wp08-scratch/p14/`)
- Hangs on plan-WP-13 as of 17fee178 (release rule, `EarningHolds`, people compared by number, `refunded_taka` moves with the decision, a second person for the limit itself)
- Paths are under `apps/server` unless they say otherwise. "l." is a line number in the built code on `plan/wp-14`; the files named here are the same on origin/wp/11-r4-join f0a44c75. A migration is named by its number (001700 = `2026_12_14_001700`)
- Size L (build-readiness l.104 says M; five migrations and seven groups are more), **two pull requests**, branches `wp/14a-price` and `wp/14b-rewards`, each cut from `main` after the one before is merged:
  - **14a, what a patient pays less:** tier, coupon and tokens on the price step, putting aside, everything that comes back, pages for coupons and tiers. Needs 13a and the pass of 13b
  - **14b, what a patient gets for it:** earning, loyalty, invites, the link to the shop and its feed, pages for tokens

## What you get at the end (plain words)

- On the price step a patient sees the list price, their discount, a field for a code, and "use my tokens: 2,400 tokens = 20 taka". Then the sum.
- Whoever has a discount and gets money back also gets back their tokens and, when everything comes back, the use of their code.
- About a week after a consult that took place the tokens arrive. Nobody ever stands below zero.
- A friend who was invited comes, pays and is treated. On the first day of the next month the inviter gets 6,000 tokens (50 taka), once.
- The office makes coupons and steps and sees what a coupon can cost before saving it. Above 2,000 taka in 30 days a second person must agree, and to every step that goes on.
- A customer of the Bionic shop links the account and gets the shop's step. Nothing about health ever goes to the shop.
- **No real taka moves in this package,** as in WP-13.

## What can be changed without a rebuild (plain words)

Joy's condition of 26 Dec 2026 is that this must scale and stay changeable. So this is how hard each change is:

- **By a setting, at once, by an admin** (some need a second person, 9): what a token is worth, how many tokens a taka earns, the largest part of a bill that tokens may pay, how long tokens live, the reward for an invite and how many of them, the upper bounds for the shop, when finance sees a doctor in red (`perks.doctor_signal`). And five switches that each stop one thing: the perks of the shop, loyalty, coupons, invites, paying with tokens
- **By a row of data, on a page of the office:** a coupon, a loyalty step, a shop tier, a kind of customer, a rule for earning (also for one doctor or one speciality)
- **By one class and a small migration, some days:** another source of tokens, another shop beside Bionic
- **Hard on purpose, with a programmer, a migration and a new run of the model:** a new KIND of discount. It needs its own column on the basket, its own account and its own lines in every way back. If it were easy, a discount could be given and never taken back rightly
- **Said honestly:** a second country is a rewrite, not a setting (tokens are counted in whole taka, months in the time of Dhaka); we would set up a separate installation for it. The same holds for a second company: there is one token book

What has to be done when we grow stands in the table "When we grow" at the end.

### Not in WP-14, and who builds it

| What | Who |
|---|---|
| The perks home, token history and invite page in the app | WP-31 (the API for them is here) |
| Packages and plans as a discount | WP-22. The place before the tier is kept |
| Fraud page with names, device scan | WP-25. We leave the rows |
| Giving something as an apology | WP-13, decision 30: money into the wallet, with its two people. No tokens by hand |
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
| plan-WP-05 l.65, l.95, l.260, l.363, l.367, l.377 | device rule, settings check, first to end is spent first, upper bound on earned tokens, a paid basket gives its coupon back, corrections make a new lot | 7, 2, 6, 5. There are no corrections by hand (9) |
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
| V6 | after a part refund nothing can be earned; 500 taka may earn 10,000,000 tokens | 001710 l.354 | NEW `perk_credits`; the database works out the ceiling itself |
| V7 | any program may write a shop lot of any size for an order that nobody knows | 001710 l.361 | NEW `shop_purchases` with upper bounds |
| V8 | a shop discount does not say which tier | 000900 | `checkouts.perk_tier_id` |
| V9 | an invite counts without any purchase | 001700 l.478 | the counted basket stands on the row |

## Database first

The rule of this chapter: the page and the Action are polite, the database is strict. Whatever a program forgets, two baskets never share a token, and nothing comes back twice. It reads the settings itself (`perks_setting(key)`: the newest live change in force, else the default; a key that is missing stops the write), so it believes no ceiling that a program writes down.

### What is added (5 migrations, sorted after those of WP-13)

| Migration | Holds |
|---|---|
| `2026_12_25_014000` price side (14a) | `token_holds`, the new rule for lots, `reversed_as`, the coupon guards, `coupons_terms_guard`, `checkouts.perk_tier_id` with its guard |
| `2026_12_25_014005` what comes back (14a) | `perk_returns`; `refunds.coupon_released_taka` and `token_released_taka` stay 0 by a CHECK; the two old refund triggers go |
| `2026_12_25_014010` two people (14a) | `money_approvals` of plan-WP-13 (it has `setting_value` already) gets the kinds `coupon_cost` and `step_terms`; four keys more in the list of its trigger on `setting_changes`; `coupons.switched_on_by`, `switched_on_at` and `coupons_cost_guard`; `perks_step_guard` on `perk_tiers` and `loyalty_tiers` |
| `2026_12_25_014015` what counts (14b) | `perk_credits`; the cause of a lot asks them; `invite_redemptions.qualified_checkout_id`, `asked_month` and `passed_over_at` with the rules of 7; index for the phone rule |
| `2026_12_25_014020` shop (14b) | `shop_purchases`; an order that comes back may end its lot early; `bionic_feeds` (UNIQUE feed number against a second play); code purpose `bionic_link` as 011090 did for doctors |

014000 writes the cause of a lot without credits and shop orders, because those tables come with 14b; 014015 and 014020 write the same function again. The draft of all but `bionic_feeds` and the code purpose stands, as one piece, in `p14/repair.sql`, its way back in `p14/down.sql`.

### The rules that the database holds

| Table | Rule |
|---|---|
| `token_holds` | the lot is the payer's and has not ended; live holds together never above what the lot has; closed once, as `spent` or `let_go`; at commit a basket at the bank holds exactly `tokens_spent`, a settled one has spent exactly that, every other one holds nothing. Refused when payer or patient is the doctor of this consult, by login or by phone number |
| `token_lots` | shrinks only by a hold that is spent in the same transaction, also after its last day; does not end while a part is held; ends before its last day only when its shop order came back |
| `coupon_redemptions` | at commit: at the bank and settled = the coupon discount of the basket; open, ended or cancelled = no live use. `returned` only when all of the coupon discount came back; not at oneself, as with tokens |
| `coupons` | active only with a number of uses and, for a percent, a largest sum. What it can cost (uses x sum) and what all coupons can cost that this person switched on in the last 30 days without a yes, together above `money.two_person_threshold_taka`: needs an approved `coupon_cost` of at least its own sum. The row of that person is written first, so two at once wait for each other. **Terms are frozen after the first use and from the moment somebody is asked to agree** (a no frees them) |
| `perk_tiers`, `loyalty_tiers` | goes on, is born on, gets a later end after it has ended, or, for a live shop tier, a higher percent, a higher or removed largest sum, a longer list: only in the transaction in which a second person agreed to exactly these terms (`step_terms`, terms in `payload`). Off and down: one person |
| `setting_changes` | the rule of plan-WP-13, 47, for four keys more: `tokens.per_taka`, `tokens.max_earn_bp`, `invite.reward_tokens`, `invite.reward_tokens_new_user` |
| `perk_returns` | only added; one row per basket, kind and cause; never more back than the basket's own tier, coupon and tokens; tokens = taka x the number on the basket; exactly one lot with that amount |
| `perk_credits` | one per basket, of its payer; born only when the consult has `ended_at` and `service_outcome`; the database writes `consult_ended_at` and `ready_at` (= that + `payouts.earnings_hold_days`) itself; counted once; at most the money of this basket that is kept, without old debts; tokens at most money x `tokens.max_earn_bp` x `tokens.per_taka`, and never above 100,000 in one row; the lot has the same number |
| `shop_purchases` | the order number once; the same ceiling and the same 100,000; above `shop.max_order_taka` or, per link in 24 hours, `shop.max_day_tokens` only with a person who decided, never the owner of the link (login and number). Orders that came back stay in the sum of the day. **While it waits it has 0 tokens; the person sets them.** The lot has the same number; `returned` is final |
| `invite_redemptions` | counts only with a counted basket of the invited person, worth at least the rewards, **final before this month began, and still kept today** (the guard asks the basket again); that basket once; at most `invite.max_rewards` in `invite.reward_window_days`; one per phone; the lot at most the reward of the setting; who was passed over stays so; two people never invite each other |

### Every real query and its index

| # | Question | Index |
|---|---|---|
| Q1 | is this code there | `coupons_code_unique` |
| Q2 | how often used, how often by this login | `coupon_redemptions_coupon_user_index` |
| Q3 | open lots of a login, first to end first | `token_lots_fifo_index` |
| Q4 | what is put aside of a lot | NEW `token_holds_live_lot_index` |
| Q5 | lots whose last day is over | NEW `token_lots_due_index` (expires_at) WHERE remaining > 0. The built index begins with the user and cannot serve this |
| Q6 | baskets whose money may be final now | NEW `perk_credits_due_index` (ready_at) WHERE waiting |
| Q7 | spend and consults of a login in the window | NEW `perk_credits_user_window_index` (user, end of the consult) with `base_taka` inside |
| Q8 | what came back for a basket | `perk_returns_cause_unique` |
| Q9 | orders of a link in 24 hours; orders that wait for a person | NEW `shop_purchases_link_index`, `shop_purchases_waiting_index` |
| Q10 | rewards of an inviter in the window; friends for whom nobody was paid yet | `invite_redemptions_invite_code_id_index`; NEW `invite_redemptions_open_index` |
| Q11 | one reward per phone in the window | NEW `invite_redemptions_device_index` |
| Q12 | token history of a login | `journal_lines_account_entry_index` |
| Q13 | issued, spent, ended, open | `ledger_balances`, four rows |
| Q14 | how much of a doctor's money came from our discounts in 30 days | `consults_doctor_started_index`, `checkouts_purpose_index` |
| Q15 | consults that are final and have no credit yet | `consults_ended_index` of plan-WP-16 (l.159). It is there before 14b counts anything; we make none |
| Q16 | coupons that one person switched on in 30 days | NEW `coupons_switched_on_index` |

### What breaks as we grow

Measured on made-up rows in the trial. Small tables were read whole, so these times show the shape only.

| Size | What happens | What we do |
|---|---|---|
| today | a coupon with 1,000 uses is counted in 0.2 to 0.4 ms, a balance of 1,000 lines in 0.2 to 0.3 ms | nothing |
| 10x | one coupon with 10,000 uses: 2 to 3 ms, counted while its row is locked, so its payments queue one behind the other | fine; the start of a payment is short and calls no bank inside |
| 100x | one coupon with 100,000 uses: 16 to 23 ms under the lock (three runs), so about 40 starts a second is the ceiling for that one code | a counter on the coupon row, kept by the same guard. Not built now |
| 100x | the job that ends lots, 200,000 open lots | the new index finds them at once; 500 at a time |
| 100x | `perk_credits` and `coupon_redemptions` grow with the consults | every list is per person or per coupon with a cursor; no partitions before a hundred million rows |

The other hot row is the `T2000` balance of one login: only that person waits for it. The four sums of the token book are touched by every token entry, at commit, for a moment.

## Decisions

### The price and the money

1. **Order of the price:** tier (the better of shop tier and loyalty tier while `loyalty.stack_with_perk` is off), coupon (percent of the list price, at most what is left), tokens (at most `tokens.max_redeem_bp` of what is left, rounded down, only the tokens needed), wallet, bank. Dues are never discounted and never paid with tokens. The bank takes no less than 10 taka: the wallet gives way first, then tokens, coupon, tier. A coupon that gives 0 is not used up.
2. **Put aside** when an attempt starts: the coupon use is a row in `coupon_redemptions`, tokens are rows in NEW `token_holds`, first to end first. No entry in any book until the bank confirms (C-22). Let go together with the wallet part. Tokens put aside in time may be spent after their last day; the job does not end a lot that is put aside. **Late money takes coupon and tokens again under the rules of today, or nothing and all goes back** (S6, `basket_changed`). The step (loyalty or shop) stays as the basket has it.
   - A lot shrinks only through a hold. The number of tokens for one taka is written on the basket when they are put aside, so a new token value never touches a payment that is under way.
   - `StartPayment` does it in its first step, `LetGoOfBasket` and `SettlePayment` do the rest; no new way in or out of a basket.
   - **A switch for coupons, NEW `coupons.enabled`** (yes or no, default yes). "No": the field for a code is gone from the price step, and the one class that reads a code (8) answers "codes are paused", in the quote, the payment and the API. **It stops only the taking, never the giving back:** a use that was put aside before is settled or let go as always, and a code comes back when everything came back (5). Late money whose code can no longer be taken all goes back, as above. The switch stands in our code and not in the guards of the database, because the guards also watch over what still has to be settled.
3. **Two books that agree.** `tokens = taka x number of tokens of that basket`, always. Example: fee 500, our share 20 percent, tier 50, coupon 50, tokens 20 (2,400), wallet 30, card 350:
   - P2: debit 1100 350, 2220 30, 5100 50, 5105 50, 5130 20; credit 4110 500. Token book: T2000 2,400 to T3000. P3 unchanged (400)
   - half back (price 380): debit 2100 200, 4110 50; credit 2210 190, 5130 10, 5105 25, 5100 25; 1,200 tokens as a new lot
   - all back: debit 2100 400, 4110 100; credit 2210 350, 2200 30, 5100 50, 5105 50, 5130 20
   - our line in every way back is the rest, as in plan-WP-13 decision 17: from `4110` what this booking leaves to us, then from `5150`. Example with rounding: 95 of 380 by hand as the rule: debit 2100 100, 4110 26; credit 2210 95, 5130 5, 5105 13, 5100 13
   - a consult that costs the patient nothing (coupon 300, tokens 200): debit 5105 300, 5130 200; credit 4110 500; the basket ends as `free`
   - `Postings` stays the only writer; the money entry and the token entry stand in one transaction
4. **Who pays a discount:** we do (`payments.discount_borne_by` = `platform`); the doctor's share runs on the list price. With `shared` the share is worked out once on the price after discounts. With `pass_through` always we.
5. **What comes back** is one row in NEW `perk_returns`, written with the decision, not when the bank is done. It works for a basket that cost no money and has no refund row. A complaint after such a free consult is not a refund: finance puts money into the wallet (plan-WP-13, 30), and the doctor keeps the share.
   - A rule works on the patient's own price: they pay price minus half up (price x share). Doctor's part, tokens, coupon and tier run on the list price with the same share, counted together, so splitting wins nothing.
   - By hand "as the rule" and "we alone" give back the same part of our discounts. When the last taka of the patient goes back, every discount goes back.
   - Cheaper doctor: money first, never more than was paid; then tokens; then our own discounts shrink. Dearer doctor: the difference of the list prices, no discount again.
   - Tokens come back as a new lot at the old number of tokens, good until the **earliest** last day of the lots spent. **At least 30 more days (NEW `tokens.returned_min_days`) only when it was not the patient:** we or the doctor cancelled, the doctor did not come, a pass, or we give back by hand. When the patient cancels or leaves the queue, the old day stays; is it over already, the tokens end at the end of that day. So nobody keeps tokens alive by paying and cancelling. A coupon use is free again only when everything came back.

### Earning

6. **Tokens, loyalty and the invite count only when the money is final** (NEW `perk_credits`, one row per basket). It is the sentence of plan-WP-13 decision 37, without its two lines about people who did not come: the consult has `ended_at` and a `service_outcome` that is not empty; 7 days (`payouts.earnings_hold_days`); no debt open; `EarningHolds::of(bookingId)` is empty. It counts card and wallet money that we kept, without dues. So nothing is ever taken back and no balance goes below zero. Not for a no-show, a cancel, a due or the difference of a pass. NEW ceiling `tokens.max_earn_bp` (1000), checked when a rule or the token value changes and once more for each credit.
   - The first rule that fits wins (highest `priority`, then the narrower one), else `tokens.default_earn_per_taka`. 500 taka give 500 tokens = 4 taka.
   - **When the row is born:** in the transaction that makes the consult final for money, the one that writes `ended_at` and `service_outcome` (the call that ends, or the office that decides later). WP-16 calls the NEW contract `ConsultFinal::credit(bookingId)` there. The database writes `ready_at`. A free or fully refunded basket gets no row. **The end of a consult never fails because of tokens:** the call has a savepoint of its own; an error is reported, the consult ends, and the job of the night makes the row.
   - **`FillCreditsJob`**, every night: every paid basket whose consult is final and that has no row gets one (`ON CONFLICT DO NOTHING`). It fills in the baskets of the weeks before this package, **so consults from before that day earn tokens too** (T1), and heals a call that was forgotten. The first run looks at all, later ones at consults that ended in the last 60 days. A second run changes nothing.
   - An instant consult has no earning row of a doctor, so we ask the booking, never `doctor_earnings`.
   - It is the money of the consult's own basket. The fee difference of a pass and old debts in the basket do not count, also not when they were paid later.
   - `CountPerksJob` runs every hour and gives the smallest of three numbers: the rule, the ceiling, 100,000. So a lower ceiling never leaves a basket stuck. A row that is not ready is asked again the next day; one whose money all went back is `dropped`. One transaction per basket, so it meets the job that ends tokens only at one person's balance.
   - A refund by hand after the counting takes no tokens back: the loss is small and known (at most a tenth of the money given back, and an invite reward that was paid stays). A refund that was decided and is still at the bank never counts as kept: `checkouts.refunded_taka` moves with the decision (plan-WP-13, Interfaces).
   - A complaint that is open holds the tokens too. The page then says only "still waiting", never why, because the payer may be another person than the patient.
   - **Loyalty** adds up the counted rows per paying login whose **consult ended** in the last `loyalty.window_days`, every night and after each count. A consult of last winter earns tokens on the first run, but it lifts nobody to a step. A tier is asked when the price is made and stands on the basket.
7. **Invites:** the friend types the code at sign-up (8 random characters). **The inviter is paid on the first day of a month**, for every friend whose first counted consult with enough kept money (worth at least the rewards) became final before that day **and is still kept on it**. NEW `invite.max_rewards` (10) in NEW `invite.reward_window_days` (90).
   - **Why once a month:** a reward some days after a consult tells the inviter the day of it. The history shows one line, "Invite rewards, December", without a day and without a number of people; "friends that counted" moves on the same day. No name, never what the friend did.
   - **With one invited person this is weaker, not gone.** The friend reads, before entering a code: "The person who invited you will see that a reward came. They may guess that you used us."
   - `PayInvitesJob(month)` runs at 03:00 Dhaka **every day from the 1st to the 7th**; when the server was off on the first, the next day does it. Each friend is asked once a month (`asked_month`), so a complaint that closes on the 3rd does not pay on the 4th.
   - It looks at every friend for whom nobody was paid yet, not only at those of last month, one transaction per inviter, oldest friend first. **It asks again on that day:** what the basket keeps now, and `EarningHolds::of`. An open complaint, or money that went back: the friend waits, and a later consult can still count.
   - A friend above the ten, or a second one on the same phone, is passed over (`passed_over_at`) and not paid later.
   - **A switch for invites, NEW `invite.enabled`** (yes or no, default yes). "No": the field at the sign-up and the page with the own code are gone, and no new friend is taken (`RedeemInvite` answers "invites are paused"). **Friends who typed a code before still count, and their inviters are still paid on the first of the month:** a promise stands. Who wants to stop that too sets `invite.reward_tokens` to 0, with the second person that this key needs.
   - A code may be given until the login has its first basket, never from somebody whom you invited yourself. A wrong code never stops the sign-up.
   - `invite.reward_tokens_new_user` (0 today): above 0 the friend gets it on the same day, in the same entry.
   - **The phone rule works only in the app.** The hash comes from the header `X-Device-Id` (`app/Modules/Foundation/SignIn/DeviceInfo.php` on origin/wp/11-r4-join, in `fromRequest`; its own comment says "never a proof"). The website never sends it: the server reads it, and `resources/js` does not contain that name, so on the website the rule catches nobody. Question 1 is about coupons only; the invite reward stays at one per phone in `fraud.rewards_per_device_days`, also when the two friends have two inviters; the second one is simply not paid, without a fraud mark.

### Rules for the office

8. **Coupons** are never tied to an illness, a speciality or a doctor; the code and name are checked against the names of specialities. Terms are frozen after the first use. Pages show counts; names only on the fraud page, with an access log. Token history shows amount and date, never the rule, doctor or speciality. The receipt says "discount", not the code.
   - A code of ours has 8 random characters or a word of 6 or more. Wrong, ended and switched off give the same answer. NEW limiter `coupon_check`: **only wrong codes count**, 10 in 10 minutes per login; per address 60 in 60 minutes, the number `RateLimits` uses today (`DEFAULT_PER_IP`), because many people share one address on mobile data. It is counted in the one class that reads a code, so it holds for the quote, the payment, the sign-up field and the API alike. Who is over it can still pay without a code.
   - The page shows before saving what the coupon costs us on a consult of 500 taka together with the best tier and the largest share in tokens, in red when it is more than our share.
   - **It also shows the most it can cost: uses x sum.** Every coupon has a number of uses, a percent coupon a largest sum. Above `money.two_person_threshold_taka` (2,000) it stays off until a second person agreed (T10). The sum of 30 days counts, so ten coupons of 2,000 do not slip through. More uses later: asked again. Other terms: a new coupon.
   - **Never at oneself:** no coupon and no tokens when the doctor of the consult is the payer, the patient, or on their side. Own login and own number: the database. Family: the Action (`PersonAccess`). For "a doctor now" nobody knows the doctor yet when the patient pays; there WP-12b never offers the patient to a doctor who is on their side (Interfaces).
   - **What finance sees at a withdrawal:** of this doctor's consults of 30 days, how many were paid by our discounts for half or more, the sum of those discounts, and by how many different payers. In red from 5 such consults and a fifth of all. A signal, not a verdict: it stops nothing by itself. The four numbers are one setting, NEW `perks.doctor_signal` (which part of the price our discounts must reach: half; from how many consults: 5; from which part of all: a fifth; over how many days: 30), because they are a guess and will be corrected when real doctors are seen.
   - An earn rule may name a doctor or a speciality (the owner asked for it, CR-09). The patient never reads its name.
9. **No tokens by hand, neither up nor down.** An apology is money into the wallet (plan-WP-13 decision 30), with its reason and its two people. So nobody in the office can make tokens.
   - **Two people** (`TwoPeople` of plan-WP-13 decision 44, compared by login and by number) for: the token value in both directions, the invite rewards, the ceiling `tokens.max_earn_bp`, coupons above `money.two_person_threshold_taka` in 30 days, every step or shop tier that goes on or gives more. The threshold itself: plan-WP-13, 47.
   - **What stands today:** the settings page has no second person (`app/Core/Settings` knows only the PIN, `StepUpRequired`), and `staff_approvals` knows only actions about staff logins (migrations 009100 and 009110). 13a builds the second person for settings once; we add our keys. All of ours stand in `money_approvals`.
   - **What it costs:** two words in its CHECK, four keys in its list, two columns on `coupons`, three guards, two kinds of lines on the approvals page. The change is made by the yes itself, in one transaction; it cannot be set for a later day.
   - A new token value changes what every open token is worth (AS-05). The dialog shows the old and the new sum (`TokenValueWarning` does it today); the second person sees both.
   - If only one admin exists, none of this can be changed, and no step can be switched on.
   - **Which steps exist:** in the sample only Silver is on (today `CatalogueSample.php` l.39 switches all three on). On the real system there is none: an admin makes the first one and a second person confirms it. It is on the list before the launch.
10. **Shop:** the link needs a code by SMS and a consent. Only after the code does the page say whether there is a shop customer, so nobody can test a number. The feed is hashed with a key of its own, signed, answered with 202 and nothing else. NEW signed feed of final shop orders (NEW `shop_purchases`); purchases of people who are not linked are not stored.
    - A shop tier may change its percent. The basket keeps its own sum and the tier it came from.
    - The shop is off or silent: the last known tier counts for 30 days, then none; the price page never waits for the shop.
    - **An upper bound:** NEW `shop.max_order_taka` (20,000) for one order and NEW `shop.max_day_tokens` (24,000 = 200 taka) for one link in 24 hours. Above it the order waits for a person on the page of links, with 0 tokens; that person sets them, never for their own order. So a leaked key or a comma in the wrong place costs little.
    - **An order that is given back after it was final:** the shop sends its number again as `returned`. The tokens of that order that are still there end at once; those put aside for a payment end if the payment fails; those that are spent stay spent. The history says: "an order in the shop was given back". Only for a whole order.
11. **Refused to build:** a running clock, "only today", "N more consults to the next step", any message about tokens that end (the token page shows the last day of each part, that is all), rewards for reviews, cancels or no-shows, coupons by illness.

## The model: played before a line of code

`p14/make_model.py` makes `model.py` out of the unchanged model of plan-WP-13 (exact replacements; a text that is not found stops it). It adds tiers, four coupons, token lots with a last day, a token value that changes, an invite, consults that count. After every step the two books are compared: the taka of discounts that still stand on 5130, 5105 and 5100, and the tokens that are gone for good.

- **New rules: 0 broken of 50,000 stories** (seeds 20261224 to 20261233, 5,000 each, 90 seconds; `model3.txt`), with the monthly day for invites that asks again, the old last day when the patient cancels, and only the consult's own basket as earning money.
- **Each of 23 old rules alone breaks** (2,500 stories). Those that teach most:

| Old rule | Broken | What went wrong |
|---|---|---|
| tokens are earned at the payment (`EARN`) | 129 | the refund wants tokens that are spent: the patient stands at minus 360 |
| nothing is put aside (`ATPAY`) | 134 | the money is here, the code or the tokens are gone |
| tokens end by the clock, at the bank too (`LOTEXP`) | 25 | the money is here, the books refuse it |
| tokens come back when the bank is done (`BANKDONE`) | 191 | the two books disagree for days |
| no refund row, no tokens (`FREE`) | 66 | 4,800 tokens never come back |
| a rule works on the list price (`LISTBASE`) | 402 | half of 290 should come back, only 124 did |
| the difference of a pass is the list difference (`PASSMONEY`) | 222 | more goes back than was paid |
| tokens come back at the value of today (`LIVERATE`) | 89 | 10,400 tokens out of nothing |
| the use of a code is free again after a part refund (`COUPONBACK`) | 464 | one use, two discounts |
| each part refund is rounded alone (`ROUND`) | 6 | 2 taka stay with us for ever |
| the invite is paid at the first payment (`INVITE`) | 1,096 | friends who cancel |
| the invite is paid on the day the consult is final (`DAY`) | 303 | the inviter can count back the day |
| all money of a booking earns (`WHOLEBASE`) | 42 | the difference of a pass earned as well: 555 taka in place of less |
| tokens come back with the latest last day (`LONGLIFE`) | 277 | tokens good until day 7 came back good until day 35 |
| 30 more days also when the patient cancels (`CYCLE`) | 91 | tokens good until day 7, cancelled on day 1, good until day 31, again and again |
| the paying day asks only what was counted (`STALE`) | 38 | the money went back since, and the inviter is paid |

- `FREE` broke 0 stories at first, because no story had a consult that was covered in full. It breaks since the largest share in tokens varies. `cover.py` counts that the stories really use each thing.
- **It does not play:** two transactions at once (that is what the races on the database are for), more than one login, the cap on invites, two people, the shop, packages.

## The trial on a database

Own database `dorodi_test_p14`, PostgreSQL 18, 102 built migrations, then the draft repairs of plan-WP-13, then ours, each as a real migration. Real commits. Output: `p14/trial7.txt`.

- **The built schema, 12 cases, all as expected.** Six honest things are refused (the free consult whose tokens cannot come back, tokens that end at the bank, a code that cannot be taken off, a part refund that earns nothing). Five holes are open: the same 2,400 tokens on two baskets; 500 taka earn tokens worth 83,333 taka; a used coupon of 400 taka becomes 100 percent; a shop discount with no tier; an invite without a purchase.
- **With the repairs, 191 cases, all as expected.** 157 single cases: what is honest goes through, what is not is refused with the words of the guard that should refuse it. 30 races, each at both isolation levels: R1 to R4, R7 to R9, R11 to R13, R15 to R17, and R10 with the guard alone. In R9 nobody has to wait; in R7 and R11 two real programs ran side by side.
- **Measured in the same instant, 20 times at each level (R2):** R10 with the rows taken in the order of the Action (baskets, inviter, all phones by id), one phone with two inviters, and two inviters with two friends each on the same two phones the other way round. Rule broken 0, deadlocks 0; at REPEATABLE READ one of the two repeats each time. The reviewer had a deadlock every time with the guard alone or friend after friend. **So the Action must take the rows itself, and every job repeats on "deadlock" and on "could not serialize".**
- **The way back.** With rows of the new kind it refuses and says how many ("13 token holds; 7 perk returns; ..."), and takes nothing away. With ordinary rows it goes back, also after the limit of WP-13 was changed by two people; 7,848 objects of the schema were compared with the schema before, 0 differ, and the list of keys of WP-13 is there again. Up a second time works. A waiting shop order alone, a basket that took one coupon twice, a token value that two people changed, and a shop tier alone each stop it.
- **What the trial found in our own draft:** in the first version the question before the way back used a name twice and died, so nobody could have gone back, and a run said "exit 0" while no case had run; now the number of parts that ended clean is counted. In the second version the test of R13 proved nothing: it switched a trigger off inside the race, which locks the whole table (found by the reviewer). Now it is switched off before.

## Threat model

| # | Somebody | What stops them | Proof |
|---|---|---|---|
| T1 | tries codes until one works | `coupon_check`; one answer for wrong, ended and off; random codes | `CouponGuessTest` |
| T2 | uses the last use of a code on two phones, or the same tokens in two baskets | guards with a written row | races R1, R2 |
| T3 | pays with tokens, cancels, keeps both | tokens back only through `perk_returns`, never above what was spent | model, schema test |
| T4 | splits refunds to win by rounding | counted together | model `ROUND` |
| T5 | invites own second numbers | a real consult that was held and paid, 7 days, worth at least the reward; 10 rewards in 90 days; not each other; in the app one per phone | `InviteCheatTest` |
| T6 | an invited friend pays and cancels | does not count | `CountPerksTest` |
| T7 | earns on a consult, then complains and gets the money | the open complaint holds the credit; after counting the loss is at most a tenth of that money | `CountPerksTest` |
| T8 | staff give tokens to themselves or a friend | there is no way to give tokens. Money into the wallet: plan-WP-13 decisions 30 and 44, by login and number | plan-WP-13, `TwoPeopleTest` |
| T9 | one person makes a code of 100 percent for friends, or ten small ones, or changes a code after the yes | the sum of 30 days above 2,000 taka asks a second person; the terms are frozen once somebody is asked; finance reads every coupon with its cost. **What is left: 2,000 taka in 30 days per person, and two people who work together** | `CouponOfficeTest`, schema test |
| T10 | one person makes open tokens worth a hundred times more (the ceiling looks only at new ones), or the invite reward, or lifts the ceiling, or makes a step of 100 percent after 1 taka | a second person; the database refuses the change without it; the limit itself: plan-WP-13, 47 | `TokenValueTest`, `StepTermsTest`, schema test |
| T11 | reads an illness out of a coupon, a rule or a list of users | no coupon by illness; names of specialities refused; rule names are never sent to a patient; lists show counts | `PerksPrivacyTest` |
| T12 | learns that a friend saw a doctor | once a month, no day, no name, no number of people in that line; **a guess stays possible with one invited person, and the friend is told so before** | `PerksPrivacyTest` |
| T13 | asks the link page whether a number is a shop customer | the answer comes after the code by SMS | `BionicLinkTest` |
| T14 | sends a false shop feed, or an old one again; or the key leaked | HMAC over the body and the time, 5 minutes, feed number UNIQUE, 1 MB, own key, own limiter; upper bound per order and per day, orders that came back included; nobody lets their own order pass | `ShopFeedTest` |
| T15 | asks our side for health data as the shop | there is no answer with a body; an architecture test looks at the two routes | `PerksPrivacyTest` |
| T16 | opens the tokens or baskets of somebody else | own login only, 404; a caregiver spends their own tokens, never the patient's | `PerksIdorTest` |
| T17 | is pushed to buy more care | decision 11; a test on the words | `NoPressureTest` |
| T18 | a doctor and "patients" turn our discounts into cash: fee 500, coupon 450, the friend pays 50, the doctor gets 400 | not at oneself or the own side, for "a doctor now" by the offer rule of WP-12b; number of uses and two people for a large coupon; the signal at the withdrawal; the 7 days. **A friend with another number is not stopped, only seen.** After a pass to a new doctor the discounts stay as they are | `OwnDoctorTest`, `DoctorSignalTest` |

## Lock order

The order of plan-WP-13 stays. Ours goes between its numbers:

- **9b** the coupon row, **9c** token lots by id with their holds: after the baskets (9), before the dues (10). The guard of a coupon use writes coupon, then basket: no circle, because our code holds the basket already. An architecture test looks for a coupon use or a hold written without its basket.
- **13b** `perk_credits`; **13c** the `invite_codes` row of the inviter; **13d** `invite_redemptions`, all rows of the same phone by id; **13e** `loyalty_status`; **13f** `bionic_links`, then `shop_purchases`: after the earning rows, before the ledger (15). **13c is written before the rewards are counted**: it is the row that two friends of one inviter share. Two friends on one phone may have two inviters, so for the phone rule the shared rows are those of 13d; the inviter's row alone does not serialise them. **The Action takes the rows of all phones of its friends in one step, by id**, not friend after friend.
- **Approvals:** the row of `money_approvals`, then the coupon, the step or the setting, then the user row of the person who switches a coupon on.
- **Deadlock and "could not serialize":** every job and every feed repeats the whole transaction, three times at most, then reports.
- At commit the check of the token book writes the `T2000` row of the login: always last.

| Write | Rows |
|---|---|
| `StartPayment` | as in plan-WP-13, plus 9b, 9c |
| `SettlePayment`, `LetGoOfBasket` | plus 9b, 9c. Late money: the same rows are asked again before S6 is judged |
| `SettleBookingDebts`, refund by hand, `PassMoney::credit` | plus 9b when a use comes back; `perk_returns` with its lot |
| the consult becomes final (WP-16) | its own rows, then 13b |
| count a basket (hourly) | 9, 13b, 13e, 15 |
| pay invites (monthly) | 9 for the baskets of the friends by id, 13c, 13d, 15 with the lots by user id |
| end lots | 9c, 15; one transaction per person, people by user id, so it cannot meet the hourly job in a circle |
| shop order, or an order that comes back; one transaction per order | 13f, 9c only for the end of its lot, 15 |

| # | Race (two connections, READ COMMITTED and REPEATABLE READ) | What must be true |
|---|---|---|
| R1 | one coupon, one use left, two phones | one gets it (tried) |
| R2 | the same tokens in two baskets | one gets them (tried) |
| R3 | a lot ends while a basket takes it | held, or ended; never both (tried) |
| R4 | two people give back the same discount | never above it (tried) |
| R5 | the bank confirms while the time runs out | spent once or let go once |
| R6 | late money against somebody who takes the last use | paid with it, or all money back |
| R7 | two workers count one basket | one lot (tried) |
| R8 | two friends of one inviter count at the tenth reward | ten, not eleven (tried) |
| R9 | the token value changes while a payment starts | the basket has one number; nobody waits (tried) |
| R10 | two rewards for one phone, two inviters | one (tried, also in the same instant) |
| R11 | the hourly job counts while tokens of the same person end, both orders | both done, or one repeats (tried) |
| R12 | two people take the code of each other | one (tried) |
| R13 | two shop orders of one link, together above the day | the second waits for a person (tried) |
| R14 | a refund by hand is decided while the basket is counted | counted with what is left, or `dropped` |
| R15 | one person switches two coupons on, 2,000 taka each | the second asks a second person (tried) |
| R16 | the terms of a coupon change while somebody is asked | the question stands, the change is refused (tried) |
| R17 | all the money goes back while the inviter is paid | not paid (tried) |

## Routes: who may call each one (deny by default)

**Patient, web (14a).** Middleware and P as in plan-WP-13. Discounts are fields of the pay step, not pages.

| Route | Right | Input | Limiter |
|---|---|---|---|
| GET P`/bookings/{booking}/pay` MODIFIED | `payments.checkout.pay` | shows tier, own tokens, wallet | `api` |
| POST P`/bookings/{booking}/pay/quote` | the same and `perks.rewards.use` | code, tokens yes or no, wallet; writes nothing | `api`; a wrong code also counts in `coupon_check` |
| POST P`/bookings/{booking}/pay` MODIFIED | the same | the same, and the total that was shown | `booking_write`; a wrong code also counts in `coupon_check` |
| GET, POST `/app/sign-up/details` MODIFIED (14b) | guest with a ticket | `invite_code`, may be empty, with the sentence of 7 beside it | as today; a wrong code counts in `coupon_check` |

**API `/api/v1`** (names of spec/05 l.522 ff, same Actions; own login only): POST `/coupons/validate`; GET `/me/perks`, `/me/reward-tokens/ledger` (cursor), `/me/loyalty` (step and discount, **no progress**), `/me/invite-code` (code and two numbers); POST `/invites/redeem` (until the first basket); POST and DELETE `/me/bionic-link` (`perks.bionic_link.create`; code by SMS, consent).

**Shop:** POST `/integrations/bionic/tier-feed`, NEW POST `/integrations/bionic/purchases`: signed, no session, limiter `webhooks`, 202 without a body.

**Office, web only:**

| Route | Right | PIN |
|---|---|---|
| GET, POST, PATCH `/admin/perks/coupons` | `perks.settings.manage` (finance reads) | yes |
| GET, POST, PATCH `/admin/perks/tiers` (shop tiers, customer types), `/admin/perks/loyalty` | same | yes |
| GET, POST, PATCH `/admin/perks/earn-rules`; GET `/admin/perks/tokens` (sums per source; value through the settings page) | same | yes |
| GET `/admin/perks/invites` (numbers) | same | |
| GET `/admin/perks/links`; POST `/{link}/end` (reason); POST `/orders/{order}/take`, `/refuse` | same | yes |
| POST `/admin/money/approvals/{approval}/agree`, `/refuse` (the page of plan-WP-13, two more kinds) | `perks.settings.manage` for a coupon or a step, `settings.edit` for a setting; never the asker | yes |

Every id has `whereUuid`; every list a cursor. The office pages cannot be opened by a doctor, a health worker or a partner (matrix; one test per role).

## Files that change (all NEW unless marked)

- `database/migrations/2026_12_25_014000` to `014020`
- `app/Modules/Perks/`
  - `Contracts/ConsultFinal.php`; `Support/{Discounts,TokenPurse,CouponDesk,CodeTries,OwnDoctor,DoctorSignal,PerkReturns,EarnRuleFinder,TokenAmount}.php`; `Models/*` MODIFIED, NEW `TokenHold`, `PerkReturn`, `PerkCredit`, `ShopPurchase`
  - `Actions/{CountPerks,EndLots,RecountLoyalty,RedeemInvite,PayInvites,SaveCoupon,SaveTier,SaveLoyaltyTier,SaveEarnRule,LinkShop,EndShopLink,TakeTierFeed,TakePurchaseFeed,DecideOrder}.php`
  - `Jobs/{CountPerksJob,FillCreditsJob,PayInvitesJob,EndLotsJob,RecountLoyaltyJob}.php`; `Http/*`, `Policies/*`, `routes/{web,admin,api,integrations}.php`, `DataRights/PerksSection.php`, `README.md` MODIFIED
- `app/Modules/Payments/`: `Contracts/Discounts.php` (`quote`, `putAside`, `letGo`, `spend`, `giveBack`) with an empty default, bound by Perks, so Payments never names Perks. MODIFIED: `Support/{PriceLines,Postings,RefundParts}.php`, `Actions/Checkout/{QuoteCheckout,StartPayment,SettlePayment,LetGoOfBasket}.php`, `Actions/Refunds/{SettleBookingDebts,RefundByHand}.php`, `Support/{PassMoneyDesk,TwoPeople}.php`, `Jobs/{SweepMoneyJob,NightlyCompareJob}.php`, `Contracts/EarningSignals.php` NEW (empty default) and the withdrawal page of finance, which shows it
- `app/Modules/Accounts/`: `Contracts/InviteDoor.php` with an empty default; MODIFIED `Actions/RegisterPatient.php`, `Http/Requests/SignUpDetailsRequest.php`, `Http/Controllers/Web/SignUpController.php`
- `app/Core/Settings/Checks/DoctorSignalNumbers.php` (exactly the four keys, each inside its limits)
- `app/Core/Settings/`: the list of keys that need a second person (built by 13a) MODIFIED: four keys more
- `database/sample/CatalogueSample.php` MODIFIED (only Silver on; each step and tier that is on gets its `step_terms` row from two sample people)
- `app/Core/Http/RateLimits.php` and its shape MODIFIED (`coupon_check`, a count of wrong codes beside `hitPhone`)
- `resources/js/kit/money/{discount-lines,token-slider,code-field}.tsx`; `pages/patient/payments/pay.tsx` MODIFIED; `pages/patient/auth/sign-up-details.tsx` MODIFIED; `pages/admin/perks/*.tsx`; words `lang/json/{perks,perks_admin,perks_errors}/{bn,en}.json`
- MODIFIED shared lists: settings (eleven new), person-data map (`bionic_links`, `coupon_redemptions`, `invite_codes`, `loyalty_status`, the new tables), notices, `routes/console.php`, menus, architecture rows, `database/sample/PerksSample.php`

**New settings:** `tokens.returned_min_days` 30, `tokens.max_earn_bp` 1000, `invite.max_rewards` 10, `invite.reward_window_days` 90, `shop.max_order_taka` 20000, `shop.max_day_tokens` 24000, `coupons.one_per_phone` off (question 1), `rate_limits.coupon_check`, `coupons.enabled` yes, `invite.enabled` yes, `perks.doctor_signal`.

The last three in full. All are global, `settings.edit`, count at once, are sensitive and ask for the PIN (class money), like `perks.enabled`; the default is what this plan does without them. No second person: they give nobody anything.

| Key | Type, default, limits | Name and sentence on the settings page, English | The same, Bangla |
|---|---|---|---|
| `coupons.enabled` | bool, yes | "Coupons": "When off, no new coupon code is accepted. Discounts already given are still settled and given back." | "কুপন": "বন্ধ থাকলে নতুন কোনো কুপন কোড নেওয়া হয় না। আগে দেওয়া ছাড়ের হিসাব ও ফেরত চলতে থাকে।" |
| `invite.enabled` | bool, yes | "Invites": "When off, no new invite code is accepted. Rewards for friends who joined before are still paid." | "আমন্ত্রণ": "বন্ধ থাকলে নতুন কোনো আমন্ত্রণ কোড নেওয়া হয় না। আগে যোগ দেওয়া বন্ধুদের পুরস্কার দেওয়া হয়।" |
| `perks.doctor_signal` | json: `share_bp` 5000 (1000 to 10000), `consults` 5 (1 to 100), `all_bp` 2000 (100 to 10000), `days` 30 (7 to 90) | "Warning about discounts of one doctor": "When finance sees a doctor in red because many consults were paid mostly by our discounts." | "এক ডাক্তারের ছাড় নিয়ে সতর্কতা": "অনেক কনসাল্ট বেশির ভাগ আমাদের ছাড়ে পরিশোধ হলে কখন ফাইন্যান্স ডাক্তারকে লাল রঙে দেখে।" |

**Notices** (keys for `NoticeRules` of plan-WP-15), all in the app only: `perks.tokens_arrived` (account; "tokens have arrived", no consult named), `perks.shop_order_returned` (account), `perks.link_ended` (account). None is an offer: no invite code and no coupon is ever sent by us. Who builds such a sending asks `ConsentStatus::allows('offers')`.

### Shared files and their one owner

| File | Owner | When |
|---|---|---|
| Migrations, models, factories, `Discounts` contract, `PriceLines`, `Postings`, `RefundParts`, the five checkout and refund Actions, `TokenPurse`, `PerkReturns`, `CodeTries`, `OwnDoctor`, `TwoPeople`, the keys of the settings | lead | step 1 of 14a |
| `CountPerks`, `PayInvites`, `ConsultFinal`, cause of a lot, `InviteDoor`, `RegisterPatient` | lead | step 1 of 14b |
| Routes with empty controllers, types, settings, rights, words for errors, menus, console | lead | step 1 of each part |
| Each other file | the one group below | step 2 |
| Person-data map, `PerksSection`, `PerksSample` | last group of each part | last |

## Order of work

**0. Before anything.** Joy's "accept plan"; 13a and 13b on `main` for 14a; the accountant has the questions. Read plan-WP-13 again as it was built.

**1. 14a, lead alone:** 014000 to 014010, each hole red first; put aside, settle, let go, give back; the entries of decision 3; `MoneyStoriesTest` of WP-13 with discounts; R1 to R6, R15, R16. After this a consult can be paid with a code and tokens and paid back, without a page.

**2. 14a, side by side:**

| Group | Builds | Files it owns | Test database |
|---|---|---|---|
| A `price-step` | quote, pay step, code field, tokens | `Http` for patients, `pages/patient/payments/pay.tsx`, `kit/money/{discount-lines,token-slider,code-field}` | `dorodi_test_wp14a_a` |
| B `coupon-office` | coupons and tiers with their cost, the two kinds on the approvals page, the signal with its setting | `Actions/{SaveCoupon,SaveTier,SaveLoyaltyTier}`, `pages/admin/perks/{coupons,tiers,loyalty}`, `DoctorSignal` | `dorodi_test_wp14a_b` |
| C `rights-sample-a` (after A, B) | data rights, sample, nightly sums | `DataRights`, `PerksSample`, the lines in `NightlyCompareJob` | `dorodi_test_wp14a_c` |

**3.** Stitching, verify, pull request (lead): pay with each discount and with all; fail and pay again; late; half back; all back; free consult; dearer and cheaper doctor.

**4. 14b, lead alone:** 014015 and 014020, `CountPerks`, `FillCreditsJob` and `PayInvites` with factories for the end of a consult, R7 to R14 and R17.

**5. 14b, side by side:**

| Group | Builds | Files it owns | Test database |
|---|---|---|---|
| D `earn-loyalty` | rules, value, ending, loyalty, token page | `Actions/{EndLots,RecountLoyalty,SaveEarnRule}`, their jobs, `pages/admin/perks/{tokens,earn-rules}` | `dorodi_test_wp14b_d` |
| E `invite` | code, sign-up field with its sentence, numbers | `Actions/RedeemInvite`, `pages/admin/perks/invites` | `dorodi_test_wp14b_e` |
| F `shop` | link, two feeds, orders that wait or come back | `Actions/{LinkShop,EndShopLink,TakeTierFeed,TakePurchaseFeed,DecideOrder}`, `routes/integrations.php`, `pages/admin/perks/links` | `dorodi_test_wp14b_f` |
| G `api-rights-sample` (after D to F) | API answers, data rights, sample | `Http` for the API, `DataRights`, `PerksSample` | `dorodi_test_wp14b_g` |

**6.** Stitching, verify, pull request (lead). Rules for every group: as in plan-WP-12.

## Proof

`PHP <files>` = `php artisan test <files>` in the Docker image on the builder's own database, through `slot.sh light`.

| Check | Command |
|---|---|
| V1 to V9 red on the old schema, green after; one bad and one good row per rule; up, down, up with rows | `PHP tests/Feature/Schema/Wp14SchemaTest.php` |
| R1 to R17, both levels, both orders; R10 also in the same instant | `PHP tests/Feature/Schema/Concurrency/Wp14PerksRaceTest.php` |
| Every example of decision 3: accounts, sums, both books; second call refused | `PHP tests/Feature/Perks/DiscountPostingsTest.php` |
| Random stories with discounts; after each step `5130` in taka and the tokens gone for good agree, basket by basket | `PHP tests/Feature/Payments/MoneyStoriesTest.php` |
| By name: the last day at the bank; free consult and all back; half, then by hand; three thirds; cheaper doctor below the discounts; late after the last use is gone; new token value between paying and paying back | `PHP tests/Feature/Perks/NamedCasesTest.php` |
| Counting: held, not held, no outcome, outcome given later, open debt, open complaint, part refund, refund on its way, instant, pass with a difference, basket with an old debt; the fill job twice; a consult of 300 days ago earns and lifts to no step; a ceiling below the rule; an error in the credit does not stop the end of the consult | `PHP tests/Feature/Perks/CountPerksTest.php` |
| Cheating: T1, T5 to T10, T14, T18; one phone with two logins | `PHP tests/Feature/Perks/Cheat` |
| Words, lists and answers without health data; no word that presses | `PHP tests/Feature/Perks/{PerksPrivacyTest,NoPressureTest}.php` |
| Strangers and roles on every route | `PHP tests/Feature/Perks/PerksIdorTest.php` |
| Link and feeds; order above the bound, 1,000,000 taka, own order; order given back with tokens spent, put aside, left; again on the same day | `PHP tests/Feature/Perks/Shop` |
| Two people: coupon changed after the yes, ten small coupons, step on, born on, raised, with a later end | `PHP tests/Feature/Perks/{CouponOfficeTest,StepTermsTest}.php` |
| Invites: the first of a month, a second run, the first run on the 3rd, money that went back since, an open complaint that closes on the 3rd, the line without a day, the sentence at the sign-up | `PHP tests/Feature/Perks/PayInvitesTest.php` |
| Limiter: ten right codes behind one address pass, the eleventh wrong one of a login does not, in quote, payment, sign-up and API | `PHP tests/Feature/Perks/CouponGuessTest.php` |
| Each query uses its index | `PHP tests/Feature/Perks/PerksIndexTest.php` |
| Switches: `coupons.enabled` off, then `invite.enabled` off: no new code is taken in quote, payment, sign-up and API; a basket at the bank with a code is settled, one that failed lets go, a cancel gives tokens, code and money back; a friend of before is counted and the inviter is paid; on again | `PHP tests/Feature/Perks/SwitchesTest.php` |
| The signal follows `perks.doctor_signal`: the same doctor is red with 5 and not with 6; a fifth key, a missing one and 0 days are refused | `PHP tests/Feature/Perks/DoctorSignalTest.php` |
| No token source may name a review, a cancel or a no-show | `PHP tests/Architecture` |
| Types, static checks, style | `npm run types:check`; `vendor/bin/phpstan analyse`; `vendor/bin/pint --test` |
| Pages in each state, phone width, Bangla | `npx vp test run --project browser resources/js/pages/patient/payments resources/js/pages/admin/perks` |
| Everything | `check.ps1`, by the lead |

**Existing tests that change, by the lead, each with its reason:** `tests/Feature/Schema/PerksSchemaTest.php` l.295, l.349, l.364, l.373 (they pin V3) and the default basket of `CouponRedemptionFactory` (open, now at the bank); l.571 (V2); `TokenBookTest.php` l.292, l.308, l.369 and the whole block from l.582 (V5, V6), and its helpers that spend without a hold; `TokenLotFactory` (its shop lot needs an order row); `CouponFactory` (it needs a number of uses); every test that sets `tokens.per_taka` alone; `PerkTierFactory` and `LoyaltyTierFactory` (born off, or with the row of a second person) and the tests that use them (`CrossForeignKeysTest`, `PaymentsSchemaTest`, `PerksSchemaTest`); `SampleDataTest`; the pinned lists of settings and limiters.

## Rollback

- **The first step is a switch:** `perks.enabled`, `loyalty.enabled`, `coupons.enabled` and `invite.enabled` off, `tokens.max_redeem_bp` 0. Each one also works alone, so a trouble with coupons does not stop the loyalty steps. The price step shows no discount; what was put aside is still settled or let go; what must come back still comes back.
- **The code may go back only when no paid discount is still open.** The code of WP-13 would settle a basket with tokens without spending the holds (the database refuses that), and it would give a wrong sum back: price 500, discounts 120, paid 380, late cancel: 190 are due, the old rule gives 130 and no tokens.
  - One query counts (a) baskets at the bank with a discount and (b) paid baskets with a discount whose consult is not over, not final or still has money on its way.
  - Refunds by hand for a basket with a discount wait until the new code is back, also when the query says 0: the old code knows no discounts.
  - Until it says 0: repair forward only. With the switch off, (a) is 0 after the last payment hold, (b) after the last booked consult.
- `down()` first counts holds, returns, credits, shop orders, approvals of a coupon, a step or our four settings (not those of WP-13), uses that were let go or came back, baskets that took one coupon twice, and baskets with a shop tier, and refuses with those words. It puts the list of keys and the kinds of WP-13 back. Tokens and entries are never taken back.

## Risks

1. **Tokens as a way to lose money.** Tier, coupon and tokens together can pass our share. Guard: the cost on the coupon page, the ceiling, the sums per source.
2. **WP-16 is late.** Then nothing counts in real life. Guard: factories; 14a does not need it.
3. **WP-13 is built a little differently.** Guard: step 0; the `Discounts` contract is the only seam.
4. **People do not understand why the tokens come later.** Guard: one sentence on the receipt page: "your tokens arrive about a week after the consult".
5. **The shop has no such feeds yet.** Guard: sample data and a signed test sender. Nobody at the shop was asked.
6. **Size.** What can be cut without losing safety: the page with the numbers of invites, the API routes until WP-31. Customer types stay (FR-BNC-06 is a Must).
7. **Two people who agree too quickly.** The page shows the yes-sayer the terms and what they cost on a consult of 500 taka, not only "agree".
8. **WP-16 forgets the call.** Then `FillCreditsJob` makes the row at night, and the credit is some hours late, not lost.

## Law and tax: not checked, for others

I am not an accountant or a lawyer; nothing here was looked up.

- **Accountant:** must open tokens stand as a debt in the money books (account 2400 is there, not active), and from which day? Today they are a figure in a report: open tokens / tokens per taka, rounded down (C-22). Is a discount a cost (as booked: 5100, 5105, 5130) or less income? Does VAT run on the price before or after it? Who books tokens that were earned in the shop (question 3)?
- **Lawyer:** are discounts, coupons and rewards for inviting allowed for medical care, and may an inviter be paid at all? May tokens end after a year?

## Where the documents disagree, and what this plan follows

| Point | Says one | Says another | Followed |
|---|---|---|---|
| One use per phone | RT-49 and the setting: "family or not" | FR-FND-12 and the owner: family on one phone is no fraud | question 1 |
| When tokens are earned | spec/04 FL-29 step 6, FL-59 step 3: payment done | a refund would take back spent tokens | when the money is final (6). It changes FR-PAY-12: T1 |
| When the invite pays | CR-04 and FR-BNC-05: after the first paid purchase | a paid consult can be cancelled, and the day tells the inviter too much | the first of a month, after a paid consult that was held (7). It changes his answer of 6 December: T3 |
| Progress to the next step | spec/05 `/me/loyalty`, spec/06 PA-79, FL-59 step 4 | no pressure on sick people | not built (11) |
| Invite list "joined, purchased, rewarded" | spec/06 PA-81 | that is health data of the friend | two numbers, once a month (7) |
| Where perks live | JQ-07: app only | CR-13: website first; WB-19 shows coupon and tokens | price step and sign-up field on the web, the rest is API |
| `bionic_links` | person-data map l.145: WP-22 | spec: module M14 | WP-14 |
| Tokens back | 001710 l.385: refund has succeeded | plan-WP-13: booked at the decision | at the decision (5) |
| Part of a refund | plan-WP-13 l.730: on the refund row | a free consult has no such row | `perk_returns` (5) |
| Base of a refund | spec/02 rule 5: the whole basket | plan-WP-13 decision 22: without dues | plan-WP-13 |
| Tokens by hand | spec/05 l.352: both ways, FR-BNC-06 | plan-WP-13 has the wallet for an apology | none (9) |
| Shop purchases | FR-BNC-06 needs them | spec/05 has no route | new feed (10) |
| Feed | spec/05: "hashed phone" | the key of our own phone index must not leave the house | a key of its own (10) |
| Coupon uses kept | person-data map l.107: perks, 5 years | spec/02 l.1301: finance, 7 years | 7 years, it is part of a money record |
| Erase | person-data map l.108, l.110: delete | 001710 l.665 and the foreign key refuse it | numbers to zero, a new random code |
| Terms of tiers | loyalty tiers frozen (001710) | shop tiers free (001700) | as built; the basket keeps its own sum |
| Size | build-readiness l.104: M | five migrations, seven groups | L |
| Who shares the row in "one reward per phone" | ruling M1: the inviter's code row | two friends on one phone can have two inviters | both: 13c for the ten, 13d for the phone |

## Spec changes this plan carries

CR-14-01 discounts are put aside with the attempt. CR-14-02 `perk_returns`; tokens and code come back at the decision. CR-14-03 tokens, loyalty and invites count when the money is final. CR-14-04 no progress, no clock, no message about ending. CR-14-05 the inviter sees numbers, once a month. CR-14-06 no tokens by hand; spec/05 l.352 is about the wallet only. CR-14-07 purchase feed, own key, upper bounds, orders that come back. CR-14-08 the shop tier stands on the basket; coupon terms frozen. CR-14-09 eleven settings, one of them the limiter. CR-14-10 what the person-data map says about four tables. CR-14-11 two people for the token value, the invite rewards, the earning ceiling, coupons above the limit in 30 days, and every step that goes on. CR-14-12 coupons and invites have a switch each; off never stops giving back.

**New acceptance lines in requirements.md** (after Joy's yes):

- FR-PAY-12: "a consult that was held and paid earns tokens by the rule when the money is final (7 days after its end); a loyalty step counts the same consults; 250 tokens at 120 = 1 taka redeem BDT 2 and spend 240; reaching a step applies its discount on the next booking; the token ledger balances"
- FR-BNC-05: "a sign-up alone credits nothing; on the first day of a month the inviter is credited once for each friend whose first paid consult was held and is final before that day; the inviter sees no name and no day; the friend reads this before entering the code"
- CR-04: "changed by CR-14-03 and CR-14-05"

## Interfaces: what the next packages may rely on

- **WP-13:** we bind `Payments\Contracts\Discounts` and `EarningSignals`; without us they answer "no discount" and nothing. We read `EarningHolds` and `checkouts.refunded_taka` (moves with the decision), never `doctor_earnings`. We add two kinds to `money_approvals` and four keys to its list of settings, and use `TwoPeople` and `setting_value` as they are. We need the asked value or terms in a column `payload`; plan-WP-13 l.164 names only `payload_hash`.
- **WP-12b owes one line** (the lead carries it): "a doctor now" is never offered to a doctor who is the payer, the patient or on their side, by login and by number. It is right without any coupon too. Without it T16 does not hold there.
- **WP-15:** three keys (Files, Notices), in the app only; sums only. No key for a review. An open complaint reaches us through `EarningHolds`.
- **WP-16:** calls `ConsultFinal::credit(bookingId)` in the transaction that has written `ended_at` and `service_outcome`, whichever comes last, also when the office decides later. plan-WP-16 says it (ff0c3c7f, l.611). We use its index `consults_ended_index`. Nothing else.
- **WP-19:** a pass gives discounts back through `PassMoney`; do not touch them.
- **WP-22:** packages come before the tier: `entitlement_discount_taka` is yours; add your purpose to `applies_to` and to `CountPerks`.
- **WP-24:** the reader `TokenSums` (issued, spent, ended, open, per source).
- **WP-25:** `coupon_redemptions` and `invite_redemptions` with the hash of the phone.
- **WP-31:** the routes above; the app sends `X-Device-Id`.

## Questions for Joy

Three. Each has an answer we use if you say "default".

1. **May a coupon be used once per person, or once per phone?** A story: Rahim, his wife and his mother share one phone. Each has an own number and an own account. You give out the code WELCOME, 50 taka off, once for each. Rahim uses it. Next week his mother sees a doctor and types it.
   - (a) Once per phone, as the spec says: she reads "this code was used on this phone" and pays 500, not 450. We save 50 taka and she feels like a cheat.
   - (b) Once per person: all three get it. We give 150 taka and have three patients who paid 1,350. Somebody who wants to cheat needs a new phone number for every 50 taka, and can never take more than the number of uses you set: 100 uses are 5,000 taka. (A coupon that can cost more than 2,000 taka asks a second person, T10.)
   - One loss is the same in (a) and (b): a doctor and a friend can work together. With WELCOME there is nothing to win: the friend pays 450, the doctor gets 400. With a coupon of 450 the friend pays 50, the doctor still gets 400, and 350 taka come out of your pocket. So keep coupons below our share (100 of 500); above it the page is red, and finance sees doctors whose patients mostly pay with coupons.
   - **Default: (b).** On the website we cannot see the phone at all, so (a) would only hit families who use the app. **The reward for inviting stays at one per phone in 90 days,** because there we pay somebody.
2. **With which loyalty steps do we start?** You asked for it on 6 December: "how much he taking our service based on that we make discount for that patient, like Uber". On a consult of 500 taka our share is 100. The sample has three steps:
   - Silver: after 2,000 taka in 90 days, 3 percent, at most 100 taka. Costs us 15 of our 100.
   - Gold: after 5,000 taka in 90 days, 5 percent, at most 200 taka. Costs us 25 of our 100.
   - Platinum: after 20 paid consults in 90 days, 10 percent, at most 300 taka. Costs us 50 of our 100.
   - (a) Silver on, Gold and Platinum ready but off. You or an admin make Silver on the real system before the launch, and a second person confirms it.
   - (b) All three on.
   - (c) None: nobody gets a loyalty discount until you switch one on.
   - **Default: (a).** It is what you asked for, and it leaves us 85 of 100.
3. **Who pays for tokens that were earned in the Bionic shop and are spent here?** A purchase of 12,000 taka in the shop gives 12,000 tokens = 100 taka off a consult.
   - (a) The health app. A page shows the sum that came from the shop.
   - (b) The shop pays it back to the health app every month by that same page.
   - **Default: (a).**

**Told to you. Say no if you disagree:**

- T1. **You said on 6 December:** a paid consult earns tokens. **We change that,** because somebody could earn, spend, and take the money back: tokens arrive about a week after the consult took place. The loyalty step counts the same consults, so it also moves about a week later. Consults from before this part goes live earn tokens too, once; for the steps only the last 90 days count.
- T2. Whoever cancels or does not come earns nothing, also when we keep the money.
- T3. **You said on 6 December:** the inviter is paid after the friend's first paid purchase. **We change that,** because a friend can pay and cancel, and because a reward some days after a consult tells the inviter when the friend was with a doctor. Now: on the first day of a month, for friends who really saw a doctor, 7 days are over, and at least 50 taka are still with us on that day; at most 10 in 90 days. While a complaint is open the friend waits for the next month. They see "a reward came", no name and no day. Somebody who invited only one person can still guess. The friend reads that before entering the code.
- T4. We pay for discounts, the doctor gets the share of the full fee (your setting).
- T5. Step, code and tokens together can be more than our share. Then we lose money on that consult. The page shows it in red before you save a code. Every code needs a number of uses.
- T6. When half of the money goes back, half of the tokens go back. The code can be used again only when everything went back. If the code has ended by then, finance can give the money into the wallet.
- T7. A cheaper doctor: the patient gets money back first, never more than they paid, then tokens.
- T8. Tokens that come back keep their old last day. When we or the doctor cancelled, or we give money back by hand, they are good for at least 30 more days. When the patient cancelled, not: else tokens that end tomorrow would live for ever by paying and cancelling.
- T9. Nobody can give or take tokens by hand. An apology is money into the wallet, with the two people you know from the money plan.
- T10. One person alone cannot change what a token is worth, up or down, nor the invite reward, nor the ceiling for earning, nor the limit of 2,000 taka itself. One person alone can switch on coupons that together cost at most 2,000 taka in 30 days; more needs a second person, and after that yes the coupon does not change. Every loyalty step and shop tier that goes on or gives more needs a second person; off and down needs one. So you need two admins; with one, these stay as they are.
- T11. We do not build: a clock that runs, "only today", "two more consults to the next step", messages that tokens end soon, rewards for reviews, coupons for an illness.
- T12. Money that comes too late: if the code or the tokens are gone by then, there is no consult and all the money goes back.
- T13. A dearer doctor after a pass: no second discount on the difference, and the difference earns no tokens.
- T14. Tokens of a deleted account are lost on their last day. The person reads that before they delete.
- T15. A refund by hand after the tokens have arrived leaves the tokens with the patient. It costs us at most a tenth of that money, and an inviter keeps their 50 taka.
- T16. A doctor cannot use a coupon or tokens at themselves or for their family. A doctor and a friend who work together are not stopped, but finance sees it before paying the doctor out.
- T17. A shop order above 20,000 taka, or more than 24,000 tokens (200 taka) a day for one person, waits until somebody has looked. When an order is given back in the shop, its tokens that are not spent yet end.

## Not proven

- The repairs were tried as one migration, not split into five, and as SQL, not through the Actions, which do not exist yet. `bionic_feeds` and the code purpose were not tried.
- `money_approvals` and the second person for settings are not built, and the scratch SQL of plan-WP-13 does not have them. The trial used a stand-in with the columns and words of plan-WP-13 l.164 and l.412, and a column `payload` that l.164 does not name (`p14/standin.sql`).
- **R5 and R6 were not tried by anybody**, R14 only by the reviewer, with a plain change of `refunded_taka`. **The Actions do not exist:** every race is SQL, also the order of the rows in R10. That the jobs repeat after a deadlock is a rule, not a trial.
- In the trial the consult, the link to the shop and the month of a credit were written past their own guards; only our guards read them.
- That one signal (5 consults and a fifth) finds the right doctors: a guess. That is why its numbers are a setting (8).
- Q13 to Q16 and the nightly fill job were not measured, nor that an error in the credit leaves the end of a consult alone (savepoint). Who cancelled decides about the 30 days in the code and in the model, not in the database.
- The measured times come from this PC while other work ran, on made-up rows. They show the shape, not the speed of the server.
- Nothing was asked at the Bionic shop. Nothing about tax or law was looked up.
- That the app sends `X-Device-Id`: the app is not there yet.

## Gate

- [x] Plan review in a fresh context: R1, 25 December
- [x] The lead confirms: two pull requests, V1 to V9, `perk_returns`, counting when the money is final (rulings of 25 December)
- [x] The same reviewer read the changed places: R2, 25 December, READY
- [ ] WP-12b carries the line about "a doctor now"
- [x] plan-WP-13 names `payload` in `money_approvals`
- [x] plan-WP-16 calls `ConsultFinal::credit` (ff0c3c7f)
- [x] Joy: questions 1 to 3 as the default: 1b, 2a, 3a (26 Dec 2026); "Told to you" stands
- [x] Joy: "accept plan" (Joy, 26 Dec 2026, on "default, accept plan 13, 14, 15, 16 and 17": "default, make sure in future scaleable and changeable")
- [x] Joy's condition: it must scale and stay changeable. A fresh reader checked the plan on 26 Dec 2026, every finding is folded in or stands in "When we grow", the lead has read the changed lines. No answer of Joy changed
- [ ] 13a and 13b on `main` before 14a; 14a on `main` before 14b
- [ ] Before real money: the accountant and the lawyer have answered
- [ ] Before the launch: an admin makes the first real loyalty step (question 2), a second person confirms it

## Review R1 (25 December): 0 BLOCKER, 2 HIGH, 11 MEDIUM, 14 LOW, all taken

| # | Finding | What changed | Where |
|---|---|---|---|
| H1 | tokens to one's own patient login | `token_gifts` is out; the wallet of plan-WP-13 compares by number | 9, T8, T6, T9 (told) |
| H2 | the inviter learns the day | once a month, one line, true sentence for the friend | 7, T12, T3 (told) |
| M1 | eleven rewards | 13c written first; for the phone 13d; both also in the database; tried | Lock order, R8, R10 |
| M2 | the program writes its own ceiling | the guards read the settings; 100,000 per row | V6, rules table, trial |
| M3 | when a credit is born | with `ended_at` and outcome; the database writes `ready_at`; fill job | 6, lock table |
| M4 | code back, wrong refunds | the query counts paid baskets too; else forward only | Rollback |
| M5 | one person alone | `money_approvals` for the token value, both rewards, the ceiling, large coupons | 9, 014010, T10 |
| M6 | doctor and "patients" | not at oneself, signal at the withdrawal, honest loss in question 1 | 8, T18, question 1 |
| M7 | no bound for the shop | two settings, a person above them; orders that come back | 10, T14 |
| M8 | limiter | wrong codes only, in the one class that reads a code | 8, Routes |
| M9 | his own answers changed | T1 and T3 say so; new acceptance lines | Told to you, Spec changes |
| M10 | question 2 | his wish first, three steps with their cost, one small step on | question 2 |
| M11 | `refunded_taka` | moves with the decision (plan-WP-13 642ffa32) | 6 |
| L1, L2, L12 | gifts: small ones, second person, free text | gone with the gifts | 9 |
| L3 | pay and cancel makes tokens live longer | earliest last day, at least 30 days | 5, model `LONGLIFE` |
| L4 | two people invite each other | refused by the database | 7, R12 |
| L5 | complaint after a free consult | said: wallet, the doctor keeps the share | 5 |
| L6 | two jobs in a circle | one person per transaction; tried in both orders | Lock order, R11 |
| L7 | way back with a raw error | counted and named; tried | Rollback |
| L8 | kind of the notices | three, account, app only | Files |
| L9 | customer types on the list of cuts | off the list | Risks 6 |
| L10 | difference and debts in the base | own basket only; the old model rule really broke | 6, model `WHOLEBASE` |
| L11 | reward for the friend | one sentence | 7 |
| L13 | step at late money | stays as the basket has it | 2 |
| L14 | state of plan-WP-13 | 642ffa32 | head |

## Review R2 (25 December): READY, 6 MEDIUM, 13 LOW, all taken

| # | Finding | What changed | Where |
|---|---|---|---|
| N1 | the inviter is paid although the money went back | asked again on the paying day, basket and `EarningHolds`; all friends not yet paid | 7, R17, model `STALE`, T3 (told) |
| N2 | the yes is for a sum, not for the coupon | terms frozen from the question on | rules table, R16, T9 |
| N3 | many small coupons | sum of 30 days per person who switched on, waiting on that user row | rules table, 8, R15, T9 |
| N4 | old consults look new | the credit keeps the end of the consult; loyalty counts from there; old ones earn | 6, Q7, T1 (told) |
| N5 | "a doctor now" has no doctor yet | one line for WP-12b | 8, Interfaces, T18 |
| N6 | steps cannot be raised, only born | any step or tier that goes on or gives more | rules table, 9, T10 (told) |
| L1 | the day sum forgets orders that came back | they count | rules table |
| L2 | a very large order cannot wait | waits with 0 tokens | 10 |
| L3 | a credit stuck for ever | the smallest of three numbers | 6 |
| L4 | the trial of R13 proved nothing | trigger off before the race | trial |
| L5 | feeds and invite runs lock each other | one transaction per order; all phones at once | Lock order, trial |
| L6 | tokens must not stop the end of a consult | savepoint | 6 |
| L7 | pay and cancel keeps tokens alive | 30 days only when it was not the patient | 5, model `CYCLE`, T8 (told) |
| L8 | `setting_value` belongs to WP-13 | only our keys; the way back restores its list | 014010, Rollback, trial |
| L9 | the server is off on the first | daily from the 1st to the 7th | 7 |
| L10 | one's own shop order | login and number compared | rules table |
| L11 | the sample switches all steps on | only Silver; the first real step by two people | 9, Files, Gate |
| L12 | two indexes | the one of WP-16 | Q15 |
| L13 | refund by hand with the old code | waits for the new code | Rollback |

**Also folded in, 26 Dec 2026, from the reading for "scaleable and changeable":** the switches `coupons.enabled` (2) and `invite.enabled` (7), the numbers of the signal as a setting (8). No answer of Joy changed.

## When we grow

The numbers are estimates or come from made-up rows on this PC (see "Not proven"). "A day" means paid consults a day; we start at about 100.

| What | Sign that it is time | About when | What to do |
|---|---|---|---|
| One very popular code: its uses are counted while its row is locked | the start of a payment with this code waits longer than half a second | 100,000 uses of one code, or some 40 starts in one second | a counter on the coupon row, kept by the same guard |
| `PayInvitesJob` looks at every friend for whom nobody was paid yet, on seven days of each month | the run takes longer than ten minutes | 100,000 invited people | begin with the friends who have a counted consult (`perk_credits`), not with all friends |
| `FillCreditsJob` looks at the consults of 60 days every night | the run takes longer than ten minutes | 5,000 a day | 14 days in place of 60, and all 60 once a month |
| `EndLotsJob`, 500 at a time | tokens stand on the page a day after their last day | 200,000 open lots that end in the same week | several runs a night; the index is there |
| `perk_credits`, `coupon_redemptions`, `token_lots` | one of them has more than a hundred million rows | far away | split by year; until then nothing |
| The person who looks at shop orders above the bound | orders wait longer than a day | when the shop grows | raise `shop.max_order_taka` and `shop.max_day_tokens`, after a look at what was refused |

## Departures of WP-14a (31 Dec 2026)

- **Branch** `wp/14a-perks`, not `wp/14a-price`. Four migrations: `014000` (putting aside), `014005` (what comes back), `014010` (two people), `014015` (the row that waits for a finished consult).
- **The waiting row is written in 14a** (decided by the lead): contract `Payments/Contracts/ConsultFinal`, table `perk_credits`, the call in `FinishConsult`. Twice gives one row, and an error in it never stops the end of a call. The counting after 7 days stays in 14b.
- **No route `/coupons/validate`.** `POST /bookings/{booking}/pay/quote` answers with the whole price, so a code cannot be tried apart from a booking of one's own.
- **Moved to 14b:** `/me/perks`, `/me/reward-tokens/ledger`, `/me/loyalty`, the job that ends lots with its race R3, and a way to clear the tokens of sample people.
- **A yes to a coupon covers what the coupon costs now.** The plan left a coupon with an approval out of the sum of its maker. Two coupons could then be raised after two small approvals. Now an approval counts only when its sum is at least the present cost.
- **A code is counted as a try before anybody looks for it,** and given back when it is there. Before, many guesses at one moment were all looked for.
- **Perks may use one class of Accounts,** `SectionPart`, for the paper form of a person's copy. Everything else goes through contracts of Payments (`AskedTerms`, `BasketSums`).
- **How long the rows stay** (decided by the lead, 31 Dec 2026). A used code is a part of a money record and stays seven years (`retention.finance.years`). The row that waits for a finished consult (`perk_credits`) says how tokens were earned and is no money record: it stays five years (`retention.perks.years`). The condition: the book of the tokens must stay right without that row once it is deleted. 14b proves this with a test.

## Departures of WP-14b (31 Dec 2026)

- **The shop is a branch of its own,** `wp/14c-shop`, later (decided by the lead: main features first). With it come the link, the two feeds, `shop_purchases`, and the office pages for earn rules, sums of tokens and numbers of invites. Until then a taka earns what `tokens.default_earn_per_taka` says; that setting needs a second person.
- **The rewards page is API only** (WP-31 builds the pages of the app). On the web the price step says how many tokens can be used now and when the first of them end, and the sign-up has the field for an invite code.
- **Migrations:** `014020` (consults and invites earn) and `014025` (the tokens of sample people can be cleared). `perk_credits` came with 14a.
- **`invite_redemptions.qualified_checkout_id` points at the basket,** not at `perk_credits`: that row goes after five years, the reward stays seven.
- **The book stays right without the old rows.** The cause of a lot is asked only when the lot is made. `FillCreditsJob` looks 60 days back once there are older rows, so a row that was deleted after its years is not written again; and one basket can never have two lots.
- **A wrong invite code at the sign-up is not refused.** The account is made without it, and the hint beside the field says so. In the app, where a login asks, the answer is `invite_wrong`.
- **At a deletion** the row of the invite code and of the step stay, because others point at them. The code becomes another one that nobody knows, the numbers become 0.

## Departures of WP-14c (31 Dec 2026)

- **14c is the office side of earning, without the shop.** Rules for earning tokens, all tokens in sums and the invites in numbers. The shop (decision 10: the link, the two feeds, `shop_purchases`, `/admin/perks/links`) is a package of its own, WP-14d, after the shop has agreed to the page below (decided by the lead).
- **`/admin/perks/earn-rules`.** A rule is born off. On needs a second person (`money_approvals.kind = 'earn_rule'`), and the database asks for that agreement too (`014030`); off one person does alone. There is no page for changing the terms, the order or the last day: another rule is made. Every press carries the version of the page.
- **Only rules for consults are made here.** The table also knows chats, packages, plans, orders and the shop, but nothing earns for them yet.
- **A doctor is named by the BMDC number.** There is no search for doctors in the office kit, and this page alone does not need one.
- **`/admin/perks/tokens` shows sums only,** no name and no single movement. The totals come from the token book, the sources from the lots of the last 30 days, the invites from `invite.reward_window_days`.
- **The sample rule for earning is off** since `014030`. It gave what the setting gives, one token for each taka.
- **No page for the patient on the web.** The perks home, the history and the invite page belong to WP-31 (the app). The web has the balance on the price step and the field for a code at the sign-up, both from 14b.

## For the Bionic shop: what we need from you (draft of 31 Dec 2026)

This page is for whoever runs the shop. It is a proposal: nothing is built yet, and every line may still change. The shop sends, the health app only listens. The health app never tells the shop who its patients are, and never anything about health.

**What it is for.** A customer of the shop who also uses the health app can link the two. Then the shop's customer tier gives a discount on consults, and purchases in the shop earn tokens.

**Two lists, sent by the shop's server to ours**

| | List of customers | List of purchases |
|---|---|---|
| Address | `POST /integrations/bionic/tier-feed` | `POST /integrations/bionic/purchases` |
| When | once a night, all customers with a tier | at least once a day, only what is new since the last time |
| Which rows | one row for each customer | orders that are final: delivered, paid, and the days for sending back are over |

**A row in the list of customers**

| Field | What it holds | Example |
|---|---|---|
| `phone_hash` | the phone number, made unreadable (see below) | 64 letters and digits |
| `customer_ref` | your own number of the customer; it never changes | `C-10482` |
| `tier` | the key of the tier, always written the same way | `gold` |
| `customer_type` | the key of the kind of customer | `retail` |
| `valid_until` | the last day of the tier | `2027-06-30` |

**A row in the list of purchases**

| Field | What it holds | Example |
|---|---|---|
| `order_ref` | your order number; it never comes twice for two orders | `S-20931` |
| `customer_ref` | the same number as in the list of customers | `C-10482` |
| `paid_taka` | whole taka really paid for goods, without delivery and after all discounts | `1250` |
| `paid_at` | day and time with the time zone | `2027-02-01T14:05:00+06:00` |
| `returned_taka` | whole taka given back so far; 0 when nothing came back | `0` |

No name, no address, no email and no list of what was bought.

**When something comes back.** Send the same `order_ref` again with the new `returned_taka`, the whole sum so far. When all of it came back, that is the whole `paid_taka`. We take back the tokens that are still there.

**The phone number.** Write it as `+8801XXXXXXXXX`. Then make it unreadable with HMAC-SHA256 and the key for phone numbers. A customer without a phone number is left out.

**How we know that it is you**

- There are two keys: one for phone numbers, one for the signature. We hand both over in person or through a safe channel, never by email or chat. They are only on your server, never in the shop's pages or in an app.
- Every message has three headers: `X-Timestamp` (seconds since 1970), `X-Feed-Id` (a number of this message that you never use again) and `X-Signature`, which is HMAC-SHA256 over the timestamp, a point, and the body exactly as it is sent.
- A message older than five minutes, with a wrong signature, or with a number that we have seen, is not taken.
- One message is at most 1 MB. A longer list goes out as several messages, each with its own number.

**What we answer.** `202` and nothing else: it means that the message has arrived, not that a customer is known here. With any other answer, or none, send the same rows again after some minutes, as a new message with a new number and a new time. An order that arrives twice counts once.

**What we need to hear from you**

1. Who is our contact, and who is told when no list came for two days?
2. What are the keys of your tiers and kinds of customers, and what does each one mean?
3. After how many days can an order no longer come back?
4. Do all customers have a phone number, and is it checked with a code?
5. Can you send from one fixed address on the internet, and can we have a test shop with made-up customers first?
6. Who pays for the tokens that a purchase in the shop earns, when they are used for a consult? The two owners decide that, before anything is built.
