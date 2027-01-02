# Payments module (M08)

Prices, checkouts, gateway payments, refunds, patient dues, receipts and invoices, doctor withdrawals and payout runs, gateway settlement files (spec/02 section 9). WP-04 built the tables and plain models; the Actions come with WP-13 onward. The ledger itself (`ledger_accounts`, `journal_entries`, `journal_lines`, `ledger_balances`) is the Core kit (`App\Core\Ledger`, WP-02); only `LedgerPoster` writes it.

## What the database refuses (migrations 2026_12_13_000900 to 000930)

- Two prices for the same speciality, kind, mode and doctor at the same time (EXCLUDE).
- A checkout whose total, tokens or paid amount do not add up; a checkout that becomes paid or free when, at commit, its non-late gateway payments do not sum to the total, the dues it paid do not sum to `dues_added_taka`, or (booking checkout) the person still has an open due. Once paid, the basket and the money paid are frozen.
- Live refunds (requested, approved, initiated, succeeded) that pass the money paid; wallet parts that pass the wallet used; cash that passes its payment or comes from a payment that was never paid; the same automatic cause refunded twice while live; a refund status move outside requested -> approved -> initiated -> succeeded / failed (rejected from requested or approved); changing a refund's amounts after `requested`; deleting a refund that moved money; lowering `money_paid_taka` or `wallet_used_taka` below the live refunds.
- A payout item for a request that is not approved, for another doctor or amount than its request, outside a draft run; an item paid while its run is not approved; a run approved without a second person; a run total that is not the sum of its items at commit; a request rejected or cancelled while its item is pending or paid.
- A second matched settlement row for one payment; a second use of any journal entry by the same link column.

## For the Actions (WP-13 and later)

- The issuing Action takes the next number with `INSERT ... ON CONFLICT` on `invoice_number_counters (kind, year)`, then `UPDATE ... SET last_no = last_no + 1 ... RETURNING last_no` in the invoice's transaction. No model on purpose (composite key, like `role_permissions`).
- Order of writes for a payout: insert the item while the request is `approved` and the run is `draft` (and add its amount to `total_taka` in the same transaction), then set the request to `in_payout` with `payout_item_id`. To take an item out of a draft run: request back to `approved` with `payout_item_id` NULL, then delete the item.
- A refund that fails is retried as a NEW row; a failed or rejected row frees its cause for the retry.
- The deferred checks (checkout settle, dues sum, run total) run at COMMIT; tests run them with `SET CONSTRAINTS ALL IMMEDIATE`.
- Deleting a succeeded refund is refused, so the finance retention job (later WP) needs its own path for rows past `retention.finance.years`.

## Doctor fees (WP-11)

- `doctor_fee_offers` (migration 011020): the exchange about one fee. The rows are the history both sides see; an answered row is frozen.
- `Contracts/FeeLookup`: the price of a consult at one instant (the doctor's own, else the speciality's), as `FeeQuote`; null means no price, so the consult is not offered. Nothing is bound to it before group C. Other modules ask this and never read `fee_schedules`.
- `Actions/Fees/CloseOpenOffer`: takes the open offer of an application back when that application is rejected; the rejection calls it inside its own transaction, and nothing else does.
- `PaymentsServiceProvider` registers the policy of the offers.

## Paying (WP-13a)

The rules are in `sdlc/0001-health-app-build/plan-WP-13.md`. Here is the one place for each thing.

- `Actions/Checkout/StartPayment`: a tap on "pay". `SettlePayment`: what the bank says becomes a state, an entry and a booking; the only way money comes in. `StopPayment`: the payer stops. `LetGoOfBasket`: the wallet part and the dues of a basket that is over are free again.
- `Actions/Refunds/OpenRefund`: every new row in `refunds`. `SettleBookingDebts`: what a cancelled booking owes becomes refunds.
- `Actions/Refunds/AskBeforeItLeaves`: a refund that is tried again has one number at the bank for each try, and an earlier one may be paid late. Whatever way the money takes (sent again, into the wallet), this asks about all of them first (`Support/EarlierNumbers`). Only a no to each one lets it go; "we do not know" is not a no. A new way out needs the same call, `tests/Architecture/RefundWaysTest` finds it. When nobody knows for longer than `payments.held_hours`, two people look into the panel and let it go (`TellPanel`).
- `Jobs/TellLateHeldMoneyJob`: held money of another sum or currency has no clock. After `payments.held_hours` its difference stands open again and finance is told once more.
- `Support/PriceLines`: how a price is made. `Support/RefundParts`: how a refund is divided. No page and no other class adds money up.
- `Support/Postings`: the only class of this module that writes into the ledger. `Support/PaymentState::change()`: the only way a payment changes its state, with its audit line.
- `Support/TwoPeople`: who asks, who agrees and who gets the money are three people. Never write a row that needs it past this class: the database knows logins and phone numbers, not families.
- `Support/Baskets`: the locks, in the order of the plan (payments before refunds). It writes a row without a change, because a row that is only locked does not hold back a later transaction at REPEATABLE READ.
- `Contracts/CheckoutPurpose`: something that can be paid. Booking implements it (`Booking/Support/BookingPurpose`); this module never reads a booking by itself.
- `Gateway/GatewayBinding`: which payment company answers, asked at every call. `practice` is a bank of our own with a page of buttons, open only where APP_ENV is local or testing and sample mode is on. `Support/GatewayDoor`: may a new payment start at all. Checks and refunds of payments that exist never ask the door.
- `Jobs/CheckPaymentJob`: asks the bank, then settles. No question to a bank stands inside a transaction, and no notice of a bank is believed.
- `Support/MoneyNotices`: who is told about money, after the commit, without a sum and without a name. Each event is told once, so every caller gives the id of what happened. The payer gets an SMS only when `payment` is on in `notifications.sms_by_notice`; `Support/BasketStillSays` is asked again when it leaves.
- `Support/PaymentProblem`: a refusal with its code. A page offers a button by the code in `flash.payment_problem`, never by the words.
- `Actions/Papers/IssuePaper`: the only class that writes receipts, invoices and credit notes. Asked twice it gives the same paper. `Support/PaperNumbers`: numbers without gaps, the last lock of a transaction. `Actions/Papers/RenderPaper`: the file, made once, outside of every transaction; while the PDF maker is away the paper waits and nothing else does. Papers that fail each time are tried last, and once a day one error line says how many have waited for more than a day. A worker that dies between storing the file and naming it on the paper leaves an encrypted file that no row names: the paper gets a new one, and nothing takes the old one away yet (the sweep of the vault looks at vault files only).
- `Support/PaperPage`: what stands on a paper. No patient, no doctor, no speciality and no reason. A new purpose needs its word `papers.purpose.*`, a new kind of basket line its word in `IssuePaper::WORDS`; without it no paper is made and the job says so.
- `Support/PaperLinks`: the addresses of papers for a page that has asked the right already. The door behind them (`Http/Support/PaperFile`) asks it again.

## The wallet, dues and a pass (WP-13b)

- `Contracts/PassMoney`: the money of a consult that goes to another doctor. WP-19 calls it and binds `Contracts/PassDeals`; which call belongs in which transaction stands in the table of the contract. `Support/PassBooks` moves the share. A consult that cost nothing has no share and can be passed on; a consult with a price and no share (a doctor paid by the hour) cannot.
- `Support/FeeDifferencePurpose`: one purpose for two things. The id of a basket names either an open due that is paid alone, or a pass whose difference is paid now.
- `Actions/Wallet/AskWalletPayout`: the only way money leaves a wallet for the outside. First the open dues, then back to the cards and bKash numbers the money came from (`Support/WalletOut`), and only the rest to an account. What goes to an account stays in the wallet until two people have agreed, and is paid by hand after `payouts.bank_change_cooloff_hours`. The owner can stop it without the PIN.
- `Actions/Wallet/AdjustWallet` and `Actions/Dues/WaiveDue`: goodwill, a mistake taken out again, a due that is let go. They count in one sum of 24 hours with the refunds by hand (`TwoPeople::needsSecond`). The reason stands in the row, never in the audit log.
- `Jobs/WipePayoutAccountsJob`: the account of a payout goes `retention.payout_accounts.days` after its end; the last four digits stay.

## The money of a doctor and the files of the bank (WP-13c)

- `Actions/Earnings/PlanReleases`: writes when a share becomes ready, or that it needs a decision. `ReleaseEarning`: the only way from "waiting" to "ready", once a night by `Jobs/ReleaseEarningsJob`. `LeftShare`: the doctor did not come and the rule left something; two people say who gets it (`Support/LeftShares` is the list).
- `Contracts/EarningHolds`: does a complaint hold the share of this consult back? Empty here (`Support/NoEarningHolds`); the Support module binds `SharesHeldByComplaints`. No page of a doctor ever says which consult is held.
- `Actions/Earnings/PayShift`: the hours of a closed shift, once per shift and doctor. `Contracts/DutyHours` tells the hours; the Doctors module binds it.
- `Actions/Withdrawals`: a doctor asks, finance decides, the doctor takes it back until it lies in a batch. The approval holds the ready balance and reads it again.
- `Actions/Payouts`: `MakeBatch` (whole or not at all) > `ApproveBatch` (another person) > `PayItem` with the number of the bank, or `ItemFailed` with a second person. The locks go doctor, request, batch, items, balance; `Support/PayoutRows` takes them, never write your own order.
- `Support/PayoutChecks`: why a doctor may not be paid now. `StopPayouts` and `LiftPayoutHold`: the stop, and two people who lift it.
- `Contracts/DoctorPayees` and `Contracts/PayoutAccount`: the account of a doctor, read by this module only when a batch is made and on the page of finance; an item keeps its own copy, so a later change turns no payment round.
- `Contracts/DoctorPayouts`: what the Doctors module asks before it touches the account of a doctor.
- `Actions/Withdrawals/LastPayout` and `Actions/Payouts/LeftAccount`: a doctor who has left has no login role any more. Finance starts the last payout, or types another account and says how the person was checked; a second person agrees each time. `Support/LeftAccountChecks` says why not now: whoever moved the number or reset the second step has no hand in it, and after a moved number the waiting time runs first. Once the working data is gone or nothing is owed, no account is written any more.
- `Actions/Payouts/ReadItemAccount` and `LeftAccount::read`: the whole number of an account, one at a time, after the PIN, with a line in the audit trail. Every list shows the last four digits, and `WaitingRows` does not even decrypt for whoever may not answer. The number of a question leaves its row with the answer, when its time is over, and with the working data of the doctor.
- `Actions/Bank/ImportBankFile`: a file as a whole or not at all, once, and one entry for it. `Core/Sheets/SheetReader` reads CSV and XLSX as text: no formula, no entity, no file that grows while it is unpacked. `Support/MatchBankRows` finds the payment or the refund of a line. A file never changes a payment; it asks the bank again.
- `Support/KnownBankLines`: the same report saved in another way is another file and the same money. So the lines are compared (number, sum, fee, day), and a file with a line that an earlier file had is refused as a whole and names it. The last wall is `settlement_rows_once_unique`; `repeat_no` counts equal lines inside one file.
- `Actions/Bank/SolveDifference`: a sentence ends a difference. No money moves by it, and the same numbers are not shown again.

## Discounts (WP-14a)

- `Contracts/Discounts`: what comes off a price, put aside, taken and given back. The Perks module binds it; without it nothing comes off (`Support/NoDiscounts`). `Support/BasketDiscounts` is the one place that calls it, inside the transaction of the basket.
- We bear every discount ourselves: the share of a doctor is always counted on the list price (`checkouts.subtotal_taka`). Accounts: 5100 step and tier, 5105 code, 5130 tokens. A due is never paid with a discount.
- `Contracts/PerkTerms`: what the office wants to switch on, for the page where a second person agrees. It gets the request as `Contracts/AskedTerms`, never the row itself.
- `Contracts/BasketSums`: the sums and the payer of a basket, for a module that may not read our tables.
- `Contracts/ConsultFinal`: told by the Calls module when a consult has its outcome.
- `Support/DoctorSignal`: many consults with a discount at one doctor, for the person who approves a withdrawal. It decides nothing.

## Money for the dashboard and the reports (WP-24)

- `Contracts/MoneyFigures`: the one reader of the books for sums of a time. It says what each account and each kind of entry is; a new account or kind needs its place there, or `MoneyFiguresTest` is red. Numbers: paid, back, newly owed, the parts of the doctors, the partners and us. Always: paid + owed = back + doctors + partners + ours.

## Paying beside a health worker (WP-24 decision 26)

- `routes/hw-pay.php`, `PayBesideController`: the payer is the login of the patient, the way is the page of the bank alone. A wallet, a token or a code has no way in, whatever is sent.
- The payment settles like every other one, also when the session ended meanwhile. `Support/WayBack` sends a browser that comes back from the bank to `payments/{payment}/back`, which asks who is there: the patient or the worker.
