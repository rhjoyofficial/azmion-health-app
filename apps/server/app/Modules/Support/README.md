# Support module (M09)

Complaints and their history, support threads and messages, support tasks (care calls, call-backs), reviews, and the emergency rule data (helplines, hospitals, danger signs) (spec/02 section 10). WP-04 built the tables and plain models; Actions, Policies and routes come with WP-15 onward.

The two notification tables of M09 live elsewhere: `notification_templates` and `notifications` (WP-02) and `scheduled_notifications` and `message_logs` (WP-04) belong to the Core Notify tool (`app/Core/Notify/Models`, plan-WP-04 decision 10).

## Messages (WP-15a)

How a message leaves stands in `app/Core/Notify` (see `app/Core/README.md`). This module has the pages about it: the notice centre of patients, doctors and staff (`NoticeController`), the texts (AD-37, `support.templates.edit` and, for publishing, `support.templates.publish` with a fresh step-up) and the message log (`support.message_log.read`). The routes stand; `NoticeController` answers 404 until its group fills it. `Messages\LoginThatPaid` answers for the circle `payer`: only the login that paid hears about a payment, and only the owner of a wallet about the wallet. A new kind of thing in a notice about money needs its line there (MoneyNoticesKnownTest).

- **A text** (`Actions/Texts`) is one key, channel and language. `TextVersions` locks it for every change and gives the one number of the page for the published words and the draft together: `SaveText`, `PublishText` and `RestoreText` refuse any other number with 409, so nobody writes over or publishes words they have not seen. A published row never changes: a change is a new version, and going back publishes the old words as a new version too.
- **What a text may say** is asked in `TextRules` when it is saved and again when it is published: only values that the versions sent so far have named (a value nobody gives would stop the message), the code and the link stay, a text of `otp.` and `security.` keeps all its values, no typed address, our name only as `{{brand}}`, and in SMS, mail and push no word of `FixedWords` (specialities, generic names, a short list). An ordinary or critical SMS of more than one part needs a yes to that number.
- **The message log** (`Actions/Log`) never reads the column with the words. A number is searched for by POST: `NumberSearches` keeps its blind index and its masked form in the session for as long as a step-up lasts, and only a random id stands in the address. The audit log says that somebody searched, not for whom.
- A message without the title of a notice has its plain name in `lang/json/message_texts` (`message_texts.name.<key>`), for staff only.

### The notice centre

One list for patients, doctors and staff, newest first, on the website and in the app (`Actions/Notices`). Every reading asks `ReadableNotices` again whether this login may still read a notice whole, by what the notice is about and with the rights of today. If not, only its title and its time go out. A new kind of notice is closed until it has a line there. The address is made by `NoticeAddresses` from the type of the thing, for the website of the reader; no notice brings one along.

The bell takes its number from the shared prop `unreadNotices` (`BellCount`): one statement by `notifications_unread_index`, which stops at a hundred. A count that fails is reported and costs no page.

`Reminders\BookingReminders` tells the side of a person of a consult that begins, at the marks of `reminders.before_consult_minutes`. Which bookings, how they stand under a lock, who is told and who gets the one SMS comes from `Booking\Support\BookingsToRemind`. Why nobody hears it twice: one key in `notice_keys` for the booking, its time and the mark, and one for each login, in the same commit as the notice. A worker that dies leaves neither, and the next minute hands the booking out again, up to 15 minutes late.

## Support, complaints and the contact page (WP-15b)

- **The conversation** (`Actions/Chat`) belongs to a login, not to a patient. A login has one open chat and one open wish to be called. The page says above every field that this is not an emergency service.
- **A danger word** (`Urgent`) marks the case, opens the task `danger_message` and starts the alarm at night (`NightAlarm`). Only somebody who has opened the words may say "seen", and a case with an unseen danger word is not closed by any door, also not by the job that ends quiet conversations.
- **Their own side** (`OwnSide`): nobody of the office reads or answers a conversation, or works the call-back, of themselves or of anybody the family module knows near them. The refusal leaves the audit line `support.own_side_refused`. A danger word nobody has seen may still be opened, with the number to call (`support.own_side_danger_opened`). When everybody who works today and holds the right to call is near that person, the own side may do the call-back (`support.own_side_called_alone`), never the conversation.
- **A task** (`Actions/Tasks`) is one call to make. The list shows a masked number; the whole number is a request of its own and leaves a line in the access log. A must-arrive message that did not arrive opens the task `undelivered`.
- **A complaint** (`Actions/Complaints`): who may read which one is asked in `ComplaintReaders` alone, and every no is a 404. The doctor gets a question of ours, never the complaint (`Actions/Complaints` and `QuestionController`). Its history is only added to.
- **The contact page** (`Actions/Contact`) has no login and no cookie; its form carries a sealed token. A message about a complaint, or one that was handed over, leaves only through `SupportRetentionDoor`.
- **The emergency page** and `GET /api/v1/emergency-info` may be kept by the phone, so that the numbers open without us.
- **Data rights**: `DataRights/SupportSection` gives the copy and does the ending of an account; `EndContactMessagesJob` ends old contact messages.
- **Links in our texts** go only to our own addresses; `Support/WebAddresses` is the one place that decides what an address is.

## Reviews (WP-15c)

- **Who gives one** is asked in `ReviewSide` alone: the person's own login or a manager of the family, for a consult that was held to its end, for 30 days. For everybody else the page is not there. The database asks again (`reviews_guard`), and never takes one from the doctor, also not from another login on the same number.
- **Nobody changes a word.** What was written stands sealed in `comment_enc`; `PublishReview` copies it into `comment`, and no form sends any. A fault of the words keeps the stars (`ReviewReasons::WORDS_LEFT_OUT`), and few stars is no reason to refuse.
- **`ReviewDesk`** hides a review from its author and from its doctor. What each of our people decided stands in `ReviewNumbers`, for the admins alone.
- **The public number** is written by `CountReviewsJob` and nobody else, on the first of the month and only when `reviews.group_size` reviews have come or gone. `RatingOf` and `PublicReviews` read it: nothing while `reviews.ratings_enabled` is off, nothing below `reviews.min_to_show`.
- **Taken back** is for good: the words are deleted in the same moment, the stars leave with the next monthly step.
- **The doctor's own words** about a consult (`GiveFeedback`) are the same table with `author_side = 'doctor'`. They are never public; operations and the medical lead read them at `/admin/consult-notes` after somebody let them through.
- The page of a booking asks `Booking\Contracts\ReviewDoor`, bound here by `WayToReview`.

## What the database already refuses

- `complaint_events` and `support_messages` are append-only (UPDATE, DELETE, TRUNCATE refused). A complaint or thread that has history cannot be deleted.
- `helplines`, `hospitals`, `danger_signs` are rule data: a row may be written, changed or removed only while its rule set is a `draft` of the matching kind (`core_rule_entry_guard()`); TRUNCATE is refused.
- `reviews`: one per side per consult, for a consult that was held to its end; stars (1 to 5) from the patient's side only; what was given never changes, public words come only with an approval by one of our people who is no party; a row leaves only by retention.

## For the feature work packages

- Complaint numbers (`CMP-2026-000012`) are generated by the WP-15 Action; the column and its UNIQUE exist.
- `complaints.consult_id`, `support_tasks.consult_id` and `reviews.consult_id` get their FK to consults in migration 001100; `helplines.area_id`, `hospitals.upazila_id` and `hospitals.partner_id` get theirs with WP-05.
- A complaint's status move and its `complaint_events` row are written in one transaction by the Action; the database does not check that `from_status` matches the complaint's previous status.
