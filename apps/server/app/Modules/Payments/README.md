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
