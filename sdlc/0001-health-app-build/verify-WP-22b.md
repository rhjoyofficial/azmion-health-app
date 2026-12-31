# Verify: WP-22b The partner that does not answer, the office pages of the orders, and medicines from a pharmacy

- Reads `plan-WP-22.md` with its "Departures of WP-22b" (43 to 56). Branch `wp/22b-services`, on top of 22a.
- Not in it: paying the partners out, packages, plans, claims, nursing.
- Everything ran with sample partners, made-up prescriptions and the practice bank. **No real pharmacy, no real payment.**

## Open before real people use it

| What | Why it is open | Who closes it |
|---|---|---|
| Medicine orders are off (`services.enabled_kinds`) | The text of the yes is a draft, and deliveries need a licence | lawyer, owner |
| Medicines without a countable number | The pharmacy names no number, the line stands for the whole course | medical lead |
| Who gets the money when the office stops an order | All of it goes back, except when the patient asked after the partner had begun (plan 45) | owner |
| Money back by hand after "completed" | WP-13 knows only bookings there (plan 46) | main, then owner |
| Accepted, and then the partner never comes | It does not end by itself, the office stops it (plan 44) | owner |
| Paying the partners out | The office sees what each is owed; no payment is built | later package |
| Tax on our share | The papers carry the class `none` | accountant |
| SMS about orders | Each costs money; every one has its own switch | owner |

## What each rule is shown by

| The rule | Shown by |
|---|---|
| A partner that does not answer is reminded once; then the order ends and all of the money goes back. The hours are settings | `SilentPartnerTest` |
| A pharmacy that has named its price is not the one waited for | `SilentPartnerTest`, `PharmacyOrderTest` |
| The pharmacy sees the medicines of this order, and no diagnosis, no note and not that there are more | `PharmacyOrderTest` "not one word more of the paper" |
| With the end of the order name, phone, address and medicines are gone from its page | `PharmacyOrderTest` "takes everything of the patient" |
| Another pharmacy gets the 404 of an order that does not exist | `PharmacyOrderTest` |
| Each opening by the pharmacy is in the access log | `PharmacyOrderTest` |
| The yes comes only from the person or who manages the family, for this pharmacy and this version | `PharmacyOrderTest` |
| Never more pieces than the doctor wrote, one answer for each line, and the first price stays | `PharmacyOrderTest`, `PharmacyAnswerSchemaTest` |
| The doctor cancels or changes the prescription: what has not left ends with all of the money back; about a parcel on its way the office phones, once | `PrescriptionStoppedTest` |
| Nothing goes out and nothing is paid for a prescription that has ended, also when the notice of it was lost | `PrescriptionStoppedTest` |
| The office stops an order with a fixed reason and the PIN, never one of the own family; finance sees the money and nothing of health | `OfficeOrdersTest` |
| What we owe each partner, with the sum, less what went back | `OfficeOrdersTest` |
| Two at one moment: two windows send one paper, the doctor cancels while it is sent, two prices, a parcel leaves while the round stops it | `Wp22MedicineRaceTest`, real connections |
| The reset of sample data takes orders of sample persons only | `ServiceSampleTest`, `DoctorDoorsTest` |
| The migrations go down and up again | `Wp22aSchemaTest`, `Wp14SchemaTest` |

## Red first

The rules were switched off on branches that are never merged, and the same tests ran:

| Run | Switched off | Result |
|---|---|---|
| 52929060417 | the end of a silent partner, the end with the prescription, the phone task, the pieces, who may send, the own family and the money at a stop, what went back in the sum we owe, the door for sample persons | 19 failed, 47 passed. 15 of them count; 4 opened the page of the pharmacy, which was broken by the switching off itself |
| 52929596007 | what goes from the page of the pharmacy with the end, and the access log | 3 failed, 23 passed |
| 52930347156 | names of the other medicines on the page of the pharmacy | 1 failed, 25 passed |

An earlier try of the last one showed a hole in the test: it knew the contents of the other medicines and not their names. The names are in it now.

## Speed

Measured on this PC with 200,002 orders at 301 partners, one of them with 10,000. The time is that of the query, not of the page.

| Page | Slowest query |
|---|---|
| List of the office, by state, day or number | 4 ms or less |
| List of the office, by a partner name that nobody has | 146 ms, it walks through all orders |
| What we owe | 47 and 62 ms, it adds up every paid order, so it grows with them |
| List of a partner, tab "over", with 10,000 orders | 20 ms |

At ten times as many orders the last three need a second look.

## In a real browser

`service-orders.browser.test.tsx`, on this PC on `2535a4a24`: 60 passed. Six pages (sending to a pharmacy, the order at the pharmacy before and after its price, the list, one order and the sums of the office), light and dark, Bangla and English, at 360 and 1440, and at 360 with text of 130 %: nothing wider than the screen, nothing against a screen reader, targets for a finger. Five pictures were looked at by the builder. Run again after the history of the order page had changed, with the pages of `7130a3b89`: 60 passed.

- The first run failed in 7 of 60: links too low for a finger and one button too wide. Both are repaired.
- The pictures showed the office a history that said "sent to you". The office has its own words now.
- Left as it is: the number of a row in the lists of the kit is a low link, the same on every office page.

## Not run

- No journey through all pages with the server behind them; the browser drew the pages with made-up data.
- The weight of the new pages needs a full build; the check of the pull request measures it.
- The new Bangla was not read by a native reader.

## The runs

| Run | Commit | What | Result |
|---|---|---|---|
| 52905464186 | `eab8f8d40` | page tests | 2,405 passed; Larastan 9 errors, repaired. Its PHP part ran nothing: a wrong file name |
| w22r | `2dc78ebc6` | services, neighbours, sample data, checks | 18 failed of 2,807, all in tests or fixtures |
| 52924987327 | `3c82e2486`, `wp/join-11` merged | services, notices, support, settings, consent, deletion, copy, legal hold, prescriptions, architecture, limits, page tests, checks | PHP 2,763 passed, 7 skipped, 2 failed; pages 2,554 passed; Larastan, Pint, types, lint and format clean |
| 52924986596 | `3c82e2486` | the whole folder `tests/Feature/Schema`, sample data | 5,816 passed, 1 failed |
| 52929437502 | `2535a4a24` | the whole folder `tests/Feature/Schema`, sample data | 5,817 passed |
| 52931305040 | `bd1ee5509`, `wp/14b-rewards` 08df461fb merged | the same list as 52924987327 | PHP 2,763 passed, 7 skipped, 3 failed (all three came with 14b: a missing word, and the pattern of a test); pages 2,557 passed, 1 failed (a word key in a variable); all repaired |
| 52932325395 | `bd1ee5509` | the whole folder `tests/Feature/Schema`, sample data | 5,845 passed |
| 52934434607 | `7130a3b89` | the same list as 52924987327 | PHP 2,766 passed, 7 skipped; pages 2,558 passed; Larastan, Pint, lint, format and types clean |

After the last run only `wp/14b-rewards` 11f26ee14 was merged (`3ba3e355f`). It changes two files here: the minute of one job in `routes/console.php` and `NotificationTablesTest.php`. No run was started on that merge; the round of the pull request is the first one.

On this PC one test of `MessageTextsTest` ("it lets nobody else in") gets a 500. The log names the cause: the Vite manifest is missing, because the pages are not built here. It passes in 52934434607.
