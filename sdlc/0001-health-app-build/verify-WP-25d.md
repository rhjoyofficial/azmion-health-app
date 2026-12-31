# Verify: WP-25d The list of misuse

- Reads `plan-WP-25.md`, decisions 21 to 23, and the page AD-24 of the screen list (FR-FND-12, RT-49).
- Everything ran on made-up data, on test databases whose names begin with `dorodi_test`. No code was sent to a real phone, and nothing is live.

## Open before real use

| What | Why it is open | Who closes it |
|---|---|---|
| **The two rules about devices do not see the website** | The website sends no mark of the device. A mark in a cookie would also switch on the invite rule there, which is money, and needs a line in the privacy text. The page says plainly that these rules see only the app | the owner, when the app comes |
| `fraud.codes_per_network_day` = 300 | A guess. Thousands of phones of a mobile operator share one network | operations, after the first real weeks |
| The proxy of the live server | The network is the address of the request. If the server does not trust its proxy, everybody has one address and one line stands there | the release |
| A device known by its coupons only | A coupon use keeps no mark, so the login is found through its session. When that session is gone and there is no invite, the page says that nobody was found, and an admin decides | nobody, it is meant so |
| A number that belongs to somebody in the viewer's family | The line hangs on no login, so only the viewer's own number is kept from them | nobody, it is meant so |
| The new Bangla | Not read by a native reader | a person |
| Safari and Firefox, a real phone | Not used. The pages were tested as parts, not opened by hand in a browser | a person |

## Found by the security check and closed

| Found | Closed by | Shown by |
|---|---|---|
| Most callers of `RequestCode` tell no device, so the network rule never saw the lost-number page, the change of a number and the sign-up of a doctor | The address of the request counts when no device is told. Our own machine (a job, a command) counts for no network | `FraudRulesTest`: the lost-number page and the sign-up of a doctor each raise the line, `127.0.0.1` does not |
| The rule about identity numbers always said 1. That never grows by half, so one "nothing wrong" silenced it for the whole quiet time | It counts all tries of 30 days, and `amount` has no default any more | `IdentityTest` "counts the tries of thirty days", `FraudRulesTest` "asks every rule how much it counted" |
| A line from invites knew only the logins with a session on the device. With none found, somebody could decide about their own family | Each place that can raise a line about a device tells its logins: sessions, the one who took an invite, the one who invited. With no login at all the page says so and only an admin decides, with a note; the audit line says `no_login_found` | `FraudPageTest` "knows who took an invite", "leaves a device on which no login can be found to an admin"; `fraud.test.tsx` |

## What each rule is shown by

| The rule | Shown by |
|---|---|
| Three adults of one family on one phone give no line, nine strangers give one; a family counts as one | `FraudRulesTest` |
| A device of staff, partners or health workers is left out, by the rule of accounts and by the rule of coupons | `FraudRulesTest` |
| The same coupon or an invite by several logins on one device gives a line, family or not (RT-49), and not after `fraud.rewards_per_device_days` | `FraudRulesTest` |
| Many codes for one number or one network give a line, also what a limit refused. The line keeps no number and hangs on no login, and the page says that somebody asked, never that the owner did | `FraudRulesTest`, `FraudPageTest`, `fraud.test.tsx` |
| A flood is one line and few writes; a list that cannot be written stops no code | `FraudRulesTest` |
| One open line for a subject, also when two raise it at once; the night can run twice | `FraudRulesTest`, `FraudRaceTest`, a unique index |
| What somebody decided is quiet for `fraud.quiet_days`, unless the count grew by half | `FraudRulesTest` |
| Two people who decide at once make one decision | `FraudRaceTest`, `FraudPageTest` |
| No rule and no decision locks, hides or slows anybody, and nobody is told | `FraudRulesTest`, `FraudPageTest` |
| Nobody decides about themselves (also as a patient) or their own family, and they see no name | `FraudPageTest` |
| Operations and admins decide; finance reads refunds and coupons and decides nothing; the rest is a 404 for them; others get a 403 | `FraudPageTest` |
| A decision needs a note of 10 to 500 characters; each look and each decision is in the audit log | `FraudPageTest` |
| No phone, no id of a login and no health data in the page | `FraudPageTest` |
| One rule that breaks is reported, and the others still run | `FraudRulesTest` |
| Both languages, light and dark, no fault of axe | `fraud.test.tsx` |

## Speed

Measured with 100,000 logins, 200,000 device sessions and 200,000 lines (`EXPLAIN ANALYZE`, 1 January):

- The whole night job: 0.35 seconds.
- Accounts for each device: 0.28 seconds. It reads both tables once from end to end. That is right for a question about every device, so no index was added.
- Is this subject still quiet: 0.05 milliseconds, through `fraud_signals_subject_index`.
- Coupons for each device: 22 milliseconds, but with no coupon uses in the table. **With many coupon uses and invites it was not measured.**
- The job holds no lock over the whole run: each line is a small transaction of its own.

## Runs

On GitHub, each on the commit named. Every folder of `tests/Feature`, Unit, Architecture and all JS ran at least once. The whole of it did not run on one single commit.

| Run | Commit | What | Result |
|---|---|---|---|
| 53023615676 | `f6ef8b7e6` | the first round | 5061 green, 5 red: three lists of settings, the list of free text at an erasure, a fixture of ours. Repaired |
| 53025740125 | `5dfa76e19` | Schema, Payments, Perks | 7897 green, 1 red: an old row of `FoundationSchemaTest` had no decision. Repaired; the migration is now also tried with old double lines |
| 53027463933 | `07f5dfac5` | Unit, Architecture, Accounts, Foundation, Ui, Web, all JS, types, Pint, Larastan | 8040 green and JS 7786 green, 1 red: the night job allowed itself 300 seconds, and its queue gives a job out again after 90. Repaired |
| 53029307519 | `07f5dfac5` | Core, Calls, Admin and neighbours in one run | cut by GitHub after 40 minutes, no result; run again in two parts |
| 53034827260 | `f4de1d55e` | Core, Admin, Sample, Notify, Dev | 2807 green, 0 red, 3 skipped |
| 53034997143 | `f4de1d55e` | Calls, Support, Booking | 2566 green, 0 red |
| 53030518625 | `2fed8c685` | `FoundationSchemaTest`, AI, Doctors, DoctorPortal, Education, Health, Prescriptions, Services, Vault, checks | 5683 green, 0 red, 49 skipped |
| 53034035222 | `f4de1d55e` | Architecture, the tests of this part, checks | 592 green, 0 red; checks green |

Payments and Perks ran before the last repairs (`07f5dfac5`, `f4de1d55e`). Those touched the settings list, types, one sentence of an erasure and the time limit of the night job, nothing of money.
