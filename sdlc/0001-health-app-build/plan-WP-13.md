# Plan: WP-13 Payments (sandbox): checkout, ledger, refunds, wallet, dues, receipts, payouts, reconciliation

- Change id: 0001-health-app-build, WP-13 (reads build-readiness.md sections 3 to 9; requirements.md M08, BR-08, BR-11, DR-07, DR-12, CR-08, CR-26, CR-28; spec/01 to spec/08; plan-WP-04, 05, 08, 11, 12; the repo CLAUDE.md; the built code on `plan/wp-12` 69233422)
- Status: DRAFT, written 24 Dec 2026. Next: an independent review, then Joy's answers, then "accept plan"
- Branches: `wp/13a-pay`, `wp/13b-wallet-dues`, `wp/13c-payouts`, each cut from `main` after the one before is merged. 13a needs WP-12a on `main`; its queue half needs 12b
- Size: L (build-readiness.md l.103), so **three pull requests**:
  - **13a, money in and money back:** the price step, the bank page, the bank's answer, the ledger, the wallet as a way to pay, refunds, receipts
  - **13b, the patient's own balance:** wallet page, wallet money out, dues, the fee difference of a pass (CR-08)
  - **13c, the doctor's money and the bank's report:** earnings, withdrawals, payout batches, duty hours, settlement file, list of differences
- Code paths are under `apps/server` unless they say otherwise. "l." is a line number at 69233422. A migration is named by its number (000910 = `2026_12_13_000910`)

## What you get at the end (plain words)

Your three questions stand near the end, each with a default. Under them stands what we settled without asking. The questions for the accountant and the lawyer are apart. Everything runs on the free test bank of SSLCommerz. **No real taka can move in this package.** Real money needs a contract, a lawyer's yes and a separate decision of yours.

**Pay.** After the form and the consent the patient sees the price line by line: the fee, an open due from an earlier consult, what the wallet pays, what is left. They press "pay" and go to the page of the bank (SSLCommerz), where they choose card, bKash or Nagad. We never see or store a card number.

**We never believe the browser.** When the patient comes back, our page says "we are checking". Our server asks the bank itself. Only the bank's answer to our own question makes a booking paid. It works also when the patient closes the phone, when the answer comes twice, or when it comes hours later.

**Paid too late.** If the kept time has run out and is still free, the patient gets it. If somebody else has it, all the money goes back by itself, the patient is told, and the page offers other times.

**Money back.** When a rule says so (a cancel in time, the doctor did not come, nobody took the patient), the money goes back without anybody pressing a button. After a cancel the patient chooses: to the card or bKash they paid with, or into the wallet, where they can use it at once. The page shows where the money is: "decided", "sent to the bank", "done". The bank says 5 to 7 working days.

**A person can also give money back** (finance or admin), all or a part, with a reason. Above 2,000 taka a second person must agree. Nobody can do it for themselves or their own family.

**Wallet.** The patient sees the balance and every movement. It is the patient's money that we keep for them. It is never counted as our income. You cannot load money into it; it holds only money that came back.

**Dearer or cheaper doctor.** When a consult is passed on to a cheaper doctor, the difference goes into the wallet. With a dearer doctor the patient sees the new price first. Then they pay from the wallet, pay the rest now, or keep it as a due. An open due is added to the next booking. This package builds the money side; the doctor's button comes with WP-19.

**Receipts.** Each payment has a receipt as a PDF, in Bangla or English, with its own number and no gaps between the numbers. Each refund has a credit note.

**For the doctor.** One page: earned and waiting, ready to withdraw, already paid. They ask for a withdrawal when at least 1,000 taka are ready. They enter their bank or bKash account themselves, with a second check.

**For finance.** Approve withdrawals and put them in a batch. A second person approves the batch. The money is sent by hand from the company's bank and the reference is typed in. Nobody approves their own payout. If the bank account was changed in the last two days, nothing goes out.

**Every day the books are compared with the bank.** Each night the computer asks the bank about the payments of the last days. Finance also loads the bank's file. What does not agree stands on one list until a person has solved it: "the bank has it, we do not", "we have it, the bank does not", "another amount", "twice".

**Said plainly, what still waits.** Coupons, tokens and discounts are WP-14. The doctor's share is released after the call has ended, and there is no call before WP-16: until then the page shows earnings as "waiting". SMS about money comes with WP-15. The apps come later and use the same rules.

## Requirements and layers

- **13a builds:** FR-PAY-01, 02 (both money models), 03, 05, 08; the use of the wallet in FR-PAY-04; the money half of FR-BKG-05 and FR-BKG-12; the nightly half of FR-PAY-06
- **13b builds:** FR-PAY-04 (page, movements, money out), FR-PAY-11
- **13c builds:** FR-PAY-06 (file, list), FR-PAY-07, FR-PAY-10, FR-DPT-05; pay for duty hours (plan-WP-11 l.614)
- **Screens:** WB-19 (step "pay") and WB-20 (spec/06 l.291, 292), the money parts of WB-32 (l.304), on the web also what PA-82 shows; DC-23, DC-24 (l.334, 335); AD-41 to AD-47 (l.415 to 421), AD-75 (l.469); DOC-02, DOC-03, DOC-06
- **Flows:** FL-26, FL-27, FL-28, the money of FL-57 and FL-58, FL-05 steps 8 to 9b
- **Layers:** 6 migrations, module `Payments` (Actions, jobs, policies, routes), one outside service behind a contract, web, console, admin and API controllers, a PDF maker, sample data, tests

### Not in WP-13, and who builds it

| What | Owner |
|---|---|
| Coupons, tokens, loyalty, perks (FR-PAY-12, FR-BNC-*). The price lines and the posting rules leave the places for them | WP-14 |
| SMS, push and mail about money | WP-15. Here: the notice inside the app |
| The end of the consult; "not enough service" (FR-CALL-04) | WP-16, through the door `RefundDoor` with the reason `call_not_enough` |
| The doctor's button "pass on" and the page that moves the booking | WP-19. It calls `PassMoney` (Interfaces) |
| Packages, plans, partner orders, doctor chat as things to buy | WP-20 (chat), WP-22. They implement `CheckoutPurpose` |
| Reports, exports as a file, the reminder that a batch is due | WP-24. Here: plain working pages for finance |
| Direct bKash and Nagad (FR-PAY-09, "could") | not planned; the contract `PaymentGateway` leaves the door |
| Deleting money rows after `retention.finance.years` (7) | WP-26. The database refuses such a delete today (000910 l.172, l.316, l.500) |
| A real store with real money | a decision of Joy after the lawyer and the accountant (last section) |

## What stands today (read in the code)

- **Ledger.** `Core/Ledger/LedgerPoster.php`: `post()` writes one balanced entry and its balances in one transaction; `reverse()` is for posting mistakes and never for refunds. Balances are locked in the order of the account ids. Two accounts may go below zero: gateway clearing and doctor available (l.26, and the trigger `2026_12_10_000700` l.196 to 208). Entries and lines refuse UPDATE and DELETE. **One entry per (book, kind, source)**: `2026_12_13_001100` l.57. That unique index is our strongest guard against booking the same money twice; every new kind of entry uses it
- **Chart of accounts:** `Core/Ledger/ChartOfAccounts.php` l.27 to 51, 23 codes. **Kinds of entries:** `Core/Ledger/EntryKind.php`, 18 words; the database CHECK holds the same list
- **Money helper:** `Core/Money/Money.php`: `timesBasisPoints` l.75 (half up), `split` l.108. Whole taka in integers; no float
- **Checkouts** (000900): states `open`, `awaiting_payment`, `paid`, `free`, `expired`, `cancelled`, `refunded`, `partially_refunded`; the total is checked (l.120); paid means cash + wallet = total (l.131); a paid basket is frozen; at commit the payments must add up to the total, the dues inside must be paid, **and a booking checkout is refused while the person has any open due** (`checkouts_settle_check` l.246 ff)
- **Payments** (000910 l.63): `tran_id` unique; a paid one never goes back; a second payment that would pass the total must carry `late_after_hold` (`payments_total_guard` l.142). `failed` may still become `paid`: right, the bank's truth may come late. There is no state "held for a look"
- **`payment_events`** (l.190): the diary of the gateway, append-only; sources `ipn`, `return_url`, `validation`, `status_query`, `refund_api`
- **Refunds** (l.208): born `requested`, then `approved`, `initiated`, `succeeded` or `failed`; a failed one is tried again as a NEW row; one live refund per automatic cause (l.266); live refunds never pass the money paid
- **Dues** (l.421): `open` to `paid` or `waived`; one per pass; never deleted
- **Receipts and invoices** (000920): counters per kind and year, only up by one; one receipt per payment, one credit note per refund. Lines and header are NOT frozen after issue (plan-WP-04 l.188 leaves it to us)
- **Payouts** (000930): `withdrawal_requests` (one open per doctor), `payout_runs` (approver is not the maker, l.114), `payout_items`, `settlement_imports` l.348, `settlement_rows` l.371
- **Pass of a consult** (`2026_12_14_001310` l.50 ff): `booking_interventions` with old and new fee, difference, decision, settlement word; it needs a support task, so only WP-19 can make one
- **Prices:** `Payments/Contracts/FeeLookup` (WP-11); a booking carries `fee_taka`, `platform_fee_bp`, `fee_schedule_id` for ever
- **What WP-12 hands over** (its Interfaces): the contract `PaymentDoor`; `ConfirmBooking`, the only door to a confirmed booking, with five answers; `refund_bp`, `refund_reason`, `refund_decided_at` on a booking that owes money; `refund_settled_at` for us to stamp
- **The doctor's payment account:** `doctors.payout_account_enc` exists, encrypted, and no Action writes it. WP-11 sends `DoctorPhoneChanged(..., withSecondStepReset)` for our payout hold (plan-WP-11 l.653)
- **Settings are there:** `payments.*`, `refunds.*`, `payouts.*`, `dues.*`, `documents.*`, `money.two_person_threshold_taka` (2,000), `rate_limits.webhooks` (300 a minute). **Rights:** the rows `payments.*` in `permission-matrix.php` l.593 to 695
- **Missing:** every Action except the fee ones, every route, a client for the gateway, a PDF maker (none in `composer.json`), a queue for urgent work (12b adds `critical`; 13a adds it if 12b is not there)

**Four places where the built database would stop honest money.** Found while planning. Each gets a failing test first and a repair in 013005 or 013010:

| # | What happens today | Repair |
|---|---|---|
| G1 | A patient pays 500 by card and chooses the wallet for the refund. `refunds_assert_covered` (l.336) refuses: "more than the wallet used" (0). The same guard refuses every difference of a cheaper doctor (posting row 18e of spec/02) | the wallet cap counts only for refunds "to the original method". The cap on the whole amount stays |
| G2 | A due is raised (a pass) while another booking of the person waits at the bank. The payment arrives, the settle check finds an open due and refuses the commit. **The bank has the money and we have no row** | the check looks at the dues this basket holds, and at dues that were open when the basket was made and that no other basket holds |
| G3 | A payment that the bank marks as risky has no state | state `on_hold` with a reason; may become `paid`; never deleted |
| G4 | A late payment can go back only to the card. If that card is closed, the money can go nowhere | it may go to the wallet, but only as a second try after a failed one, and never above that payment |

## The bank's side: SSLCommerz as documented today

Read on 24 Dec 2026. The page https://developer.sslcommerz.com/doc/v4/ answers our reader with 403, so it was read through its copy in context7 (`/websites/developer_sslcommerz_doc_v4`). The hash rule comes from the code of their own library on GitHub (`sslcommerz/SSLCommerz-Laravel`, `SslCommerzNotification.php`). The FAQ is https://sslcommerz.com/faq/.

| Point | What the page says | What we do |
|---|---|---|
| Open a session | POST `gwprocess/v4/api.php`, host `sandbox.sslcommerz.com`; amount 10.00 to 500000.00; `tran_id` at most 30 characters; three return addresses; answers with the address of the bank page and a `sessionkey` | `tran_id` = 26 random characters. The session key is kept |
| Expiry of a session | no field for it in the list of parameters | spec/05 hoped for one. **We found none**, so a late payment is a normal case and not an accident |
| Notice from server to server (IPN) | "not mandatory" and "very important"; VALID, FAILED, CANCELLED, EXPIRED, UNATTEMPTED; without the customer's session | a hint to go and ask. Never proof |
| Validation | `validationserverAPI.php` with `val_id`; VALID, VALIDATED (asked before), INVALID_TRANSACTION | the proof |
| Ask by our number | `merchantTransIDvalidationAPI.php` with `tran_id`; may answer with several tries for one number | the proof when no notice ever came |
| Risk | `risk_level` 1: hold the service and look at the customer | payment `on_hold` |
| Refund | same address, with `bank_tran_id`, amount and `refund_trans_id` (at most 30 characters, **a must since 24 Feb 2025**); answers `success`, `failed`, `processing`; asked again with `refund_ref_id` | our number for a refund is stored before the call and never changes |
| What the bank keeps | `store_amount`, with paisa | kept in paisa in the rows of the bank's file |
| Real store | needs our server's address registered; notices come from fixed addresses | the setting `payments.sslcommerz_ipn_ips` exists; empty today |
| Safe line | TLS 1.2 or higher. Their sample code switches the check of the certificate off "if you run from local PC" | the check stays on everywhere, with a test |
| Test cards | the printed end date is 12/25, which is past | step 0 tries a later one |
| Time for a refund | 5 to 7 working days (FAQ) | shown to the patient. A guideline of 2021 names 10 days (see Law) |
| Bank's report | a download in their panel under "Accounting" (FAQ). **Its columns are not published** | our reader takes a map of columns; the first real file fixes it |

**The proof of a payment is five equal things:** the state is VALID or VALIDATED; `tran_id` is ours; the currency is BDT in both fields (`currency`, `currency_type`); the amount is equal to the paisa; the risk is 0. Their own library accepts a difference below 1 taka. Ours accepts none.

## Database first

### What is added (6 migrations, sorted after WP-12)

Every time is `timestampTz(..., 6)`, every function `CREATE OR REPLACE`, every CHECK is written so that a NULL does not slip through, every foreign key has its index.

**`2026_12_24_013000` accounts and kinds (13a).** New codes: `2210-refunds-owed` (liability: money that is not ours and must go back), `2220-patient-wallet-held` (liability, per user: wallet money put aside for a payment that is under way), `5140-duty-hours` and `5150-goodwill` (expenses). New kinds: `wallet_held`, `wallet_released`, `payment_unused`, `refund_sent`, `due_netted`, `shift_pay`, `wallet_adjusted`, `wallet_payout`, `wallet_payout_sent`. The CHECK, `EntryKind` and `ChartOfAccounts` change together.

**`013005` payments (13a).**

| Column or rule | Shape | Why |
|---|---|---|
| `payments.status` | + `on_hold` | G3 |
| `hold_reason` | text NULL: `risk`, `amount`, `currency` | why a person must look. Needed while `on_hold` |
| `confirmed_paisa` | bigint NULL, >= 0 | what the bank says it took. In an honest payment = amount x 100 |
| `session_key` | text NULL | to ask the bank by session |
| `unused_reason` | text NULL: `too_late`, `cancelled_before`, `paid_twice`, `basket_changed`, `held_refused` | why paid money buys nothing. CHECK: a paid payment has it exactly when `late_after_hold` is set |
| `unused_entry_id` | uuid NULL, UNIQUE, FK | the entry "the bank has it, we owe it" |
| `next_check_at`, `checks` | timestamptz(6) NULL; smallint | when to ask the bank again |
| one open attempt | UNIQUE (checkout_id) WHERE status IN (`initiated`, `pending`) | two taps, one bank page |
| `payments_guard`, `payments_delete_guard` | widened for `on_hold` | a held payment is money too |

**`013010` refunds, dues, receipts (13a).**

| Column or rule | Shape | Why |
|---|---|---|
| `refunds.reason_code` | + `doctor_unavailable`, `queue_left`, `office_cancel`, `patient_no_show` (plan-WP-12 decision 29), `paid_twice`, `held_refused`, `basket_changed` | |
| `gateway_refund_no` | text NULL, UNIQUE, at most 30 characters; needed before `initiated` when cash moves; then frozen | the number the bank knows. Written BEFORE the call |
| `retry_of_id` | uuid NULL, UNIQUE, FK refunds | a failed try has one follower. The debt stays, only the way is new |
| `sent_entry_id` | uuid NULL, UNIQUE, FK | the second entry, when the bank says "done" |
| `second_person_needed` | boolean NOT NULL | fixed when the row is born; a changed setting changes nothing |
| `refunds_two_people` | trigger: with `second_person_needed` the approver is set and is not the asker; a human asker or approver is never the payer | holds also without our code |
| `next_check_at`, `checks` | as above | a refund that stays "processing" |
| G1, G4 | new bodies of `refunds_assert_covered` and `refunds_money_guard` | |
| `patient_dues.status` | + `netted` (paid by the refund of the same booking), needs `settled_entry_id` | decision 27 |
| `patient_dues.in_checkout_id` | uuid NULL, FK checkouts | the basket that holds this due |
| G2 | new body of `checkouts_settle_check` | |
| `bookings.refund_to` | text NULL: `original_method`, `wallet` | the patient's choice in the cancel dialog; WP-12's `CancelBooking` gets this one field |
| issued papers are frozen | triggers on `invoices` (only `pdf_file_id` may be filled, once) and `invoice_lines` | a paper that somebody holds never changes |
| receipt without a payment row | UNIQUE (checkout_id) WHERE kind = `receipt` AND payment_id IS NULL | a basket paid by wallet alone (RT-45) |

**`013015` earnings and differences (13a; its nightly job writes the second one, 13c shows both).**
- NEW `doctor_earnings`: `doctor_id`, `kind` (`consult`, `shift`), `booking_id` (consult only), `duty_shift_id` (shift only), `share_taka` >= 0, `clawed_back_taka` between 0 and the share, `earned_at`, `release_at` NULL, `released_at` NULL, `ended_at` NULL (the booking went to another doctor), `posted_entry_id`, `released_entry_id`. UNIQUE (booking_id) WHERE kind = `consult` AND ended_at IS NULL; UNIQUE (duty_shift_id, doctor_id). A trigger: the share never changes, the claw-back only grows. Without this table nobody could say which bookings a doctor's balance is made of
- NEW `money_differences`: `kind` (decision 41), `payment_id`, `refund_id`, `settlement_row_id`, `ledger_account_id` (one at least), `expected_paisa`, `found_paisa`, `found_at`, `last_seen_at`, `status` (`open`, `solved`, `gone`), `solved_by`, `solved_at`, `note` (10 characters or more when solved). One open row per kind and subject

**`013020` two people, holds, wallet money out (13b).**
- NEW `money_approvals`: `kind` (`due_waiver`, `wallet_adjustment`, `wallet_payout`, `held_payment`, `payout_hold_lift`), `subject_id`, `amount_taka`, `beneficiary_user_id` NULL, `reason` (10 characters or more), `payload_hash`, `requested_by`, `status` (`pending`, `approved`, `refused`, `expired`, `cancelled`), `decided_by`, `decided_at`. CHECKs: the decider is not the asker; neither is the beneficiary. One pending per kind and subject. The pattern is `staff_approvals` (`2026_12_19_009100` l.37 to 76); that table knows only a staff member as its target
- NEW `wallet_payouts`: `user_id`, `amount_taka` > 0, `account_enc`, `account_last4`, `status` (`requested`, `approved`, `paid`, `refused`, `failed`), two entry ids, `reference`. One open per user
- `payout_holds` (used by 13c): `doctor_id`, `reason` (`recovery_paired`, `by_hand`), `opened_at`, `opened_by` NULL, `lifted_at`, `lifted_by`, `lift_note`; one open row per doctor and reason
- `payout_items` + `account_enc`, `account_last4`: copied when the batch is made, so a later change cannot redirect it. `doctors` + `payout_account_changed_at`

**`013025` the bank's file (13c).** `settlement_rows` + `amount_paisa`, `fee_paisa`, `kind` (`payment`, `refund`). `settlement_imports` + `file_sha256` UNIQUE, `journal_entry_id` UNIQUE, `net_paisa`.

**Rows that exist already.** Rows come from factories and sample data only; no real money exists anywhere. `second_person_needed` is filled with "no" before it becomes NOT NULL. A checkout with two open attempts stops the migration with the ids. Each migration runs up, down, up on a database WITH rows of every state; what `down()` refuses stands under Rollback.

### Every real query and its index

| # | Query | Index |
|---|---|---|
| Q1 | the payment of a `tran_id` | `payments_tran_id_unique` (is there) |
| Q2 | payments and refunds to ask the bank about | NEW (next_check_at) WHERE next_check_at IS NOT NULL, on both tables |
| Q3 | the open attempt of a basket | the new partial UNIQUE |
| Q4 | the basket of a booking | `checkouts_purpose_index` (is there) |
| Q5 | bookings that owe money | `bookings_refund_due_index` (WP-12, 012000) |
| Q6 | my payments, newest first, with a cursor; refunds of one payer in 24 hours | NEW checkouts (payer_user_id, created_at DESC, id DESC); it takes the place of `checkouts_payer_user_id_index` |
| Q7 | movements of a wallet, newest first | `journal_lines_account_entry_index` (`000700` l.86) read backwards; entry ids are made by `Str::uuid7()`, so they stand in the order of time |
| Q8 | open dues of a person | `patient_dues_open_index` (is there) |
| Q9 | lists of finance: held payments, refunds, dues, withdrawals, batches | NEW payments (created_at) WHERE status = `on_hold`; the other four are there (`refunds_queue_index`, `patient_dues_status_index`, `withdrawal_requests_status_index`, `payout_runs_status_index`) |
| Q10 | earnings to release | NEW doctor_earnings (release_at) WHERE released_at IS NULL AND release_at IS NOT NULL |
| Q11 | earnings of a doctor | NEW doctor_earnings (doctor_id, earned_at DESC, id DESC) |
| Q12 | paid payments of some days: to compare, and to find those without a receipt | NEW payments (paid_at) WHERE status IN (`paid`, `partially_refunded`, `refunded`) |
| Q13 | papers without a PDF | NEW invoices (issued_at) WHERE pdf_file_id IS NULL |
| Q14 | open differences, oldest first | NEW money_differences (found_at) WHERE status = `open` |

Nothing of this is measured yet. The builders measure each one on a filled database, as WP-12 did, and paste the numbers.

### What breaks as we grow

- **Our guess for the start is 100 paid bookings a day.** At 10 times nothing here is slow.
- **At 100 times (10,000 a day)** every payment writes the same two balance rows (gateway clearing, consult revenue), one after the other. If a settle holds them for 20 ms, the ceiling is about 50 a second; a busy hour needs one or two. The way out is written down and not built: split a shared account into eight rows and add them up in the reader.
- **No call to the bank is ever made while a row is locked.** That keeps the ceiling high. A test watches it.
- The nightly question to the bank asks payment by payment. The job has a daily limit (setting) and says so when it reaches it; from then on the file does the work.
- `payment_events` and `journal_lines` stay for seven years, about 20 rows a booking. At 100 times that is some 70 million rows a year. Partition by year is the step then.
