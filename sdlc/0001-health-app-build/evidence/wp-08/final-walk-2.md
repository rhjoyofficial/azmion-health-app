# WP-08 Accounts: final walk W8RV3 (24 Dec 2026)

**Verdict: NOT VERIFIED. The four repairs hold, but journey 3 breaks at its last step: after accepting the own account the young person lands on "404, we could not find this page" and can never choose to stay in the family.**

Walked at http://127.0.0.1:58030, database `dorodi_test_wp08_rv`, tree `healthcare-app-wp08-d2`. The walk began on commit 1c892808. The branch is now at 185030fb, which adds only a test file and the plan text. Checksums of five repaired or suspect files and of the build manifest are the same in the container and in the tree. All proof files are in `H:/WORK/AZMION/wp08-scratch/rv-accounts/` (`out/`, `shots/`). App paths are under `apps/server/`.

## Findings, worst first

**1. HIGH, proven. The young person cannot stay in the family.**
- Seen: she accepts the own account, the accept itself works, and then she gets "Error 404, We could not find this page". The offer to stay is also missing under "Invitations for me". The parents have lost the record as planned, and she is out of the family, with no way to choose otherwise. Someone would have to invite her again.
- Should be: the page "Do you want to stay in ...", open for 7 days.
- Cause: `app/Modules/Accounts/Support/Moves/StayOffer.php:33` looks for `left_at` equal to `own_account_moved_at`. Both rows hold 05:01:25.854596, but the query builder writes the Carbon value without its microseconds, so nothing is found. It works only when the accept falls on a whole second. The tests use a clock that stands on a whole second, so they stay green. The trap is in the repo's own CLAUDE.md, line 58.
- Proof of the cause: SQL finds the row with the full time, and the app's own query does not. After I cut both times to whole seconds in the test database, the offer and the page appeared at once.
- Files: `out/v3-b2.out`, `out/v3-stay.out`, `out/v3-b3.out`, `shots/v3-b2/003-v3young-en-390-accepted.png`.

**2. LOW to MEDIUM, proven. Wrong first words after a staff number move.**
- Seen: the owner signs in with the new number and reads "Too many wrong PINs. Reset your PIN with a code to your phone." Nobody typed a wrong PIN.
- Should be: that the number was moved and a new PIN is needed.
- Files: `app/Modules/Foundation/Http/AuthPages.php:136`, `lang/json/auth_errors/en.json:12`; `out/v3-c3.out`.

**3. LOW, proven. Three more old-tab buttons still end in a bare 404.**
- Seen: the father saves the page of a child the mother removed meanwhile, or picks that child under "Whose records you see": full 404 page. The same for removing or changing an allergy that is already gone.
- Outside the plan's words (plan line 1094 names member, invitation and link), so this is a gap next to the repair and not a break of it.
- Files: `app/Modules/Accounts/Routes/web.php` (these routes have no `BackToList`); `out/v3-e2.out`, `out/v3-d1.out`, `shots/v3-e2/`, `shots/v3-d1/oldtab-remove-an-allergy-twice.png`.

**4. LOW, proven. The sender is told to ask for an invitation.**
- Seen: who cancels an invitation or a move that has already ended reads "This invitation is no longer open. Ask for a new one." The sender is the one who sends it.
- Files: `lang/json/accounts_errors/en.json:40`, used in `app/Modules/Accounts/Actions/Invitations/CancelInvitation.php:53` and `Actions/Moves/CancelOwnAccountMove.php:50`; `out/v3-a4a.out`, `out/v3-a4c.out`.

**5. LOW, proven. The wait is told in minutes.**
- Seen: "You can do this in 1440 minutes."
- Should be: hours, or the time of day.
- Files: `lang/json/accounts_errors/en.json:17`; `out/v3-c3.out`, `out/v3-c5.out`.

**6. LOW, proven. A "Not given" consent still names a giver.**
- Seen: the row says "Not given", and under it "How: ticked in the app" and "Given by: (her name)".
- Files: `resources/js/kit/accounts/consent-row.tsx`; `out/v3-a1.out`, `shots/v3-a1/001-v3mother-bn-390-never-given.png`.

**Notes for the release**
- The in-app notices are stored but no page shows them; the plan gives that page to WP-15. Until then the starter of a stopped move cannot read the notice.
- The two new message templates were missing in this database until I ran the template seeder. A release must run it too, or the stop messages do not go out.

## Walked and held

**A. The four repairs**
1. PASS. A never-given consent reads "not given" on the page and in the staff log. After giving and withdrawing it reads withdrawn. (`out/v3-a1.out`)
2. PASS. When one parent stops a move, the starter gets the notice. The young person gets an SMS only when the number has an account. (`out/v3-a2.out`, `out/v3-a2r.out`)
3. PASS. The relation word is shown only to its writer: family page, member page, picker and page data, for three adults, also after a hand-over. In the father's data copy, other members carry only his own words. (`out/v3-a3.out`, `out/v3-a4c.out`, `out/v3-father/`)
4. PASS for members, invitations and links: back to the list with "This changed in the meantime. The list here is up to date." (`out/v3-a4a.out`, `out/v3-a4c.out`)

**B. End of journey 3**
- PASS: closed with the date during the wait, a raw accept answers 409, still closed after 2 days, open after 3. No tick is refused, a double click makes one accept, the rows are right, and the parents get 404 on the record.
- FAIL: "stay in the family", finding 1.
- Held only after my change of the two times (`out/v3-b3.out`): no tick refused, double click makes one, leads to the sharing page with nothing ticked, a second visit gives 404, the parents still get 404, no grants, no right over dependants.

**C. The wait after a number move and a PIN reset**
- PASS. Refused with 409 `cooloff_active` one hour after the reset: caregiver invite, NID, own-account move, remove child, family invite, hand-over, copy of the data, withdrawing the required consent, deletion, share more (Q). For P the same request answered 200 during the wait, rightly: she had given those two ticks at 04:52, before that run, so it added nothing.
- A correction request and reading stay open. (`out/v3-c6.out`, `out/v3-c3.out`, `out/v3-c5.out`)
- Still refused after 23 hours, open after 24 hours and 1 minute. Then the actions passed, except: P's caregiver invite (one was already waiting) and own-account move (refused for the number used), which passed for Q; and Q's remove child, where my script had no child left, which passed for P.

**D. From the "Not walked" list**
- PASS: profile (saved, stale tab refused in words, empty name), NID (short refused, saved, masked until shown), allergy add, change, remove; condition added; preferences saved. (`out/v3-d1.out`, `out/v3-e1.out`)
- PASS: restore a removed child, decline, cancel, five wrong codes (counts down, then void; the right code after that gives 409; the inviter gets the notice). (`out/v3-a4c.out`, `out/v3-d2.out`)
- PASS: caregiver link past its end date: 404 on page, save and pick, and gone from both lists. (`out/v3-d3.out`)
- PASS: signed-in stranger, about 55 addresses: 404 or 403. Three with a fresh PIN moved from 403 to 404. Adding a dependant to a strange group answered 422 (form errors) because my form was not valid; that a valid form is refused is not proven. Pages with `?person=` of a strange child show only the stranger's own data. (`out/v3-d2.out`, `out/v3-e1.out`)
- PASS: page data of 49 pages for four people searched for phone, birth date, NID and address of others: found only a child's own birth date and address, on the child's page, for the family's adults. (`out/v3-d4.out`)
- No server error (5xx) in any run.

## What I changed in the test database
- The wait of B is counted from `notifications.created_at` of the row `accounts.own_account_move_started` for the child. I moved it, and `created_at`, `updated_at` and `expires_at` of invitation 01a2a65e-c8ef-7b2f-bcd0-d616e3cce1cf, back by 2 days and then 1 day 1 minute. A slip in my first script also moved cancelled rows of my own test people.
- `persons.own_account_moved_at` and `family_members.left_at` of that child: cut to whole seconds, only after finding 1 was recorded.
- `users.pin_reset_at` of my two test people: moved back up to 24 hours 1 minute. `phone_change_requests.owner_warned_at` and `created_at`: back 25 hours.
- One caregiver link and its grants: end date set in the past. Template seeder run and cache cleared. Sample staff logins 01300000009 and 01300000013 used.
- No app file, no commit. The server is left running.

## Not walked, not proven
- The server's own refusal of a too-early approval of a number move: the page shows the date and no button, but my raw try was stopped earlier by the PIN question.
- A caregiver with "update my profile" really changing a value: the save answered "saved", with nothing changed in the form. Nor the old tab of such a caregiver on a removed child: that caregiver link had no "update" tick, so there was no button.
- The mobile app's API, a screen reader, and real SMS delivery.
