# Plan: WP-15 Notifications, reminders, support, complaints, reviews with admin approval, helplines

- Change id: 0001-health-app-build, WP-15 (reads build-readiness.md; requirements.md FR-NTF-01 to 08, FR-BKG-06, FR-DPT-09, BR-09, BR-10, BR-12, CR-16 to CR-20, CR-28, CR-36; spec/01 to spec/08; plan-WP-04, 05, 07 to 11, 18; plan-WP-12, 13, 16, 23 on their own branches; the repo CLAUDE.md; the code at f0a44c75)
- Status: DRAFT (24 Dec 2026). The guards were tried on a database of their own (`H:/WORK/AZMION/wp08-scratch/p15/`). Not reviewed yet. Next: a review in a fresh context, then Joy's answers to the three questions, then "accept plan"
- Branches: `wp/15a-messages`, `wp/15b-support`, `wp/15c-reviews`, each cut from `main` after the one before is merged. 15a needs WP-12a on `main`; 15c is only of use to real people after WP-17
- Size: build-readiness says M. Measured here it is **L**, so **three pull requests**:
  - **15a, what we send:** one way out for SMS, push and mail, each thing once, limits, quiet hours, reminders, the notice centre, message texts, message log, the end of old rows
  - **15b, what people tell us:** support chat, call-back, care calls, complaints, the public contact page, the public emergency page
  - **15c, reviews:** stars and words after a consult, approval, what is shown
- Code paths are under `apps/server` unless they say otherwise. "l." is a line number at f0a44c75. A migration is named by its number (001010 = `2026_12_13_001010`)

## What you get at the end (plain words)

Your three questions stand near the end, each with a default. Under them stands what we settled without asking.

**Reminders.** Before a consult the patient is reminded: a day before, an hour before, ten minutes before (your settings). If the consult was moved, the reminder follows the new time. If it was cancelled, there is none. The reminder asks the booking itself at the last moment, so it cannot be out of date.

**Each message once.** If a computer of ours stops in the middle, nobody gets the same SMS twice. We would rather lose one reminder than ring a phone all night. Only the two messages where silence is worse than a double one ("your doctor is calling", "an important message is waiting") may be tried a second time.

**Nothing about illness on a lock screen.** In many families one phone belongs to everybody. So an SMS, a push message and the subject of a mail never say an illness, a medicine, a test, a kind of doctor, a doctor's name, or whose consult it is. They say the time and "open the app". The details are inside, behind the login.

**A limit on what SMS can cost.** You set how many SMS parts may go out in a day. Codes for signing in have their own share, so a flood of reminders can never lock people out, and somebody who asks for codes all day can never use up the reminders. When a share is empty, staff are told.

**Bangla SMS cost more.** One SMS part holds 160 plain English letters, but only 70 letters as soon as there is one Bangla letter in it. A longer text is cut into parts of 153 or 67, and each part is paid. The page where texts are edited shows the number of parts while you type.

**No SMS service is chosen yet.** Everything is built against a practice service that behaves like a real one: it accepts, it refuses, it answers late, it says "arrived" or "not arrived". When you choose a real one, one class and one contract are added. Until then no SMS reaches any phone.

**The notice centre.** Everybody (patients, doctors, staff) has one page with their notices, newest first, with a number on the bell. A push message can come to a browser when the person allows it. On iPhone that works only when the website was added to the home screen. The apps come later and use the same rules.

**Support.** A signed-in person can write to us or ask for a call. Above the text field it says, always: this is not an emergency service, call 999. If the text holds a danger word ("chest pain", in Bangla or English), the red emergency block appears at once, also at night when nobody of ours is there, and staff get an alarm. Pictures cannot be sent in this chat; papers belong in the health records.

**Complaints.** A complaint gets a number and a date by which we must answer. The person sees every step. A doctor who is complained about is asked for their side, but never told who complained. If the person is not satisfied, they can open it again. Nothing in the history can be changed or deleted by hand. The regulator asks for this (BMDC guideline 7.5).

**Contact page.** Somebody without an account can write too: a question, a complaint, "I am shown in a video and do not want that".

**Emergency page.** Open to everybody, no login: 999, the helplines, the hospitals of the area you pick.

**Reviews.** Stars and a few words, only after a consult that really took place, one per consult. Nothing appears before one of your people approved it. They can approve, approve only the stars, or refuse with a reason. They cannot change words. Today your switch "show ratings" is off, so nothing is public at all. When you turn it on, a doctor with fewer than 5 reviews shows none.

**Said plainly, what still waits.** Medicine reminders need the prescription (WP-17) and the phone app; here stands only the clock they will use. Ringing on a phone comes with the apps. Offers and advertising are not part of this package, and it sends none.

## Requirements and layers

- **15a builds:** FR-NTF-02 (web), FR-NTF-03, FR-BKG-06, the server half of FR-NTF-01, the clock of FR-RX-10
- **15b builds:** FR-NTF-04, 05, 07, 08 (web), the operations half of FR-DPT-09
- **15c builds:** FR-NTF-06, the reviews of FR-DOC-07
- **Screens:** 15a: WB-28, DC-29, AD-06, AD-37, AD-61 in its real form. 15b: AD-18, AD-19, WB-11, WB-13, on the web also what PA-101 and PA-102 show. 15c: AD-20, on the web what PA-51, PA-52 and DA-50 show, the reviews of WB-05
- **Flows:** FL-20, FL-21, FL-22, the reminder steps of FL-05, the last steps of FL-25 and FL-44
- **Layers:** 7 migrations, module `Support` (Actions, jobs, policies, routes), Core `Notify`, two outside services behind contracts (SMS, browser push), web, console, admin and API controllers, sample data, tests

### Not in WP-15, and who builds it

| What | Owner |
|---|---|
| A real SMS service: contract, sender name, the class that talks to it, its delivery reports | after Joy's choice (K6), a small package of its own; the door is here |
| Push to the apps, the ring on a locked phone, medicine alarms on the phone itself | WP-27, WP-30, WP-31 |
| When a medicine is due (times from the prescription) | WP-17. It fills `scheduled_notifications` and gives us one small class (decision 15) |
| The doctor's emergency button that makes the care call | WP-19. It calls `OpenSupportTask` |
| Incidents, their own pages, the monthly numbers | WP-24. "Hand over to incident" sends an event |
| The jobs that end complaints, support and reviews after 5 years, and the backup of all this | WP-25. The door for it is built here (decision 40) |
| Offers by message | nobody yet. Whoever builds it asks `ConsentStatus::allows($personId, 'offers')` first (BR-09) |
| The AI helper in the chat | WP-21. It uses our danger words and hands over to our support chat |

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

## What stands today (read in the code)

**What works and stays**

- **One call for a notice:** `Core/Notify/Notifier.php` l.47. It writes the words first, for every channel (l.60), then in one transaction the row and one job per channel, sent after commit (l.89). The words are fixed at that moment, so a text that an editor changes a second later does not change a message on its way
- **Texts** have versions; a published one cannot be changed (`2026_12_10_000800` l.52 to 80). A placeholder without a value is refused (`TemplateRenderer`)
- **Nothing goes to a switched-off person** except what guards the account: `DeliverNotification.php` l.81 to 97, asked when it is sent, not when it is written
- **Sample people never get a real SMS:** `SampleSafeSmsSender` in `Core/Notify/Sms/SmsBinding.php` l.35. Outside a developer PC there is no sender at all; the call throws `SmsUnavailable`
- **Tables** for complaints, support, tasks, reviews (001010), helplines, hospitals, danger signs (001020), planned notices and the message log (001000). The editor for helplines and hospitals is there (WP-09). No Action, no page and no reader for the public
- **Append-only:** the history of a complaint and the messages of a chat refuse every change (001010 l.150 to 168)

**What is wrong or missing. Each is repaired here, each with a test that is red first**

| # | Found | Where | Repair |
|---|---|---|---|
| F1 | Push and SMS of a notice are written to the log file and reported as **"sent"**, on every server, also where nothing can go out | `Notify/Channels/LogChannel.php` l.24 to 59 | decision 1; a message that did not leave says so |
| F2 | There are two ways for an SMS: the Notifier (F1) and `SmsSender` called directly from 9 files. Only the second writes `message_logs` | `SecurityNotices.php` l.79, `StaffTexts.php` l.58 and seven more | decision 1: one way |
| F3 | A worker that dies between sending and writing it down **sends again**. The class says so itself | `DeliverNotification.php` l.21, 47 to 71 | decision 2 |
| F4 | The row stays locked, and a database connection busy, while the outside service is asked | same, l.49 | decision 2 |
| F5 | The same event told twice makes two notices | `Notifier.php` has no key | decision 3 |
| F6 | Of two parents only one can have a reminder for the same thing at the same time | 001000 l.62: the UNIQUE leaves out `user_id` | 015010 |
| F7 | SMS leave inside the web request; a slow service would make our pages slow | `afterCommit` closures in the files of F2 | decision 1 |
| F8 | Nobody asks about quiet hours, though the setting exists | `Notifier.php` l.30 says "the caller decides"; no caller does | decision 11 |
| F9 | Nothing ends old rows: `message_logs` (30 days by the setting), `notifications` (365), planned notices (30). `core:partitions` only makes months | `routes/console.php` l.40; `Core/Database/Partitions.php` | decision 40 |
| F10 | A complaint or a chat with a history can **never** be deleted, not even after its years: the delete meets the append-only guard of the history | 001010 l.150 to 168 | 015020, 015025 |
| F11 | A complaint can be closed without an answer, can jump over every step, its text can be changed, and its own author can be the handler | 001010: only two CHECKs | 015025 |
| F12 | Stars for a consult that never took place are accepted | 001010 l.113 to 138 | 015030 |
| F13 | The words of a review stand in plain text in the table while they wait, and nobody has looked at them yet | `reviews.comment` | 015030 |
| F14 | A task needs a person, but somebody who is locked out may have none; the same alert told twice makes two tasks | `support_tasks` | 015020 |
| F15 | One push address can stand on two logins: the phone of the mother, later used by the son, would show her messages to him | `device_sessions.push_token_enc`, no route yet | 015015 |

**From other branches, read there:** the website with `SiteLinks::CONTACT_ROUTE = 'site.contact'` and its waiting list (`origin/wp/12-r4-join`, `tests/Feature/Web/SiteLinksTest.php` l.21); `/api/v1/meta/app-config` reads the store addresses from `app_versions.store_url` (`AppConfigController`); the redrawing of uploaded pictures (`origin/wp/18a-upload`, `Vault/Support/RedrawFunnel.php`). WP-12, WP-13, WP-16 and WP-23 are plans, not code.

## Database first

### What is added (7 migrations, dated so that they sort after WP-12 and WP-13)

The full draft that was tried stands in `H:/WORK/AZMION/wp08-scratch/p15/repair.sql`, the way back in `down.sql`. All times are `timestamptz(6)`.

**015000, `message_logs` becomes the one way out (15a).**

- NEW columns: `pot` (`code`, `urgent`, `normal`), `user_id`, `person_id`, `access_scope`, `notification_id` + `notification_at` (no FK, `notifications` is partitioned), `template_version`, `parts`, `attempts`, `due_at`, `valid_until`, `claimed_at`, `sent_at`, `delivered_at`, `reason`
- Channel `push`; services `practice`, `web_push`, `fcm`, `apns`; each fits only its channel
- States: `queued`, `waiting` (needs `due_at`), `sending` (needs `claimed_at`), `logged`, `sent`, `delivered` (with its time), `failed` and `skipped` (with a reason), `unknown`
- `to_hash`, `to_masked` may be empty while a row waits (the number is read when it leaves, so a number changed in between is the right one), and always for push: such a row names the login and goes to all its live devices; `body_enc` may be empty (codes, erased people)
- NEW trigger `message_logs_guard`: states move only as decision 2 says; receiver, channel, key and pot never change; address and text are fixed once the row was taken; `unknown` goes back to `queued` only for `urgent` and only once

**015005, `notice_keys` and `sms_day_pots` (15a).** `notice_keys (key PK, created_at, keep_until)`: one row per thing that may happen once. `sms_day_pots (day, pot) PK, parts, messages, refused, told_at`.

**015010, planned notices (15a).** The UNIQUE of `scheduled_notifications` takes `user_id` in; NEW `person_id` (FK, CASCADE).

**015015, push addresses and choices (15a).** `device_sessions`: `push_kind`, `push_token_hash` (32 bytes), `push_token_at`; set together or not at all; none on a device that was signed out; `web_push` only on the web row; UNIQUE (`push_token_hash`). NEW `notification_choices (user_id, topic, channel) PK, wanted`. The call address `voip_token_enc` stays as it is; WP-30 adds its hash the same way.

**015020, support (15b).**

- `support_threads`: `urgent_at`, `urgent_seen_at/_by`, `last_message_at`, `last_side`, `first_reply_at`; one open thread per login and kind
- `support_tasks`: three more kinds (`critical_alert`, `locked_out`, `undelivered`); `person_id` may be empty only for `locked_out`; `source_type`, `source_id` with UNIQUE (`kind`, `source_type`, `source_id`); `done_at`, `done_by`; no end without a word about what happened
- NEW `contact_messages`: topic, name, phone or mail (one is needed), words (all encrypted), phone as a hash, `video_id`, state, `urgent_at`, `due_at`, handler, outcome
- The append-only guard of `support_messages` and `complaint_events` is replaced by `support_history_guard()`: UPDATE is refused always; DELETE only behind the door `dorodi.support_retention`. The threads and complaints themselves get `support_parent_delete_guard()`: door open and ended more than a year ago
- `app_versions.store_url` goes

**015025, complaints (15b).** `complaint_number_seq`; `about_doctor_id`, `about_user_id`, `clinical`, `resolved_at`, `reopened_count`, `late_told_at`; topic `staff_conduct`; an answer is needed to end; the handler is neither the author nor the one it is about. `complaints_guard` (what was filed never changes; the steps). `complaints_trace_check`, asked at commit: the newest line of the history names the state. NEW `complaint_statements`: one question, one answer, then frozen.

**015030, reviews (15c).** `doctor_id` (filled by the guard from the consult), `comment_enc` (what was written), `comment` holds only published words, state `withdrawn`, six reasons for a refusal, stars needed from the patient's side. `reviews_guard`: the consult is closed, began, ended and was completed; a new one waits; only the doctor of the consult writes the doctor's side; nobody rates themselves, also not with a second login on the same number; stars, words and author never change; a person decides, never the doctor it is about. Words that stand in `comment` today are moved into `comment_enc` by the migration, encrypted in PHP, 500 at a time.

### Every real query and its index

| # | Question | Index |
|---|---|---|
| Q1 | What must go out now, what hangs? (every minute) | NEW `message_logs_open_index (due_at, created_at)` where the state is open: it holds only the few open rows |
| Q2 | Which message does this delivery report mean? | NEW `message_logs_provider_ref_index (provider, provider_ref)` |
| Q3 | What was sent to this number? | `message_logs_to_hash_created_index`, exists |
| Q4 | The messages of one notice; of one login (switch-off, limit per hour) | NEW `message_logs_notification_index`, `message_logs_user_index (user_id, created_at DESC)` |
| Q5 | Did this happen already? | primary key of `notice_keys` |
| Q6 | Which bookings start in this minute? | WP-12's index on the start of confirmed bookings; `BookingRemindersTest` reads the plan of the query |
| Q7 | Which planned notices are due? | `scheduled_notifications_pending_fire_index`, exists |
| Q8 | My notices, newest first; how many unread | `notifications_user_created_index`, `notifications_unread_index`, exist |
| Q9 | Support inbox: alarms first, then the oldest without an answer | NEW `support_threads_urgent_index`; `(status, created_at)`, exists |
| Q10 | My open thread | NEW UNIQUE `support_threads_one_open_unique (user_id, kind)` |
| Q11 | Tasks by time; complaints by date | `(status, due_at)` on both, exist |
| Q12 | Complaints about this doctor (admin) | NEW `complaints_about_doctor_index` |
| Q13 | Is there an open complaint about this consult? (recordings) | `complaints_consult_id_index`, exists |
| Q14 | Published reviews of a doctor; the average for one page of doctors | NEW `reviews_doctor_public_index (doctor_id, moderated_at DESC, id) INCLUDE (rating)`, only published ones of patients |
| Q15 | Reviews that wait | `reviews_pending_index`, exists |
| Q16 | Contact messages by time; how many from this phone today | NEW `(status, due_at)`; `(phone_hash, created_at DESC)` |

### Tried on a real database

Tried on 24 Dec on `dorodi_test_p15` (PostgreSQL 18.7, all 102 migrations of f0a44c75), with real rows and real commits: `guards.php`, answers in `trial2.txt`, both in `H:/WORK/AZMION/wp08-scratch/p15`. The database was dropped afterwards.

- **As built today, 17 tries.** 11 were accepted, and among them are the holes this plan closes: one phone address on two logins; a complaint that changes its state without a line, ends without an answer, gets new words, or is handled by the person who filed it; two open chats of one person; stars for a consult that never took place. Refused today, but wrongly: the second parent's reminder, and the end of a six-year-old complaint through the retention job.
- **With the draft, 57 tries, all as expected:** 19 accepted, 35 refused with the message of the right rule, 3 races.
- **The three races, on two connections at READ COMMITTED:** two workers take one message (one gets it, the other waits and gets nothing); one event told twice (one key); two messages of two parts with room for one (one goes). The other races of this plan, and REPEATABLE READ, were not tried. They are tests of the build.
- **Up, down, up again** gives the same shape each time. This was tried on tables without rows. Two things are not in the draft and were not tried: `app_versions.store_url` going away, and the PHP step that moves the words of old reviews.
- **Indexes, with 150,000 messages:** "what is open" and "which message does this report mean" both use their index, each under 0.1 ms. The indexes for chats, complaints and reviews were not tried with many rows.

**What the 28 SMS texts of today cost** (the published ones, filled with sample values): in Bangla 13 fit into one part, 8 need two, 7 need three. In English 22 need one, 6 need two. The long ones are about safety: phone number changes, the staff invitation, the reset of the second step. They are rare, but 15a shortens the seven texts of three parts where nothing important is lost.

### The way back

| Migration | `up()` checks first | `down()` |
|---|---|---|
| 015000 | nothing; old `failed` rows without a reason stay (the CHECK is `NOT VALID`) | stops while there are push rows, new services, new states or rows without a number or text |
| 015005 | nothing | drops both tables; they hold no words and no money |
| 015010 | nothing: the new rule is wider | stops when two logins have the same reminder |
| 015015 | nothing; no address is stored today (no route exists) | addresses and choices are lost; people press "tell me" again |
| 015020 | two open threads of one login: stops with the ids | stops while there are contact messages, new kinds of tasks, tasks without a person |
| 015025 | a complaint handled by its own author: stops with the ids | stops while there are statements or `staff_conduct` |
| 015030 | reviews of consults that are not closed: stops with the ids (sample rows are made again) | stops while there are kept words or withdrawn reviews |

### What breaks as we grow

Start: 100 consults a day (spec/02 section 19). About 0.5 million notices and, with push, about 0.8 million messages a year.

| | 10 times | 100 times |
|---|---|---|
| `message_logs`, kept 30 days | about 0.7 million rows: nothing | about 7 million rows in at most 2 to 3 months of partitions: the open index stays small, the nightly end takes 230,000 rows, in batches, some minutes |
| `notifications`, 365 days | 5 million: nothing | 50 million; the unread number reads up to 13 months of a small index for each page: keep it in the cache and clear it when a notice comes or is read |
| Reminders at the full hour | some hundred in one minute: nothing | consults start at full and half hours, so thousands in the same minute. **First thing that hurts: the speed the SMS service allows.** The queue `messages` stands alone, `urgent` and codes do not wait behind it. Then: more workers, and the hour reminder sent over the 5 minutes before its mark |
| `sms_day_pots`: one row that every SMS writes | nothing | some 20 writes a second on one row, each under a millisecond: fine. Above that: 8 rows per pot and their sum |
| Support by people | 10 times the chats need people, not code | the AI helper (WP-21) answers first, a person second |
| Average of reviews | nothing | 1,000 reviews of one doctor are one short index read; kept 10 minutes. Above that a small table with the sums |
| Cost of SMS | about 2,000 a day | about 20,000 a day: the pots must be raised on purpose, which is the moment to talk about the price |

## Decisions

### One way out (15a)

1. **Every SMS, push message and mail is first a row in `message_logs`, then it is sent.** The row is the order, the state and the proof in one. The Notifier writes the notice and its rows in one transaction; a job is told after the commit. If that job is lost (the server stops between the two), `messages:run` finds the row within a minute. The word "sent" is written only when a service took the message.
   - The nine files that call `SmsSender` themselves (F2) change to `Outbox::sms(...)`: a row, a job, no waiting in the web request.
   - **Two callers keep "send now and tell me":** the sign-in code (`DeliverCode`, already a job) and the last notice before an account is deleted (`DeletionNotices::lastNotice`), because there the next step depends on the answer. They use `Outbox::smsNow()`. Only the answer "sent" counts as handed over; "unknown" does not. It writes the same row.
   - `LogChannel` becomes the practice channel: allowed only in `local` and `testing`. Elsewhere, without a real service, the row ends as `skipped` with the reason `no_service`. Never "sent".
2. **Sent once: take, send, write.** Three steps, and no database lock while the service is asked:
   - *Take:* `UPDATE message_logs SET status = 'sending' ... WHERE id = ? AND status IN ('queued','waiting')`, with all the questions of decisions 5 to 11 in the same short transaction. One worker wins; the other gets no row.
   - *Send:* a push message goes to every live device of the login, and counts as sent when one service took it. At most 5 seconds to connect, 15 in all; the job may run 40 seconds, the queue waits 90. The number of our row goes along as our reference, so the service can recognise a second try, if it knows how.
   - *Write:* a clear "no" (wrong number, no credit, no connection made) is tried again after 30 seconds, 2 and 10 minutes, or ends as `failed`. **Silence after we sent it is `unknown`:** time over, connection broken, answer unreadable, error 5xx.
   - A worker that dies leaves `sending`. After 2 minutes the minute job asks the service by our reference, if the service can answer that. Else the row becomes `unknown`.
   - **`unknown` is not sent again.** One exception, held by the database: the pot `urgent`, once. A second "your doctor is calling" harms nobody; a missing one does.
3. **The same event told twice makes one notice.** NEW table `notice_keys`: who sends names a key (`booking.confirmed:{booking}:{start}:{login}`). It is written in the same transaction as the notice; if it is there already, nothing happens. `Notifier::notify()` gets an optional `$once`. For reminders and everything that comes from an event it is a must; a test reads the listeners.
4. **The door for an SMS service.** Contract `Core\Notify\Sms\SmsGateway`: `send(SmsMessage $m): SmsAnswer` (accepted with a number, refused with a word, unknown), `ask(string $ourReference): ?SmsAnswer`, `name()`. `SmsSender` stays the only class that uses it.
   - `SMS_GATEWAY=off` (default), `practice`, later the name of a real one. `practice` works only in `local` and `testing` with sample mode on; elsewhere the application refuses to start with it. The guard for sample numbers stays in front of all of them.
   - The practice service has numbers with a meaning: always arrives, never arrives, refuses, answers after 20 seconds, takes it and then breaks the line, reports twice, reports before it answered.
   - **Delivery reports.** `RecordSmsReport` takes (service, its number, word). It only changes `sent` or `unknown` to `delivered` or `failed`. It starts nothing, so a forged report can do little. The web address for it is not opened before a real service exists, because each one signs differently. A report can be faster than the answer to our own call: when its number is not known yet, the job looks again after 30 seconds, three times. After that it is counted and dropped.
5. **How long a text is.** `SmsLength` counts as the standard does: all letters in the GSM alphabet: 160 in one part, else 153 per part (`^ { } [ ] ~ \ | €` count two and are never cut in half). One letter outside it, so any Bangla letter, and the whole text counts as 70, else 67 per part, in UTF-16 units: an emoji counts two. The number of parts is stored in the row, counted before sending; if the service reports another number, that one is stored.
   - Every published text of the pot `normal` must fit into **one** part with the longest values it can get. The editor shows letters left and parts while typing; publishing a longer one needs a tick "this costs N parts". A test holds our own texts to it.
   - There are Bangla tables that pack 7 bit letters into an SMS (3GPP 23.038, Release 9). We do not count on them: whether phones and local services support them is not known.
6. **Three pots, each with its own ceiling per day.** `sms.daily_parts` = codes 3,000, urgent 500, normal 2,000 parts (Dhaka day). One UPDATE with the ceiling in its WHERE takes the parts, so two workers cannot pass it together. One pot never takes from another: a reminder that loops cannot lock people out; an attack on the code page cannot silence "your doctor is calling".
   - Full: `normal` and `urgent` end as `skipped`, reason `day_limit`; the push message and the notice in the app still go. A code answers the page "please try later", as without a service today. Staff are told once a day per pot, at 80 % and at the end.
   - **Per login:** at most 5 SMS in an hour and 12 in a day (`sms.per_person`), `normal` and `urgent` together. Codes have their own limits already (`rate_limits.otp_send`). A notice loop therefore stops after five, whatever the reason. Two workers at the same moment can make it six; that is accepted, the pot is exact.
   - The price is a setting in whole taka per 1,000 parts (`sms.price_per_1000_parts_taka`), because one part costs less than a taka. It is only used to show staff what the day and the month cost.
7. **A message that could not be delivered is not forgotten.** For the notices marked "must arrive" in the table below (moved, cancelled by us, doctor cannot come, critical alert), `skipped`, `failed` and `unknown` open a task `undelivered` in the support inbox, one per notice. For a booking the office's call list of WP-12 shows it as well.
   - `valid_until`: a message that is too late is not sent (`skipped`, `too_late`). A reminder ends at the start of the consult, "your doctor is calling" after 2 minutes.

### Who gets it, and what it says (15a)

8. **Who is asked at the moment of writing, never remembered.** For a person: `PersonSide::userIds($personId, $scope)` of WP-12 with the scope of the thing (`bookings`, `payments`, `vault_all`: `Accounts/Support/Scope.php`). It gives the own login, else the managers of the family, and the caregivers who hold that scope now. So a child that got its own login at 16 gets its own messages, and the parents get none.
   - Money goes to the login that paid, nobody else (plan-13).
   - In the app and by push: all of them. **By SMS: one login only:** the one who booked, if they are still on that list, else the first manager. Two parents would cost twice. Exception: "must arrive" goes to all.
9. **Asked once more when it leaves.** In the taking step of decision 2, for the login and the person of the row: is the login closed or erased, is the person switched off (`SwitchedOffPeople`), **does this login still have the right** (`PersonAccess::basis()`, through the Core contract `MayStillHear`), is it sample data, is the reason still true (decision 13). Any "no" ends the row as `skipped` with a word.
   - Exceptions as built today: `security.` always goes; `accounts.` about a child goes to its parents.
   - `basis()` and not `allows()`: `allows()` writes the trail of the request and throws for a second person (its own comment), and one job run serves many people.
   - What stays: between this question and the service lie some seconds. Said openly, not solved.
   - When an account is switched off or erased, `EndMessagesOf` sets its open rows to `skipped` in the same transaction. At an erasure the rows without a number are deleted; in the others the text and the login are emptied, and the masked number stays until its 30 days are over, as plan-08 decided.
10. **What a text may say.** SMS, push and the subject and body of a mail use only these values: brand, date, time, minutes, a code, a link, a number of ours (`CMP-...`), a sum of money (mail and push only). **Not allowed there:** the doctor's name (a name leads to the speciality in one search), the speciality, the patient's name (it tells a shared phone whose consult it is), a medicine, a test, the title of a paper, words of a complaint or a chat.
    - The list stands in code per channel (`NoticeRules`), and publishing a text with another value is refused with the reason. In addition the editor refuses fixed words: every speciality name in both languages, every generic medicine name of our list, and a list of words such as "test", "result", "pregnan". It cannot know every word; a person reads it as well (decision 19).
    - `notifications.lock_screen_detail`: `generic` (default) sends "You have a new message"; `title_only` sends the title, which follows the same rules.
    - Links lead to the page behind the login (`OutboundUrl`), never with a token, except the freeze link of WP-07.
    - **No offers.** WP-15 has no key for advertising. A test fails when a key begins with `offer.` and its sender does not ask `ConsentStatus::allows()`.

**Which notice goes where** (`NoticeRules`; the first three columns are the default of Question 1):

| Notice | In app | Push | SMS | Mail | Pot | Quiet hours hold it |
|---|---|---|---|---|---|---|
| Sign-in code | | | yes | | code | no |
| PIN, number, device, payout account changed | yes | yes | yes | yes | urgent | no |
| Your doctor is calling | yes | yes | after 30 s | | urgent | no |
| Critical value: a message is waiting | yes | yes | yes, must arrive | | urgent | no |
| Consult confirmed | yes | yes | yes | | normal | no, they have just done it |
| Moved, cancelled by us, doctor cannot come | yes | yes | yes, must arrive | | normal | no, if the consult is before 12:00 of the next day |
| Reminder a day before | yes | yes | | | normal | yes |
| Reminder an hour before | yes | yes | yes | | normal | no, they chose the hour |
| Reminder 10 minutes before | yes | yes | | | normal | no |
| Money: paid, decided, given back, needs you | yes | yes | | | normal | yes |
| Answer from support, a step in a complaint | yes | yes | | | normal | yes |
| "How was your consult?" | yes | yes | | | normal | yes |
| Doctors: new booking, moved, cancelled, shift | yes | yes | only if it starts within 24 hours | yes | normal | yes, except the 24 hours |
| Staff: alarms (danger word, pot empty, critical alert) | yes | yes | | yes | urgent | no |

11. **Quiet hours, 23:00 to 07:00 in Dhaka** (`notifications.quiet_hours`), decided when the message leaves, not when it is written. Held means `waiting` until the end of the quiet time; if `valid_until` is before that, it does not go. The notice in the app is there at once. All times are Asia/Dhaka, dates DD/MM/YYYY, digits Latin (BR-12). Dhaka has no summer time today; the code uses the time zone's name, not "+6".

### Reminders (15a)

12. **A booking's reminder is not planned ahead. It is read from the booking.** Every minute, for each mark of `reminders.before_consult_minutes` (1440, 60, 10), one small question: which confirmed bookings start in exactly that window (`UpcomingBookings::between`)? Then `notice_keys` says whether this one had it. **Why:** a planned reminder has to be found and changed by every action that moves, cancels or passes on a booking, and the one forgotten action rings at the wrong time. Here there is nothing to forget.
    - Key: booking + **start time** + mark + login. Moved to another time: a new key, so a new reminder. Passed to another doctor at the same time: no second one.
    - The window looks back 15 minutes (5 for the last mark), so a scheduler that stood still catches up; later than that a wrong "in one hour" would go out.
    - A booking made after the mark gets no reminder for that mark: somebody who books at 16:50 for 17:30 gets the one of 17:20 only.
    - Instant consults ("a doctor now") get none.
13. **Still true when it leaves?** `valid_until` is the start time the text was written for. Before sending, the booking is read again: not confirmed any more, or another start: `skipped`, `not_true_any_more`. **"Join soon" of plan-16 and our ten minutes are the same notice.** Ours stays, with the link to the waiting room; WP-16 sends none.
14. **Cancelled in the last 6 hours, no money back (CR-36):** the reminder a day before says so in one neutral line inside the app, so nobody can say they did not know.
15. **The clock for everything else** (medicines, snooze): `reminders:run`, every minute, takes due rows of `scheduled_notifications` in batches of 500 with `FOR UPDATE SKIP LOCKED`, asks the owner of the thing through the contract `ReminderSource::stillWanted(refId, userId)`, and hands them to the Notifier. Snooze makes a new row after `reminders.snooze_minutes`, at most 10 times. Who set the time of a medicine reminder wants it at night too: quiet hours do not hold it. WP-17 brings the first real source; here a test source stands in its place. **On the phone the app rings by itself from its own list** (spec/04 FL-16); the server's push is the second way, so a phone without network still rings.

### Centre, push, texts, log (15a)

16. **One notice centre, one component,** for patients (`/app/notices`), doctors (`/console/notices`) and staff (`/admin/notices`). Newest first, cursor, 20 a page; unread number; open marks it read; "all read". A notice about a person the reader may no longer see shows only its title. The page updates by a small event on `private-users.{id}` (`notification.created`: id, type, title key, no text); without the live line it asks every 60 seconds.
    - **Choices** (`notification_choices`): four topics (reminders, bookings, money, reviews) by SMS, push and mail, on or off. Security, "your doctor is calling", "must arrive" and critical values cannot be switched off; the page says so.
17. **Push.** What is built now: the address book, the door `PushGateway`, a practice service, and **push to browsers**. What waits: Firebase for the apps (K2, WP-30), Apple's call push (Apple account, WP-30).
    - **Address book:** `device_sessions` has the column already; NEW beside it: the kind, a keyed hash, the time. **One address belongs to one live login:** registering takes it away from the login that had it before, in the same transaction, and a UNIQUE holds it. Sign out, "remove device", PIN reset and erasure empty it (`DeviceSessionRevoker` l.60 does this today).
    - **Browser push** with the open standard (RFC 8030, 8291, 8292): no contract, no account, no money. Library `minishlink/web-push`, PHP 8.3 or newer, MIT. The text is encrypted for the browser; Google, Mozilla or Apple carry it and cannot read it, but they learn that a message went to this browser at this time. The page asks for permission only after a tap on "Tell me on this device". On iPhone and iPad it works from version 16.4 and only for a website on the home screen; the page says so instead of failing.
    - Life of a push message: until `valid_until`, at most a day. The library's own default is four weeks: a reminder from last month must not appear when a phone is switched on. An answer 404 or 410 removes the address.
    - The service worker shows only what came in the message, and stores nothing. It handles push and nothing else, no offline pages.
    - **For WP-30, checked today:** in Firebase's current interface the field `token` is marked as deprecated, `fid` (installation id) takes its place. Our column holds either; the API says `address`, not `token`.
18. **Message log** (`/admin/message-log`, OPS and ADM, own permission): time, channel, text key, masked number, state, parts, reason. Search by a full number (it becomes a hash; the search is written to the audit log). **The text is not shown** outside sample mode, and a code is never stored outside sample mode at all: the row says "code". The developer page `/dev/messages` (AD-61) stays as it is.
19. **Texts (AD-37).** A content editor writes; **an admin publishes** (settings table of spec/08; the permission table lets both do everything today). NEW permission `support.templates.publish`. A preview shows both languages, the lock screen and the number of SMS parts. The rules of decision 10 are checked when saving a draft and again when publishing. Texts of `otp.` and `security.` must keep all their values. "Back to the old text" publishes the old version as a new one.
20. **Mail** for doctors and staff only; patients get mail only if they gave an address and the table says so. Plain text. Real mail needs an account at a mail service, which nobody has chosen: outside the developer PC it ends as `no_service`, like SMS.

### Support (15b)

21. **Chat.** One open thread per login; a new message after "closed" opens a new one. Operations and admins see all threads (as the permission table says), nobody else does. The page shows the name, the thread, the masked number with "show" (audited), and **no way into the health records**: support staff have no right there (RL-11). Every opening writes an access log row, because people write about their illness whether we want it or not.
    - **No files in the chat, from either side.** A photo sent here would be a health paper outside the vault, seen by people who may not see vault papers. The page offers two ways instead: "add it to my health records" and "share it with my doctor". For a problem with a payment the number of the payment is enough. The API refuses a file; `file_id` stays unused. If files are wanted later they go through the vault's redrawing (`RedrawFunnel`), nothing else.
    - What staff write is read by a person outside: staff cannot send links except from a fixed list of our pages.
    - Closed by itself 7 days after our last answer (`support.auto_close_days`).
22. **Danger words, day and night.** Each message (chat, call-back note, complaint, contact page) is compared with the danger phrases that the medical lead has published (`danger_signs.ai_trigger_phrases_bn`, `_en`; NFC, small letters, without joiners). A hit never blocks the message. In the same answer the page shows the red emergency block with 999, the helplines and "nearest hospitals"; the thread gets `urgent_at` and stands on top; the alarm goes to operations on every channel they have, quiet hours or not. Not seen after 15 minutes: to the admins too.
    - **At night nobody of ours reads this** (Question 2). So the page says it before the first letter is typed: "We are not an emergency service. In danger call 999. We read messages from 09:00 to 21:00." The same line stands on the call-back form, the complaint form, the contact page and in every first answer.
    - A word list misses things ("he does not wake up" in a dialect). That is why the line is always there and the button 999 is on every page, not only after a hit.
    - If no list is published, nothing is compared; the health page turns red. A test writes all phrases of the sample list, in Bangla and in Bangla typed with English letters.
23. **One work list for operations** (`support_tasks`, AD-18): care calls after a doctor's emergency action, call-backs, refund questions, critical alerts, undelivered messages, people who are locked out. `OpenSupportTask` with a source (`type`, `id`): the same source twice gives one task. Each has a time by which it is due; done or "not reached" needs a word about what happened; "not reached" makes the next try after 30 minutes, three times, then an admin sees it.
    - **Call-back:** a thread of the kind `call_back` with its task (the thread is the source). The person picks a time inside our hours, today or the next two days. The call shows our number only when `brand.support_phone` is set.
    - Somebody who is locked out has no login to write from: they use the contact page. Staff never unlock an account because of a call; they lead to the ways of WP-07 and WP-08.
24. **Critical alert (plan-18):** our listener on `CriticalAlertEscalated` opens a task (due in 15 minutes) and tells operations and the medical lead. The task shows no value and no name of the value: "please call", the name, the number. The clinical part is seen by the duty doctor only.
25. **Kept for 5 years** (`retention.support.years`) after the end, then removed (decision 40).

### Complaints (15b)

26. **Filing.** Signed in: topic, words, if wanted one of the own consults, bookings or payments. The number `CMP-2026-000012` comes from a sequence. The answer is due after `complaints.resolve_days` (7), end of that day in Dhaka, written on the complaint, so a later change of the setting does not move it. First answer within `support.first_reply_hours` (24). Everybody may file who may use the app, doctors too. At most 5 a day per login.
27. **States.** The database has six, people see three: "received" (`open`), "in review" (`acknowledged`, `investigating`, `escalated`), "closed" with our answer (`resolved`, `closed`). `resolved`: our answer is out; the person says "good" or "not solved", or 14 days pass (`complaints.reopen_days`), then it is `closed`. Reopening goes back to `investigating`, with a new date; the third time an admin has to take it.
    - **Every step has its line in the history, or the database refuses the commit** (`complaints_trace_check`). A closed one has an answer. What was filed never changes. Lines are for the person or for staff only; the page shows the difference in colour and words, the default is "staff only".
    - Late: red in the list, a notice to the handler one day before, to the admins on the day after. Never closed by itself without an answer.
    - Money: the page has a button that leads to finance's refund request of WP-13 with the reason `complaint`. No taka moves here.
    - "Hand over to incident" sets `escalated` and sends `ComplaintBecameIncident(complaintId)`; WP-24 makes the incident.
28. **Recordings.** WP-15 binds `RecordingBasis`: "yes" for a consult with a complaint that is not closed, for the person who handles it, and only if it is about the consult (`doctor_conduct`, `prescription`, `privacy`, `no_show`, `other`), never for a payment question. The same open complaint keeps the recording from being deleted (plan-16 decision 29). The person who files is told so on the form.
29. **The doctor's side.** Staff write a **question** to the doctor, a text of its own; the complaint itself is never shown (`complaint_statements`). The doctor sees: a question, a date by which to answer, a text field. Not who, not that it was the patient, not the words. If the question cannot be answered without knowing the consult, only the medical lead or an admin may tick "name the visit", with a warning: from the visit the doctor knows the patient. Joy decides what is the rule (Question 3).
    - The doctor sees no sign of a complaint in the patient's record or booking, and none of our lists for doctors counts them. An admin sees the count per doctor.
    - Fair to the doctor: nothing is decided about their work before they were asked and had 3 days; the page asks the handler to confirm it.
30. **Who reads a complaint.** Operations: all, except the two kinds below. The shift supervisor: those of their own shift. The medical lead: those marked "clinical". The mark is set by the person who files ("it is about my treatment") or by staff; **from then on operations see number, topic, state and date, but not the words.** The permission table says operations see everything; we are stricter here (spec change).
    - `staff_conduct` and `privacy`: admins only. Nobody handles a complaint they wrote or that is about them; the database refuses the first and the second when the login is named.
31. **What we can show the regulator:** number, topic, date, first answer, end, days, reopened or not, without a name, as a list from the admin page. The guideline asks for "a proper mechanism ... to address any queries or grievances" (7.5) and names no deadline. We found no form that must be sent in.

### Public pages (15b)

32. **Contact page** `/{locale}/contact` (`site.contact`), no login: topic (question; complaint; "I am shown in a video and do not want it", with the video; my data; other), name, phone or mail, words up to 2,000 letters. For a complaint about an own consult it leads to the login first, and still takes the words if they do not want to.
    - It answers everybody with the same sentence and a number. **It sends nothing to the number typed**, or somebody could have us pay for SMS to strangers. A person of ours calls back.
    - Limits: 5 an hour per address, 3 a day per phone number (as a hash), a field that people do not see and machines fill in. No outside "are you human" service: it would tell a third party who visits a health site.
    - "Shown in a video" goes to the top of the list and opens `/admin/videos/{video}` of WP-23.
    - A minor or a relative may write; staff see the topic "my data" with the hint that nothing is told or deleted before the caller is checked (WP-08's page does that).
    - The support phone comes into the footer when `brand.support_phone` is set. Rows end after a year (`retention.contact_messages.days`).
33. **Emergency page** `/{locale}/emergency` (`site.emergency`, WB-11) and `GET /api/v1/emergency-info`: 999 first, helplines, hospitals of one upazila, from the published lists through WP-12's `EmergencyHelp`. No login, no cookie, not limited per person beyond `public`. Cached one hour, and usable for 7 days when our server is away (`stale-if-error`). The number 999 stands in the page itself, not in the database, so it is there when the database is not. The area is chosen in a list; we do not ask for the position.
34. **Store addresses and versions.** The settings `apps.android_store_url` and `apps.ios_store_url` become the one source; `app_versions.store_url` goes. `/api/v1/meta/app-config` keeps its shape. NEW `apps.doctor_android_store_url` and `apps.doctor_ios_store_url`, because the doctor's app is another app. The lowest version has two homes too: `app_versions.min_supported_version` (per app and platform) stays, the setting `app.min_version` goes. One small page for admins to change versions, with a step-up: a wrong number there locks out every phone.

### Reviews (15c)

35. **When.** Only for a consult that is `closed`, that began and ended, and that the doctor did not end as "could not be completed". The database reads this from the consult itself. One per consult and side. The question comes 30 minutes after the end (`reviews.ask_after_minutes`), in the app and by push, once, never by SMS, not when a complaint about this consult is open. Possible for 30 days.
    - The patient's own login or a manager; not a caregiver (permission table), **never the doctor**: also not with the patient login on the same phone number (the database compares).
    - 1 or 2 stars: the page offers "do you want to complain? Then somebody answers you", beside the review, not instead of it.
    - No gift, no point, no discount for a review, and no key in WP-14 may name one (test on the list of token rules). Staff cannot write one.
36. **Approval.** Three buttons: publish with the words; publish the stars only; refuse with one of six reasons (health detail, insult, names somebody, not about the visit, advertising, not genuine). **Nobody can change a word.** While it waits the words are encrypted; only publishing copies them into the column the website reads.
    - Health details never go public, also when the patient wrote them about themselves: many do not see what a review tells their neighbours. The list marks words from the danger list, medicine names and numbers with 6 digits or more.
    - **Few stars is not a reason to refuse.** The admin page shows for each number of stars how many were refused, so a wish to look good becomes visible.
    - A published one can be taken down with a reason. Older than 7 days and still waiting: a notice to operations.
37. **The doctor** sees the same as the public, no more: no name, no date finer than the month, no hint that one is waiting. There is no way to ask a patient for one, to answer one, or to report one to us except through support. The doctor's own words about the consult (DA-50) are a note for operations and the medical lead after approval, never public (G13).
38. **What is shown** when the switch `reviews.ratings_enabled` is on (default off, DR-17), on WB-05 and in the API: the average with one decimal, the number, and published words with the month. **Below `reviews.min_to_show` (5) reviews: nothing at all,** no "not enough yet" either; with one or two reviews the doctor knows who it was. The average is counted from the reviews at the moment of reading, one question for a whole page of doctors, kept 10 minutes. spec/02 takes it from `doctor_daily_stats`; WP-19 may fill that table for its own charts, but the public number has one source.
39. **When the patient's account ends.** Switched off (60 days): the words disappear at once, the stars still count. Back again: the words are back. Erased: the words are deleted, the stars stay as a number that leads to a tombstone. The patient can take a review back at any time: then stars and words are gone.

### Shared

40. **What ends, and who ends it.** `messages:end-old`, every night at 03:20, rows in batches of 1,000, never for a person under a legal hold:

    | What | After | Who |
    |---|---|---|
    | `message_logs` | 30 days (`retention.message_logs.days`) | **WP-15** |
    | `notifications` | 365 days | **WP-15** |
    | `scheduled_notifications` | 30 days after their time | **WP-15** |
    | `notice_keys` | their own date (40 days) | **WP-15** |
    | `sms_day_pots` | 400 days; numbers only | **WP-15** |
    | `contact_messages` | 365 days after the end | **WP-15** |
    | complaints, support threads, tasks, reviews | 5 years after the end | **WP-25**, through `SupportRetentionDoor` |

    The two monthly tables lose rows by day, not whole months: with months a 30 day rule would mean up to 61 days. A month that is empty and over is then dropped (NEW `Partitions::dropEmptyBefore`; it refuses a month with a row in it). WP-25 can use it for the other monthly tables.
    The history of a complaint or a chat can be deleted only while the flag `dorodi.support_retention` is on, and only when the case ended more than a year ago. One class may set the flag; an architecture test like `DoctorDoorsTest` holds it.
41. **New settings (13)**, all with check, unit and text in both languages: `sms.daily_parts`, `sms.per_person`, `sms.price_per_1000_parts_taka`, `push.web_enabled` (on), `complaints.reopen_days` (14), `support.open_hours` (09:00 to 21:00), `support.auto_close_days` (7), `reviews.min_to_show` (5, from 3 to 50), `retention.contact_messages.days` (365), `apps.doctor_android_store_url`, `apps.doctor_ios_store_url`, `rate_limits.support_write` (20 in 60 minutes), `rate_limits.contact` (5 in 60 minutes, per address). One goes: `app.min_version`. The names of the two limiters go into `RateLimitShape::LIMITERS`.
42. **New permissions (3):** `support.templates.publish` (ADM), `support.message_log.read` (OPS, ADM), `support.complaints.answer_own` (DOC and DUT, own questions). The others of module M09 stand in the matrix (`database/data/permission-matrix.php` l.693 to 758). A complaint and a chat are marked `touches_health_data` from now on.
43. **Data rights.** `SupportSection` answers the eight rows of the person-data map that name WP-15 (`database/data/person-data-map.php` l.112 to 119) and adds rows for the new tables and columns. Export: complaints with the lines for the person, chats, reviews; not our notes for staff, and not the doctor's answer (it is about the doctor). Erasure: planned notices, choices and open messages go; complaints, chats and tasks stay for their years with a tombstone; the words of reviews go. An open complaint does not stop an erasure, but the person is told before (blocker `open_complaint` only warns).
44. **Queues.** `critical` (from WP-18b or 12b, whoever is first; else ours) for the pots `code` and `urgent`; NEW `messages` with a supervisor of its own for `normal`, so 2,000 reminders at 17:00 never stand before a payment job. Minute jobs run in the scheduler and only hand out work. Health page: oldest row in `queued` older than 5 minutes, any `unknown` in the last hour above 20, a pot at 80 %, the danger list missing.

## Threat model

| # | What could go wrong | What stops it | Test |
|---|---|---|---|
| T1 | An SMS on the family's phone, or a lock screen, tells an illness, a speciality, a doctor or whose consult it is | the fixed list of values per channel; no doctor's name, no patient's name (decision 10) | `WhatWeSendTest`: every published text of every key, filled with speaking values, is searched for each of them; a planted bad text is refused |
| T2 | A caregiver who was removed, or a parent whose child is now 16 with an own login, still gets messages | asked when written and again when it leaves (8, 9) | `ReceiverTest`: removed between writing and sending; own login since; scope `bookings` taken away |
| T3 | A switched-off or erased person is written to | same questions; open rows end with the switch-off | `SwitchedOffTest`, race N5 |
| T4 | A loop, or an angry user of our code page, sends thousands of SMS | pots per day, limits per login, one key per event (3, 6) | `PotTest`: a listener that fires 10,000 times; `CodesKeepGoingTest`: `normal` empty, a code still goes |
| T5 | Somebody uses the contact page to make us pay SMS to strangers | the page sends nothing to the number (32) | `ContactSendsNothingTest` |
| T6 | A phone that changes hands shows the messages of the former owner | one address, one live login; UNIQUE (17) | `PushAddressTest`, race N4 |
| T7 | A forged delivery report | changes one state word, starts nothing (4) | `SmsReportTest`: unknown number, wrong service, report before the answer, twice |
| T8 | Staff read codes or freeze links in the message log | texts are not shown; codes are not stored (18) | `MessageLogTest`: page, API and table searched for the code |
| T9 | Somebody reads other people's chats, complaints, notices | own ones only; 404 for all others | `SupportIdorTest`: every route x stranger, other adult of the family, former caregiver, doctor, partner, finance |
| T10 | A support worker looks around out of curiosity | access log row per opening; masked number; no way to the health records | `SupportAccessLogTest` |
| T11 | The doctor learns who complained and makes the patient feel it | the complaint is never shown; a question of its own; no sign in the patient's record (29) | `DoctorNeverSeesTest`: every console page and API answer of the doctor is searched for the number, the words, the name |
| T12 | A complaint is made to disappear, or its words are changed | guard, history needed at commit, append-only, delete only by retention (27, 40) | `Wp15SchemaTest`, `RetentionDoorTest` |
| T13 | A complaint against a worker is handled by that worker | database CHECK and policy (30) | `NoOwnJudgeTest` |
| T14 | A sick person writes "chest pain" at night and waits for us | the red block in the same answer, the line above the field, 999 on every page, alarm (22) | `DangerWordsTest`: all phrases, both languages, mixed spelling; list missing |
| T15 | A hostile text: script in a chat, a formula in a list that is exported | shown as text only; exports quote every cell; no HTML in mail | `HostileWordsTest` |
| T16 | A review for a consult that never was; a second one; one by the doctor or their friends | guard in the database (35). **Not stopped: a friend who really books and pays.** Fraud marks of WP-25 may see many first consults from one device | `ReviewGuardTest` |
| T17 | A doctor presses a patient for stars, or staff polish the picture | the doctor sees no names and no waiting ones; staff cannot write or change; refusals by stars are shown to admins (36, 37) | `ReviewModerationTest` |
| T18 | A patient publishes their own illness | a person reads before publishing; "stars only"; marked words | same |
| T19 | A content editor writes a link to a foreign page into an SMS text | only `{{link}}`, filled by us; an address typed in the text is refused | `TemplateRulesTest` |
| T20 | A push address that is really an address inside our network (the browser sends us the address to call) | https only, host must belong to the known push services (Google, Mozilla, Apple, Microsoft), no redirects, 10 seconds | `PushAddressHostTest`: `http`, `localhost`, 169.254.169.254, a look-alike name |
| T21 | Contact page flooded | limits, hidden field, 2,000 letters, no files (32) | `ContactFloodTest` |
| T22 | The live channel shows somebody else's events | `private-users.{id}` only for that login; the event has no text | `NoticeChannelTest` |
| T23 | The emergency page is down when it is needed | cached at the edge and in the browser; 999 in the page itself (33) | `EmergencyWithoutDatabaseTest` |
| T24 | A wrong lowest version locks out all phones | admin and step-up; the page shows how many phones it would lock out as soon as we know their versions; not higher than the newest version | `AppVersionsTest` |

Not stopped here, said openly: somebody who holds the patient's unlocked phone; a mobile company that reads SMS; a person who photographs our screen.

## Lock order

WP-12's and WP-13's orders stay (person, login, slots, seat, booking, queue entry, consult, then money). Ours stands behind both, and no transaction of ours calls an outside service.

20. complaint or support thread or contact message, by id
21. task (`support_tasks`)
22. review
23. `notice_keys`
24. notice (`notifications`)
25. message (`message_logs`), by id
26. push address (`device_sessions`), by id
27. counter (`sms_day_pots`), always last and only for one short UPDATE

- Asking about a person (`PersonSide`, `basis()`) takes no lock.
- `EndMessagesOf` runs inside the switch-off of WP-08: person, login (theirs), then 25.
- Inserting a review reads the consult `FOR SHARE`: it stands before 22 like every consult.

**Races, each on two connections, at READ COMMITTED and REPEATABLE READ, both orders, seen red first with the wrong shape:**

| # | Race | What must be true |
|---|---|---|
| N1 | two workers take one message | one send |
| N2 | one event told twice at the same time | one notice |
| N3 | two messages, room for one in the pot | one goes, the pot is never above its ceiling |
| N4 | one phone address registered by two logins | exactly one has it |
| N5 | taking a message against switching the account off | sent just before, or `skipped`; never `queued` for ever |
| N6 | reminder against moving the booking | the old time, at most, when the move commits after the taking; then the notice "moved" follows |
| N7 | publishing a review against the patient taking it back | taken back wins in both orders |
| N8 | closing a complaint against reopening it; two handlers take one | one order, each step with its line |
| N9 | two staff take one task | one has it, the other sees who |
| N10 | two first messages at once | one open thread with both |
| N11 | delivery report against writing down the answer | `delivered` at the end, also when the report came first |
| N12 | minute job against the worker that just came back | no second send; the late answer still moves `unknown` to `sent` |

## Routes: who may call each one (deny by default)

Web routes of patients carry the middleware of WP-08 and WP-12. "PIN" = step-up. Every id has `whereUuid`. Every POST that makes something takes a form token on the web and an `Idempotency-Key` in the API.

**Public (15b)**

| Route | Limiter | |
|---|---|---|
| GET `/{locale}/emergency` (`site.emergency`), GET `/api/v1/emergency-info?upazila_id=` | `public` | no cookie, cached |
| GET `/{locale}/contact` (`site.contact`); POST the same | `site`; `contact` | the POST has a form token and no login |
| GET `/api/v1/doctors/{doctor}/reviews` (15c) | `public` | empty unless the switch is on and there are enough |

**Any signed-in person**

| Route | Permission | Limiter |
|---|---|---|
| GET `/app/notices`, `/console/notices`, `/admin/notices`; POST `.../read` | `support.notifications.read_own` | `api` |
| GET, PUT `/app/notices/choices` (also console, admin) | same | `api` |
| POST, DELETE `/push-addresses` | same; own device row only | `api` |
| GET `/app/support`, POST `/app/support/messages`, POST `/app/support/call-backs`; the same under `/console/support` | `support.chat.use` | `support_write` for POST |
| GET `/app/complaints`, `/app/complaints/{complaint}`; POST `/app/complaints`, `/{complaint}/messages`, `/{complaint}/accept`, `/{complaint}/reopen`; the same under `/console/complaints` | `support.complaints.file`, own only | `support_write` for POST |
| GET, POST `/app/consults/{consult}/review`; DELETE the same (15c) | `support.ratings.give`; own login or manager | `support_write` |

**Doctor**

| Route | Permission |
|---|---|
| GET `/console/questions`, `/console/questions/{statement}`; POST `/{statement}/answer` | `support.complaints.answer_own`, own only |
| POST `/console/consults/{consult}/feedback` (15c) | `support.ratings.give`, the doctor of the consult |

**Staff**

| Route | Permission | PIN |
|---|---|---|
| GET `/admin/support`, `/admin/support/threads/{thread}`; POST `/{thread}/take`, `/messages`, `/close`, `/seen`; POST `/{thread}/number` (shows the number, audited) | `support.chat.answer` | |
| GET `/admin/support/tasks`; POST `/{task}/take`, `/outcome` | `support.call_tasks.work` | |
| GET `/admin/support/contact`, `/{message}`; POST `/{message}/take`, `/done`, `/spam` | `support.chat.answer` | |
| GET `/admin/complaints`, `/{complaint}`; POST `/{complaint}/take`, `/notes`, `/reply`, `/clinical`, `/ask-doctor`, `/resolve`, `/escalate`; GET `/admin/complaints/list` (without names) | `support.complaints.handle` and the policy of decision 30 | |
| GET `/admin/reviews`; POST `/{review}/publish`, `/publish-stars`, `/refuse`, `/take-down` (15c) | `support.reviews.moderate` | |
| GET `/admin/message-texts`, `/{text}`; POST draft | `support.templates.edit` | |
| POST `/admin/message-texts/{text}/publish`, `/restore` | `support.templates.publish` | yes |
| GET `/admin/message-log` | `support.message_log.read` | |
| GET, PUT `/admin/app-versions` | `settings.edit` | yes |

**API `/api/v1`:** the names of spec/05 section M09 (l.362 to 391) on the same Actions, with two changes: `/me/push-tokens` keeps its path but takes `address`, `kind` (`web_push`, `fcm`) and later `apns_voip` (WP-30); `GET /doctors/{id}/reviews` gives an empty list also when there are too few. The admin routes are web only.

**Outside service:** POST `/webhooks/sms/{service}` is written down here and **not registered**; a test says so.

## Files that change (all NEW unless marked)

- `database/migrations/2026_12_24_015000` to `015030`
- Core: `app/Core/Notify/{Outbox,NoticeRules,NoticeKeys,SmsLength,Pots,QuietHours}.php`, `Contracts/{MayStillHear,ReminderSource}.php`, `Jobs/SendMessage.php` (takes the place of `DeliverNotification`, which stays as an empty shell for one release so that jobs on the queue end well), `Sms/{SmsGateway,SmsMessage,SmsAnswer,PracticeSmsGateway,RecordSmsReport}.php`, `Push/{PushGateway,PracticePush,BrowserPush,PushHosts}.php`, `Console/{RunMessages,EndOldMessages,RunReminders}.php`; `Notifier.php`, `Channels/*`, `Sms/{SmsSender,SmsBinding,LogOnlySmsSender}.php`, `Database/Partitions.php`, `Queues/QueueName.php` MODIFIED
- `app/Modules/Support/`
  - `Actions/Notices/{ListNotices,MarkRead,ChangeChoices,RegisterPushAddress,ForgetPushAddress}.php`, `Actions/Texts/{SaveText,PublishText,RestoreText}.php`
  - `Actions/Chat/{WriteMessage,AnswerThread,CloseThread,AskCallBack}.php`, `Actions/Tasks/{OpenSupportTask,TakeTask,FinishTask}.php`, `Actions/Contact/{TakeContactMessage,FinishContactMessage}.php`
  - `Actions/Complaints/{FileComplaint,MoveComplaint,ReplyToComplaint,AskDoctor,AnswerQuestion,AcceptAnswer,ReopenComplaint}.php`
  - `Actions/Reviews/{GiveReview,TakeBackReview,PublishReview,RefuseReview,GiveFeedback}.php`, `Support/{PublicReviews,RatingOf}.php`
  - `Support/{DangerWords,StaffAlarm,ComplaintNumber,OpenHours,SupportRetentionDoor,ComplaintRecordingBasis}.php`, `Reminders/{BookingReminders,StillConfirmed}.php`, `Jobs/{AskForReviewsJob,ComplaintClockJob,CloseQuietThreadsJob}.php`, `Listeners/*`, `Policies/*`, `DataRights/SupportSection.php`, `Http/*`, `routes/{web,console,admin,api,site}.php`; `README.md`, `SupportServiceProvider.php` MODIFIED
- MODIFIED, one line each, the nine senders of F2; `Accounts/Support/StillMayHear.php` NEW (binds the Core contract); `Foundation/Support/DeviceSessionRevoker.php`
- `app/Modules/Web/{Support/SiteLinks,Http/Controllers/Api/AppConfigController}.php` MODIFIED, `tests/Feature/Web/SiteLinksTest.php` MODIFIED (the contact line moves to "landed")
- `resources/js/pages/shared/notices/*`, `pages/patient/{support,complaints,reviews}/*`, `pages/console/{support,complaints,questions}/*`, `pages/admin/{support,complaints,reviews,message-texts,message-log,app-versions}/*`, `pages/website/{contact,emergency}.tsx`; `resources/js/kit/{notices/bell,support/not-emergency,reviews/stars}.tsx` with tests and gallery entries; `public/push-worker.js`
- `config/{sms,push}.php` (names of environment variables only), `.env.example` MODIFIED
- Words `lang/json/{notices,support,complaints,reviews,contact,emergency,message_texts}/{bn,en}.json`
- MODIFIED shared lists: settings catalogue, permission matrix, person-data map, notice texts seeder, `horizon.php`, `routes/{console,channels}.php`, `config/core.php`, `seed_version`, menus, `SiteLinks`, architecture rows; NEW `database/sample/SupportSample.php`

### Shared files and their one owner

| File | Owner | When |
|---|---|---|
| Migrations, models, factories, contracts, `Outbox`, `SendMessage`, `Notifier`, `Pots`, `NoticeRules` | lead | step 1 of 15a |
| Route files with empty controllers, page types, architecture rows | lead | step 1 of each part |
| Settings, permissions, notice texts, `horizon.php`, `console.php`, `channels.php`, menus | lead | step 1 of each part |
| Each other file | the one group named below | step 2 |
| `person-data-map.php`, `DataRights`, `SupportSample` | the last group of each part | last |

## Order of work

**0. Before anything (lead).** WP-12a on `main`; Joy's "accept plan". Three tries, answers into `verify-WP-15.md`: (1) browser push to Chrome on a PC and an Android phone, Firefox, and an iPhone with the site on the home screen, with the text as it is shown on the locked screen; (2) `minishlink/web-push` in our PHP 8.5 image; (3) one real Bangla text of 70 and one of 71 letters on two local phones, when an SMS service gives a test account.

**1. 15a, lead alone:** migrations 015000 to 015015, F1 to F9 each red first, `Outbox`, `SendMessage`, pots, keys, quiet hours, the practice service, N1 to N6, N11, N12, `KilledWorkerTest`. After this step every existing notice goes the new way and all old tests are green.

**2. 15a, side by side,** each in its own worktree with its own test database:

| Group | Builds | Files it owns | Test database |
|---|---|---|---|
| A `reminders` | booking reminders, the clock, the end of old rows | `Support/Reminders`, `RunReminders`, `EndOldMessages`, `Partitions` | `dorodi_test_wp15a_a` |
| B `centre` | notice centre on three sides, bell, choices, live event | `Actions/Notices` without push, `pages/shared/notices`, `kit/notices` | `dorodi_test_wp15a_b` |
| C `push` | address book, browser push, worker script | `Core/Notify/Push`, `RegisterPushAddress`, `ForgetPushAddress`, `push-worker.js` | `dorodi_test_wp15a_c` |
| D `texts-log` | texts, preview, parts, rules, message log | `Actions/Texts`, `pages/admin/{message-texts,message-log}` | `dorodi_test_wp15a_d` |

**3. Stitching, two browsers, verify, pull request** (lead). Bangla and phone width first.

**4. 15b:** lead: 015020 and 015025, F10, F11, F14, `OpenSupportTask`, `DangerWords`, the policies, N8 to N10. Then E `chat` (`dorodi_test_wp15b_e`): chat, call-back, tasks, admin inbox. F `complaints` (`dorodi_test_wp15b_f`): file, handle, doctor's question, recordings. G `public` (`dorodi_test_wp15b_g`): contact, emergency, app versions, footer. Last H `rights-sample` (`dorodi_test_wp15b_h`).

**5. 15c:** lead: 015030, N7, `ReviewGuardTest`. Then I `reviews` (`dorodi_test_wp15c_i`): give, approve, doctor's words, public list and average, data rights.

If time is short, these can wait without harm to safety: push to browsers (C), the choices, the app version page, the whole of 15c. **Never cut:** decision 2, the pots, decision 10, the danger words, the history of complaints.

Rules for every group: as in plan-WP-12 (red commit first, `slot.sh`, `Clock`, no edits in files of others). **No test ever calls a real SMS or push service.**

## Proof

`PHP <files>` = `php artisan test <files>` in the Docker image on the builder's own database, through `slot.sh light`.

| Check | Command |
|---|---|
| Each new rule refuses one bad row and lets one good row through; F6, F10 to F14 red on the old schema; up, down, up with rows | `PHP tests/Feature/Schema/Wp15SchemaTest.php` |
| **The worker dies at every point:** before the take, after it, after the send, before the write, after it. The practice service counts what it got: never two for `normal`, at most two for `urgent`, and no row stays in `queued` or `sending` | `PHP tests/Feature/Notify/KilledWorkerTest.php` |
| Every answer of the service: yes, no, late, broken line, report first, report twice, number wrong | `PHP tests/Feature/Notify/SendTest.php tests/Feature/Notify/SmsReportTest.php` |
| No row is locked while a service is asked | `PHP tests/Feature/Notify/NoCallInTransactionTest.php` |
| Letters and parts: 160, 161, 153 x 2, 70, 71, 67 x 2, `€` on the edge, an emoji on the edge, Bangla with joiners | `PHP tests/Unit/Core/Notify/SmsLengthTest.php` |
| Pots, limits per login, codes go on | `PHP tests/Feature/Notify/{PotTest,CodesKeepGoingTest}.php` |
| Quiet hours at 22:59, 23:00, 06:59, 07:00 Dhaka; what is not held; too late | `PHP tests/Feature/Notify/QuietHoursTest.php` |
| Reminders: each mark once; moved earlier, later, back to the old time; cancelled; passed; booked after the mark; the scheduler stood still for 14 and for 16 minutes; bookings across midnight | `PHP tests/Feature/Support/BookingRemindersTest.php` |
| Who gets it: own login, two parents, caregiver with and without the scope, child since 16, payer, sample person | `PHP tests/Feature/Support/{ReceiverTest,SwitchedOffTest}.php tests/Feature/Notify/SampleNeverSentTest.php` |
| What we send: all texts, both languages, all channels | `PHP tests/Feature/Notify/WhatWeSendTest.php` |
| N1 to N12 | `PHP tests/Feature/Schema/Concurrency/Wp15RaceTest.php` |
| Chat, danger words, tasks, contact, emergency | `PHP tests/Feature/Support/{Chat,Tasks,Contact}` |
| Complaints: every step and every forbidden one, late, reopened three times, clinical, own judge, doctor sees nothing | `PHP tests/Feature/Support/Complaints` |
| Reviews: guard, approval, too few, switch off, switched-off author, erased author, rounding of the average | `PHP tests/Feature/Support/Reviews` |
| Old rows end, held people's rows stay, nothing younger goes, an empty month is dropped, a full one is refused | `PHP tests/Feature/Support/EndOldTest.php` |
| Strangers, on every route | `PHP tests/Feature/Support/SupportIdorTest.php` |
| My data | `PHP tests/Feature/Support/Rights` |
| Every query uses an index that serves it | `PHP tests/Feature/Support/Index` |
| 5,000 reminders for one minute: time until the last one left, written down | `PHP tests/Feature/Notify/Load/ReminderPeakTest.php` (own group) |
| Rules of the house | `PHP tests/Architecture` |
| Types, static checks, style | `npm run types:check`; `vendor/bin/phpstan analyse`; `vendor/bin/pint --test` |
| Pages in each state, phone width, keyboard, screen reader words, Bangla | `npx vp test run --project browser resources/js/pages/shared/notices` (and `patient/support`, `patient/complaints`, `admin/support`, `website`) |
| Everything | `check.ps1`, by the lead |

Existing tests that change, by the lead, each with its reason, all in `tests/Feature/Schema/SupportSchemaTest.php`: l.76 (one reminder per thing: now per login too), l.107 and l.118 (states and services of the message log), l.160 (topics, answer needed), l.211, l.237 and l.315 (cannot be deleted: now "only by retention"), l.323 and l.333 (tasks), l.355 to 383 (reviews need a closed consult). Then `tests/Feature/Foundation/{DeviceSessionTest,PinResetTest}.php`, which write a push address without its hash and kind, and `tests/Schema/spec02-columns.json`. Also the pinned lists of settings, permissions and queues, and the tests that call `SmsSender` with a fake: the fake moves one step down to `SmsGateway`.

## Rollback

- **First step is always a switch:** `SMS_GATEWAY=off` and `push.web_enabled` off. Messages end as `skipped`, notices stay in the app, the office calls. The public number of reviews has its own switch.
- **Code goes back, rows stay.** The old code sends directly and ignores the new columns. Rows that wait at that moment are not sent by it: `messages:run --finish` empties them first, or a person reads the list.
- **A migration goes back only while its new words are unused.** Each `down()` first counts what the old rules could not hold and then stops with the number: two logins with one reminder, push rows, new states, tasks without a person, contact messages, statements, `staff_conduct`, kept words of reviews. It never deletes them. After real use the way back is a new migration forward.
- **An SMS cannot be taken back.** A wrong text to many people: stop the pot, correct the text, decide with Joy whether a second message helps.
- After a restore of a backup the clock is older than the world: `messages:run` sets every row whose `valid_until` or 24 hours are over to `skipped`, so that nobody gets yesterday's reminders.

## Risks

1. **No SMS service means no launch.** WP-12's gate says so. The choice takes weeks: papers, sender name (3 to 7 working days by the providers' own words), a licence check. BTRC cancelled licences of such companies in 2025 and 2026 by press reports. Guard: choose early; the door makes a second service possible.
2. **Delivery is not proof of reading.** Nobody promises a rate. The office's call list stays.
3. **`unknown` loses messages on purpose.** If a service often answers late, reminders get lost. Guard: the count on the health page; for "must arrive" a task.
4. **The danger list is as good as its words.** It is not signed by a doctor yet. Launch gate.
5. **Support is people.** 24 hours for a first answer and 7 days for a complaint are promises on the screen. If nobody is there, they turn into complaints. Guard: late ones in red, to the admins on the next day.
6. **Three plans we stand on are not code** (WP-12, 13, 16). If `PersonSide` or `UpcomingBookings` look different in the end, 15a changes at two places.
7. **Two packages may add the queue `critical`** (WP-18b, 12b), and now we too. `QueuesTest` fails when a name has no worker; the second one uses what is there.
8. **Size.** It is L, not M. The cut into three and the list of what can wait are the guard.

## Where the documents disagree, and what this plan follows

| # | Disagreement | We follow |
|---|---|---|
| D1 | `message_logs` are kept 180 days (growth table of spec/02) or 30 (spec/08, spec/03 9.1) | 30 |
| D2 | A complaint is "received, in review, closed" (spec/04 FL-21) or has six states (spec/02, database) | six inside, three on the screen (27) |
| D3 | Complaints and chats end after 5 years (spec/03 9.1), but the database refuses every delete (001010) | they end, through one door (40) |
| D4 | Care-call tasks: `retention.support.years` (spec/02) or `retention.operations.years` (spec/08) | support |
| D5 | Message texts: editor and admin alike (permission table, spec/05), or "admin approves" (spec/08) | the admin publishes (19) |
| D6 | Files in chat and complaint (FL-21, FL-22, PA-101, PA-102, `file_id`) against "support sees no health records" (RL-11) | no files (21); spec change |
| D7 | Operations handle every complaint (permission table) against as few eyes as possible on clinical words | stricter (30); spec change |
| D8 | `reviews.ratings_enabled`: "patients may rate" (settings catalogue) or "ratings are shown" (spec/02, FL-20, DR-17) | shown. Rating is always possible. The text in the catalogue is corrected |
| D9 | The average comes from `doctor_daily_stats` (spec/02) or from the reviews | the reviews (38) |
| D10 | "Join soon, 10 minutes before" (plan-16 l.409) and our reminder of 10 minutes | one notice, ours (13) |
| D11 | `PersonSide` asks `PersonAccess::allows()` (plan-12 l.388), but `allows()` throws for a second person in one run (`PersonAccess.php` l.134 to 139) | `basis()`; told to WP-12 |
| D12 | spec/01 section 7 plans booking reminders ahead (`ScheduleRemindersJob`); plan-12 l.688 offers a reader and events | the reader; nothing is planned ahead for bookings (12) |
| D13 | Store address in `app_versions` and in the settings; lowest version in `app_versions` and in the settings | address: settings; version: table (34) |
| D14 | WB-13 (contact) has no owner in build-readiness; plan-10 gives it to us | ours (32) |
| D15 | AD-61 "test mode only" (spec/06) and `GET /admin/message-log` for operations (spec/05) | two pages (18) |
| D16 | `reviews.comment` is plain text (spec/02), but may hold an illness until somebody has read it | encrypted until published (36); spec change |
| D17 | Push address: one table row of its own with an id (spec/05 `DELETE /me/push-tokens/{id}`) or a column of the device (spec/02) | the column; the id is the device's |
| D18 | A caregiver books and gets notices (plan-12), but may not rate (permission table) | both as written |
| D19 | spec/01 names other live channels than spec/05 | spec/05, the later list |
| D20 | The one planned reminder per thing (001000 l.61, spec/02) against several receivers (plan-12, plan-18) | per login (F6); spec change |

## Spec changes this plan carries

spec/02: the columns and tables of "Database first", retention of `message_logs` in the growth table, `UNIQUE` of `scheduled_notifications`, `app_versions` without `store_url`, `reviews`. spec/03: M09 (who reads clinical complaints, who publishes texts, three permissions), T1, T5, T11, T20 of this plan. spec/04: FL-20 (three buttons), FL-21 and FL-22 (no files, the doctor's question, night line). spec/05: section M09 as in "Routes". spec/08: 13 settings in, one out, one text corrected.

## Interfaces: what the next packages may rely on

- **Everybody who sends:** `Notifier::notify($user, $key, $values, link:, personId:, once:, validUntil:)`. Add your key to `NoticeRules` (channels, pot, quiet hours, must arrive) and your texts to the seeder; the tests tell you what is missing. No package calls an SMS or push service itself.
- **WP-12:** we need `PersonSide::userIds()` (with `basis()`, D11), `UpcomingBookings::between(from, to)` (id, person, start, state, confirmed at), its notices with `once:`. The mark "called" stays.
- **WP-13:** adds its keys to `NoticeRules`; receiver is the payer. The reason `complaint` leads to our page.
- **WP-16:** the ring's SMS = `notify(..., 'call.ringing', validUntil: +2 min, once: ring id)`; `call_rings.sms_at` is set when the row is written. No "join soon". We bind `RecordingBasis`.
- **WP-17:** closes the consult (reviews begin to work); brings `ReminderSource` for medicines.
- **WP-18b:** its SMS and its notice go through the Notifier with the pot `urgent`; we listen to `CriticalAlertEscalated`.
- **WP-19:** `OpenSupportTask::for('care_call', source, person, due)`; the page for questions to the doctor is in the console already; may fill `doctor_daily_stats` from approved reviews.
- **WP-21:** `DangerWords::in($text)`, `DangerSignsNow`, and `WriteMessage` to hand a talk over to a person.
- **WP-23:** the contact topic `shown_in_video` with `video_id`.
- **WP-24:** the event `ComplaintBecameIncident`; the numbers of complaints and reviews without names; cells below `reports.min_cell_size` (5) are theirs to hide.
- **WP-25:** `SupportRetentionDoor`, `Partitions::dropEmptyBefore`, the health lines, monitoring that wakes a person.
- **WP-27 to 31:** `/me/push-tokens`, `/me/notifications`, `/support`, `/complaints`, `/emergency-info` (made to be kept on the phone); the list of keys with their title keys; what the lock screen may show. WP-30 writes `PushGateway` for Firebase and Apple.

## Questions for Joy

Three. Each has an answer we use if you say "default".

1. **Which messages go out as SMS?** Everything also comes in the app and by push. SMS is the only thing that costs money for each message, and the only thing that reaches somebody without internet.
   - (a) Only what matters on the day: consult confirmed, a reminder one hour before, moved or cancelled, "your doctor is calling", a dangerous value, and everything that guards the account.
   - (b) All of that, and also money, answers from support, and the reminder a day before.
   - (c) Only the codes for signing in, "your doctor is calling" and a dangerous value.
   - **Default: (a).** About 2 SMS for each consult. Our Bangla texts for these fit into one part each. At the public prices we found (0.28 to 0.64 taka for one SMS, 3 Dec) that is about 1 taka for each consult, a little more when the consult is moved, codes for signing in not counted. (b) is about double. With (c) many people will miss their consult.
2. **Who reads support messages at night?**
   - (a) Nobody. We read from 09:00 to 21:00. At night the page says so before the person writes. With a danger word it shows 999 and the hospitals at once, and an alarm goes to your people's phones, but nobody promises an answer.
   - (b) One person is on duty all night, also for support.
   - (c) At night no message can be written at all, only 999 is shown.
   - **Default: (a).** (b) costs a night shift; if you want it, change the hours in the settings on the day the shift exists. (c) sounds safe, but somebody who is locked out or has a payment problem at 23:00 will be angry, and it does not help the sick person more than (a) does.
3. **What does a doctor hear when a patient complains about them?**
   - (a) A question from us in our own words, without the name and without saying that it was a patient. Only the medical lead or an admin can add which visit it is about, when it cannot be cleared up without that.
   - (b) The complaint with the name, at once. Quick and open, but patients will be afraid to complain.
   - (c) Nothing, until we have decided.
   - **Default: (a).** It protects the patient and still lets the doctor speak. (c) is unfair to the doctor. We did not find a rule of BMDC that says which one is right.

**Told to you. Say no if you disagree:**

- T1. If a server stops in the middle of sending, we do not send that SMS again, because nobody can know whether it arrived. One lost reminder is better than ten of the same. "Your doctor is calling" and a dangerous value are tried once more.
- T2. SMS and push never name the doctor or the patient. So a mother with three children reads "your consult is today at 17:30" and opens the app to see whose it is.
- T3. A daily limit for SMS: 2,000 parts for normal messages, 500 for urgent ones, 3,000 for codes. When it is reached, the rest comes only in the app and staff are told. You can change it.
- T4. No pictures or papers in the support chat. Papers belong in the health records, where your support people cannot read them.
- T5. Support people can read what a patient typed to them, not the health records. Each time one of them opens a chat, it is written down.
- T6. A complaint gets an answer within 7 days (your setting), a first word within 24 hours. The date stands on the complaint.
- T7. If the patient marks a complaint "about my treatment", only the medical lead and admins read the words.
- T8. Complaints and chats are kept for 5 years, message logs for 30 days, notices for a year, notes from the contact page for a year.
- T9. Your people cannot change a review. They publish it, publish only the stars, or refuse it with a reason. A list shows how many bad ones were refused.
- T10. A doctor with fewer than 5 published reviews shows no stars at all.
- T11. When somebody deletes their account, the words of their reviews go, the stars stay in the average.
- T12. No reward for a review, ever.
- T13. We ask for a review once, half an hour after the consult, never by SMS.
- T14. A content editor can write a message text; only an admin can publish it.
- T15. Browser push goes through Google, Mozilla or Apple. They cannot read it, but they learn that a message was sent to that browser. The person has to allow it first.
- T16. We need an account at an SMS company before real patients can book. It takes weeks (papers, name of the sender). Look for two, not one.

## Not checked

- No SMS service was asked or tried. Prices and times of approval are those of our research of 3 Dec (R4, section 2). Whether local services know our reference number, answer the question "did it arrive", or sign their reports: unknown. The door is built so that a "no" to all three still works, with more `unknown`.
- The numbers 160, 153, 70 and 67 are from Twilio's pages and from the article on GSM 03.38; the standard itself (3GPP TS 23.038, 23.040) was not read line by line. How local companies count is open; the first real invoice is compared with our count.
- BMDC guideline: read in our own research (R5, line 31: 7.5), not in the original today. Whether a complaint must be reported to anybody, and in how many days, was not found. A question for the lawyer.
- Whether 5 years for support chats is allowed or needed under the new data law: for the lawyer.
- How browser push looks on a locked iPhone and on the usual phones here: try 1 of step 0.
- Whether browsers in Bangladesh reach Mozilla's and Apple's push service at all times.
- `minishlink/web-push`: its page says PHP 8.2 or newer, its package file 8.3 or newer; we have 8.5. Not installed yet.
- What the plans 12, 13, 16 and 23 promise is read from their text; no code of them exists.

## Gate

- [ ] Plan review in a fresh context
- [ ] The lead confirms: three pull requests; one way out through `message_logs`; the repairs F1 to F15; no files in the chat; stricter reading of clinical complaints; 13 settings, 3 permissions
- [ ] Joy: questions 1 to 3, and a look at "Told to you"
- [ ] Joy: "accept plan"
- [ ] WP-12a on `main` (for 15a), WP-10 on `main` (for 15b)
- [ ] Step 0, answers in `verify-WP-15.md`

Before real patients (not before the build):

- [ ] An SMS service with a contract, a registered sender name, a delivery test on all four networks, and its class behind the door
- [ ] The danger list signed by the medical lead, with Bangla in both ways of writing
- [ ] All message texts read by a person who speaks Bangla as a mother tongue, on a locked phone
- [ ] People for support and complaints named, with hours that match the page
- [ ] The support phone and the helplines called once by a person
- [ ] The lawyer: how long, who must be told of a complaint, the words "not an emergency service"
- [ ] A drill: SMS off for an hour, the office works from its list
