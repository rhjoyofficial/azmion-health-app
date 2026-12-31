# Verify: WP-24a The first page of the office, the work desk, the reports with files, the payout day

- Reads `plan-WP-24.md` with its "Departures while building (24a)", D1 to D23. 24b (incidents, audit log) and 24c (health worker) have their own files later.
- Everything ran on made-up data. **No real order, consult or payment was counted, no file went to a real bank, and nothing is live.**
- PHP ran in one-off containers and on GitHub, on test databases whose names begin with `dorodi_test`.

## Open before real use

| What | Why it is open | Who closes it |
|---|---|---|
| The four extensions `dom`, `libxml`, `xmlreader`, `zip` | The files need them. The test image of this tree has all four (`php -m`, 31 December). The production image is not in this tree, so **it was not checked here** | the release, before it goes live |
| A worker for the queue `report-files` | Without it an order waits; after two hours the page says that it was stopped | the release |
| The list for the bank | No bank has given us a form of its own. It is our own table: name, bank, branch, number, amount, reference | finance, with the bank |
| Speed with much data | Home, reports and files were not measured with a year of data. The limit of rows (`reports.max_rows`) keeps a file from growing without end | a load run |
| The new Bangla | Not read by a native reader | a person |
| Safari and Firefox | Only Chromium was used | a person |
| Charts, an export button on other lists | Not built (D22); the plan allows them later | the next part |

## What each rule is shown by

| The rule | Shown by |
|---|---|
| Money is read from the books only; for every time paid + owed = back + doctors + partners + ours | `MoneyFiguresTest`, `MoneyReportsTest`; red first |
| A day begins and ends at midnight in Dhaka | `SpanTest`, `ConsultsReportTest`, `ConsultNumbersTest`, `BookingNumbersTest` |
| The sums of a report are read apart from its rows, and the two are the same | `ReportFixtures::holds` in the test of each report |
| A file whose sums differ from its rows is not given out, and somebody hears of it | `ReportFileTest` |
| Whoever may see only sums cannot work out a small number, not from the neighbours, not from the months | `SmallCellsTest`, `MonthTableTest` |
| Who sees which report; the others are not there (404) | `ReportPageTest`, and the first test of each report |
| A file is a right of its own; only whoever ordered it opens it, and only while the right holds, asked at the order, when it is made and when it is taken | `ReportFileTest` |
| An order and each taking are written down, and the row names no patient | `ReportFileTest` |
| A cell that begins with `=`, `+`, `-`, `@`, a tab or a return is text, in CSV and in Excel | `SheetWriterTest`: the file is opened again with a reader |
| A file ends by itself; the line stays; the deletion is in the log | `ReportFileTest` |
| No name of a patient, no phone, no reason of a visit in a report | `ConsultsReportTest`, `ComplaintsReportTest` |
| Each line of the desk stands with whoever does that work, opens a page that person may open, and nobody else sees it | `DeskTest`, 22 kinds x 6 roles |
| A tile opens the report with the same number | `StaffHomeTest`, `home-work.test.tsx` |
| The count of the night can run twice and counts the late ones of three days again | `DailyMetricsTest` |
| Finance is told once on the day of the plan, only when something waits | `PayoutDueTest`, `PayoutPlanTest` |
| The list for the bank: only who pays, after the PIN, never money of the own side, only an approved batch, only lines still to be paid, written down each time, kept nowhere | `BankListTest`, `payouts.test.tsx` |
| What a killed process left of a table goes within the hour, and nothing else does: no other name, nothing younger, nothing behind a link. A CSV for the bank touches no disk | `SheetFolderTest`, `ReportFileTest`, `BankListTest` |
| Pages in both languages, light and dark, no fault of axe | `reports.test.tsx`, `home-work.test.tsx`, `payouts.test.tsx` |

## Found while testing, and repaired

- The file of a report could not be opened at all: a wrong class name. The tests of the file found it.
- The pages of the reports did not say that they belong to the admin panel, so their words came in Bangla to a reader of English.
- The desk line of the payout day broke its own query and said "cannot be read now".
- An admin saw the desk line of the wallet payouts and got "not allowed" on its page. The line now asks for the right of the page.
- The column with the file had no head for a screen reader.

- The work part of the first page and the list for the bank were built as if they were pages of their own.

## The runs on GitHub

Main `16dc32022` is merged in. Runs 1 to 6 are on `1a2fd4e7f` and together hold every folder of the PHP tests. Run 7 is on `33703907b`: after `1a2fd4e7f` came two tests and the page list of the admin area, nothing else.

| Run | What | Green | Red | Skipped |
|---|---|---|---|---|
| 53009713027 | Unit, Architecture, Accounts, Foundation; types, Pint, Larastan, lint | 6307 | 0 | 3 |
| 53009712897 | Core, Calls, Admin, `SampleDataTest` | 2788 | 0 | 7 |
| 53011067127 | Support, Booking, Ui, Web, `ExampleTest`, `RouteCoverageTest` | 3794 | 0 | 1 |
| 53012660511 | Schema, Payments | 7728 | 0 | 12 |
| 53015802786 | AI, Dev, DoctorPortal, Doctors, Education, Health, Notify | 3979 | 2, repaired | 48 |
| 53015802962 | Perks, Prescriptions, Services, Vault, Sample; all JS (7776 green, 1 red, repaired) | 2344 | 1, open | 4 |
| 53019748622 | The repairs, Admin, Architecture, the routes, `PayInvitesTest`; all JS (7777 green); types, Pint, Larastan, lint | 988 | 1, the same | 0 |

- **Open, not of this part:** `PayInvitesTest`, "it waits for the month to end". Red at 00:21 and at 00:47 of 1 January, Dhaka time. This branch does not touch `PayInvites`. As the code reads, the first six hours of a month count there as the month before, and the database refuses it; no test has proven that cause yet. Told to main.
- No skip was added here. The skipped ones need the PDF, AI, film or call service, are load runs started by hand, or wait for a part that is not built.
- The four yardsticks match: columns, settings, permissions, contract of the AI service.
- The whole round of `ci.yml` did not run on this branch.
