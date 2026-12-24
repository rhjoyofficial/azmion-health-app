# verify W8E2R: WP-08, second round of the staff screens

Branch wp/08-e2-round2, worktree healthcare-app-wp08-e2. PHP changed only by the two follow-ups at the end of this text.

## What the pages do now
- **Number move** (`pages/admin/accounts/phone-move.tsx`, new `kit/accounts/phone-move-parts.tsx`): signs of trouble, then the step that is due, then the refusal, then the facts. Both full numbers on a press (`actions.numbers`, React state only). The check sends `face_matched` and `old_number_answer`; "does not know" on a normal move leads to a refusal and is saved as an answer, never called checked. The warning can be sent from the page. Every fact that keeps the approval away is a sentence in place of the button. The approval sends `checked_at` as it was when its dialog opened. A refusal of the server is brought into view.
- **Way back**: how the account left the number, what locked it, both sides, the first move with its photos, "Changed since the move" before and after the decision, own words for approve and refuse, "unclear: do not approve".
- **Queue**: marks for a way back, other numbers, stopped and refused before.
- **AD-09**: search by a number the account left, lock for that number (or "ask an admin"), what the lock is, what an unlock means, who may unlock.
- **Legal holds**: `otherHoldRemains` in the row and in the release dialog.
- **Data request**: a refusal under a form field (`status` with `request_step_not_open`) was silent when the form was gone after it; now it is said on the page.
- **Consent text**: a draft whose two languages have the same title or text says so (it said "both languages are required").
- **History**: words for `data_request` and `account` and their actions.
- **Bangla**: "ব্যক্তি" on all staff pages (25 values) and in 5 errors only staff read; those 5 are D1's sentences with that one word changed.

## E2-ROUND2 items
1 done (see "different from the paper"). 2 D1's and C's sentences are shown as they are, one key each. 3 test added, it was right already. 4 and 5 done. 6 was built in round one, checked against C's props; the same-words sentence is new. 7 `otherHoldRemains` and `status` done; `outcome_required`, retry: in place since round one, not changed; `cancelUrl` is on a patient page, not here.

## Different from the paper
- "Reveal with a reason": the route takes no reason (each press is one audit row and one access row). The page says that each press is logged and asks no reason.
- "A disabled button always says why": there is no disabled button. The tests of round one hold that no approval button is there, so the sentences stand in its place.

## Not in the server's props
- Why THIS viewer gets no `approve` address (admin needed, right to unlock missing): the page states the rule and "Is that you, and is there no button? Load this page again".
- That the request is about the viewer's own number (`phone_move_own_number`): known only after the press.

## Existing tests changed in the red commit (decision 37)
`phone-move.test.tsx`: the check and the approval send the new fields. `phone-move-words.test.tsx`: the check is filled in whole. `lookup.test.tsx`, `phone-moves.test.tsx`, `kit/test/accounts-admin.ts`: the new props only.

## Evidence
- Red: `out/W8E2R-redall.txt`, 70 failing, 11 of 14 files. Green before the browser round: 468 of 469, 29 files (all pages of this round and their neighbours; the one red is the wrong test below). After it: `out/W8E2R-green1.txt`, 455 of 455, 30 files (accounts pages, kit/accounts, i18n), with the patch in the tree. Holds, data requests, consent pages and history did not change after their green run.
- `out/W8E2R-green2.txt`: types 0 (both configs), lint 0, format 0.
- `out/W8E2R-browser.txt`: Chromium, 17 states x 390 and 1440 x bn and en x Light and Night = 136 of 136: nothing past the edge, axe with contrast clean, dialogs too. Pictures: `w8e2r/shots/`.
- WRONG TEST, not edited: `phone-move-return.test.tsx` "puts the first move, its check and its photo beside the new photo" finds "Rafiq Hasan" twice, because the signed-in admin of the test frame has the same name. Patch: `out/W8E2R-test-fix.patch`. The lead applied it (8fb1fbbf).
- LangPlaceholdersTest: green in the follow-up (php3 below).

## Follow-ups by decision of the lead, 23 Dec 2026 ("does not know")
1. **Face** (red e2c99770, code 2b6ff741). On a normal move the answer is written without the face tick (409 `phone_move_owner_does_not_know`, answer kept, face null, audit row). On a way back and with every other answer the face stays required.
2. **Note** (red 9770862b, code ab01a819). With "does not know" no check note is asked for, on a normal move and on a way back; the reason is required and stays in the audit row. Every other answer needs a note of 10 characters or more.
Both rules stand in `CheckNumberMoveRequest` and again in `CheckSupportNumberMove`, under the row lock (field errors on `face_matched` and `note`, both at once when both are missing).
- Page: the note field goes with that answer, its text is kept for another answer and never sent with this one; an error of the server about the hidden field is said on the page. The hint of the way back says "Choose what they said", not "Write down".
- A note that is sent all the same with "does not know" is dropped on a normal move and kept on a way back (`check_note`), as before.
- Pinned test: `phone-move-steps.test.tsx` "is saved before anybody was seen on video, with no tick" wanted the note. Patch `out/W8E2R-note-test-fix.patch`, committed by the lead. Until then this one test is red.
- Red: face 6 PHP + 1 page test (`out/W8E2R-face-red-*.txt`), note 19 PHP + 3 page tests (`out/W8E2R-note-red-*.txt`).
- Green: php1 104 of 104 (`out/W8E2R-note-php1.txt`: calls, checker, claims, closing, code, expiry, history, job guards, limits); php2a 110 of 110 (objection, owner lock, wait, warning, support move and its web form); php2b 62 of 62 (way back, its families, the decision); php3 111 of 111, run before the note code (`out/W8E2R-face-php3.txt`: placeholders, translations, validation messages, page contracts, look-up, consent publish, step-up list, admin wiring). A first php2 of the note code ended with 124 while Docker was paused and does not count.
- Larastan 0 on the 3 app files, Pint 0 (`out/W8E2R-note-static.txt`). Page tests with the patch 176 of 176, types 0, lint 0, format 0 (`out/W8E2R-note-js.txt`). On the head a2dad077, without the patch: 175 of 176, the one red is the pinned test (`out/W8E2R-note-head.txt`).
- Chromium: 3 states x 390 and 1440 x bn and en x Light and Night = 24 of 24, nothing past the edge, axe with contrast clean (`out/W8E2R-note-browser.txt`), run before the one hint of the way back changed. Pictures `w8e2r/shots/W8E2R-note-*.png`.
- Not proven: the page against the real server; the Bangla by a native reader.


## New and changed Bangla for the native read

- `accounts.admin.person_id` (changed)
  - ব্যক্তির আইডি
  - Person ID

- `accounts.admin.lookup.removed.description` (changed)
  - এই ব্যক্তি যেসব পরিবার দেখেন, সেখান থেকে বাদ দেওয়া নির্ভরশীল সদস্য। কারও জন্য ডেটার অনুরোধ খুলতে আইডি কপি করে ‘ডেটা অধিকারের অনুরোধ’ পাতায় যান।
  - Dependants removed from the families this person manages. To open a data request for one of them, copy the ID and go to Data rights requests.

- `accounts.admin.move.description` (changed)
  - আগে ব্যক্তিকে যাচাই করুন। স্থানান্তরের অনুমোদন দেবেন অন্য একজন স্টাফ।
  - Check the person first. A different staff member approves the move.

- `accounts.admin.move.typed_note` (changed)
  - শুধু মিলেছে কি না তা রাখা হয়; ব্যক্তি যা লিখেছিলেন তা রাখা হয় না।
  - Only the result of each comparison is kept, never what the person typed.

- `accounts.admin.move.step1.title` (changed)
  - ধাপ 1: ব্যক্তিকে যাচাই করুন
  - Step 1: check the person

- `accounts.admin.move.step1.body` (changed)
  - নতুন নম্বরে ব্যক্তিকে ভিডিও কল করুন। ছবির সঙ্গে চেহারা মিলিয়ে দেখুন এবং অ্যাকাউন্ট নিয়ে প্রশ্ন করুন।
  - Call the person on video on the new number. Compare the face with the photo and ask about the account.

- `accounts.admin.requests.column.person` (changed)
  - ব্যক্তি
  - Person

- `accounts.admin.requests.open.person` (changed)
  - ব্যক্তির আইডি
  - Person ID

- `accounts.admin.requests.open.error.person` (changed)
  - ব্যক্তির আইডি লিখুন।
  - Type the person ID.

- `accounts.admin.texts.description` (changed)
  - ব্যক্তিরা যে লেখাগুলোতে সম্মতি দেন, কী ও সংস্করণ অনুযায়ী। সাইন আপের আবশ্যক লেখার নতুন সংস্করণ হলে প্রত্যেক রোগীকে সঙ্গে সঙ্গে আবার সম্মতি দিতে হয়।
  - The texts people agree to, by key and version. A new version of the required sign-up text asks every patient again, at once.

- `accounts.admin.texts.audience.invitee` (changed)
  - আমন্ত্রিত ব্যক্তি
  - Invited people

- `accounts.admin.text.description.retired` (changed)
  - এটি পুরোনো সংস্করণ। ব্যক্তিরা যেভাবে সম্মতি দিয়েছিলেন সেভাবেই রাখা আছে।
  - A retired version, kept as people agreed to it.

- `accounts.admin.log.description` (changed)
  - একজন ব্যক্তি যত সম্মতি দিয়েছেন বা প্রত্যাহার করেছেন, লেখার সংস্করণসহ।
  - Every consent a person gave or withdrew, with the text version.

- `accounts.admin.log.form_title` (changed)
  - একজন ব্যক্তি খুঁজুন
  - Find a person

- `accounts.admin.log.by.person` (changed)
  - ব্যক্তির আইডি
  - Person ID

- `accounts.admin.log.start.message` (changed)
  - হুবহু ফোন নম্বর অথবা ব্যক্তির আইডি লিখুন।
  - Type an exact phone number or a person ID.

- `accounts.admin.log.start.reason` (changed)
  - আপনার দায়িত্বে লিখিত কারণ ছাড়া সম্মতির ইতিহাস দেখা যায় না। কারণ না দেওয়া পর্যন্ত ব্যক্তির নাম বা কোনো সারি দেখানো হবে না।
  - Your role sees a consent history only with a written reason. Until then neither the person nor any row is shown.

- `accounts.admin.log.empty.message` (changed)
  - এই ব্যক্তির জন্য এখনো কিছু রেকর্ড হয়নি।
  - Nothing is recorded for this person yet.

- `accounts.admin.holds.description` (changed)
  - আইনি সংরক্ষণ থাকলে একজন ব্যক্তির ডেটা বা একটি পরামর্শ মুছে ফেলা যায় না, যতক্ষণ না তা তুলে নেওয়া হয়। এতে ব্যক্তির নিজের ডেটা ডাউনলোড বা সম্মতির অধিকার আটকায় না।
  - A legal hold stops the deletion of a person's data, or of one consult, until it is released. It never blocks the person's own export or consent rights.

- `accounts.admin.holds.place.description` (changed)
  - সংরক্ষণ থাকা পর্যন্ত এই ব্যক্তির মুছে ফেলার অনুরোধ প্রত্যাখ্যান হবে এবং এই ডেটা রাখা হবে।
  - While the hold stands, a deletion request for this person is refused and this data is kept.

- `accounts.admin.holds.type.person` (changed)
  - ব্যক্তি
  - Person

- `accounts.admin.holds.id.person` (changed)
  - ব্যক্তির আইডি
  - Person ID

- `accounts.admin.holds.error.person` (changed)
  - ব্যক্তির আইডি লিখুন।
  - Type the person ID.

- `accounts.admin.holds.release.body` (changed)
  - তুলে নেওয়ার পর এই সংরক্ষণ আর এই ব্যক্তির ডেটা মুছে ফেলা আটকাবে না। অন্য কোনো সংরক্ষণ না থাকলে মুছে ফেলার অনুরোধ আবার চালানো যাবে। কে, কখন এবং কেন সংরক্ষণ তুলে নিলেন তা প্রত্যেক চালু অ্যাডমিনকে জানানো হবে।
  - After the release, this hold no longer stops the deletion of this person's data. If no other hold stands, a deletion request can run again. Every active admin is told who released the hold, when and why.

- `accounts.admin.holds.empty.message` (changed)
  - কোনো ব্যক্তি বা পরামর্শের ওপর দেওয়া সংরক্ষণ এখানে দেখা যাবে।
  - A hold placed on a person or a consult shows here.

- `accounts.admin.move.summary` (new)
  - {name}: {old} থেকে {new} নম্বরে
  - {name}: from {old} to {new}

- `accounts.admin.move.summary_return` (new)
  - {name}: {old} থেকে ফিরে {new} নম্বরে
  - {name}: from {old} back to {new}

- `accounts.admin.move.fact.now` (new)
  - এখনকার নম্বর
  - Number it has now

- `accounts.admin.move.fact.left` (new)
  - আগের নম্বর, যা ফেরত চাওয়া হয়েছে
  - Number it left, asked back

- `accounts.admin.move.fact.warned` (new)
  - সতর্কবার্তা গেছে
  - Warning sent

- `accounts.admin.move.fact.not_warned` (new)
  - এখনো যায়নি
  - No warning sent yet

- `accounts.admin.move.fact.closes` (new)
  - নিজে থেকে বন্ধ হবে
  - Closes by itself on

- `accounts.admin.move.expired.title` (new)
  - এই অনুরোধের সময় শেষ
  - The time of this request is over

- `accounts.admin.move.expired.body` (new)
  - সময় শেষ হয়েছে {when}। এটি আর যাচাই বা অনুমোদন করা যাবে না। অনুরোধটি প্রত্যাখ্যান করুন, অথবা ব্যক্তিকে নতুন অনুরোধ পাঠাতে বলুন।
  - Its time ended on {when}. It can no longer be checked or approved. Refuse it, or ask the person to send a new request.

- `accounts.admin.move.warn.title` (new)
  - পুরনো নম্বরে এখনো সতর্কবার্তা যায়নি
  - The old number has not had the warning

- `accounts.admin.move.warn.title_return` (new)
  - এখনকার নম্বরে এখনো সতর্কবার্তা যায়নি
  - The number it has now has not had the warning

- `accounts.admin.move.warn.body` (new)
  - আগে এটি পাঠান। সতর্কবার্তা না গেলে কেউ অনুমোদন দিতে পারবেন না, আর অপেক্ষার সময়ও তখন থেকেই শুরু হয়।
  - Send it first. Nobody can approve before the warning is sent, and the waiting time starts only then.

- `accounts.admin.move.warn.send` (new)
  - সতর্কবার্তা পাঠান
  - Send the warning

- `accounts.admin.move.denied.title` (new)
  - পুরনো নম্বরের ব্যক্তি এই স্থানান্তরের কথা জানেন না
  - The old number does not know about this move

- `accounts.admin.move.denied.body` (new)
  - স্টাফ পুরনো নম্বরে কল করে এই উত্তর পেয়েছেন। কেউ হয়তো অ্যাকাউন্টটি দখল করার চেষ্টা করছেন। অনুরোধটি প্রত্যাখ্যান করুন। কলে ভুল ব্যক্তিকে পেয়ে থাকলে আবার কল করে নতুন উত্তর লিখুন।
  - Staff called the old number, and this was the answer. Somebody may be trying to take the account. Refuse the request. If that call reached the wrong person, call again and write the new answer.

- `accounts.admin.move.denied.chosen` (new)
  - এই উত্তরে যাচাই গণ্য হবে না
  - With this answer the check does not count

- `accounts.admin.move.denied.chosen_body` (new)
  - কেউ হয়তো অ্যাকাউন্টটি দখল করার চেষ্টা করছেন। অনুরোধটি প্রত্যাখ্যান করুন। পরে আবার কল করতে চাইলে উত্তরটি সংরক্ষণ করুন, যাতে পরের জন এটি পড়তে পারেন।
  - Somebody may be trying to take the account. Refuse the request. If you want to call again later, save this answer, so that the next person reads it.

- `accounts.admin.move.denied.refuse` (new)
  - এখনই প্রত্যাখ্যান করুন
  - Refuse now

- `accounts.admin.move.care.title` (new)
  - সিদ্ধান্তের আগে এটি পড়ুন
  - Read this before you decide

- `accounts.admin.move.care.other_claims` (new)
  - এই অ্যাকাউন্টের জন্য অন্য নম্বর থেকে অনুরোধ: {n}টি। তাঁদের অন্তত একজন মালিক নন।
  - Requests for this account from other numbers: {n}. At least one of these people is not the owner.

- `accounts.admin.move.care.other_accounts` (new)
  - যে নম্বর থেকে চাওয়া হয়েছে, সেখান থেকে অন্য অ্যাকাউন্টের জন্য অনুরোধ: {n}টি। এটি চুরির লক্ষণ হতে পারে।
  - Requests from the asking number for other accounts: {n}. This can be a sign of theft.

- `accounts.admin.move.care.objected` (new)
  - গত {days} দিনে মালিক আগের যত অনুরোধ থামিয়েছেন: {n}টি।
  - Earlier requests the owner stopped in the last {days} days: {n}.

- `accounts.admin.move.care.objected_last` (new)
  - শেষবার {when}।
  - The last time was {when}.

- `accounts.admin.move.care.refused` (new)
  - গত {days} দিনে স্টাফ আগের যত অনুরোধ প্রত্যাখ্যান করেছেন: {n}টি।
  - Earlier requests staff refused in the last {days} days: {n}.

- `accounts.admin.move.care.tries` (new)
  - এই নম্বর থেকে এই অ্যাকাউন্টের জন্য {n} বার অনুরোধ এসেছে। নতুন চেষ্টায় শুধু ছবি যোগ হয়; মিলের ফল প্রথমবারের।
  - This number asked for this account {n} times. A new try only adds a photo; the match results are from the first one.

- `accounts.admin.move.care.mismatch` (new)
  - লেখা নাম বা জন্মতারিখ অ্যাকাউন্টের সঙ্গে মেলেনি। কলে এটি জিজ্ঞাসা করুন।
  - The typed name or birth date does not match the account. Ask about it on the call.

- `accounts.admin.move.numbers.title` (new)
  - দুটি নম্বরেই নিজে কল করুন
  - Call both numbers yourself

- `accounts.admin.move.numbers.body` (new)
  - শুধু এই দুটি নম্বরে কল করুন। এই অনুরোধ নিয়ে কেউ নিজে থেকে কল করলে তাঁকে বিশ্বাস করবেন না।
  - Use only these two numbers. Do not trust somebody who calls in about this request.

- `accounts.admin.move.numbers.show` (new)
  - দুটি পুরো নম্বর দেখান
  - Show both full numbers

- `accounts.admin.move.numbers.logged` (new)
  - যতবার দেখবেন, ততবার লগ হবে। পাতা ছাড়লে নম্বর আর দেখা যাবে না।
  - Each time you show them, it is logged. They are gone when you leave this page.

- `accounts.admin.move.numbers.failed` (new)
  - নম্বর দেখানো গেল না। ইন্টারনেট সংযোগ দেখে আবার চেষ্টা করুন।
  - The numbers could not be shown. Check your connection and try again.

- `accounts.admin.move.step1.body_return` (new)
  - দুটি নম্বরেই কল করে দুজনের উত্তর লিখুন। যে নম্বর থেকে চাওয়া হয়েছে, সেই ব্যক্তিকে ভিডিওতে দেখুন এবং দুই অনুরোধের ছবির সঙ্গে চেহারা মেলান।
  - Call both numbers and write down both answers. See the person on the asking number on video, and compare the face with the photos of both requests.

- `accounts.admin.move.face` (new)
  - আমি নতুন নম্বরে ভিডিও কল করেছি এবং চেহারা ছবির সঙ্গে মিলেছে
  - I called the new number on video, and the face matches the photo

- `accounts.admin.move.face_return` (new)
  - যে নম্বর থেকে চাওয়া হয়েছে, আমি সেখানে ভিডিও কল করেছি এবং চেহারা ছবির সঙ্গে মিলেছে
  - I called the asking number on video, and the face matches the photo

- `accounts.admin.move.face_hint` (new)
  - ভিডিওতে কেউ না ধরলে পরে আবার কল করুন। চেহারা না মিললে অনুরোধটি প্রত্যাখ্যান করুন।
  - Nobody answers on video? Call again later. The face does not match? Refuse the request.

- `accounts.admin.move.error.face` (new)
  - ভিডিও কলের পর এখানে টিক দিন। চেহারা না মিললে অনুরোধটি যাচাই হয়েছে বলা যাবে না।
  - Tick this after the video call. Without a matching face the request cannot be checked.

- `accounts.admin.move.answer` (new)
  - পুরনো নম্বরের ব্যক্তি কী বললেন?
  - What did the person on the old number say?

- `accounts.admin.move.answer_return` (new)
  - এখনকার নম্বরের ব্যক্তি কী বললেন?
  - What did the person on the number it has now say?

- `accounts.admin.move.answer_hint` (new)
  - পুরনো নম্বরটি হয়তো এখনো মালিকের কাছেই আছে। সিদ্ধান্তের আগে সেখানে কল করুন।
  - The owner may still have the old number. Call it before you decide.

- `accounts.admin.move.answer_hint_return` (new)
  - তিনি যা বলেছেন তা বেছে নিন। কোনো উত্তরেই এই যাচাই আটকাবে না, তবে যিনি অনুমোদন দেবেন তিনি এটি পড়বেন।
  - Choose what they said. No answer stops this check, but the person who approves reads it.

- `accounts.admin.move.answer.knows` (new)
  - এই অনুরোধের কথা জানেন
  - They know about this request

- `accounts.admin.move.answer.does_not_know` (new)
  - এর কথা জানেন না
  - They do not know about it

- `accounts.admin.move.answer.no_answer` (new)
  - কেউ কল ধরেননি
  - Nobody answered

- `accounts.admin.move.error.answer` (new)
  - এই নম্বরেও কল করুন, তারপর উত্তর বেছে নিন।
  - Call this number too, then choose the answer.

- `accounts.admin.move.answer.save` (new)
  - উত্তরটি সংরক্ষণ করুন
  - Save this answer

- `accounts.admin.move.answer.save_title` (new)
  - পুরনো নম্বরের ব্যক্তি জানেন না, এটি সংরক্ষণ করবেন?
  - Save that the old number does not know?

- `accounts.admin.move.answer.save_body` (new)
  - অনুরোধটি যাচাই হয়েছে বলে চিহ্নিত হবে না। পরে যিনি এটি খুলবেন, তিনি আগে এই উত্তর পড়বেন।
  - The request is not marked as checked. The next person who opens it reads this answer first.

- `accounts.admin.move.first_checker` (new)
  - এই অনুরোধ যে স্থানান্তর ফেরাতে চায়, সেটি আপনিই যাচাই করেছিলেন। এটি যাচাই ও অনুমোদন করবেন অন্য দুজন।
  - You checked the move that this request wants to undo. Two other people must check and approve it.

- `accounts.admin.move.check.not_open` (new)
  - এখন আপনি যাচাই করতে পারবেন না। পাতাটি আবার লোড করুন।
  - The check is not open to you now. Load this page again.

- `accounts.admin.move.before.title` (new)
  - অনুমোদনের আগে যা দরকার
  - What the approval still needs

- `accounts.admin.move.before.title_ready` (new)
  - অনুমোদন দেওয়ার আগে
  - Before you approve

- `accounts.admin.move.before.check` (new)
  - আগে ধাপ 1: একজনকে ব্যক্তিটিকে যাচাই করতে হবে।
  - Step 1 comes first: somebody must check the person.

- `accounts.admin.move.before.warning` (new)
  - আগে সতর্কবার্তা পাঠাতে হবে। অপেক্ষার সময় তখন থেকে শুরু হবে।
  - The warning text must be sent first. The waiting time starts then.

- `accounts.admin.move.before.expired` (new)
  - এখন আর অনুমোদন দেওয়া যাবে না। এই অনুরোধের সময় শেষ হয়েছে {when}।
  - It is too late for an approval. The time of this request ended on {when}.

- `accounts.admin.move.before.admin_claims` (new)
  - শুধু অ্যাডমিন এটি অনুমোদন করতে পারবেন: আরেকটি নম্বর থেকেও এই অ্যাকাউন্ট চাওয়া হয়েছে।
  - Only an admin can approve this: another number also asks for this account.

- `accounts.admin.move.before.admin_objected` (new)
  - শুধু অ্যাডমিন এটি অনুমোদন করতে পারবেন: মালিক আরেকটি অনুরোধ থামিয়েছেন {when}।
  - Only an admin can approve this: the owner stopped another request on {when}.

- `accounts.admin.move.before.admin` (new)
  - শুধু অ্যাডমিন এটি অনুমোদন করতে পারবেন: এই অ্যাকাউন্ট নিয়ে আপত্তি আছে।
  - Only an admin can approve this: somebody disputes this account.

- `accounts.admin.move.before.unlock` (new)
  - এই অনুমোদনে একটি লক করা অ্যাকাউন্টও খুলে যায়। যিনি অ্যাকাউন্ট আনলক করতে পারেন, শুধু তিনিই অনুমোদন দিতে পারবেন।
  - This approval also opens a locked account. Only somebody who may unlock accounts can give it.

- `accounts.admin.move.before.reload` (new)
  - আপনিই সেই ব্যক্তি, তবু বোতাম নেই? পাতাটি আবার লোড করুন।
  - Is that you, and is there no button? Load this page again.

- `accounts.admin.move.before.unclear` (new)
  - মালিক কে তা স্পষ্ট নয়? তাহলে অনুমোদন দেবেন না। ব্যক্তি অফিসে এসে কাগজ না দেখানো পর্যন্ত অ্যাকাউন্ট লক থাকবে, এতে কোনো পক্ষের ক্ষতি নেই।
  - Is it unclear who the owner is? Then do not approve. The account stays locked, which harms neither side, until the person shows their paper in the office.

- `accounts.admin.move.result.face` (new)
  - ভিডিও কলে চেহারা
  - Face on the video call

- `accounts.admin.move.result.face_matched` (new)
  - ছবির সঙ্গে মিলেছে
  - Matches the photo

- `accounts.admin.move.result.not_written` (new)
  - লেখা নেই
  - Not written down

- `accounts.admin.move.result.answer` (new)
  - পুরনো নম্বরের ব্যক্তি
  - Person on the old number

- `accounts.admin.move.result.answer_return` (new)
  - এখনকার নম্বরের ব্যক্তি
  - Person on the number it has now

- `accounts.admin.move.result.checked_at` (new)
  - যাচাইয়ের সময়
  - Checked on

- `accounts.admin.move.approve.after` (new)
  - ব্যক্তিকে পরের সাইন ইনে নতুন পিন ঠিক করতে হবে। পুরনো নম্বরে একটি মেসেজ যাবে, তার লিংক দিয়ে অ্যাকাউন্ট লক করা যায়।
  - The person chooses a new PIN at the next sign-in. The old number gets a text with a link that can lock the account.

- `accounts.admin.move.approve.title_return` (new)
  - {name}-এর অ্যাকাউন্ট আগের নম্বরে ফিরিয়ে দেবেন?
  - Give the account of {name} back to the number it left?

- `accounts.admin.move.approve.body_return` (new)
  - অ্যাকাউন্টটি {old} থেকে আবার {new} নম্বরে যাবে এবং লক খুলে যাবে। সব ডিভাইস থেকে সাইন আউট হবে, আর ব্যক্তিকে নতুন পিন ঠিক করতে হবে। স্থানান্তরের পর যা শেয়ার করা হয়েছে এবং যাঁদের আমন্ত্রণ জানানো হয়েছে, সেগুলো শেষ হবে।
  - The account goes from {old} back to {new}, and its lock opens. Every device is signed out, and the person chooses a new PIN. What was shared, and who was invited, since the move ends.

- `accounts.admin.move.approve.confirm_return` (new)
  - নম্বরটি ফিরিয়ে দিন
  - Give the number back

- `accounts.admin.move.refuse.card` (new)
  - কিছু ঠিক না থাকলে
  - If something is not right

- `accounts.admin.move.refuse.card_body` (new)
  - যেকোনো সময় প্রত্যাখ্যান করা যায়, অপেক্ষার সময়ও। কোনো নম্বর বদলাবে না।
  - You can refuse at any time, also during the waiting time. No number is changed.

- `accounts.admin.move.refuse.body_return` (new)
  - {name}-এর অ্যাকাউন্ট লক থাকবে, এখনকার নম্বরেই। এই অনুরোধ বন্ধ হয়ে যাবে এবং আর খোলা যাবে না।
  - The account of {name} stays locked, with the number it has now. This request is closed and cannot be opened again.

- `accounts.admin.move.closed.completed` (new)
  - এই অনুরোধের কাজ শেষ। এখানে আর কিছু করার নেই।
  - This request is finished. Nothing is left to do here.

- `accounts.admin.move.closed.rejected` (new)
  - এই অনুরোধ বন্ধ। ব্যক্তির এখনো দরকার হলে নম্বর হারানোর পাতা থেকে নতুন অনুরোধ পাঠাবেন।
  - This request is closed. If the person still needs it, they send a new request from the lost number page.

- `accounts.admin.move.back.title` (new)
  - এই অ্যাকাউন্টের ছেড়ে আসা একটি নম্বর একজন ফেরত চাইছেন
  - Somebody asks for a number this account left

- `accounts.admin.move.back.left_support` (new)
  - {when} এই অ্যাকাউন্ট এই নম্বর ছেড়ে গেছে, সাপোর্টের মাধ্যমে।
  - This account moved away from this number on {when}, by support.

- `accounts.admin.move.back.left_both_codes` (new)
  - {when} এই অ্যাকাউন্ট এই নম্বর ছেড়ে গেছে, দুই নম্বরের কোড দিয়ে।
  - This account moved away from this number on {when}, by both codes.

- `accounts.admin.move.back.left_support_undated` (new)
  - এই অ্যাকাউন্ট এই নম্বর ছেড়ে গেছে, সাপোর্টের মাধ্যমে।
  - This account moved away from this number, by support.

- `accounts.admin.move.back.left_both_codes_undated` (new)
  - এই অ্যাকাউন্ট এই নম্বর ছেড়ে গেছে, দুই নম্বরের কোড দিয়ে।
  - This account moved away from this number, by both codes.

- `accounts.admin.move.back.locked_link` (new)
  - এই নম্বরে পাঠানো লিংক দিয়ে অ্যাকাউন্টটি লক করা হয়েছে {when}।
  - The link sent to this number locked it on {when}.

- `accounts.admin.move.back.locked_admin` (new)
  - এই নম্বর থেকে একজন জানানোর পর অ্যাডমিন অ্যাকাউন্টটি লক করেছেন {when}।
  - An admin locked it on {when} after somebody asked by this number.

- `accounts.admin.move.back.holder` (new)
  - এই সিম যাঁর কাছে আছে, তিনি মালিক হতে পারেন, আবার এমন কেউও হতে পারেন যাঁর হাতে মালিকের পুরনো ফোন আছে।
  - The holder of this SIM may be the owner, or somebody who has the owner's old phone.

- `accounts.admin.move.both_sides.title` (new)
  - দুই পক্ষই বলছেন অ্যাকাউন্টটি তাঁদের।
  - Both sides say the account is theirs.

- `accounts.admin.move.both_sides.body` (new)
  - এখনকার নম্বরের ব্যক্তি আপত্তি জানিয়েছেন {when}।
  - The person on the number it has now objected on {when}.

- `accounts.admin.move.both_sides.open` (new)
  - অনুরোধটি খোলা আছে। আপত্তির আগের যাচাই বাদ হয়েছে: দুটি নম্বরেই আবার কল করুন।
  - The request stays open. Every check from before is gone: call both numbers again.

- `accounts.admin.move.changed.title` (new)
  - স্থানান্তরের পর যা বদলেছে
  - Changed since the move

- `accounts.admin.move.changed.ask` (new)
  - অনুমোদন দিলেও এগুলো আগের মতো হবে না। ফোনে মালিককে এগুলো নিয়ে জিজ্ঞাসা করুন।
  - The approval does not undo these. Ask the owner about these on the phone.

- `accounts.admin.move.changed.done` (new)
  - অনুমোদনে এগুলো আগের মতো হয়নি। ফোনে মালিককে এগুলো নিয়ে জিজ্ঞাসা করুন।
  - The approval did not undo these. Ask the owner about these on the phone.

- `accounts.admin.move.changed.holder_given` (new)
  - {family} পরিবারের দায়িত্ব {name}-কে দেওয়া হয়েছে {when}।
  - The family {family} was handed to {name} on {when}.

- `accounts.admin.move.changed.dependant_removed` (new)
  - {name}-কে {family} পরিবার থেকে বাদ দেওয়া হয়েছে {when}। সীমিত সময় পর্যন্ত ফিরিয়ে আনা যায়।
  - {name} was removed from the family {family} on {when}. This can be undone for a limited time.

- `accounts.admin.move.changed.family_left` (new)
  - এই অ্যাকাউন্ট {family} পরিবার ছেড়ে গেছে {when}।
  - This account left the family {family} on {when}.

- `accounts.admin.move.changed.someone` (new)
  - অন্য একজন প্রাপ্তবয়স্ক
  - another adult

- `accounts.admin.move.first.title` (new)
  - এই অনুরোধ যে স্থানান্তর ফেরাতে চায়
  - The move this request wants to undo

- `accounts.admin.move.first.not_checked` (new)
  - সেই স্থানান্তর কেউ যাচাই করেননি: দুই নম্বরের কোড লেখা হয়েছিল।
  - Nobody checked that move: the codes of both numbers were typed.

- `accounts.admin.move.first.evidence` (new)
  - সেই স্থানান্তরের ছবি
  - Photos of that move

- `accounts.admin.lookup.left.title` (new)
  - আপনি যে নম্বর খুঁজেছেন, এই অ্যাকাউন্ট সেটি ছেড়ে গেছে
  - This account left the number you searched

- `accounts.admin.lookup.left.support` (new)
  - {when} সাপোর্টের মাধ্যমে নম্বরটি ছেড়েছে। দুজন স্টাফ সিদ্ধান্ত নিয়েছিলেন।
  - It left that number on {when}, by support. Two staff members decided it.

- `accounts.admin.lookup.left.both_codes` (new)
  - {when} দুই নম্বরে পাঠানো কোড দিয়ে নম্বরটি ছেড়েছে।
  - It left that number on {when}, with a code to both numbers.

- `accounts.admin.lookup.left.plain` (new)
  - {when} নম্বরটি ছেড়েছে।
  - It left that number on {when}.

- `accounts.admin.lookup.left.now` (new)
  - নিচের ফোন নম্বরটি এখনকার। যিনি কল করেছেন তিনি মালিক হতে পারেন, আবার এমন কেউও হতে পারেন যাঁর হাতে মালিকের পুরনো ফোন আছে।
  - The phone below is the number it has now. The caller may be the owner, or somebody who has the owner's old phone.

- `accounts.admin.lookup.left.act` (new)
  - যিনি কল করেছেন তিনি কি বলছেন, স্থানান্তরটি তিনি করেননি? তাহলে ছেড়ে আসা নম্বরের জন্য অ্যাকাউন্টটি লক করুন। তখন কেউ এটি ব্যবহার করতে পারবেন না, আর তিনি নম্বর হারানোর পাতা থেকে এটি ফেরত চাইতে পারবেন।
  - Does the caller say that they did not make this move? Lock the account for the number it left. Then nobody can use it, and the caller can ask for it back on the lost-number page.

- `accounts.admin.lookup.left.admin_only` (new)
  - যিনি কল করেছেন তিনি কি বলছেন, স্থানান্তরটি তিনি করেননি? ছেড়ে আসা নম্বরের জন্য অ্যাকাউন্ট লক করতে পারেন শুধু অ্যাডমিন। একজন অ্যাডমিনকে এখনই এই নম্বরটি খুঁজতে বলুন।
  - Does the caller say that they did not make this move? Only an admin can lock the account for the number it left. Ask an admin to search this number now.

- `accounts.admin.lookup.return` (new)
  - ছেড়ে আসা নম্বরের জন্য লক করুন
  - Lock for the number it left

- `accounts.admin.lookup.return.title` (new)
  - {name}-এর অ্যাকাউন্ট ছেড়ে আসা নম্বরের জন্য লক করবেন?
  - Lock the account of {name} for the number it left?

- `accounts.admin.lookup.return.body` (new)
  - সব ডিভাইস সঙ্গে সঙ্গে সাইন আউট হবে এবং কেউ সাইন ইন করতে পারবেন না। ছেড়ে আসা নম্বরটি যাঁর কাছে আছে, তিনি নম্বর হারানোর পাতা থেকে অ্যাকাউন্ট ফেরত চাইতে পারবেন। দুজন স্টাফ সিদ্ধান্ত নেবেন।
  - Every device is signed out at once and nobody can sign in. The holder of the number it left can ask for the account back on the lost-number page. Two staff members decide it.

- `accounts.admin.lookup.locked.title` (new)
  - ছেড়ে আসা নম্বরের জন্য লক করা
  - Locked for the number it left

- `accounts.admin.lookup.locked.link` (new)
  - ছেড়ে আসা নম্বরটি যাঁর কাছে আছে, তিনি মেসেজের লিংক দিয়ে এটি লক করেছেন {when}।
  - The holder of the number it left locked it with the link in the text, on {when}.

- `accounts.admin.lookup.locked.admin` (new)
  - ছেড়ে আসা নম্বরটি যাঁর কাছে আছে, তাঁর জন্য একজন অ্যাডমিন এটি লক করেছেন {when}।
  - An admin locked it for the holder of the number it left, on {when}.

- `accounts.admin.lookup.locked.meaning` (new)
  - আনলক করা মানে, এখনকার নম্বরটিই মালিকের। তখন ছেড়ে আসা নম্বর থেকে আর ফেরত চাওয়া যাবে না, আর পরের সাইন ইনে নতুন পিন লাগবে।
  - Unlocking says that the number the account has now is the owner's. It ends the way back for the number it left, and the next sign-in needs a new PIN.

- `accounts.admin.lookup.unlock.body_left` (new)
  - আপনি বলছেন, এখনকার নম্বরটিই মালিকের। ছেড়ে আসা নম্বরটি যাঁর কাছে আছে, তিনি আর অ্যাকাউন্ট ফেরত চাইতে পারবেন না। পরের সাইন ইনে নতুন পিন লাগবে।
  - You say that the number the account has now is the owner's. The holder of the number it left can no longer ask for it back. The next sign-in needs a new PIN.

- `accounts.admin.lookup.unlock.admin_only` (new)
  - যিনি অ্যাকাউন্ট আনলক করতে পারেন, শুধু তিনিই এটি খুলতে পারবেন। অ্যাডমিনকে জানান।
  - Only somebody who may unlock accounts can open this one. Ask an admin.

- `accounts.admin.moves.mark.returns` (new)
  - আগের নম্বর ফেরত চাইছেন
  - Asks for its number back

- `accounts.admin.moves.mark.claims` (new)
  - আরও যত নম্বর থেকে চাওয়া হয়েছে: {n}
  - Other numbers asking: {n}

- `accounts.admin.moves.mark.objected` (new)
  - মালিক আগে থামিয়েছেন: {n}
  - Stopped by the owner before: {n}

- `accounts.admin.moves.mark.refused` (new)
  - আগে প্রত্যাখ্যান হয়েছে: {n}
  - Refused before: {n}

- `accounts.admin.holds.other_remains` (new)
  - এই ব্যক্তির ওপর আরেকটি সংরক্ষণ চালু আছে। এটি তুলে নিলেও তাঁর ডেটা মোছা যাবে না।
  - Another hold on this person is still active. Releasing this one does not free them.

- `accounts.admin.holds.other_remains_released` (new)
  - এই ব্যক্তির ওপর আরেকটি সংরক্ষণ চালু আছে।
  - Another hold on this person is still active.

- `accounts.admin.text.each_its_own` (new)
  - প্রতিটি ভাষায় নিজের শিরোনাম ও নিজের লেখা লাগবে। এখন দুই ভাষায় একই লেখা আছে। অনুবাদ লিখে সংরক্ষণ করুন, তারপর প্রকাশ করতে পারবেন।
  - Each language needs its own title and its own text. Now one of them is the same in both languages. Write the translation and save it, then you can publish.

- `accounts.admin.move.denied.chosen_face` (new)
  - এই উত্তরের জন্য ভিডিও কল লাগবে না। যাচাই এখানেই থামবে, আর অনুরোধটি প্রত্যাখ্যান করা যাবে।
  - You do not need the video call for this answer. The check stops here, and the request can be refused.

- `accounts_errors.correction_needs_declaration` (changed)
  - এই জন্মতারিখে ব্যক্তি প্রাপ্তবয়স্ক। এই বদল পরিবারকে তাদের ঘোষণাসহ করতে হবে।
  - With this birth date the person is an adult. The family has to make that change with their declaration.

- `accounts_errors.hold_subject_erased` (changed)
  - এই ব্যক্তির তথ্য আগেই মুছে ফেলা হয়েছে। আটকে রাখার কিছু নেই।
  - This person is already erased. There is nothing left to hold.

- `accounts_errors.outcome_required` (changed)
  - কী করা হলো বা কেন হলো না, লিখুন। ব্যক্তি এটি পড়বেন।
  - Write what you did or why. The person will read it.

- `accounts_errors.requester_locked` (changed)
  - যিনি অনুরোধ করেছেন, সেই ব্যক্তির লগইন লক করা আছে। আগে আনলক করুন; অনুরোধটি খোলা থাকবে।
  - The login of the person who asked is locked. Unlock it first; the request stays open.

- `accounts_errors.requester_without_right` (changed)
  - অনুরোধটি বন্ধ করা হয়েছে: যে ব্যক্তি অনুরোধ করেছিলেন, তিনি এই রেকর্ড আর দেখাশোনা করেন না।
  - This request was closed: the person who asked no longer manages this record.

- `admin_common.history.subject.data_request` (new)
  - ডেটা অধিকারের অনুরোধ
  - Data rights request

- `admin_common.history.subject.account` (new)
  - রোগীর অ্যাকাউন্ট
  - Patient account

- `admin_common.action.account.registered` (new)
  - অ্যাকাউন্ট খোলা হয়েছে
  - Account created

- `admin_common.action.data_request.created` (new)
  - অনুরোধ এসেছে
  - Request received

- `admin_common.action.data_request.assigned` (new)
  - একজন স্টাফকে দায়িত্ব দেওয়া হয়েছে
  - Assigned to a staff member

- `admin_common.action.data_request.updated` (new)
  - অনুরোধ বদলানো হয়েছে
  - Request changed

- `admin_common.action.data_request.cancelled` (new)
  - অনুরোধ বাতিল হয়েছে
  - Request cancelled

- `admin_common.action.export.retried` (new)
  - ফাইল আবার তৈরি করতে দেওয়া হয়েছে
  - File made again

- `admin_common.action.export.failed` (new)
  - ফাইল তৈরি করা যায়নি
  - File could not be made

- `admin_common.action.export.downloaded` (new)
  - ফাইল ডাউনলোড হয়েছে
  - File downloaded

- `admin_common.action.export.ended` (new)
  - ফাইল সরানো হয়েছে
  - File removed
