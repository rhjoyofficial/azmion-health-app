# verify-W8F4: the pages of the deletion (branch wp/08-f4-pages, base 46462b69)

Red 274162c5 (tests alone: 37 failed + 1 file without its page, 363 passed; out/W8F4-red.txt), code cde14bbe.

## Runs on cde14bbe with out/W8F4-tests.patch in the tree
- vitest 428 of 428 (out/W8F4-final.txt); without the patch 3 of these cases fail, all three wrong tests. Browser 207 of 207 (out/W8F4-browser.txt): 360 px bn with large text and en, axe with real colours bn Night and en Light, Keep is the biggest button. Lint clean, format clean.
- Types: the 10 known errors of E2 (lockForReturn, phone moves), none of mine. Without the patch one more, in request-status.test.tsx.
- Pictures bn and en, 390 and 1440, Light and Night, ten states: out/W8F4-<state>-390.png and -1440.png. The 390 sheets have all four looks; the 1440 sheets bn Light and en Night, the other two are single files in the evidence cache.

## After the hand-back
- 6d8962b8: the three test corrections, confirmed by the lead (out/W8F4-tests.patch is used up).
- c4722673 red, dc0245ae code: the new sentence of a switched off record. NOT RUN yet (no runs allowed); runs-W8F4.sh.

## What was built
- Keep page `patient/auth/keep-account`: h1, the date, then three headed parts (switched off now; until which day you can change your mind; what is gone for good after it), the terms with their tick only when `consent` is there, "Keep my account" (56 px high, the other button 44), "Delete it on that date" with the note that nothing changes before it. After the date: other words, and no sentence promises a day. `delete` sends the choice alone, never a tick. A refusal in `problem` is read from accounts_errors first, then auth_errors.
- My data rights: status "Switched off", "Can be kept until", what comes after, Keep (one press, no confirm: it takes nothing away); no "We answer by" and no "You cannot cancel" for an accepted request; the {days} sentence on the card and in the confirm; for a child its own sentence; the two waits of a parent who is alone, before the button.
- Family: "Not in use now"; only with `keep` the day and the button. Caregivers: the same words, no link, no change, only the end of the link.
- AD-23: the card accepts (typed last 3 digits, or last 4 characters of the request id when operations opened it, the id shown), the refusal as message plus list, the facts (accepted, last day, last notice), the stop as a sentence, the undo with a reason of 10 to 300. Queue: the state and its filter. AD-09: "Switched off until (date)".

## Patches for the lead (tests.patch: run with the code, then taken out of the tree; merge.patch: made on copies, types not checked yet)
- out/W8F4-tests.patch: three of my own committed cases were wrong. deletion.test: an AdminCard has no region name, so the card is found by its heading. keep-account.test: a busy kit button has `invisible` words, so it has no name to find it by. request-status.test: the word map is a full Record and needs the new status (type error without it).
- out/W8F4-merge.patch (made on copies; applies to cde14bbe; its types not checked yet): `switched_off` into both unions, `runDeletion` out (type and four fixtures), `KeepAccountPageProps` into `AccountsPageComponents` with the contract test (18 pages; PHP, NOT run by me), and the NEW optional prop `LookedUpAccount.switchedOffUntil` that F1 must send (AD-09 had no date in the type). `runDeletion => null` in DataRequestController and its line in DataRequestAdminTest are F1's.

## Decided by me, to be read
- Without `deletionWaitDays` the {days} sentence and the two-waits sentence are left out: the page never says a number of its own. The prop should become required when F1 sends it.
- `accounts.admin.lookup.status.closed` now reads "Switched off": only AcceptDeletion sets `closed` (decision 35).
- Keep on the family and data rights pages has no confirm, as "Restore".
- The deletion cases of show.test moved to deletion.test with the new act; "Run the deletion" no longer exists.

## Not proven
- No real server answer: F1 fills the routes and the props. The shapes were compared by eye with F1's uncommitted DeletionAcceptTest (typed, acceptDeletion, undoAccept, reason, stopped).
- A busy kit button loses its name for a screen reader (`invisible`): shared kit, seen again here, not changed.

## New Bangla for the native read (the other changed words are those of the plan's table)
- `accounts.admin.lookup.off_until`: Switched off until {date} | {date} পর্যন্ত বন্ধ আছে
- `accounts.admin.request.delete.title`: Accept the deletion for {name} | {name}-এর মুছে ফেলার অনুরোধ গ্রহণ
- `accounts.admin.request.delete.body`: {name} is switched off at once: no sign-in, and nobody the record was shared with can open it. | {name} সঙ্গে সঙ্গে বন্ধ হবেন: সাইন ইন করা যাবে না, আর যাঁদের সাথে তথ্য শেয়ার করা ছিল তাঁরা কেউ তা খুলতে পারবেন না।
- `accounts.admin.request.delete.more`: Nothing is deleted today. The person, or a parent of a child, can keep the account until the last day, and is told that day. After it the profile and the health data are deleted for good. | আজ কিছু মোছা হবে না। শেষ দিন পর্যন্ত ওই ব্যক্তি, বা শিশুর ক্ষেত্রে মা-বাবা, অ্যাকাউন্টটি রাখতে পারেন, আর সেই তারিখ তাঁদের জানানো হয়। এরপর প্রোফাইল ও স্বাস্থ্য তথ্য স্থায়ীভাবে মুছে যাবে।
- `accounts.admin.request.delete.last4`: Last 4 characters of the request ID | অনুরোধ আইডির শেষ 4টি অক্ষর
- `accounts.admin.request.delete.last4_id`: Request ID: {id} | অনুরোধ আইডি: {id}
- `accounts.admin.request.delete.last4_error`: These are not the last 4 characters of the request ID. | এগুলো অনুরোধ আইডির শেষ 4টি অক্ষর নয়।
- `accounts.admin.request.off.until`: Can be kept until | যে দিন পর্যন্ত রাখা যাবে
- `accounts.admin.request.off.last_notice`: Last notice | শেষ বার্তা
- `accounts.admin.request.off.no_notice`: Not sent yet | এখনও পাঠানো হয়নি
- `accounts.admin.request.off.stopped_since`: Since {date} | {date} থেকে
- `accounts.admin.request.undo.body`: For an accept by mistake. {name} is switched on again at once, and the person is told. The request goes back to "In progress". | ভুল করে গ্রহণ করা হলে। {name} সঙ্গে সঙ্গে আবার চালু হবেন, আর ওই ব্যক্তিকে জানানো হবে। অনুরোধটি আবার "কাজ চলছে" অবস্থায় যাবে।
- `accounts.admin.request.undo.reason`: Reason | কারণ
- `accounts.admin.request.undo.hint`: Say why, in a few words. Do not write a name or a number. | কেন, অল্প কথায় লিখুন। কোনো নাম বা নম্বর লিখবেন না।
- `accounts.data_rights.deletion_confirm_more`: You can cancel the request on this page until we accept it. | আমরা অনুরোধটি গ্রহণ না করা পর্যন্ত এই পাতা থেকে তা বাতিল করতে পারবেন।
- `accounts.data_rights.off_body` (new words, lead's answer to 6 (c); not in the plan's table): Nobody it was shared with, and nobody in the family, can open the record of {name} now. After {date} it is deleted for good. | {name}-এর তথ্য এখন পরিবারের কেউ বা যাঁদের সাথে শেয়ার করা ছিল তাঁরা কেউ খুলতে পারবেন না। {date} তারিখের পর এটি স্থায়ীভাবে মুছে যাবে।
- `accounts.data_rights.off_passed`: The date {date} has passed. The data of {name} has not been deleted yet. | {date} তারিখ পার হয়েছে। {name}-এর তথ্য এখনও মোছা হয়নি।
- `accounts.data_rights.off_passed_keep`: The date {date} has passed. The data of {name} has not been deleted yet. You can still keep the record. | {date} তারিখ পার হয়েছে। {name}-এর তথ্য এখনও মোছা হয়নি। আপনি এখনও এই তথ্য রাখতে পারেন।
- `accounts.data_rights.deletion_days_for`: After we accept, the record of {name} is switched off. You have {days} days to press Keep on this page. Then the data is deleted for good. | আমরা অনুরোধ গ্রহণ করলে {name}-এর তথ্য বন্ধ হবে। এরপর {days} দিনের মধ্যে এই পাতায় "রাখুন" চাপলে তা থাকবে। না হলে তথ্য স্থায়ীভাবে মুছে যাবে।
- `accounts.keep.now_title`: Switched off now | এখন যা বন্ধ আছে
- `accounts.keep.now_body`: You cannot use the app. The people you shared with cannot open your data. You get no reminders from us. | আপনি অ্যাপ ব্যবহার করতে পারছেন না। যাঁদের সাথে শেয়ার করেছেন, তাঁরা আপনার তথ্য খুলতে পারছেন না। আমরা কোনো রিমাইন্ডার পাঠাচ্ছি না।
- `accounts.keep.until_title`: You can change your mind until {date} | {date} পর্যন্ত মত বদলাতে পারবেন
- `accounts.keep.until_title_passed`: You can still change your mind | আপনি এখনও মত বদলাতে পারেন
- `accounts.keep.until_body`: Press "Keep my account" and you have everything back, except what somebody else changed or what has run out. Signing in or closing this page changes nothing. | "আমার অ্যাকাউন্ট রাখুন" চাপলে সব ফিরে পাবেন। শুধু অন্য কেউ যা বদলেছেন বা যার মেয়াদ শেষ হয়েছে, তা ফিরবে না। শুধু সাইন ইন করলে বা এই পাতা বন্ধ করলে কিছু বদলায় না।
- `accounts.keep.after_title`: Gone for good after {date} | {date} তারিখের পর যা স্থায়ীভাবে মুছে যাবে
- `accounts.keep.after_title_passed`: Gone for good once it is deleted | মোছা হলে যা আর ফিরবে না
- `accounts.keep.after_body`: Your profile and your health data. After that day nobody can bring them back, and neither can we. | আপনার প্রোফাইল ও স্বাস্থ্য তথ্য। ওই দিনের পর কেউ তা ফিরিয়ে আনতে পারবেন না, আমরাও না।
- `accounts.keep.after_body_passed`: Your profile and your health data. This can happen any day now. Then nobody can bring them back, and neither can we. | আপনার প্রোফাইল ও স্বাস্থ্য তথ্য। এখন যেকোনো দিন এটি মোছা হতে পারে। তখন কেউ তা ফিরিয়ে আনতে পারবেন না, আমরাও না।
- `accounts.keep.delete_passed`: Let it be deleted | মুছে যেতে দিন
