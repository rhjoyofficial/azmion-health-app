# Plan: WP-15 Notifications, reminders, support, complaints, reviews with admin approval, helplines

- Change id: 0001-health-app-build, WP-15
- Status: DRAFT, being written (24 Dec 2026). This version holds the table of promises only; the database part and the decisions follow
- Branches: `wp/15a-messages`, `wp/15b-support`, `wp/15c-reviews`, each cut from `main` after the one before is merged

## What other plans promise to WP-15, or wait for from it

Every sentence found in the plans, one row each. "Here" says where this plan answers it. Line numbers: plans 12, 13, 16 and 23 on their own branches (10e45732, 4da65ee6, 46facc91, 6f443d15), all others in this folder at f0a44c75.

| # | Who says it | What | Here |
|---|---|---|---|
| I1 | plan-12 l.55, 688 | Reminders before the consult, from `UpcomingBookings::between(from, to)` | 15a, decisions 12 to 15 |
| I2 | plan-12 l.387, 388, 688, 778 | Who "the patient's side" is, is asked at the moment of sending: `Accounts\Support\PersonSide::userIds(personId, scope)`; never `booked_by_user_id` | decisions 8, 9 |
| I3 | plan-12 l.387 | The list of booking notices is in-app only until WP-15 adds the texts for SMS and push | decision 10, table "Which notice goes where" |
| I4 | plan-12 l.688 | Events `BookingConfirmed`, `BookingMoved`, `BookingCancelled` | not needed: the reminder reads the booking itself (decision 12). WP-12's own notices get the new channels |
| I5 | plan-12 l.688, 738 | When SMS or push works, the office's call list with the mark "called" stays as a second way | kept; a message that could not be delivered puts the booking on that list (decision 7) |
| I6 | plan-12 l.757, 779 | Booking does not open to real patients before SMS or push works | launch gate of this plan |
| I7 | plan-12 l.55, 218, 688 | Public emergency page WB-11 for people without an account, fed by `Support\Actions\EmergencyHelp` and `DangerSignsNow` | 15b, decision 33 |
| I8 | plan-12 l.55 | Care calls (AD-18) | 15b, decision 23 |
| I9 | plan-13 l.38, 54, 731 | SMS, push and mail about money, from the events `CheckoutPaid`, `RefundDecided`, `RefundDone`, `MoneyNeedsYou` (ids and sums only). The receiver is the login that paid | 15a, table "Which notice goes where" |
| I10 | plan-13 l.347, 377 | "A notice on every channel" when the payout account changes and when wallet money is asked out | class `urgent`, never held by quiet hours (decision 11) |
| I11 | plan-13 l.283, 335 | A refund may carry the reason `complaint` | the complaint page links to finance's page; WP-15 moves no money (decision 27) |
| I12 | plan-16 l.14, 142, 383, 540 | The SMS "your doctor is calling": 30 seconds after a ring nobody answers, once per ring (`call_rings.sms_at`), through WP-15's sender | pot `urgent`, valid for 2 minutes (decisions 5, 6) |
| I13 | plan-16 l.58, 269, 540 | WP-15 binds `Calls\Contracts\RecordingBasis` for complaints | 15b, decision 28 |
| I14 | plan-16 l.255 | A recording is not deleted while a complaint about the visit is open | same binding (decision 28) |
| I15 | plan-16 l.409 | A notice "join soon" 10 minutes before | the same notice as our 10 minute reminder. One of the two goes: ours stays (decision 13) |
| I16 | plan-16 l.499, 643 | WP-16 sets `consults.status = 'ended'`; WP-17 closes the consult | a review needs `closed` (decision 35), so 15c works for real people only after WP-17 |
| I17 | plan-18 l.233, 674 | On `CriticalAlertEscalated(alertId, reason)`: a care-call task for operations and a notice to the medical lead | 15b, decision 24 |
| I18 | plan-18 l.234 | `Notifier::notify()` gets a `QueueName`; the queue `critical` with its own workers | used by the pot `urgent`; whoever is first builds it (Interfaces) |
| I19 | plan-18 l.240, 674, 742 | One SMS per alert, no clinical word, quiet hours do not hold it; notice centre, quiet hours, channel choices are WP-15's | decisions 10, 11, 16, 17 |
| I20 | plan-18 l.901 | FR-VLT-09 is not live before a real SMS service, WP-15 and WP-19 | launch gate |
| I21 | plan-23 l.55, 56 | Push about new videos; the notice centre shows the notices of the videos | the centre shows every notice. No push about a new video: it is advertising (decision 10) |
| I22 | plan-23 l.362, 577 | The contact page offers "I am shown in a video and do not want it", which leads staff to `/admin/videos/{video}` | 15b, decision 32 |
| I23 | plan-08 l.105, 198, 732, 798 | Offers only when `ConsentStatus::allows($personId, 'offers')`; nothing to or about a switched-off person (`SwitchedOffPeople::isOff`) | decisions 9, 10. WP-15 itself sends no offers |
| I24 | plan-07 l.240, 279, 284 | Register and remove a push address; an inbox for "my number was frozen" and "I am locked out"; `GET /admin/message-log` | decisions 17, 18, 23 |
| I25 | plan-05 l.250, 377 | No SMS, push or mail ever goes to a sample person, with a test | decision 9, `SampleNeverSentTest` |
| I26 | plan-05 l.256 | The lowest app version has two homes | decision 34 |
| I27 | plan-04 l.45, 49 | `message_logs` gets its writer; the numbers `CMP-` are made by an Action of WP-15 | decisions 1, 26 |
| I28 | plan-09 l.343 | AD-37 message templates, AD-06 notices of staff, `GET /admin/message-log` | decisions 16, 18, 19 |
| I29 | plan-10 l.481, 538, 452 | WB-11, WB-13, reviews on the doctor's page, the notice centre. Public pages stand in the `site` group; the contact page has the route name `site.contact`; its pending line leaves `SiteLinksTest` | 15b, 15c |
| I30 | plan-10 l.143, 488, 538, 649 | The two store addresses in the settings become the one source also for the apps; the page to edit `app_versions` | decision 34 |
| I31 | plan-10 l.687 | The support phone comes into the footer once the contact page exists | decision 32 |
| I32 | plan-11 l.622 | Reviews of, and complaints about, a doctor | 15b, 15c |
| I33 | build-readiness row WP-21 | The danger words and the hand-over to a person for the AI helper | reader `DangerWords` and `OpenSupportThread` (Interfaces) |
| I34 | build-readiness rows WP-27, 30, 31 | Push to the apps, ringing on iPhone, medicine alarms on the phone | what we leave ready: decisions 15, 17 |
