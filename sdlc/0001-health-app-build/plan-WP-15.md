# Plan: WP-15 Notifications, reminders, support, complaints, reviews with admin approval, helplines

- Change id: 0001-health-app-build, WP-15 (reads build-readiness.md; requirements.md FR-NTF-01 to 08, FR-BKG-06, FR-DPT-09, BR-09, BR-10, BR-12, CR-16 to CR-20, CR-28, CR-36; spec/01 to spec/08; plan-WP-04, 05, 07 to 11, 18; plan-WP-12, 13, 16, 23 on their own branches; the repo CLAUDE.md; the code at f0a44c75)
- Status: **ACCEPTED 26 Dec 2026** (Joy, 26 Dec 2026, on "default, accept plan 13, 14, 15, 16 and 17": "default, make sure in future scaleable and changeable"). What follows is the state before that word. DRAFT 3 (25 Dec 2026), reviews R1 and R2 folded (tables at the end). The guards were tried on a database of their own. The lead has read the last changes. **Waits for Joy: three questions, then "accept plan"**
- Branches: `wp/15a-messages`, `wp/15b-support`, `wp/15c-reviews`, each cut from `main` after the one before is merged. 15a needs WP-12a on `main`; 15c is only of use to real people after WP-17
- Size: build-readiness says M. Measured here it is **L**, so **three pull requests**:
  - **15a, what we send:** one way out for SMS and mail, each thing once, limits, quiet hours, reminders, the notice centre, message texts, message log, the end of old rows
  - **15b, what people tell us:** support chat, call-back, care calls, the alarm at night, complaints, the public contact page, the public emergency page
  - **15c, reviews:** stars and words after a consult, approval, what is shown
- Code paths are under `apps/server` unless they say otherwise. "l." is a line number at f0a44c75. A migration is named by its number (001010 = `2026_12_13_001010`)

## What you get at the end (plain words)

**Reminders.** A day, an hour and ten minutes before a consult (your settings). If it was moved, the reminder follows; if it was cancelled, there is none. The booking itself is asked at the last moment, so a reminder cannot be out of date.

**Each message once.** If a computer of ours stops in the middle, nobody gets the same SMS ten times (T1 in "Told to you" says what that costs).

**Nothing about illness on a lock screen.** In many families one phone belongs to everybody. So an SMS and the subject of a mail say the time and "open the app", never an illness, a medicine, a test, a kind of doctor, or a name.

**A limit on what SMS can cost,** for each day, in seven shares, so a flood in one never empties another. Bangla costs more: one SMS holds 160 English letters, but only 70 as soon as one letter is Bangla. The page for the texts counts the parts while you type.

**No SMS service is chosen yet.** Everything is built against a practice service that behaves like a real one. When you choose one, one class and one contract are added. Until then no SMS reaches any phone.

**The notice centre.** Everybody (patients, doctors, staff) has one page with their notices, newest first, with a number on the bell.

**Support.** A signed-in person can write to us or ask for a call. A danger word ("chest pain", in Bangla or English) brings up the red emergency block with 999 at once, at any hour, and an SMS goes to the phones of your people (Question 2).

**Complaints.** A complaint gets a number and a date by which we must answer. The person sees every step and can open it again. The doctor is asked for their side (Question 3). Nothing in the history can be changed or deleted by hand.

**Contact page.** Somebody without an account can write too: a question, a complaint, "I am shown in a video and do not want that". A complaint from this page becomes a real one with a number and a date; staff cannot make it disappear.

**Emergency page.** Open to everybody, no login: 999, the helplines, the hospitals of the area you pick.

**Reviews.** Stars and a few words, one per consult that really took place, public only after one of your people approved it. Today your switch "show ratings" is off, so nothing is public at all.

**What still waits.** Medicine reminders need the prescription (WP-17) and the phone app; here stands only their clock. This package sends no advertising.

## What can be changed without a rebuild (plain words)

Joy's condition of 26 Dec 2026 is that this must scale and stay changeable. So this is how hard each change is:

- **By a setting, at once, by an admin:** which notices also go out as SMS (`notifications.sms_by_notice`), how many SMS a day each share has, how many one person gets, how fast we send (`sms.per_second`), the quiet hours, when reminders come, the hours of support, the phones for the alarm at night, the days for a complaint, when stars are shown. The name of the app in every message is the brand setting
- **By a row of data, on a page of the office:** the words of every message in both languages, helplines, hospitals, the danger words
- **By one class and one line in the environment, some days:** another SMS company. The old one is still asked about the messages that it took
- **By a small migration and some words, some days:** a new topic for a complaint, a new kind of task, a new kind of notice
- **Hard on purpose, only with a programmer and a new reading:** that an SMS never names an illness, a doctor or a patient; that some warnings can never be switched off (10); that the history of a complaint cannot be changed; who may read a complaint. These protect people
- **Said honestly:** a second country is a rewrite, not a setting (999, the medical council, the time of Dhaka, the form of the phone numbers, SMS prices); we would set up a separate installation for it. The same holds for a second company: one inbox, one set of texts, one team

What has to be done when we grow stands in the table "When we grow" at the end.

## Requirements and layers

- **15a builds:** FR-NTF-02 (web), FR-NTF-03, FR-BKG-06, the clock of FR-RX-10. **Not FR-NTF-01** (push on a phone): that is WP-30
- **15b builds:** FR-NTF-04, 05, 07, 08 (web), the operations half of FR-DPT-09
- **15c builds:** FR-NTF-06, the reviews of FR-DOC-07
- **Screens:** 15a: WB-28, DC-29, AD-06, AD-37, AD-61 in its real form. 15b: AD-18, AD-19, WB-11, WB-13, on the web also what PA-101 and PA-102 show. 15c: AD-20, on the web what PA-51, PA-52 and DA-50 show, the reviews of WB-05
- **Flows:** FL-20, FL-21, FL-22, the reminder steps of FL-05, the last steps of FL-25 and FL-44

### Not in WP-15, and who builds it

| What | Owner |
|---|---|
| A real SMS service: contract, sender name, the class that talks to it, its delivery reports | after Joy's choice (K6), a small package of its own; the door is here |
| All push messages, the address book of the phones, the ring on a locked phone, medicine alarms on the phone itself | WP-27, WP-30, WP-31. Here stands only the door `PushSender` with nothing behind it (decision 17) |
| Lowest app version, store addresses, a page for them | the first app package (WP-27). Without an app there is nothing to steer |
| When a medicine is due (times from the prescription) | WP-17. It fills `scheduled_notifications` and gives us one small class (decision 15) |
| The doctor's emergency button that makes the care call | WP-19. It calls `OpenSupportTask` |
| Incidents, their own pages, the monthly numbers | WP-24. "Hand over to incident" sends an event |
| The jobs that end complaints, support and reviews after 5 years, and the backup of all this | WP-25. The door for it is built here (decision 40) |
| Offers by message | nobody yet. Whoever builds it asks `ConsentStatus::allows($personId, 'offers')` first (BR-09) |
| The AI helper in the chat | WP-21. It uses our danger words and hands over to our support chat |

## What other plans promise to WP-15, or wait for from it

Every sentence found in the plans, one row each. "Here" says where this plan answers it. Line numbers: plans 12, 13, 16 and 23 on their own branches (a627877c, 1af83519, 2acfba6f, 6f443d15), all others in this folder at f0a44c75.

| # | Who says it | What | Here |
|---|---|---|---|
| I1 | plan-12 l.55, 688 | Reminders before the consult, from `UpcomingBookings::between(from, to)` | 15a, decisions 12 to 15 |
| I2 | plan-12 l.387, 388, 688, 778 | Who "the patient's side" is, is asked at the moment of sending: `Accounts\Support\PersonSide::userIds(personId, scope)`; never `booked_by_user_id`. `Shared` is a no | decisions 8, 9 |
| I3 | plan-12 l.387 | The list of booking notices is in-app only until WP-15 adds the texts for SMS and push | decision 10, table "Which notice goes where"; push is WP-30's |
| I4 | plan-12 l.688 | Events `BookingConfirmed`, `BookingMoved`, `BookingCancelled` | not needed (decision 12) |
| I5 | plan-12 l.688, 738 | When SMS or push works, the office's call list with the mark "called" stays as a second way | kept; a message that could not be delivered puts the booking on that list (decision 7) |
| I6 | plan-12 l.757, 779 | Booking does not open to real patients before SMS or push works | launch gate of this plan |
| I7 | plan-12 l.55, 218, 688 | Public emergency page WB-11 for people without an account, fed by `Support\Actions\EmergencyHelp` and `DangerSignsNow` | 15b, decision 33 |
| I8 | plan-12 l.55 | Care calls (AD-18) | 15b, decision 23 |
| I9 | plan-13 l.38, 54, 731 | Messages about money, from the events `CheckoutPaid`, `RefundDecided`, `RefundDone`, `MoneyNeedsYou` (ids and sums only). The receiver is the login that paid | 15a, table "Which notice goes where" |
| I10 | plan-13 l.347, 377, 731 | "A notice on every channel" when the payout account changes and when wallet money goes out | pot `urgent`, at once, SMS too (decision 10, one row for both) |
| I11 | plan-13 l.283, 335 | A refund may carry the reason `complaint` | the complaint page links to finance's page; WP-15 moves no money (decision 27) |
| I12 | plan-13 l.374, 731; spec/01 RT-44 | NEW door `EarningHolds::of(bookingId)`: an open complaint holds the doctor's share. WP-15 binds it | 15b, decision 28 |
| I13 | plan-16 l.14, 114, 445, 473, 531, 612 | The SMS "your doctor is calling": 30 seconds after a ring nobody answers, once per ring (`call_rings.sms_at`), through WP-15's sender | pot `urgent`, valid for 2 minutes, asked again before it leaves (decisions 3, 13) |
| I14 | plan-16 l.58, 301, 302, 612 | WP-15 binds `Calls\Contracts\RecordingBasis` for complaints | 15b, decision 28 |
| I15 | plan-16 l.287 | A recording is not deleted while a complaint about the visit is open | same binding (decision 28) |
| I16 | plan-16 l.612 | WP-15 sends "join soon", 10 minutes before | it is our 10 minute reminder (decision 13) |
| I17 | plan-16 l.613 | WP-16 sets `consults.status = 'ended'`; WP-17 closes the consult | a review needs `closed` (decision 35), so 15c works for real people only after WP-17 |
| I18 | plan-18 l.233, 674 | On `CriticalAlertEscalated(alertId, reason)`: a care-call task for operations and a notice to the medical lead | 15b, decision 24 |
| I19 | plan-18 l.234 | `Notifier::notify()` gets a `QueueName`; the queue `critical` with its own workers | decision 44 |
| I20 | plan-18 l.240, 244, 674, 742 | One SMS per alert, no clinical word, quiet hours do not hold it, the circle of receivers; notice centre and quiet hours are WP-15's | decisions 6, 8, 10, 11, 16 |
| I21 | plan-18 l.901 | FR-VLT-09 is not live before a real SMS service, WP-15 and WP-19 | launch gate |
| I22 | plan-23 l.55, 56 | Push about new videos; the notice centre shows the notices of the videos | in the centre only: a message about a new video is advertising (decision 10) |
| I23 | plan-23 l.362, 577 | The contact page offers "I am shown in a video and do not want it", which leads staff to `/admin/videos/{video}` | 15b, decision 32 |
| I24 | plan-08 l.105, 198, 732, 798 | Offers only when `ConsentStatus::allows($personId, 'offers')`; nothing to or about a switched-off person (`SwitchedOffPeople::isOff`) | decisions 9, 10. WP-15 itself sends no offers |
| I25 | plan-07 l.240, 279, 284 | Register and remove a push address; an inbox for "my number was frozen" and "I am locked out"; `GET /admin/message-log` | the first goes to WP-30 (decision 17); decisions 18, 23 |
| I26 | plan-05 l.250, 377 | No SMS, push or mail ever goes to a sample person, with a test | decision 9, `SampleNeverSentTest` |
| I27 | plan-05 l.256; plan-10 l.143, 488, 538, 649 | One home for the lowest app version and for the two store addresses | WP-27, with the first app |
| I28 | plan-04 l.45, 49 | `message_logs` gets its writer; the numbers `CMP-` are made by an Action of WP-15 | decisions 1, 26 |
| I29 | plan-09 l.343 | AD-37 message templates, AD-06 notices of staff, `GET /admin/message-log` | decisions 16, 18, 19 |
| I30 | plan-10 l.481, 538, 452 | WB-11, WB-13, reviews on the doctor's page, the notice centre. Public pages stand in the `site` group; the contact page has the route name `site.contact`; its pending line leaves `SiteLinksTest` | 15b, 15c |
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

**What is wrong or missing. F1 to F14 are repaired here, each with a test that is red first**

| # | Found | Where | Repair |
|---|---|---|---|
| F1 | Push and SMS of a notice are written to the log file and reported as **"sent"**, on every server, also where nothing can go out | `Notify/Channels/LogChannel.php` l.24 to 59 | decisions 1, 17; a message that did not leave says so |
| F2 | There are two ways for an SMS: the Notifier (F1) and `SmsSender` called directly from 9 files. Only the second writes `message_logs` | `SecurityNotices.php` l.79, `StaffTexts.php` l.58 and seven more | decision 1: one way |
| F3 | A worker that dies between sending and writing it down **sends again**. The class says so itself | `DeliverNotification.php` l.21, 47 to 71 | decision 2 |
| F4 | The row stays locked, and a database connection busy, while the outside service is asked | same, l.49 | decision 2 |
| F5 | The same event told twice makes two notices | `Notifier.php` has no key | decision 3 |
| F6 | Of two parents only one can have a reminder for the same thing at the same time | 001000 l.62: the UNIQUE leaves out `user_id` | 015010 |
| F7 | SMS leave inside the web request; a slow service would make our pages slow | `afterCommit` closures in the files of F2 | decision 1 |
| F8 | Nobody asks about quiet hours, though the setting exists | `Notifier.php` l.30 says "the caller decides"; no caller does | decision 11 |
| F9 | Nothing ends old rows: `message_logs` (30 days by the setting), `notifications` (365), planned notices (30). `core:partitions` only makes months | `routes/console.php` l.40; `Core/Database/Partitions.php` | decision 40 |
| F10 | A complaint or a chat with a history can **never** be deleted, not even after its years: the delete meets the append-only guard of the history | 001010 l.150 to 168 | 015020, 015025 |
| F11 | A complaint can be closed without an answer, can jump over every step, its text can be changed, and its own author can be the handler | 001010: CHECKs only for the topic, the state and the closing date | 015025 |
| F12 | Stars for a consult that never took place are accepted | 001010 l.113 to 138 | 015030 |
| F13 | The words of a review stand in plain text in the table while they wait, and nobody has looked at them yet | `reviews.comment` | 015030 |
| F14 | A task needs a person, but somebody who is locked out may have none; the same alert told twice makes two tasks | `support_tasks` | 015020 |
| F15 | One push address can stand on two logins: the phone of the mother, later used by the son, would show her messages to him | `device_sessions.push_token_enc`, no route yet | **WP-30**, with the first real address (Interfaces) |

**From other branches, read there:** the website with `SiteLinks::CONTACT_ROUTE = 'site.contact'` and its waiting list (`origin/wp/12-r4-join`, `tests/Feature/Web/SiteLinksTest.php` l.21); the redrawing of uploaded pictures (`origin/wp/18a-upload`, `Vault/Support/RedrawFunnel.php`). WP-12, WP-13, WP-16 and WP-23 are plans, not code.

## Database first

### What is added (6 migrations, dated so that they sort after WP-12 and WP-13)

The full draft stands in `H:/WORK/AZMION/wp08-scratch/p15/repair.sql`, the way back in `down.sql`. All times are `timestamptz(6)`.

**015000, `message_logs` becomes the one way out (15a).**

- NEW columns: `pot` (seven, decision 6), `circle` (who is asked again when it leaves: `login`, `side`, `side_payments`, `payer`, `critical`, `number`), `user_id`, `person_id`, `about_type` + `about_id` (what it is about, for "still true"), `once_key`, `notification_id` + `notification_at` (no FK, `notifications` is partitioned), `template_version`, `parts`, `attempts`, `again_after_unknown` (0 or 1), `due_at`, `valid_until`, `claimed_at`, `sent_at`, `delivered_at`, `reason`, `must_arrive`, `followed_up_at` (decision 7)
- **`provider` holds the `name()` of the service that took the message, and the database keeps no list of companies any more.** The CHECK asks only the form (small letters, digits, `_`, 2 to 40) and that a mail service never stands on an SMS or the other way round. So a new SMS company needs no migration. It is written when the row is taken and does not change while the row is `sending` or later. The draft `repair.sql` (l.26 to 32) still has the old closed list; the build follows this line
- NEW service `practice` for SMS. The channels stay `sms` and `email`; WP-30 adds `push`
- States: `queued`, `waiting` (needs `due_at`), `sending` (needs `claimed_at`), `logged`, `sent`, `delivered` (with its time), `failed` and `skipped` (with a reason), `unknown`
- `to_hash`, `to_masked` may be empty while a row waits (the number is read when it leaves); `body_enc` may be empty (codes, erased people)
- CHANGED `message_logs_receiver_check`: a row needs a login or a number, except one that is `skipped` and has a person. That is a message about a held person whose reader was erased (decision 9); a page that lists messages must bear an empty receiver.
- NEW trigger `message_logs_guard`: states move only as decision 2 says, also from `sending` back to `waiting` after "later" (the draft does not know this step yet); receiver, channel, key, circle and pot never change; address and text are fixed once the row was taken

**015005, `notice_keys` and `sms_day_pots` (15a).** `notice_keys (key PK, created_at, keep_until)`: one row per thing that may happen once. `sms_day_pots (day, pot) PK, parts, messages, refused, told_at`.

**015010, planned notices (15a).** The UNIQUE of `scheduled_notifications` takes `user_id` in; NEW `person_id` (FK, CASCADE).

**015020, support (15b).**

- `support_threads`: `last_message_at`, `last_side`, `first_reply_at`; one open thread per login and kind
- **The alarm, the same three columns on chats, complaints and contact messages:** `urgent_at`, `urgent_seen_at`, `urgent_seen_by`; a CHECK: "seen" is never older than the danger word
- `support_tasks`: four more kinds (`critical_alert`, `locked_out`, `undelivered`, `danger_message`); NEW `user_id`; a task names a person, a login or a contact message; `source_type`, `source_id` with UNIQUE (`kind`, `source_type`, `source_id`); `done_at`, `done_by`; no end without a word about what happened
- NEW `contact_messages`: `number` (`MSG-2026-000012`, from a sequence), topic, name, phone or mail (one is needed), words (all encrypted), phone as a hash, `video_id`, state, handler, due date; "done" and "spam" need a word
- **One question before anything of a case is deleted, `support_case_may_go()`:** the door `dorodi.support_retention` is open, the case ended more than a year ago, and no legal hold stands on the person, on the consult, on the person of the login that filed it, or on whoever has the phone number of the sender (contact page). A contact message that is no complaint asks about the hold too. The door of the sample reset opens only for a sample login. The guard of the parent row and the guard of each line (`support_messages`, `complaint_events`, `complaint_statements`) ask the same question; UPDATE of a line is refused always
- `otp_codes` takes the purpose `alarm_phone` (decision 34)

**015025, complaints (15b).**

- `complaint_number_seq`; `about_doctor_id`, `about_user_id`, `contact_message_id` (UNIQUE), `clinical`, `resolved_at`, `reopened_count`, `late_told_at`; topic `staff_conduct`; an answer is needed to end
- `complaints_guard`: a new one starts as `open`; what was filed never changes; the steps; the date changes only with a reopening, and each reopening is counted; **the handler is not a party:** not the one it is about, not the doctor of its consult or booking (also when no field was filled in), not the one who filed it; each also not with another login on the same number
- The same guard fills `about_doctor_id` from the consult or booking at filing, unless this doctor is the one who files. **A consult or booking that was missing can be added once:** only by the medical lead or an admin, with its line, only a visit of the same person; then the field is filled and the handler is asked again
- From the contact page only an admin or the medical lead opens a complaint, and `description_enc` must be the kept words, letter for letter
- `complaint_events.changed`: the names of the fields a line stands for. **Asked at commit:** the newest line names the state the complaint is in; topic, "clinical", date, the person it is about, handler and answer have changed only with a line of the same transaction that names them; an answer is kept in its line; "clinical" goes back to no only by a medical lead or an admin. A party writes no line; only whoever filed it writes lines that the person sees, about the state and the new date (accept, reopen)
- `contact_messages_guard`: what was written never changes. A complaint there ends as a real complaint, or as spam by an admin; only an admin or the medical lead takes it; it leaves only by retention
- NEW `complaint_statements`: one question, one answer, then frozen

**015030, reviews (15c).**

- `doctor_id` (filled by the guard from the consult), `comment_enc` (what was written), `comment` holds only published words, `words_left_out` (why only the stars), `taken_down_at`, `counted_at`, state `withdrawn`, stars needed from the patient's side
- `reviews_guard`: the consult is closed, began, ended and was completed; a new one waits; only the doctor of the consult writes the doctor's side; nobody rates themselves; stars, words and author never change; public words come only together with the approval and can only go away again; a person decides, never the author or the doctor, also not with another login on the same number
- NEW `doctor_ratings (doctor_id PK, reviews, stars, changed_on)`: the public number (decision 38)
- Words that stand in `comment` today are moved into `comment_enc` by the migration, encrypted in PHP, 500 at a time

### Every real query and its index

| # | Question | Index |
|---|---|---|
| Q1 | What must go out now, what hangs? (every minute) | NEW `message_logs_open_index (due_at, created_at)` where the state is open: only the few open rows |
| Q2 | Which message does the service mean? (always asked with the name of the company, because two companies may use the same number) | NEW `message_logs_provider_ref_index (provider, provider_ref)` |
| Q3 | What was sent to this number? | `message_logs_to_hash_created_index`, exists |
| Q4 | The messages of one notice; of one login (switch-off, limit per hour) | NEW `message_logs_notification_index`, `message_logs_user_index (user_id, created_at DESC)` |
| Q5 | Did this happen already? | primary key of `notice_keys` |
| Q6 | Which bookings start in this minute? | WP-12's index on the start of confirmed bookings; `BookingRemindersTest` reads the plan of the query |
| Q7 | Which planned notices are due? | `scheduled_notifications_pending_fire_index`, exists |
| Q8 | My notices, newest first; how many unread | `notifications_user_created_index`, `notifications_unread_index`, exist |
| Q9 | Alarms nobody has seen (chat, complaint, contact page) | NEW `..._urgent_index` on each of the three, only the unseen rows |
| Q10 | My open thread; the inbox by time | NEW UNIQUE `support_threads_one_open_unique (user_id, kind)`; `(status, created_at)`, exists |
| Q11 | Tasks by time; complaints by date | `(status, due_at)` on both, exist |
| Q12 | Complaints about this doctor (admin) | NEW `complaints_about_doctor_index` |
| Q13 | Is there an open complaint about this consult or booking? (recordings, the doctor's share) | `complaints_consult_id_index`, `complaints_booking_id_index`, exist |
| Q14 | Published words of a doctor; the number for one page of doctors | NEW `reviews_doctor_public_index`; primary key of `doctor_ratings` |
| Q15 | Reviews that wait; those the monthly count has not seen | `reviews_pending_index`, exists; NEW `reviews_uncounted_index` |
| Q16 | Contact messages by time; how many from this phone today | NEW `(status, due_at)`; `(phone_hash, created_at DESC)` |
| Q17 | Which consults were closed half an hour ago? ("How was your consult?") | NEW `consults_closed_at_index`, only closed ones |
| Q18 | Which messages that must arrive ended without a task yet? (every minute, 7) | NEW `message_logs_follow_up_index`, only those rows |
| Q19 | Which rows still name a login or a person who is erased? (every night) | none. Tried with 300,000 logins and as many messages and notices: 0.07 to 0.1 s for each question about the login without an index, 0.01 to 0.03 s with one; once a night that is not worth it. By person the messages and notices are read from end to end, as in every erasure |

### Tried on a real database

On 24 and 25 Dec 2026, database `dorodi_test_p15` (PostgreSQL 18.7, all 102 migrations of f0a44c75), scripts and outputs in `wp08-scratch/p15` (draft 1: `trial2.txt`; the draft as it stands here: `trial6.txt`):

- **As built today:** 19 tries, 13 accepted, among them the holes this plan closes. **With this draft:** 141 tries, all as expected, 34 of them for A3, B1, B2, B4 and B5 of review R2: each good row goes in, each bad one is refused, by the guard we meant.
- **There and back:** up, down, up on empty new tables gives the same schema each time.
- **Two real connections, READ COMMITTED:** N1 to N4, N14, N15, and of N8 "one gives the case to a colleague while another writes that it is about that colleague". M12 was a real circle: with the task inside the taking step both wait for each other; with the task after the commit nobody waits.
- **M7, with one real `sample:reset` on 69 sample people, an open complaint and an open chat:** with draft 1 the reset fails at the chat; with this draft it runs, a second seed runs, and a real complaint is refused at the same door.
- **The 28 SMS texts of today:** in Bangla 13 fit into one part, 8 need two, 7 need three; in English 22 and 6. 15a shortens those of three parts where nothing important is lost.
- **Not run:** REPEATABLE READ; the races N5 to N7, N9 to N13 except M12's circle; the way back with rows; the PHP step that encrypts old review words; the speed of any index except Q1, Q2 and Q18 (150,000 messages, under 0.1 ms). No test suite of the repository was run: there is no code.

### The way back

| Migration | `up()` checks first | `down()` |
|---|---|---|
| 015000 | nothing; old `failed` rows without a reason stay (the CHECK is `NOT VALID`) | stops while there are new services, new states or rows without a number or text |
| 015005 | nothing | drops both tables; they hold no words and no money |
| 015010 | nothing: the new rule is wider | stops when two logins have the same reminder |
| 015020 | two open threads of one login: stops with the ids | stops while there are contact messages, new kinds of tasks, tasks without a person |
| 015025 | a complaint handled by somebody it is about, or by its author: stops with the ids | stops while there are statements, `staff_conduct` or lines that name fields |
| 015030 | reviews of consults that are not closed: stops with the ids (sample rows are made again) | stops while there are kept words or withdrawn reviews |

### What breaks as we grow

Start: 100 consults a day (spec/02 section 19). About 0.5 million notices and 0.3 to 0.4 million messages a year.

| | 10 times | 100 times |
|---|---|---|
| `message_logs`, kept 30 days | about 0.3 million rows: nothing | about 3 million rows in at most 2 to 3 months of partitions: the open index stays small, the nightly end takes about 100,000 rows, in batches |
| `notifications`, 365 days | 5 million: nothing | 50 million; the unread number reads up to 13 months of a small index for each page: keep it in the cache and clear it when a notice comes or is read |
| Reminders at the full hour | some hundred in one minute: nothing | consults start at full and half hours, so thousands in the same minute. **First thing that hurts: the speed the SMS service allows.** The queue `messages` stands alone, `urgent`, `critical` and codes do not wait behind it, and `sms.per_second` keeps us under that speed (2). Then: more workers, and the hour reminder sent over the 5 minutes before its mark |
| `sms_day_pots`: one row per pot that every SMS writes | nothing | some 20 writes a second on one row, each under a millisecond: fine. Above that: 8 rows per pot and their sum |
| Support by people | 10 times the chats need people, not code | the AI helper (WP-21) answers first, a person second |
| Cost of SMS | about 2,000 a day | about 20,000 a day: the pots must be raised on purpose, which is the moment to talk about the price |

## Decisions

### One way out (15a)

1. **Every SMS and mail is first a row in `message_logs`, then it is sent.** The row is the order, the state and the proof in one. The Notifier writes the notice and its rows in one transaction; a job is told after the commit. If that job is lost (the server stops between the two), `messages:run` finds the row within a minute. The word "sent" is written only when a service took the message.
   - The nine files that call `SmsSender` themselves (F2) change to `Outbox::sms(...)`: a row, a job, no waiting in the web request. **Where the next step depends on the answer they use `Outbox::smsNow()`:** the same row, but the caller waits and gets the state. Only `sent` counts as handed over; `unknown`, `skipped` and `failed` do not. All of these run in a job. The table "The 28 SMS of today" names each one. **Who tries again:** the row, once (2). The job of the next run first looks for its last row of this text for the same case: `sent` in the meantime: it writes `owner_warned_at` or `last_notice_at` with that time and sends nothing; still open: it waits; else it writes a new row. The key of these texts names the run.
   - `LogChannel` becomes the practice channel: allowed only in `local` and `testing`. Elsewhere, without a real service, the row ends as `skipped` with the reason `no_service`. Never "sent".
2. **Sent once: take, send, write.** Three steps, and no database lock while the service is asked:
   - *Take:* `UPDATE message_logs SET status = 'sending' ... WHERE id = ? AND status IN ('queued','waiting')`, with all the questions of decisions 5 to 13 in the same short transaction. One worker wins; the other gets no row.
   - *Send:* at most 5 seconds to connect, 15 in all; the job may run 40 seconds, the queue waits 90. The number of our row goes along as our reference, so the service can recognise a second try, if it knows how.
   - *Write:* a clear "no" (wrong number, no credit, no connection made) is tried again after 30 seconds, 2 and 10 minutes, or ends as `failed`. **Silence after we sent it is `unknown`:** time over, connection broken, answer unreadable, error 5xx.
   - **"Later" is not a "no".** When the service says that we are too fast, the row goes back to `waiting`, due after the seconds that the service names, else after 5. It uses up none of the tries and takes no parts from the pot a second time; `valid_until` still ends it.
   - **A brake of our own, NEW `sms.per_second`** (0 to 1,000; 0 = no brake, the default, because no company is chosen yet). It is asked before a row is taken, one count in Redis for all workers. Only the pot `normal` waits for it; codes, `critical`, `urgent` and `night_alarm` are counted and go at once. The number comes from the contract with the company.
   - A worker that dies leaves `sending`. After 2 minutes (**`urgent`, `critical` and `night_alarm`: after 45 seconds**, by a second job that is told when the row is taken) we ask the service by our reference, if it can answer that. Else the row becomes `unknown`.
   - **`unknown` is not sent again.** Exception, held by the database: the pots `urgent`, `critical` and `night_alarm`, once, counted in a column of its own.
   - **A code that ends as `unknown` is kept.** `DeliverCode` does not run again, because a second run makes a new code and voids the one that may be on its way. After a clear "no" it runs again as today.
3. **The same event told twice makes one notice.** NEW table `notice_keys`: who sends names a key (`booking.confirmed:{booking}:{start}:{login}`). It is written in the same transaction as the notice; if it is there already, nothing happens. For reminders and everything that comes from an event it is a must; a test reads the listeners.
   - **One key per step:** the Notifier adds the channel to the key, so an SMS that comes later than its notice is not swallowed by it. `Notifier::notify()` gets `once:`, `validUntil:`, `notBefore:` (holds the SMS, never the notice in the app; its job starts at that second, not with the minute job) and `about:` (type and id, for 13).
   - **The key is freed** when the message ends as "not true any more" (13), in the same transaction. So a consult that is moved away and back gets its reminder.
4. **The door for an SMS service.** Contract `Core\Notify\Sms\SmsGateway`: `send(SmsMessage $m): SmsAnswer` (accepted with a number, refused with a word, unknown, or **later** with the seconds to wait), `ask(string $ourReference): ?SmsAnswer`, `name()`. `SmsSender` stays the only class that uses it.
   - `SMS_GATEWAY=off` (default), `practice`, later the name of a real one. `practice` works only in `local` and `testing` with sample mode on; elsewhere the application refuses to start with it. The guard for sample numbers stays in front of all of them.
   - **After a change of the company** new messages go to the new one, and `ask()` goes to the one whose name stands on the row. `SmsBinding` finds a service by its name, so the class and the password of the old company stay for 30 days, until its last row has ended.
   - The practice service has numbers with a meaning: arrives, never arrives, refuses, answers late, breaks the line, says "later". It can also be told a speed (`SMS_PRACTICE_PER_SECOND`), above which it says "later" to everybody, as a real one does.
   - **Delivery reports** come with the real service: each one signs them differently. Here are only the states (`delivered`, and `failed` after `sent`).
5. **How long a text is.** `SmsLength` counts as the standard does: all letters in the GSM alphabet: 160 in one part, else 153 per part (`^ { } [ ] ~ \ | €` count two and are never cut in half). One letter outside it, so any Bangla letter, and the whole text counts as 70, else 67 per part, in UTF-16 units: an emoji counts two. The number is stored in the row; if the service reports another one, that one counts.
   - Every published text of the pots `normal` and `critical` must fit into **one** part with the longest values it can get. Publishing a longer one needs a tick "this costs N parts". A test holds our own texts to it.
   - **No text holds our name as letters.** It is always `{brand}` (`brand.name_en`, `brand.name_bn`), so a new name is in every message at once. When somebody changes the name, all published SMS texts are counted again with the new one, and the dialog says before saving: "With this name N messages need more than one SMS. They cost more: ..." with the list and the number of parts. **It is a warning, not a refusal** (`ConfirmWarning`, as for the token value): the messages go on, in two parts, until somebody shortens them.
6. **Seven pots, each with its own ceiling per Dhaka day** (`sms.daily_parts`). One UPDATE with the ceiling in its WHERE takes the parts, so two workers cannot pass it together. **One pot never takes from another. `code_staff` only alarms and never refuses.**

   | Pot | Parts a day | For |
   |---|---|---|
   | `code_staff` | 300, then an alarm | codes for logins of doctors, staff and partners |
   | `code_known` | 2,000 | codes for numbers with a patient login |
   | `code_new` | 700 | codes for all other numbers |
   | `critical` | 200 | a dangerous value, nothing else |
   | `urgent` | 500 | "your doctor is calling", warnings about the account, money that leaves the wallet |
   | `night_alarm` | 100 | the alarm for danger words (34), nothing else |
   | `normal` | 2,000 | everything else |

   Which code takes from which pot (`CodePurpose`, by the login that `DeliverCode` finds on the asked side):

   | Code | Pot |
   |---|---|
   | `staff_sign_in`, `alarm_phone`; `new_device`, `phone_change_old`, `phone_change_new` of a doctor, staff or partner login | `code_staff` |
   | `sign_in`, `pin_reset`; `new_device`, `phone_change_old`, `phone_change_new` of a patient login | `code_known` |
   | `sign_up`, **`doctor_sign_up`**, `phone_move_new` | `code_new` |
   | `caregiver_invite`, `consent_proof`, `assist_session` | `code_known` if the number has an active patient login, else `code_new` |

   - Full: `critical`, `urgent`, `night_alarm` and `normal` end as `skipped`, reason `day_limit`; the notice in the app is there. Staff are told once a day per pot, at 80 % and at the end; when `critical`, `code_staff` or `night_alarm` is full, all admins at once.
   - **At most 10 codes a day for one number** (NEW `rate_limits.otp_number_day`), all purposes together, counted like the 5 an hour of today: on every request, before anything is read about the number. This is also the ceiling of what `code_staff` can cost.
   - **A device that was signed in with this login before has its own count,** for the hour and for the day, and an empty `code_known` does not refuse it. So a stranger who types a doctor's number all day does not shut this doctor out. The proof is the trust token of WP-07 (`StartDeviceSession.php` l.87), never `X-Device-Id`, which anybody can invent. What stays: on a new device, or one that was signed out from the list of devices, the doctor waits until midnight. Such a number is shown to the admins.
   - **The code page never shows which pot a number belongs to:** as soon as `code_known` or `code_new` is at 80 %, the code page says the same sentence to every number: "Many people are asking for codes just now. If none comes in 5 minutes, please try again tomorrow or call us. In danger call 999." Said only to some numbers, it would show who has an account. From 80 % of `code_new` on an unknown number gets at most one code an hour.
   - **Per login** (`sms.per_person`): `normal` at most 5 SMS an hour and 12 a day; `urgent` counted for itself, 10 an hour. **`critical` and `night_alarm` are not counted at all** (plan-18 sends one per alert). Codes have their own limits (`rate_limits.otp_send`). Two workers at the same moment can make it one more; that is accepted, the pot is exact.
7. **A message that could not be delivered is not forgotten.** For the notices marked "must arrive" a task `undelivered` opens in the support inbox, one per notice, **but only for these reasons: `no_service`, `day_limit`, `person_limit`, `too_late`, `failed`, `unknown`.** Not when we did not want to send any more (person switched off, right taken away, sample, not true any more). The receiver is asked once more when the task opens and when somebody takes it: a caregiver who was removed is not called.
   - The task is opened **after** the commit of the message, by the minute job (it finds the rows by `must_arrive` and marks them with `followed_up_at`), never inside the taking step (circle of locks, race N13).
   - For a booking the office's call list of WP-12 shows it as well. `valid_until`: a message that is too late is not sent (`too_late`). A reminder ends at the start of the consult, "your doctor is calling" after 2 minutes.

**The 28 SMS of today** (`accounts.` = A, `security.` = S; none of them is held by `notifications.quiet_hours` except the two invitations):

| Text | Goes to | Pot | Needs the answer `sent` | Also to somebody switched off |
|---|---|---|---|---|
| A `deletion_accepted`, `dependant_...`, `removed_...` (3) | the person, the parents, the former parents | `urgent` | yes: else operations are told to call | **yes, third exception:** it is how that person hears of it at all |
| A `deletion_last_notice`, `dependant_...`, `removed_...` (3) | same | `urgent` | yes: `last_notice_at`; without it nothing is erased | **yes** |
| A `account_deleted` | the number kept from before the erasure | `urgent` | no, it is the last word | **yes**, there is no login any more |
| A `deletion_in_progress`, `removed_...`, `dependant_deletion_requested`, `deletion_kept`, `deletion_accept_undone` (5) | same as above | `urgent` | no | **yes** |
| A `phone_move_requested`, `phone_return_requested` (2) | the old number | `urgent` | yes: **`owner_warned_at` is written only by `sent`**, and the 24 hours of CR-33 count from it | yes |
| A `phone_move_decided`, `phone_move_old_number`, `phone_return_old_number`, `phone_move_refused` (4) | the number of that moment | `urgent` | no | yes |
| A `invitation_received` | the invited number | `normal` | yes: `sms_sent_at` | no: the notice waits in the app, as today |
| A `invitation_stopped` | the login with that number | `normal` | no | no |
| S `new_sign_in`, `pin_locked`, `phone_changed`, `own_second_step_reset`, `phone_change_not_me` (5) | the login; the last one the old number | `urgent` | no | yes |
| `staff.invite`, `staff.phone_changed_old`, `staff.phone_changed_new` (3) | the staff number | `urgent` | no | does not happen |

The first five rows also pass `EndMessagesOf` (9), the limit per login and an empty pot: they are counted, not refused. If no service takes them, the state says so and the step that needs `sent` waits. There are few of them. The sign-in code is no template; it stands in decision 6.

### Who gets it, and what it says (15a)

8. **Who is asked at the moment of writing, never remembered.** For a person: `PersonSide::userIds($personId, 'bookings')` of WP-12: the own login, else the managers of the family, and the caregivers who hold that scope now. `Shared` is a no.
   - A dangerous value has its own circle, that of plan-18 l.244: `Families::managersOfId()` and the caregiver who entered the value, while their link is live. Money goes to the login that paid, nobody else; **debts of the person** go to `PersonSide` with the scope `payments`, not `bookings` (plan-13 l.418, circle `side_payments`).
   - In the app: all of them. **By SMS: one login only:** the person's own login first, else the one who booked, if they are still on that list, else the first manager. "Must arrive" and the ring go to all.
9. **Asked once more when it leaves,** in the taking step of decision 2: is the login closed or erased, is the person switched off (`SwitchedOffPeople`), **is this login still in the same circle** (Core contract `MayStillHear`; the column `circle` says which question: `side` asks `PersonSide` again with the scope `bookings`, `side_payments` with `payments`, `critical` the circle of plan-18, `payer` "is this the login that paid", `login` and `number` nothing more), is it sample data, is the reason still true (13). Any "no" ends the row as `skipped` with a word.
   - Not `PersonAccess::basis()`: it also says yes to somebody with whom a grown child only shares some papers.
   - Exceptions: `security.` always goes; `accounts.` about a child goes to its parents; and the rows marked "yes" in the table above.
   - What stays: between this question and the service lie some seconds. Not solved.
   - When an account is switched off or erased, `EndMessagesOf` sets its open rows to `skipped` in the same transaction, except the rows marked "yes". At an erasure the rows without a number are deleted; in the others the text and the login are emptied, and the masked number stays until its 30 days are over, as plan-08 decided.
   - **A row about somebody else who is under a legal hold** (decided by the lead, 28 Dec 2026): it loses only what belongs to the erased login (the login, the sealed number, the link to the notice) and does not leave any more. Person, thing, text, template and times stay until the hold ends; then `messages:end-old` takes the row by its age like any other. The report counts it as kept, with that reason. Why: else a caregiver could make the messages about a held patient unreadable by deleting their own account. When nobody answers for the holds, everybody else counts as held. The erased person is under no hold: that blocks the erasure before.
   - **Notices and planned reminders of the erased login go all the same,** also about a held person. Why: they are the copy in the notice centre of a login that is gone, and what they tell stands on facts that the hold keeps elsewhere (the booking, the consult, the message).
10. **What a text may say.** SMS and the subject and body of a mail use only these values: brand, date, time, minutes, a code, a link, a sum of money (mail only), how many messages wait (staff only). **Not allowed there:** the doctor's name (a name leads to the speciality in one search), the speciality, the patient's name (it tells a shared phone whose consult it is), a medicine, a test, the title of a paper, words or the number of a complaint or a chat.
    - The list stands in code per channel (`NoticeRules`), and publishing a text with another value is refused with the reason. In addition the editor refuses fixed words: every speciality name in both languages, every generic medicine name of our list, and a list of words such as "test", "result", "pregnan". An admin reads it as well (19).
    - Links lead to the page behind the login (`OutboundUrl`), never with a token, except the freeze and the objection link of WP-07 and WP-08.
    - **No offers.** WP-15 has no key for advertising. A test fails when a key begins with `offer.` and its sender does not ask `ConsentStatus::allows()`.

**Which notice goes where** (`NoticeRules`; the column SMS is the answer to Question 1 and the default of the setting below the table). Every notice stands in the app.

| Notice | SMS | Mail | Pot | Held at night |
|---|---|---|---|---|
| PIN, number, device, payout account changed; money leaves the wallet | yes | yes | urgent | no |
| Your doctor is calling | after 30 s, if nobody has answered | | urgent | no |
| Dangerous value: a message is waiting | yes, must arrive | | critical | no |
| Consult confirmed | yes | | normal | no, they have just done it |
| Moved, cancelled by us, doctor cannot come | yes, must arrive | | normal | no, if the consult is before 12:00 of the next day |
| Reminder an hour before | yes | | normal | no, they chose the hour |
| Reminders a day and 10 minutes before | | | | |
| Money: paid, decided, given back, needs you | | | | |
| Our final answer to a complaint ("a message is waiting") | yes, once: 14 days run | | normal | yes |
| Answer from support, other steps of a complaint, "How was your consult?" | | | | |
| Doctors: new booking, moved, cancelled, shift | only if it starts within 24 hours | yes | normal | no |
| Staff: pot nearly empty, late complaint, late task | | yes | | |
| Staff: danger word | to the numbers of decision 34 | yes | night_alarm | no |

   **SMS on or off for each notice: NEW setting `notifications.sms_by_notice`.** Its default is exactly the column above, so nothing changes until an admin changes it.

   - **Can be switched:**

     | Key | Notice | Today |
     |---|---|---|
     | `booking_confirmed` | consult confirmed | on |
     | `booking_changed` | moved, cancelled by us, doctor cannot come | on |
     | `reminder_minutes` | a list: which marks of `reminders.before_consult_minutes` also go as SMS | 60 |
     | `payment` | paid, decided, given back, needs you | off |
     | `complaint_answer` | our final answer to a complaint | on |
     | `support` | answer from support, other steps of a complaint | off |
     | `doctor_booking` | doctors: new booking, moved, cancelled, shift (within 24 hours) | on |
     | `consult_without_prescription` | closed for a doctor, no prescription (WP-17) | on |

   - **Can never be switched off; the list stands in code (`NoticeRules::ALWAYS_SMS`) and the setting does not know their names:** everything about the account (also all of "The 28 SMS of today"), money that leaves, a dangerous value, a changed or cancelled prescription, a note before the first dose, "your doctor is calling". Sign-in codes are no notice. The alarm for a danger word follows its own list of phones (34).
   - The setting decides only yes or no. Pot, circle, quiet hours and what a text may say stay in code for all of them. `payment`, `support` and a reminder of a day are held at night when they are switched on.
   - **Off for `booking_changed`:** no SMS row and no task "undelivered"; the booking stands on the office's call list of WP-12 at once, and the dialog says so before saving.
   - A key that is missing in a saved value counts as its default, so a later package can add one. An unknown key is refused, and so is a mark that is not in `reminders.before_consult_minutes`. The dialog shows how many of these notices were written in the last 7 days, so the admin sees what it will cost.
   - "How was your consult?" is not in the list: it stays in the app only (T13).
   - 15a writes the SMS texts of the notices that are off today too, so that switching one on needs no programmer. Each fits into one part with the longest values:

     | Notice | English | Bangla |
     |---|---|---|
     | a day before | "{brand}: your consult is on {date} at {time}. Open the app." | "{brand}: আপনার কনসাল্ট {date}, {time}। অ্যাপ খুলুন।" |
     | 10 minutes before | "{brand}: your consult begins in {minutes} minutes. Open the app." | "{brand}: {minutes} মিনিট পর আপনার কনসাল্ট। অ্যাপ খুলুন।" |
     | `payment` | "{brand}: there is news about a payment. Open the app." | "{brand}: একটি পেমেন্টের খবর আছে। অ্যাপে দেখুন।" |
     | `support` | "{brand}: a message from us is waiting. Open the app." | "{brand}: আমাদের একটি বার্তা আছে। অ্যাপে দেখুন।" |

11. **Quiet hours, 23:00 to 07:00 in Dhaka** (`notifications.quiet_hours`), decided when the message leaves, not when it is written. Held means `waiting` until the end of the quiet time; if `valid_until` is before that, it does not go. The notice in the app is there at once. All times are Asia/Dhaka, dates DD/MM/YYYY, digits Latin (BR-12). The code uses the time zone's name, not "+6".

### Reminders (15a)

12. **A booking's reminder is not planned ahead. It is read from the booking.** Every minute, for each mark of `reminders.before_consult_minutes` (1440, 60, 10), one small question: which confirmed bookings start in exactly that window (`UpcomingBookings::between`)? Then `notice_keys` says whether this one had it. A planned one would have to be changed by every action that moves or cancels a booking, and the one forgotten action rings at the wrong time.
    - Key: booking + **start time** + mark + login. Moved to another time: a new key, so a new reminder. Passed to another doctor at the same time: no second one.
    - The window looks back 15 minutes (5 for the last mark), so a scheduler that stood still catches up; later than that a wrong "in one hour" would go out.
    - A booking made after the mark gets no reminder for that mark. Instant consults ("a doctor now") get none.
13. **Still true when it leaves?** Contract `StillTrue` per `about_type`; the owner of the thing binds it. A booking: still confirmed, still the start time the text was written for. **A ring: the doctor still waits in the open room, and the patient has neither come in nor declined** (WP-16 binds it). Not the 45 seconds of the bell (`calls.ring_seconds`): a second try after a stopped worker comes after 60 to 75 seconds and must still go out. "No" ends the row as `skipped`, `not_true_any_more`, and frees the key (3). The reminder ten minutes before is the "join soon" of plan-16, with the link to the waiting room.
14. **Cancelled in the last 6 hours, no money back (CR-36):** the reminder a day before says so in one neutral line inside the app, so nobody can say they did not know.
15. **The clock for everything else** (medicines, snooze): `reminders:run`, every minute, takes due rows of `scheduled_notifications` in batches of 500 with `FOR UPDATE SKIP LOCKED`, asks the owner of the thing through `ReminderSource::stillWanted(refId, userId)`, and hands them to the Notifier. Snooze makes a new row after `reminders.snooze_minutes`, at most 10 times. Who set the time of a medicine reminder wants it at night too: quiet hours do not hold it. WP-17 brings the first real source; here a test source stands in its place.

### Centre, texts, log (15a)

16. **One notice centre, one component,** for patients, doctors and staff. Newest first, cursor, 20 a page; unread number; open marks it read; "all read". A notice about a person the reader may no longer see shows only its title. The page updates by a small event on `private-users.{id}` (`notification.created`: id, type, title key, no text); without the live line it asks every 60 seconds.
17. **Push waits for the phone app (WP-30).** Here stands the contract `PushSender` with `available()`, which says no; a notice that asks for push gets `push_status = 'skipped'` and no row in `message_logs`. No address is stored, no route registers one. What WP-30 must bring: "Interfaces".
18. **Message log** (`/admin/message-log`, OPS and ADM, own permission): time, channel, text key, masked number, state, parts, reason. Search by a full number (it becomes a hash; the search is written to the audit log). **The text is not shown** outside sample mode, and a code is never stored outside sample mode at all: the row says "code".
19. **Texts (AD-37).** A content editor writes; **an admin publishes** (settings table of spec/08; the permission table lets both do everything today). NEW permission `support.templates.publish`. A preview shows both languages and the number of SMS parts. The rules of decision 10 are checked when saving a draft and again when publishing. Texts of `otp.` and `security.` must keep all their values. "Back to the old text" publishes the old version as a new one.
20. **Mail** for doctors and staff only; patients get mail only if they gave an address and the table says so. Plain text. Nobody has chosen a mail service: until then it ends as `no_service`, like SMS.

### Support (15b)

21. **Chat.** One open thread per login; a new message after "closed" opens a new one. Operations and admins see all threads (as the permission table says), nobody else does. The page shows the name, the thread, the masked number with "show" (audited), and **no way into the health records**: support staff have no right there (RL-11). Every opening writes an access log row. **Own side (word of main, 30 Dec 2026):** nobody of the office reads or answers a conversation, or works the call-back, of themselves or of anybody the family module knows near them; the list shows the row without a link and the refusal leaves an audit line without content. A danger word nobody has seen yet may be opened by anybody on duty, with a line of its own; after "seen" the rule holds again. When everybody who is active and holds the right to call is near that person, the own side may do the call-back (two of the office near the same patient, and nobody else: both may; one who is not near: neither), each step with a line of its own; the conversation stays closed to them.
    - **No files in the chat, from either side.** A photo sent here would be a health paper outside the vault, seen by people who may not see vault papers. The page offers "add it to my health records" instead. `file_id` stays unused.
    - **A chat or complaint that names a person asks for the right on this person every time.** Whoever has lost it (a mother whose child has an own login now, a removed caregiver) sees number, topic, state and their own words, but no newer answer, and cannot reopen. **The person themself, once they have an own login,** sees each complaint that names them: number, topic, state and our answers, not the words of the other person, and may go on with it. A chat stays with whoever wrote it.
    - What staff write is read by a person outside: links only from a fixed list of our pages. Closed by itself 7 days after our last answer (`support.auto_close_days`).
22. **Danger words, day and night.** Each message (chat, call-back note, complaint, contact page) is compared with the danger phrases that the medical lead has published (`danger_signs.ai_trigger_phrases_bn`, `_en`; NFC, small letters, without joiners). A hit never blocks the message. In the same answer the page shows the red emergency block with 999, the helplines and "nearest hospitals"; the row gets `urgent_at` and stands on top; the alarm of decision 34 goes out.
    - **The page never says that somebody was alarmed.** Above every field stands, before the first letter is typed: "We are not an emergency service. In danger call 999. We read messages from 09:00 to 21:00."
    - **Every hit counts for itself:** a second message "now he does not breathe" empties "seen" and rings again. A complaint marked "about my treatment" and a complaint of the contact page, whose words operations may not read, alarm the medical lead and the admins too, except one who is a party (30).
    - A word list misses things ("he does not wake up" in a dialect). That is why the line and the button 999 are always there. If no list is published, nothing is compared and the health page turns red.
23. **One work list for operations** (`support_tasks`, AD-18): care calls after a doctor's emergency action, call-backs, refund questions, critical alerts, undelivered messages, people who are locked out, danger messages nobody looked at. `OpenSupportTask` with a source (`type`, `id`): the same source twice gives one task. A task names a person, a login (doctors, staff and partners have no person) or a contact message. Each has a time by which it is due; done or "not reached" needs a word about what happened; "not reached" makes the next try after 30 minutes, three times, then an admin sees it.
    - **Call-back:** a thread of the kind `call_back` with its task. The person picks a time inside our hours, today or the next two days. The call shows our number only when `brand.support_phone` is set.
    - Somebody who is locked out has no login to write from: they use the contact page. Staff never unlock an account because of a call; they lead to the ways of WP-07 and WP-08.
24. **Critical alert (plan-18):** our listener on `CriticalAlertEscalated` opens a task (due in 15 minutes) and tells operations and the medical lead. The task shows no value and no name of the value: "please call", the name, the number.
25. **Chats, tasks and complaints are kept for 5 years** (`retention.support.years`) after the end (40).

### Complaints (15b)

26. **Filing.** Signed in: topic, words, if wanted one of the own consults, bookings or payments. The number `CMP-2026-000012` comes from a sequence. The answer is due after `complaints.resolve_days` (7), end of that day in Dhaka, written on the complaint, so a later change of the setting does not move it. First answer within `support.first_reply_hours` (24). If a consult or booking is named, the server writes its doctor into "about whom" in the same step. Everybody may file who may use the app, doctors too, also somebody who is a party: **whoever files never handles it and never reads the side of the staff,** but always their own words, our answers, and may accept or reopen. At most 5 a day per login.
27. **States.** The database has six, people see three: "received" (`open`), "in review" (`acknowledged`, `investigating`, `escalated`), "closed" with our answer (`resolved`, `closed`). `resolved`: our answer is out; the person says "good" or "not solved", or 14 days pass (`complaints.reopen_days`), then it is `closed`. Reopening goes back to `investigating`, with a new date; the third time an admin has to take it.
    - **Every step, and every change of topic, "clinical", date, handler, answer or of the one it is about, has its line in the history, or the database refuses the commit.** What was filed never changes. Each answer stays in its line. Lines are for the person or for staff only; the default is "staff only".
    - Late: red in the list, a notice to the handler one day before, to the admins on the day after, **never to a party** (30). If nobody is left, the health page shows how many, without a number or a name. Never closed by itself without an answer.
    - Money: the page has a button that leads to finance's refund request of WP-13 with the reason `complaint`. No taka moves here.
    - **The consult is found out later:** the medical lead or an admin adds it once, with a line. A wrong one cannot be taken back, so the page shows the visit and asks again. From then on it counts as if it had been named at filing: about whom, who may handle, recordings, share.
    - "Hand over to incident" sets `escalated` and sends `ComplaintBecameIncident(complaintId)`; WP-24 makes the incident.
28. **What an open complaint about a consult holds.**
    - *Recordings:* WP-15 binds `RecordingBasis`: "yes" for the person who handles it, and only if it is about the consult (`doctor_conduct`, `prescription`, `privacy`, `no_show`, `other`), never for a payment question. Until it is closed the recording is not deleted (plan-16 l.287). The person who files is told so on the form.
    - *The doctor's share* (spec/01 RT-44): WP-15 binds `EarningHolds::of(bookingId)` of WP-13: "yes" from the filing until our answer is out (`resolved`), for every topic, found by the booking or its consult. **Only until the release, 7 days after the consult:** what is `2110` by then is not held any more, neither by a late complaint nor by a reopening; finance settles that by a correction (plan-13 l.374). A complaint filed by the doctor of the consult holds nothing. The doctor's page shows only sums, "ready" and "still waiting" (plan-13 decision 37); who asks gets the answer from finance.
29. **The doctor's side.** Staff write a **question** to the doctor, a text of its own; the complaint itself is never shown (`complaint_statements`). The doctor sees: a question, a date by which to answer, a text field. If the question cannot be answered without knowing the consult, only the medical lead or an admin may tick "name the visit", with a warning: from the visit the doctor knows the patient. (Question 3)
    - **What this cannot hide:** on a day with one or two consults a doctor can often guess from the question alone. The page tells the writer how many consults the doctor had that day.
    - The doctor sees no sign of a complaint in the patient's record or booking, and none of our lists for doctors counts them. An admin sees the count per doctor.
    - Fair to the doctor: nothing is decided about their work before they were asked and had 3 days; the page asks the handler to confirm it.
30. **Who reads a complaint.** Operations: all, except the kinds below. The shift supervisor: those of their own shift. The medical lead: those marked "clinical". The mark is set by the person who files ("it is about my treatment") or by staff; **from then on operations see number, topic, state and date, but not the words.** The permission table says operations see everything; we are stricter here (spec change).
    - `staff_conduct` and `privacy`: admins only.
    - **A party neither lists, nor reads, nor handles it on the side of the staff.** Party is: the one it is about, **the doctor of its consult or booking from the first second, whether or not a field was filled in,** and the one who filed. Asked by login **and by the number:** a supervisor is a doctor, and a medical lead may have a doctor login on the same phone. The policy asks it for every list, page, search, notice and for the list of decision 31 (`ComplaintParties`), the database for the handler and every line.
    - A complaint about the only admin has no reader: launch gate, a second one is named.
31. **What we can show the regulator:** number, topic, date, first answer, end, days, reopened or not, without a name, as a list from the admin page. The BMDC guideline asks for "a proper mechanism ... to address any queries or grievances" (7.5).

### Public pages (15b)

32. **Contact page** `/{locale}/contact` (`site.contact`), no login: topic (question; complaint; "I am shown in a video and do not want it", with the video; my data; other), name, phone or mail, words up to 2,000 letters. For a complaint about an own consult it leads to the login first, and still takes the words if they do not want to.
    - It answers everybody with the same sentence and the number `MSG-...`. **It sends nothing to the number typed**, or somebody could have us pay for SMS to strangers. A person of ours calls back.
    - **Topic "complaint": only admins and the medical lead see the words, the name and the phone,** also after it became a real one. Operations see that one waits: number, topic, date. We cannot know whom it is about, so nobody else reads it. If operations find a complaint under another topic, they hand it to the admins with one button.
    - **"Make it a complaint"** (admin or medical lead) opens a real one: own number `CMP-`, date, history, all guards. The kept words are taken over letter for letter; "about whom" is a question of its own: a doctor, one of our people, nobody named. All other admins get a notice, also of "spam". For the topic "complaint" it is the only way to "done", and "spam" needs an admin; for the others it can be used. Whoever presses counts as the one who files, and may handle it; whoever has the number of the writer may not. The writer hears the answer by a call or a mail, and the line of the history says when; **no notice and no SMS for the one who files goes out,** it would reach our own staff.
    - Limits: 5 an hour per address, 3 a day per phone number (as a hash), both with one and the same answer, so nobody learns whether a number has written, a field that people do not see and machines fill in. No outside "are you human" service.
    - "Shown in a video" goes to the top of the list and opens `/admin/videos/{video}` of WP-23. Topic "my data": nothing is told or deleted before the caller is checked (WP-08's page does that).
    - The support phone comes into the footer when `brand.support_phone` is set. Rows end after a year (`retention.contact_messages.days`), **complaints and what became one after 5.**
33. **Emergency page** `/{locale}/emergency` (`site.emergency`, WB-11) and `GET /api/v1/emergency-info`: 999 first, helplines, hospitals of one upazila, from the published lists through WP-12's `EmergencyHelp`. No login, no cookie, not limited per person beyond `public`. Cached one hour, and usable for 7 days when our server is away (`stale-if-error`). The number 999 stands in the page itself, not in the database.

### The night (15b)

34. **Who is woken by a danger word.** `support.alarm_phones`: 0 to 5 numbers with a name, on a page of its own, admins only with a fresh second step. A number counts only after a code that was sent to it has been typed there; the general settings page shows the list and cannot change it. **Empty list = nobody is woken,** and this page and the health page say so in red. They also say when a number belongs to a staff login that is closed.
    - The text, one part, in the language of the staff: "{brand}: {count} messages with a danger word are waiting. Open the support list." No name, no words. A pot of its own, `night_alarm`: 100 a day, which is 20 rounds to five phones.
    - **One brake for the whole house: one round in 10 minutes,** whoever wrote and through whichever door. One row of `notice_keys` (`alarm.round`) decides who starts it, in a job after the commit (race N14). The key of each SMS is round and phone, so all five get it, nobody twice. What comes between stands on top of the list and is counted in the next round.
    - **Anybody can set it off, also as a joke.** When half of the pot is gone, only one round an hour goes out, so 20 rounds last for more than 11 hours, the whole night.
    - Not seen after 15 minutes: one more round, under the same brake. **In the morning:** what nobody has seen becomes a task `danger_message`, due at the start of the opening hours (by day: in 15 minutes); when it is late, the admins get a notice.

### Reviews (15c)

35. **When.** Only for a consult that is `closed`, that began and ended, and that the doctor did not end as "could not be completed". The database reads this from the consult itself. One per consult and side. The question comes 30 minutes after it was closed (`reviews.ask_after_minutes`), in the app, once, not when a complaint about this consult is open. Possible for 30 days.
    - The patient's own login or a manager; not a caregiver (permission table), **never the doctor**: also not with the patient login on the same phone number (the database compares).
    - 1 or 2 stars: the page offers "do you want to complain? Then somebody answers you", beside the review, not instead of it.
    - No reward for a review: a test reads the token rules of WP-14. Staff cannot write one.
36. **Approval.** Three buttons: publish with the words; publish the stars only, with a reason (health detail, insult, names somebody); refuse (not about the visit, advertising, not genuine). **A fault of the words never takes the stars away.** **Nobody can change a word:** the published words are taken from the kept ones, never from the form. While it waits the words are encrypted.
    - Health details never go public, also when the patient wrote them about themselves. The list marks words from the danger list, medicine names and numbers with 6 digits or more.
    - **Few stars is not a reason to refuse, and waiting is not a way to hide.** The page for admins shows, per number of stars and per staff member: waiting (with age), refused, only stars, taken down. Older than 7 days and still waiting: a notice to the admins.
    - Neither the author nor the doctor decides about it, also not with a staff login on the same number.
37. **The doctor** sees the same as the public, no more: no name, no hint that one is waiting. No way to ask a patient for one or to answer one. The doctor's own words about the consult (DA-50) are a note for operations and the medical lead after approval, never public (G13).
38. **What is shown** when the switch `reviews.ratings_enabled` is on (default off, DR-17), on WB-05 and in the API: the average with one decimal, the number, and published words without a date. **Below `reviews.min_to_show` (5) reviews: nothing at all.**
    - **The number changes once a month, on the first, and only when 3 or more (`reviews.group_size`) have come or gone since the last time.** Words appear with the same step. Otherwise a doctor could read each new star from the change. The sums stand in `doctor_ratings`; `CountReviewsJob` is the only writer. Come = approved and never counted (`counted_at` empty); gone = `reviews` of the table minus the counted ones that are approved now. So a review that went is counted as gone once, and one that was approved again comes back with the next step. WP-19 may fill `doctor_daily_stats` for charts, but not for a day or a week in the doctor's sight.
39. **When a review goes.** The patient can take it back at any time: the words disappear at once, the stars leave the sum with the next step of decision 38. Account switched off (60 days): the words disappear, and are back when the person comes back. Erased: the words are deleted, the stars stay as a number that leads to a tombstone.

### Shared

40. **What ends, and who ends it.** `messages:end-old`, every night at 03:20, rows in batches of 1,000:

    | What | After | Who |
    |---|---|---|
    | `message_logs` | 30 days (`retention.message_logs.days`) | **WP-15** |
    | `notifications` | 365 days | **WP-15** |
    | `scheduled_notifications` | 30 days after their time | **WP-15** |
    | `notice_keys` | their own date (40 days) | **WP-15** |
    | `sms_day_pots` | 400 days; numbers only | **WP-15** |
    | `contact_messages` without a complaint | 365 days after the end | **WP-15** |
    | complaints, contact messages behind them, support threads, tasks, reviews | 5 years after the end | **WP-25**, through `SupportRetentionDoor` |

    - **Legal hold.** Rows with a person ask `LegalHolds` for the person; rows with only a login ask for the person of that login; everything from the contact page, also the complaint made of it, for the person whose login has the number of the sender. Where none of the three leads to a person, no hold can name the row, and it ends.
    - `SupportRetentionDoor` is the one class that may open the flag `dorodi.support_retention`. It asks `LegalHolds` first; the database asks again (`support_case_may_go`). An architecture test like `DoctorDoorsTest` holds it.
    - The two monthly tables lose rows by day, not whole months: with months a 30 day rule would mean up to 61 days. A month that is empty and over is then dropped (NEW `Partitions::dropEmptyBefore`; it refuses a month with a row in it).
41. **New settings (14)**, all with check, unit and text in both languages: `notifications.sms_by_notice` (json, the keys and defaults of 10), `sms.per_second` (int, 0, from 0 to 1,000), `sms.daily_parts`, `sms.per_person`, `complaints.reopen_days` (14), `support.open_hours` (09:00 to 21:00), `support.auto_close_days` (7), `support.alarm_phones` (empty; marked sensitive, so the audit log shows no number), `reviews.min_to_show` (5, from 3 to 50), `reviews.group_size` (3, from 3 to 20), `retention.contact_messages.days` (365), `rate_limits.support_write` (20 in 60 minutes), `rate_limits.contact` (5 in 60 minutes, per address), `rate_limits.otp_number_day` (10 in 24 hours, per number). The names of the three limiters go into `RateLimitShape::LIMITERS`.
    - The two that came on 26 December are global, `settings.edit`, count at once and are not sensitive. `notifications.sms_by_notice` asks for the PIN (class money, because it decides what we spend); `sms.per_second` does not.
    - Their names and sentences. `notifications.sms_by_notice`: "SMS for each notice", "Which notices also go out as SMS. Every notice stays in the app. Warnings about the account, money and medicines cannot be switched off." / "কোন নোটিশ SMS-এ যাবে", "কোন নোটিশ SMS হিসেবেও যাবে। সব নোটিশ অ্যাপে থাকে। অ্যাকাউন্ট, টাকা ও ওষুধের সতর্কতা বন্ধ করা যায় না।" `sms.per_second`: "SMS per second", "The most ordinary SMS we send in one second. 0 means no limit. Codes and urgent messages never wait." / "প্রতি সেকেন্ডে SMS", "এক সেকেন্ডে সর্বোচ্চ কতটি সাধারণ SMS পাঠানো হবে। 0 মানে সীমা নেই। কোড ও জরুরি বার্তা কখনো অপেক্ষা করে না।"
42. **New permissions (3):** `support.templates.publish` (ADM), `support.message_log.read` (OPS, ADM), `support.complaints.answer_own` (DOC and DUT, own questions). The others of module M09 stand in the matrix (`database/data/permission-matrix.php` l.693 to 758). A complaint and a chat are marked `touches_health_data` from now on.
43. **Data rights.** `SupportSection` answers the eight rows of the person-data map that name WP-15 (`database/data/person-data-map.php` l.112 to 119) and adds rows for the new tables and columns. Export: complaints with the lines for the person, chats, reviews; not our notes for staff, and not the doctor's answer (it is about the doctor). Erasure: planned notices and open messages go; complaints, chats and tasks stay for their years with a tombstone; the words of reviews go. An open complaint does not stop an erasure, but the person is told before (blocker `open_complaint` only warns).
44. **Queues.** `critical` (from WP-18b or 12b, whoever is first; else ours) for codes and the pots `critical`, `urgent` and `night_alarm`; NEW `messages` with a supervisor of its own for `normal`, so reminders never stand before a payment job. Minute jobs run in the scheduler and only hand out work. Health page: oldest row in `queued` older than 5 minutes, any `unknown` in the last hour above 20, a pot at 80 %, the danger list missing, no alarm number, late complaints that nobody may read (27).

## Threat model

| # | What could go wrong | What stops it | Test |
|---|---|---|---|
| T1 | An SMS on the family's phone tells an illness, a speciality, a doctor, whose consult it is, or that somebody complained | the fixed list of values per channel (10) | `WhatWeSendTest`: every published text of every key, filled with speaking values, is searched for each of them; a planted bad text is refused |
| T2 | A caregiver who was removed, a parent whose child has an own login now, or somebody with whom papers are shared, still gets messages | the same circle is asked when written and again when it leaves (8, 9) | `ReceiverTest`: removed between writing and sending; own login since; scope `bookings` taken away; `Shared` |
| T3 | A switched-off or erased person is written to; or the one message they must get is swallowed | same questions; the table of the 28 SMS | `SwitchedOffTest`; `DeletionTextsTest`: accept, last notice, end, for an adult with an own login; race N5 |
| T4 | A loop, or an angry user of our code page, sends thousands of SMS, or shuts everybody out | seven pots, limits per login and per number, a count of its own for a known device, one key per event (3, 6) | `PotTest`: a listener that fires 10,000 times; `CodesKeepGoingTest`: one day long 700 unknown numbers, 12 numbers of doctors, 400 of patients and those of all admins are typed by strangers; then another doctor and another admin sign in, and each flooded doctor, patient and admin from their own device; `doctor_sign_up` takes nothing from `code_staff` |
| T5 | The code page tells who has an account, by its words when a pot is empty | one sentence for every number (6) | `EnumerationTest`: same answer for known and unknown with each pot empty |
| T6 | Our own limits silence a dangerous value | own pot, no limit per login (6) | `CriticalAlwaysGoesTest`: five SMS sent, `urgent` and `normal` empty, the critical one goes |
| T7 | A number is moved to a stranger although its owner was never warned | `owner_warned_at` only by `sent` (1) | `OwnerWarnedTest`: no service, service silent, service refuses: the move cannot be approved; pot empty: the warning goes out all the same; a late "sent" is found by the next run and not sent twice |
| T8 | Somebody uses the contact page to make us pay SMS to strangers | the page sends nothing to the number (32) | `ContactSendsNothingTest` |
| T9 | Staff read codes or freeze links in the message log | texts are not shown; codes are not stored (18) | `MessageLogTest`: page, API and table searched for the code |
| T10 | Somebody reads other people's chats, complaints, notices | own ones only; the right on the person is asked every time (21); 404 for all others | `SupportIdorTest`: every route x stranger, other adult of the family, former caregiver who filed, mother of a child with an own login, doctor, partner, finance |
| T11 | A support worker looks around out of curiosity | access log row per opening; masked number; no way to the health records | `SupportAccessLogTest` |
| T12 | The doctor learns who complained and makes the patient feel it | the complaint is never shown; a question of its own; no sign in the patient's record or in the money (28, 29). **Not stopped: guessing on a quiet day** | `DoctorNeverSeesTest`: every console page and API answer of the doctor, also the earnings page, is searched for the number, the words, the name |
| T13 | A supervisor, the medical lead or a support worker reads or handles a complaint about themselves | policy and database, by login and by number, the doctor of the consult from the first second (30); the contact page only for admins and the medical lead (32). **Not stopped: an admin reads there what is about them** | `NoOwnJudgeTest`: filed a second ago, nobody has touched it, supervisor = doctor of the consult: not in the list, 404; consult added later; medical lead with a doctor login; support worker; list, page, search, late notice |
| T14 | A complaint is made to disappear: words, date, topic changed, one line deleted, "spam" on the contact page | guards, lines at commit, one question before every delete, legal hold (27, 32, 40) | `Wp15SchemaTest`, `RetentionDoorTest` |
| T15 | A sick person writes "chest pain" at night and waits for us | the red block in the same answer, the line above the field, 999 on every page, SMS to our people, the task in the morning (22, 34) | `DangerWordsTest`: all phrases, both languages, mixed spelling; list missing; second hit after "seen". `NightAlarmTest`: no number, five numbers (all five get it), never seen, 100 hits in a minute; **24 hours of danger words from the contact page and five logins: the last round is not before 11 hours, and the SMS of a ring and of a changed payout account still go out** |
| T16 | An alarm number belongs to somebody who has left, or a stranger enters one | decision 34 | `AlarmPhonesTest` |
| T17 | A hostile text: script in a chat, a formula in a list that is exported | shown as text only; exports quote every cell; no HTML in mail | `HostileWordsTest` |
| T18 | A review for a consult that never was; a second one; one by the doctor or their friends | guard in the database (35). **Not stopped: a friend who really books and pays.** Fraud marks of WP-25 may see many first consults from one device | `ReviewGuardTest` |
| T19 | A doctor presses a patient for stars or works out who gave them; staff polish the picture | the number moves once a month by three or more; nobody can change words; waiting, refused and taken down are shown to admins (36 to 38). **Not stopped: three equal ones, all with one star or all with five, can be read from the sum** | `ReviewModerationTest`; `RatingStepTest`: a doctor who reads the page every day for 60 days learns only sums of three or more; one that went is counted as gone once |
| T20 | A patient publishes their own illness | a person reads before publishing; "stars only"; marked words | `ReviewModerationTest` |
| T21 | A content editor writes a link to a foreign page into an SMS text | only `{{link}}`, filled by us; an address typed in the text is refused | `TemplateRulesTest` |
| T22 | Contact page flooded | limits, hidden field, 2,000 letters, no files (32) | `ContactFloodTest` |
| T23 | The live channel shows somebody else's events | `private-users.{id}` only for that login; the event has no text | `NoticeChannelTest` |
| T24 | The emergency page is down when it is needed | cached at the edge and in the browser; 999 in the page itself (33) | `EmergencyWithoutDatabaseTest` |
| T25 | Somebody saves money by switching off an SMS that protects a person | the fixed list stands in code, the setting has no key for it (10) | `SmsByNoticeTest`: each notice of the fixed list still sends with every key off; their names are refused as keys |

Not stopped here, said openly: somebody who holds the patient's unlocked phone; a mobile company that reads SMS; a person who photographs our screen.

## Lock order

WP-12's and WP-13's orders stay (person, login, slots, seat, booking, queue entry, consult, then money). Ours stands behind them, and no transaction of ours calls an outside service.

20. complaint or support thread or contact message, by id
21. task (`support_tasks`)
22. review, then `doctor_ratings`; a number that somebody is invited with (advisory lock `invite_sms:` and its blind index, InvitationTexts), after every row of the invitation
23. `notice_keys`
24. notice (`notifications`)
25. message (`message_logs`), by id
26. counter (`sms_day_pots`), always last and only for one short UPDATE

- One known exception: inside `SettlePayment` the notices of `ConfirmBooking` (23 to 25) are written before the last money rows of plan-13. No circle: the same key means the same booking.
- Asking about a person (`PersonSide`) takes no lock. A foreign key does: **a task is never written while a message is locked** (7).
- `EndMessagesOf` runs inside the switch-off of WP-08: person, login (theirs), then 25.
- Inserting a review reads the consult `FOR SHARE`: it stands before 22 like every consult.

**Races, each on two connections, at READ COMMITTED and REPEATABLE READ, both orders, seen red first with the wrong shape:**

| # | Race | What must be true |
|---|---|---|
| N1 | two workers take one message | one send |
| N2 | one event told twice at the same time | one notice |
| N3 | two messages, room for one in the pot | one goes, the pot is never above its ceiling |
| N4 | moved back to the old time while the old reminder ends as "not true any more" | the key is free, the reminder comes |
| N5 | taking a message against switching the account off | sent just before, or `skipped`; never `queued` for ever |
| N6 | reminder against moving the booking | the old time, at most, when the move commits after the taking; then the notice "moved" follows |
| N7 | publishing a review against the patient taking it back; the monthly count against both | taken back wins in both orders; no review is counted twice |
| N8 | closing a complaint against reopening it; two handlers take one; one gives it to a colleague while another writes that it is about that colleague | one order, each step with its line; never handled by the one it is about |
| N9 | two staff take one task | one has it, the other sees who |
| N10 | two first messages at once | one open thread with both |
| N11 | the patient answers the ring while its SMS is taken | no SMS once "answered" is committed |
| N12 | the look after 45 seconds against the worker that just came back | no second send; the late answer still moves `unknown` to `sent` |
| N13 | a "must arrive" message ends as `skipped` while its person is being switched off | nobody waits for the other (task after the commit) |
| N14 | two danger words at once, through two doors | one round |
| N15 | the consult is added while a colleague gives the case to its doctor | one of the two is refused |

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
| GET `/app/support`, POST `/app/support/messages`, POST `/app/support/call-backs`; the same under `/console/support` | `support.chat.use` | `support_write` for POST |
| GET `/app/complaints`, `/app/complaints/{complaint}`; POST `/app/complaints`, `/{complaint}/messages`, `/{complaint}/accept`, `/{complaint}/reopen`; the same under `/console/complaints` | `support.complaints.file`; own ones, and the right on the person (21) | `support_write` for POST |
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
| GET `/admin/support/contact`, `/{message}`; POST `/{message}/take`, `/seen`, `/hand-over`, `/complaint`, `/done`, `/spam` | `support.chat.answer`; topic "complaint" and `/complaint`: only admin and medical lead, the medical lead sees nothing else here; `/spam` on a complaint: admin | |
| GET `/admin/support/alarm-phones`; POST the same (sends the code), `/confirm`; DELETE `/{place}` | `settings.edit` | yes |
| GET `/admin/complaints`, `/{complaint}`; POST `/{complaint}/take`, `/seen`, `/notes`, `/topic`, `/visit` (adds the consult, once), `/reply`, `/clinical`, `/ask-doctor`, `/resolve`, `/escalate`; GET `/admin/complaints/list` (without names) | `support.complaints.handle` and the policy of decision 30 | |
| GET `/admin/reviews`; POST `/{review}/publish`, `/publish-stars`, `/refuse`, `/take-down` (15c) | `support.reviews.moderate` | |
| GET `/admin/message-texts`, `/{text}`; POST draft | `support.templates.edit` | |
| POST `/admin/message-texts/{text}/publish`, `/restore` | `support.templates.publish` | yes |
| GET `/admin/message-log` | `support.message_log.read` | |

**API `/api/v1`:** the names of spec/05 section M09 (l.362 to 391) on the same Actions, except `/me/push-tokens` (WP-30). `GET /doctors/{id}/reviews` gives an empty list also when there are too few. The admin routes are web only. `/webhooks/sms/{service}` is **not registered**; a test says so.

## Files that change (all NEW unless marked)

- `database/migrations/2026_12_24_015000`, `015005`, `015010`, `015020`, `015025`, `015030`
- Core: `app/Core/Settings/Checks/SmsByNotice.php`, `app/Core/Settings/Warnings/{BrandNameSmsParts,SmsByNoticeCost}.php`, `app/Core/Notify/{Outbox,NoticeRules,NoticeKeys,SmsLength,Pots,QuietHours}.php`, `Contracts/{MayStillHear,StillTrue,ReminderSource,PushSender}.php`, `Jobs/{SendMessage,LookAfterMessage}.php` (`SendMessage` takes the place of `DeliverNotification`, which stays as an empty shell for one release so that jobs on the queue end well), `Sms/{SmsGateway,SmsMessage,SmsAnswer,PracticeSmsGateway}.php`, `Console/{RunMessages,EndOldMessages,RunReminders}.php`; `Notifier.php`, `Channels/*`, `Sms/{SmsSender,SmsBinding,LogOnlySmsSender}.php`, `Database/Partitions.php`, `Queues/QueueName.php` MODIFIED
- `app/Modules/Support/`
  - `Actions/Notices/{ListNotices,MarkRead}.php`, `Actions/Texts/{SaveText,PublishText,RestoreText}.php`
  - `Actions/Chat/{WriteMessage,AnswerThread,CloseThread,AskCallBack}.php`, `Actions/Tasks/{OpenSupportTask,TakeTask,FinishTask}.php`, `Actions/Contact/{TakeContactMessage,FinishContactMessage,MakeComplaintOf}.php`, `Actions/Alarm/{AddAlarmPhone,RemoveAlarmPhone,SeeAlarm}.php`
  - `Actions/Complaints/{FileComplaint,MoveComplaint,ReplyToComplaint,AskDoctor,AnswerQuestion,AcceptAnswer,ReopenComplaint}.php`
  - `Actions/Reviews/{GiveReview,TakeBackReview,PublishReview,RefuseReview,GiveFeedback}.php`, `Support/{PublicReviews,RatingOf}.php`
  - `Support/{DangerWords,StaffAlarm,CaseNumber,OpenHours,ComplaintParties,SupportRetentionDoor,ComplaintRecordingBasis,ComplaintEarningHolds}.php`, `Reminders/{BookingReminders,StillConfirmed}.php`, `Jobs/{AskForReviewsJob,CountReviewsJob,ComplaintClockJob,AlarmClockJob,CloseQuietThreadsJob}.php`, `Listeners/*`, `Policies/*`, `DataRights/SupportSection.php`, `Http/*`, `routes/{web,console,admin,api,site}.php`; `README.md`, `SupportServiceProvider.php` MODIFIED
- MODIFIED, the nine senders of F2 with `RequestCode.php` (state of the pots, count per number, known device), `DeliverCode.php` (pot by purpose), `Core/Http/RateLimits.php`, `SendDeletionNoticeJob.php`, `WarnMoveOwner.php`; `Accounts/Support/StillMayHear.php` NEW (binds the Core contract); `Foundation/Support/CodePurpose.php` (`alarm_phone`)
- `app/Modules/Web/Support/SiteLinks.php`, `tests/Feature/Web/SiteLinksTest.php` MODIFIED (the contact line moves to "landed")
- `resources/js/pages/shared/notices/*`, `pages/patient/{support,complaints,reviews}/*`, `pages/console/{support,complaints,questions}/*`, `pages/admin/{support,complaints,reviews,message-texts,message-log,alarm-phones}/*`, `pages/website/{contact,emergency}.tsx`; `resources/js/kit/{notices/bell,support/not-emergency,reviews/stars}.tsx` with tests and gallery entries
- `config/sms.php` (names of environment variables only), `.env.example` MODIFIED; words `lang/json/{notices,support,complaints,reviews,contact,emergency,message_texts}/{bn,en}.json`
- MODIFIED shared lists: settings catalogue, permission matrix, person-data map, notice texts seeder, `horizon.php`, `routes/{console,channels}.php`, `config/core.php`, `seed_version`, menus, `SiteLinks`, architecture rows; NEW `database/sample/SupportSample.php`

### Shared files and their one owner

| File | Owner | When |
|---|---|---|
| Migrations, models, factories, contracts, `Outbox`, `SendMessage`, `Notifier`, `Pots`, `NoticeRules`, the nine senders | lead | step 1 of 15a |
| Route files with empty controllers, page types, architecture rows | lead | step 1 of each part |
| Settings, permissions, notice texts, `horizon.php`, `console.php`, `channels.php`, menus | lead | step 1 of each part |
| Each other file | the one group named below | step 2 |
| `person-data-map.php`, `DataRights`, `SupportSample` | the last group of each part | last |

## Order of work

**0. Before anything (lead).** WP-12a on `main`; Joy's "accept plan". One try, when an SMS service gives a test account, answer into `verify-WP-15.md`: a real Bangla text of 70 and one of 71 letters on two local phones.

**1. 15a, lead alone:** migrations 015000 to 015010, F1 to F9 each red first, `Outbox`, `SendMessage`, pots, keys, quiet hours, the practice service, the nine senders by the table of the 28 SMS, N1 to N6, N11 to N13, `KilledWorkerTest`. After this step every existing notice goes the new way and all old tests are green.

**2. 15a, side by side,** each in its own worktree with its own test database:

| Group | Builds | Files it owns | Test database |
|---|---|---|---|
| A `reminders` | booking reminders, the clock, the end of old rows | `Support/Reminders`, `RunReminders`, `EndOldMessages`, `Partitions` | `dorodi_test_wp15a_a` |
| B `centre` | notice centre on three sides, bell, live event | `Actions/Notices`, `pages/shared/notices`, `kit/notices` | `dorodi_test_wp15a_b` |
| C `texts-log` | texts, preview, parts, rules, message log | `Actions/Texts`, `pages/admin/{message-texts,message-log}` | `dorodi_test_wp15a_c` |

**3. Stitching, browser, verify, pull request** (lead). Bangla and phone width first.

**4. 15b:** lead: 015020 and 015025, F10, F11, F14, `OpenSupportTask`, `DangerWords`, the policies, N8 to N10, N14, N15. Then D `chat` (`dorodi_test_wp15b_d`): chat, call-back, tasks, admin inbox, the alarm. E `complaints` (`dorodi_test_wp15b_e`): file, handle, doctor's question, recordings, the doctor's share. F `public` (`dorodi_test_wp15b_f`): contact with "make it a complaint", emergency, footer. Last G `rights-sample` (`dorodi_test_wp15b_g`).

**5. 15c** (can wait without harm to safety)**:** lead: 015030, N7, `ReviewGuardTest`. Then H `reviews` (`dorodi_test_wp15c_h`): give, approve, doctor's words, public list and number, data rights.

Rules for every group: as in plan-WP-12 (red commit first, `slot.sh`, `Clock`, no edits in files of others). **No test ever calls a real SMS service.**

## Proof

`PHP <files>` = `php artisan test <files>` in the Docker image on the builder's own database, through `slot.sh light`.

| Check | Command |
|---|---|
| Each new rule refuses one bad row and lets one good row through; F6, F10 to F14 red on the old schema; up, down, up with rows | `PHP tests/Feature/Schema/Wp15SchemaTest.php` |
| **The worker dies at every point:** before the take, after it, after the send, before the write, after it. Never two for `normal`, at most two for `urgent`, `critical` and `night_alarm`, no row stays in `queued` or `sending`. A ring, with the real 45 seconds of the bell: the second try leaves within its 2 minutes, also after a clear "no" | `PHP tests/Feature/Notify/KilledWorkerTest.php` |
| Every answer of the service: yes, no, late, broken line, number wrong, "later" (back to `waiting`, no try used up, no parts taken twice, ends at `valid_until`); a code with `unknown` still works; the company changes between sending and asking: the old one is asked; two companies with the same number | `PHP tests/Feature/Notify/SendTest.php` |
| No row is locked while a service is asked | `PHP tests/Feature/Notify/NoCallInTransactionTest.php` |
| Letters and parts: 160, 161, 153 x 2, 70, 71, 67 x 2, `€` on the edge, an emoji on the edge, Bangla with joiners | `PHP tests/Unit/Core/Notify/SmsLengthTest.php` |
| Pots, limits per login, codes and dangerous values go on, same words for every number | `PHP tests/Feature/Notify/{PotTest,CodesKeepGoingTest,CriticalAlwaysGoesTest}.php tests/Feature/Foundation/EnumerationTest.php` |
| All 28 old SMS: receiver, pot, answer, switched off | `PHP tests/Feature/Notify/{OldSendersTest,DeletionTextsTest,OwnerWarnedTest}.php` |
| SMS by notice: the default equals the table of 10; each key on and off; the fixed list; a missing key, an unknown key, a wrong mark; `booking_changed` off puts the booking on the call list | `PHP tests/Feature/Notify/SmsByNoticeTest.php` |
| The name: no seeded text holds "Dorodi" or "দরদী" as letters; a longer name warns with the list and the parts and is saved; the next message carries it | `PHP tests/Feature/Notify/BrandInTextsTest.php` |
| Quiet hours at 22:59, 23:00, 06:59, 07:00 Dhaka; what is not held; too late | `PHP tests/Feature/Notify/QuietHoursTest.php` |
| Reminders: each mark once; moved earlier, later, away and back; cancelled; passed; booked after the mark; the scheduler stood still for 14 and for 16 minutes; bookings across midnight | `PHP tests/Feature/Support/BookingRemindersTest.php` |
| Who gets it: own login, two parents, caregiver with and without the scope, child since 16, payer, sample person; a task only for the six reasons | `PHP tests/Feature/Support/{ReceiverTest,SwitchedOffTest,UndeliveredTest}.php tests/Feature/Notify/SampleNeverSentTest.php` |
| What we send: all texts, both languages, all channels | `PHP tests/Feature/Notify/WhatWeSendTest.php` |
| N1 to N15 | `PHP tests/Feature/Schema/Concurrency/Wp15RaceTest.php` |
| Chat, danger words, the night, tasks (also for a doctor), contact, emergency | `PHP tests/Feature/Support/{Chat,Alarm,Tasks,Contact}` |
| Complaints: every step and every forbidden one, late, reopened three times, clinical, own judge, a party who files, the consult added later, from the contact page, doctor sees nothing, the share waits and comes, not after the release | `PHP tests/Feature/Support/Complaints` |
| Reviews: guard, approval, stars only, too few, the monthly step, switch off, switched-off author, erased author, rounding | `PHP tests/Feature/Support/Reviews` |
| Old rows end, held people's rows stay, nothing younger goes, an empty month is dropped, a full one is refused | `PHP tests/Feature/Support/{EndOldTest,RetentionDoorTest}.php` |
| `sample:seed`, `sample:reset`, `sample:seed` with open complaints and chats | `PHP tests/Feature/Sample/SampleDataTest.php` |
| Strangers, on every route; my data; every query uses its index | `PHP tests/Feature/Support/{SupportIdorTest.php,Rights,Index}` |
| 5,000 reminders for one minute: time until the last one left, written down; the same with a service that takes 20 a second, with the brake and without it: none is lost, none fails, a code sent in the middle does not wait | `PHP tests/Feature/Notify/Load/ReminderPeakTest.php` (own group) |
| Pages in each state, phone width, keyboard, screen reader words, Bangla | `npx vp test run --project browser resources/js/pages/shared/notices` (and `patient/support`, `patient/complaints`, `admin/support`, `website`) |

Then the whole `check.ps1`, by the lead.

Existing tests that change, by the lead, each with its reason, in `tests/Feature/Schema/SupportSchemaTest.php`: l.76 (one reminder per thing: now per login too), l.107 and l.118 (states and services of the message log), l.160 (topics, answer needed), l.211, l.237 and l.315 (cannot be deleted: now "only by retention"), l.323 and l.333 (tasks), l.355 to 383 (reviews need a closed consult). Then `tests/Architecture/DoctorDoorsTest.php` (new readers of the sample door), `tests/Schema/spec02-columns.json`, the pinned lists of settings, permissions and queues, and the tests that call `SmsSender` with a fake: the fake moves one step down to `SmsGateway`.

## Rollback

- **First step is always a switch.** For one kind of notice: its key in `notifications.sms_by_notice`. For all: `SMS_GATEWAY=off`. Messages end as `skipped`, notices stay in the app, the office calls. The public number of reviews has its own switch.
- **Code goes back, rows stay.** The old code does not send rows that wait: `messages:run --finish` empties them first, or a person reads the list.
- **A migration goes back only while its new words are unused.** Each `down()` first counts what the old rules could not hold and then stops with the number (table "The way back"). After real use the way back is a new migration forward.
- **An SMS cannot be taken back.** A wrong text: stop the pot, correct it, ask Joy whether a second message helps.
- After a restore of a backup `messages:run` sets every row whose `valid_until` or 24 hours are over to `skipped`, so that nobody gets yesterday's reminders.

## Risks

1. **No SMS service means no launch,** and until the phone app exists SMS is the only thing that reaches a person outside the page. The choice takes weeks: papers, sender name (3 to 7 working days by the providers' own words), a licence check. BTRC cancelled licences of such companies in 2025 and 2026 by press reports. Guard: choose early, and a second one.
2. **`unknown` loses messages on purpose** if a service often answers late. Guard: the count on the health page; for "must arrive" a task.
3. **The danger list is as good as its words,** and no doctor has signed it yet. **An SMS at night can be slept through.** Launch gates.
4. **An attack can still empty the pot of unknown numbers:** nobody new can sign up until midnight. With many known numbers of patients also `code_known`: then patients come in only from a device they have used before. Doctors and staff always come in, except one whose own number was typed 10 times that day, on a new device.
5. **Three plans we stand on are not code** (WP-12, 13, 16). If `PersonSide`, `UpcomingBookings` or `EarningHolds` look different in the end, we change at one place each.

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
| D9 | The average comes from `doctor_daily_stats` (spec/02) or from the reviews | the reviews, in monthly steps (38) |
| D10 | A complaint holds the doctor's share (spec/01 RT-44); plan-13 had no such rule | RT-44, through `EarningHolds` (28) |
| D11 | spec/01 section 7 plans booking reminders ahead (`ScheduleRemindersJob`); plan-12 l.688 offers a reader and events | the reader; nothing is planned ahead for bookings (12) |
| D12 | Store address and lowest version have two homes each (`app_versions`, settings) | not decided here: WP-27 |
| D13 | AD-61 "test mode only" (spec/06) and `GET /admin/message-log` for operations (spec/05) | two pages (18) |
| D14 | `reviews.comment` is plain text (spec/02), but may hold an illness until somebody has read it | encrypted until published (36); spec change |
| D15 | A "public complaint" starts on WB-13 (FL-21), but `complaints.raised_by` needs a login | a contact message that staff turn into a complaint (32) |
| D16 | A caregiver books and gets notices (plan-12), but may not rate (permission table) | both as written |
| D17 | spec/01 names other live channels than spec/05 | spec/05, the later list |
| D18 | The one planned reminder per thing (001000 l.61, spec/02) against several receivers (plan-12, plan-18) | per login (F6); spec change |

## Spec changes this plan carries

spec/02: the columns and tables of "Database first", no closed list of SMS companies in `message_logs.provider`, retention of `message_logs` in the growth table, `UNIQUE` of `scheduled_notifications`, `reviews`, `doctor_ratings`. spec/03: M09 (who reads clinical complaints, who publishes texts, three permissions). spec/04: FL-20 (three buttons, the monthly step), FL-21 and FL-22 (no files, the doctor's question, the line about the night, "make it a complaint"). spec/05: section M09 as in "Routes". spec/08: 14 settings in, one text corrected.

## Interfaces: what the next packages may rely on

What they promise us stands in the table of promises. Here only what is new for them.

- **Everybody who sends:** `Notifier::notify($user, $key, $values, link:, personId:, once:, validUntil:, notBefore:, about:)`. Add your key to `NoticeRules` (channels, pot, circle, quiet hours, must arrive, and for an SMS: "always" or its key in `notifications.sms_by_notice` with its default) and your texts to the seeder, our name always as `{brand}`; the tests tell you what is missing. No package calls an SMS or push service itself.
- **WP-12:** we read from `UpcomingBookings` the id, person, start, state and time of confirmation; its notices get `once:`.
- **WP-13:** adds its keys to `NoticeRules`, circle `payer`, for debts of the person `side_payments`; the two notices about money that leaves in the pot `urgent`.
- **WP-16:** the ring is **one call** for its two steps: `notify(..., 'call.ringing', once: ring id, validUntil: +2 min, notBefore: +30 s, about: ring)` writes the notice now and the SMS as a waiting row, each with its own key. WP-16 binds `StillTrue` for a ring with the words of decision 13 and writes `call_rings.sms_at` when our event `MessageSent(about)` comes, not before.
- **WP-17:** closes the consult (reviews begin to work); brings `ReminderSource` for medicines.
- **WP-18b:** its SMS and its notice go through the Notifier with the pot and the circle `critical`; we listen to `CriticalAlertEscalated`.
- **WP-19:** `OpenSupportTask::for('care_call', source, person, due)`; the page for questions to the doctor is in the console already.
- **WP-21:** `DangerWords::in($text)`, `DangerSignsNow`, and `WriteMessage` to hand a talk over to a person.
- **WP-24:** the event `ComplaintBecameIncident`; the numbers of complaints and reviews without names; cells below `reports.min_cell_size` (5) are theirs to hide.
- **WP-25:** `SupportRetentionDoor`, `Partitions::dropEmptyBefore`, the health lines, monitoring that wakes a person.
- **WP-27 to 31:** `/me/notifications`, `/support`, `/complaints`, `/emergency-info` (made to be kept on the phone). WP-27 decides D12.
- **WP-30, push:** binds `PushSender`; adds the channel `push` to `message_logs`; the routes `/me/push-tokens`. **It must bring:** one address belongs to one live login, with a UNIQUE over a keyed hash (F15); `DeviceSessionRevoker` l.60 already empties it at sign out; the same list of allowed values, because a lock screen is a shared screen (`notifications.lock_screen_detail`); a short life of each message. Checked on 24 Dec: in Firebase's current interface the field `token` is marked as deprecated, `fid` (installation id) takes its place.

## Three rows that WP-17 adds (carried over on 26 Dec 2026)

They belong into the table of `NoticeRules` and are built by WP-17 with their two new words for the circle. Rows 1 and 2 stand on the fixed list and can never be switched off; row 3 has the key `consult_without_prescription`, on by default (10). Numbers in brackets are decisions of plan-WP-17.

| Notice | SMS | Mail | Pot | Held at night |
|---|---|---|---|---|
| 1. Prescription changed or cancelled (`prescription.changed`, `prescription.cancelled`) | yes, must arrive | | urgent | no |
| 2. A note before the first dose (`prescription.note`) | yes, must arrive | | urgent | no |
| 3. Closed for a doctor, no prescription (`consult.closed_for_doctor`) | yes, must arrive | | normal | no |

- `{brand}` is the name of the app in the language of the text (5). With the name of today every SMS fits into one part: the Bangla ones have 63 to 65 letters (70 is the end), the English ones 91 to 107 (160). A Bangla name that is more than 5 letters longer than today's makes them two parts; then the dialog of the name warns and does not refuse.
- **Row 1.** Circle: NEW word `side_prescriptions`: `PersonSide` with the scope `prescriptions`, without anybody from whom this prescription is hidden; asked again when it leaves. Written inside the transaction. `about`: the version. `StillTrue`: the version named is still the newest one.
- SMS, English: "{brand}: a prescription in your account was changed. Open the app before the next dose. It shows for whom." and "{brand}: a prescription in your account was cancelled. Open the app before the next dose. It shows for whom."
- SMS, Bangla: "{brand}: একটি প্রেসক্রিপশন বদলেছে। পরের ডোজের আগে অ্যাপে দেখুন কার।" and "{brand}: একটি প্রেসক্রিপশন বাতিল। পরের ডোজের আগে অ্যাপে দেখুন কার।"
- In the app, English: "{person}: the prescription of {date} was changed. Look at it before the next dose." (or "was cancelled. Do not use it any more.") In the app, Bangla: "{person}: {date} তারিখের প্রেসক্রিপশন বদলানো হয়েছে। পরের ডোজের আগে দেখে নিন।" (or "বাতিল করা হয়েছে। এটি আর ব্যবহার করবেন না।")
- **Row 2.** Circle: NEW word `side_hidden_item`: `side_prescriptions`, and without anybody who may not see the hidden prescription. `about`: the version, never the hidden medicine. `StillTrue`: the version is still the newest one and the note is unread. Only for a serious pair or a double content.
- SMS, English: "{brand}: your new prescription has a note for you. Read it in the app before the first dose." SMS, Bangla: "{brand}: প্রেসক্রিপশনে একটি কথা আছে। প্রথম ডোজের আগে অ্যাপে পড়ুন।" In the app: the sentence of 17.
- **Row 3.** Circle: `side`. `about`: the consult. `StillTrue`: always. No sum in the SMS.
- SMS, English: "{brand}: the doctor gave no prescription. Open the app: it shows your money and a new booking." SMS, Bangla: "{brand}: ডাক্তার প্রেসক্রিপশন দেননি। টাকা ও নতুন বুকিং অ্যাপে দেখুন।"
- In the app, English: "{person}: after the call on {date} the doctor gave no prescription. Here you see your money and can book again." In the app, Bangla: "{person}: {date} তারিখের কলের পর ডাক্তার প্রেসক্রিপশন দেননি। আপনার টাকা ও নতুন বুকিং এখানে দেখুন।"
- More notices, all only in the app: signed, a line about a private medicine from a quiet pair (17), end of "until the next visit" (37), a report was answered; to the doctor: a report was sent.

## Questions for Joy

Three. If you say "default", we take the answer marked so.

1. **Which messages should also go out as SMS?** Every message always stands in the app. But until there is a phone app, only an SMS reaches somebody who is not looking at our page. Each SMS costs money.
   - (a) What matters on the day: consult confirmed, a reminder one hour before, consult moved or cancelled, "your doctor is calling", a dangerous test value, our final answer to a complaint, and everything that protects the account or the money in it.
   - (b) All of that, and also payments, answers from support, and a reminder the day before.
   - (c) Only the codes for signing in, "your doctor is calling", a dangerous test value, and what protects the account.
   - **Default: (a).** About 2 SMS for each consult, which is about 1 taka at the public prices of 3 December (0.28 to 0.64 taka for one SMS), codes for signing in not counted. With (a), somebody who wrote to support has to open the app to see the answer. (b) costs about double. With (c) many people will miss their consult.
2. **What should happen when somebody writes "chest pain" to our support at night?** In every case the page shows 999 and the nearest hospitals at once, and it says before the first word: "We are not an emergency service."
   - (a) Nobody of ours reads between 21:00 and 09:00. But a danger word sends an SMS to up to five phones of your people, which you name. If none of them looks, it is the first task in the morning. The patient is never told that somebody was woken, because we cannot promise that somebody wakes up.
   - (b) One person is on duty all night and reads everything.
   - (c) No message can be written at night. The page shows only 999 and the hospitals.
   - **Default: (a).** It needs phone numbers from you: **without them nobody is woken.** And nobody is woken until you have chosen an SMS company. (b) costs a night shift; you can change to it on the day the shift exists. With (c) somebody who is locked out or has a payment problem at 23:00 cannot tell us, and the sick person is not helped more than with (a).
3. **What does a doctor hear when a patient complains about them?**
   - (a) A question from us in our own words, without the name and without saying that a patient complained. Only the medical lead or an admin can add which visit it is about, if it cannot be cleared up without that.
   - (b) The complaint with the patient's name, at once.
   - (c) Nothing, until we have decided.
   - **Default: (a).** It protects the patient and still lets the doctor speak. It is not perfect: on a day with one or two patients the doctor can often guess who it was. With (b) patients will be afraid to complain. (c) is unfair to the doctor. We found no rule of the medical council (BMDC) that decides this.

**Told to you. Say no if you disagree:**

- T1. If a server stops in the middle of sending, nobody can know whether the SMS arrived. We do not send it again. Only "your doctor is calling", a dangerous value, the alarm for a danger word, and warnings about the account or money that leaves it are tried once more.
- T2. An SMS never names the doctor or the patient. A mother of three reads "your consult is today at 17:30" and opens the app to see whose it is.
- T3. SMS have a limit for each day, in seven shares: 2,000 normal ones, 500 urgent ones, 200 for dangerous values, 100 for the alarm at night, and sign-in codes: 2,000 for patients, 700 for new numbers, and for doctors and staff no end, only a warning to the admins from 300 on. You can change them. Every sign-in begins with a code. Somebody could empty a share for codes on purpose: then nobody new can join until midnight, or patients can sign in only on a phone or computer they have used before. Whoever is signed in stays so. One number gets at most 10 codes a day; a device that was signed in before has its own count. So a stranger cannot shut a doctor out, except on a new device, until midnight.
- T4. No pictures or papers in the support chat. Papers belong in the health records, which support people cannot open.
- T5. Support people read what was typed to them, not the health records. Each time one of them opens a chat, it is written down.
- T6. A complaint gets a first word within 24 hours and an answer within 7 days.
- T7. If a complaint is marked "about my treatment", only the medical lead and admins read the words. Nobody can read or handle a complaint about themselves, as soon as we know whom it is about; for the doctor of the consult that is from the first second. On the contact page we cannot know whom it is about, so only admins and the medical lead read it. **You need two admins:** a complaint about the only one could be read by nobody.
- T8. While a complaint about a consult is open, the doctor's share for that consult waits, but only in the first 7 days after the consult. After that the share is released, and if we decide for the patient, finance settles it with the doctor by a correction. If the doctor files the complaint, nothing waits. The doctor sees only sums, "ready" and "still waiting", not which consult. On a quiet day they may still guess.
- T9. Complaints and chats are kept for 5 years, notices and notes from the contact page for one year, the list of sent messages for 30 days.
- T10. Your people cannot change a review. They publish it, publish only the stars, or refuse it with a reason. A page for admins shows what waits and what was refused, and by whom.
- T11. A doctor with fewer than 5 published reviews shows no stars. The number changes at most once a month, and only when at least 3 reviews came or went, so a doctor can hardly work out who gave which stars.
- T12. When somebody deletes their account, the words of their reviews go and the stars stay in the average.
- T13. We ask for a review once, half an hour after the consult was closed, only in the app. No reward for one, ever.
- T14. A content editor can write a message text; only an admin can publish it.
- T15. No push messages to browsers. Push comes with the phone app.
- T16. You need an account at an SMS company before real patients can book. That takes weeks (papers, name of the sender). Look for two companies, not one.
- T17. Anybody can set off the alarm for danger words, also as a bad joke, even without an account. Your people's phones may ring for nothing: at most once in 10 minutes, and after ten times only once an hour.

## Not checked

- **No SMS service was asked or tried.** Prices and times are from our research of 3 Dec (R4, section 2). Whether local services keep our reference number or answer "did it arrive?" is unknown; a "no" only means more rows with `unknown`.
- 160, 153, 70 and 67 are from Twilio's pages and the article on GSM 03.38; the standard itself was not read. The first real invoice is compared with our count.
- The BMDC guideline was read only in our research (R5, line 31). We found no deadline and no form for complaints. Whether 5 years for chats are allowed under the new data law: for the lawyer.
- Whether a doctor can work out a complaint from the sums on the earnings page: that page is a plan, not code. Plans 12, 13, 16 and 23 were read as text (commits in the table of promises).
- What was not run stands at the end of "Tried on a real database".

## Gate

- [x] Review R1 in a fresh context, all 32 findings folded (table below)
- [x] Review R2 by the same reader, all 17 findings folded (second table)
- [x] The lead has read the lines changed after R2 (25 Dec 2026)
- [x] Joy: questions 1 to 3 as the default (26 Dec 2026); "Told to you" stands
- [x] Joy: "accept plan" (Joy, 26 Dec 2026, on "default, accept plan 13, 14, 15, 16 and 17": "default, make sure in future scaleable and changeable")
- [x] Joy's condition: it must scale and stay changeable. A fresh reader checked the plan on 26 Dec 2026, every finding is folded in or stands in "When we grow", the lead has read the changed lines. No answer of Joy changed
- [ ] WP-12a on `main` (for 15a), WP-10 on `main` (for 15b)

Before real patients (not before the build):

- [ ] An SMS service with a contract, a registered sender name, a delivery test on all four networks, and its class behind the door
- [ ] At least one alarm number of an admin or the medical lead confirmed (operations cannot read every complaint), and one test at night
- [ ] The danger list signed by the medical lead, with Bangla in both ways of writing
- [ ] All message texts read by somebody whose mother tongue is Bangla, on a locked phone
- [ ] People for support and complaints named, with hours that match the page, **and a second admin**
- [ ] The support phone and the helplines called once by a person
- [ ] The lawyer: how long we keep, who must be told of a complaint, the words "not an emergency service"
- [ ] A drill: SMS off for an hour, the office works from its list

## Review R1

Numbers are decisions unless they say more.

| Finding | Folded in |
|---|---|
| H1 deletion never told | 9, table of the 28 SMS; `DeletionTextsTest` |
| H2 "owner warned" without an SMS | 1, same table; `OwnerWarnedTest` |
| H3 limits silence a dangerous value | 6; `CriticalAlwaysGoesTest` |
| H4 one person shuts everybody out | 6, Told T3; `CodesKeepGoingTest` |
| H5 the night alarm reaches no phone | 22, 34, Question 2; `NightAlarmTest` |
| H6 own judge | 30, 015025; `NoOwnJudgeTest` |
| H7 complaint from the contact page | 32, 015020, 015025 |
| M1 doctor works out who complained | 28, 29, D10, Told T8 |
| M2 doctor reads each star | 38, `doctor_ratings`; `RatingStepTest` |
| M3 published words can be changed | 36, 015030 |
| M4 bad reviews hidden quietly | 36 |
| M5 open fields of a complaint | 27, 015025 |
| M6 legal hold, history of an open case | 40, 015020 |
| M7 `sample:reset` | 015020, tried; `SampleDataTest` |
| M8 call-back for doctors and staff | 23 |
| M9 task although we did not want to deliver | 7 |
| M10 second try of the ring | 2, 015000; `KilledWorkerTest` |
| M11 the alarm has no place to stand | 22, 015020 |
| M12 circle of locks | 7, race N13, tried |
| M13 who may hear | 8, 9 |
| M14 three interfaces | 3, 13, notice table, Interfaces |
| M15 reading on after losing the right | 21 |
| L1, L2, L3 | 2, 8, 3 |
| L4 indexes | Q9, Q17 |
| L5 the 28 SMS | table after 7 |
| L6 who ends which rows | 40 |
| L7 words in an SMS | 10 |
| L8 two admins | 30, Gate, Told T7 |
| L9, L10 schema details | 015020, 015025 |
| Size | taken out: browser push, choices per person, price, delivery reports, app versions with the store addresses |

## Review R2

| Finding | Folded in |
|---|---|
| A1 doctors and staff shut out by typing their numbers | 6 (table of purposes, 10 a day, known device), Risk 4, T4, Told T3 |
| A2 the night alarm empties the pot | 6, 34, race N14, T15, Told T17 |
| A3 the doctor reads it before a field is filled | 26, 30, 015025, T13; tried |
| B1 complaint on the contact page | 32, 015025, Told T7; tried |
| B2 a party files | 26, 28, 30, 015025; tried |
| B3 second try of the ring | 13, `KilledWorkerTest` |
| B4 consult found out later | 27, 015025, race N15; tried |
| B5 hold and contact page | 40, 015020; tried |
| B6 share after the release; scope of money | 28, Told T8; 8, 9, 015000 |
| C1, C2 | 1; table after 7, T7 |
| C3, C4 | 38, T19, Told T11 |
| C5 | 27, 30, 31 |
| C6 | 7, Q18; tried |
| C7 | 32 |
| C8 | done in plan-16 (2acfba6f) |

**Also folded in, 26 Dec 2026, from the reading for "scaleable and changeable":** SMS on or off for each notice, with a fixed list (10), "later" and the brake (2, 4), the name of the company on the row without a closed list (015000, 4), `{brand}` in every text with a warning (5). No answer of Joy changed: the default of the new setting is answer (a) of Question 1.

## Notes of the build (15a step 1, 27 Dec 2026)

- **Known and accepted: the text of a message to a parent about a child.** When the child is erased, the text is emptied at once. Only the few words that go in any case and have not left yet keep it until their row ends, and are emptied in the write that ends it. Without an erasure it stays until `retention.message_logs.days` is over.
- **Known and accepted:** `message_logs` has no index on `person_id`; an erasure reads the 30 days.
- **OPEN, WP-15 is not complete without it: the call list for a consult that changed and whose people were not reached.** Such a booking comes onto the list of the office only where a call is of use: the consult is still to come or was cancelled before its start, it was changed by somebody who is not of the patient's side (office, system, doctor), and nobody of that side was reached by SMS (switch off, failed, unknown, skipped). A patient who cancels for themself is not called. It is the same mechanism as "a message that could not be delivered puts the booking on that list" (7): both are built once, together, by the group that has decision 7. Until then the dialog of the switch says that the person sees it only in the app, and the row of `SmsByNoticeTest` about the call list stays open.
- **No silent circle (addition to 8 and 9):** news about a person whose key has no rule, news of the side without a person, and news of a payment without the payment stay in the app; the fault is reported, no SMS and no mail leaves.
- **The Bangla word for a consult** in the notices and the SMS is পরামর্শ, as on every page since 25 December, not the word in the table of decision 10 above. Same number of letters, so no SMS got longer.
- **A title holds `{{brand}}` and no other value** (addition to 16), in every channel that has a title: the notice centre shows the title alone to somebody who may no longer see the person or the consult. `NoticeRules::valuesInTitle()`; the editor refuses the rest too. The five titles of the move of a child to an own account named the child; they got a next version without the name, the text below keeps it, and a version the office wrote itself is not replaced. The rule holds from this version on: a notice already stored keeps the title it was sent with. No real person has one yet, so there is no migration.
- **The words of a job.** While one job of the queue runs, the published texts, our name and the digits are read once (`NoticeWords`) and dropped at its end, also when it breaks: a new text counts from the next job. Outside a job nothing is kept. What stops a message is read for each one, `notifications.sms_by_notice` too. A further notice with an SMS costs 5 statements (the switch, two keys, two rows); it was 19.
- **The live line** (`broadcasting/auth`) carries `consent-current` like every signed-in route; a patient with an open required text gets 403 `consent_required`, and the page goes on reading by itself.
- **The peak in two sizes.** Every run takes 500 reminders and a service of 2 a second, a tenth of the whole, so the line is as long in seconds. The whole one, 5,000 and 20 a second, runs by hand and alone: `DORODI_PEAK_MESSAGES=5000`. The log says which size ran.
- **Whoever erases a login ends its messages (repair, 28 Dec 2026).** The erasure of a doctor's application emptied the login and left its rows in `message_logs`, with login, number and text. `TombstoneLogin` now calls `EndMessagesOf` itself, for everybody who erases a login; `ErasedLoginsTest` names them and stops a second way. While another login has the same number (patient and doctor), only the rows that name the erased login go.
- **Late rows.** A message, a notice or a planned reminder that is written for a login, or about a child, while they are erased is seen by no erasure; a foreign key does not make it wait. A row is late when it names a login or a person who is erased: an erasure takes both out of every row it finds, and "Your account is deleted" is written without them. `MessageDelivery` asks before each message leaves and gives a late one what the erasure would have done (`EndMessagesOf::mayStillLeave`, one rule): without a number it is deleted, with one it is emptied and ended, because it may be the only proof that something left; a word that goes in any case still reaches the parent. `LateRows::end()` takes the rest every night, first thing in `messages:end-old`, before the question about the holds. No line in `deletion_logs`: they are no part of an erasure report; the counts stand in the log.
- **Known and accepted (N28): the notice of a booking is written in the transaction of the change.** A consult that is hidden later in the same transaction still has its notice. That is no leak: the notice centre asks for the rights at each reading, so the text is hidden there and only the title is shown, and the title names nobody.

## When we grow

The numbers are estimates, not measurements. "A day" means consults a day; we start at about 100.

| What | Sign that it is time | About when | What to do |
|---|---|---|---|
| The pot `normal`, 2,000 parts a day | the staff mail at 80 % comes in a normal week | 700 to 800 a day; it is full at about 1,000 | raise `sms.daily_parts`, and talk about the price that day. The pots for codes grow with it |
| The speed of the SMS company | "later" on the health page, or the reminder of an hour leaves more than 5 minutes late | many consults that start in the same minute, about 1,000 a day | ask for more speed in the contract and raise `sms.per_second`; more workers for `messages`; send the hour reminder over the 5 minutes before its mark |
| One row per pot and day, written by every SMS | SMS wait for each other | above 20 SMS a second | 8 rows for each pot, added up by the reader |
| The unread number on the bell | the page of notices takes longer than half a second | 5,000 to 10,000 a day (50 million notices) | keep the number in the cache; clear it when a notice comes or is read |
| The look of the reminders each minute (`BookingReminders::handOut`) | `reminders:run` takes longer than 10 seconds | 50,000 consults that start at the same full hour. Measured with 5,000: 1.0 to 1.4 s, a straight line of about 0.2 ms for each consult still near, nearly all of it PHP; only in the 15 looks that are made good after the mark. A minute with nothing near takes 8 to 21 ms | read plain rows in place of models and date objects; the database needs 0.05 s of it |
| `messages:end-old` in one night | it is not finished by morning | 10,000 a day | the same batches several times a day |
| People who answer | the first word to a complaint comes later than 24 hours, chats wait longer than an hour | 300 to 500 a day | more people first; the helper of WP-21 answers the simple questions |
| A new topic for a complaint, a new kind of task | staff write "other" again and again | at any size | a small migration with its words in both languages; not a rebuild |
