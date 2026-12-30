# Verify: WP-15a What we send: messages, reminders, the notice centre

- Reads `plan-WP-15.md`. This is the part 15a: one way out for SMS and mail, each thing once, limits, quiet hours, reminders, the notice centre, message texts, message log, the end of old rows. Support, call-back, complaints, the contact page and the emergency page are 15b, reviews are 15c; they add their own parts.
- Built on `wp/15a-messages` and three groups (reminders, notice centre, texts and log), joined on their own (059f7b8d), then joined with the payments (WP-13a) on `wp/join-5`.
- **No SMS and no mail has ever left.** Every service in the tests is a stand-in, and the switch of the SMS stands on "off" until a company is chosen.
- PHP runs only in one-off containers on a copy of the branch, on test databases whose names begin with `dorodi_test_wp15a_b`.
- Logs: `J:` = `H:/WORK/AZMION/wp08-scratch/w15a-join/out/<name>.txt` (joined), `S:` = `w15a/out`, `R:` = `w15aa/out` (reminders), `C:` = `w15a-c/out` (texts and log), all under `H:/WORK/AZMION/wp08-scratch`. The first line of a log names the commit, the last one the exit code. 75 (database busy) and 124 (time limit) are no result.

## Open before real patients

| What | Why it is open | Who closes it, and how one sees that it is closed |
|---|---|---|
| An SMS company: contract, sender name, the class that talks to it | No choice yet. Without it nobody is reached outside the page | Joy chooses (K6), then a package of its own |
| Delivery on real phones and all four networks | Nothing was sent | A person, with the company: 70 and 71 Bangla letters on two phones, compared with the parts on the invoice |
| Real mail | Only a stand-in was used | Whoever sets up the real website: one mail of each kind to our own addresses |
| The call list for a consult that changed and whose people were not reached (N33, decision 7) | Not built. Until then nobody is told when a message that must arrive did not, and a failed or switched-off SMS about a changed consult puts nothing on the list of the office | 15b. **WP-15 is not complete without it** |
| All texts read by somebody whose mother tongue is Bangla, on a locked phone | Written here only | A person |
| The live line in a real browser against a real Reverb | Tested with stand-ins on both sides | A person, on the test website |
| A drill: SMS off for an hour, the office works from its list | Needs the call list | After 15b |

## What each line of "Proof" shows

| The plan asks | Shown by | Result |
|---|---|---|
| Each new rule of the database; up, down, up with rows | `Wp15SchemaTest`, `SupportSchemaTest` | shown; `J:w42` |
| The worker dies at every point | `KilledWorkerTest`, race N12 | shown; `J:w29`, `J:x08` |
| Every answer of the service | `SendTest` | shown with a stand-in; `J:w29` |
| No row is locked while a service is asked | `NoCallInTransactionTest` | shown; `J:w29` |
| Letters and parts of an SMS | `SmsLengthTest` | shown by our own count; `J:w50`. Not compared with an invoice |
| Pots, limits, codes and dangerous values go on, the same words for every number | `PotTest`, `PotAlarmTest`, `CodesKeepGoingTest`, `CriticalAlwaysGoesTest`, `ManyAskForCodesTest`, `InvitationLimitTest`, `EnumerationTest` | shown; `J:w27` to `J:w29` |
| All 28 old SMS | `OldSendersTest`, `OwnerWarnedTest`. The texts of a deletion are in `DeletionNoticesTest` and `LateRowsTest`, there is no `DeletionTextsTest` | shown; `J:w03`, `J:w28`, `J:w29` |
| SMS by notice, the fixed list | `SmsByNoticeTest` | shown; `J:w29`. **Not shown: a switched-off "booking changed" puts the booking on the call list**, see above |
| Our name in the texts | `BrandInTextsTest` | shown; `J:w28` |
| Quiet hours | `QuietHoursTest` | shown; `J:w29` |
| Reminders: each mark once, moved, cancelled, the scheduler stood still, midnight | `BookingRemindersTest`, 24 tests; `PlannedRemindersTest`, `Wp15ReminderRaceTest` | shown; `J:w43`, `J:x08` |
| Who gets it | `WhoHearsAboutAPersonTest`, `AskedAgainTest`, `NoticeStillSeenTest`, `DeliverToSwitchedOffTest`, `SampleNeverSentTest`. No file `ReceiverTest` or `SwitchedOffTest` | shown. Until 29 December `BookingTextsTest` proved only that the message to a doctor is written, so a fault was not seen ("The independent check", 1). It goes to the end of the way now. `UndeliveredTest` comes with the call list |
| What we send, all texts, both languages, all channels | `WhatWeSendTest` | shown; `J:w29` |
| N1 to N15 | `Wp15RaceTest`: N1 to N6, N11 to N13, two invitations, an erasure on the way; `NoticeReadRaceTest`, `MessageTextRaceTest` | shown with two real connections; `J:x05`, `J:x08`. The other numbers belong to 15b and 15c |
| Old rows end, held people's rows stay | `EndOldTest`, `LateRowsTest` | shown; `J:w29`, `J:w43`. `RetentionDoorTest` comes with 15b |
| `sample:seed`, `sample:reset` | `SampleDataTest` | shown; `J:s1` to `J:s4` |
| Strangers on every route, my data, every query by an index | `MessageRoutesTest`, `NoticeReadTest`, `NoticeCentreTest`, `NoticeIndexTest`, `MessageLogTest`, and the general tests of export and erasure | shown for the routes of 15a; `J:w43`, `J:t6rights`. No file `SupportIdorTest` before 15b |
| 5,000 reminders for one minute | `ReminderPeakTest`, `BookingReminderPeakTest`, by hand | shown on 28 December, see below. Not again on the joined code |
| Pages in each state, 360 px, large text, keyboard, Bangla | `notices`, `looks`, `double-press`, `notices-weight` in `pages/shared/notices`; `message-pages` in `pages/admin/message-texts` | shown in Chromium; `J:v06` to `J:v11` |
| Chat, alarm, tasks, contact, emergency, complaints, reviews | | 15b and 15c |

## The one whole run, 29 December 2026

15a and 13a together, on `wp/join-5`, in parts from 01:52 to 06:06. Some code changed on the way, and what it touches ran again; the last commit is a75825170.

| Part | Result | Log |
|---|---|---|
| PHP, all test files | **21,262 passed, 0 failed**, 49 skipped | `J:w01` to `J:w50` (`w34a` and `w34b` for 34), `J:s1` to `J:s4`, `J:x01` to `J:x09`, `J:arch7`, `J:t6rules`, `J:pdf6` |
| of these the races | 1,362 passed | `J:x01` to `J:x09` |
| Unit tests of the pages, 435 files | 6,202 passed | `J:u61` to `J:u64` |
| Browser tests, 114 files, with the weights | 2,916 passed | `J:v01` to `J:v14` |
| The journeys through the real website | 13 of 13. The time of a page on 4G (NFR-03): home 2,673 ms, doctors 2,753 ms, limit 3,000 | `J:journeys` |
| Larastan, Pint, types, lint, format | no error | `J:stan6`, `J:pint6`, `J:j9types`, `J:j9lint`, `J:j9fmt` |

The 49 skipped, all of them on purpose: 42 of the film cutter (they need its container, `scripts/check-film-cutter.ps1`; **they did not run in this round**), 3 peaks of the messages and 1 load test of the bookings that run by hand, and 3 old cases of the deletion checks that a built part has replaced. The 11 tests of the PDF maker ran against a real container (`J:pdf6`) and are in the sum.

What the whole run found stands in `verify-WP-13a.md`: both faults in the code came from the join of the two packages.

## After the join with the repairs of the older branch, 29 December 2026

`wp/join-4-points` (25ec46cc7) came in with b2229ed54. The code did not change by it.

After the repairs of two independent checks ran again on 7b2651067: Notify with the general tests of Core, 338 passed and 3 skipped (`J:k-q06`), Notify and Support, 490 passed (`J:k-q07`), the words and the map 169 (`J:k-pm`), all races 1,366 (`J:k-x01` to `J:k-x09`), all unit tests of the pages 6,221 (`J:k-unit1` to `J:k-unit4`). The table with the other parts is in `verify-WP-13a.md`. Of the pages of the messages only one file ran in the browser again (`notices-weight.browser.test.tsx`, in `J:k-b1` to `J:k-b6`): nothing of them changed.

## Many at one moment

By hand on 28 December, before the last rule about held people and before the join. The clock of the test is moved, so the seconds say how long the line is, not how fast the PC is.

| Reminders for one minute | The service takes | Last one left, with our brake | Without the brake | Log |
|---|---|---|---|---|
| 1,000 | 4 a second | 251 s | 255 s | `S:peak1000` |
| 2,000 | 8 a second | 251 s | 256 s | `S:peak2000` |
| 5,000 | 20 a second | 251 s | 256 s | `S:peakfull` |

- None was lost and none failed. With the brake the service was asked 5,001 times, without it 7,290 times. The one call too many is the code for signing in that was sent in the middle; it did not wait.
- Finding 5,000 consults and handing them to the workers: 1.6 s and 2.5 s, by 100 jobs, the longest 0.8 s (`R:load5000b`).
- Every normal run plays 500 at 2 a second, a line of the same length.

## The threat model, and what proves each line of 15a

| # | Proven by |
|---|---|
| T1 an SMS tells too much | `WhatWeSendTest` |
| T2 a removed caregiver still gets messages | `AskedAgainTest`, `NoticeStillSeenTest`. The doctor of the booking, and no other: `BookingTextsTest` |
| T3 switched off or erased | `DeliverToSwitchedOffTest`, `LateRowsTest`, `DeletionNoticesTest`, races N5 and N13 |
| T4 a flood of SMS | `PotTest`, `CodesKeepGoingTest`, `ManyAskForCodesTest` |
| T5 the words of an empty pot | `EnumerationTest` |
| T6 a dangerous value held by our own limits | `CriticalAlwaysGoesTest` |
| T7 a number moved, its owner never warned | `OwnerWarnedTest` |
| T9 staff read codes in the log | `MessageLogTest` |
| T10 other people's notices | `NoticeReadTest`, `NoticeStillSeenTest`, `MessageRoutesTest` |
| T21 a foreign link in a text | `TemplateRulesTest`, `MessageTextsTest` |
| T23 the live line | `LiveNoticeTest`, `live-refused` |
| T25 the switch of an SMS that protects somebody | `SmsByNoticeTest` |
| T8, T11 to T20, T22, T24 | 15b and 15c |

## Are the tests worth something

Single rules were taken out one by one, and the tests had to turn red.

- The way out: 18 tries. Two of them were green at first (N3 and N12); the tests were made sharper and both are red now.
- The notice centre: 8 of 8 red (`wp08-scratch/w15ab-mut.log`).
- The texts: without both locks 4 of 12 races are red; with either of them all are green, so one was taken out (`C:mut1`).

## Where 15a departs from its plan

- **Missing:** the call list, see above. It belongs to the plan's decision 7 and is written into the plan as open.
- A title holds our name and no other value, because the notice centre shows the title alone to somebody who may no longer see the person.
- News whose receiver has no rule stays in the app, and the fault is reported.
- Whoever erases a login ends its messages; a message written while the erasure runs is ended before it leaves.
- One lock and not two for the publishing of a text.
- The reminders of a normal run are 500 and not 5,000.
- Accepted, written in the plan: `message_logs` has no index on the person; a notice about a consult is written in the transaction of the change.

## Not proven

- A real SMS, a real mail, a real phone; the "did it arrive?" of a company.
- Safari, Firefox, an iPhone, an Android phone. Only Chromium was used.
- The peaks on the joined code. They were not run again after 28 December.
- `BookingSampleTest` was very slow in some runs, or did not finish. The cause that was found: open savepoints in one long test, closed now in the base of the tests.

## The independent check

Somebody who built nothing here walked through a copy of a75825170 on 29 December (`H:/WORK/AZMION/wp08-scratch/VERIFY-15a.md`). **1 high, 1 medium, 8 low.** No test was run there, the findings stand on the pages, the database and the mailbox.

| Finding | Weight |
|---|---|
| 1. A doctor got no SMS and no mail about bookings: 17 of 23 messages ended as "not in the circle". The question "was this consult hidden from this login?" was answered with yes for everybody who has no right on the person, and a doctor has none | high, **repaired**: tests fe9e141e9 (seen red) and c469c34ce, code b31a03ec8 |
| 2. Nobody is told when a message that must arrive did not: no task, no line on a call list | medium, **OPEN, 15b** |
| 3. When a person is switched off, their waiting messages are not ended at once, but when they are due. Nothing wrong was sent | low, open |
| 4. A patient who moves or cancels for themself also gets the SMS that must arrive; the plan says "by us" | low, open |
| 5. "Care has ended" shows the removed caregiver the title only, not for whom | low, a decision |
| 6. The staff pages of 15a come in Bangla for staff who chose no language; the default for staff is English | low, open |
| 7. The parts of an SMS are counted after saving, not while typing | low, open |
| 8. Two refusals name a field of the program ("body", "ids.0") | low, open |
| 9. With several people on one login a booking notice does not say for whom it is | low, open |
| 10. A reminder of an hour that is made good 50 minutes before still says "in one hour"; the one of 10 minutes speaks of a waiting room that comes with WP-16 | low, open |

Not seen by the tester: a worker killed in the middle, the speed limit, the live line, a legal hold, the exact edges of the quiet hours, planned reminders. Those stand on the tests; the live line in a real browser stands on nothing yet.
