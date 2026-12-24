# W8F1, the wait: what is proven and what is not

State: code written and repaired after review RW8F1; the runs (runs-W8F1.sh) are NOT done, so nothing of this round is proven.

## Proven by a run
- Red before code: out/W8F1-a-red.txt (accept, undo), W8F1-a-green.txt (keep, both kinds), W8F1-d-red.txt (way back, look-up).
- out/W8F1-abc2.txt: 193 passed, 6 failed (faults of tests, corrected later).
- Races, out/W8F1-mut.txt: 40 passed as is. Without the family locks: two adults and accept against leave red. Without the login locks: staff lock against keep red. Without all locks: also cancel, legal hold, two admins, removal of the child, undo against keep red.
- Larastan without errors on the tree of 15:25 (out/W8F1-stan1.txt). Pint passed on the files changed after that.

## Not proven
- Everything after 15:25, and the whole repair of review RW8F1: no test, no Larastan, only php -l and Pint on single files.
- Red of the new tests: r1a and r1b (the committed code in the copy). Red of the races: r5-families, r5-persons, r5-logins, r5-all.
- Accept against a finishing sign-in was never red: the UPDATE of the login in the accept is a lock itself. r5-logins takes the lock out on both sides.
- Staff unlock against keep cannot be made red: in both orders both sides refuse or change nothing.
- The new races may stay green with ONE kind of lock out, because another lock or a trigger of 003090 still orders the two. r5-all must be red for them; write here which were not.
- Nothing has run on the new 003090. The pages of F4 have not run with these props.

## Repairs of review RW8F1
- M1: with an older deletion of the owner, and nobody else left who can keep the dependants, the accept is taken back (request `in_progress`, login active, audit reason `number_returned`, notice, toast). Else the owner stays off and is given no family. A refusal of the last-adult rule in the database becomes 409 `phone_move_heir_switched_off`.
- M2: `requester_switched_off` for an open request; an accepted one goes on while the asker is still in the family and another keeper in use exists.
- M3, ACCEPTED RISK (lead): whoever holds the SIM alone during the days can reset the PIN and press "Keep", as with an active account. In the risk table of the plan; KeepAccountTest keeps the behaviour.
- L1 to L5, four eyes: done as ordered. The test of the erased login erases through TombstoneLogin and gets `ticket_invalid`.

## Consequences to know
- An adult without the manage right does not count as a keeper on the way back: the accept is taken back then (the safe side, nothing is erased).
- An owner who stays switched off and had left the family since the move is not put back into it; staff see "family left".
- A family without dependants and without another adult closes when its owner stays off.
- A second manager who asks while the first asker is switched off gets the waiting request, can cancel it and ask anew (as with a locked asker).
- Other open requests (correction, export) of an adult who goes with the wrong move close when somebody touches them, not at once.

## Departures from the plan
- An accept of a request that is accepted already answers `request_switched_off`, not `request_cancelled`.
- The look-up offers the lock (and the lock for a return) also for a switched-off account: a phone can be stolen in those days.
- The reasons of a refusal come as one text under `acceptDeletion`.
- A switched-off dependant is not in `people` of the data-rights page; the lists show only the accepted deletion.
- `keep_needs_consent` has its words in `accounts_errors`; `account_deleted` too, but no code answers it any more.
- DeletionChecks also stops for the last adult in use without the manage right (as 003090 does), at the accept, the last notice and the end.
- A dependant taken out of the family by a way back while switched off: DeletionChecks still stops the erase.

## Against W8F4-merge.patch
- `switchedOffUntil` in LookedUpAccount is committed here already (after `lastSignInAt`): drop that hunk. Its value is the end of the last day, `+06:00`, null when not switched off.
- `deletionWaitDays` is always sent. The stop reason is a sentence in the language of the reader. `typed` is checked by the origin stored in the request, never by the form. No other difference found by reading.
- `runDeletion` goes with W8F1-runDeletion.patch at that merge.

## Bangla for the native read (accounts_deletion, staff words)
- `accounts_deletion.stop.account_locked`: অ্যাকাউন্টটি লক করা আছে। | The account is locked.
- `accounts_deletion.stop.consent_given`: ব্যক্তিটি আবার শর্তে সম্মতি দিয়েছেন। | The person has agreed to the terms again.
- `accounts_deletion.stop.dependant_restorable`: পরিবার এখনও এই সদস্যকে ফিরিয়ে আনতে পারে। | The family can still bring this person back.
- `accounts_deletion.stop.export_open`: তথ্যের একটি কপি এখনও তৈরি হচ্ছে বা নামানো যাচ্ছে। | A copy of the data is still being made or can still be downloaded.
- `accounts_deletion.stop.failed`: মোছার কাজটি শেষ হয়নি। সিস্টেম প্রতিদিন আবার চেষ্টা করে। | The deletion did not work. The system tries it again every day.
- `accounts_deletion.stop.last_adult`: পরিবারের নির্ভরশীল সদস্যদের দেখাশোনা শুধু এই ব্যক্তিই করতে পারেন। আগে আরেকজন প্রাপ্তবয়স্ক যোগ করতে হবে, অথবা নির্ভরশীল সদস্যদের সরাতে হবে। | This person is the only adult who can look after the dependants of a family. Another adult must be added first, or the dependants removed.
- `accounts_deletion.stop.legal_hold`: এই ব্যক্তির উপর আইনি সংরক্ষণ আছে। | A legal hold is on this person.
- `accounts_deletion.stop.no_manager`: এই তথ্য রাখার জন্য পরিবারের কেউ এখন সাইন ইন করতে পারছেন না। | No parent or manager can sign in now to keep this record.
- `accounts_deletion.stop.number_move_open`: এই ব্যক্তির নম্বর বদলের একটি অনুরোধ খোলা আছে। | A number change is still open for this person.
- `accounts_deletion.stop.open_critical_alert`: আগে একজন ডাক্তারের সঙ্গে খোলা একটি বিষয় শেষ করতে হবে। | An open matter with a doctor must be finished first.
- `accounts_deletion.stop.other`: সিস্টেমের অন্য একটি অংশের এই তথ্য এখনও দরকার। | Another part of the system still needs this data.
- `accounts_deletion.stop.requester_not_entitled`: যিনি অনুরোধ করেছেন তিনি আর এই তথ্যের দেখাশোনা করেন না। | The person who asked no longer manages this record.
- `accounts_deletion.stop.sms_unavailable`: এখন এসএমএস পাঠানো যাচ্ছে না। | Text messages cannot be sent now.
- `accounts_deletion.typed_wrong`: লেখাটি মেলেনি। পাতায় দেখে আবার লিখুন। | These characters do not match. Look at the page and type them again.

## New Bangla of this round, for the native read
- `accounts_errors.requester_switched_off`: যিনি অনুরোধ করেছেন, তাঁর অ্যাকাউন্ট এখন বন্ধ আছে। অপেক্ষা করুন, অথবা আগে সেই মোছার অনুরোধ গ্রহণ করা ফিরিয়ে নিন। | The person who asked is switched off now. Wait, or undo that deletion first.
- `accounts_errors.own_deletion_request`: এটি আপনার নিজের অ্যাকাউন্ট, অথবা অনুরোধটি আপনি নিজে করেছেন। অন্য একজন অ্যাডমিনকে এটি গ্রহণ করতে হবে। | This is your own account, or you asked for it yourself. Another admin must accept it.
- `accounts_errors.phone_move_heir_switched_off`: এই অ্যাকাউন্টের একটি পরিবারের দায়িত্ব নিতে পারতেন যে একজন বড় সদস্য, তাঁর অ্যাকাউন্ট এখন বন্ধ আছে। আগে সেই মোছার অনুরোধ গ্রহণ করা ফিরিয়ে নিন, অথবা সেটি শেষ হওয়া পর্যন্ত অপেক্ষা করুন, তারপর আবার অনুমোদন দিন। কিছুই বদলায়নি। | The only adult who could take over a family of this account is switched off now. Undo that deletion first, or wait until it has ended, then approve again. Nothing has changed.
- `accounts.phone_move.toast.returned_off`: নম্বরটি ফিরে এসেছে। অ্যাকাউন্টটি বন্ধই আছে, কারণ নম্বর বদলের আগেই মালিক এটি মুছে ফেলার অনুরোধ করেছিলেন। নম্বর বদলের পর আর কী বদলেছে তা এখানে পড়ে মালিককে জিজ্ঞাসা করুন। | The number is back. The account stays switched off, because its owner asked for the deletion before the number was moved. Read here what else changed since the move, and ask the owner.
- `accounts.phone_move.toast.returned_undone`: নম্বরটি ফিরে এসেছে এবং অ্যাকাউন্ট খোলা। মালিকের নিজের মোছার অনুরোধ গ্রহণ করা ফিরিয়ে নেওয়া হয়েছে, কারণ পরিবারের নির্ভরশীল সদস্যদের দেখাশোনার আর কেউ ছিলেন না: অনুরোধটির কাজ আবার চলছে। নম্বর বদলের পর আর কী বদলেছে তা এখানে পড়ে মালিককে জিজ্ঞাসা করুন। | The number is back and the account is open. The accept of the owner's own deletion was undone, because nobody else could look after the dependants of the family: that request is in progress again. Read here what else changed since the move, and ask the owner.
- `accounts_deletion.stop.family_without_holder`: এই ব্যক্তি একটি পরিবারের গ্রুপ প্রধান, আর সেখানে অন্য কোনো প্রাপ্তবয়স্ক এখন গ্রুপ প্রধান হতে পারছেন না। আগে তাঁকে আরেকজন প্রাপ্তবয়স্ককে গ্রুপ প্রধান করতে হবে, অথবা অন্য প্রাপ্তবয়স্কদের পরিবার ছাড়তে হবে। | This person holds a family, and no other adult in it can take it over now. The person must first make another adult the holder, or the other adults must leave the family.
- `accounts_deletion.stop.notice_failed`: মোছার আগের শেষ এসএমএস তিন দিনেও পাঠানো যায়নি। কাজটি নিজে থেকে আর এগোবে না। ফোন নম্বরটি দেখুন, অনুরোধ গ্রহণ ফিরিয়ে নিন, তারপর আবার গ্রহণ করুন। | The last text before the end could not be sent on three days. Nothing goes on by itself. Check the phone number, undo the accept, and accept again.
- `accounts.deletion_accept_untexted` (in-app, operations): একটি এসএমএস পাঠানো যায়নি: একটি মোছার অনুরোধ গ্রহণের খবর এসএমএসে পাঠানো যায়নি। ব্যক্তিটি হয়তো জানেন না যে অ্যাকাউন্ট বন্ধ আছে আর কত দিন পর্যন্ত তা রাখা যায়। তথ্যের অনুরোধের তালিকা দেখে তাঁকে ফোন করুন। | A text could not be sent: The text about an accepted deletion could not be sent. The person may not know that the account is switched off, and until when it can be kept. See the list of data requests and call them.
