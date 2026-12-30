# Plan: WP-13 Payments (sandbox): checkout, ledger, refunds, wallet, dues, receipts, payouts, reconciliation

- Change id: 0001-health-app-build, WP-13 (reads build-readiness.md sections 3 to 9; requirements.md M08, BR-08, BR-11, DR-07, DR-12, CR-08, CR-26, CR-28; spec/01 to spec/08; plan-WP-04, 05, 08, 11, 12; the repo CLAUDE.md; the built code on `plan/wp-12` 10e45732)
- Status: **ACCEPTED 26 Dec 2026** (Joy, 26 Dec 2026, on "default, accept plan 13, 14, 15, 16 and 17": "default, make sure in future scaleable and changeable"). What follows is the state before that word. DRAFT, reviewed twice. Review R1 (30 findings) and the second reading R2 (0 blocker, 3 high, 6 medium, 7 low) are folded in: tables at the end. The money rules were played by a model, the guards tried on a database with a real way back (`H:/WORK/AZMION/wp08-scratch/p13/`). WP-12 is accepted with all defaults. Next: the lead checks the R2 edits, then Joy's answers to the three questions, then "accept plan"
- Branches: `wp/13a-pay`, `wp/13b-wallet-dues`, `wp/13c-payouts`, each cut from `main` after the one before is merged. 13a needs WP-12a on `main`; its queue `payments` is its own (12), so nothing of 13a waits for the queue `critical` of 12b
- Size: L (build-readiness.md l.103), so **three pull requests**:
  - **13a, money in and money back:** the price step, the bank page, the bank's answer, the ledger, the wallet as a way to pay, refunds, receipts
  - **13b, the patient's own balance:** wallet page, wallet money out, dues, the fee difference of a pass (CR-08)
  - **13c, the doctor's money and the bank's report:** earnings, withdrawals, payout batches, duty hours, settlement file, list of differences
- Code paths are under `apps/server` unless they say otherwise. "l." is a line number at 10e45732. A migration is named by its number (000910 = `2026_12_13_000910`)

## What you get at the end (plain words)

Your three questions stand near the end, each with a default. Under them stands what we settled without asking. The questions for the accountant and the lawyer are apart. Everything runs on the free test bank of SSLCommerz. **No real taka can move in this package.** Real money needs a contract, a lawyer's yes and a separate decision of yours.

**Pay.** After the form and the consent the patient sees the price line by line: the fee, an open due from an earlier consult, what the wallet pays, what is left. They press "pay" and go to the page of the bank (SSLCommerz), where they choose card, bKash or Nagad. We never see or store a card number.

**We never believe the browser.** When the patient comes back, our page says "we are checking". Our server asks the bank itself. Only the bank's answer to our own question makes a booking paid. It works also when the patient closes the phone, when the answer comes twice, or when it comes hours later.

**Paid too late.** If the kept time has run out and is still free, the patient gets it. If somebody else has it, all the money goes back by itself, the patient is told, and the page offers other times.

**Money back.** When a rule says so (a cancel in time, the doctor did not come, nobody took the patient), the money goes back without anybody pressing a button. After a cancel the patient chooses: to the card or bKash they paid with, or into the wallet, where they can use it at once. The page shows where the money is: "decided", "sent to the bank", "done". The bank says 5 to 7 working days.

**A person can also give money back** (finance or admin), all or a part, with a reason. Above 2,000 taka a second person must agree. Nobody can do it for themselves or their own family.

**Wallet.** The patient sees the balance and every movement. It is the patient's money that we keep for them. It is never counted as our income. You cannot load money into it; it holds only money that came back. It can be taken out again: first to the card or bKash it came from.

**Dearer or cheaper doctor.** When a consult is passed on to a cheaper doctor, the difference goes into the wallet. With a dearer doctor the patient sees the new price first. Then they pay from the wallet, pay the rest now, or keep it as a due. An open due is added to the next booking. If money of the same consult has to go back, the due is settled first. This package builds the money side; the doctor's button comes with WP-19.

**Receipts.** Each payment has a receipt as a PDF, in Bangla or English, with its own number and no gaps between the numbers. Each refund has a credit note.

**For the doctor.** One page: earned and waiting, ready to withdraw, already paid. They ask for a withdrawal when at least 1,000 taka are ready. They enter their bank or bKash account themselves, with a second check.

**For finance.** Approve withdrawals and put them in a batch. A second person approves the batch. The money is sent by hand from the company's bank and the reference is typed in. Nobody approves their own payout. If the bank account was changed in the last two days, nothing goes out.

**Every day the books are compared with the bank.** Each night the computer asks the bank about the payments of the last days. Finance also loads the bank's file. What does not agree stands on one list until a person has solved it: "the bank has it, we do not", "we have it, the bank does not", "another amount", "twice".

**Said plainly, what still waits.** Coupons, tokens and discounts are WP-14. The doctor's share is released after the call has ended, and there is no call before WP-16: until then the page shows earnings as "waiting" (only the share of a late cancel becomes ready). SMS about money comes with WP-15. The apps come later and use the same rules.

## What can be changed without a rebuild (plain words)

Joy's condition of 26 Dec 2026 is that this must scale and stay changeable. So this is how hard each change is:

- **By a setting, at once, by an admin:** stop and start all new payments (`payments.enabled`), our share of a fee, how money goes back, from which sum a second person must agree, how long a doctor's money waits, the smallest withdrawal, whether a due is allowed and how high, the letters in front of a receipt number, the name and address on a receipt
- **By a row of data:** the fee of a doctor or a speciality, a hold on the payouts of one doctor, the map of columns of the bank's file
- **By one class, one line in two CHECKs and one account, a few days:** another payment company beside SSLCommerz. It names its own smallest sum and its own account in the books (2), and old payments stay with the company that took them
- **Hard on purpose, only with a programmer, a migration and a new look by the accountant:** the accounts, the kinds of entries, the states of a payment, whole taka, papers that never change. This is money and law; easy to change would mean easy to break
- **Said honestly:** a second country is a rewrite, not a setting (taka only, the time of Dhaka, this bank, this tax); we would set up a separate installation for it. The same holds for a second company: there is one set of books and one series of receipt numbers

What has to be done when we grow stands in the table "When we grow" at the end.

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
| The end of the consult; "not enough service" (FR-CALL-04) | WP-16, through the door `RefundDoor` with the reasons `call_not_enough` and `consent_refused`. A third word, `call_not_started` (no call came about, WP-16 "Every end" row 4: all back), this package adds to `refunds_reason_code_check` and to its table of rules |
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
- **Missing:** every Action except the fee ones, every route, a client for the gateway, a PDF maker (none in `composer.json`), a queue for talking to the bank (13a adds `payments`, decision 12; the queue `critical` of 12b is not used here)

**Six places where the built database stops honest money, and one where it lets money get stuck.** Each was tried on a database of its own (`dorodi_test_p13`: 102 built migrations, real commits), first as built, then with the repairs as draft SQL. Everything lies in `H:/WORK/AZMION/wp08-scratch/p13/`: `guards.php`, `repair.sql`, `down.sql`, `trial2.txt` (122 cases, all as expected: 25 on the built schema, 2 on the first draft to see the hole of R2-M2, 83 with the repairs, 12 on the way back with a real `migrate:rollback`). One connection, one migration in the place of six; not in the draft: `money_approvals`, `money_differences`, `doctor_earnings`, `refund_requests`, `unused_reason`, `unused_entry_id`, `debt_entry_id`, the new accounts. The build writes a failing test first; the repairs go into 013000 to 013010:

| # | What happens today | Repair |
|---|---|---|
| G1 | 500 paid by card, the patient wants it in the wallet. `refunds_assert_covered` (l.336) refuses: "more than the wallet used" (0). It also refuses each difference of a cheaper doctor | a refund says where its money CAME from (`from_payment_taka`, the rest is wallet money). The caps look at that, no longer at where it goes |
| G2 | A due arises (a pass) while another booking of the person waits at the bank. The money comes, `checkouts_settle_check` (000900 l.246) finds the open due and refuses. **The bank has the money, our books do not show it** | open dues are asked for where the money goes TO the bank: at each new attempt (INSERT of a payment row), and once when a basket closes without the bank. When the money comes, only the dues inside the basket count |
| G3 | A payment that the bank marks as risky has no state: `on_hold` is refused by `payments_status_check` (000910 l.90) | `on_hold` with a reason; from there only to `paid` or `closed` |
| G4 | A late payment can go back only to the card (`refunds_money_guard` l.375). If the card is closed, the money can go nowhere | into the wallet after a failed try. Never above that payment |
| G5 | 500 for the first doctor and 100 for the dearer one are two baskets. The doctor does not come: `refunds_one_live_per_cause_unique` (l.266) refuses the second row, nothing goes back, the job tries for ever | unique on (reason_code, cause_ref, checkout_id): one debt, one row per basket |
| G6 | `1000-bank` may not go below zero (`LedgerPoster` l.26, trigger 000700 l.196). The first money we pay out by hand is refused as long as no bank file was read, because the books do not know what the company had before | `1000-bank` joins the two accounts that may |
| M4 | A basket paid by the wallet alone may be closed as `free`; then its money can never come back | CHECK: `free` needs `wallet_used_taka` = 0; such a basket is `paid` |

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

**`2026_12_24_013000` accounts and kinds (13a).** New codes: `2210-refunds-owed` (liability: money that is not ours and must go back), `2220-patient-wallet-held` (liability, per user: wallet money put aside for a payment that is under way), `5140-duty-hours` and `5150-goodwill` (expenses). New kinds: `wallet_held`, `wallet_released`, `payment_unused`, `refund_sent`, `shift_pay`, `wallet_adjusted`, `wallet_payout`, `wallet_payout_sent`, `wallet_payout_failed`. G6. The CHECK, `EntryKind` and `ChartOfAccounts` change together.
- `journal_lines` + `occurred_at` timestamptz(6) NOT NULL: the time of the entry, copied onto each of its lines from the first day, so that the lines can be split by year later without touching one old row. `LedgerPoster` writes it. The built trigger `journal_lines_same_transaction` (000700 l.123) reads the entry already; it now also fills the time in when a line comes without it (so the old code and the old tests go on working) and refuses a time that is not the one of the entry. Rows that exist are filled inside the migration: the trigger `journal_lines_append_only` is switched off for that one statement and on again in the same transaction, and a test proves that it is on afterwards

**`013005` payments (13a).**

| Column or rule | Shape | Why |
|---|---|---|
| `payments.status` | + `on_hold`, `closed` | G3. `closed` = a person has decided and nothing in whole taka is left (15). It is the end: no news, no question, no other state. `payments_guard` and `payments_delete_guard` are widened: a held or closed payment was money too |
| `payments.gateway` | + `practice` | the built CHECK knows `sslcommerz` only. A row of the practice bank says what it is; the question to the real bank and the file never touch it |
| `hold_reason` | text NULL: `risk`, `amount`, `currency` | why a person must look. Needed while `on_hold`; once set it never changes |
| `confirmed_paisa` | bigint NULL, >= 0, never changes once set; needed while `on_hold` | what the bank says it took (0 for another currency). CHECK for every paid payment, whatever the reason: empty, or equal to `amount_taka` x 100; only unused money may be written smaller. CHECK: `closed` only below 1 taka |
| `session_key`, `page_address_enc` | text NULL | to ask the bank by session; the bank page for a second tap, encrypted, wiped when the attempt ends |
| `gateway_bank_tran_id` (built) | + UNIQUE (`gateway`, `gateway_bank_tran_id`) | one money of the bank stands in one row, also when it is asked about twice. With the company in the key, two payment companies may use the same number |
| `unused_reason` | text NULL: `too_late`, `cancelled_before`, `paid_twice`, `basket_changed`, `held_refused` | why paid money buys nothing. CHECK: a paid payment has it exactly when `late_after_hold` is set |
| `unused_entry_id` | uuid NULL, UNIQUE, FK | the entry "the bank has it, we owe it" |
| `next_check_at`, `checks` | timestamptz(6) NULL; smallint | when to ask the bank again |
| `compared_at` | timestamptz(6) NULL | added 28 Dec 2026: when the bank last gave the night a readable answer about this paid payment (41, 42). Everything the guards keep still on a paid row stays still |
| `hold_note` | text NULL, 10 to 500 characters | added 28 Dec 2026 (`013016`): the words of the person who decided about a held payment. They may name somebody, so they stand here and never in the audit log; written once, emptied when the payer's data is erased (48) |
| one open attempt | UNIQUE (checkout_id) WHERE status IN (`initiated`, `pending`) | two taps, one bank page |
| `payments_open_dues_check` | deferred trigger on INSERT | G2 |

**`013010` refunds, dues, receipts (13a).**

| Column or rule | Shape | Why |
|---|---|---|
| `refunds.reason_code` | + `doctor_unavailable`, `queue_left`, `office_cancel`, `patient_no_show` (plan-WP-12 decision 29), `call_not_started` (plan-WP-16), `paid_twice`, `held_refused`, `basket_changed` | |
| `gateway_refund_no` | text NULL, UNIQUE, at most 30 characters; needed before `initiated` when cash moves; then frozen | the number the bank knows. Written BEFORE the call |
| `retry_of_id` | uuid NULL, UNIQUE, FK refunds | a failed try, or one that the patient turned to the wallet before it was sent, has one follower. The debt stays, only the way is new |
| `debt_entry_id` | uuid NULL, FK, not unique | the entry that made it a debt (P5, P6, P10); several rows may share it. The built `journal_entry_id` (unique) is the entry that ends it (P7, or into the wallet by a follower) |
| `booking_id` | uuid NULL, FK bookings | the booking it is for; not always the one of the basket (22) |
| `from_payment_taka` | bigint NOT NULL, between `cash_taka` and the amount; needs `payment_id` when above 0 | G1 |
| `base_taka` | bigint NOT NULL | the base "as the rule" of this row (20): price x `refund_bp` for a debt (the same on each of its rows), the amount for a refund by hand; 0 for `fee_difference`, "we alone" and unused money |
| `to_send_taka` | bigint NOT NULL, 0 to `cash_taka` | what still stands in `2210` for this row. 0 once it is sent or handed to a follower, so nothing is carried twice |
| `second_person_needed` | boolean NOT NULL | fixed when the row is born; a changed setting changes nothing |
| `refunds_two_people` | trigger: with `second_person_needed` the approver is set and is not the asker; a human asker or approver is never the payer | holds also without our code |
| `next_check_at`, `checks` | as above | a refund that stays "processing" |
| G1, G4, G5 | new bodies of `refunds_assert_covered` and `refunds_money_guard`; the unique index | |
| `patient_dues.netted_taka`, `owed_taka` | 0 to the amount, only grows, only while open and in no basket; `owed_taka` GENERATED (amount - netted). State `netted` exactly when nothing is left | decision 27. **Every reader takes `owed_taka`**, also `checkouts_assert_dues_paid`; an architecture test looks for `amount_taka` of a due |
| `patient_dues.in_checkout_id` | uuid NULL, FK checkouts | the basket that holds this due |
| G2, M4 | `checkouts_settle_check` asks for open dues only when nothing went to the bank; the CHECK on `free` | |
| one living basket | UNIQUE (purpose_id) WHERE purpose_type = `booking` AND status IN (`open`, `awaiting_payment`, `paid`, `partially_refunded`) | decision 5 |
| NEW `refund_requests` | `checkout_id`, `asked_by`, `for_user_id`, `reason`, `status` (`open`, `answered`), `refund_id` NULL, `answer`. One open per basket | "please give me my money back" (26). Not a refund: no cap, no effect on a doctor |
| issued papers are frozen | triggers on `invoices` (only `pdf_file_id` may be filled, once) and `invoice_lines` | a paper that somebody holds never changes |
| `invoices_number_series_check` (000920 l.89) | new body: 2 to 6 capital letters, a dash, the year, a dash, at least 6 digits. Before: only `RCT-`, `INV-`, `CRN-` | the letters are a setting, `documents.number_prefix`; as built, the first receipt after a change of it would be refused by the database (34) |
| receipt without a payment row | UNIQUE (checkout_id) WHERE kind = `receipt` AND payment_id IS NULL | a basket paid by wallet alone (RT-45) |

- NEW `money_approvals`: `kind` (`due_waiver`, `wallet_adjustment`, `wallet_payout`, `held_payment`, `bank_panel`, `item_failed`, `payout_hold_lift`, `setting_value`), `subject_id`, `amount_taka`, `beneficiary_user_id` NULL, `reason` (10 characters or more), `payload` jsonb NULL (what is asked for, needed by `setting_value`: key and new value, and by the `step_terms` of WP-14; never a name, a phone or a health word), `payload_hash`, `requested_by`, `status` (`pending`, `approved`, `refused`, `expired`, `cancelled`), `decided_by`, `decided_at`. CHECKs: the decider is not the asker; neither is the beneficiary. One pending per kind and subject. The pattern is `staff_approvals` (`2026_12_19_009100` l.37 to 76); that table knows only a staff member as its target

**`013015` earnings and differences (13a; its nightly job writes the second one, 13c shows both).**
- NEW `doctor_earnings`: `doctor_id`, `kind` (`consult`, `shift`), `booking_id` (consult only), `duty_shift_id` (shift only), `share_taka` >= 0, `clawed_back_taka` between 0 and the share, `base_taka` (the running base of 20), `earned_at`, `release_at` NULL, `released_at` NULL, `ended_at` NULL (the booking went to another doctor), `posted_entry_id`, `released_entry_id`. UNIQUE (booking_id) WHERE kind = `consult` AND ended_at IS NULL; UNIQUE (duty_shift_id, doctor_id). A trigger: the share never changes, claw-back and base only grow. Without this table nobody could say which bookings a doctor's balance is made of
- NEW `money_differences`: `kind` (decision 41), `payment_id`, `refund_id`, `wallet_payout_id` (added by 013020), `settlement_row_id`, `ledger_account_id`, `invoice_id` (one at least; `invoice_id` and the kind `paper` added 28 Dec 2026), `expected_paisa`, `found_paisa`, `found_at`, `last_seen_at`, `status` (`open`, `solved`, `gone`), `solved_by`, `solved_at`, `note` (10 characters or more when solved). One open row per kind and subject
- NEW `night_runs`: `night` (date), `part` (`paid`, `payments`, `refunds`, `wallet_payouts`, `sums`), `last_id` uuid NULL (the last row that was asked about), `stopped_at_id` uuid NULL (a payment or a refund, so no foreign key), `asked` and `not_asked` integer, `busy_until` NULL (somebody works on it until then), `started_at`, `moved_at`, `finished_at` NULL. UNIQUE (night, part). It keeps the place of the nightly run, so that a stopped night goes on where it stood (42)

**`013016` doors in the guards (13a).** `money_approvals`: the reason of an answered request about a person may become `(erased text)`, nothing else. A reset of the sample data (`dorodi.sample_reset`) may delete payments of the practice bank, their events, their refunds, the dues, shares and requests of sample persons. `payment_events` gets a guard function of its own. The books have no door: the reset reverses their entries.

**`013020` holds, wallet money out (13b).**
- NEW `wallet_payouts`: `user_id`, `amount_taka` > 0, `payment_id` NULL (back to this card; a trigger holds: never more than this payment has given to the wallet), `account_name`, `account_enc`, `account_last4`, `status` (`requested`, `approved`, `initiated`, `paid`, `refused`, `failed`), `pay_after`, two entry ids, `reference`. With a `payment_id` it is a refund call to the bank and has what a refund has: `gateway_refund_no` (UNIQUE, needed before `initiated`, then frozen), `next_check_at`, `checks`; only the bank's answer or the panel leads from `initiated` to `paid` or `failed`
- `payout_holds` (used by 13c): `doctor_id`, `reason` (`recovery_paired`, `by_hand`), `opened_at`, `opened_by` NULL, `lifted_at`, `lifted_by`, `lift_note`; one open row per doctor and reason
- `payout_items` + `account_enc`, `account_last4`: copied when the batch is made, so a later change cannot redirect it. `returned_at`, `return_entry_id`: the bank sent a paid one back (40). (`doctors.payout_account_changed_at` is there already, `2026_12_12_000300` l.37; nobody writes it yet)

**`013025` the bank's file (13c).** `settlement_rows` + `amount_paisa`, `fee_paisa`, `kind` (`payment`, `refund`); the built `amount_taka` and `fee_taka` (NOT NULL, whole taka) are filled rounded and only read. `settlement_imports` + `file_sha256` UNIQUE, `journal_entry_id` UNIQUE, `net_paisa`.

**Rows that exist already.** Rows come from factories and sample data only; no real money exists anywhere. The new NOT NULL columns of a refund are filled first: `second_person_needed` "no", `from_payment_taka` = `cash_taka`, `base_taka` = the amount, `to_send_taka` = `cash_taka` while it is on the way, else 0. A checkout with two open attempts, or a booking with two living baskets, stops the migration with the ids. Each migration runs up, down, up on a database WITH rows of every state; what `down()` refuses stands under Rollback.

### Every real query and its index

| # | Query | Index |
|---|---|---|
| Q1 | the payment of a `tran_id` | `payments_tran_id_unique` (is there) |
| Q2 | payments and refunds to ask the bank about | NEW (next_check_at) WHERE next_check_at IS NOT NULL, on both tables and on `wallet_payouts` |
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
| Q15 | baskets past their end; refunds approved and not sent | NEW checkouts (expires_at) WHERE status IN (`open`, `awaiting_payment`); `refunds_queue_index` (is there) |
| Q16 | the next batch of the nightly question: rows of the last 8 days after the kept place, in the order of their id | the primary key; ids are made in the order of time |
| Q14 | open differences, oldest first | NEW money_differences (found_at) WHERE status = `open` |
| Q17 | what is not released yet, per doctor, compared with 2100 every night | NEW doctor_earnings (doctor_id) WHERE released_at IS NULL |
| Q18 | paid and not compared with the bank yet, after the kept place | NEW payments (id) WHERE compared_at IS NULL AND session_key IS NOT NULL AND status IN (`paid`, `partially_refunded`, `refunded`) |

Nothing of this is measured yet. The builders measure each one on a filled database, as WP-12 did, and paste the numbers.

### What breaks as we grow

- **Our guess for the start is 100 paid bookings a day.** At 10 times nothing here is slow.
- **At 100 times (10,000 a day)** every payment writes the same two balance rows (gateway clearing, consult revenue), one after the other. If a settle holds them for 20 ms, the ceiling is about 50 a second; a busy hour needs one or two. This holds at READ COMMITTED, the level of the server and of this code; `SettleLoadTest` prints it. At REPEATABLE READ the second one does not wait, it fails and is run again; the guards hold there too, because they write the row. The way out is written down and not built: split a shared account into eight rows and add them up in the reader.
- **No call to the bank is ever made while a row is locked.** That keeps the ceiling high. A test watches it.
- The nightly question to the bank asks payment by payment. It works in small batches and keeps its place (42). It has a daily limit (setting) and says so when it reaches it; from then on the file does the work.
- `payment_events` and `journal_lines` stay for seven years, about 20 rows a booking. At 100 times that is some 70 million rows a year. Partition by year is the step then, and **only these two tables are ever split**: both carry the time they are split by (`received_at`, `occurred_at`). `journal_entries` stays one table for ever, because the guard "one entry per (book, kind, source)" must hold over all years, and 11 foreign keys point at its id today.

## Decisions

### The way the package is cut

1. **Three pull requests, each one useful alone.** After 13a a booking on the test website can be paid at the test bank and paid back. 13b and 13c read what 13a wrote; 13a writes the doctor's share and the differences from the first day. Duty hours come with 13c; its first run takes all closed shifts without a row.
2. **The gateway stands behind one contract**, `Payments\Contracts\PaymentGateway`: `open`, `validate`, `find`, `refund`, `refundState`, and two facts about the company: `minimumTaka()` (10 for SSLCommerz) and `clearingAccount()` (`1100` for SSLCommerz). The practice bank answers the same two values. No other class knows these numbers. Three bindings, chosen by `PAYMENTS_GATEWAY` in the environment:
   - `off`: `PaymentDoor` is shut and no new payment starts. **Notices, checks, refunds and the nightly run go on**, each with the bank that stands in `payments.gateway` and the host that fits the sample mode. This is the emergency switch of the programmer; it needs a restart.
   - **The switch of the office is a setting, NEW `payments.enabled`** (yes or no, default yes). "No" does exactly what `off` does, at once and without a programmer: no new payment starts, and notices, checks, refunds and the nightly run go on. `GatewayDoor` asks both; one "no" is enough. The page of the patient says "Paying is paused for a moment. No money was taken."; the health page shows a red line as long as it is off.
   - `practice`: a bank page of our own with buttons "paid", "failed", "late", "twice", "risky", "wrong amount", "says nothing". Only with `APP_ENV` local or testing AND sample mode on (the two locks of plan-WP-12 decision 23). It takes the place of `PracticePayments`. Everything of this plan can be built and tested with it before K1 exists.
   - `sslcommerz`: the host is `sandbox` or `live`, from a fixed list of two in code, never an address from the database. `sandbox` works only while sample mode is on; `live` only while it is off, in production. Any other mix shuts the payment door with a red line on the health page; the website goes on. A test tries all of them.
3. **What is paid for answers through a contract too**, `Payments\Contracts\CheckoutPurpose`: `lock(id)`, `lines(id)`, `confirm(id, paymentRef)`, `label(id)`. `Booking` implements it (13a: `confirm` is `ConfirmBooking`), the fee difference is the second one (13b), packages and chats follow. Payments never writes a table of another module.

### Paying

4. **The server makes the price lines.** The browser sends the id of the booking, "use my wallet" yes or no, and the total it showed. Another total = 409 `price_changed` with the new lines, nothing is started.
   - Lines of 13a: the consult; with the model `pass_through` a line "service charge"; open dues of the person; the wallet as a minus line; the rest. WP-14 puts its discounts between them.
   - The fee and the platform share come from the booking, never from today's settings (CR-26).
   - The model (FR-PAY-02) is read once and stored on the checkout (`money_model`). With `pass_through` the patient pays the fee plus the charge; the times page of WP-12 then has to show the sum as well, from the same class `PriceLines`.
5. **One basket per booking.** It is made at the step "pay" and lives as long as the hold (`pay_by`). `INSERT` takes the person first (plan-WP-12, Lock order). It changes ("use my wallet") only with a new attempt.
6. **`StartPayment` in three steps, so that no row is locked while the bank is asked:**
   1. One transaction: locks, everything asked again (access, is what it is for still wanted, time left, price, dues, wallet; the same when no bank is needed), the dues are marked with this basket, the wallet part is put aside (P1), a row `payments` with `initiated`, a new `tran_id` and `next_check_at`.
   2. The call to the bank, outside any transaction, 15 seconds at most.
   3. The session key is stored, the state becomes `pending`, the browser goes to the bank page. The address must begin with the fixed host, or the payment fails.
   - **A new tap never waits for an old attempt.** Is the bank page known and nothing changed, the patient gets the same page. Else the old attempt is closed on our side (`cancelled`, wallet part back, P4) and a new one is opened. The old one is still asked about (12); if both are paid, one buys and one goes back (S5).
   - With less than 2 minutes left on the clock no payment starts (NEW `payments.min_minutes_left`): the patient would only get their money back.
7. **The bank takes no less than 10 taka** (`minimumTaka()` of decision 2). If the wallet leaves a rest of 1 to 9 taka, the page offers to use so much less from the wallet that 10 taka stay for the bank. Nothing is rounded away.
8. **Wallet money is put aside, not only counted.** `2200` to `2220` when the attempt starts, back when every attempt of the basket is closed. The ledger refuses a wallet below zero, so two bookings cannot spend the same 100 taka.
9. **Nothing left to pay** (price 0, or the wallet pays all): no bank page and no row in `payments`. The booking is confirmed in the same transaction. Price 0 ends as `free`, a basket paid by the wallet as `paid` (M4).
10. **The way back from the bank page proves nothing.** The bank sends the browser with a POST from its own website. Our cookie does not come with it, and there is no token against forged forms.
    - `/payments/sslcommerz/return/{result}` is public, reads only `tran_id`, writes nothing but one diary row, and answers 303 to `/app/payments/{payment}/wait`. There the login is asked as always. Step 0 tries this in three browsers.
    - The page says "we are checking" and asks our server every 3 seconds, for 2 minutes; then it says "we will tell you" and the patient may leave. Every such question may start one check of decision 12, at most one in 10 seconds per payment.

### The bank's answer

11. **The notice endpoint does almost nothing.** `POST /webhooks/sslcommerz/ipn`, without a session, limiter `webhooks`, at most 16 KB. It checks the list of senders if one is set, finds the payment by `tran_id`, writes one row in `payment_events`, sends a job, answers 200.
    - The signature (`verify_sign` over the fields named in `verify_key`, with the md5 of the store password) is checked and written into the row. A wrong one starts no check. It is a filter against noise; the proof is decision 12.
    - An unknown `tran_id` gets 200, a log line and no row, so nobody can fill our disk.
    - The diary keeps a fixed list of fields. The first six and last four digits of a card, the name of the card holder and the bank's address fields are thrown away before writing. The rest is stored encrypted: the payload becomes one field `sealed` in the jsonb.
12. **`CheckPaymentJob` asks the bank, always and only here.** With `val_id` it asks the validation, else it asks by `tran_id`. It runs on the NEW queue `payments`, unique per payment. If several tries come back for one number, one VALID try counts. A second VALID try with another `bank_tran_id` gets a payment row of its own with a number of ours, marked as unused money, and goes back (S5).
    - **Until a payment is paid it is asked about**, also when it is `failed`, `cancelled` or `expired` here, because one number may have several tries: asked again after 2, 5, 15 and 60 minutes, then every hour for a day, then once a night for 7 days (NEW `payments.check_plan`). After a day an open one becomes `expired`. Each of them may still become `paid`. A `closed` one is never asked about again; only another money of the bank (another `bank_tran_id`) gets a row of its own.
    - **`payments` is a queue with a supervisor of its own** (`supervisor-payments`, connection `redis`, 60 seconds a job, 4 workers in production, 1 on a PC; the number stands in the config). Everything that talks to the bank runs there: this job, `AskOpenPaymentsJob`, `SendRefundJob`, `AskOpenRefundsJob` and the batches of the night (42). The reason: the bank may keep each of them waiting for 15 seconds. On `critical` a slow bank would hold up the sign-in codes, the SMS about a dangerous value and the offers of "a doctor now". On a queue of its own it holds up nobody but itself.
    - An answer that we cannot read, a wrong certificate, a 500: nothing changes, asked again.
13. **`SettlePayment` is one transaction and decides everything.** Under the locks it reads again and goes down this table; the first line that fits counts:

| # | What we see | What happens |
|---|---|---|
| S1 | the payment is `paid` or later, or `closed`, or the news says what already stands here | nothing |
| S2 | the bank says failed, cancelled, expired, or UNATTEMPTED after the kept time; or it does not know the number after 15 minutes (NEW `payments.unknown_after_minutes`) | payment `failed`, `cancelled` or `expired`; dues and wallet part are let go (P4), the basket is `open` again; the patient may try again while the time runs |
| S3 | another amount or currency than ours | `on_hold`, dues and wallet part let go, a difference on the list. No entry yet (15) |
| S4 | risk 1 | `on_hold`, dues and wallet part let go, entry P5 (the bank has it, we owe it) (15) |
| S5 | the basket is already paid | `paid`, unused, reason `paid_twice`, P5, goes back |
| S6 | the basket is not what this payment was for: another sum to pay now, a due settled elsewhere, or let go and the wallet no longer holds its part | `paid`, unused, reason `basket_changed`, P5, goes back. `ConfirmBooking` is not asked |
| S7 | `ConfirmBooking` says `confirmed` or `retaken` | the basket is `paid`, entries P2 and P3, dues `paid`, earning row. Another open attempt of the basket is closed. Was the wallet part let go before, P2 takes it from `2200` |
| S8 | it says `too_late` or `cancelled_before` | `paid`, unused, with that reason, P5. The booking now carries the debt; decision 21 pays it back. A fee difference that comes too late (32) has no such booking: it goes back like S5 |
| S9 | it says `already` | as S5 |

   - Why S6 stands before the question to the booking: a booking must never be confirmed by a basket that cannot be closed.
   - **Every payment that becomes unused gets its refund row in the same transaction,** also a refused held one (15) and a fee difference (32). The only exception is a booking that now carries the debt.
   - In the lines S5 to S9 the money is recorded in every case. There is no way out of this method that forgets a payment the bank confirmed; a test walks through every line and adds up the ledger.
14. **Late is normal.** The hold ends, the job of WP-12 frees the time, the basket becomes `expired` and lets go of wallet and dues. That is a listener after WP-12's transaction; `SweepMoneyJob` (every 5 minutes, Q15) finds what a dead worker left. The bank has no field to end its session, so the money may still come: S6, S7 or S8.
15. **A payment that the bank calls risky confirms nothing.** The page says: "the bank wants us to look at this payment; your time is not kept; you hear from us within 24 hours, or all the money goes back". Finance releases it (then line S5 to S9, with `2210` in the place of `1100`) or refuses it (`held_refused`, goes back). Nobody decides in 24 hours (NEW `payments.held_hours`): refused by the system. A release above the threshold needs the second person.
    - **A wrong amount or currency is another matter: no clock, no release.** "Refuse" first writes into `amount_taka` the whole taka that the bank confirmed, then P5 and the refund, both with that sum. Paisa and other currencies are given back in the bank's panel by two people, and the difference row closes with their note. A payment of which nothing is left in whole taka becomes `closed`.
16. **We never cancel a paid payment and never delete one.** The database refuses both.

### The books

17. **Every movement is one of these entries.** Example: fee 500, our share 20 % (`payments.platform_fee_bp` is 2000 today) = 100, the doctor's share 400. All amounts whole taka. One class, `Postings`, writes them; nobody else calls `LedgerPoster` for money.

| # | What happened | Debit | Credit |
|---|---|---|---|
| P1 | a payment starts, 100 from the wallet are put aside | 2200 wallet 100 | 2220 wallet held 100 |
| P2 | the bank confirms 400 | 1100 clearing 400; 2220 held 100 | 4110 consult revenue 500 |
| P3 | the doctor's share, in the same transaction | 4110 revenue 400 | 2100 doctor waiting 400 |
| P4 | the payment failed, the wallet part goes back | 2220 held 100 | 2200 wallet 100 |
| P5 | money that buys nothing (late, twice, risky) | 1100 clearing 400 | 2210 refunds owed 400 |
| P6 | a late cancel (6 to 24 hours before), half of 500 back, to the card | 2100 doctor 200; 4110 revenue 50 | 2210 refunds owed 250 |
| P6b | a complaint, all 500 back, "we alone" bear it (26): the doctor keeps the 400 | 4110 revenue 100; 5150 goodwill 400 | 2210 refunds owed 500 |
| P6c | the same late cancel after a pass: price 600, share 480, paid 500, due 100 | 2100 doctor 240; 4110 revenue 60 | 1200 dues 100; 2210 refunds owed 200 |
| P6d | `pass_through` (18), 500 + 100 charge, a complaint, 150 back, "we alone" | 4100 charge 100; 5150 goodwill 50 | 2210 refunds owed 150 |
| P7 | the bank says the refund is done | 2210 refunds owed 250 | 1100 clearing 250 |
| P8 | the same half into the wallet: one entry, done at once | 2100 doctor 200; 4110 revenue 50 | 2200 wallet 250 |
| P9 | dearer doctor (600), difference kept as a due | 2100 first doctor 400; 1200 dues 100 | 2100 new doctor 480; 4110 revenue 20 |
| P9b | the same, paid now: 40 from the wallet, 60 by card | 2100 first doctor 400; 2220 held 40; 1100 clearing 60 | 2100 new doctor 480; 4110 revenue 20 |
| P10 | cheaper doctor (400) | 2100 first doctor 400; 4110 revenue 20 | 2100 new doctor 320; 2200 wallet 100 |
| P11 | a due is paid with the next booking | 1100 clearing 100 | 1200 dues 100 |
| P12 | a due is waived | 5120 expense 100 | 1200 dues 100 |
| P13 | the share is released | 2100 doctor waiting 400 | 2110 doctor ready 400 |
| P14 | a withdrawal is approved, then paid | 2110 ready; 2120 in payout | 2120 in payout; 1000 bank |
| P15 | the bank refuses the payout | 2120 in payout | 2110 ready |
| P15b | the bank sends a payout back days after it was marked paid | 1000 bank | 2110 ready (wallet money: 2200) |
| P16 | six duty hours at 400 | 5140 duty hours 2,400 | 2100 doctor waiting 2,400 |
| P17 | SSLCommerz pays 400 to our bank and keeps 9 | 1000 bank 391; 5110 gateway fee 9 | 1100 clearing 400 |
| P18 | wallet money is paid out: agreed, then sent | 2200 wallet; 2210 owed | 2210 owed; 1100 clearing (to the card) or 1000 bank (to an account) |
| P19 | goodwill by hand | 5150 goodwill 200 | 2200 wallet 200 |

   - **The source of each entry** (one entry per kind and source): P1, P4, P5 the payment (each attempt puts aside once and gives back once); P2, P3 the basket; P6, P6c, P8 of a debt the booking; a refund by hand an id made with the request, which all its rows carry as `cause_ref`, so two refunds by hand of one booking are two entries; P7 the refund row; P9, P9b, P10 the pass (`booking_interventions`); P11, P12 the due; P13, P16 the earning row; P14 the request, then the item; P15, P15b the item, before a batch the request; P17 the file; P18 the wallet payout; P19 an id made with the request, kept in the audit row.
   - A basket paid by the wallet alone (9) has no P1; its P2 takes from `2200` directly.
   - **`2210` = all the money we still have to send back**, and exactly this list: `to_send_taka` of the live refunds, held payments with an entry, unused payments whose refund row is not written yet (S8), wallet payouts that are agreed. The number stands on the first finance page.
   - **Our line** in P6 to P10 is the rest. It takes from `4110` only what this booking still leaves to us (what the patient has paid and owes for it, minus the doctor's part), then from `5150`. When it comes out the other way, `4110` gets it. "What it leaves to us" is read under the locks of the transaction that writes the entry, without a difference that is just being paid. With `pass_through` our line is `4100`, then `5150`.
   - The `1200` account is that of the login that owes (`patient_dues.payer_user_id`), whoever pays the next basket.
   - spec/02 books a refund in one entry when the bank says yes. Between our promise and that yes the books would show money as ours that is not. So two entries (CR-13-02).
   - A due inside a basket takes the cash first (P11), the consult takes the rest. With 550 from the wallet, 50 by card, a due of 100 and a fee of 500: P11 has 50 from `1100` and 50 from `2220`.
18. **`pass_through`** (the patient pays the doctor through us, plus a charge): 1100 clearing 600 to 2100 doctor 500 and 4100 service charge 100, one entry, nothing passes through `4110`. Refunds take both back in the same part: half of 600 is 2100 doctor 250 and 4100 charge 50 to 2210 owed 300. A pass keeps the charge as it was paid, because the difference in `booking_interventions` is between the two fees: to 600 is 2100 first doctor 500 and 1200 dues 100 to 2100 new doctor 600; to 400 is 2100 first doctor 500 to 2100 new doctor 400 and 2200 wallet 100. P11 is the same in both models. Our line is `4100` here, never `4110` (P6d). Changing the setting touches new baskets only.
19. **A doctor on duty is paid by the hour** (Question 1, default): an instant booking has no line P3, the whole fee is ours, and the hours are paid with P16. In this case the model is always `platform_collects`: at the time of paying there is no doctor yet to pass money to.
20. **Rounding.** Our share is rounded half up, the doctor gets the rest (`Money::split`). Several refunds of one booking run on a base: the doctor's part of a refund = share x base so far / price, half up, minus what was taken before, never below 0. **A debt of a rule lifts the base to price x `refund_bp` and never lowers it. A refund by hand "as the rule" adds its amount. What was given or waived before does not make the base smaller.** Example: fee 500, share 400, 100 goodwill by hand, then the doctor does not come: 400 go back, the base is 500, the doctor keeps 0. `fee_difference` and "we alone" do not touch it. The refund row shows its own base, the earning row holds the running one (a debt that is netted whole has no refund row). So three thirds make exactly one whole.

### Money back

21. **A debt becomes a refund by itself.** The shares are WP-12's and accepted by Joy with all defaults on 24 Dec 2026; this plan never works them out again. A cancel 24 hours before: all; 6 to 24 hours before: half; in the last 6 hours: nothing. Who leaves the line for "a doctor now": all while no doctor has said yes, all when the doctor said yes and does not come in time, otherwise half. `SettleBookingDebtsJob` runs right after the event of WP-12 and every 5 minutes over Q5. For each booking, in one transaction, with the booking row locked and `refund_bp` read under that lock: the refund rows (one per basket, G5), one entry, `refund_settled_at`. The hand-over is the one written in plan-WP-12, word for word:
    - the base of `refund_bp` is the payment that `ConfirmBooking` accepted: the one it answered with `confirmed`, `retaken`, `too_late` or `cancelled_before`. Never a payment marked as extra;
    - `cause_ref` = the booking id for the debt, the payment id for an extra payment;
    - a refund that the bank refuses is tried again from the refund row, never from the booking;
    - **unused money (S5, S6, S8, a refused held payment) goes back in full:** the base is that payment's own amount, never the basket's (it holds 0). P5 has booked it already: the refund row points at `unused_entry_id` and nothing more is booked until P7;
    - nothing to give back (0 %, or a free booking): the stamp and no refund row. The doctor's part of the base is taken all the same, with the booking as the source of the entry;
    - a due of this booking lies in a basket at the bank: the debt waits until that basket is closed, a day at most. The page of the booking says so: "your refund is counted as soon as your other payment is finished".
    - Approved by the system, no person. Exception: the office gave back more than the rule (`office_cancel`) and the sum is above the threshold: then it waits for a second person, and the stamp is written at the approval. If that person says no, the booking keeps the share of the rule, never less.
22. **What comes back.** One sum for every case: the consult costs the patient price - (price x `refund_bp`, half up). What they have paid for it, minus what they got back already, plus what they still owe for it, may not be more. The rest goes back: **first the open due, then money.** So nobody gets back more than they paid, and refunds by hand and waived dues of before are counted.
    - "Paid for it" is asked over all baskets: the consult's own, the fee difference, and any basket in which a due of this booking was paid. The money goes back in the same way, basket by basket, each part to the login that paid it, from each basket the card part first.
    - The fee that SSLCommerz keeps is ours to bear (setting `payments.gateway_fee_on_refund`, one value today).
23. **Where it goes** (`refunds.destination` is `patient_choice`):
    - The patient cancels: the dialog asks "card / bKash" or "wallet", with the time each one takes. The answer stands in `bookings.refund_to` (WP-12, 012000, written by `CancelBooking`); empty means the way it was paid.
    - The system or the office cancels: the way it was paid. A refund waits 10 minutes before it is sent (NEW `refunds.send_after_minutes`); until then the page offers "into the wallet instead" and says until when. The built row is frozen once it is approved, so the old row becomes `rejected` and a follower (`retry_of_id`) to the wallet is written in the same transaction. It moves `to_send_taka` only: a wallet part that was given at once is never carried again.
    - The way it was paid means: cash first to the bank, then the wallet part to the wallet, at once.
    - A person who may not be booked for any more (removed, on the way to deletion) and every extra payment: always the way it was paid.
    - A setting of `original_method` or `wallet` takes the choice away; an extra payment still goes back to the card.
24. **Sending.** The jobs for sending, asking and sweeping know two tables: refunds, and wallet money that goes back to a card (29). `SendRefundJob` (and `SweepMoneyJob` for an approved one that nobody sent): first `gateway_refund_no` is stored and the row becomes `initiated`, then the bank is called. **Corrected 28 Dec 2026, as built:** the first answer books nothing. `success` and `processing` both only mean that the bank took the request; its number is kept and the row stays `initiated`. The bank is asked after 6 hours and then daily, and P7 is booked when a later answer says that the money has gone back. `failed`, in the first answer or a later one, is decision 25. `cancelled` is no end for us, because the bank does not say whether the patient has the money: finance sees it at once on the list of differences and two people look into the bank's panel. One that is on its way for longer than `refunds.on_its_way_days` comes onto the same list.
    - **No answer:** the refund may or may not have been made. We never invent a second number and never send blindly again. We ask first. If the bank cannot say, the row stands on the list of differences with one action, **"the bank's panel says: arrived / not arrived"**: PIN, a note, always a second person. "Arrived" books P7, "not arrived" makes it `failed` with its follower. Only if step 0 shows that the bank takes one number twice without paying twice, `/again` may send the SAME number.
25. **A refund that failed** gets a follower (`retry_of_id`) in the same transaction, so the debt never disappears. It carries the same amount and origin, the approver of the first one, and `to_send_taka`. The system tries 3 times (setting `refunds.retry_count`), a day apart, then finance sees it. From then on finance may send it again or, with the patient's yes noted, put it into the wallet (`2210` to `2200`). No third way in this package.
26. **By hand** (AD-42): finance or admin, never for themselves or their own side (44, by number too), amount or all, reason word `complaint` or `admin`, a text of 10 characters or more, and who bears it: "as the rule" (the doctor's part comes back too) or "we alone" (P6b). It follows 22: the open due first, then money, basket by basket. **Before the consult is over only "we alone" is possible**, because a pass still moves the whole share to another doctor; a patient who wants all back cancels, or the office does.
    - **Second eye:** needed when this refund plus all refunds by hand for the same payer in the last 24 hours is above `money.two_person_threshold_taka`. So ten refunds of 1,900 do not slip through.
    - Never for a payer or a person on whose side the asker or the approver stands (`PersonAccess`), and the database refuses the payer as asker or approver.
    - A patient's "please give me my money back" (`payments.refunds.request`) is a row in `refund_requests`. Operations may write one for a patient. It moves nothing, counts in no cap and holds back no doctor's money. Finance answers it with a refund or with a sentence.
27. **An open due of the same booking is netted first** (`netted_taka`, P6c). Price 600 after a pass, paid 500, due 100. All back: the due is closed, 500 go back. Half: it costs 300, the due is closed, 200 go back. Price 1,000, paid 200, due 800, half: it costs 500, nothing goes back, 500 of the due are netted, 300 stay owed (T11).

### The wallet (13b)

28. **It is a debt of ours, not income** (`2200`, liability, per login). It has no end date. The page shows balance, held part, movements with a plain word each. **No loading:** a wallet that people can load is money business, which may need a licence of Bangladesh Bank (Law). spec/02 row 16 stays unbuilt, and `wallet_topup` is refused by `StartPayment`.
29. **The money can come out** (Question 2, default yes). Without it, an account with 40 taka in the wallet could never be deleted. The patient asks on the wallet page, with the PIN. Then, in this order:
    - open dues are paid from the wallet;
    - money that came from a card or bKash goes back there, as long as the bank takes it: per payment at most what it has given to the wallet and not yet got back. That is a refund call: it runs as in 24, with a number stored before the call, no second number, asking again, and the panel with two people. Nothing moves back into the wallet while the bank has not answered;
    - only the rest, or what the bank refuses, goes to an account **in the payer's own name**: 48 hours (the setting of the doctors), a notice on every channel, two people always. Finance pays by hand and types the reference. A failed one puts the money back.
30. **By hand** (`payments.balances.adjust`): up is goodwill (P19), down only to correct a mistake, never below zero, reason and second person as in 26. The patient sees the line and gets a notice.

### Dues and the fee difference (CR-08, 13b)

31. **An open due goes into the next basket and must be paid with it.** `in_checkout_id` marks which basket holds it, so two bookings at once do not both ask for it. While a basket holds it, it can be neither waived nor paid alone (409 `due_in_basket`). A due that arises after the attempt was started waits for the next one (G2). It is not netted either while a basket holds it (21). A due can also be paid alone from the page of dues.
32. **`PassMoney` is the money side of a pass; WP-19 calls it.**
    - `offer(interventionId)`: old and new price, difference, wallet, whether a due is allowed (`dues.allowed`; open dues of the person + this one within `dues.max_open_taka`, asked under the lock of the person).
    - `settle(interventionId, payNow or due)`: wallet first, then the bank (a basket with the purpose `fee_difference`) or a due; writes P9 with its parts and moves the earning row to the new doctor. It runs inside the transaction in which WP-19 moves the booking; for "pay now" the booking moves when the bank has confirmed, inside `CheckoutPurpose::confirm`.
    - `credit(interventionId)`: the cheaper doctor, P10. What the patient has paid and owes above the new price goes back: an open due of this booking first (409 `due_in_basket` while a basket holds it), the rest into the wallet, with rows `fee_difference`.
    - The offer ran out, or the booking ended, while the patient was at the bank: `too_late`, the difference goes back alone, the old booking stands. A basket whose offer is over starts nothing more, also not from the wallet.
    - Only a pass BEFORE the consult, so the first doctor's share is still `waiting`. If it was released already the call is refused.
33. **Waiving** (AD-75): reason, second person above the threshold, never the own family. P12.

### Receipts and invoices (13a)

34. **Numbers without gaps.** `RCT-2027-000001`. The letters in front come from `documents.number_prefix` at the moment the paper is written, never from code; a change counts for new papers only and the count goes on. The check `DocumentNumberPrefixes` also refuses two kinds with the same letters, and letters that another kind has ever used: the number is unique over all papers, and the second paper would be refused. Number and paper are written in one transaction: `INSERT ... ON CONFLICT` on the counter, `UPDATE ... RETURNING`, insert header and lines. If anything fails, the counter goes back too, so no number is lost. That transaction comes right after the payment and not inside it, because the counter is one row for everybody and would hold up all payments. A sweeper finds paid payments without a paper (Q12).
    - The year is the Dhaka calendar year. If the accountant wants July to June, the counter takes the year as a number and only one function changes (question A3).
    - Every payment that bought something gets a receipt, every refund of such a payment a credit note. Extra money that came and went back gets none; it stands in "my payments" with its reason. An invoice (`INV-`) only for the purposes in `documents.invoice_purposes`, none of which exists yet.
35. **What is on it:** our name and address (NEW `documents.issuer`), number, date, "for" with the word "health consultation" and the booking number, lines, how it was paid, total in digits and words, "not a VAT invoice (Mushak 6.3)", "test, no real money" while sample mode is on. **Not on it:** speciality, reason, form; and no name at all: not the doctor's, the patient's or the payer's. **Corrected 28 Dec 2026, as built:** there is one paper and no second copy with the doctor's name, because a receipt is shown to an employer or a bank, and a payer who left the family should not learn which doctor was seen. Whether the name of the payer must stand on it is a question to the accountant (A6).
36. **The PDF is made once, by a worker, and stored** as a file with its hash; asked for again it is the same file. **First choice: a small Chromium container without internet** behind `Core\Documents\PdfMaker`, fed with our own page only. Reasons: it shows Bangla exactly as our pages do, and WP-17 needs the same for prescriptions. **Measured for WP-17 on 25 December 2026** (Gotenberg 9.12.0, no internet, read-only, 768 MB): Bangla is right; it crashes at the start until its home folder is writable in memory (`--tmpfs /home/gotenberg`); it answers 200 with a paper even when it has blocked an outside picture, so `PdfMaker` itself refuses a page that names any outside address; the same page never gives the same bytes, so the stored file is the file and is never made again to compare.
    - The other way, mPDF (8.3.2 of 1 Dec 2026), needs no container and its documentation names Bengali among the scripts it can do. But its licence is GPL-2.0-only (packagist, read 24 Dec 2026), and this code goes to a client. Whether that is a problem is a lawyer's question; the container avoids it.
    - **It lies encrypted with our own key.** The file store locks nothing (Garage answers 501 to bucket encryption, measured for plan-WP-16), and a receipt holds a name and money. So `Bucket::ClinicalDocs` changes to `Encryption::Envelope`, as for vault files, before the first paper is stored. `ObjectPath::invoice()` and `::prescription()` need no change: an envelope asks only for the file id, and both keys carry it. Nothing has been written to this bucket so far, so nothing has to be encrypted afterwards. WP-17 finds it done.
    - Step 0 prints 30 hard Bangla words with both and looks at memory on the server. If the container is too heavy, mPDF is the fallback and the lawyer is asked.

### The doctor's money (13c)

37. **Earned, waiting, ready.** The share is written at the payment (`2100`). **Released (`2110`) when (the consult has `ended_at` AND `service_outcome` is not empty) OR a patient's no-show with the fee kept OR a late cancel; 7 days; no debt open; no hold.** A hold comes through the NEW door `EarningHolds::of(bookingId)`: empty in this package, WP-15 binds it, and an open complaint about the consult holds the share (spec/01 RT-44). **The doctor never sees which consult is held or why:** their page shows only sums, "ready" and "still waiting", and a correction without booking and without reason; who asks gets the answer from finance. Else the money would tell them who complained. The 7 days are `payouts.earnings_hold_days`; they count from `ended_at`, from the start of a consult to which the patient did not come, or from the cancel. An empty `service_outcome` means that the office has not decided yet (WP-16): the money waits, however long ago the call was. The same sentence stands in plan-WP-16. A refund that only waits for the bank holds back nothing: the doctor's part of it has been taken already. Share minus what was taken back is released. A refund after the release takes from `2110`, which may go below zero; the next earnings fill it. The page says so in words.
    - Before WP-16 no consult ends, so only what a late cancel left is released. The job is built and tested with factories.
38. **Withdrawal** (FR-PAY-10): the ready balance must reach `payouts.min_withdrawal_taka` (1,000), else 422 with "N taka more". Any amount up to the balance. One open request. Step-up PIN. Approval locks the `2110` row of the doctor, reads again, books P14. A request that is no longer covered goes back with a note. The doctor may take a request back until it is in a batch; was it approved, P15. Nobody decides on a request of their own side.
39. **The account.** The doctor enters it (bank: name, bank, branch, number; or bKash / Nagad number), with PIN and a fresh second step. Stored encrypted, shown as the last four digits, the whole number only to finance on the page of a batch (access log row each time). The name of the account must be the doctor's name; finance compares when approving. **Every change:** a notice to the doctor on every channel we have, an audit row, and no payout for `payouts.bank_change_cooloff_hours` (48).
    - `DoctorPhoneChanged` with a reset of the second step: a payout hold opens, and no new account can be entered until finance has called the doctor on the old number and lifts it (another person than the one who changed the phone).
40. **A batch holds approved requests only** (RT-10). The maker cannot approve it (built check, l.114). **Nobody makes, approves or marks a batch in which their own money sits**: asked in the Action, and by a trigger that compares the user of each doctor in the batch. The balance is read again at making and at approving. The account is copied into the item. Marking "paid" needs a reference; "failed" books P15 and needs a second person or a line of the bank's statement.
    - **Only a draft is cancelled as a whole:** its items go, the requests are `approved` again. In an approved batch money may be on its way already, so its items are marked one by one; a trigger holds that.
    - A payout that the bank sends back after it was marked paid: the item stays `paid`, gets `returned_at` and P15b, two people.
    - A failed item ends its request: the built row allows one item per request (`payout_items_withdrawal_request_id_unique`). The money is ready again and the doctor asks anew, after correcting the account. spec/05 says "back to approved"; the built one is followed.
    - We send nothing to a bank by computer. The file or list for the bank is typed or downloaded; WP-24 may make it nicer.

### Comparing with the bank

41. **One list of differences, eight kinds:**

| Word | Meaning | Usual end |
|---|---|---|
| `bank_only` | the bank has a paid payment that is not paid here | the check settles it by itself; else a person |
| `ours_only` | paid here, unknown at the bank or in the file | a person, at once |
| `amount` | another amount or currency | the whole taka go back (15), the rest in the bank's panel |
| `twice` | two paid tries on one number | a sign only: the second one has its own row and goes back (12) |
| `refund_unknown` | sent (a refund, or wallet money to a card), and nobody can say whether it arrived | look into the bank's panel |
| `unused_waits` | unused money without a refund row for more than an hour | a programmer, at once |
| `refund_amount` | the file has another refund than we do (refunds and wallet money to a card) | a person |
| `ledger` | the balances and the lines do not agree (`BalanceAudit`), or a sum of decision 42 is wrong | a programmer, at once |
| `paper` | the lines of a paper do not add up; a receipt paid by the wallet alone names neither a payment nor a refund | a programmer, at once |

   A row closes with a note, or by itself when the next run finds both sides equal (`gone`). A row older than 2 days turns red on the first finance page.
42. **Every night:** ask the bank about every payment of the last 7 days that is not paid here and every paid one of yesterday; ask about open refunds and wallet money on its way to a card; look for `unused_waits`; run `BalanceAudit`; compare `2210` with its list (17), `2220` with the baskets at the bank, `1200` with the open dues, `2100` with the earning rows. The last four cost one query each and find a mistake of ours within a day. The result has a line on the health page, with the time of the last run and how long it took.
    - **Two parts that do not wait for each other.** `NightlyCompareJob` asks the bank, on the queue `payments`. `NightlySumsJob` runs `BalanceAudit` and the comparisons of the sums, on the queue `reports`, where a job may take 300 seconds.
    - **Small batches and a kept place.** One batch takes the next 100 rows after `night_runs.last_id`, asks one after the other, writes the place after each answer, starts no new question after 40 seconds and sends the next batch to the end of the queue. So a job stays under its 60 seconds even when the last question takes 15, there is one batch at a time, and a patient who pays at night waits for one batch at most, not for the whole night.
    - **A stopped night goes on.** `SweepMoneyJob` sends the next batch when a run is not finished and has not moved for 10 minutes. A question asked twice does no harm (S1). A night that is not finished by the next evening is a red line on the health page, with the number that was not asked.
43. **The bank's file** (AD-43): CSV or XLSX, at most 5 MB, read as data (no formula is ever run), the same file twice is refused by its hash. The four headings are typed once and stand ready for the next file. The sum that came in, from our own bank statement, is typed too, and the file has to add up to it. A file that does not fit shows the first wrong line and imports nothing. Rows stay in paisa. One entry per file (P17): the sum the bank paid, rounded half up; the fee is the rest. Paisa that are lost by rounding, less than one taka per file, stand on the import page.
    - Until the accountant has named the balance with which the books start (A7), the money page says in one line: "The bank account may stand below zero here: the books do not know what was in it before they began."
    - spec/02 books each row alone. With paisa in each row that would drift from the bank account by up to half a taka per payment (CR-13-05).
    - A cell that begins with `=`, `+`, `-` or `@` gets a quote mark in every export of ours.

### Shared

44. **Second eye, one rule for all** (`TwoPeople`): threshold from `money.two_person_threshold_taka`; asker, approver and beneficiary are three different people, and neither of the first two stands on the side of the third (releasing a held payment included). **Compared by login AND by the hash of the phone number:** one person may have a staff login and a patient login on the same phone, two different ids; the trigger and the Action both ask it, and a test uses one phone with two logins; asked again at the approval; a request ends after 7 days. If only one finance person exists, an admin is the second one. **So at least two people with these rights must exist**, or big refunds and every payout stand still.
45. **Signs of fraud:** `repeated_refunds` in the table `fraud_signals` (it exists, `2026_12_12_000140` l.64) when a payer has 3 refunds by hand or late cancels in 30 days (NEW `refunds.signal_count`). It blocks nothing. The page AD-24 is not ours.
46. **Permissions.** The existing keys, and three new ones: `payments.payout_account.change_own` (doctor, duty doctor, supervisor), `payments.held_payments.decide` (finance, admin), `payments.payout_holds.lift` (finance, admin). Every one of them that moves money asks for the PIN again.
47. **New settings (eleven):** `payments.enabled` yes (bool, `settings.edit`, for everybody, counts at once, PIN of the class money; description: "Takes new payments. Off: no new payment starts; checks and refunds go on."), `payments.min_minutes_left` 2, `payments.check_plan` (minutes and days of decision 12), `payments.held_hours` 24, `payments.nightly_check_limit` 5000, `refunds.retry_count` 3, `refunds.signal_count` 3, `payments.unknown_after_minutes` 15, `refunds.send_after_minutes` 10, `documents.issuer` (name, address, telephone; BIN may be empty), `reconciliation.red_after_days` 2. Changing one needs the PIN, as every money setting does. **`money.two_person_threshold_taka` itself needs a second person** (kind `setting_value`): otherwise one person lifts the limit first and then pays alone. The settings page has no second person today, so 13a builds it once, small: `SettingsService` refuses the change with "a second person must agree" and makes a request in its place; a trigger on `setting_changes` lets the value through only in the transaction of the agreement; such a key cannot be set for a later day. WP-14 adds its own keys to the same list.
48. **Data rights.**
    - `payments.money` in "my data": payments, refunds, wallet, dues, receipts of the person and of the payer. The five rows of `person-data-map.php` l.102 to 106 are switched on, the new tables get rows. `doctors.payout_account` is exported today by `Doctors/Support/DoctorDataSection.php` l.58: it stays, to the doctor only.
    - **An account with money in it is not deleted:** blocker words `wallet_balance`, `open_due`, `money_under_way` (an attempt the bank still answers, a held payment, money that came for nothing and has no refund that lives, a refund whose last try has not arrived, a failed one included, a cancelled booking whose debt is not settled, a request that waits for a second person, an open wallet payout). The page says how to get to zero. **There is no `earnings_open`** (28 Dec 2026): only the login of a person is erased, and such a login is never a doctor (`persons_user_kind_guard`, `doctors_user_kind_guard`); of doctors only an applicant who was never approved goes, and they earned nothing. So this word could never be said.
    - **What the office wrote about a payer** (why it decided about a held payment, why it asked a second person, why a due was let go, the note of a refund and of a difference) stands in the row of the money and never in the audit log, goes when the PAYER is erased, and is in no copy of anybody's data. Our answer to a request for money back is in the copy of the payer.
    - Money rows are kept for `retention.finance.years` (7) and point at the tombstoned person. The payment account of a doctor and of a wallet payout is wiped 90 days after the last payout, except the last four digits.
    - Somebody who left a family sees their own payments of before, with number, date and sum only.
49. **Notices**, in-app only, without a health word, a speciality or a doctor's name: paid; we are checking; money decided / sent / arrived in the wallet; sent money failed and we are on it; difference in the wallet; due added, paid, waived; receipt ready. Doctor: share released (one a day), withdrawal approved, refused, paid, failed; account changed. Finance: held payment, difference, request waiting. Recipients of the patient's side: the payer, not the whole family; for debts of the person `PersonSide` with the scope `payments`.
50. **What leaves our house:** to SSLCommerz go the amount, our number, the payer's display name, the payer's phone, the fixed words "Health service", our addresses, city "Dhaka", and an e-mail of ours where they demand one. Never the patient's name when it is another person, never a doctor, speciality or booking number. **Of a card we store:** its brand, nothing else.
51. **Duty hours:** when WP-11 closes a shift, `PayShiftJob` writes one earning row per doctor: minutes between coming and going, inside the shift, at the rate that the closed shift carries (`duty_shifts.hourly_rate_taka`), half up to whole taka. Never came: no row. Forgot to go: the end of the shift, and a mark for finance. Released after the same 7 days, so there is time to object.

## Threat model

| # | What could go wrong | What stops it | Test |
|---|---|---|---|
| T1 | A patient changes the amount in the browser | the browser sends no price; the shown total is only compared (decision 4) | `PriceIsOursTest` |
| T2 | A forged notice "paid" | a notice is a hint; our own question to the bank decides (11, 12) | `ForgedNoticeTest`: right number, right amount, right signature, and the bank says no |
| T3 | A real payment of 10 taka is sent with the number of a booking of 500 | five equal things, to the paisa (13, S3) | `AmountAndCurrencyTest`: 1 taka less, 50 paisa more, 500 USD; the 24 hours pass; "refuse" gives back what came, never the price |
| T4 | An old paid answer is played again for another booking | `tran_id` is ours, unique and tied to one basket; `val_id` is only asked, never trusted; one ledger entry per payment (`journal_entries_one_per_source`) | `ReplayTest`: the `val_id` of A sent with the number of B |
| T5 | The browser comes back with "success" and nothing was paid | the return page writes one diary row and nothing else (10) | `ReturnPageTest` |
| T6 | The return address is used to send people to another website | 303 only to our own named route | `ReturnPageTest` |
| T7 | Somebody plays the bank (false certificate, changed DNS) | the certificate is checked everywhere; the host is fixed in code; no redirect is followed | `GatewayLineTest`: false certificate, redirect, http address |
| T8 | The notice address is flooded | limiter, 16 KB, unknown number = no row, one check per payment at a time | `NoticeFloodTest` |
| T9 | A patient pays twice or late and the money stays with us | lines S5 to S9: recorded in every case; `2210` is compared with the open refunds each night | `SettleTableTest`, races M1 to M5 |
| T10 | The same wallet money is spent on two bookings | put aside before the bank is asked; the ledger refuses below zero (8) | race M6 |
| T11 | One debt is paid back twice | one live refund per cause and basket; one ledger entry per refund; stamp in the same transaction; one number at the bank, never a second (21, 24) | `RefundOnceTest`, races M7, M8 |
| T12 | A refund goes to somebody else | the bank sends it to the card that paid; the wallet belongs to the login that paid; no form asks for a card or a number | `RefundGoesHomeTest`: the caregiver cancels, the parent paid: the parent gets it |
| T13 | A staff member gives money to a friend or to themselves | second person above the sum of 24 hours; own side refused; reason, audit; the database refuses the payer as approver (26, 44) | `TwoPeopleTest`: ten times 1,900; own child; own login as approver by plain SQL |
| T14 | A finance person makes and approves a payout with their own earnings in it | Action and trigger (40) | `OwnPayoutTest` |
| T15 | A thief takes over a doctor's login and changes the bank account | PIN and second step, 48 hours, notice on every channel, hold after a phone change with a reset (39) | `AccountChangeTest`, `PayoutHoldTest` |
| T16 | The account is changed after the batch was approved | the item carries its own copy (40) | `ItemKeepsAccountTest` |
| T17 | The books drift and nobody sees it | nightly comparison of the sums of decision 42; append-only lines (42) | `NightlySumsTest`: one false row by plain SQL, the list shows it |
| T18 | A health word reaches the bank, a receipt or a notice | fixed list of fields (35, 49, 50) | `WhatWeSendTest`: the exact list of keys and values of the call |
| T19 | A card number lands in our database or log | the bank's page asks for it, not ours; the diary keeps a fixed list (11) | `NoCardTest`: a notice with card fields; database and log are searched |
| T20 | The password of the store appears in a log or an error page | read only by the client class; the web address of the calls is never logged, because the password is part of it; exceptions carry our words | `StorePasswordTest`: every failure of the call, then log and answer are searched |
| T21 | Somebody reads other people's payments | payer or finance; 404 for all others; files through signed links | `PaymentIdorTest`: every route x stranger, ex-caregiver, other adult of the family, doctor |
| T22 | A hostile file as "bank report" | size, type by content, no formula, no outside entity in XLSX, streaming reader (43) | `BankFileTest`: zip bomb, XXE, formula, wrong columns |
| T23 | The practice bank page works on the real website | two locks (2) | `GatewayBindingTest`, all mixes |
| T25 | A stolen card is turned into cash through the wallet | card money goes back to the card first; else own name, 48 hours, notice, two people (29). A charge-back stays our loss | `WalletOutTest` |
| T24 | A PDF worker reads files or calls the inside network | container without a network, only our own text as input, everything escaped (36) | `PdfInputTest`: a name with `<img src=...>` |

Not stopped here, said openly: a patient with a stolen card. The bank's risk mark is our only sign; the bank takes such money back from us later (a charge-back). SSLCommerz's page says nothing about how it tells us, so it will show up as a difference `amount` or `refund_amount`. Question to them before real money.

## Lock order

WP-12's order stays (person, login, slots, seat, booking, queue entry, consult). Ours stands behind it. **Every write takes its rows in this order and skips what it does not need:**

9. the baskets (`checkouts`), by id
10. dues, by id
11. payments, by id
12. refunds, then wallet payouts, by id
13. earning rows
14. withdrawal request, then batch, then its items (the built `payout_items_guard` goes request, then batch, 000930 l.282 ff; the Action locks both before it touches an item)
15. ledger balances. `LedgerPoster` takes them in the order of the account ids. One exception: whoever must read a doctor's ready balance before deciding locks that `2110` row first. No circle: `2120` is only ever reached with `2110` of the same doctor in hand
16. in a transaction of its own: person, then the number counter, then the paper

| Write | Rows it takes |
|---|---|
| `StartPayment`, first step | 1, 2, 5, 9, 10, 11, 15. No slot: it changes nothing there |
| `SettlePayment` | 1, 3, 5, 6, 7 (through `CheckoutPurpose::lock`), then 9, 10, 11, then S6 is judged, then `ConfirmBooking` (it takes rows we already hold), then 12, 13, 15 |
| the hold ends (WP-12's job, then our listener or the sweep) | WP-12's transaction first; ours after it: 9, 10, 11, 15 |
| `SettleBookingDebts` (all baskets in which this booking was paid) | 5, 9, 10, 11, 12, 13, 15 |
| refund by hand: asked, approved, refused | 2 (the payer's row is written: the sum of 24 hours is read under it), 5, 9, 10, 11, 12, 13, 15 |
| refund sent, done, failed; wallet money to a card the same | 9, 11, 12, 15 |
| waive a due | 10, 15 (a due that a basket holds is refused under this lock) |
| wallet by hand | 2, 15 |
| wallet money out: asked, approved | 2, 9, 10, 11, 12, 15 |
| `PassMoney::settle` | inside WP-19's transaction, which holds 1 to 7: 9, 10, 12, 13, 15 |
| release of earnings | 5, 13, 15 |
| approve a withdrawal; make, approve, mark a batch | 14, 15 (`2110` first) |
| issue a paper | 16 only |

The built triggers go from the payment to its basket (`payments_guard` l.126, `payments_total_guard` l.158; plan-WP-04 l.191), and so do those of refunds (l.368) and of paid dues (l.490). So **no code ever writes a payment, a refund or a paid due without holding its basket**; an architecture test looks for it. Every write runs as the outermost `DB::transaction(..., 3)`, reads again inside, and calls nobody outside before the commit. A row that is only locked is not enough at REPEATABLE READ (repo CLAUDE.md): basket, booking and refund are always written.

**Races, on two connections, at READ COMMITTED and REPEATABLE READ, in both orders, seen red first with the wrong shape:**

| # | Race | What must be true |
|---|---|---|
| M1 | the notice, the waiting page and the nightly job settle one payment | one entry, one confirmed booking |
| M2 | two payments of one basket | one buys, one goes back |
| M3 | settle against "the hold ran out" | paid with a time, or `unused` with a debt. Wallet part once |
| M4 | settle against the patient's cancel | the two known ends of R6 of WP-12, money recorded in both |
| M5 | settle against a due that arises | the payment is recorded (G2) |
| M6 | two baskets, one wallet of 100 | one gets it |
| M7 | the debt job twice; the debt job against the office that overrules a no-show | one refund row, with the share that was read under the lock |
| M8 | two workers send one refund | one call with one number |
| M9 | two refunds by hand of one payment; two of 1,900 for one payer on two baskets | together never above the payment; the second of the two waits for a second person |
| M10 | due paid alone against due in a basket; against a waiver | one end |
| M11 | refund against the release of the earnings | taken from `2100` or from `2110`, never from both, never from none |
| M12 | withdrawal approved against a refund that takes the share back | approved with what is really there, or refused |
| M13 | two batches take one request | one |
| M14 | account changed against batch made or approved | the old account in a batch that waits and cannot be approved any more (cancel, make anew), or the new one with 48 hours |
| M15 | 20 receipts at once | 20 numbers without a gap; one failure in the middle leaves none |
| M16 | wallet payout against wallet used in a basket | one |
| M17 | a new tap against the answer to the old attempt | one buys; the other is closed or goes back |
| M18 | the debt job against a basket that takes the due of this booking | netted, or in the basket; never both |
| M19 | two workers send one wallet payout to a card | one call with one number |

## Routes: who may call each one (deny by default)

Web routes of patients carry the same middleware as in plan-WP-12. "PIN" = step-up. Every id has `whereUuid`. A POST that moves money takes an `Idempotency-Key` in the API and a form token on the web.

**Public (no login)**

| Route | Limiter | Writes |
|---|---|---|
| POST `/webhooks/sslcommerz/ipn` | `webhooks` | diary row, job. No form token |
| POST and GET `/payments/sslcommerz/return/{success or fail or cancel}` | `public` | diary row; 303. No form token. These two are the only exceptions; a test lists them |

**Patient (13a)**

| Route | Permission | Input | Limiter |
|---|---|---|---|
| GET P`/bookings/{booking}/pay` | `payments.checkout.pay`, scope `payments` for a caregiver | wallet yes or no | `api` |
| POST P`/bookings/{booking}/pay` (WP-12's route, new body) | same | wallet yes or no, total shown | `booking_write` |
| GET `/app/payments/{payment}/wait` and its question | payer | none | `api` |
| GET `/app/payments`, `/app/payments/{checkout}` | `payments.payments.read_own` | cursor | `api` |
| GET `/app/payments/papers/{invoice}` (signed) | same | signature | `api` |
| POST `/app/payments/{checkout}/refund-request` | `payments.refunds.request` | reason; one row in `refund_requests` | `booking_write` |
| POST `/app/refunds/{refund}/to-wallet` | same; only before it was sent | none | `api` |

**Patient (13b):** GET `/app/wallet` (cursor); POST `/app/wallet/payouts` (amount, account; PIN; `booking_write`); GET P`/dues`; POST P`/dues/{due}/pay` (`payments.dues.pay_own`). The offer page of a pass is WP-19's; it calls `PassMoney`.

**Finance and admin**

| Route | Permission | PIN |
|---|---|---|
| GET `/admin/money` (first page: owed `2210`, held, waiting requests, red differences) | `payments.ledger.read` | |
| GET `/admin/money/payments`, `/{payment}`; POST `/{payment}/release`, `/refuse` | read: `payments.ledger.read`; decide: `payments.held_payments.decide` | yes |
| GET `/admin/money/refunds`; POST same (by hand), `/{refund}/approve`, `/refuse`, `/again`, `/to-wallet`, `/panel` (arrived or not; always two people) | `payments.refunds.issue` | yes |
| POST `/admin/money/checkouts/{checkout}/refund-request` (operations, for a patient, with a reason); `/admin/money/refund-requests/{request}/answer` (finance) | `payments.refunds.request`; `payments.refunds.issue` | no; yes |
| GET `/admin/money/papers`; GET one (signed) | `payments.ledger.read` | |
| POST `/admin/money/approvals/{approval}/approve`, `/refuse` | the right of the thing asked for | yes |
| 13b: GET `/admin/money/dues`; POST `/{due}/waive`; POST `/admin/money/wallets/{user}/adjust`; GET, POST `/admin/money/wallet-payouts...` | `payments.dues.read`, `.waive`, `payments.balances.adjust` | yes |
| 13c: GET `/admin/money/withdrawals`; POST `/{request}/decide` | `payments.withdrawals.decide` | yes |
| 13c: GET, POST `/admin/money/batches`, `/{run}/approve`, `/{run}/items/{item}/paid`, `/failed`, `/returned`, `/{run}/cancel` (a draft only) | `payments.payout_runs.create`, `.approve`, `payments.payout_items.mark_paid`; the whole account number needs `doctors.bank_details.read` | yes |
| 13c: POST `/admin/money/payout-holds/{doctor}`, `/lift` | `payments.payout_holds.lift` | yes |
| 13c: GET, POST `/admin/money/bank-files`; GET `/admin/money/differences`; POST `/{difference}/solve` | `payments.reconciliation.run` | solve: yes |
| 13c: GET `/admin/money/ledger` (account, days, cursor) | `payments.ledger.read` | |

**Doctor (13c):** GET `/console/earnings`; POST `/console/earnings/withdrawals`, `/{request}/cancel` (`payments.withdrawals.request`, PIN); GET, PUT `/console/earnings/account` (`payments.payout_account.change_own`, PIN and second step); GET `/console/earnings/statements/{item}` (signed).

**API `/api/v1`:** the names of spec/05 section M08 (l.320 ff) for patient and doctor, same Actions. `/admin/...` stays web only. GET `/bookings/{id}/pass-offer` comes with WP-19.

## Files that change (all NEW unless marked)

- `database/migrations/2026_12_24_013000` to `013025`
- `app/Modules/Payments/`
  - `Contracts/{PaymentGateway,CheckoutPurpose,PassMoney,RefundDoor}.php`; `Enums/{CheckoutStatus,PaymentStatus,HoldReason,UnusedReason,RefundStatus,DifferenceKind}.php`; `Models/*` MODIFIED
  - `Gateway/{SslCommerz,SslCommerzAnswer,VerifySign,PracticeGateway,GatewayOff,GatewayBinding,DiaryFields}.php`
  - `Support/{Postings,PriceLines,WalletBalance,RefundParts,TwoPeople,PaymentLabel,NumberSeries,GatewayDoor}.php`
  - `Actions/Checkout/{QuoteCheckout,StartPayment,SettlePayment,LetGoOfBasket,DecideHeldPayment}.php`
  - `Actions/Refunds/{OpenRefund,SettleBookingDebts,SendRefund,RecordRefundAnswer,RetryRefund,RefundByHand,DecideRefund,AskRefund,TellPanel}.php`
  - `Actions/Papers/{IssuePaper,RenderPaper}.php`
  - 13b: `Actions/Wallet/{AskWalletPayout,DecideWalletPayout,AdjustWallet}.php`, `Actions/Dues/{PayDue,WaiveDue}.php`, `Support/PassMoneyDesk.php`
  - 13c: `Actions/Earnings/{ReleaseEarnings,PayShift,AskWithdrawal,DecideWithdrawal}.php`, `Actions/Payouts/{MakeBatch,ApproveBatch,MarkItem,CancelBatch,OpenPayoutHold,LiftPayoutHold}.php`, `Actions/Bank/{ImportBankFile,CompareSums,SolveDifference}.php`
  - `Jobs/{CheckPaymentJob,AskOpenPaymentsJob,SettleBookingDebtsJob,SweepMoneyJob,SendRefundJob,AskOpenRefundsJob,IssueMissingPapersJob,RenderPaperJob,NightlyCompareJob,NightlySumsJob,ReleaseEarningsJob,PayShiftJob}.php`
  - `Listeners/*`, `Policies/*`, `DataRights/{MoneySection,OpenMoneyBlocker}.php`, `Http/*`, `routes/{web-pay,web-wallet,console,admin,api,webhooks}.php`, `README.md` MODIFIED
- `app/Modules/Booking/Support/BookingPurpose.php` (13a, the lead); `Defaults/PracticePayments.php` removed
- `app/Modules/Doctors/Actions/ChangePayoutAccount.php` (13c)
- `app/Core/Documents/PdfMaker.php` with its binding; `deploy/` + compose: the PDF container; `app/Core/Ledger/{ChartOfAccounts,EntryKind,LedgerPoster,Models/JournalLine}.php` MODIFIED
- `app/Core/Queues/QueueName.php` (+ `payments`), `config/horizon.php` (+ `supervisor-payments`), `app/Core/Settings/Checks/DocumentNumberPrefixes.php` (34) MODIFIED
- `app/Core/Files/Bucket.php` MODIFIED: `ClinicalDocs` to `Envelope`, and the comment above `encryption()`, which says today that generated PDFs rely on bucket encryption; `app/Core/README.md` MODIFIED (same sentence); `tests/Unit/Core/Files/ObjectPathTest.php` l.61 MODIFIED. `ObjectPath.php` and `FileStore.php` stay as they are
- `config/payments.php` (names of the environment variables only); `.env.example` MODIFIED (empty values)
- `resources/js/pages/patient/payments/{pay,wait,index,show}.tsx`, `pages/patient/{wallet,dues}.tsx`, `pages/console/earnings/{index,account}.tsx`, `pages/admin/money/*.tsx`; `resources/js/kit/money/{price-lines,refund-track,amount}.tsx` with tests and gallery entries
- `resources/js/types/payment-pages.d.ts`; words `lang/json/{payments,payment_errors,wallet,earnings,money_office,papers}/{bn,en}.json`
- MODIFIED shared lists: settings catalogue, permission matrix, person-data map, chart seeder, notice templates, `horizon.php`, `routes/console.php`, `seed_version`, menus, architecture rows; `NEW database/sample/MoneySample.php`

### Shared files and their one owner

| File | Owner | When |
|---|---|---|
| Migrations, enums, models, factories, contracts, `Postings`, `RefundParts`, `TwoPeople`, `PracticeGateway`, `BookingPurpose` | lead | step 1 of 13a |
| `StartPayment`, `SettlePayment`, `LetGoOfBasket`, `OpenRefund`, `SettleBookingDebts` | the lead, or one builder whose code the lead reads line by line | step 1 of 13a |
| Route files with empty controllers, rows of the architecture tests, `payment-pages.d.ts` with the field list of every answer | lead | step 1 of each part |
| Settings, permissions, notices, `QueueName`, `horizon.php`, `DocumentNumberPrefixes`, `console.php`, menus, `payment_errors` | lead | step 1 of each part |
| Each other file | the one group named below | step 2 |
| `person-data-map.php`, `DataRights`, `MoneySample` | the last group of each part | last |

## Order of work

**0. Before anything (lead).** WP-12a on `main`; Joy's "accept plan"; the accountant has the questions. Six tries, answers into `verify-WP-13.md`:

1. The way back from the bank page in Chrome, Firefox and Safari: a cross-site POST without our cookie (`config/session.php` l.211, `lax`), then 303, then the login is there.
2. 30 Bangla words as PDF: Chromium container and mPDF side by side; memory and time.
3. With K1: one session, one payment with a test card and a later end date than the printed one.
4. With K1: the same `refund_trans_id` twice; what the bank answers; what the question by `tran_id` shows after a refund.
5. With K1: pay 20 minutes after the session was opened. Is there an end that the page does not name?
6. With K1: how the report in the panel looks, if the sandbox has one.

**1. 13a, lead alone:** migrations 013000 to 013015, the repairs G1 to G6 and M4 (each red first), `Postings` against the table of decision 17, `StartPayment`, `SettlePayment` with S1 to S9, `MoneyStoriesTest` from the first day, M1 to M8, M17, the practice bank page, `ClinicalDocs` to `Envelope`. After this step a booking can be paid and paid back in a test, without a single page.

**2. 13a, side by side,** each in its own worktree with its own test database:

| Group | Builds | Files it owns | Test database |
|---|---|---|---|
| A `gateway` | the client of SSLCommerz, signature, diary, notice, return, check plan | `Gateway/{SslCommerz,...}`, `CheckPaymentJob`, `AskOpenPaymentsJob`, `routes/webhooks.php` | `dorodi_test_wp13a_a` |
| B `pay-pages` | pay, wait, my payments, the refund line in WP-12's dialog | `Http` for patients, `pages/patient/payments`, `kit/money`, words `payments` | `dorodi_test_wp13a_b` |
| C `refunds` | send, ask, retry, by hand, held payments, finance pages for them | `Actions/Refunds/{SendRefund,RecordRefundAnswer,RetryRefund,RefundByHand,DecideRefund,AskRefund,TellPanel}`, `DecideHeldPayment`, `pages/admin/money/{index,payments,refunds}`, words `money_office` | `dorodi_test_wp13a_c` |
| D `papers` | numbers, receipts, credit notes, PDF | `Actions/Papers`, `Core/Documents`, the container, words `papers` | `dorodi_test_wp13a_d` |
| E `night-rights-sample` (after A to D) | nightly comparison, data rights, sample data | `CompareSums`, `NightlyCompareJob`, `NightlySumsJob`, `DataRights`, `MoneySample` | `dorodi_test_wp13a_e` |

**3. Stitching, two browsers, verify, pull request** (lead). On the practice bank: pay, fail and pay again, close the browser and be paid all the same, late with the time free, late with the time gone, twice, risky, cancel to the card, cancel to the wallet, pay with the wallet. With K1 the first four again on the real sandbox. Bangla and phone width first.

**4. 13b** (migration 013020): lead: `PassMoney` with M5, M10, M16, M18, M19. Then F `wallet` (`dorodi_test_wp13b_f`): page, money out, by hand; G `dues` (`dorodi_test_wp13b_g`): page, pay, waive, `PassMoneyDesk` against factories.

**5. 13c** (migration 013025): lead: `ReleaseEarnings`, `DecideWithdrawal`, `MakeBatch`, the own-payout trigger, M11 to M14. Then H `doctor` (`dorodi_test_wp13c_h`): earnings, account, withdrawal, statement, duty hours; I `payouts` (`dorodi_test_wp13c_i`): decide, batch, items, holds; J `bank` (`dorodi_test_wp13c_j`): file, differences with the words of every kind in Bangla and English (13a wrote none), ledger page. The sentence `money_office.home.red_differences` changes when this list is there: until then it names no page to go to.

Rules for every group: as in plan-WP-12 (red commit first, `slot.sh`, `Clock`, no edits in files of others). **No test ever calls the real sandbox**; the tries of step 0 and the browser round do, by hand.

## Proof

`PHP <files>` = `php artisan test <files>` in the Docker image on the builder's own database, through `slot.sh light`.

| Check | Command |
|---|---|
| Each new rule refuses one bad row and lets one good row through; G1 to G6 and M4 red on the old schema; up, down, up with rows | `PHP tests/Feature/Schema/Wp13SchemaTest.php` |
| Every line P1 to P19: accounts, sums, second call refused | `PHP tests/Feature/Payments/PostingsTest.php` |
| Random stories (pay, late, twice, wrong amount, two baskets, pass, due, cancel, by hand "alone" and "as the rule", wallet out, payout). After every step: entries balance; no account below zero but the three that may; per payment, basket and booking never more back than paid; the doctor's part between 0 and the share, and 0 when a rule gave back 100 %; no booking takes from `4110` or `4100` what another one left there; `2210` = its list. The doctors have different shares, some bookings run with `pass_through`. At the end: no debt open, the books equal what the bank holds, and what the patient gave = what the consults cost - what they owe + the wallet | `PHP tests/Feature/Payments/MoneyStoriesTest.php` (seed printed; 50 stories of paying and 40 of refunds in the daily run, about three minutes each; before a pull request 300 with new seeds, and 1,000 in the night after it; 10,000 before a release. Changed 29 December: against the real tables 100 stories take 2 to 3 minutes, so 10,000 of both kinds need 8 to 9 hours of a quiet PC) |
| The same rules without a database, before a line of code: with each of the 26 old rules alone (seed 20261224, 5,000 stories each) it breaks; `OVER` and "what is left to us, read at the offer" only once in 5,000, so each of them has a named test. With the new rules 0 of 100,000 (seeds 20261224 to 20261233, 10,000 each, about a minute). **It does not play:** two transactions at once, more than one login (the due of one parent paid by the other), two people, how long we ask the bank, papers, duty hours, a real database | `python model.py` in `wp08-scratch/p13`; the output is `model.txt` |
| The cases on which the old rules broke, by name: refund over two baskets; a due paid in another basket; share smaller than the due; "alone" then "as the rule"; netted, then the doctor's part; too late with a part from the wallet; wallet alone, then refunded; into the wallet instead, with a wallet part; failed, then valid; twice on one number; bank silent, then a new tap; wrong amount and 24 hours; approved and never sent; numbered and no answer; by hand before a pass; the offer over, then a tap; goodwill, then 100 % by a rule; a due waived, then 100 %; by hand "as the rule", then a rule; lost answer of wallet money to a card; a fee difference too late; a held payment refused; 50 paisa, closed, asked again; `pass_through` and "we alone"; a pass between doctors with different shares | the same file, one case each |
| The worker dies after each commit; the sweep ends every story | `PHP tests/Feature/Payments/KilledWorkerTest.php` |
| M1 to M19 | `PHP tests/Feature/Schema/Concurrency/Wp13MoneyRaceTest.php` |
| Start and settle: S1 to S9, each twice and out of order | `PHP tests/Feature/Payments/Settle` |
| The bank's client against stored answers: each state, broken JSON, 500, no answer, false certificate; exact fields sent | `PHP tests/Feature/Payments/Gateway` |
| No row is locked while the bank is asked | `PHP tests/Feature/Payments/NoCallInTransactionTest.php` |
| Every job that talks to the bank goes to `payments`, none to `critical`; the queue has a worker in every environment; no job may last longer than its connection waits | `PHP tests/Architecture/QueuesTest.php` |
| The night: 250 payments are three batches; killed in the middle it goes on behind the last answer and asks nobody twice but the one that was open; a bank that takes 15 seconds a question still keeps each job under 60; the limit is reached and said; the sums run although the bank does not answer | `PHP tests/Feature/Payments/NightRunTest.php` |
| `payments.enabled` off: no page, no tap and no API call starts a payment; a notice, a check, a refund and the night go on; on again without a restart | `PHP tests/Feature/Payments/PaymentsSwitchTest.php` |
| A second payment company in the test (smallest sum 20, account of its own): the rest for the bank, the entries P2, P5, P7, P11, P17 and the bank number that both companies use | `PHP tests/Feature/Payments/SecondGatewayTest.php` |
| Other letters in `documents.number_prefix`: the next receipt carries them and the count goes on; the same letters for two kinds are refused | `PHP tests/Feature/Payments/Papers/NumberPrefixTest.php` |
| `occurred_at` of each line is the one of its entry: written by `LedgerPoster`, filled in when it is missing, another one refused; old rows filled; the lines refuse UPDATE afterwards | `PHP tests/Feature/Schema/Wp13SchemaTest.php` |
| Refunds: base, parts, cash before wallet, three thirds, unknown answer, retry, by hand, second person; cancel, settle, pay | `PHP tests/Feature/Payments/Refunds` |
| Numbers and papers. The stored bytes of a receipt do not begin with `%PDF` and hold no readable name; the download gives the same PDF, byte for byte | `PHP tests/Feature/Payments/Papers tests/Unit/Core/Files/ObjectPathTest.php` |
| Wallet, dues, pass | `PHP tests/Feature/Payments/Wallet tests/Feature/Payments/Dues` |
| Earnings, withdrawal, account, batch, holds, hours | `PHP tests/Feature/Payments/Payouts` |
| File, differences, nightly sums | `PHP tests/Feature/Payments/Bank` |
| Strangers, on every route | `PHP tests/Feature/Payments/PaymentIdorTest.php` |
| Words in notices, logs, calls | `PHP tests/Feature/Payments/Privacy` |
| My data, blockers | `PHP tests/Feature/Payments/Rights` |
| Every query uses an index that serves it | `PHP tests/Feature/Payments/Index` |
| Rules of the house | `PHP tests/Architecture` |
| Types, static checks, style | `npm run types:check`; `vendor/bin/phpstan analyse`; `vendor/bin/pint --test` |
| Pages in each state, phone width, keyboard, Bangla | `npx vp test run --project browser resources/js/pages/patient/payments` (and `console/earnings`, `admin/money`) |
| 50 settles at once: number per second written down | `PHP tests/Feature/Payments/Load/SettleLoadTest.php` (own group) |
| Everything | `check.ps1`, by the lead |

Existing tests that change, by the lead, each with its reason: the pinned lists of accounts, kinds, settings and permissions; two tests in `tests/Feature/Schema/PaymentsSchemaTest.php` that pin today's refusals: l.311 (G2: the case "paid" is asked at the new attempt) and l.594 (G5: one debt may have a row in another basket; the same basket stays refused). l.583 and l.1203 should stay as they are: the new functions refuse with the same words (read, not run). `LedgerPosterTest` gets the third account (G6); the `PracticePayments` tests of WP-12.

## Rollback

- **First step is always the switch:** the setting `payments.enabled` to "no" (an admin, at once), or `PAYMENTS_GATEWAY=off` (a programmer, when the settings page itself is the trouble). New payments stop; notices, checks and refunds go on. Nobody's money is stuck by going back.
- **Code goes back, money rows stay.** The old code (WP-12 with its practice door) ignores the new tables and columns. What it would not understand: `on_hold`, `closed`, `netted`, the new reason words. It only shows them.
- **A migration goes back only while its new words are unused.** `down()` of 013000 to 013020 first counts what the old rules would refuse or misread: payments on hold or closed, payments of the practice bank, netted dues, debts with rows in several baskets, baskets with more refunds into the wallet than wallet used, late payments refunded into the wallet, new reasons, new kinds of entries, wallet payouts, papers with other letters than `RCT`, `INV`, `CRN`, `1000-bank` below zero. It stops with the counts and changes nothing. A database on which the practice bank was used goes back only by being made new. Tried as one real migration with `migrate:rollback`; afterwards the schema was compared with the built one, object by object (7,718 columns, rules, indexes, triggers and functions, 0 different). It never deletes or rewrites a money row. With real rows the way is forward: a repair.
- `journal_lines.occurred_at` goes away with its column and stops nothing; the entry still has the time. The old code writes lines without it, and the trigger fills it in.
- **After a restore of a backup** the nightly comparison asks the bank for the last 7 days; for an older gap the same job is started with a date. A payment that the bank has and the restored database lost shows as `bank_only`. The restore drill (WP-26) must include this step.
- Papers and numbers are never taken back. A wrong receipt is answered with a credit note.

## Risks

1. **What the bank's page does not say:** the end of a session, the same refund number twice, the report. Guard: step 0, tries 4 to 6; the design holds in both cases.
2. **K1 comes late.** Guard: the practice gateway. Only group A's last hour and the last browser round wait.
3. **The sandbox differs from the real bank** (risk marks, refunds that "succeed" at once). Guard: first real payments with small sums by our own people, after the contract.
4. **A wrong rule for money is multiplied.** Guard: `MoneyStoriesTest`, the nightly sums, the number `2210` on the first page.
5. **The PDF container is heavy** for the server. Guard: step 0; one worker; mPDF as the other way.
6. **Too few people:** without a second person the big refunds and all payouts stand still (decision 44). Guard: said to Joy (T4); the first page shows what waits.
7. **Fake money looks real.** Guard: a line "test, no real money" on each page and paper while sample mode is on.
8. **Size.** Cuts that lose no safety: the wallet page's own payout form (finance does it on request), the ledger page, the choice "we alone" in refunds by hand.

## Law and tax: what we could verify, and what not

I am not an accountant or a lawyer. This list says what was read, where and when, so that they can start from it.

| Point | What we read | How sure |
|---|---|---|
| VAT on a consultation | medical and health services are named as exempt in the First Schedule of the VAT Act 2012 (our research R4 l.229 to 238, from press) | **not verified:** we could not open the text of the schedule, and we found no page about ONLINE consultations. Two pages of 2026 speak of fewer exemptions and of an exemption for registered start-ups (S.R.O. 147, from 1 July 2026); seen in search results only |
| VAT on our share (commission) | 15 % is the standard rate (PwC Bangladesh, page reviewed 16 Dec 2026); a rule for commission of online platforms since 2025-26 (press) | rate: secondary source. **Whether our share falls under it: not verified** |
| VAT invoice "Mushak 6.3", credit note "Mushak 6.7" | PwC page; vatax.bd for sections 51 and 52 | secondary. We print receipts, no VAT invoices, and say so on them |
| Numbers without gaps, books for 5 years | vatax.bd, section 107 | secondary; one source counts by the fiscal year (July to June). We build without gaps and keep 7 years |
| Refund within 10 days, the same way it was paid, costs on the seller | Digital Commerce Operation Guidelines 2021, clause 3.5.1, in a translation | translation only. Our rule fits: started at once, original way by default |
| A digital wallet needs a permission of Bangladesh Bank | the same guidelines, clause 3.1.9 | translation. That is why nobody can load money (decision 28). **Whether a balance of refunds alone falls under it: not verified** |
| Collecting money for doctors | draft rules of 2025 for payment operators separate a seller from a licensed operator (R4 l.60 to 86) | draft; for the lawyer |

**For the accountant**

- A1. Is an online consultation exempt from VAT? Is our share of it? Does the answer change when we collect the whole fee?
- A2. Is our income the whole fee (then the doctor's part is a cost) or only our share? We book the fee and move the doctor's part out in the same second; the report can show either.
- A3. Do receipt numbers start again on 1 January or on 1 July? Is one series for the whole company right?
- A4. Must tax be held back when we pay a doctor, per share or per hour? Today nothing is held back; a line for it fits between P14's two steps.
- A5. The fee of SSLCommerz that is lost on a refund: our cost, as booked?
- A6. What must stand on a receipt (BIN, address, words)?
- A7. With which balance do the books start (bank account, on which day)? After that opening entry `1000-bank` need not stand below zero any more, and G6 can go again.

**For the lawyer**

- L1. May we keep refunds in a wallet without a licence, if nobody can load it and the money can be taken out at any time?
- L2. May we collect fees for doctors, or must each doctor be a seller of their own at the bank (`pass_through` does not solve this alone)?
- L3. Is mPDF (GPL-2.0-only) a problem in code that is handed to a client? Only if the container is not used.
- L4. The words about refunds on the page.

## Where the documents disagree, and what this plan follows

| Point | Says one | Says another | Followed |
|---|---|---|---|
| Refund in the books | spec/02 rows 6 to 9: one entry when it is done | a promise is a debt from the first minute | two entries over `2210` (17) |
| A late payment in the books | spec/02 row 9: income in, income out | | never income (P5) |
| Base of a refund | spec/02 rule 5: the whole basket | a due inside it belongs to another consult | without dues (22) |
| A failed payout item | spec/05: request back to `approved` | built: one item per request for ever | a new request (40) |
| Bank fee per row | spec/02 row 5 | the bank reports in paisa | one entry per file (43) |
| Share of an instant consult | spec/02 rule 4: split at the payment | no doctor is known then; shifts are paid by the hour (spec/02 l.464) | no share (Question 1) |
| `late_after_hold` | spec/01 l.295: also when the time was free again | built guard: outside the basket only | the built one |
| Fee difference paid apart | spec/02 l.857: refunded with its parent | built: one live row per cause | one row per basket (G5) |
| How receipts are locked | spec/01 l.350: bucket encryption | the file store has none | our own envelope (36) |
| Credit note | spec/02: for every refund | money that bought nothing never had a receipt | only for paid baskets (34) |
| Notice of the bank | spec/05 3.1: store the raw notice | no card data, no names we do not need | a fixed list, encrypted (11) |
| Way back from the bank | spec/05 l.329: GET | the bank sends a POST | both (10) |
| Session ends with the hold | spec/05 l.324 "where the gateway supports it" | no such field found | late is normal (14) |
| Payouts and lists | build-readiness l.103: WP-13; l.114: WP-24 "payout runs, recon queues" | | rules and plain pages here; reports, exports and reminders WP-24 |
| Bringing K1 into the machine | build-readiness l.187: `.env` | | `.env`, by Joy; never in chat or Git |

## Spec changes this plan carries

CR-13-01 four accounts and nine kinds of entries; `1000-bank` may stand below zero (G6). CR-13-02 a refund is two entries. CR-13-03 `on_hold`, `closed`, reasons for unused money. CR-13-04 `doctor_earnings`, `money_approvals`, `money_differences`, `wallet_payouts`, `payout_holds`, `refund_requests`, `night_runs`. CR-13-05 one entry per bank file. CR-13-06 a refund names the origin of its money (G1), one debt may have a row per basket (G5), the settle check of dues (G2), a late payment into the wallet after a failed try (G4). CR-13-07 dues are netted, `owed_taka` counts. CR-13-08 no wallet top-up. CR-13-09 three permissions, eleven settings. CR-13-10 issued papers are frozen. CR-13-11 a second person looks at the sum of 24 hours. CR-13-12 no share for duty doctors (with Question 1). CR-13-13 `clinical-docs` gets the envelope encryption (spec/01 l.350, spec/03 l.534). CR-13-14 the queue `payments`: spec/01 l.272 puts "payment validation" on `critical`; it moves to a queue of its own, and l.272 gets the new name (12). CR-13-15 `journal_lines.occurred_at` from the first day; `journal_entries` is never split (spec/02 l.934, l.1578). CR-13-16 the letters of a paper's number are free in the database and come from the setting (34).

## Interfaces: what the next packages may rely on

- **Everybody:** the queue `payments` is for calls to a payment company only. `documents.number_prefix` and its check belong to this package for receipts, invoices and credit notes; WP-17 adds the kind `prescription` and touches nothing else of it.
- **WP-12:** `GatewayDoor` binds `PaymentDoor`. It is open when a danger list is published (kept from WP-12) and the gateway is bound. We read `refund_to` and never write it. `refund_settled_at` is ours alone.
- **WP-14:** `checkouts.refunded_taka` moves with the DECISION of a refund, in the same transaction, not when the bank is done; a refund the bank cannot do goes into the wallet and stays given back (G4), so it never moves down. Money that is on its way back never counts as money kept. The status `partially_refunded` or `refunded` moves in the same step (guard 000900 l.195). Put discounts between the lines of `PriceLines`; the columns of the basket are there. Extend P2 and P6 in `Postings` with `5100`, `5105`, `5130` and the token book; the fraction of a refund stands on the refund row. A coupon or token must be put aside like the wallet (decision 8).
- **WP-15:** the events `CheckoutPaid`, `RefundDecided`, `RefundDone`, `MoneyNeedsYou`; ids and sums only. It binds `EarningHolds` (37). Wallet money that goes out is told at once, by SMS too.
- **WP-16:** `RefundDoor::owe(bookingId, basisPoints, reason)` is the only way for "not enough service" and "no consent"; the door writes the debt on the booking, WP-16 writes no `refund_bp` itself. The end of the call writes `consults.ended_at`; the release counts from there, not from `closed_at`, which only WP-17 writes. An ended consult with an empty `service_outcome` holds the money until the office has decided (37).
- **WP-17:** when a supervisor or the medical lead closes a consult for a doctor who never signed, WP-17 calls the same door, `RefundDoor::owe(bookingId, refunds.not_enough_service_bp, 'call_not_enough')`, inside the transaction that closes. **The door does not read `service_outcome`:** the talk may count as "enough" and the patient still has no paper. It reads only the booking under its lock: a debt that is there already stays as it is and nothing is owed twice. When the share of the doctor was released before, the refund takes it back from `2110` (37). Test: `OweAfterEnoughTest` (outcome "enough", before and after the release, called twice).
- **WP-17:** `Bucket::ClinicalDocs` is `Envelope` already (36); prescriptions need nothing more.
- **WP-19:** `PassMoney::offer / settle / credit / lapse` (32), inside your transaction and in our lock order. DC-23 is built here.
- **WP-20, WP-22:** implement `CheckoutPurpose`, add your purpose to `StartPayment`'s list and your lines to P2. Partner shares need `2300`.
- **WP-24:** reads `doctor_earnings`, `money_differences`, `payout_runs`; never the ledger lines directly, `Postings` has readers.
- **WP-26:** the retention job needs a path for paid payments, refunds and dues older than 7 years; the restore drill starts the comparison.

## K1: what Joy does, step by step

It is free, it is a test shop, and no paper of the company is needed for the test (their page says "just a few details"; we could not read the fields of the form).

1. Open https://developer.sslcommerz.com/registration/ and choose the sandbox registration. Use an e-mail address that the company keeps.
2. If the form asks for a website, use our test address. If it asks for products, write "health consultation".
3. Two e-mails come: one with the store id, one with the store password (so says the README of their own Java library; read on 24 Dec 2026). The password of the panel is a third thing.
4. Open the file `apps/server/.env` on this PC and fill the three lines that will stand there: `PAYMENTS_GATEWAY=sslcommerz`, `SSLCOMMERZ_STORE_ID=`, `SSLCOMMERZ_STORE_PASSWORD=`. **Do not send them in the chat.**
5. Say "K1 is there". Everything after that is ours: the first test payment, the tries of step 0.
6. Later, for the notices of the bank to this PC: a tunnel for the time of the test (build-readiness l.175). It opens two addresses only, the notice and the way back, on sample data. In their panel the address is entered under "My Stores", "IPN Settings"; we tell you the text. Without the tunnel everything works too, some minutes slower, because we ask the bank ourselves.

**Without K1** all of 13a, 13b and 13c can be built and tested with the practice bank. Only these wait: tries 3 to 6 of step 0 and the browser round on the real sandbox.

## Questions for Joy

Three. Each has an answer we use if you say "default".

1. **How is a duty doctor paid for "a doctor now"?** You have settings for the pay per hour (400, 600 and 300 taka) and a setting for our share of a fee. Nobody has said yet whether both count for the same work.
   - (a) By the hour only. The fee of the patient is ours. If a patient leaves the line and gets half back, the other half is ours too.
   - (b) A share of each patient's fee, no pay per hour.
   - (c) Both.
   - **Default: (a).** With (b) nobody wants the quiet night shift; with (c) we pay twice for one patient. If you want (b) or (c), tell us before the build starts: the books get one more account.
2. **May a patient take wallet money out, to a bank account or bKash?**
   - (a) Yes, with these rules: an open due is taken off first. Money that came from a card or bKash goes back there, as long as the bank takes it. Only the rest goes to an account in the payer's own name, after 48 hours, with a notice to them and two people of yours.
   - (b) No, it can only be used here.
   - **Default: (a).** With (b) nobody with 40 taka in the wallet could close the account, and a lawyer may say that keeping people's money without a way out is not allowed. **The risk of (a):** somebody with a stolen card could try to turn it into cash this way. The rules make it hard, not impossible, and when the bank takes such money back from us, the loss is ours.
3. **Which name, address and telephone stand on a receipt?**
   - **Default:** the name of the app, "Dhaka", and the words "test, no real money". We cannot print a real receipt before you give us the legal name of the company and, if it has one, its BIN.

**Told to you. Say no if you disagree:**

- T1. The doctor keeps a part of a late cancel: with 6 to 24 hours to go half goes back to the patient, and of the other half the doctor gets 80 % as set today, we get 20 %. In the last 6 hours nothing goes back (your answer in WP-12), and the doctor keeps the whole share, as when the patient does not come. It follows from spec/02, rows 7 and 8.
- T2. A patient who does not come pays all, and the doctor gets their share (your setting `noshow.patient_fee_kept_bp`).
- T3. What SSLCommerz keeps for a payment we lose when we pay back. Your setting says so (`payments.gateway_fee_on_refund`).
- T4. At least two people must have the finance or admin right, or no payout can be approved.
- T5. Payouts go out by hand from your bank; the computer keeps the list and the proof.
- T6. A payment that the bank calls risky is looked at within 24 hours, or it goes back. The consult is not kept for that time.
- T7. If we take money back from a doctor after it was paid out, their balance goes below zero and the next earnings fill it. We never ask a doctor to send money.
- T8. If a patient leaves only 1 to 9 taka for the bank, we use a little less of the wallet, because the bank takes no less than 10.
- T9. The money of an earlier due is asked together with the next booking (your answer CR-08). It can also be paid alone.
- T10. If the bank says that another amount came than we asked for, there is no consult for it and nobody waits for a clock: a person gives back exactly what came.
- T11. After a pass to a much dearer doctor a late cancel can leave a debt. Example: the first fee was 200 and is paid, the new one is 1,000, 800 are owed. A late cancel costs half, 500. The patient has paid 200, so 300 stay owed. You can waive it.
- T12. Before the consult is over a refund by hand is always our own cost. The doctor's part is touched only by a rule or after the consult.
- T13. If we gave a patient something back for a complaint, it is counted when they cancel later. Example: 500 paid, 100 given back, a late cancel costs 250, so 150 more go back. Goodwill that should stay on top goes into the wallet.

## Gate

- [x] Plan review in a fresh context: R1 and R2 on 24 Dec 2026; the edits after R2 read line by line by the lead, the model run again by the lead with other seeds (40,000 stories, 0 broken)
- [x] The lead confirms (24 Dec 2026): three pull requests; the repairs G1 to G6 and M4; two entries per refund; the PDF container; three permissions, ten settings
- [x] Joy: questions 1 to 3 as the default (26 Dec 2026); "Told to you" stands
- [x] Joy: "accept plan" (Joy, 26 Dec 2026, on "default, accept plan 13, 14, 15, 16 and 17": "default, make sure in future scaleable and changeable")
- [x] Joy's condition: it must scale and stay changeable. A fresh reader checked the plan on 26 Dec 2026, every finding is folded in or stands in "When we grow", the lead has read the changed lines. No answer of Joy changed
- [ ] WP-12a on `main`
- [ ] Step 0, answers in `verify-WP-13.md`
- [ ] K1 (not needed to begin)

Before real money (not before the build):

- [ ] The accountant: A1 to A6. The lawyer: L1 to L4
- [ ] Contract with SSLCommerz, our server's address registered, their senders in the setting
- [ ] Two people with finance rights, each with their own second step
- [ ] A restore drill with the comparison of the bank
- [ ] First payments by our own people, small sums, one of each kind, paid back
- [ ] The test bank and the sample mode are off, checked by a person

## Review R1 (24 Dec 2026): what was done

| Finding | Done | Where |
|---|---|---|
| B1 one booking, two baskets | guard G5; one row per basket, one entry, one stamp; a due paid elsewhere counts. The l.594 test changes | G5, 21, 22 |
| H1 share smaller than the due | always the due first; `netted_taka`, `owed_taka` | 013010, 22, 27, P6c, T11 |
| H2 wrong amount | no clock, no release; back goes what the bank confirmed | 15, 013005, T10 |
| H3 doctor's part | runs on a stored base. **Changed:** the sum stands on the earning row, because a debt that is netted whole has no refund row | 20 |
| H4 paid too late | the sentence of WP-12 in full; the payment's own amount; no second entry | 21 |
| H5 failed, then valid | S1; asked about for 7 days | 12, S1, 42 |
| H6 locked out by an open attempt | a new tap closes the old one; page address kept; S2 | 6, 013005 |
| H7 lost follow-ups | refund row inside the settle; `SweepMoneyJob` | 13, 14, 24, Q15 |
| H8 numbered, never sent | "the bank's panel says" with two people | 24, routes |
| H9 a patient's request | `refund_requests` | 013010, 26 |
| H10 `money_approvals` too late | moved to 013010, 13a | 013010, order of work |
| H11 card to cash | order of the ways out; the risk stands in the question | 29, Question 2, T25 |
| M1 late with a wallet part | P2 from `2200` | S7 |
| M2 second attempt | asked at each INSERT of a payment | G2 |
| M3 what `2210` holds | the list | 17, 42 |
| M4 wallet alone | `paid`, never `free`; CHECK | M4, 9 |
| M5 two moneys on one number | a row of its own | 12, 013005 |
| M6 wallet part twice | `to_send_taka` | 013010, 23, 25 |
| M7 cancel of a batch | a draft only; "failed" needs two people | 38, 40 |
| M8 way back | four more questions in `down()` | Rollback |
| L1, L3, L5 | queue entry in the locks; two exceptions without a form token; UNIQUE for one living basket | Lock order, Routes, 013010 |
| L2, L6 | P6c, whose `1200`; P15b | 17, 40 |
| L4 | 10 minutes before sending | 23 |
| L7, L8, L9 | approver of a follower, own side; first run of the hours; the switch | 25, 44, 1, 2 |
| L10 | READ COMMITTED is named | What breaks as we grow |

**Not in the review, found while folding:** G6 (our bank account may not go below zero, tried on the database). Found by the model: our part of a refund may ask more from `4110` than the booking left there (17); a refund by hand "as the rule" before a pass breaks the first doctor's share (26); a basket whose offer is over could still be paid from the wallet (32; rare, 2 of 120,000 stories).

## Review R2 (24 Dec 2026): what was done

| Finding | Done | Where |
|---|---|---|
| H1 the word "base" | a rule lifts the base to price x `refund_bp`, never lowers it; by hand adds. New question in the model: 100 % leaves the doctor 0 | 20, `base_taka` |
| H2 wallet money to the card | number before the call, `initiated`, asking, panel; jobs and differences know both tables; M19 | 013020, 24, 29, 41, 42, Lock order |
| H3 unused money without a row | the row is written in the same transaction, one exception; `unused_waits` after an hour | 13, S8, 41, 42 |
| M1 the refused payment comes back | end state `closed` | 013005, 12, S1, 15 |
| M2 the CHECK and the reason | the CHECK does not look at the reason; reason and confirmed sum never change. The hole was seen on the first draft, then closed. **Stricter than asked:** a normal payment must be equal, not only covered | 013005 |
| M3 `pass_through` | our line is `4100`, then `5150`; P6d; played by the model | 17, 18 |
| M4 when it is read | under the locks of the entry; different shares in the model | 17 |
| M5 what the model shows | two new checks of the state find `DUE` and `OVER`; what it does not play is written down | Proof |
| M6 goodwill and a later cancel | T13 | Told to you |
| L1 sources | named for every entry | 17 |
| L2 dues in the lock line | done | Lock order |
| L3 watcher of `1000-bank` | A7, one line on the money page | 43, For the accountant |
| L4 way back | practice bank, reasons, kinds, wallet payouts are counted; real rollback tried | Rollback |
| L5 a refund that waits | holds back nothing | 37 |
| L6 a debt that waits a day | a sentence on the page | 21 |
| L7 flags `odd` and `alone` | out of the checks | `model.py` |

**Also folded in, from the review of plan-WP-16:** the release counts from `consults.ended_at` and waits while `service_outcome` is empty (37, Interfaces; second reading of plan-WP-16, M1); `ClinicalDocs` gets our own encryption before the first paper (36, Files).

**Also folded in, 26 Dec 2026, from the reading for "scaleable and changeable":** the queue `payments` (12), the night in batches (42, `night_runs`), the letters of a number (34, 013010), the company in the key of the bank's number (013005), smallest sum and account asked from the company (2, 7), the switch `payments.enabled` (2, 47), the time on each ledger line (013000). No answer of Joy changed. **These parts came after the trial on the database and were not tried:** `night_runs`, `journal_lines.occurred_at` with its trigger and its way back, the new CHECK on the number, the key with the company in it.

### Departures of WP-13b (29 Dec 2026; the two of the database are accepted by the lead)

- **A table for wallets by hand.** `wallet_adjustments` keeps each goodwill or correction of decision 30 with its reason, who wrote it and who agreed. A line of the ledger can hold no sentence that must be erasable one day (decision 48).
- **One sum for the second person.** Refunds by hand, goodwill into a wallet and waived dues of one payer count together over 24 hours (decisions 26, 30 and 33), read under the lock of the payer's row. Apart, three gifts just below the limit would pass three times.
- **`payout_holds` has the same door for samples as `wallet_payouts`:** a hold may go only while the samples are reset, and only with a sample doctor. Without it a hold on a sample doctor stops the reset.
- **A due that is paid alone is a basket for the due, not for the pass.** `checkouts.purpose_id` of a `fee_difference` basket is the id of the due then; for a pass that is paid now it is the id of the intervention. A due that is waived, netted or paid elsewhere is so found by its own id.
- **`PassMoney` has two ways for "yes" and one for the rest.** `pay()` asks the bank and therefore runs outside of the transaction of WP-19; the booking moves in `PassDeals::accept()` when the money is there. `settle()` (wallet first, then a due) and `credit()` run inside of it. `credit()` is called for a cheaper doctor and also for one of the same price, because the share must go to the new doctor either way.
- **The credit of a pass may be several refund rows,** one for each basket that paid. The intervention names the first, all of them carry its id as their cause. When it only makes an open due smaller, there is no row and no settlement.
- **A consult that cost nothing can be handed on.** It has no row in `doctor_earnings`, so the pass gives the new doctor the first one. A consult with a price of which no doctor has a share (the queue "a doctor now", paid by the hour) cannot be handed on: `settle()` and `credit()` answer 409 `by_the_hour`, no money is taken for it, and `offer()` says so in `why_not`, so that WP-19 can hide the choice.
- **While a payment for the difference is being looked at (decision 15), `offer()` says until when in `checked_until`.** `pay()` answers 409 `being_checked` until it is null again, so the page of WP-19 asks for no money meanwhile.
- **An open due is paid at `GET` and `POST /app/dues/{due}/pay`, without the person in the address.** Whoever owes a due may always pay it, also when they no longer have access to the person. The server asks whether this login owes the due or may pay for the person; for everybody else the answer is the same 404 as for a number that does not exist.
- **Asking wallet money out uses the right `payments.refunds.request`.** There is no right of its own for the wallet; the page of the wallet is read with `payments.payments.read_own`.
- **`POST /app/wallet/payouts/{payout}/stop`** lets the owner stop a request while nobody has paid it. One round of wallet money out runs at a time for each login; a second request answers 409.
- **The clock asks the bank about wallet money on its way in `DueRefundsJob`,** next to the refunds: the same bank call, the same retries.

### Departures of WP-13c (29 Dec 2026; the first four are answered by the lead)

- **A share that nobody earned is never released by itself** (decision 37). It exists only when `refunds.doctor_no_show_bp` is below 100 %: the doctor did not come, and a part of the price was not given back. Once the refund of the rule is through, the share stands in the list "Needs a decision" on the page of refunds. One person says with a reason who gets it, the patient or the doctor, and a second one agrees. Neither of them may be of the side of the doctor or of the patient. With 100 %, as set today, the list stays empty. **Question for the accountant:** whose income is such a rest while nobody has decided, and may it stand on `2100` over the end of a month?
- **A right of its own to agree that a payout did not arrive:** `payments.payout_items.agree_not_paid`, held by finance and by an admin (decision 44: with one finance person the admin is the second one). It lets nobody mark a payout as paid. Asker, second person and doctor stay three people.
- **A doctor who has left** (decided by the lead, 30 Dec 2026) has no login role any more and cannot ask for money. Finance starts the last payout: all that is ready, only to the account on file, and only when that account has stood long enough. A second person agrees (finance or an admin), then the usual batch with its own two people follows. The doctor hears of it by SMS and in the app, without the sum. The papers and the account of the doctor stay until everything is paid. **Question for the accountant:** what becomes of a rest that is smaller than the smallest payout (`payouts.min_withdrawal_taka`)?
- **Another account for a doctor who has left** (decided by the lead, 30 Dec 2026). Finance types it and writes how the person was checked, a second person agrees, the waiting time of a new account runs, and the doctor hears of it at the number we have. Neither of the two may have changed the number of that login or reset its second step. When the office moved the number, the account cannot change until `payouts.bank_change_cooloff_hours` are over: the doctor was told at the old number and has that time to speak up. Once the working data of the doctor is gone, or nothing is owed any more, no account is written. The whole number is shown one at a time, after the PIN, to whoever may ask or agree.
- **A line of the bank is booked once, in whatever file it comes** (decided by the lead, 30 Dec 2026). Lines are compared by number, sum, fee and day; a line without a day counts as the same as one with any day. A file with known lines is refused as a whole and names them. Equal lines inside one file are taken as they are. **To check with the first real report of SSLCommerz:** whether two reports overlap by design.
- **The sum on our bank statement is typed beside the bank's file** (decision 43). The lines of the file must add up to it, to the paisa, or nothing is taken. Else a file with a missing page would be booked as if the bank had paid less.
- **A file that brings us nothing is refused:** when refunds and fees of a period are more than its payments, the bank took money instead of paying. The books have no entry for that yet. It is told to the technical team and to the accountant before one is made up.
- **`payout_items.marked_by`** says who wrote down that an item went out; it is one of the three people of decision 44.
- **A batch is made as a whole or not at all.** When one of its doctors may not be paid, the page names them and nothing is made.
- **A failed item ends its request:** the money is back on the balance, and the doctor asks again, with another account when that was the cause.
- **To lift a stop of payouts takes two people,** and neither of them may be the one who changed the number of that login or reset its second step.
- **Files of the practice bank** may be read while the practice bank is open, so the way can be tried without SSLCommerz. On a real website only files of SSLCommerz are taken.
- **`settlement_rows.resolution_note` is not written.** How a line was solved stands in `money_differences.note`, so the words about a payer have one home. The eraser empties both.

## When we grow

The numbers are estimates, not measurements, until the builders have measured (Q1 to Q16, `SettleLoadTest`). "A day" means paid bookings a day; we start at about 100.

| What | Sign that it is time | About when | What to do |
|---|---|---|---|
| Workers of the queue `payments` | the oldest job there waits longer than 30 seconds | 2,000 a day, or a slow bank | a higher number in the config, no code |
| The nightly question to the bank | the health page says that the daily limit was reached | 5,000 payments in one night (at half a second each about 45 minutes) | raise `payments.nightly_check_limit`; later ask only about what is open and let the bank's file prove the rest |
| `BalanceAudit` adds up every line ever written | the run takes longer than 3 of its 5 minutes | 5,000 a day, after a year or two | each night only from the last proven point on, everything once a month |
| `journal_lines` and `payment_events` | one of them has more than 50 million rows, or a backup takes too long | 10,000 a day | split both by year; the time is on each row already |
| Two balance rows that every payment writes | payments wait for each other longer than a second | about 20 payments in one second | eight rows for each shared account, added up by the reader |
| The counter of receipt numbers | papers come minutes after the payment | about 20 papers in one second | nothing in the payment waits for it; let one job write many papers in one transaction |
| The one PDF worker | a receipt is ready later than 5 minutes after the payment | 5,000 a day | a second worker and a second container |
