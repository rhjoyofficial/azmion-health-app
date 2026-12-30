# Verify: WP-13c The money of the doctors, the bank's file, the differences and the books

- Reads `plan-WP-13.md` with its "Departures of WP-13c". 13a (paying, refunds, papers, the night) and 13b (wallet, open amounts) have their own files.
- Everything was checked on the practice bank and on files we made. **No line has talked to the real SSLCommerz, no real report of theirs was read, and no real transfer to a doctor was made.**
- PHP runs only in one-off containers on a copy of the branch, on test databases whose names begin with `dorodi_test_wp13c`.
- Logs: `H:/WORK/AZMION/wp08-scratch/out/W13C-<name>.txt`. The last line of a log is the exit code; 124 (time limit) is no result.

## Open before real money

| What | Why it is open | Who closes it |
|---|---|---|
| The first real report of SSLCommerz | The names of its columns, whether it names a day for each line, and whether two reports overlap by design are not known. A line that is known already refuses the whole file | SSLCommerz and finance |
| XLSX on the server | The reader needs `xmlreader`, which the production image does not have yet | the release |
| A period in which the bank takes more than it pays | The file is refused; the books have no entry for it | the accountant |
| Three people | Asker, second person and beneficiary are never one. With one finance person, an admin agrees | the owner names them |
| Paying the doctors | A person of finance makes the transfer by hand from the batch file and marks each line | finance |
| The new Bangla | Not read by a native reader | a person |
| Safari and Firefox | Only Chromium was used | a person |

## What each rule is shown by

| The rule | Shown by |
|---|---|
| A share waits, is released once, and is taken back by a refund from what waits or what is ready | `ReleaseEarningsTest`, `Wp13PayoutRaceTest` (M11) |
| A doctor asks for money, takes it back, sees each consult; no name of a patient | `WithdrawalTest`, `EarningsPageTest`, `DoctorEarningsApiTest` |
| Two people for a request above the limit, a batch, a failed item, a lifted stop and a share nobody earned | `PayoutsOfficeTest`, `PayoutBatchTest`, `PayoutHoldTest`, `LeftShareTest`, `TwoPeopleTest` |
| A doctor who has left: the last payout, and another account | `LastPayoutTest`, `LeftAccountTest` |
| Whoever moved the number or reset the second step neither asks nor agrees; after a moved number the waiting time runs first; no account is written once nothing is owed or the working data is gone | `LeftAccountTest`, `Wp13PayoutRaceTest`; red first |
| The whole account number: one at a time, after the PIN, written down; not even decrypted for whoever may not answer; gone after yes, no and the end of the time | `LeftAccountTest`, `PayoutBatchTest`, `WipeItemAccountsTest`; red first |
| The file of the bank adds up to the sum on our statement, to the paisa, or nothing is taken | `BankFileTest`, `SheetReaderTest` |
| A line of the bank is booked once, in whatever file it comes, also when two files come at one moment | `BankFileTest`, `Wp13PayoutRaceTest`, `Wp13PayoutSchemaTest`; red first: it was booked twice |
| The file asks for the PIN; the note of a difference stays out of the audit trail when it is about somebody's money; nobody closes a difference of the own side, not by sending a file either | `BankPagesTest`, `BankFileTest`, `PaymentRoutesTest`; red first |
| Every taka of a doctor is in one place in random stories | `PayoutStoriesTest` |
| Two at one moment (M11 to M14 and the two above), at both levels of the database | `Wp13PayoutRaceTest`, two real connections |
| Pages at 360 px with large text, in both languages, every rule of axe, 44 px to press | `payouts.browser.test.tsx`, `looks.browser.test.tsx` of the earnings |

## The run of 30 December 2026

In parts, while the branch still changed. What a change touches ran again; the whole round runs on GitHub.

| Part | Result | Log |
|---|---|---|
| Payouts, batches, the last payout, the accounts, the settings list, the schema of the money | 532 of 534 green, the two others after a repair | `all1`, `q2` |
| Bank file, differences, books | 42 and 29 passed, on the last code | `q9` |
| Earnings, shares, withdrawals, stories, messages, samples, data rights | every file green; the runs `all2`, `all3`, `all5` were cut off by the time limit after them, and what was left ran again | `all2` to `all5`, `q4`, `q6` |
| Races, two real connections | 42 passed; the six of today red first | `race8`, `race7red` |
| Rules of the house | 93 and the smaller files; three red first, all of this package, repaired | `arch6`, `arch7`, `q5` |
| Unit tests of the pages, 457 files | 6,669 passed, 19 red: one real and repaired (`v7`), 18 at the time limit of a full PC, green by themselves (`v6`) | `unitall` |
| Browser tests of the eleven pages | 112 passed, in two runs after repairs | `br2`, `br3` |
| Larastan, types, lint, format, build | no error | `stan6`, `stan7`, `types5`, `build5` |

**What the last runs found, all repaired:** six buttons were read out with other words than they show; the menu of a doctor loaded the words of the earnings on the page of a call; the parts of the money pages counted as pages; the page of the books read the tables of the ledger itself (`App\Core\Ledger\SharedLines` does it now); a merge had mixed two answers in the API file.

**Not run for this branch here:** the whole PHP suite in one round, the journeys through the real website, the weights of the pages, the load test.
