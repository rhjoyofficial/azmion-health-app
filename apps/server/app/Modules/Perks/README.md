# Perks module (M14)

Bionic shop customers and links, perk tiers, customer types, coupons and their uses, invite codes, token earn rules, token lots, loyalty tiers and loyalty status (spec/02 section 15). WP-05 built the tables and plain models, WP-14a the discounts and their office pages, WP-14b earning, steps and invites; the shop is WP-14c. Tokens live in the Core ledger (`reward_tokens` book, `App\Core\Ledger`); only `LedgerPoster` writes it. 120 tokens = 1 taka; a redeem rounds DOWN to whole taka and spends only the tokens needed.

## How each token movement is posted (anything else is refused at COMMIT)

| Movement                         | Entry kind         | Entry source                                                           | Lines                                                                                                                       |
| -------------------------------- | ------------------ | ---------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------- |
| Earn on a service purchase (13t) | `token_earn`       | `('checkout', checkout id)`, checkout paid                             | T1000 Dr / T2000 (payer) Cr, one lot `service_purchase`                                                                     |
| Earn on a shop purchase          | `token_earn`       | `('shop_order', md5(shop_order_ref)::uuid)`                            | T1000 Dr / T2000 Cr, one lot `shop_purchase`                                                                                |
| Invite reward (15)               | `invite_reward`    | `('invite_redemption', redemption id)`, named by its `reward_entry_id` | T1000 Dr / T2000 Cr for the inviter and/or the invitee, one lot each                                                        |
| Refund re-issue (6t, 7t)         | `refund`           | `('perk_return', perk_returns id)`                                     | T1000 Dr / T2000 (payer) Cr = `token_amount` of that row, one lot; all re-issues of one checkout at most its `tokens_spent` |
| Redeem (1t)                      | `checkout_settled` | `('checkout', checkout id)`, checkout paid or free                     | T2000 (payer) Dr = `tokens_spent` / T3000 Cr                                                                                |
| Expiry (14t)                     | `token_expire`     | `('token_lot', lot id)`                                                | T2000 (owner) Dr = what the lot held / T3100 Cr                                                                             |

The lot and its entry are written in the same transaction. A lot is born full; afterwards only `remaining` goes down, and only before `expires_at` (a lot past its expiry is never spent). An expiry is one UPDATE `SET expired_tokens = remaining, remaining = 0` after `expires_at`, plus its entry in the same transaction.

## What the database refuses (migrations-dev/perks 2026_12_14_001700 and 001710)

- Token book (plan-WP-05 decision 6, R1): a lot on an entry of an earlier transaction, of the wrong kind or book, of another cause, or whose T2000 credit is not its amount; a T2000 credit with no lot; a T2000 debit that is not the one redeem of a settled checkout (on its payer, equal to `tokens_spent`) or the expiry of an expired lot; a paid or free checkout that spent tokens with no redeem; at COMMIT, a user whose lots do not add up to their T2000 balance. Finance corrections on T2000 are refused (carried to WP-14 / WP-24).
- Lots, coupon uses, invite redemptions and loyalty status are never deleted or truncated; their key columns never change; `reversed_at`, `qualified_at`, `reward_entry_id` and `unlinked_at` are set once.
- Coupon uses past `max_uses` or `max_uses_per_user`, outside the validity window, on an inactive coupon, on a checkout that is not open, by a user who is not the payer, or worth more than the coupon gives (value, percent half up, maximum, minimum spend, purpose; re-checked when the checkout changes). At COMMIT a checkout's `coupon_discount_taka` equals the sum of its uses. A use is reversed (its place freed) only while its checkout is cancelled or expired, and such a checkout never becomes paid or free; a paid checkout's coupon comes back through its refund (WP-14).
- Changing the terms of a token earn rule or a loyalty tier (a new term is a new row); a loyalty `computed_at` that goes backwards.
- A loyalty discount (2026_12_14_001900) on a tier that does not apply to the purpose, above the tier cap or above `discount_bp` of the subtotal (half up, re-checked when the subtotal changes), or on a tier that is inactive or outside its validity window when the checkout takes it.
- A Bionic link whose consent is not a given `bionic_link` consent of the login's own person; two live links per login or per shop customer; the invite code owner as their own invitee.

## For the Actions (WP-14)

- Serialisation is in the database (a no-op UPDATE on the coupon, the checkout and the user's T2000 account); the second writer waits at READ COMMITTED and gets a serialization error at REPEATABLE READ: retry it.
- FIFO order across lots is the Action's job; the database proves amounts and causes, not the order.
- The deferred checks run at COMMIT; tests run them with `SET CONSTRAINTS ALL IMMEDIATE`.

## Discounts on a basket (WP-14a)

The rules are in `sdlc/0001-health-app-build/plan-WP-14.md`. Payments decides when; this module says how much. Payments never uses this module: it asks its own contracts (`Payments/Contracts/Discounts`, `PerkTerms`, `ConsultFinal`), and `PerksServiceProvider` binds them.

- `Support/PerkDiscounts`: quote, put aside, take, let go, give back. Order: step or shop tier, code, tokens. `Support/Steps` finds the one step, `Support/CouponDesk` the code, `Support/TokenPurse` the tokens (`token_holds`; the only class here that writes the token book).
- Tokens are put aside while the patient is at the bank, and spent when the basket is paid. What comes back is one row in `perk_returns` for each cause, with the taka of each discount.
- `Support/CodeTries`: ten wrong codes in ten minutes stop the codes of that login, never the payment. A try is counted before anybody looks and given back when the code is there, so many guesses at the same moment are all counted. A wrong, an ended and a switched-off code get the same answer.
- `Support/OwnDoctor`: no code and no tokens at one's own consult.
- `Actions/SaveCoupon`, `Actions/SaveStep`: the only ways to change what we give away. A step goes on, or gives more, only with a second person. A code needs one above `money.two_person_threshold_taka` in 30 days (`Support/AgreedTerms`; the database asks again).
- `Support/ConsultCredits`: a finished consult writes one waiting row in `perk_credits`, however often its end is told. An error is reported and never stops the end of a call. `CountPerksJob` counts the rows after `payouts.earnings_hold_days`.
- `DataRights/PerksSection`: the tokens and the codes in the export of one's own data. The rows stay with the money records.

## Earning (WP-14b)

- `Actions/CountPerks`: one waiting row becomes tokens and a step, or nothing. Lock order: booking, basket, the row, the step, the token book. `FillCredits` writes at night the rows that a finished consult left out; it never writes one that was deleted after its years.
- `Support/TokenPurse` makes, spends and ends tokens; `EndLotsJob` runs it at night. Nobody is told that tokens will end (plan-WP-14 decision 11).
- `Actions/RecountLoyalty`: the step of the last `loyalty.window_days`; every night for all who have a row.
- `Fraud/RewardsOnOneDevice`: every night, the same coupon or an invite used by several logins on one device, family or not (RT-49), becomes a line on the list of misuse. It refuses nothing. It sees only devices of the app.
- `Actions/RedeemInvite`, `Actions/PayInvites`: an invite is taken before the first basket and paid in the first days of a month, so that no reward tells the day of a consult. `asked_month` lets each friend be asked once a month. The sign-up reaches it through the Core contract `InviteDoor`.
- `Payments/Contracts/KeptMoney`: how much of a basket is still here.
- `Actions/SaveEarnRule`, `Actions/ListEarnRules`: rules for earning in the office. On needs a second person, off does not, the terms never change (014030). `Actions/ShowPerkNumbers`: tokens and invites in sums, never a name.
- Answers for the app: `routes/api.php`. The addresses are in `openapi/openapi.yaml`.
