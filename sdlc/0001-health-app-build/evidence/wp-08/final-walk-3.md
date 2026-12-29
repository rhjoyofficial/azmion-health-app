# WP-08, third walk by a fresh checker

# Second pass, 24 Dec, commit 0c833dc3

**Verdict: VERIFIED. All six findings are repaired where they were reported, and both "not proven" points now hold. One low point is left, on a staff page: see "Left over".**

Same server and database. Eight files, among them the build manifest, have the same checksum in the container and in the tree at 0c833dc3. Proof files are `out/v4-*.out` and `shots/v4-*/` in `rv-accounts/`. No server error (5xx) in any run.

## Left over
- **LOW, proven: the staff consent log still names a giver for a consent nobody gave.** The row "Service improvement and offers, Not given" still reads How "Ticked in the app" and Given by "Rehana Parvin". My first pass named only the patient's page (`consent-row.tsx`), and only that was repaired. File: `resources/js/pages/admin/consent-log.tsx:277` (the "how" cell). Proof: `out/v4-c.out`, `shots/v4-c/003-v4ops-en-1280-staff-not-given.png`.

## Item by item
- **Finding 1: PASS.** Two new young people (numbers ending 440 and 441), from the mother's start to the end. During the wait Accept is closed. After it, both land on "Do you want to stay in ...".
  - 440: without the tick she is refused in words, a double click makes one request, and she comes to the sharing page with nothing ticked. A second visit gives 404.
  - 441: pressed "Not now", found the offer under "Invitations for me", and stayed from there.
  - Rows: `own_account_moved_at` and `left_at` are equal with their microseconds (.239078 and .494491). Both are adults with `can_manage_dependants` false and no live grants. Mother and father get 404 on both records.
  - The wait was shifted by 3 days 1 minute in the same columns as in the first pass. No time was cut to a whole second. (`out/v4-a.out`, `out/v4-b.out`)
- **Finding 2: PASS.** After a staff number move (450 to 451) the first words are "You need a new PIN. Reset it with a code to your phone." and "আপনার নতুন পিন দরকার। ফোনে কোড নিয়ে পিন রিসেট করুন।" The new PIN and the sign-in work after it. (`out/v4-e.out`)
- **Finding 3: PASS.** An allergy and a condition removed in another tab: change and remove lead back to the record with "This changed in the meantime. The list here is up to date." Walked on the own record in en and bn, and on a child's record where the mother removed and the father pressed. A row id of another person on the own record is answered like an id nobody has, and that row stays. (`out/v4-c.out`)
- **Finding 4: PASS.** The sender, in an old tab, on an ended move and on an ended caregiver invitation, in bn and en: "This invitation is no longer open. If it is still needed, a new one must be sent." An ended family invitation was not pressed this time. (`out/v4-a.out`)
- **Finding 5: PASS, in bn and en, on the page and in the raw answer.** Left 24 hours: "24 hours". 23 hours: "23 hours". 2 hours 3 minutes: "3 hours". 2 hours: "120 minutes". 61 minutes: "61 minutes". After the end the copy of the data is made. (`out/v4-f.out`)
- **Finding 6: PASS on the patient's page, in bn and en.** "Not given" shows no how and no giver, and still the day. The given one shows all three. The staff log does not follow, see above. (`out/v4-c.out`)
- **Stranger with a valid "add dependant" form: PASS.** 404, or back to the own list for a page form. The counts of persons, members, groups, consents and person audit rows are the same before and after. The same form for the stranger's own family was accepted, so the form was valid. (`out/v4-d.out`)
- **Caregiver with the right to update the profile: PASS.** The child's language changed from bn to en, also after a reload. The audit row `person.updated` has the caregiver as actor, role CG, and `acting_for_person_id` is the child. (`out/v4-d.out`)

## Changed in the test database
- Time shifts on my own test people: the wait of the two moves (3 days 1 minute), `phone_change_requests` of 450 (25 hours), and `users.pin_reset_at` of 451 and 452, set to each length of the wait.
- 451 had a real PIN reset. For 452 (bn) my script's reset step stopped, because she was still signed in, so her wait was only set in the database.
- New people 440, 441, 450 to 452, 460, 461, 470 and 471. The small child's language is now English and he has one more caregiver.
- No app file, no commit. The server is left running.
