# Verify: WP-12 Booking and the queue

- Reads `plan-WP-12.md`. This is the part 12a (danger check, booking, form, consent, payment door, doctor and office pages); 12b (a doctor now, the duty desk, the no-show) has its part at the end. 12c adds its own.
- Branch `wp/12a-booking`. PHP runs only in one-off containers on a copy of the branch, on test databases whose names begin with `dorodi_test_wp12a`.
- Output files are named without their folder: `H:/WORK/AZMION/wp08-scratch/out/<name>.txt`.

- Brought up to date on 26 Dec 2026. In this order: what is still open, the first tries, notes for the join, the one whole run, the load test, the speed package, where we depart from the plan, the threat model with its tests, the findings of the reviews.
- "The lead" is the lead of the project, who reads and joins the packages. "WP-18a" is the vault and the data rights, "WP-23a" the videos; both are built beside this package.
- Decisions with a number stand in `plan-WP-12.md`.

## Open before real patients

| What | Why it is open | Who closes it, and how one sees that it is closed |
|---|---|---|
| The voice recording in "my data" (decision 48) | On this branch `ExportBundle::addFile()` makes the whole export fail; the way that carries files is built in WP-18a (`addFile(section, fileId, name)` and `CarriedFiles`, branch `wp/18a-rights`). Until then the copy holds date and length of the recording and one sentence that says where it can be heard. | Whichever of WP-12a and WP-18a reaches `main` second. In one commit: the file goes in under a plain name without the name of a person; a test shows that the zip holds the recording, and that a recording removed by the patient, or after the years of the health record, is not in it; the interim sentence goes away. |
| `voice_notes.file_id` in the list of files in use | The clean-up of WP-18's vault deletes files that `Vault\Support\FilesPointedAt` does not name; without this row it could delete a recording. The class is on WP-18's branch only. | The same package as above, in the same pull request, with a test that the clean-up leaves the recording. |
| Words that were typed and not saved, when an idle session ends | The window warns two minutes before the end. After it "Sign in again" leaves the page, and what was typed is gone. Typing does not count as activity today, only a visit does. It is the window all pages share, so this package changes nothing. | The lead, in a small package of its own after WP-12a and WP-23a are both on `main` (WP-23a brings `lib/page-activity.ts`, which knows when somebody typed): typing counts as activity, and the end of a session clears the history everywhere. A browser test types, waits and still has its words. |
| Words that were typed and not saved, when the cookies of the session are gone | A save is then refused with 419, and `app/Http/Errors/ErrorPages.php` turns that into a way back to the page. Nobody is signed in there, so the browser ends on the sign-in page, which takes the place of the form. The earlier pages are forgotten as they must be, but the words are gone. `steps-back.browser.test.tsx` does not show this: it plays a bare 419, which the browser gets only from an answer that is no page. | The same small package. A browser test sends the form, gets the way back and the sign-in page as the real server answers them, and still has its words. |
| Old error texts on a server that ran before these repairs | Rows of `failed_jobs`, Horizon's failed list and log files of the app and of PostgreSQL keep what they have | Whoever sets up the real website, before the first patient: empty `failed_jobs`, Horizon's failed list and the old log files once |
| An error about a value itself (SQLSTATE class 22) | PostgreSQL names the value in the first line, with terse as well: `invalid input syntax for type integer: "..."`. Our own texts cut it off, the log of the database server does not. The app checks what it is given before it writes, so it takes a fault of ours | Stays open, known. Who reads the log of the database server is part of the set-up of the real website |
| "Back" while nobody asks the server | One rule for the whole app forgets the earlier pages as soon as an answer says that the session is over (`lib/forget-history.ts`, 81923723). As long as no request is made after the end, "Back" still shows them, every page of the app and not only these | The lead |
| The price of `report_followup` on the fees page | Nobody can book this kind any more (decision 19, changed on 26 Dec): a report after a consult is sent free and answered in writing. The page still offers its price, which nothing reads | WP-17, together with the free answer to a report |
| The sentence under the title of an admin page at 360 px | Older than this package: `kit/layouts/admin-page.tsx` presses it into about 60 px beside two buttons, one word per line. Seen on the brand page (`W12A-brandline.png`), and every admin page with a sentence and buttons has it | The lead, once for all admin pages with new pictures, in the small package after booking and videos |
| A booking and a danger check, with the signs that were ticked, after the years of the health record | The form and the recording go every night at 04:25 (`PurgeIntakeAfterYearsJob`); decision 48 keeps the booking and says nothing of an end for the check. A ticked sign is a word about health and has no last day | A decision of the owner before real patients; then one more table in the same job, with its test |
| Notices to real staff about sample bookings | `sample:reset` takes the bookings and leaves the notices the office got about them. On a computer for trying out only: the sample data exists nowhere else | Known, stays |
| The danger signs, the helplines and the questions of the form | Sample lists; they need the signature of the medical lead (plan, "Nothing clinical is live before these are signed"). | The medical lead |

| The database's own log on the real website | The same three settings on another machine. Without them `/health` answers 503 | Whoever sets up the real website |
| A walk through the pages by hand | Walked five times on 26 and 27 Dec 2026 by somebody who built nothing here, 360 and 1,280 px, both languages (`w12a-walk/WALK-W12A.md`, `-2.md`, `-3.md`, `-4.md`, `-5.md`). The points of the first three are gone. The fourth found nothing wrong with the money itself, two medium points about words and double presses, and small ones; all are repaired, see "The fourth walk and its repairs". The fifth found that a second press of Enter or Space answered the question of the first, and three small points; two of these are repaired, the third needs none, see "The fifth walk and its repairs". The empty page with the database down goes into wp/core-failed-writes | The same walker, who walks the repairs of the fifth walk |
| Recording on Firefox, on an iPhone and on Android | Never tried (see the next part). A kind of sound the server does not know is refused with "write it instead" | A person with the phones, before the first patient |
| Headers of the pages | When the website gets strict headers they must allow `microphone=(self)` and `media-src 'self' blob:`, or recording and listening stop | WP-25 |
| The text of the consent for a consult | Seeded with "draft" in the text | A lawyer (plan, "Gate") |
| The new Bangla | Written here, not read by a native reader. The sentences of the repairs are listed under "The walk and its repairs" and in the parts about the second, the third and the fourth walk | A person |

## The walk and its repairs, 26 Dec 2026

Report: `H:/WORK/AZMION/wp08-scratch/w12a-walk/WALK-W12A.md`. Every repair has a test that was red first, in a commit of its own.

| # | What the walker saw | Now | Commit, proof |
|---|---|---|---|
| 1 HIGH | The next page opened scrolled down, the emergency page with "Call 999" above the screen | One helper for the app, `lib/next-page.ts`: the place stays only while the same page stays. Another page opens at its top with the focus on its heading | 91f3b667. `next-page.browser.test.tsx`: 360 and 1,280 px, both languages, large text; the red block and 999, the held time, "confirmed" with doctor and time stand in the first screen |
| 2 | A recording that was not sent and typed words were lost without a question | "Pay" asks "send it, then pay" (first) or "pay without it"; when the sending fails nothing is paid. Leaving asks, for Back, links and the bar alike. Never held up: the end of a session, signing out, the emergency page, 999 | 472ebbfa. `pay-with-recording.test.tsx`, `leaving.browser.test.tsx` |
| 3 | "Book this doctor" was forgotten by the sign-in | Kept in the session: only the route `app.book.doctor` with a valid id, 30 minutes, once, only for the patient area, gone at sign-out. Never an address from the request | 5b858d37. `WishBeforeSignInTest`, also through all steps of the sign-up |
| 4 | After leave or a suspension the office read that booked patients stay as they are | The words follow the cause (`CannotCome`): told, on the call list, cancelled by itself at the start with the whole fee back. After a changed plan the old sentence stays | a51ca396. `SchedulePagesTest`, `doctor-out.test.tsx` |
| 5 | Half of the consent text stood in a small box that scrolls | The whole text, at every size | e82fed15. `steps.browser.test.tsx`, five sizes |
| 6 | "You can change it until the consult begins" after the end | Said only while it is true; for the doctor the server says it (`patientCanWrite`) | a3d017d8. `DoctorBookingsTest`, `intake-section.test.tsx`, `voice-recorder.test.tsx` |
| 7 | "100.00 of the price" | "50%", "33.50%", written in one place (`formatShare`) | 9e8241c1 |
| 8 | A screen reader was not told of a refused time, and the focus was lost | The refusal is an alert and takes the focus; a day that was asked for keeps it | 558ac168. `slot-picker.browser.test.tsx` |
| 9 | "Too many unpaid bookings" led nowhere | A link to the list where the unpaid booking stands, also when it is a child's | 1616097e. `TimesTest`, `times.test.tsx` |
| 10 | Nothing said that the earlier recording is not taken over | The new booking says it has to be recorded again. Nothing is taken over | 994bd548. `StepsPageTest` |
| 11 | Small things | The reason for "consent first" stands where the page brings the reader, "Consent given" is not under the bar, a number for a doctor who is not approved, one word for practice, a unit for "Booking horizon", plain words for a wrong setting, no promise on a day that is over | 0207febd. `consent-place.browser.test.tsx`, `AdminSettingsRoutesTest`, `DoctorBookingsTest` |

Checked after the repairs, on 9f29baf2 (the page after it changes only this file). Not the whole suite again, but every part a repair touches:

| Part | Result | Log |
|---|---|---|
| PHP: Booking 833, Doctors 1,938, Foundation 1,129, Accounts (consent, sign-up, sign-out, sessions) 451, settings of the admin 98, words 97, `tests/Architecture` 87 | 4,633 passed at the end | `f1` to `f10`, `g11` to `g15`, `f5b` |
| Unit tests of the pages, all of them | 3,828 passed | `fu1` to `fu8` |
| Browser: every booking page, calendar, windows, sign-in, doctors, roster, console | 488 passed at the end | `fb1` to `fb3`, `F-sb` |
| Weight of the first page of a patient | under the ceiling of 680,000 bytes | `fpw` |
| Types, lint, format, Larastan, Pint, build | no error | `fstan2`, `pint`, `fbuild` |

Two were red and are repaired: `OutboundLinksTest` (the way back to the wished doctor used the URL generator; now a path of our own, 9f29baf2), and `steps-back.browser.test.tsx` (a step back with words that are not saved asks first now; the test answers the question, 49fcdb52).

Left as it is:

- **The notice to a parent or caregiver does not name the patient.** The rule for the notices of a booking is "a doctor, a date and a time and nothing else", because a notice may be read by whoever holds the phone (`BookingNoticesTest`). Decision 42 of plan-WP-08 allows names in other notices in the app. For the lead.
- The hours of the helplines stay (ruling of the lead).
- Somebody who is signed in, opens "book this doctor" and has to renew the consent first goes to the first page afterwards, not to the doctor. During a sign-in the wish is kept through the consent.

**New or changed Bangla of these repairs, for the native reader:**

| Key | Bangla | English |
|---|---|---|
| `admin_settings.error.whole_number` | পূর্ণ সংখ্যা লিখুন। | Type a whole number. |
| `admin_settings.error.at_least` | কমপক্ষে {n} হতে হবে। | Must be at least {n}. |
| `admin_settings.error.at_most` | সর্বোচ্চ {n} হতে পারবে। | Must be at most {n}. |
| `booking_errors.practice_failed` | অনুশীলনের পেমেন্ট হয়নি। কিছু বদলায়নি, আবার চেষ্টা করতে পারেন। | The practice payment failed. Nothing changed; you can try again. |
| `booking_office.one.refund_line` | {taka} (ফির {share}%) | {taka} ({share}% of the price) |
| `booking_office.own.closed.message` | আপনার ডাক্তার অ্যাকাউন্ট এখন অনুমোদিত নয়। তাই এখানে কোনো বুকিং, ফর্ম বা রেকর্ডিং খোলা যাবে না। ভুল মনে হলে আমাদের অফিসে ফোন করুন: {phone}। | Your doctor account is not approved at the moment, so no booking, form or recording opens here. If you think this is a mistake, call our office: {phone}. |
| `booking_steps.voice.earlier_gone` | আগের বুকিংয়ের রেকর্ডিং এই বুকিংয়ে আসেনি। ডাক্তারকে শোনাতে চাইলে আবার রেকর্ড করুন। | The recording from your earlier booking is not kept for this one. If the doctor should hear it, please record it again. |
| `booking_steps.lost.payment` | এটি পৌঁছেছে কি না এখনো জানা যায়নি। সংযোগ ফিরলে আবার চেষ্টা করুন; দুবার টাকা কাটা হবে না। | We do not know yet whether it arrived. Try again when the connection is back; nothing is taken twice. |
| `booking_steps.pay.unsent_title` | আপনার রেকর্ডিং এখনো পাঠানো হয়নি | Your recording is not sent yet |
| `booking_steps.pay.unsent_body` | না পাঠালে ডাক্তার এটি শুনতে পাবেন না। টাকা দেওয়ার পরেও আবার রেকর্ড করতে পারবেন। | The doctor hears it only when you send it. You can also record again after paying. |
| `booking_steps.pay.unsent_send` | পাঠিয়ে তারপর টাকা দিন | Send it, then pay |
| `booking_steps.pay.unsent_without` | না পাঠিয়েই টাকা দিন | Pay without it |
| `booking_steps.pay.unsent_back` | ফিরে যান | Go back |
| `booking_steps.pay.unsent_failed` | রেকর্ডিং পাঠানো যায়নি, তাই টাকাও দেওয়া হয়নি। | The recording could not be sent, so nothing was paid. |
| `booking_steps.leave.title` | এই পাতা ছেড়ে যাবেন? | Leave this page? |
| `booking_steps.leave.words` | আপনার লেখা সংরক্ষণ হয়নি। চলে গেলে লেখাটি হারিয়ে যাবে। | What you wrote is not saved. It is lost if you leave. |
| `booking_steps.leave.recording` | আপনার রেকর্ডিং পাঠানো হয়নি। চলে গেলে সেটি হারিয়ে যাবে। | Your recording is not sent. It is lost if you leave. |
| `booking_steps.leave.both` | আপনার লেখা সংরক্ষণ হয়নি, রেকর্ডিংও পাঠানো হয়নি। চলে গেলে দুটিই হারিয়ে যাবে। | What you wrote is not saved and your recording is not sent. Both are lost if you leave. |
| `booking_steps.leave.stay` | এখানেই থাকুন | Stay here |
| `booking_steps.leave.go` | চলে যান | Leave |
| `doctors.problem.bmdc_sample_only` | এটি অনুশীলনের সাইট। SAMPLE- দিয়ে শুরু হওয়া একটি নমুনা নম্বর দিন। | This is a trial site. Use a sample number that starts with SAMPLE-. |
| `doctors_admin.status.suspend.body` | এখন থেকে নতুন বুকিং ও ডিউটি বন্ধ। যাঁদের টাকা দেওয়া পরামর্শ আছে, তাঁদের জানানো হবে যে ডাক্তার আসতে পারবেন না। তাঁরা বুকিংয়ের "ফোন করতে হবে" তালিকায় থাকবেন। কেউ সময় না বদলালে বা বাতিল না করলে শুরুর সময়ে পরামর্শটি নিজে থেকে বাতিল হবে, পুরো ফি ফেরত যাবে। | No new booking and no duty from now on. Patients who have paid for a consult are told that the doctor cannot come. They stand under Bookings, "To call". A consult that nobody moves or cancels ends by itself when it should begin, and the whole fee goes back. |
| `schedule.kept.out` | এই সময়ে ডাক্তার আসতে পারবেন না। যাঁরা টাকা দিয়েছেন, তাঁদের তা জানানো হয়। তাঁরা বুকিংয়ের "ফোন করতে হবে" তালিকায় আছেন। কেউ সময় না বদলালে বা বাতিল না করলে শুরুর সময়ে পরামর্শটি নিজে থেকে বাতিল হবে, পুরো ফি ফেরত যাবে। | The doctor cannot come at these times. Patients who have paid are told, and stand under Bookings, "To call". A consult that nobody moves or cancels ends by itself when it should begin, and the whole fee goes back. |
| `schedule.kept.out_own` | এই সময়ে আপনি আসতে পারবেন না। যাঁরা টাকা দিয়েছেন, তাঁদের তা জানানো হয়। তাঁরা অন্য সময় নিতে বা বাতিল করতে পারেন। কেউ সময় না বদলালে বা বাতিল না করলে শুরুর সময়ে পরামর্শটি নিজে থেকে বাতিল হবে, পুরো ফি ফেরত যাবে। | You cannot come at these times. Patients who have paid are told, and can choose another time or cancel. A consult that nobody moves or cancels ends by itself when it should begin, and the whole fee goes back. |
| `schedule.exceptions.add_out` | এই সময়ে যাঁদের টাকা দেওয়া পরামর্শ আছে, তাঁদের জানানো হবে যে ডাক্তার আসতে পারবেন না। তাঁরা বুকিংয়ের "ফোন করতে হবে" তালিকায় থাকবেন। কেউ সময় না বদলালে বা বাতিল না করলে শুরুর সময়ে পরামর্শটি নিজে থেকে বাতিল হবে, পুরো ফি ফেরত যাবে। | Patients who have paid for a consult in this time are told that the doctor cannot come. They stand under Bookings, "To call". A consult that nobody moves or cancels ends by itself when it should begin, and the whole fee goes back. |
| `schedule.exceptions.add_out_own` | এই সময়ে যাঁদের টাকা দেওয়া পরামর্শ আছে, তাঁদের জানানো হবে যে আপনি আসতে পারবেন না। তাঁরা অন্য সময় নিতে বা বাতিল করতে পারবেন। কেউ সময় না বদলালে বা বাতিল না করলে শুরুর সময়ে পরামর্শটি নিজে থেকে বাতিল হবে, পুরো ফি ফেরত যাবে। | Patients who have paid for a consult in this time are told that you cannot come. They can choose another time or cancel. A consult that nobody moves or cancels ends by itself when it should begin, and the whole fee goes back. |

## The second walk and its repairs, 26 Dec 2026

Report: `H:/WORK/AZMION/wp08-scratch/w12a-walk/WALK-W12A-2.md`. Again every repair has a test that was red first, in a commit of its own.

| # | What the walker saw | Now | Commit, proof |
|---|---|---|---|
| A MEDIUM | A server error while something is sent put the error page in place of the booking page: words and recording gone | A failed write gets the plain status and never a page, on every page of the app (first with a header for the booking pages only; `wp/core-failed-writes` made it the rule and took the header out, see `verify-failed-writes.md`). The page says what happened and keeps everything; a 502 or 504 of the web server in front as well. 403, 404, 419 and 429 are as before. After an error on "Pay" nobody claims that nothing was paid: the page says that it does not know, and "Look whether it is paid" asks the server. "Reload" on the error page opens the last page with GET | 08647ad4, ca5e0d13. `ErrorPagesTest`, `server-fails.browser.test.tsx` (the server answers with an error page of Inertia), `error.browser.test.tsx` |
| B MEDIUM | After a sign-up with a wish the danger question opened scrolled down | The sign-in, the sign-up, the forgotten PIN and the lost number use `lib/next-page.ts` too. A new step of the same page counts as a new page; a step that puts the focus somewhere itself keeps it | b9ab069f. `next-page.browser.test.tsx` of the sign-in |
| C | A recording sent after the time ran out took unsaved words with it | The words are saved before the recording goes. When the answer is another page and something here is still nowhere else (the words could not be saved, or a recording was not sent), that page waits for the question "Leave this page?". Never for the end of a session, "Pay" or "Let this time go" | 4d690558, d19c2556. `time-ran-out.browser.test.tsx`, `pay-with-recording.test.tsx` |
| D | Two filters of the office list chosen quickly: only the second one counted | The next choice stands on what is chosen, not on the last answer (`lib/choice.ts`). Also "Day before" and "Day after" of the office and of the doctor, and the search with the field of medicine in the directory | 0be672f1. `index.test.tsx` of both lists, `doctors.test.tsx` |
| E | "ten", an empty box or "12.5" in a setting: the window named the old value, or 12, as the new one | Refused with words at the box, and nothing is checked. Bangla digits are read, as the fields for money and time do. The same for a percent, whole taka, each number of a pair or a map, a number typed into a list and not added, and a text that is not JSON | 6fddc6d2. `show.test.tsx` of the settings, `setting-editor.test.tsx` |
| F | Small things | "Too many unpaid bookings" takes the focus, each time; the focus goes from "Start recording" to "Stop" to "Send to the doctor"; "Stay here" comes first on a phone; the message after days off says "at the top of this page" | 91b84f70. `focus.browser.test.tsx`, `ScheduleToastWordsTest` |

Found while C was read again and repaired with it (d19c2556): when another press interrupted "send it, then pay", the page still remembered the "then pay", and a recording sent later would have paid by itself. Now the chain ends with "nothing was paid".

Checked after these repairs, on ca5e0d13 (the commit after it changes only this file). Not the whole suite again:

| Part | Result | Log |
|---|---|---|
| PHP: Booking 833, `tests/Architecture` 87, pages of errors and shared words, stale saves, settings 413, admin settings, sign-in and sessions of accounts 122, schedule and calendar 108, shifts and roster 231, sign-in of Foundation 105 | 1,899 passed | `f1` to `f4`, `h1` to `h6` |
| Unit tests of the pages, all of them | 3,862 passed | `fv1` to `fv4`, `fu5` to `fu8` |
| Browser: booking pages 120, booking parts, calendar and windows 80, error page, sign-in and console 169, admin and settings 530, page weight 1 | 900 passed | `fb2` to `fb5`, `fpw` |
| Types, lint, format, Larastan, Pint on the four changed PHP files, build | no error | `fstan3`, `fbuild2` |

Booking (PHP) ran before ca5e0d13, which changes how the error page finds the last page. The other Doctors, Foundation and Accounts tests were not run again: nothing in their PHP changed. One batch of Doctors tests was stopped by its time limit of ten minutes on a busy PC, without a result; the parts that touch the change ran again as `h4` and `h5`.

One was red and is repaired: `OutboundLinksTest` (the last page on the error page was built from the request). It is read by the careful reader of `StaleWrite` now. The test that came with it found that a path beginning with `//` would have led to another website; that is closed.

Left as it is, for the lead:

- `kit/data/use-list` has the fault of D as well (it builds on the address of the page). Repaired on the booking pages only, as asked.
- A server error on the other pages of the office (settings, days off, staff) showed the error page in place of the form. Done for the whole app in `verify-failed-writes.md`.
- In every other question with a red button that button still stands above "Cancel" on a phone. `cancelFirst` of `ConfirmDialog` turns it round where it is wanted.

**New or changed Bangla of these repairs, for the native reader:**

| Key | Bangla | English |
|---|---|---|
| `booking_steps.failed.title` | কাজটি হয়নি | This did not work |
| `booking_steps.failed.typed_words` | সমস্যাটি আমাদের। আপনার লেখা এখানেই আছে। একটু পরে আবার চেষ্টা করুন। | The fault is ours. What you typed is still here. Try again in a moment. |
| `booking_steps.failed.recording` | সমস্যাটি আমাদের। রেকর্ডিংটি এখানেই আছে। একটু পরে আবার পাঠান। | The fault is ours. The recording is still here. Send it again in a moment. |
| `booking_steps.failed.try_again` | সমস্যাটি আমাদের। একটু পরে আবার চেষ্টা করুন। | The fault is ours. Try again in a moment. |
| `booking_steps.failed.payment` | টাকা পৌঁছেছে কি না আমরা জানি না। আবার টাকা দেওয়ার আগে দেখে নিন। | We do not know whether the payment arrived. Look before you pay again. |
| `booking_steps.failed.look` | টাকা পৌঁছেছে কি না দেখুন | Look whether it is paid |
| `booking_steps.failed.not_paid` | এই বুকিংয়ের টাকা এখনো দেওয়া হয়নি। এখন দিতে পারেন। | This booking is not paid yet. You can pay now. |
| `booking_mine.lost.failed` | কোনো একটা সমস্যা হয়েছে। আপনার পরিবর্তন পৌঁছেছে কি না আমরা জানি না। | Something went wrong. We do not know whether your change arrived. |
| `booking_office.server_failed` | কাজটি হয়নি। সমস্যাটি আমাদের। আবার চাপুন। দুবার চাপলে ক্ষতি নেই। | This did not work. The fault is ours. Press again. Pressing twice does no harm. |
| `booking_find.times.failed` | কোনো একটা সমস্যা হয়েছে। সময়টি রাখা হয়েছে কি না আমরা জানি না। আবার চেষ্টা করার আগে আপনার বুকিং দেখে নিন। | Something went wrong. We do not know whether the time was kept. Look at your bookings before you try again. |
| `admin_settings.error.percent` | শতাংশ সংখ্যায় লিখুন, দশমিকের পরে সর্বোচ্চ দুই ঘর। যেমন 12.50। | Type a percent with at most two decimals. For example 12.50. |
| `admin_settings.list.not_added` | এই সংখ্যা এখনো তালিকায় নেই। “যোগ করুন” চাপুন, অথবা ঘরটি খালি করুন। | This number is not in the list yet. Press "Add", or empty the box. |
| `schedule.toast.kept.one` | বুক করা বা এখন বুক হচ্ছে, এমন {count}টি সময় নতুন সময়ের বাইরে রয়ে গেছে। এই পাতার একেবারে উপরের তালিকা দেখুন। | {count} time stays outside the new hours, because it is booked or being booked. See the list at the top of this page. |
| `schedule.toast.kept.other` | বুক করা বা এখন বুক হচ্ছে, এমন {count}টি সময় নতুন সময়ের বাইরে রয়ে গেছে। এই পাতার একেবারে উপরের তালিকা দেখুন। | {count} times stay outside the new hours, because they are booked or being booked. See the list at the top of this page. |

## The third walk and its repairs, 26 Dec 2026

Report: `H:/WORK/AZMION/wp08-scratch/w12a-walk/WALK-W12A-3.md`. A to F of the second walk hold. Again every repair has a test that was red first, in a commit of its own.

| # | What the walker saw | Now | Commit, proof |
|---|---|---|---|
| 1 HIGH | After "Pay", while words or a recording were on their way, the payment went on under "Leave this page?" and under "Nothing was paid", and paid | A payment is a wish of one press, held by one object of the page (`kit/booking/pay-desk.ts`). See below | 52e22020, c2d2bae3. `pay-desk.test.ts`, `pay-wish.test.tsx`, `pay-slow-line.browser.test.tsx` |
| 2 MEDIUM | A sign ticked, no answer: "Call 999 now" stood above the screen at 360 px | The warning comes to the top of the screen with the focus on it, each time: 500, 502, 503, 429, a dead line, and when the list of signs has changed | `danger-fails.browser.test.tsx` |
| 3 MEDIUM | "Look whether it is paid", and it was: the consult opened in its middle | It opens at its top with the focus on its heading, as after a payment. On a consult "Look" uses `lib/open-at-top.ts`, the same file as in wp/18a-join | `next-page.browser.test.tsx`, `show.test.tsx` |
| 5 LOW | "Look" threw away words and a recording | It asks "Leave this page?" first | `server-fails.browser.test.tsx` |
| 6 LOW | "Let this time go", answer lost: "This did not work", although the time was let go | It says that nobody knows and offers to look; "Keep it" looks by itself | 6e9c81db. `steps.test.tsx` |
| 7 LOW | "Too many unpaid bookings" the second time: under the title bar | Brought under the bar each time | `focus.browser.test.tsx` |
| 8 LOW | Small rests | The office says a failure in the window and beside the button until the next press; "the recording could not be sent" goes when it has arrived; after a failed save the focus is on the message, except when the person is typing somewhere else by then | d1c1cb20, 52e22020, b3364375. `show.test.tsx` and `index.test.tsx` of the office, `focus.browser.test.tsx` |

Not here: 4 (an empty white box when the database is down) goes into wp/core-failed-writes; plain links without a focus are on the list of the lead.

### Why no way to an unwanted payment is left

- **One door.** `sendPayment(wish)` is the only code that knows the address and sends. It is private to its file, takes a wish, and only a press can make one. `pay-desk.test.ts` reads the whole source and lists every caller: one send, two presses ("Pay", and the answer to the question about the recording). A third one makes it red.
- **Asked every time.** The wish is asked right before every step and again before the payment, and it is used up by it.
- **The rule is turned round.** Nobody has to remember to end a wish. Every press on any link or button, every typed letter, "Back", every other visit, every window that opens (also the browser's own "Leave site?"), a recording that begins, the time that runs out and the page that goes end it. A button or a question that is written later ends it without knowing of it.
- **What a step answers counts for its own wish only.** A late answer to an ended one does nothing.
- **Tried.** Each of 15 ways to end it and 6 kinds of bad answers, at each of the three places where a wish can wait (before the recording, before the payment with the words or with the recording on their way). In a real browser on a slow line at 360 and 1,280 px: "Back", Home, "Let this time go", "Stop" pressed twice and "Start recording", and the requests to `/pay` were counted: none. A double press on "Pay" pays once.
- **Once it is out** nobody can take it back, and no sentence says so: form, recorder and "Let this time go" are shut, whoever leaves is told that the payment is on its way, and after a lost answer the page only offers to look.

What this cannot do: stop a payment whose request is already with the server, or one that is made in a second window or by somebody of the family. For those the server's own rule stands: a booking is paid once.

Checked after these repairs. No PHP was changed. Not the whole suite again:

| Part | Result | Log |
|---|---|---|
| PHP: Booking 833, `tests/Architecture` 87, shared words and pages 112 | 1,032 passed | `k1` to `k6` |
| Unit tests of the pages, all of them, on c2d2bae3 | 3,955 passed | `ku1` to `ku8` |
| Browser on c2d2bae3: booking pages 122, booking parts, office, windows, sign-in parts 93, page weight 1 | 216 passed | `kb1`, `kb2`, `kpw` |
| Again on b3364375 (the focus of a lost payment came after it): unit tests of booking, office, words and sign-in parts; browser tests of booking and the office | 788 and 179 passed | `kl`, `kb3` |
| Types, lint, format, build, on b3364375 | no error | `klint`, `kfmt`, `kbuild2` |

Found while it was built, and repaired with it: a double press on "Stop" fell on "Let this time go", because the page moved up under it; the browser's own question "Leave site?" did not end the wish; after the time had run out a payment could still be tried while an earlier one was unknown; and a test of mine took the whole page for the thing that has the focus, so it could not go red.

**New Bangla of these repairs, for the native reader:**

| Key | Bangla | English |
|---|---|---|
| `booking_steps.pay.saving` | আগে সংরক্ষণ হচ্ছে, তারপর টাকা দেওয়া হবে। | Saving first, then paying. |
| `booking_steps.pay.paying` | আপনার পেমেন্ট পাঠানো হচ্ছে। একটু অপেক্ষা করুন। | Your payment is on its way. Please wait. |
| `booking_steps.pay.stop` | থামান | Stop |
| `booking_steps.leave.payment` | আপনার পেমেন্ট পাঠানো হচ্ছে। এখন চলে গেলে “আমার পরামর্শ” পাতায় দেখে নিন, টাকা পৌঁছেছে কি না। | Your payment is on its way. If you leave now, look under "My consults" whether it is paid. |
| `booking_steps.lost.let_go` | সময়টি ছাড়া হয়েছে কি না এখনো জানা যায়নি। সংযোগ ফিরলে দেখে নিন। | We do not know yet whether the time was let go. Look when the connection is back. |
| `booking_steps.failed.let_go` | সময়টি ছাড়া হয়েছে কি না আমরা জানি না। বুকিংটি দেখে নিন। | We do not know whether the time was let go. Look at the booking. |
| `booking_steps.failed.look_let_go` | বুকিং দেখুন | Look at the booking |

## The fourth walk and its repairs, 27 Dec 2026

Report: `H:/WORK/AZMION/wp08-scratch/w12a-walk/WALK-W12A-4.md`. The wish of the third round holds: in about 130 tries no stopped payment went out, nobody paid twice, no booking was cancelled with the money kept. Every repair has a test that was red first, in a commit of its own.

| # | What the walker saw | Now | Commit, proof |
|---|---|---|---|
| 1 MEDIUM | "Nothing was paid" while it was paid in a second window, or while an earlier payment was still at work | A page says what THIS PRESS did ("You stopped. This press did not pay."), or it says "if it is not paid yet". The state is said only by the server, or by a page that has just asked. The list stands below | dd48ee23, aa400f8e. `pay-desk.test.ts` reads every booking word in both languages |
| 1 MEDIUM | "Let this time go" on an old page: "Confirmed" opened, not a word why | "It was already paid, so it was not let go.", with what a cancel gives back now, at the top of the page with the focus on it. For the app the code stays `share_changed` | dd48ee23. `MyBookingDoorsTest`, `show.test.tsx`, `focus.browser.test.tsx` |
| 1 MEDIUM | Coming back to a booking whose payment was still at work: nothing said so | In the same window: "A payment may still be on its way", at the top and beside "Pay", with "Look whether it is paid". See the note for WP-13 | aa400f8e, ba88e1a8. `pay-wish.test.tsx`, `pay-slow-line.browser.test.tsx` |
| 2 MEDIUM | A double press on "Send it, then pay" stopped the payment of somebody who only waited | A second press on the button that made the wish is the same press, also when its window has gone and something else stands there. Every other button still ends the wish | aa400f8e. `pay-double-press.browser.test.tsx` |
| 3 LOW | After "Pay" failed because of the words or the recording, the message was below the edge | In view with the focus on it. The cause was not the scrolling: the failure box of the form took the focus first, and the closing question gave it back to "Pay" | 9e013653. `focus.browser.test.tsx` at 360 x 780, 1,280 x 900, 1,280 x 600 |
| 4 LOW | "We do not know whether the payment arrived", though none was sent | "This booking has changed. This press did not pay.", with "Look at the booking"; the pay buttons are shut until then | aa400f8e. `pay-wish.test.tsx` |
| 5 LOW | Focus on nothing after "the payment failed" and after "Look"; an old red message beside a new one; "You stopped" when the session window opened by itself; a microphone allowed late recorded into nothing | All four gone. By itself: "The page stopped this press. It did not pay." Escape ends the wish too | aa400f8e. `pay-wish.test.tsx`, `focus.browser.test.tsx` |
| 5 LOW | "Your payment is on its way" missing twice after a reload and "Stay" | No fault of the page, explained below | |

**The two times "on its way" was missing (BK-69, BK-71).** The walker's script had answered "Leave", not "Stay". Before each of the two, an earlier script had left a handler behind that says yes to the browser's question and had never been used; it answered first, so the page was really loaded again, and by then the booking was paid. Before the three tries that were right there was none. Played again with the built app in real Chrome: with such a handler left behind it is missing 4 times of 4, without one it is there 30 times of 30.

**Double presses, tried in real Chrome** on the built app, with a played server: "Pay", "Send it, then pay" and "Pay without it"; mouse, touch, Enter and Space; 40, 60, 100, 150 and 300 ms; 360 and 1,280 px: 120 of 120 paid once, and none was stopped. A double press on "Pay" that opens the question does not answer it with mouse and touch (12 of 12). **Corrected on 27 Dec:** the script had left out Enter and Space here, and this line did not say so. With keys it did answer it; see the fifth walk. "Go back" and "Pay without it" 40 ms after "Send it, then pay", "Stop" and Escape: 0 payments (8 of 8). A second press counts as the same one within half a second and 24 px, or on the same button.

### Every sentence of booking about money, and where it comes from

| Sentences | Where they know it from |
|---|---|
| `booking.status.pending_payment`, `.expired`; `booking_mine.list.pay_by`, `.pay`; `booking_steps.form.earlier_body`; `booking_office.empty.calls.message` | The server, from the row it read for this page |
| `booking.paid.*` (5) | The server, the answer to this very payment (`ConfirmAnswer`) |
| `booking.refund.reason.*`; `booking_mine.refund.*`; `booking_office.one.refund*` | The server, the debt that is written on the booking |
| `booking_mine.cancel.all`, `.part`, `.none`, `.no_fee`; `booking_office.cancel.all_only`, `.gives*` | The server's amount for this page. It goes back with the cancel and is compared under the lock: less than shown is refused |
| `booking_mine.cancel.unpaid`, `booking_office.cancel.unpaid`, `booking_steps.let_go.body`, `booking_steps.over.body` | Nobody at that moment, so they say "if it is not paid". **Changed** |
| `booking_errors.paid_meanwhile` | The server, under the lock. **New** |
| `booking_errors.share_changed`, `booking_office.share_changed`, `.too_many_unpaid`, `.too_many_let_go`, `.practice_failed`, `.consult_consent_due` | The server, the refusal of this request. The app gets the same words as the title of the problem |
| `booking_steps.pay.stopped`, `.unsent_failed` (**changed**), `.stopped_by_page`, `.changed_body` (**new**) | The page: what this press did |
| `booking_steps.pay.saving`, `.paying`, `.leave.payment` | The page: what it is doing now |
| `booking_steps.lost.payment`, `.failed.payment`, `.pay.left`, `.pay.left_body` | The page: that it does not know |
| `booking_steps.failed.not_paid` | The server, asked a moment ago by "Look". It now says so: "We looked just now". **Changed** |
| Rules (`booking_steps.rules.*`, `booking_mine.rules.*`, `booking_mine.doctor_out.money`, `booking_office.calls.body`), names of buttons and headings, `booking_find.times.hold` | Rules and names, no state |
| Notices `booking.paid_too_late`, `booking.doctor_cannot_come` | The server, in the transaction that decided it |

### Note for WP-13: a payment that is still at work

The server cannot tell today that a payment is on its way. Nothing is written before `ConfirmBooking` has its locks; a request that waits in front of them has left no trace, a locked row may be locked for other reasons, and the web payment has no idempotency key (the app's has one, for one key only). No state was invented for the practice payment. What there is: the window that sent a payment remembers it (`unseen` in `pay-desk.ts`) until it sees an answer or somebody looks. It is gone after a full reload, and another phone never has it. **The real payment needs a state of its own, written before the person is sent to pay, and the page, "Let this time go" and "My consults" have to show it.**

Checked after these repairs. Not the whole suite again:

| Part | Result | Log |
|---|---|---|
| PHP: Booking 833, `tests/Architecture` 87, shared words and pages 112 | 1,032 passed | `l1` to `l6` |
| Unit tests of the pages, all of them | 3,977 passed | `lu1` to `lu8` |
| Browser: booking pages 123; booking parts, windows, sign-in and form parts, layouts and the office 137 | 260 passed | `lb1`, `lb2`, `lb3` |
| Browser, because every window of the app uses `overlay-parts.tsx`: admin pages (the office once more), console, account, sign-in | 808 passed | `lb4`, `lb5` |
| Page weight | passed | `lpw` |
| Types, lint, format, Pint, Larastan, build | no error | `llint`, `lfmt`, `lstan`, `lbuild` |

All on ba88e1a8. After it only a comment in `types/booking-pages.d.ts` and this text.

Shared files these repairs touch: `kit/feedback/overlay-parts.tsx` (a window that has gone does not take the focus away from what the page has said meanwhile; every window of the app uses it) and `kit/booking/news-focus.ts`, `lost-line.tsx`, `intake-section.tsx`, `voice-recorder.tsx`. `use-send.ts` and `step-up-dialog.tsx` are as they were.

**New or changed Bangla of these repairs, for the native reader:**

| Key | Bangla | English |
|---|---|---|
| `booking_errors.paid_meanwhile` | টাকা আগেই দেওয়া হয়েছে, তাই সময়টি ছাড়া হয়নি। | It was already paid, so it was not let go. |
| `booking_mine.cancel.unpaid` | এখনো টাকা দেওয়া না হয়ে থাকলে ফেরতেরও কিছু নেই। | If it is not paid yet, there is nothing to give back. |
| `booking_office.cancel.unpaid` | এখনো কেউ টাকা না দিয়ে থাকলে কিছু ফেরত যাবে না। | If nobody has paid yet, nothing goes back. |
| `booking_steps.over.body` | টাকা দেওয়া না হয়ে থাকলে সময়টি আবার সবার জন্য খোলা। আবার একটি সময় বেছে নিন। তার আগে আপনার লেখা রাখা হবে, নতুন বুকিংয়ে তা কাজে লাগাতে পারবেন। | If it was not paid, this time is free for others again. Choose a time again. What you wrote is saved first, so you can use it for the new booking. |
| `booking_steps.let_go.body` | সঙ্গে সঙ্গে অন্যরা এটি বুক করতে পারবেন। এখনো টাকা দেওয়া না হয়ে থাকলে কোনো দেনাও নেই। | Others can book it at once. If it is not paid yet, nothing is owed. |
| `booking_steps.failed.not_paid` | এইমাত্র দেখা হয়েছে: টাকা এখনো দেওয়া হয়নি। এখন দিতে পারেন। | We looked just now: it is not paid yet. You can pay now. |
| `booking_steps.pay.unsent_failed` | রেকর্ডিং পাঠানো যায়নি, তাই এই চাপে টাকা দেওয়া হয়নি। | The recording could not be sent, so this press did not pay. |
| `booking_steps.pay.stopped` | আপনি থামিয়েছেন। এই চাপে টাকা দেওয়া হয়নি। | You stopped. This press did not pay. |
| `booking_steps.pay.stopped_by_page` | পাতাটি নিজে থেকে এটি থামিয়েছে। এই চাপে টাকা দেওয়া হয়নি। আবার চাপতে পারেন। | The page stopped this press. It did not pay. You can press again. |
| `booking_steps.pay.changed` | এই বুকিং বদলে গেছে। | This booking has changed. |
| `booking_steps.pay.changed_body` | এই চাপে টাকা দেওয়া হয়নি। এগোনোর আগে বুকিংটি দেখে নিন। | This press did not pay. Look at the booking before you go on. |
| `booking_steps.pay.left` | একটি পেমেন্ট হয়তো এখনো পথে আছে। | A payment may still be on its way. |
| `booking_steps.pay.left_body` | পাঠানোর সময় পাতাটি ছেড়ে যাওয়া হয়েছিল। আবার টাকা দেওয়ার আগে দেখে নিন। | The page was left while it was being sent. Look before you pay again. |

## The fifth walk and its repairs, 27 Dec 2026

Report: `H:/WORK/AZMION/wp08-scratch/w12a-walk/WALK-W12A-5.md`. Nobody paid twice, and "Stop" and Escape always stopped. Each repair has a test that was red first; the tests are one commit (f1ce3a02), the code two others.

| # | What the walker saw | Now | Commit, proof |
|---|---|---|---|
| 1 MEDIUM | Enter or Space twice on "Pay", or held: the second press answered "Your recording is not sent yet" and it was paid, 16 of 16 | A press never answers a question that it opened itself, not within half a second and not with a key that is still held, however long. Tab, an arrow or Escape in between, or letting the key go and pressing after the time, is a decision | 7df1985b. `pay-one-press.browser.test.tsx`, `pay-wish.test.tsx` |
| 2 LOW | Two buttons of the question, 18 px apart, within 40 to 90 ms: the second was ignored and it was paid | The second ends the wish and does nothing else: "You stopped. This press did not pay." The same for "Go back" and then "Pay without it": nothing is paid. A payment that is out stays out | 7df1985b. `pay-one-press.browser.test.tsx` |
| 4 LOW | "Let this time go" that crossed a payment opened "Confirmed" without a word why | "It was already paid, so it was not let go." comes before the version is compared, for the patient's side, without a share, on a confirmed booking that has not begun. Every other case answers as before | c5bc8d2c. `CancelBookingTest`, `MyBookingDoorsTest` |

Not repaired: 3 LOW, the place of a button that has just gone is empty and a press there does nothing. The walker asked for no repair.

**How a press of a key is known.** By the key itself, from the moment it goes down until it is let go, and not by its click. What a browser writes into the click of a key (a place, a count, a kind of pointer) is not laid down the same everywhere, and no click says whether the key is still down. Enter presses when it goes down and again while it is held, Space once, when it is let go: so one stroke presses once, and it counts from when it began. When the window loses the keyboard the key is forgotten, or one that was let go elsewhere would count as held for good.

**For the app** (`POST /bookings/{booking}/cancel`): `share_bp: null` with an old version, for a booking that is paid by now, answers 409 `share_changed` with the words "It was already paid, so it was not let go." It was 412 `stale_write`. Both mean: read the booking again. Without `If-Match` it is 428 as before, and with a share an old version is 412 as before. Written in `openapi.yaml` and in the plan, at the route.

**Tried in real Chrome** on the built app, with a played server, at 360 and 1,280 px:

| What | Result |
|---|---|
| "Pay" with Enter or Space twice, 40, 100, 160, 300 ms: the question stays, nothing goes out | 32 of 32 |
| The key held for 1 and 2.5 s | 8 of 8 |
| A second press that begins after 100 ms and is held for 1 s | 4 of 4 |
| Let go, pressed after the time: paid once | 4 of 4 |
| Tab, then the key, 40 and 120 ms: "Pay without it" pays once, and the recording is not sent | 8 of 8 |
| Held for 1 s on "Pay without it": paid once. On "Go back": nothing goes out, the question does not come back | 8 of 8 |
| Two buttons 18 px apart, 40 and 90 ms, mouse and touch: "You stopped", nothing paid | 16 of 16 |
| The double presses of the fourth walk once more, mouse, touch, Enter, Space: paid once | 120 of 120 |
| A double press on "Pay" that opens the question, now with the keys as well: not answered | 24 of 24 |
| "Go back", "Pay without it", "Stop", Escape: nothing paid | 8 of 8 |

Checked after these repairs. Not the whole suite again:

| Part | Result | Log |
|---|---|---|
| PHP: Booking | 835 passed, 1 skipped (the load test, run by hand) | `n1`, `n2` |
| PHP: `tests/Architecture` and the tests of the API page | 146 passed | `n3` |
| Unit tests of booking and the office | 384 passed | `nu` |
| Browser: booking pages 124, booking parts and the office 57 | 181 passed | `nb1`, `nb2`, `nb3` |
| Types, lint, format, Pint, Larastan, build | no error | `nlint`, `nfmt`, `npint`, `nstan`, `nbuild` |

All on 7df1985b. After it only this text.

Not tried: Firefox, Safari, a real phone, a screen reader. No new sentence, so nothing new for the native reader.

## The first tries (step 0 of the plan)

- **Sound (decision 24).** Measured on 25 Dec with the real browsers, files in `H:/WORK/AZMION/wp08-scratch/sound/`: Chrome 159 and Edge 159 on Windows record MP4 (AAC or Opus) and WebM, no OGG. The MP4 begins with the brand `isom`, which `ContentType::M4A_BRANDS` knows, so no new type was needed. The files come in pieces and their header does not tell the true length; `SoundLength` therefore adds up the pieces.
- **The live connection and a job every 5 seconds** belong to the queue: 12b tries them.

## Notes for the join with main

- `lib/forget-history.test.ts` allows one `clearHistory` in the whole app and no `fetch()` that skips `noteAnswer(response)`. The vault (`wp/18a-join`) and the videos (`wp/23a-*`) have calls of their own: the package that reaches `main` second sees this test red and puts `noteAnswer` into them.
- The repair of the error text is a branch of its own, `wp/core-error-text`, from `main`; the vault takes the same commits. A module that writes an exception into a log, a table or a notice uses `ErrorText::message()`.
- `tests/Architecture/JobsAreStartedTest.php`: every class that is `ShouldQueue` stands in `routes/console.php` or is dispatched somewhere under `app/`. The jobs of the vault and of the videos meet this rule for the first time when the packages come together. It found one forgotten job, `PurgeIntakeAfterYearsJob` (`W12A-red-years`).
- A package that adds a row to `person-data-map.php` runs `OwnAccountMoveTest` and `tests/Architecture` too. A column of words is passed over only beside a `person_id` of the same table that is asked; before that repair `bookings.cancel_reason` stopped every young person from taking over their own record.
- This branch stands on the doctors (WP-11), which are not on `main` yet. WP-11 goes first.
- The website's links to "book this doctor" (`SiteLinks`, route `app.book.doctor`) are not on this branch. The route is here; `SiteLinksTest` is changed when both meet.
- `sample:reset`: a consent to a consult (`consent_records` with a `consult_id`) of a sample PERSON may be deleted while `dorodi.sample_reset` is on (migration 2026_12_24_012030, function `consent_records_guard`, used by this one trigger only). No UPDATE, no TRUNCATE, no consent without a consult, no consent of a real person, also not to a sample doctor. `ConsentSampleDoorTest`.
- Two classes say "an approved doctor": `Vault/Support/ApprovedDoctor` (`wp/18a-join`) and `Doctors/Support/ApprovedDoctor` (here, with `ids()` for lists, and an erased row is nobody). At the join the vault uses the one of Doctors and its own goes.

## The one whole run, 26 Dec 2026

Started at 12:10 on 86b6dc2d, in independent parts, logs `W12A-w-*`. The repairs it asked for are in the same branch; each repaired file ran again on its own. Nothing that decides what the app does changed after the start, except one list of pages (below).

| Part | Result | Log |
|---|---|---|
| PHP, 672 test files: every file of `tests/` but the load test | 14,126 passed, 0 failed, 3 skipped | `p01`, `p02`, `r01` to `r38`, `s1` to `s4` |
| Unit tests of the pages, 314 files | 3,796 passed | `u1` to `u8` |
| Browser tests, 43 files | 1,305 passed | `b00` to `b04`, `b03-00`, `b03-01` |
| Weight of the first page of a patient | 1 passed: under the ceiling of 680,000 bytes | `weight` |
| Build of the pages | exit 0 | `build` |
| Larastan, types, lint, format | no error | `stan`, `types` |
| Sample data | in the PHP number: `tests/Feature/Sample`, `BookingSampleTest` | `r21`, `r37` and others |

The three skipped tests are older than this package: "it erases nobody with the map of today", three cases, one file. They belong to the time when the data map still had a gap in it and skip themselves since ("the person sections are built").

Files that ran a second time, and why:

| File | Why | The second time |
|---|---|---|
| `ReconcileSlotsTest` | red: the test lowered the number of days first and then held a time beyond it, so nothing was held | a56140ad, test only; 66 passed |
| `AccountsEraseRaceTest` | red: a person with a live, unpaid booking is not deleted since 1aee7e18, and the test had made one | b46f7d3b, test only; 34 passed |
| `Wp11RaceTest` | red: the helper of the test did not see the 40001 behind a `DeadlockException` | 5a349f3b, test only; 37 passed |
| `RecoveryCodeNoticeKeptTest` | red, **a fault of the app**: the 11 pages of booking draw the banner of a sign-in with a recovery code, but the server did not know that and never sent the number | 502ee81f, code only; 11 passed |
| `IndexUseTest` | red once, one of 101 cases ("current state of each consent"). On an empty table whose indexes still have pages every index costs the planner the same, and a race test before it had left the table so. The index of the app is right | made red on purpose in 5 of 63 states (`W12A-probe2`); the repaired test 0 of 63, and the file three times 101 passed (`W12A-probe3`) |
| `SecondStepLimitTest`, `ApiErrorContractTest`, `RuleSetServiceTest`, `RouteCoverageTest`, `DoctorsSampleTest`, `AccountsD2RaceTest` | cut off by the ten minutes a run may take, no red | passed |
| The 8 browser files of part `b03` | cut off by the ten minutes, 280 of 302 passed, no red | 307 passed |

The three red tests had been wrong since the first days of this package. They were not in the smaller runs before, because those runs named the files of booking and not every file that uses `CalendarFixtures` or `BookingFactory`. A throw-away copy then wrote down every `CalendarFixtures::hold()` that takes nothing: only the four race tests that expect it (`W12A-hold-1` to `-3`).

## The load test of WP-12a: the rule holds, the time was MISSED

50 patients want 10 times in the same moment, each a process of its own (`BookingLoadTest`, run by hand on this PC, 12 processors). The plan asks: the slowest 5 % within 300 ms. The product asks (NFR-03): API 95 % under 500 ms.

| Run, 26 Dec | The PC just before | Half | 95 % | Slowest | Ten booked, forty refused |
|---|---|---|---|---|---|
| 14:25, no other test, two people in browsers (`W12A-load`). Each process booked for the first time | 11 to 43 % busy | 406 ms | **432 ms** | 434 ms | yes |
| 14:50, the same, but each process had booked once before (01817e8c, `W12A-load2`). The last patient began 133 ms after the bell, so the PC was not free enough for this run to count | 42 to 62 % busy | 504 ms | **560 ms** | 600 ms | yes |
| A try of the changed test beside other work (`W12A-loadtry`). All began within 8 ms | not looked at | 405 ms | **438 ms** | 446 ms | yes |
| 14:54, the same again, because 14:50 did not count. All began within 13 ms (`W12A-load3`). **This is the number that counts** | 11 to 24 % busy | 281 ms | **348 ms** | 349 ms | yes |

- **The rule holds in every run:** never an eleventh booking.
- **The 300 ms of the plan were missed in every run of WP-12a.** The limit stayed; the speed package below holds it in eight of nine runs. It runs by hand and is not part of the daily run.
- The 500 ms of the product (NFR-03) are held in three runs and missed in the one on the busiest PC.
- It is not a lock but the processor. Each patient with a time of their own: 1 patient 64 ms, 12 patients 107, 25 patients 241, 50 patients 696. 50 patients on one single time: 309 ms. The losers wait about 40 ms for the winner.

## The speed package (branch `wp/core-settings-speed`, merged after WP-12a)

One booking asks **32 statements instead of 62**, and the load test is inside its limit of 300 ms in eight of nine runs; before it was so in one of six. Design: `SPEED-DESIGN.md` of the lead's scratch folder; the words that matter stand in the classes.

Everything below: the same PC, 26 Dec, `quiet.sh` (no other test runs), ten booked and forty refused in every run. The local copies of the app for trying out kept running, and they make the PC more or less busy.

| Version | When, log | Half | 95 % | Slowest |
|---|---|---|---|---|
| Before (WP-12a), 62 statements | 16:44, three runs (`SPEED-loadold`) | 221, 247, 263 ms | **315, 341, 362 ms** | 318, 342, 367 ms |
| Before the review, 30 statements | 16:40, three runs (`SPEED-load1`) | 166, 114, 157 ms | 254, 183, 192 ms | 262, 191, 195 ms |
| **Now, 32 statements** | 18:30, three runs (`SPEED-load2`) | 222, 164, 149 ms | 295, 236, 219 ms | 304, 238, 224 ms |
| **Now, 32 statements** | 18:36, three runs, the PC 29 to 43 % busy before (`SPEED-load3`) | 209, 308, 205 ms | 237, **390**, 287 ms | 238, 396, 291 ms |

One run of the six was over the limit. To see whether the two statements more or the PC is the cause, the three versions ran in turn in one window, three rounds (18:43, `SPEED-loadmix`), 95 %:

| Round | Now, 32 | 30 | Before, 62 |
|---|---|---|---|
| 1 | 276 ms | **306 ms** | **341 ms** |
| 2 | 235 ms | 245 ms | **437 ms** |
| 3 | 259 ms | 226 ms | 299 ms |

So the two statements cannot be told from the noise of the PC, the package can: it is faster in every round. How near the limit is on the real server only a run there can say.

One booking alone, warm, in a slot beside other work, two series of 40 (`SPEED-old1`, `-2`, `-new1`, `-2`): 62 statements 47 and 42 ms, 30 statements 22 and 32 ms. Not measured again with 32.

What was changed:

- **Settings:** a reading is one statement (it was two), in the whole app. `SettingsService::readAhead()` reads all the keys an Action names in one statement and remembers them for that transaction only (`TransactionSettings`). Decision 5b of plan-WP-09 stays: inside a transaction nothing comes from the shared cache and nothing goes into it. The booking names its keys twice, each time after the wait for a lock. The share of the platform is still read with `fresh()`, because it is money.
- **Who may act for a person (`PersonAccess`):** who managed a REMOVED person is a statement of its own, asked only about a removed person. It was two thirds of the planning of a question that every page asks: 4.3 ms with it, 2.0 without. `PersonAccessSameAnswerTest` compares the old statement with the new one for 14 viewers, 17 people, every scope and four moments, and counts how often each answer came out.
- **Left as it is:** the booking is read once more after the commit. It brings the columns the database fills.

What is different now, on purpose: a value the office saves in the few milliseconds between the naming and its use counts from the next booking. What it saves while the booking waits for the slot still counts for what is read after the wait.

The new tests were tried against nine faults put in on purpose (the locked login, the condition "removed", who managed, each way the memory ends, the scope, the other person, a write): each one made at least one test red (`SPEED-mut`). That was on ecebd15c, before the review; the fault "the other person" belonged to `CurrentConsent`, which is gone.

`BookConsultStatementsTest` pins the 32, names the two that are asked twice with the reason, and says when the number may change. The whole PHP suite ran on ecebd15c, before the review: 677 files, 14,166 passed, 3 skipped (the same three as before), 0 failed (`SPEED-s-r00` to `-r47`).

**The independent review** (26 Dec, on 6909a114, by somebody who built nothing here): may be merged, nothing high, nothing medium, three low.

| Finding | What could have happened | What was done |
|---|---|---|
| The booking asked for the consent once, before the wait for the slot, and handed the answer on to the consult (`CurrentConsent`) | A sign-up text published during the wait makes the consent due, and the consult still said that the AI may listen. Nothing reads that value before WP-16 | `CurrentConsent` is gone. The consult asks for itself, after the wait, as in WP-12a: two statements more. `Wp12BookingWaitTest` publishes a text and saves settings while a booking waits; the text case was red before (`SPEED-red-r2`) |
| `PersonAccess`: whether the login is active came from the first statement, who managed from the second | A manager comes back into the family and the login is locked, both between the two statements: one yes that was never true. The same with an accepted deletion of the person | The second statement asks for everything a yes needs, these two as well: a yes is true at one moment. `PersonAccessBetweenTest` commits nine changes exactly between the two; four were red before |
| A `CurrentConsent` could be made for anybody with `unserialize()` | Nothing today; a later job could have carried one | Gone with the class |

After the repairs, on cfbb2049: every file about booking, access, consent, the settings and the rules of the code, with their races: 141 files, 2,782 passed, 0 failed, 0 skipped (`SPEED-s-f00` to `-f11`). Larastan and Pint without an error (`SPEED-stan4`, `SPEED-pint`). The whole suite did not run again.

**For later, not built:** `CancelBooking` and `MoveBooking` could name their settings ahead as the booking does. Read, not measured: they read few settings themselves (where a refund goes; how long a time is held and how far ahead one may book), because the other rules are frozen in the booking. So count their statements first; it may not be worth it.

## Where 12a departs from its plan

- **Missed at first, since the speed package held in eight of nine runs on this PC:** "the slowest 5 % stay under 300 ms" (order of work, step 1). See above.
- **Open:** the voice recording in "my data" and the other rows of "Open before real patients".
- **More than the plan says:** row versions on bookings and forms; the rule "money is given back only after somebody decided" as a CHECK; guards in the database for the history of a booking, the consent records and a published form; the danger list keeps the same answer for 60 seconds when it is sent twice; the change of the texts of errors in the log (Core).

## The threat model, and what proves each line of 12a

| # | Proven by |
|---|---|
| T1 somebody else's person | `BookingIdorTest`: 30 doors times a stranger, an ended caregiver, a caregiver without the scope, a relative who only reads, another doctor; the same bytes as for an id that does not exist, nothing written; a new route with an id turns it red. Office and console: `WhoMayLookTest`, `DoctorBookingsTest` |
| T2 one time, two patients | races R1, R2, R5 in `Wp12BookingRaceTest`, both isolation levels |
| T3 blocked days | `BookConsultTest` (unpaid and lapsed limits), `GivenUpTimesTest`, race R3 and the race of cancel and hold |
| T4 a held time that never comes back | `ConfirmBookingTest` (the clean-up and its safety pass), race R4 |
| T5 a late payment | `ConfirmBookingTest`, races R4 to R6 |
| T6 a doctor who left the list | `BookConsultTest`, `MoveBookingTest` |
| T7 a lower price or kind | `BookConsultTest`, `BookingDoorsTest`, race R14 |
| T11 words about health in a log, a notice, a table | `BookingLogTest`, `BookingNoticesTest`, `BookingPrivacyTest` |
| T12 the danger list is down | `BookConsultTest`, `EmergencyPageTest`, `NoListAfterEmergencyTest` |
| T13 a hostile sound file | `VoiceNoteTest` |
| T14 a consent nobody gave | `BookingDoorsTest`, `BookingPartsTest`, `YesBeforePayingTest` |
| T15 practice payment on the real website | `BookConsultTest` |
| T18 staff out of curiosity | `WhoMayLookTest`, `OfficeListTest`, `OfficeSearchLimitTest` |
| T19 "too many requests" in danger | `DangerCheckTest`, `DangerApiTest` |
| T20 a lost consult after a change by the office | `BookingRulesTest`, `DoctorIsOutJobTest`, `DoctorOutWiredTest` |
| T21 the form after a cancel | `DoctorBookingsTest`, `IntakeApiTest` |
| T22 a notice to somebody without access | `BookingRulesTest`, `BookingPrivacyTest`, `DoctorIsOutJobTest` |
| T8 to T10, T16, T17, T23 | the queue: see the table of 12b at the end of this file |

## Findings of the reviews while it was built

| Finding | What could have happened | State |
|---|---|---|
| The danger check and the times hold back the answer "sign in again" (`use-booking-visit.ts`), and with it the order to clear the history of the browser | On a shared phone "Back" could show the page of the patient before | Repaired in 4f32789d: the earlier pages are forgotten when the answer is held back, and on 401 and 419. Red test first (30dbde9b), which presses "Back" in a real browser: `booking-find.browser.test.tsx` |
| The same phone, one step further: a patient page, then the emergency page, the session ends under the numbers, another place is chosen | "Back" could show the patient | Accepted at a05383cc: the numbers, 999 and the helplines stay, and the page says that another place needs a sign-in. After "Back", and "Forward" after it, nothing of the patient is drawn, not even for a moment; the app asks the server and ends at the sign-in page. `pages/patient/booking/emergency-back.browser.test.tsx`, a real Inertia client and a real step back, red without the repair; `kit/booking/use-booking-visit.test.tsx`: a visit that does not count any more, 401 and 419 forget the earlier pages too, 429 and 500 do not |
| A write that fails puts its values and the whole row into the log and into `failed_jobs` (older than this package, for every package) | The reason the office typed, a name, an answer in plain words in a log file | Repaired in edb7b058. `BookingLogTest` lets the form, the recording and the office cancel fail in the middle and reads the real log file and every table; red in `W12A-red-log2`, green in `W12A-log3` |
| Horizon keeps a copy of its own of every failed job for 7 days in Valkey, and shows it on its page | The same words, past the log and past the table | One builder for all three places, `Core/Logging/ErrorText`: class, code, broken rule, statement with question marks, file, calls. `FailedJobTextTest` sends jobs through a real worker and reads the table, the keys in Valkey and the log file, also for a full disk (53100) and a search that fails; red in `W12A-et-red` |
| A write that loses against another one (40001) comes wrapped as `DeadlockException`, and its text is ONE line with the values in it | The typed word stayed in the log after the first repair | The text is made from the inside out; the wrapper's own message is never used. Two real connections at REPEATABLE READ, one line and two lines |
| PHP keeps the first 15 characters of every argument in an exception (`zend.exception_ignore_args` was Off) | A whole PIN, a phone number, the beginning of a reason in `failed_jobs` and in Horizon | Two walls, each tested alone: the stored text has no arguments whatever PHP kept, and `bootstrap/app.php` tells PHP to keep none (request, artisan, worker; `infra/local/php/php.ini` says it too) |
| PostgreSQL writes a log of its own, past the app: "DETAIL: Failing row contains (...)" | The same row in plain words in the log of the database server | `log_error_verbosity=terse` and no bound values, in the command of `infra/local/compose.yaml`. Proven by the lead on 25 Dec, 11:22, with a probe word: by default the row stands in the server's log, with terse only the rule and the statement with $1. The health page asks the server for the three settings (`DatabaseLogCheck`), because the database of the real website is another machine. On this PC the three settings are active since 25 or 26 Dec (`ALTER SYSTEM`, read by the lead on 26 Dec, 12:28) |
| Security review 26 Dec, MEDIUM: hold, cancel after nine minutes, hold again. Only what ran out was counted | One login keeps a time off sale for a whole day | What the patient's side gave up unpaid counts too, for the login that held it. `GivenUpTimesTest`, `Wp12BookingRaceTest` |
| Security review 26 Dec, MEDIUM: a suspended doctor still read the form and the recording | Health words of patients open to somebody we have just stopped | `doctors.status` is asked at every read: list, booking, form, recording, web and app, also behind a link made before. `ApprovedDoctorTest`, `DoctorBookingsTest`, `IntakeApiTest` |
| Security review 26 Dec, LOW: the practice payment went through without the tick for the consult; only the page asked | A paid consult without the yes of somebody who could have given it | The server asks before a payment starts, web and app; `ConfirmBooking` never. `YesBeforePayingTest`; written into `PaymentDoor` for WP-13 |
| Security review 26 Dec, LOW: a sign was ticked, then the list was withdrawn, and the booking went through as "no list" | A person with a danger sign slides into a booking | A fresh emergency of the person closes this way, whoever ticked it. `NoListAfterEmergencyTest` |
| Security review 26 Dec, LOW: a consult that nobody closed stayed open to its doctor for ever (`confirmed` was a plain yes) | The form and the recording open for years | `confirmed` and `assigned` end with the same days as a finished one, counted from the start: list, page, form, recording, web and app. `DoctorBookingsTest`, `IntakeApiTest` |

The final word of the security review (26 Dec, by somebody who built nothing here): no blocker, no high, two medium and three low, all five repaired above. Races, idempotency keys, foreign ids, the reader of the sound files, the money and the branch of the data rights were found right.

Notes of the review that need no code in 12a:

- **For the owner:** there is no upper number of PAID bookings per login. All the money comes back until 24 hours before the start, so somebody with money could keep many times for a while.
- **For WP-12b:** "a doctor is never the doctor of themselves, of the payer or of their own side" was to be built there, in one place, and for booked times as well. It is built for the line; for booked times a narrower rule stands since 30 Dec, plan decision 50.
- **For WP-13:** a payment that is still at work needs a state of its own, see "The fourth walk and its repairs".
- **For WP-13:** the database does not freeze the fee, the rules and the refund columns of a booking; only the code leaves them alone. Look at it when real money comes.
- **For WP-13 and later:** a recording that a patient makes for a booking is a file of that person, and so it counts in the storage of their health records (`vault.max_stored_mb`, 2,048 MB as shipped). Somebody near the limit has less room for papers, and a full vault opens no new upload of a paper. Left as it is at the join (27 Dec 2026); decide again when recordings get longer or many.

## 12b: "a doctor now" and the line

- Branch `wp/12b-queue`, from a75825170. This part is the engine of the line (groups A to E) and the side of the patient (group F). The duty desk of the doctor and the supervisor (group G, `wp/12b-duty-desk`) and the no-show (group H, `wp/12b-no-show`) were built on branches of their own and are merged here.
- PHP ran in one-off containers on databases `dorodi_test_wp12b*`. Logs: `H:/WORK/AZMION/wp08-scratch/out/W12B-<name>.txt`, and `W12BR-<name>.txt` for the runs in the checking tree.

### What ran on which commit

The head that counts is a1b1989ac: the line, the patient's side, the duty desk, the no-show and join-5 at ae6d47033. The runs marked with a star stood on 6ff6016f3, which differs from it only in the name of one test helper.

| What | Result | Log |
|---|---|---|
| Races of the line, the duty desk and the no-show (READ COMMITTED and REPEATABLE READ), `Booking/Queue`, `Booking/Index` | 198 passed | `W12B-k1b` |
| `Booking/Duty`, `Booking/NoShow`, who may open which door, the contract of the pages, the settings | 503 passed | `W12B-k2` |
| Architecture, the schema of WP-12, SMS by notice | 213 passed | `W12B-k3` |
| `Booking/Change`, `Mine`, `Danger`, `Intake`, `DataRights` | 445 passed | `W12B-g4` |
| `Booking/Office`, `Console`, `DoctorOut`, health page, console kit, live channels | 438 passed | `W12B-g5` |
| The other files of `tests/Feature/Booking` | 74, 73, 7 and 74 passed | `W12B-k6`, `r1`, `r2`, `r3` |
| Payments: refunds, settling, fees * | 356 passed | `W12B-p1` |
| Payments: papers | 78 passed, 11 skipped: no PDF service ran here | `W12B-p2` |
| Payments: the night, finance and data rights, the single files | 103, 170 and 268 passed | `W12B-p3`, `p4`, `p5` |
| Payments: checkout, gateway, held money, pages | 425 passed | `W12B-k4` |
| Races of booking a time and of the money, the picked person, the menu of the vault | 124 passed | `W12B-p6` |
| The other races of booking | 61 passed | `W12B-q1` |
| The other races of payments | 80 passed | `W12B-q2` |
| Larastan, whole tree, and Pint, every changed file, on feb3ad0be | 0 and 0. The run before (`W12B-stanF`) had 2 errors, a type missing on `NoShowRecord` | `W12B-stan2`, `W12B-pint2` |
| Types (both), format, lint, whole tree | 0 | `W12B-ty3` |
| Unit tests: office bookings, money, payments of the patient, stylesheet | 295 passed | `W12B-ty3` |
| Unit tests: pages of the patient * | 416 passed | `W12B-vb` |
| Browser: office bookings, looks of the payments, a doctor now * | 173 passed | `W12B-br6` |
| Browser: money of the office, my bookings, duty desk * | 240 passed | `W12B-br7` |

After that main came in at b1ece9e42, `queue:close` got its sentence (feb3ad0be), and three small repairs followed (3039cb864). On those heads:

| What | Result | Log |
|---|---|---|
| Website, whole, with Architecture and the offer of "a doctor now", feb3ad0be | 426 and 1,057 passed | `W12B-s1`, `s2` |
| Format, lint and types, whole tree, feb3ad0be | 0 | `W12B-chk` |
| Unit tests, whole set in six parts, b53f0c004 | 6,322 ran, 3 red, repaired and green at 3039cb864 | `W12B-v1` to `v6` |
| The page of a booking in the office, red and then green, b53f0c004 | 4 passed | run by hand |
| Browser, pressing "Pay": three of ten files | 28 passed. The others did not end here | `W12B-pays` |
| Site journeys, feb3ad0be | 12 of 13. Red: the load time of a phone on 4G, 4.3 s and in a second run 7.9 s, the limit is 3 s | `W12B-sj`, `sj2` |

- **The three red unit tests:** the no-show of the office was listed as a page of its own (found by the helper of 19b); the two new shares had no help line in percent; and the test that watches the live connection did not know the two pages of "a doctor now". My earlier runs named folders and did not cover those files.
- **The load time:** the PC was full in both runs. The scripts and styles of the two pages are 1 to 13 bytes heavier than on four other branches, so their weight is not the reason. The run of the pull request on GitHub (52673019679, on 3039cb864) measured 1.9 s and 2.0 s for the two pages, and 13 of 13 site journeys passed. There the limit only warns, so the numbers count, not the green sign. The slow times here were this PC.
- **PHP outside Booking, Payments, website and Architecture** was not finished here. A part run of `tests/Feature/Core` was cut off with two red tests whose names were not shown (`W12B-w2`).
- **The whole set runs on GitHub, with the pull request.** Its result counts, not this table.

One run on 853b78394 (before join-5) showed five red tests in Payments and was cut off by its time limit before it named them (`W12B-h3`). They are the random refund stories 20261248, 20261252, 20261260, 20261273 and 20261277: the branch of the no-show, which is without join-5 too, has the same five red by name (`W12BH-n3`), with the same distances between them. join-5 repaired that test, and it is green above (`W12B-p1`).

The whole PHP set did not run on this PC. On GitHub (run 52673019679, on 3039cb864) it had four red tests with one cause, repaired since:

- **Data rights of the two new tables.** `queue_entries` and `no_show_records` were not on the map of the data of persons, so a deletion kept them without saying so. Now both are named: kept with the health record, as the booking is. The words the office types when it changes a missed consult are emptied at a deletion. The copy a patient asks for says since 30 Dec how long they waited in the line, that a consult was missed, by whom, and that the office changed it (`BookingExportTest`). Why the office changed it is not in the copy, as with a cancelled booking. Run here after the repair: the data rights of Core and Booking, the erasure and the move to an own account, 234 passed (`W12B-erag2`).

### The guards of the line, each taken away once

Every guard was taken out of the code by a script in a tree of its own, and `Wp12QueueRaceTest` ran again: real connections, READ COMMITTED and REPEATABLE READ. A guard is proven when a test goes red without it. Cases M0 to M8 ran with 30 races, M0 and M9 again with 34 on f047d9335.

| Guard | Without it | Log |
|---|---|---|
| none taken away | green, 34 passed | `W12BR-locksd` |
| The booking and the place are locked before a patient's wait ends (`PatientLine`) | red, 2: R9, R15 | `W12BR-locks` |
| The doctor on the place is compared again after the locks (`PatientLine`) | red, 1: R9 | `W12BR-locks` |
| An offer is given only to a place that still waits (`RunQueue`) | red, 1: R15 | `W12BR-locks` |
| An offer is taken back only while it is that offer (`RunQueue`) | red, 1: R8 | `W12BR-locks` |
| A yes counts only for that offer, that doctor, that shift, in time (`AcceptOffer`) | red, 4: R8, R9 | `W12BR-locks` |
| Paying takes the person first (`ConfirmBooking`) | red, 2: R16 | `W12BR-locks` |
| The seat is locked (`DutySeats`). Guarded twice: the port of the seats locks it too | one away: green. Both away: red, 1: R11 | `W12BR-locks`, `W12BR-locksb` |
| The doctor is asked again at the yes. Guarded twice: the seat must have been free | one away: races green, `AcceptOfferTest` red, 2. Both away: red, 2: R11 | `W12BR-locksb` |
| A doctor with a patient in hand is not offered another. Guarded twice: a UNIQUE index | one away: green. Both away: red, 1: the second R7 | `W12BR-locksd` |

The same for the duty desk (`Wp12DutyRaceTest`, group G) and the no-show (`Wp12NoShowRaceTest`, group H):

| Guard | Without it |
|---|---|
| G: the seat is locked | red, 1 |
| G: a no counts only for that offer | red, 4 |
| G: an offer by hand goes only to a place that still waits | red, 3 |
| H: the time and the booking are locked before somebody is judged absent | red, 2 of 6 |
| H: the second look under the locks | red, 2 of 6 |
| H: the lock when a no-show is overruled | red, 1 of 4 |

The last line of the first table was not proven at first: with both guards away the 30 races stayed green (`W12BR-locksc`), because no race reached that moment. The race "a doctor who is given a patient while the runner is on its way" was written for it (771ba284b).

### Where 12b departs from its plan

- **The tests of the line and of the patient's side were written beside the code and not seen red before it.** The rules of the database were (ad5139e90). For the guards the table above takes the place of it.
- **No page "practice payment".** The payment came with WP-13a. A doctor now is bought as a booking that waits for its payment, on the same page and through the same door as a booked time. A price of 0 goes into the line at once.
- **After paying the page of the booking shows a card that leads to the waiting page.** It does not jump there by itself.
- **The app names a place by the id of its booking,** `/api/v1/instant-queue/entries/{booking}`: the booking exists before the place does.
- **No Action `LeaveQueue`.** Leaving is `CancelBooking` with `CancelBy::leave`, so there is one way to end a booking.
- **Two migrations have other numbers** (2026_12_28_012030 and 012040): the planned one was taken. One index more than planned, for the last fifty consults of the line.
- **More than the plan says:** `queue:close` ends the wait of everybody who waits, with the whole fee owed back, for a night when the service has to stop. It does not stop new patients, and says so: end the shift first.
- **More than the plan says:** the emergency page offers the duty doctor only to the login that ticked the sign, and only while the line is open. A caregiver is not told that somebody else ticked.

### The threat model, and what proves each line of 12b

| # | Proven by |
|---|---|
| T1 somebody else's person | `BookingIdorTest`: the four doors of the line on the web and three of the app, with a stranger, an ended caregiver, a caregiver without the scope and a relative who only reads |
| T8 a patient jumps the line | `JoinQueueTest`, "the danger check": first only with a stored tick of the same login, once for each check, and not after a later "none of these". The browser sends no priority |
| T9 a doctor picks patients | `RunQueueTest`: one offer at a time to the doctor who had none for the longest time; no answer switches the seat off. What the desk shows and what is logged: `tests/Feature/Booking/Duty` |
| T10 two doctors, one patient | races R7 to R11 and R15 in `Wp12QueueRaceTest`, both isolation levels; the table above; `Wp12bSchemaTest` |
| T16 paying for a call that could not take place | leaving after the doctor's minutes gives everything back while nobody knows who was there (`LeaveAndPayTest`). Who was absent, what it gives back and who may overrule it: `tests/Feature/Booking/NoShow` |
| T17 somebody else's channel | `QueueChannelsTest`: the patient, a caregiver with the right, the own doctor while approved; ids only |
| T19 "too many requests" in danger | leaving the line and its page have the wide limit of reading, not the ten an hour of booking (`BookingDoorsTest`) |
| T23 the line stands still | `RunQueueTest`: one broken row, and the red line on the health page after a minute |

What the own side cannot see: a doctor who uses another number as a patient and is linked to nobody is not found. Such a doctor could be offered themselves.

### Open in 12b

| What | Why it is open | Who closes it |
|---|---|---|
| "Start the call" | `callUrl` is null and `CallPresence` answers "nobody knows" until there are calls. The waiting page shows the doctor and no button that leads nowhere | WP-16 |
| "Held" as the end of a consult | `LineEnd::held` is built and tested; nothing in the app calls it but the practice button of group G | WP-16 |
| "A doctor now" is offered while a price of general practice counts and consults can be paid | One place decides (`DoctorNowOffer`), for the website, the menu, the emergency page and the address. There is no switch of its own, and without a shift the button stays: the page says when the next one begins | The owner, if a switch or a rule on shifts is wanted |
| A husband, a wife, a parent or another adult of the family can book the doctor for a normal time | Decided so on 30 Dec (plan decision 50): only the doctor and whoever they act for are refused | The medical lead: may a doctor treat close family at all? |
| A person gives the care of themselves to their doctor AFTER they paid | The booking stays. Nothing asks again before the call | WP-16, when the call opens |
| Nobody is judged absent yet | The job runs every minute, but `CallPresence` answers "nobody knows" until there are calls, and then nobody is judged | WP-16 |
| The app cannot ask whether "a doctor now" is offered | A try is refused in words (price_changed, payments_not_open), no money moves | The first app that shows the button |
| Typical minutes of a consult (8), longest wait (20), seconds for a yes (30), share after a yes (half) | Shipped values. All are settings | The owner and the medical lead |
| The new Bangla (`queue`, the lines of the emergency page and of the notices) | Written here, not read by a native reader | A person |
| The page keeps the session of a waiting patient for up to one hour after the last touch | Somebody who waits touches nothing, and an idle session would end under them. On a shared phone the page stays open that long | Known. Look at it with the first real waits |

## After 12b: the own doctor, and two lines more in the copy (30 Dec, branch `wp/12b-own-doctor`)

Plan decision 50. Every test was seen red first.

| What | Test | Proof |
|---|---|---|
| The doctor books for themselves, for their child, for a person in their care | `OwnDoctorTest` | 409 `own_doctor`, no booking, the time stays free |
| Whoever is not the doctor reads one neutral sentence | same | the words are compared |
| Another adult of the family, a shared paper, an ended link, a login without a number | same | the time is held |
| The page of the times | same, `times.test.tsx` | the sentence, no time, no button; the way to the other doctors stays |
| Paying, moving, money that arrives | same | no payment begins; the move changes nothing; all is owed back and the time is free |
| The care is accepted while the time is held | `Wp12RightsRaceTest`, with the real accept, two connections, both levels | red at REPEATABLE READ until `AcceptInvitation` wrote the row of the person instead of only locking it |
| The copy says how long somebody waited and which consult was missed | `BookingExportTest` | never why the office changed it |

- An accepted link that opens nothing counts too (main, 30 Dec, with 12c): `OwnDoctorTest`, red first. An invitation, an ended link and one that was taken back do not.
- A booking asks the database 37 times instead of 33: four reads for this rule, the fourth for such a link. One of them asks the login of the doctor, which has no patient side; it is asked all the same, so that nothing hangs on that.
- **Not covered:** a doctor who uses another number as a patient is not found, as in the line.
- **What ran on f5044317c and its two follow-ups, 30 Dec:** the races of the booking and of the rights 54 passed (`W12B-rr4`); the own doctor and the statements 13 (`W12B-own4`); the race of the accounts and the invitations 180 (`W12B-rr5`); the three browser files that got the new field 34 (`W12B-vb1`); Larastan whole 0. Before the last commit, on the same code but for the row of the person: 203 of 204 booking and data-rights tests (`W12B-g1`), the red one repaired (`W12B-ct`, 18 passed). The whole set runs on GitHub.

## 12c: referrals (30 Dec, branch `wp/12c-referrals`)

Plan decision 43. The tests were committed first (267c9ff08, 74dc88984) and seen red on 74dc88984 without the code: 48 of 48 failed, each for something that did not exist yet (`W12C-red2`). An earlier red run (`W12C-red1`) counts for nothing: a fixture of the tests was broken.

| What | Test |
|---|---|
| One open referral of a kind for a consult, no yes without its consent, the migration forth and back | `Wp12ReferralSchemaTest`, `IndexUseTest`, `SpecColumnsTest` |
| Yes, no, a no after a yes, the last day, who may answer, the audit without the reason, website and app | `AnswerReferralTest` |
| Who, whom, why; the list without the reason; nothing for a caregiver; the access log | `ReferralPagesTest`, `referrals.test.tsx` |
| The kind and the price, another doctor, twice, again after a cancel, what the second doctor reads | `BookReferralTest` |
| The end of the days, by the job and before it | `ExpireReferralsTest` |
| Who may propose, to whom, one open, the notice | `ProposeReferralTest`, `ServesConsultTest` |
| The copy of the data and a deletion | `ReferralDataRightsTest`, `ErasureTest` |
| Two clicks on yes, yes against the end, two clicks of the doctor, both isolation levels | `Wp12ReferralRaceTest` |

**What ran on this PC, 30 Dec.** Before the merge of WP-17 (120902e1c): the three races, both levels, 8 passed (`W12C-race1`); the front tests 982 passed (`W12C-v1`, 749cc10c7). After it: Larastan and the type check without an error (`W12C-stan3`, `W12C-tsc2`); green as files: the own doctor, the staff number, erasure, the two of the booking's copy and deletion, the export files, the architecture rules, the statements of a booking, `ServesConsultTest`. **After the merge the referral tests failed 60 times** for one cause: WP-17 asks who closed a consult and why, and the fixture did not say it. Repaired in 8e2e0bb35; the green run after it is the one named in the PR.

### Open in 12c

| What | Now | Who |
|---|---|---|
| The text `referral_share` | A draft, and it says so | A lawyer, before real patients |
| The form of the doctor (DC-28, DA-31) | `ProposeReferral` and `POST /api/v1/referrals` stand; there is no page | WP-19 |
| The app of the patient can answer, but not read or book a referral | spec/05 has no address for it | The first patient app |
| The new Bangla (`referrals`, the notice, the refusals) | Written here, not read by a native reader | A person |
