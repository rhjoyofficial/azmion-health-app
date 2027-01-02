# Plan WP-22: labs, pharmacies, home care, clinics, packages and claims

**Status: ACCEPTED 29 Dec 2026 (Joy: accept plans 19, 20, 21, 22, 24 and 25 now with your recommended defaults).** The owner's word came before this text was finished; main reads it before the build starts. Tier T2 (money, health data, people outside our team). Written 29/12/2026 against commit `a75825170`. Local only.

Sources: `requirements.md`, `build-readiness.md`, `spec/01` to `spec/06`, the code of today, and the accepted plans WP-12 to WP-18. "Spec row 17" is the line for partner orders in the table of ledger entries (spec/02). Numbers in brackets are decisions of this plan.

## What you get

**For the patient.** A page "Services". From a prescription the patient orders the tests at a lab (at home or at the lab), or sends the prescription to a pharmacy, which answers what it has and for how much. The patient pays through Dorodi, sees each step, and finds the lab report in the health vault.

**For the partner** (a lab, a pharmacy). An own login with one page: the orders sent to this partner, nothing else. Say yes or no, mark the steps, upload the report.

**For the office.** Add partners and their people, set their prices, see every order, see which one is late, step in and give money back.

**Later in the same package:** home nursing and physio, the list of clinics with a visit request, packages and family plans; then insurance claims, company plans and messages to the computers of partners.

### Main way first

| Part | What | Needs first |
|---|---|---|
| **22a, the main way** | partners and their logins, their prices, lab orders, medicine orders, payment, money back, partner page, office page, lab report into the vault | 13a, 15a, 18a. Medicines and "tests from the prescription" also need WP-17 |
| **22b** | nursing and physio, clinics by area, visit request, packages, family plans, use of a package at a booking, **paying the partners their share** (22) | 22a, 14a |
| **22c** | insurance claims, company plans, messages to partner computers | 22b, a real partner that asks for it |

22a works for a patient who chooses tests from the lab's own list, so it does not have to wait for WP-17. The switches of 22b and 22c stay off, and their tiles are hidden.

## Requirements and where each is built

| Id | What | Part | Built in | Proof |
|---|---|---|---|---|
| FR-SVC-01 | lab order with home collection | 22a | `PlaceLabOrder`, PA-65 | `LabOrderTest` |
| FR-SVC-02 | report into the vault | 22a | `SaveLabReport`, AD-63 | `LabReportDoorTest` |
| FR-SVC-03, FR-RX-13 | medicines, with consent | 22a | `SendToPharmacy`, `OfferPrice`, PA-62 | `PharmacyOrderTest` |
| FR-RX-09 (ordering part) | tests from the prescription | 22a | PA-65 filled from `prescription_tests` | `LabOrderTest` |
| FR-SVC-09 | partners see only their own orders | 22a | `PartnerSide`, AD-48, AD-62 | `PartnerSeesOnlyOwnTest` |
| FR-SVC-10 | office follows orders | 22a | AD-49 | `OrderTrackingTest` |
| FR-SVC-04 | nursing, physio | 22b | `PlaceCareOrder`, PA-66 | `CareOrderTest` |
| FR-SVC-05 | clinics and hospitals by area | 22b | PA-67, WB-12 | `ClinicListTest` |
| FR-BKG-10 | visit at a partner clinic | 22b, switch | `AskClinicVisit` | `ClinicVisitTest` |
| FR-SVC-06 | packages | 22b | `BuyPackage`, PA-68, AD-50 | `PackageTest` |
| FR-SVC-07 | family plan; company plan | 22b; 22c | `BuyPlan`, `ChangePlanMembers` | `PlanTest` |
| FR-SVC-08 | claim to a sample insurer | 22c, switch | `FileClaim`, PA-69, AD-51 | `ClaimTest` |

**Not in WP-22:** orders for partners placed by a health worker (24c builds booking and joining only, nobody has these yet); lab values and the alarm on a dangerous value (18b); the app screens (WP-30); deletion after years (WP-25).

## What is there already and used again

- **Tables with guards:** `partners`, `partner_users`, `partner_services`, `service_orders`, `service_order_items`, `service_order_events`, `packages`, `package_purchases`, `plans`, `plan_subscriptions`, `plan_members`, `corporate_accounts`, `entitlement_usages`, `insurance_claims`, `prescription_shares`. The module `Services` has models only.
- **Payment (WP-13):** the contract `CheckoutPurpose`, `StartPayment`, `SettlePayment`, `OpenRefund`, `Postings`, `TwoPeople`, the pay desk of the page (`kit/booking/pay-desk.ts`). The accounts 2300 (owed to partners) and 4140 (our share) exist.
- **Sign-in:** a partner is an account of kind `partner` on the admin side; role `PU` with the partner as its scope; `AccessGuard`.
- **Vault (18a):** upload in pieces, pictures drawn again, timeline entry. **Notices (15a):** `Notifier`, `AskAgain`, `ReminderRound`. **Consent:** `consent_records` with the context `pharmacy_send`, `ConsentTarget`.
- **Rights:** all eight keys `services.*` and `booking.clinic_visits.book` stand in the matrix. No new right is needed.
- **Sample data:** two labs, two pharmacies, one nursing service, two clinics, packages and plans.

**Missing:** every Action, route and page; the settings `services.*`; a door for the lab into the vault; a sale in the payment module (today it knows only a consult); a consent text for sending to a pharmacy.

## Database first

One migration per part, numbers `022000` and up. Every new rule was tried on a database of my own; see "Tried" below.

### 22a: changes to `service_orders`

| Column | Meaning |
|---|---|
| `priced_at` | the price is fixed; from now on total and lines never change |
| `sent_at` | the partner may see the order. Lab: when it is paid. Medicine: at once, because the pharmacy has to name a price |
| `pay_by` | until when the patient can pay |
| `upazila_id` (FK `areas`) | where to go; the address itself stays encrypted in `address_enc` |
| `wanted_from`, `wanted_to` | the time window the patient asked for |
| `step` | small step inside "in progress": `sample_taken`, `packed`, `on_the_way`, `visit_begun` |
| `commission_bp`, `partner_share_taka`, `partner_back_taka` | our share as fixed at payment; the partner's money; how much of it went back |
| `refund_bp`, `refund_reason`, `refund_decided_at`, `refund_settled_at` | money back that is decided and not yet sent. Decided in the transaction that ends the order, so it cannot be forgotten |
| `visitor_name_enc`, `visitor_phone_enc` | who comes to the door, for the patient |
| `contact_hidden_at` | from now on the partner sees no phone and no address |

**Guards and indexes:**

- `CHECK` no "yes" of the partner before payment, unless the price is 0; no "yes" for an order that was never sent; basket only with a fixed price; money columns inside their limits.
- Trigger `service_order_price_guard`: fixing the price demands that the total is the sum of the lines; afterwards both stand still.
- Trigger `service_order_items_frozen`: lines cannot change once the price is fixed. It WRITES the order row (a no-op UPDATE), so a price fixed at the same moment is seen.
- `service_orders_guard` gets one more way: `in_progress` to `cancelled`, for a spoiled sample or a parcel that comes back. Only the office Action uses it.
- Unique: one living medicine order for one version of a prescription. Two taps, or two family members, cannot order the same medicines twice.
- `checkouts`: unique living basket for `service_order`, `package`, `plan`, like the one bookings have.
- `partner_users`: one login belongs to one partner at a time (unique where `revoked_at` is null).
- Index of the partner page: (`partner_id`, `status`, `sent_at`, `id`) only for sent orders. Further ones for `pay_by`, for open refunds, for the foreign keys.
- NEW table `order_numbers` (`year` PK, `last` int). The number `SO-2026-000001` is taken with `INSERT .. ON CONFLICT DO UPDATE .. RETURNING`, last step of placing an order.
- `refunds.reason_code` gets `partner_declined`, `partner_silent`, `order_cancelled`, `prescription_stopped`; 22b adds `package_unused`.
- `upload_sessions.service_order_id` (FK, null) with an index: an upload of a lab hangs on its order.
- `vault_items`: `withdrawn_at`, `withdrawn_reason`, for a report that was put into the wrong vault.

### 22b and 22c

- NEW `purchase_intents`: `id` (it becomes the id of the purchase), `kind` (package, plan), `person_id`, `buyer_user_id`, `package_id` or `plan_id` (exactly one), `price_taka`, `benefits_snapshot`, `pay_by`, `status` (open, done, ended). Reason: `package_purchases` may only be born with a paid basket, and the basket needs the id first. Unique: one open intent for one buyer, person and package. Index on `pay_by` where open.
- Trigger `package_purchases_refund_guard`: a package with a living use cannot be given back. A use and a refund at the same moment: one of them loses.
- 22c: `partner_endpoints` (address, secret encrypted, set by an admin) and `partner_deliveries` (order id, event, tries, next try). Claims need no new table.

**Way back.** 22a's `down()` drops the constraints **by name**, then the columns, and puts the old partner index back. It refuses while an order with `priced_at` exists. The switch `services.enabled_kinds` = empty turns the module off without a migration; open orders can still be finished.

### Tried on `dorodi_test_plan22` (PostgreSQL of the project, schema of `wp13a`)

| Tried | Result |
|---|---|
| fix a price whose lines make another sum | refused |
| change a line while the price is being fixed, both orders of events, READ COMMITTED and REPEATABLE READ | never a fixed price with other lines; the later one gets an error |
| second living medicine order for one prescription version | refused by the unique index |
| use a package while it is given back, both orders of events, both isolation levels | exactly one wins, four times of four |
| "yes" of the partner before payment | refused |
| up, down, up, down | schema after `down` equal to the one before, 0 lines of difference. The first `down` was wrong: it left one constraint behind, hence "by name" |

The 22b table and the columns `wanted_*`, `visitor_*`, `contact_hidden_at`, `withdrawn_*` and `order_numbers` were not part of the trial.

## Decisions

**Orders**

1. **The price list belongs to the partner and is kept by the office** (`partner_services`, right `services.partners.manage`). An order copies name and price into its lines. If a price changed between the page and the tap, the answer is 409 with the new price, and the patient decides again.
2. **Lab order:** place (price fixed) → pay → the lab sees it → yes or no → steps → report → done. The lab hears nothing of an order that was not paid.
3. **Medicine order:** send with consent → the pharmacy says for each medicine "have it" or "do not have it", quantity and price, once → the patient pays or leaves it → the pharmacy packs and brings. The offer IS the yes, so payment moves the order to `accepted`. We keep no price list of medicines: `medicines` has no price, and we invent none.
4. **No other brand and no more than was prescribed.** The offer can only name lines of the prescription. "Do not have it" is the only other answer. Whether a pharmacy may offer another brand is a medical and legal matter; not built.
5. **Which prescription can be sent:** signed, the newest version, not cancelled, of a person for whom the caller holds the scopes `prescriptions` and `bookings`. Asked again at payment.
6. **A prescription that is replaced or cancelled stops its orders** that have not left the pharmacy: order cancelled, all money back, both sides told. Heard through WP-17's events `PrescriptionReplaced` and `PrescriptionCancelled`; a round every 10 minutes finds what an event missed. If it is `on_the_way`, the office gets a task to phone.
7. **The same prescription again** after a delivery is allowed, and page and pharmacy say "delivered before on DATE". Whether a medicine may be sold twice on one paper is the pharmacist's decision.
8. **Tests from a prescription** are matched by the code of the test. `prescription_tests.test_code` may be empty; then the patient picks from the lab's list, and the page shows the doctor's words beside it. No guessing by name.
9. **An order never changes its partner.** Another lab means a new order.

**Partner**

10. **A partner reads through one class, `PartnerSide`.** It starts from the live row in `partner_users` and adds `partner_id = own AND sent_at IS NOT NULL`. A foreign id gives 404. No search for people, no list of patients.
11. **What a partner sees** (spec/03 9.4, NFR-02):

    | Partner | Sees | Never |
    |---|---|---|
    | lab | number, name, phone, address, window, tests, age, sex | diagnosis, prescription, vault |
    | pharmacy | the patient's part of the sent prescription (medicines, doses, doctor, name, age), phone, delivery address | diagnosis (plan WP-17, decision 35), other prescriptions, notes |
    | nursing, physio | name, phone, address, service, the patient's note | the rest |
    | clinic | booking number, name, phone, the reason the patient typed | the rest |
    | insurer | the fields and papers of the claim | the rest |

12. **Phone and address disappear** from the partner's page some days after the end (`services.partner_sees_days`, sample value 7). Each opening of an order by a partner is written to the access log with the basis `PartnerOrder`.
13. **Partner logins are made by the office** (`AddPartnerUser`): account of kind `partner`, second step always on, role `PU` for this partner. Removing one closes the sessions at once. A partner that is `paused` gets no new orders and may finish the old ones; `ended` is refused while orders are open: the office finishes or stops them first, or moves them to another partner where that is possible, and only then ends the partner. The check and the change stand under the lock of the partner row, which placing an order takes too, so no order slips in between. A partner that has ended opens nothing any more: every page and every step answers 404, also for a login nobody has taken off (decided 31 Dec 2026).
14. **A silent partner.** After `services.answer_hours` a reminder and the mark "late" on AD-49; after `services.answer_max_hours` the order ends by itself with all money back. A patient's money never waits for someone who does not answer.

**Lab report**

15. **The lab gets its own door, not a right on the vault.** `Vault\Contracts\PartnerOrderRight` is asked by the vault and answered by `Services`: this login, this lab, an order in `in_progress` with `sample_taken`, or finished less than `services.report_late_days` ago. It allows adding one item to this order's person. It allows no reading, not even of the item just added.
16. **The same path as any upload** (18a): staging, size limit, pictures drawn again, PDF turned into pictures. No virus scanner is needed: every page is drawn again from its pixels and the PDF itself is never kept, so nothing of the file that came in reaches a reader (decided 31 Dec 2026). Before saving, the page shows name, age and order number in large letters, and the lab confirms.
17. **The wrong report.** The lab can withdraw within `services.report_undo_hours`; later the office does it by order number, without seeing the file. The item leaves the patient's page and every share, the file stays for the investigation, the patient is told, an incident is opened if anyone had opened it. A person's health data in another person's vault is a data breach, so this is no quiet delete.
18. **The page says "from LAB NAME", never "checked by Dorodi".** A file raises no alarm. Until 18b is there, a dangerous value inside a report reaches nobody by itself. So `services.lab_reports_open` cannot be switched on outside sample mode before 18b is live (a cross check in the settings).

**Money**

19. **A sale is a second kind of basket.** `PurposeFacts` gets a sale side (lines, partner, share), and the doctor's fields become optional. `BuyBasket`, `PriceLines` and `IssuePaper` branch on it; the consult path keeps its tests unchanged. `Postings::sale()` is the only new writer: 1,000 taka with a share of 10 % gives Dr 1100 1,000, Cr 2300 900, Cr 4140 100 (spec row 17). Our share is rounded down to whole taka; the partner gets the rest.
20. **The share comes from** the partner's own value, else `services.commission_bp`. It is copied at payment. A change needs a second person (`SECOND_PERSON_KEYS`).
21. **Money back** goes through `OpenRefund::forSale` in the same shares it came in: `partner_back_taka` and our part. 2300 may never go below zero. If the partner was already paid (22), the missing part is booked as goodwill (5150), and the office sees it as owed by the partner.
22. **The partner's money is "ready" only after the order is completed.** WP-13 pays only doctors and WP-24 pays nobody, so it is built here, in 22b, before real partners start: NEW table `partner_payouts` (partner, period, sum, bank reference, status `drafted`, `approved`, `paid`, made by, approved by; unique per partner and period) with `partner_payout_items` (order, unique). Finance makes a list of the completed orders of the month, a second person approves, the money is sent by hand at the bank, then the reference is typed in: Dr 2300, Cr 1000. The partner sees the list on its page. The right is that of the doctors' payouts (WP-13).
    **No fee for collecting samples at home in 22a** (decided 31 Dec 2026): the patient pays the prices of the tests and nothing more. A fee would be a line of its own with its own share, in a later package.
23. **Who gets what back** (default 2): partner says no, stays silent, or the prescription was stopped: all. Patient leaves before the partner's yes: all. After it: default 2.
24. **No health word leaves the house.** The bank sees "Dorodi service". SMS and notices say "your order SO-...". The receipt names the lines, because the patient needs it, and lies behind the login.
25. **Payment too late, twice, or for an order that has ended:** the table of WP-13 (S1 and following) holds unchanged; `confirm()` says "no longer wanted" and all of it goes back.

**22b and 22c**

26. **Visit at a clinic:** a request without payment; the patient pays there. The clinic says yes with a time.
27. **Clinics list:** public (WB-12) and signed in (PA-67), by upazila, 20 a page, name, kind, address, phone. No stars, no "best". The route `site.partners` is there and its pending line in `SiteLinksTest` goes.
28. **Package:** intent, then payment, then `package_purchases` and the paper. It starts on the day of payment in Dhaka. The chart has no account for money that was paid for something not yet used, so 22b adds two: `2500-prepaid-packages` (debt) and `4150-package-revenue`. Payment: Dr 1100, Cr 2500. When the package is used up or has ended: Dr 2500, Cr 4150, once. Given back: Dr 2500. This is the careful way (no income too early); the accountant looks at it before launch, and it stands in one place, `Postings`.
29. **Using a package at a booking:** package first, then tier, then coupon (plan WP-14). `StartPayment` puts one use aside, the end of the basket without payment releases it. The doctor is paid from the full fee, the difference is 5100.
30. **Family plan:** the holder adds people of the own family group, up to the cap. Each adult has to agree before their name appears in it. Members do not see each other's use.
31. **Company plan (22c):** the company sees the number of members, never who used what.
32. **Claim (22c):** patient fills in and attaches own papers; the insurer sees only that. Its answer is a status and a sum. We pay nothing out.
33. **Message to a partner's computer (22c):** order id and status only, signed (HMAC), HTTPS, address set by an admin, no private network addresses, 6 tries, then the office sees it.

## Settings (nothing of the business in the code)

| Key | Sample value | |
|---|---|---|
| `services.enabled_kinds` | lab_home_collection, lab_walk_in, medicine | the switch for each kind |
| `services.commission_bp` | 1000 | default 1; second person |
| `services.pay_minutes` | 30 lab, 720 medicine offer | two keys |
| `services.answer_hours`, `answer_max_hours` | 4, 24 | reminder below maximum (cross check) |
| `services.days_ahead`, `services.windows` | 14; 08-10, 10-12, 16-18 | |
| `services.free_cancel_until` | partner_started | default 2 |
| `services.partner_sees_days` | 7 | |
| `services.report_undo_hours`, `report_late_days` | 24, 14 | |
| `services.lab_reports_open` | off outside sample mode | decision 18 |
| `services.package_return_days` (22b) | 7 | default 3 |
| `rate_limits.service_orders`, `rate_limits.partner_actions` | 20 an hour, 120 an hour | |

All of them are sample values for the owner to change on the settings page.

## Routes: who may call each one (deny by default)

Every id has `whereUuid`; a foreign one gives 404. Every POST of a patient carries a form token (web) or an `Idempotency-Key` (API).

| Route | Right | |
|---|---|---|
| GET `/app/services` (PA-78) | signed in | tiles by switch |
| GET, POST `/app/services/lab` (PA-65) | `services.orders.place` + scope `bookings` on the person | from a prescription also `prescriptions` |
| GET, POST `/app/prescriptions/{prescription}/pharmacy` (PA-62) | the same + `prescriptions` | consent in the same request |
| GET `/app/orders`, `/app/orders/{order}` (PA-70); POST `/{order}/pay`, `/{order}/cancel` | the same | pay through the pay desk |
| GET `/admin/partner/orders`, `/{order}` (AD-62, AD-63) | `services.partner_orders.manage`, own partner | |
| POST `/admin/partner/orders/{order}/accept`, `/decline`, `/offer`, `/step`, `/complete` | the same | reason needed to decline |
| POST `/admin/partner/orders/{order}/report` (+ upload pieces), `/report/withdraw` | `services.lab_reports.upload`, own lab | |
| GET, POST `/admin/partners`, `/{partner}`, `/{partner}/prices`, `/{partner}/pause`, `/end` (AD-48) | `services.partners.manage` | PIN for share and end |
| POST `/admin/partners/{partner}/users`, `/users/{user}/revoke` | the same | PIN |
| GET `/admin/service-orders`, `/{order}` (AD-49) | `services.orders.track`; finance sees number, partner, money | phone number only by a tap, audited |
| POST `/admin/service-orders/{order}/stop`, `/withdraw-report`, `/handled` | the same, not finance | PIN for `stop` and `withdraw-report` |
| 22b: `/app/services/care`, `/clinics`, `/packages`, `/plans`, `/admin/packages`, `/admin/plans`; public `/{locale}/partners` | keys of the matrix | |
| 22c: `/app/claims`, `/admin/claims`, `/admin/partner/claims` | `services.insurance_claims.file` | switch |

**API `/api/v1`:** the names of spec/05 section M13, on the same Actions.

## Pages and their states

| Page | States besides loading and error |
|---|---|
| PA-65 lab order | no lab in your area; tests without a match; price changed; window full or past |
| PA-62 pharmacy | consent missing; no pharmacy here ("download it and go to your own"); already sent; older version |
| PA-70 my orders | empty; waiting for the price; pay until HH:MM; partner late; stopped, money on its way; report is there |
| AD-62 inbox | empty; new; late; order just cancelled by the patient |
| AD-63 detail | someone else of your team was faster (409 with today's state); upload broken off; report saved |
| AD-49 tracking | late ones first; filter by kind, partner, day |

Partner pages stand in the light layout of the admin side, work on a phone, and have large buttons. All words Bangla and English.

## Lock order and what two people do at once

WP-12 and WP-13 stay as they are. **The order row takes the place of the booking (5), a purchase intent too.** Then baskets (9), dues, payments, refunds, ledger (15). The order number (16) comes last. Locking means writing without a change, because a lock alone does not hold back a later transaction at REPEATABLE READ.

| At once | What happens |
|---|---|
| patient pays, pharmacy changes the offer | an offer is given once; lines are frozen |
| patient pays, clock runs out | both take the order row; the loser is paid back in full |
| patient cancels, partner says yes | the first one wins; the other sees the new state (409) |
| two people of one lab press yes and no | the same |
| prescription replaced while it is being paid | `assertPayable` asks again under the lock; else decision 6 pays back |
| two office people stop the same order | one refund: `refund_decided_at` is set once |
| job for silent partners meets a late yes | the job asks `status = requested` in its UPDATE |

## Security

- **Who:** table of routes. The partner's borders are tested with every partner route against an order of another partner, an unsent order and a revoked login.
- **Input:** fixed lists for kind, step and reason; quantity 1 to the prescribed amount; price 0 to 1,000,000 taka; note 500 characters, plain text; file limits of 18a.
- **Limits:** per login and per partner. Placing unpaid orders does not reach the partner. Medicine offers do, so: at most 3 open medicine orders per person.
- **Audit:** place, offer, yes, no, each step, stop, report saved and withdrawn, price and share changed, login added and removed. Ids and sums, no health words.
- **Consent:** one row in `consent_records` per sending, with version, pharmacy and the caregiver's way when a caregiver sends. Taking it back stops what has not left. The text is a new document `pharmacy_send`, in both languages, marked as a **draft for the lawyer**; without a released text the kind `medicine` stays off outside sample mode.
- **Personal data map:** `service_orders.person_id` and new encrypted columns, `prescription_shares`, `partner_users.user_id`, `purchase_intents`, `package_purchases`, `plan_members`, `plan_subscriptions`, `insurance_claims`, `entitlement_usages`.
- **Export:** sections `services.orders` and `partners.users`. **Erasure:** address, visitor, note and phone are emptied; the order stays without a name for the years of finance; the report follows the rules of the vault. A legal hold stops all of it.

## Who can work at the same time

Lead first: migration, settings, routes with empty controllers, page types, `PartnerSide`, the sale side of `PurposeFacts`. Then four groups.

| Group | Files |
|---|---|
| **A money** | `Payments/Support/{BuyBasket,PriceLines,Postings}`, `OpenRefund::forSale`, `Services/Support/OrderPurpose`, `SettleOrderRefundsJob` |
| **B patient** | `Services/Actions/Orders/*`, `pages/patient/{services,orders}/*`, consent document |
| **C partner and report** | `Services/Actions/Partner/*`, `Vault/Contracts/PartnerOrderRight`, `Vault/Actions/PartnerReports/*`, `pages/admin/partner/*` |
| **D office** | `Services/Actions/Partners/*`, `pages/admin/{partners,service-orders}/*`, menu, silent-partner job, notices |

22b: E (care, clinics), F (packages, plans, use at a booking). 22c: one group.
A and C touch modules of others: each change there is a new door or branch, and the tests of WP-13 and 18a must stay green unchanged.

## Tests that prove it

- `PartnerSeesOnlyOwnTest`: every partner route by three kinds of stranger, and the exact list of fields per kind of partner.
- `SaleMoneyTest`: 1,000 taka gives 900 and 100; odd sums; refund whole and in part; ledger adds up; 2300 never below zero.
- `ServiceOrderRaceTest`: every line of "at once", with two real connections, both isolation levels.
- `OneLivingMedicineOrderTest`, `PrescriptionStoppedTest`, `SilentPartnerTest` (test clock).
- `LabReportDoorTest`: right order, wrong order, too late, foreign lab, withdrawal, no reading.
- `ServicesMigrationTest`: up, down, up with rows; schema equal.
- Personal data map test, export and erase of an order; menu, settings and both languages as in every package.
- Browser (one run): patient orders tests, pays in the sample bank, lab says yes, uploads, patient opens the report. Second run: prescription, offer, payment, delivery.
- Speed: partner page and AD-49 with 200,000 orders, `EXPLAIN` shows the index.

## When we grow

| | At 10 times | At 100 times |
|---|---|---|
| Partner page | nothing, index per partner | large chains get branches as partners of their own |
| AD-49 | filter by day is the default | counts from a nightly table |
| `order_numbers`, one row a year | nothing | placing waits in line at some hundred orders a second; then numbers in blocks |
| Prices kept by the office by hand | upload of a list | the partner's computer sends them (22c) |
| Office phones for late partners | more people | partners with many late orders are paused by a rule |

## Risks

- **Real partners do not exist yet.** Everything runs with sample partners. Contracts, prices and who is liable are the owner's.
- **Delivering medicines** may need a licence in Bangladesh. I did not check the law. The lawyer decides before `medicine` is on for real people.
- **WP-13 is still being built.** The names here are those of `a75825170`. Group A starts after 13a is merged.
- **Way back after release:** switch off, finish open orders, then the migration. Money that was booked stays booked.

## Where the documents disagree

| Point | A | B | Taken |
|---|---|---|---|
| Can a pharmacist see the diagnosis | spec/03 9.4 "the sent prescription" | plan WP-17, decision 35 | no diagnosis |
| Sale in the payment module | `checkouts` allows `service_order` | `BuyBasket` throws for all but `booking` | build it (19) |
| Health worker orders | matrix gives HW the right S | plan WP-24 builds booking and joining only | open, not in 22a |
| Who pays the partners | WP-13: doctors only | plan WP-24: payouts are WP-13's | here, 22b (22) |
| `in_progress` to `cancelled` | the guard forbids it | a spoiled sample happens | allowed for the office |

**Changes to the spec this plan carries (for the lead to number):** new columns and `order_numbers`, `purchase_intents`; `sent_at` as the border of the partner; one offer without other brands; withdrawal of a report; refund reasons.

## Defaults taken (accepted by the owner in advance)

1. **Our share:** 10 % as a sample value, each partner can get its own. Patients pay online through Dorodi, no cash at the door.
2. **The patient cancels after the partner said yes:** everything back until the partner has set out or begun. After that nothing by itself; the office can still give money back by hand.
3. **A package bought and not used:** everything back within 7 days if nothing was used. Later, or after the first use, nothing by itself.
4. **Money for packages** is a debt until the package is used up or has ended (28).

All four are settings or stand in one place, and can be changed without a rebuild of the rest. None of them stops the build.

## Before real people use it (does not stop the build)

- [ ] Lawyer: text of the consent, delivery of medicines, contracts with partners.
- [ ] Accountant: looks at the two accounts for packages (28).
- [ ] Medical lead: what a lab must do by phone when a value is dangerous.
- [ ] Real partners, prices, windows and areas.

**Not checked:** the law; the wishes of real labs; no test of the application was run for this plan, only the SQL named above. Library facts were not needed.

## Departures of WP-22a

Written on 31 December 2026, when 22a was finished. The numbers go on from the decisions above. Where the owner or a professional has to agree, the line says so.

34. **At the end of an account the money stays and the health words go** (the rule stands under "Security", here is how). Address, area, visitor and phone are emptied; each line of an ended order loses its name and its link to the price list, the medicine and the prescription. The order, its sums and its steps stay for `retention.finance.years`. An order that a partner still works on, or whose money is still on its way back, makes the deletion wait (`live_order`), and also the removal of a dependant.
35. **No coupon, tokens or discount step on an order of a partner.** Nobody has decided who would pay for the discount, the partner or we. **The owner decides.**
36. **Our share of one partner** stands on the partner (`commission_bp`) and changes only with a second person.
37. **Money that comes back goes the way it was paid:** the wallet part to the wallet, the rest to the card. Open dues of a consult are not put on the bill of a partner.
38. **A withdrawn report** counts as deleted. The doctor who had opened it sees a line about it for 30 days. The patient sees the line without an end, but only when a doctor had opened the report or values were typed from it. Both get a notice in the app, without a word about the content. Values typed from it stay, each with a mark. The wording is **for the medical lead**.
39. **A report for the wrong person** is written down as an incident each time. The desk that works on incidents comes with WP-24.
40. **The end of a partner** needs that no order is open. Moving open orders to another partner is not built.
41. **Caregivers do not see the papers of a lab order**, and a full record does not refuse a report that was paid for.
42. **Not yet emptied by a deletion:** packages, plans, claims and links to a partner's computer. Nothing writes these tables yet; the package that first writes one builds its eraser, and until then a row there stops the deletion.

## Departures of WP-22b

Built: the partner that does not answer, the office pages of the orders, medicines of a prescription. Not built and still open: paying the partners out (22), packages, plans, claims, nursing.

43. **Partners are not paid out in 22b** (decided by main). The office sees a list with a sum: what each partner is owed. The tables of decision 22 do not exist yet.
44. **An order that was accepted, and then the partner never comes, does not end by itself.** Decision 14 is about the answer. The office sees such an order and stops it.
45. **When the office stops an order,** all the money goes back, also after the partner has begun. One exception: the patient asked for it after the partner had begun. Then nothing goes back, as when the patient cancels. Nobody of the office stops an order of the own family. The rule is derived from 13 and 23; it waits for the owner's word.
46. **Giving money back by hand** (WP-13) knows only bookings. For an order at a partner the only way is to stop it while it is open. After "completed" the office has no way to give something back.
47. **The pharmacy's right ends with the order,** at once: name, phone, address and the medicines are gone from its page when the order is over, not after `services.partner_sees_days` as in 12. The lab keeps 12.
48. **The pharmacy sees** the medicines the patient chose for this order and how much of each. Never the diagnosis, the notes of the doctor, or that there are other medicines on the paper. Each opening is in the access log.
49. **A yes for each order.** It names this pharmacy and this version of the prescription. The text is a draft and waits for the lawyer.
50. **Only the person or whoever manages the family member sends a prescription to a pharmacy.** A caregiver does not: the giving of a consent does not allow it.
51. **One line is one medicine with one price in whole taka** for all of it. `pieces` says how many the pharmacy gives. Where the prescription gives no countable number (a syrup, "when needed") the pharmacy names no number, and the line stands for the whole course: **for the medical lead**.
52. **The pharmacy names the price, the patient sees it and pays.** For that there are `services.pay_minutes_medicine` (720), after which the offer ends, and `services.medicine_orders_open_max` (3).
53. **A parcel on its way when the prescription ends** is not called back by the app. The order carries the time by which the office has to phone (`call_due_at`), the list has a filter for it, and "I have phoned" takes it away.
54. **Medicines are on the web only,** no addresses for the app yet. They are off (`services.enabled_kinds`) until the text of the consent and the licence for deliveries are there.
55. **SMS about orders cost money,** so each has its own switch: `partner_waiting`, `order_ended`, `order_priced`. That a new order has come is told to the partner in the app only.
56. **Sample data has orders at the sample lab, and none at a pharmacy,** because there are no sample prescriptions. The reset may delete orders of sample persons (migration `022015`).

## Review as an attacker

| # | Finding | Weight | Answer |
|---|---|---|---|
| A1 | Lab puts a report into the wrong person's vault, a health data breach | HIGH | 16, 17: confirm by name, withdrawal, incident |
| A2 | A dangerous value sits in a file and nobody reads it | HIGH | 18: closed for real people until 18b |
| A3 | Two family members order the same medicines twice | HIGH | unique living order; "delivered before" (7) |
| A4 | Old prescription is delivered after the doctor changed it | HIGH | 5, 6, race row |
| A5 | Partner sees orders before payment, or of others, by changing the id | HIGH | 10, `sent_at`, 404, test of each route |
| A6 | Price or lines changed after the patient agreed | HIGH | two triggers, tried |
| A7 | Money lies with a partner who never answers | MEDIUM | 14 |
| A8 | Order ends, refund forgotten after a crash | MEDIUM | refund decided in the same transaction, job settles it |
| A9 | Partner was already paid, then a refund: account below zero | MEDIUM | 21, 22 |
| A10 | Partner collects phone numbers over the years | MEDIUM | 12, access log |
| A11 | Former employee of a lab keeps the login | MEDIUM | 13: sessions end at once; second step on |
| A12 | Bank or SMS company learns of an illness | MEDIUM | 24 |
| A13 | A package is used and given back in the same second | MEDIUM | trigger, tried |
| A14 | False medicine orders keep a pharmacy busy | LOW | 3 open per person, limit per login |
| A15 | Address of a partner's computer points into our own network | MEDIUM | 33: HTTPS, no private addresses, admin only |
| A17 | No plan paid the partners: 13, 22 and 24 each named another | HIGH | 22: built in 22b |
| A16 | The way back leaves a constraint behind | MEDIUM | found in the trial; dropped by name, test |

**Gate:** accepted (status line). Main reads the plan, then 22a can start after 13a, 15a and 18a are merged.
