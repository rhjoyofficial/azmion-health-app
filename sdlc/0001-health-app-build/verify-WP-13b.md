# Verify: WP-13b The wallet, money out of it, open amounts and the money of a pass

- Reads `plan-WP-13.md` with its "Departures of WP-13b". 13a (paying, refunds, papers, the night) has its own file; the money of the doctors, the bank file and the list of differences are 13c.
- Everything was checked on the practice bank and on stored answers. **No line of this package has talked to the real SSLCommerz, not even to its test system, and no real transfer to a bank account was made.**
- PHP runs only in one-off containers on a copy of the branch, on test databases whose names begin with `dorodi_test_wp13b`.
- Logs: `H:/WORK/AZMION/wp08-scratch/out/W13B-<name>.txt`. The last line of a log is the exit code; 124 (time limit) is no result and was run again in smaller parts.

## Open before real money

| What | Why it is open | Who closes it |
|---|---|---|
| Money of a wallet back to a card, months later | The same call as for a refund. Whether the bank takes it after its own time limit, and what it answers then, is not known | SSLCommerz, with the test system (K1) |
| Money to a bank account | A person of finance pays it by hand and writes down the number of the bank. Nothing checks that the transfer was really made; the bank file of 13c will | 13c, and the owner's rule for who pays |
| Two people of finance | Above the limit one asks and another agrees | The owner names them |
| The page on which a patient answers the offer of another doctor | The money of it is tested against a stand-in (`PassStandIn`), with the same rows and locks as agreed in the contract | WP-19, which binds the real one |
| The new Bangla of the pages and notices | Not read by a native reader | A person |
| Safari and Firefox | Only Chromium was used | A person |

## What each line of "Proof" shows

| The plan asks | Shown by | Result |
|---|---|---|
| Each new rule of the database refuses a bad row and lets a good one through; down and up with rows | `Wp13WalletSchemaTest`, `Wp13SchemaTest` | shown; `C2` |
| The price of a pass is paid, owed, taken from the wallet or given back; the share goes along; what comes too late goes back alone | `PassMoneyTest` | shown; `B2`, `F1` |
| Wallet money out: first the open amounts, then the cards it came from, the rest to an account; stop, refuse, paid, returned | `WalletOutTest` | shown; `B2`, `F1` |
| "Not arrived" is never written against the word of the bank | `WalletOutTest` | shown, red first on the old code |
| A wallet, or an open amount, changed by hand; one sum of a day for the second person; never one's own money | `ByHandTest` | shown; `F1` |
| The whole account number: one payout, after the PIN, only while it has to be paid, written down; in no page, log or session | `WalletPagesTest` | shown, red first; the session did keep it before |
| The account is wiped when its days are over; a legal hold keeps it | `WipePayoutAccountsTest` | shown; `F1` |
| The page of a pass is told until when a risky payment for it is looked at; meanwhile no second payment starts | `PassMoneyTest` | shown, red first; `z3`, `F1` |
| Two at one moment: M10, M16, M18, M19, two offers, two caregivers, one offer twice, an offer that ends while its money comes | `Wp13PassRaceTest`, `Wp13WalletRaceTest` | shown with two real connections; `C1`. With the locks taken out one by one the tests were red, with one exception: the lock on the open amounts of the booking alone, because the lock of the person covers it |
| Random stories, now with money out, open amounts paid alone, dearer and cheaper doctors | `MoneyStoriesTest` | shown for 50 stories; `B3`. **The 10,000 of a release were not played** |
| Every list by an index, and no question once for each row | `WalletPagesTest` | shown; it found one list that read the whole table, repaired |
| My data, and what a deletion does | the folder `DataRights`, `ExportFilesTest` | shown; `A4`, `E4` |
| Pages at 360 px in Bangla with large text, 1,440 px in English, every rule of axe, 44 px to press | `looks.browser.test.tsx`, `money.browser.test.tsx` | shown; `br2`, `br4` |

## The run of 30 December 2026

In parts, while the branch still changed. What a change touches ran again; the rest was not run a second time on the last commit.

| Part | Result | Log |
|---|---|---|
| The payment tests, every file once | 1,520 passed, 11 skipped (the PDF maker needs its container) | `A1` to `A4`, `B1` to `B4` |
| Races and schema | 308 passed | `C1`, `C2` |
| Neighbours: booking, notices, ledger, health, rights, settings, export | 1,407 passed (a few files are in two of the parts); one of them after a repair | `C4` to `C6`, `E2`, `E3a`, `E3b`, `E4` |
| Rules of the house | 107 passed, on b3a192525 | `F2` |
| Wallet and dues again, on b3a192525 | 115 passed | `F1` |
| Unit tests of the pages, 437 files in six parts | 6,285 passed; one of them after a repair | `U1` to `U6` |
| Browser tests of the pages of payments, finance, booking and the parts of the kit they use | 462 passed | `br2` to `br4` |
| Larastan, types, lint, format, build | no error | `F3` (Larastan, on b3a192525), `U0`, `build4` |

**Not run for this branch:** the whole PHP suite in one round, the journeys through the real website, the weights of all pages, the load test.

**What the last runs found, all repaired:** the list of waiting payouts read the whole table; the wallet page used a model that only the ledger may use; the job that wipes accounts could run longer than the time after which it is handed out again; the pages of a booking did not load the words of an open amount; the copy of somebody's data had no heading for the money.
