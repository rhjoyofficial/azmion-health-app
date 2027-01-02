# Verify: WP-13a Paying, refunds, receipts and the night

- Reads `plan-WP-13.md`. This is the part 13a: pay, refunds, papers, the finance pages for them, the comparison of every night, data rights and sample data of the money. The wallet page, dues and passing a doctor (13b), and the doctor's money, the bank file and the list of differences (13c) add their own parts.
- Built on `wp/13a-pay` and five branches of groups, joined on `wp/13a-join` (324d398f9), then joined with the messages (WP-15a) on `wp/join-5`. Everything below was checked on the practice bank and on stored answers. **No line of this package has talked to the real SSLCommerz yet, not even to its test system.**
- PHP runs only in one-off containers on a copy of the branch, on test databases whose names begin with `dorodi_test_wp13a`, and for the joined branch `dorodi_test_wp15a_b`.
- Logs: `J:` = `H:/WORK/AZMION/wp08-scratch/w15a-join/out/<name>.txt` (the joined branch), `P:` = `H:/WORK/AZMION/wp08-scratch/w13a-join/out/<name>.txt` (13a joined, before the messages), `O:` = `H:/WORK/AZMION/wp08-scratch/out/<name>.txt` (while it was built). The first line of a log names the commit, the last one the exit code. 75 (database busy) and 124 (time limit) are no result.

## Open before real money

| What | Why it is open | Who closes it, and how one sees that it is closed |
|---|---|---|
| The real test system of SSLCommerz (K1) | There is no account yet. The client was built from the documentation and tested against stored answers | With K1 the tries 3 to 6 of step 0 and four payments in a browser: pay, fail and pay again, close the browser and be paid all the same, late. The answers go into this file |
| What "cancelled" means for a refund, how long "processing" lasts, whether the same refund number sent twice is one refund, how to ask when the bank's number was lost | The documentation explains "refunded" and "cancelled" with the same sentence. So "cancelled" is never sent a second time by itself and goes to a person | SSLCommerz, in writing |
| The way back from the bank page in Safari and Firefox | Only Chromium was used, and only with the practice bank | A person with the two browsers, with K1 |
| Money of a wrong amount or currency has no clock | The payer is told that it goes back without them, and may pay again at once. But only a person of finance can send it back, and nothing presses after 24 hours as it does for a risky one. Finance gets a notice for each, and it counts in the number beside "Money" in the menu until somebody has decided it | 13c, with the list of differences: a clock, or a limit after which it stands out |
| A refund stays stuck after two people said "not arrived" by mistake | When the bank did give the money back, it refuses every further order for it. Nothing is paid twice, but we go on owing it in the books, because nobody asks the bank about the first number again. Found by the random stories | 13c, with the list of differences |
| VAT, receipts, the wallet and the law; the questions A1 to A6 and L1 to L4 | See "Law and tax" in the plan | The accountant and the lawyer |
| Two people of finance, each with a second step of their own | Nobody may ask for and agree to the same money | The owner names them |
| Test bank and sample mode off on the real website | Two locks in the code and the health page; a person looks as well | Whoever sets up the real website |
| `settlement_rows.resolution_note` | Free words of staff without a line in the map of the data of persons. Nobody writes it yet | 13c, together with the page that writes it |
| The new Bangla of the pages, notices and papers | Written here, not read by a native reader | A person |

## What each line of "Proof" shows

"Joined" is the whole run on `wp/join-5`, see the next part. Its numbers count whole lists, not single files.

| The plan asks | Shown by | Result |
|---|---|---|
| Each new rule of the database refuses a bad row and lets a good one through; down and up with rows | `Wp13SchemaTest`, `PaymentsSchemaTest`, `Wp13GuardRaceTest` | shown. First red, then green while built; joined `J:w42`, `J:x08` |
| Every line P1 to P19, second call refused | `PostingsTest` | shown for the lines that 13a writes; `J:w32` |
| Random stories: the books balance after every step | `MoneyStoriesTest`, `RefundStoriesTest`, and since the group of the night the sums of the night run after every step of both | shown for 300 stories of paying (seeds 20270101 to 20270400) and 300 of refunds (the same seeds), and for the daily run (50 and 40): `J:st-m-*`, `J:st-r-*`, `J:k-q05`. What the first tries found stands below |
| The rules played without a database | `wp08-scratch/p13/model.py` | shown before the build: 0 of 100,000 stories break (plan, "Proof") |
| The cases on which the old rules broke, by name | The plan wanted them in one file. They stand where the thing is tested: `RefundByHandTest`, `SettleBookingDebtsTest`, `SettlePaymentTest`, `StuckRefundTest` | shown for paying and refunds; `J:w33`. Passing a doctor and waiving a due come with 13b |
| The worker dies after each commit; the sweep ends every story | No file `KilledWorkerTest` for the money. In its place: "comes to its end when the worker dies" (`SendRefundTest`), "asks again soon when a job was lost or a worker died" (`CheckPlanTest`), "goes on behind the last answer after a worker died" (`NightRunTest`), the debts every five minutes (`MoneyJobsTest`), papers without a file (`RenderPaperTest`) | shown for each kind of job; `J:w30` to `J:w33`. **Not shown: one test that kills the worker after every commit of one story** |
| M1 to M19 | `Wp13MoneyRaceTest` (M1 to M7, M17, M20, two bookings, two logins, two second persons), `Wp13RefundRaceTest`, `Wp13AskRefundRaceTest`, `Wp13CheckPlanRaceTest`, `Wp13NightRaceTest`, `Wp13PapersRaceTest` | shown with two real connections; `J:x08`. M5 with passing, M10, M16, M18, M19 belong to 13b, M11 to M14 to 13c |
| Start and settle, S1 to S9, twice and out of order | `StartPaymentTest`, `SettlePaymentTest`, `CheckPaymentJobTest` | shown; `J:w29`, `J:w30`, `J:w33` |
| The bank's client against stored answers | the folder `Gateway` | shown: each word, broken answers, silence, a false certificate, the exact fields that are sent; `J:w30`, `J:w31` |
| No row is locked while the bank is asked | one test in each place that asks: `StartPaymentTest`, `CheckPaymentJobTest`, `CheckPlanTest`, `SendRefundTest`, `NightRunTest` | shown; no file of its own |
| Jobs that talk to the bank go to `payments`, never to `critical` | `QueuesTest` | shown; `J:w01` |
| The night: 250 payments, killed in the middle, a slow bank, the limit, the sums without the bank | `NightRunTest`, `NightCompareTest`, `NightRefundsTest`, `NightlySumsTest`, `NightLineTest`, `SumsWhereMoneyWaitsTest` | shown; 103 passed in `P:night29`, joined `J:w31` |
| `payments.enabled` off and on again | `StartPaymentTest`, `GatewayBindingTest`, `ForgedNoticeTest`, `CheckPaymentJobTest`, `NightRunTest`, `PayPageTest` | shown; no file of its own |
| A second payment company | One test in `CheckPlanTest`: a payment is asked where it was begun, also after a switch | **shown in part.** Not shown: a company with another smallest sum and another account in all the entries, and one bank number used by both |
| Other letters on the numbers of the papers | `NumberPrefixTest` | shown; `J:w32` |
| The time of a line is the one of its entry | `Wp13SchemaTest` | shown; `J:w42` |
| Refunds | the folder `Refunds`, eleven files | shown; `J:w32`, `J:w33` |
| Papers: numbers, files that cannot be read in the store, the same file on each download | the folder `Papers`, `ObjectPathTest` | shown; `J:w32`, `J:w49`. The PDF maker itself: 11 of 11 against a real container, `J:pdf6`. Without the container they are skipped and say so |
| Wallet, dues, pass; earnings, withdrawal; bank file | | not in 13a |
| Strangers, on every route | `PaymentRoutesTest` has the exact list of the routes with their rights. The 404: `PayDoorsTest`, `PayPageTest`, `WaitPageTest`, `MyPaymentsTest`, `ToWalletTest`, `PaperDoorsTest`, `MoneyDoorsTest` | shown page by page. **Not shown: one table "every route times every stranger"** as `PaymentIdorTest` of the plan |
| Words in notices, logs and calls | `SslCommerzPageTest` (the exact list of what is sent), `NoCardTest`, `MoneyNoticesTest`, `MoneyMessagesTest`, `PayerWordsTest` | shown; `J:w30`, `J:w31`, `J:w01` |
| My data, and what stops a deletion | the folder `DataRights`; the general tests of export, erasure and the map | shown; 257 passed in `J:t6rights` on a75825170 |
| Every query by an index | `MoneyIndexTest`, and a test of its own in the files of the night, the papers, the plan of questions and "my payments" | shown; no folder of its own |
| Rules of the house, Larastan, Pint, types, lint, format | `tests/Architecture` | no finding; `J:arch7`, `J:t6rules`, `J:stan6`, `J:pint6`, `J:j9types`, `J:j9lint`, `J:j9fmt` |
| Pages in each state, 360 px, keyboard, Bangla | `looks`, `pay`, `pay-busy`, `weight` in `pages/patient/payments`, `money` and `papers` in `pages/admin/money` | shown in Chromium: Bangla with large text at 360 px at Night, English at 1,440 px, every rule of axe; `J:v08`, `J:v09`, `J:v11` to `J:v14` |

## The one whole run, 29 December 2026

13a and 15a together, on `wp/join-5`, in parts from 01:52 to 06:06. Two parts of the code changed on the way, and what they touch ran again; the last commit is a75825170.

| Part | Result | Log |
|---|---|---|
| PHP, all test files | **21,262 passed, 0 failed**, 49 skipped | `J:w01` to `J:w50` (19,746, with `w34a`, `w34b` for 34), `J:s1` to `J:s4` 38, races `J:x01` to `J:x09` 1,362, `J:arch7` 47, `J:t6rules` 58, `J:pdf6` 11 |
| Unit tests of the pages, 435 files | 6,202 passed | `J:u61` to `J:u64` |
| Browser tests, 114 files, with the weights | 2,916 passed | `J:v01` to `J:v14` |
| The journeys through the real website | 13 of 13. The time of a page on 4G (NFR-03): home 2,673 ms, doctors 2,753 ms, limit 3,000 | `J:journeys` |
| Larastan, Pint, types, lint, format | no error | `J:stan6`, `J:pint6`, `J:j9types`, `J:j9lint`, `J:j9fmt` |

The 49 skipped, all of them on purpose: 42 of the film cutter (they need its container, `scripts/check-film-cutter.ps1`; **they did not run in this round**), 3 peaks of the messages and 1 load test of the bookings that run by hand, and 3 old cases of the deletion checks that a built part has replaced. The 11 tests of the PDF maker ran against a real container (`J:pdf6`) and are in the sum.

**What the whole run found, and no smaller run had:**

| Finding | What could have happened | Repair |
|---|---|---|
| Every young person who takes over their own record was refused as "used elsewhere" | The new free words of the money stood in the map without the person beside them, and the rule reads that as somebody else's | faa9815e, tests first; 112 passed. Then 782118bc: a new column of free words without a line in the map turns `PersonDataMapTest` red |
| `/webhooks/sslcommerz/ipn` opened in a browser gave the 404 page of the website, not a 405 | Nothing for a patient; a wrong sign for whoever sets it up | 3c51978ab |
| The other red ones were tests: they pressed within half a second after a window had closed (see below), or a list did not know the new routes | | 7b945e378 and the commits "test:" up to 16a82741c |

## After the join with the repairs of the older branch, 29 December 2026

`wp/join-4-points` (25ec46cc7) holds the same repairs on the old practice payment. It came in with b2229ed54. The code did not change by it: the only file that differs from a75825170 is the verify text of that branch.

The practice step had four guards that no test of the new page with the sum asked. They are written there now (`pay.test.tsx`): whoever wants to leave while a payment is out is told; the time that runs out meanwhile claims nothing; the answer to the press before goes at the next press; and a page that was too old leaves no doubt behind.

## The round after the repairs of 29 and 30 December 2026

After the whole run came the repairs of two independent checks (paying while a payment is looked at, the wallet on the way back, whose money the window for cancelling speaks of), the words after a wrong amount or currency, and the number of held payments in the menu. So what they touch ran again on 7b2651067. **It was not the whole run once more:** the browser tests are the six lists of the pages of booking, payments and money, and the CI plays everything.

| Part | Result on 7b2651067 | Log |
|---|---|---|
| Booking | 866 passed, 1 skipped | `J:k-p01` to `J:k-p04` |
| Payments, Notify, Support, with both daily stories | 2,217 passed, 15 skipped | `J:k-q01` to `J:k-q07` |
| Words and map of the data | 169 passed | `J:k-pm` |
| Races with two connections, all | 1,366 passed | `J:k-x01` to `J:k-x09` |
| Architecture | 47 and 58 passed | `J:k-pa1`, `J:k-pa2` |
| Unit tests of the pages, all | 6,221 passed | `J:k-unit1` to `J:k-unit4` |
| Browser, six lists | 381 passed | `J:k-b1` to `J:k-b6` |
| Types | no error | `J:k-types` |
| The website is built | yes, on 868a31bbe; only a test changed up to 7b2651067 | `J:k-build` |

After that came only the format of the API file, the memory of the practice bank, tests and this text. On 9fd79b886 ran again: 306 tests of payments (`J:late-php`), two blocks of 100 refund stories, the daily 40, Architecture 47, and Pint, Larastan, format and lint without a finding (`J:k-pa1`, `J:k-pint`, `J:k-stan`, `J:k-fmt`, `J:k-lint`; the logs of `k-pa1`, `k-pint` and `k-stan` hold this last run). The journeys through the real website did not run again.

**What the many stories found.** Five of the first 50 stories of refunds and two of the next 300 were red, none of paying. Each was looked into, and each time the story was wrong and not the app:

- Finance said "not arrived" for money that the practice bank had given back. The app paid nothing twice; what stays open there is in the table above.
- Three bookings of one patient met the limit of two unpaid ones.
- The practice bank forgot a payment after 40 days; it remembers 200 now.
- A held payment was let go when the consult was over. The money is then a debt of the booking, and the job of every five minutes makes the refund of it (`MoneyJobsTest`). So for five minutes and the wait in the queue it is owed without a row on the list of refunds.

**50 settles at one moment** (`SettleLoadTest`, by hand on 30 December, 9fd79b886): all 50 paid, all 50 bookings confirmed, the books right to the taka, nothing failed. Two measurements on the developer PC: 37.8 a second (half of them within 0.9 s, the slowest 1.3 s) and 27.4 a second (1.3 s and 1.8 s); `J:load1`, `J:load2`. Just after the first one heavy run of somebody else was going on the same PC, just after the second none, so take them as a range and not as the limit. The plan reckoned with about 50 a second; a busy hour at 10,000 payments a day needs one or two. The server will have its own number.

## The rule of one press

A payment goes out only by one press on "Pay" (`kit/booking/pay-desk.ts`). While 13a was joined four faults were found and repaired, on this branch and on the older one:

1. For half a second a finger or the mouse reaches nothing where a window has just closed (`kit/feedback/nothing-behind.ts`). A key and a screen reader are never held back.
2. A press on a button that waits is no press.
3. A second answer to a question that fades away ends the wish. Before, "send it" and then "pay without it" could pay without the recording.
4. An answer that got lost is a doubt and not a failure: orange, "nobody knows", with "Look". On the page with the sum nothing can be paid again before the server has said what became of the first.

Proven by `nothing-behind`, `closing-window`, `pay-double-press`, the five files `pay-one-press` and `pay-busy` in the browser (`J:v01` to `J:v14`).

An old red run of `pay-double-press` in group B is not explained for certain; the third fault is the likely cause.

## The threat model, and what proves each line of 13a

| # | Proven by |
|---|---|
| T1 the amount from the browser | `StartPaymentTest` "when the page showed another sum", `PayPageTest`, `PayDoorsTest` |
| T2 a forged notice | `ForgedNoticeTest` |
| T3 ten taka for a booking of 500 | `SettlePaymentTest`, part S3 |
| T4 an old answer for another booking | `ForgedNoticeTest` "Replay" |
| T5, T6 the way back from the bank | `ReturnPageTest` |
| T7 somebody plays the bank | `SslCommerzPageTest` "GatewayLine" |
| T8 a flood of notices | `ForgedNoticeTest` "NoticeFlood", 16 KB, the limit of a minute |
| T9 paid twice or late | `SettlePaymentTest` S5 to S9, races M1 to M5 |
| T10 one wallet, two bookings | race M6 |
| T11 one debt paid back twice | `SendRefundTest`, race M7, `Wp13RefundRaceTest` |
| T12 a refund goes to somebody else | `RefundByHandTest` "goes back the way it came, card first, to whoever paid", `StuckRefundTest` |
| T13 staff and their own money | `TwoPeopleTest`, `OwnSideTest`, race M20 |
| T17 the books drift | `NightlySumsTest` |
| T18 a health word at the bank | `SslCommerzPageTest` "WhatWeSend" |
| T19, T20 card numbers, the password of the store | `NoCardTest` |
| T21 somebody else's payment | see "Strangers" above |
| T23 the practice bank on the real website | `GatewayBindingTest`, `PracticeBankTest` |
| T24 a PDF worker that reads files | `PdfContainerTest`, `PaperPageTest` |
| T14 to T16, T22, T25 | 13b and 13c |

## Are the tests worth something

143 single rules of the money code were taken out one by one: 142 turned a test red, one makes no difference today, and its reason is written down (`wp08-scratch/w13a/mutants.txt`). The groups did the same for their parts: the gateway 42, the papers 36, the refunds 15, the night each of its rules, all red at the end. Two things to know: one rule of the refunds stands in two places, and a test turns red only when both are gone; one rule of the night was first overlooked and has its test now.

## Where 13a departs from its plan

- **Missing:** a second company through all entries; one table of strangers.
- A normal run plays 50 stories of paying and 40 of refunds, and not 200: about three minutes each. The 10,000 of each stay on the list for the release: 100 stories take 2 to 3 minutes, so they need 8 to 9 hours of a quiet PC. Before the pull request 300 of each kind with new seeds were played. 1,000 of each were played in the night after it, all green (seeds 20280101 to 20281100, on ae6d47033).
- Paying again: while money for a booking is held as risky, no second payment starts. After a refusal, or when the first money came in a wrong amount or currency, it does, and the page says that the first sum goes back and that this is a new payment. For a wrong amount or currency the page after the bank, the notice and the list of payments have words of their own: it goes back, and paying again is right (`money.wrong_sum`, 29 December). No other kind of held money says so.
- **Other place, same proof:** several files of the plan do not exist under their name, see the table above.
- **More than the plan says:** a no is always possible; a refund of 0 taka asks nobody; a second person says yes to a sum and not to a request, and is asked again when it has changed; words about a payer never stand in the audit log; a sample basket that touched the real bank stops `sample:reset`.
- `night_runs`, `money_differences` and `payments` have columns that the plan did not name: `busy_until`, `stopped_at_id`, `not_asked`, `compared_at`, the kind `paper`, `hold_note`.
- The list of differences has no page of its own before 13c. Finance sees the number and the state of the night on "Money".

## Not proven

- The real bank, its test system, real cards, bKash and Nagad. No test and no try called them.
- A real SMS or mail about money. News about payments goes into the app; the SMS is off until the office switches it on.
- Safari, Firefox, an iPhone, an Android phone. Only Chromium was used.
- The law and the tax.

## The independent check

Somebody who built nothing here walked through a copy of a75825170 on 29 December, as patient, caregiver, finance, admin, office, health worker and doctor, in Bangla, wide and at 360 px (`H:/WORK/AZMION/wp08-scratch/VERIFY-13a.md`). **0 high, 3 medium, 13 low.** The three medium ones are repaired (tests 37ef72cb4 and 644b5e915, seen red; code cec59f761); the low ones are open.

After 81 entries the books balanced: every entry, every balance, no account below zero, what we owe equals the living refunds, no failed job, no error 500.

| Finding | Weight |
|---|---|
| 1. A payment the bank calls risky is held, but the page of the booking and the page with the sum know nothing of it: "pay before the time ends", and the full sum again. The tester paid twice. The second payment goes back in any case, so no money is lost (`QuoteCheckout` looks only for payments under way) | medium, **repaired**: no page asks again, `StartPayment` refuses under the lock, and the pages say what happens and by when. `MoneyBeingCheckedTest`, and one race in `Wp13MoneyRaceTest` |
| 2. Back from the bank page, the page with the sum has forgotten "use my wallet". The button names the whole sum, stops the first attempt and opens a new one by card | medium, **repaired**: the choice of the running payment is shown and kept. `PayPageTest`, `pay.test.tsx` |
| 3. The window for cancelling tells a caregiver "into your wallet", but the money goes, rightly, to the one who paid | medium, **repaired**: the window names whose card and whose wallet. `WhoPaidTest`, `show.test.tsx` |
| 4. Right after a cancellation the booking says "we are checking how much comes back" | low, open |
| 5. A refund by hand that waits for a second person never ends; decision 44 says 7 days | low, open |
| 6. Its window does not say that a second person is needed | low, open |
| 7. The request to release a held payment shows a later day than the one on which the money goes back | low, open |
| 8. "One payment": with a wallet or a second payment the lines do not add up to the total | low, open |
| 9. The rule of 10 taka is not explained | low, open |
| 10. Money that has come back is still told as future | low, open |
| 11. A refund that waits for the second person shows the patient no sum | low, open |
| 12. The clock of a kept time shows 1433:18 and no hours | low, open |
| 13. From the page of a held payment "give money back" takes the other payment of the booking, without saying so; the sums are right | low, open |
| 14. The refund row of a late payment comes with the next round, up to 5 minutes later | low, open |
| 15. The sample has one admin only, so a change that needs two waits for ever | low, open |
| 16. Files of "Proof" that do not exist under their name | see the table above. The test of the indexes exists: `MoneyIndexTest` |

Not seen by the tester: a whole night, the service charge, a held payment that the clock sends back, a member of staff who is a payer. Those stand on the tests. The test runs of the tester do not count, they ran on another tree by mistake.
