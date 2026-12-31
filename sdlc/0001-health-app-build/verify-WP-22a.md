# Verify: WP-22a Partners, tests from a lab, and the money of both

- Reads `plan-WP-22.md` with its "Departures of WP-22a". This file speaks only of 22a on the branch `wp/22a-services`. Medicine orders, the silent partner, the office pages for orders, packages, plans and claims are **not** in it.
- Everything ran with sample partners and the practice bank. **No real lab, no real payment and no real report was used.**
- PHP and the page tests ran on GitHub (`try.yml`), on databases that live as long as the run. Only the runs in the last table count as proof.

## Open before real people use it

| What | Why it is open | Who closes it |
|---|---|---|
| Lab reports outside sample mode | A dangerous value in a sent picture reaches nobody by itself. The switch `services.lab_reports_open` cannot be turned on there (`ReportsWaitForAlarms`) | medical lead |
| The wording of the notice and of the line for a withdrawn report | Written by us | medical lead |
| A discount on an order of a partner | Who pays for it is not decided; until then there is none | owner |
| Tax on our share | The papers carry the class `none` | accountant |
| Contracts with partners, prices, liability | Real partners do not exist yet | owner and lawyer |
| Paying the partners out | Built in 22b; until then their money only stands in the books | 22b |
| An order that a partner never answers | The reminder and the end by itself come with 22b. Until then the patient can cancel until the partner has begun, and gets all of it back | 22b |
| An incident for a report of the wrong person | It is written down; the desk that works on it is missing | WP-24 |

## What each rule is shown by

| The rule | Shown by |
|---|---|
| A partner sees only what was paid for and sent to it; any other order is a 404 on every route, also after its login was taken off or the partner has ended | `PartnerSeesOnlyOwnTest`; the ended partner red first |
| A partner sees of the person only what the order needs, each look is in the access log, phone and address go away after the end | `PartnerSeesOnlyOwnTest` |
| Price and lines are copied when the order is placed; a later price list changes nothing | `LabOrderTest`, `Wp22aSchemaTest` |
| Whoever may not book for the person finds no order, on the pages and in the app | `LabOrderDoorsTest`, `LabOrderTest`, `SaleMoneyTest` |
| 1,000 taka give the partner its part and us ours, odd sums lose no taka, a refund goes back in the same shares, the account of the partners never falls below zero | `SaleMoneyTest` |
| The bank, the books and the paper name no test and no medicine | `SaleMoneyTest` |
| Our share changes only with a second person, never by somebody who works or worked at the partner | `OfficePartnersTest`, `SaleMoneyTest` |
| Ending a partner, a login and the share ask for the PIN again | `OfficePartnersTest` |
| A report lands in the record of exactly the person of the order; the lab reads nothing of the record, not even its own report | `LabReportDoorTest` |
| A withdrawn report leaves the record, the shares and the copy. Patient and reading doctor see a line and get a notice; typed values stay with a mark; a doctor who may not read any more sees nothing | `LabReportDoorTest`, `NoticeAddressesTest`, `NoticeStillSeenTest`; red first |
| At a deletion the health words go and every taka stays; an open order, open money and a legal hold make it wait | `OrdersAtDeletionTest`, `ErasureTest`, `DeletionRealMapTest`; red first |
| The copy of a person's data names the orders, in both languages, and not the visitor | `OrdersAtDeletionTest`, `ExportTest` |
| Two at one moment: yes and no, cancel and no, money and end of time, money and cancel, one page twice, an order while the lab is ended, two workers on one refund | `Wp22OrderRaceTest`, `Wp22MoneyRaceTest`, real connections |
| The migration goes up, down and up again | `Wp22aSchemaTest` |
| Each address of the app stands in `openapi.yaml` and answers as written there | `LabOrderDoorsTest`, `AccountsOpenApiTest` |

"Red first" means: the tests ran without the code and failed for the reason they are there for. Run 52888805090: 13 failed for typed values, deletion, copy and the notice. The ended partner and the doctor who may no longer read were red in earlier runs.

## Not run

- No browser test of the new pages at 360 px with large text, and nobody has looked at them with their own eyes.
- The weight of the new office pages. It needs a full build; the check of the pull request measures it.
- `EXPLAIN` with 200,000 orders. The indexes are there and their presence is tested, the speed is not.
- The new Bangla was not read by a native reader.

## The runs
| Run | Commit | What | Result |
|---|---|---|---|
| 52894083305 | `426ff65fe`, before the last merge of main | services, schema, both race tests, architecture, sample data, health, web, doctors' portal | 2,630 passed, 1 failed |
| 52894083296 | `426ff65fe`, before the last merge of main | accounts, data rights, support, notices | 4,013 passed, 6 skipped, 2 failed |
| 52897823446 | `1912e240d`, main `9b61b6228` merged | settings, vault, payments, discounts, menu, all page tests | PHP 3,742 passed, 12 skipped, 1 failed; pages 7,452 passed |
| 52897823242 | `1912e240d` | services, deletion, copy, schema of 22a, sample data, checks | 391 passed; Larastan, types, lint and format clean |
| 52900426041 | `b09320310` | services, deletion, copy, architecture, alerts of the doctor on duty, checks | 342 passed; Larastan, Pint, types, lint and format clean |

- The four failures were three lists in tests that did not know the new things of 22a yet, and one test that looked for a notice by a wrong title. The same change that repaired the lists also gave the sentence about the kept money the number of its decision. All four tests are green in the last run.
- Main `9b61b6228` changed the refunds. Payments and the money tests of 22a ran after that merge. **The two race tests of 22a, the accounts apart from deletion and copy, support and notices ran only before it.** The check of the pull request runs them again.
- After `b09320310` only this file was added.
