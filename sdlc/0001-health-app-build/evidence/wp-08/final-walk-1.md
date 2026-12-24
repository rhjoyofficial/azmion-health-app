# W8RV: independent final check of WP-08 (partial, stopped by the lead at the usage limit)

Verdict: NOT READY TO CALL. No blocker, no data leak and no server error in what was walked (journeys 1 and 2, most of 3 and 4).
Journeys 5, 6 and 7, and the end of journey 3, were NOT walked.

Tested: commit ec68dd5c, own production build, own server on 58030, own database dorodi_test_wp08_rv. Later commit 3bd6f5ab changes one test file only.
Evidence: rv-accounts/out/<journey>.out (words, requests, database rows) and rv-accounts/shots/<journey>/. Source paths are under apps/server/.

## Findings, worst first

1. PROVEN, medium. A consent never given is shown and stored as "Withdrawn" (accepted by the lead as a finding).
   Rahima signs up and leaves the optional box empty. Her consent page says "প্রত্যাহার করা হয়েছে", and the history says how ("ticked in the app") and by whom (her). She ticked nothing and withdrew nothing. Should say "not given".
   app/Modules/Accounts/Actions/RecordConsentTicks.php:61 (same pattern for a dependant: Actions/Consent/RenewConsent.php:83); resources/js/pages/patient/account/consents.tsx:46-57 knows only two states.
   Picture: shots/j1/015-rahima-bn-390-consents.png

2. PROVEN, medium. When one parent stops the move to an own account, the parent who started it is not told.
   The mother starts, the father cancels. The mother has no notice and no SMS of it; her page just shows the empty start form again, as if nothing had been started. The young person, who got the SMS, is not told either. The plan (decision 38, 42) names no notice for this, so it is a gap in the plan as much as in the code. Should: tell the starter at least.
   app/Modules/Accounts/Actions/Moves/CancelOwnAccountMove.php:39 (audit row only).
   Proof: out/j3.out steps "cancelled" and "after-objection"; notifications table read after the run: the only accounts.* notice of the mother is invitation_accepted.

3. PROVEN, low to medium. Family relations are wrong for everybody except the person who sent the invitation.
   The word is saved once, as seen by the inviter, and shown to all. After the hand-over the new holder Kamal reads "Kamal Hossain (you), Husband or wife" and "Selina Parvin, Mother" (she was entered as Rahima's mother); the old holder has no relation at all. The own row is wrong before the hand-over too. Should: show it only to the one it is true for, or say whose relation it is.
   resources/js/pages/patient/account/family.tsx:133 (family-member.tsx:137 uses the same field).
   Pictures: shots/j2b/012-kamal-en-1280-kamal-family.png, shots/j2/019-kamal-en-1280-family-as-adult.png

4. PROVEN, low. A button in an old tab throws the person out to a bare "404, page not found".
   (a) Rahima hands the family over in one tab and presses "Remove from group" in the other. (b) She removes a caregiver link in one tab and presses "Save changes" in the other. Nothing is damaged, but the page says the link is old or moved, not that the role or the link has changed, and the only way on is Home. Should: back to the list with one sentence.
   app/Modules/Accounts/Support/Families.php:71, Support/CaregiverLinks.php:81.
   Pictures: shots/j2b/oldtab.png, shots/j4/oldtab.png

5. SUSPECTED, low. An adult can be given "see prescriptions" without "see name, age and sex". Rahima saved that and the page said saved; Kamal still gets 404 on her page. The prescription pages belong to a later package, so this may be intended; then the later package must open without the profile scope. (A caregiver always gets the name.)
   out/j2.out "shared" and "kamal-reads-rahima"; picture shots/j2/023-*.png

Left out as told: website footer on phones (repaired on the website branch).

## Walked, and what held

- Journey 1. Rahima bn 390: sign-up, texts, home, and opening profile, preferences, family, caregivers, access log, data rights, consents, sharing, invitations. Kamal en 1280: refused without the tick, refused at age 11 and with two different PINs (words at the fields), double click on "Create account" = one account; the same pages opened. Home is still a placeholder.
- Journey 2. Rahima bn 390, Kamal en 1280, Selina en 390: empty form refused, child added, invitation (PIN asked, code gone after reload), wrong code (4 tries left), missing tick, right code with a double click = one request, sharing with the "share more" question, holder cannot leave first, hand-over, remove an adult, leave. The removed adult and the one who left get 404 on the child.
- Journey 3, up to the wait. Mother bn 390, father en 1280, Tanvir en 390: own number refused, start (double click = one move), father told and shown the date, father cancels, mother starts again, Tanvir signs up and sees the date with "Accept" closed.
- Journey 4. Rahima bn 390, Farida en 390, Selina en 1280 (requests only): empty form refused, invite, accept, more scopes, fewer scopes, remove, picker and "Acting for" bar with "Back to me".
- Changed addresses, signed in: Farida as caregiver got 404 on 9 of Rahima's addresses (sharing, consents, NID, profile save, allergy, own link read and widen, export, invite); data rights with ?person= answered 200, and I did not read whose data it showed. Selina with the right code of somebody else's invitation: 404. Kamal as family adult: 404 on Rahima's page, sharing and consents. Tanvir: 404 on the record before the move and on cancelling it.
- Step-up: a raw request without it was refused (403) for hand-over, family invitation and wider sharing.
- Server: no 5xx in the pages; one ERROR in the log, caused by my own SQL. No phone number in the app log or in the addresses. No account page wider than the screen.

## Not walked / not checked

- Journey 1: saving the profile, the NID, allergies, conditions and preferences.
- Journey 2: restore a removed child, decline, cancel an invitation, five wrong codes.
- Journey 3: accepting after the wait and "stay in the family". My time shift did not move the notice the wait is counted from, so the wait rightly held. Script fault, not an app fault.
- Journey 4: the end date passing (my SQL was refused by a database check), a caregiver saving with "update profile", a dependant's caregiver.
- Journey 5 (consents), 6 (data rights, deletion, legal hold), 7 (staff: look-up, number move, consent log and its menu, consent texts): not walked at all. Scripts j5.mjs, j6.mjs, j7.mjs are written but have never run.
- The cool-off after a PIN reset. A stranger on family addresses in journey 2: my stranger was signed out there (401), so that proves nothing.
- Page props were not searched for private data in a systematic way.
- Each journey ran once, each person in one language and one width; no journey was run in all four combinations.

## Clean-up
My container is removed, the worktree is clean, nothing was committed. The database dorodi_test_wp08_rv still holds my test people. To go on: sh rv-accounts/serve.sh start, then sh slot.sh light sh rv-accounts/batch.sh j5 j6 j7.

NOT VERIFIED: journeys 5, 6 and 7 and the end of journey 3 are not walked, and findings 1 to 4 are open.

## Second pass, 24 Dec 2026 (lead)
- Journey 5 (consents) walked to the end: every consent row is right; withdrawing a required consent opens a deletion, agreeing again cancels it.
- Journey 6, patient half: copy, correction and deletion request work. Staff half PROVEN with a person without a dependant (`out/j6c.out`): under a legal hold the accept is refused; wrong last three digits are refused; the right ones switch the account off, close the login, end the sessions and send the SMS with the last day (60 days); "Undo the accept" stands there.
- Two designed stops seen on the way, both with clear words: the only adult of a dependant (`out/j6.out`), and a data copy that can still be downloaded (`out/j6b.out`).
- Journey 7, doors: operations open accounts, number moves, data requests and the consent log, get 403 on legal holds and consent texts; the health worker gets 403 on all six; the admin opens all six. The consent log lists the eight steps of one person in the right order.
- Correction of "No account page wider than the screen": the pages with the WEBSITE FOOTER (sign-in, sign-up, renew consent, home) are 45 px too wide at 390 px. Cause: the four footer columns do not fold. Repaired in WP-10 (`website-footer.tsx`, the columns fold on a phone); to be seen at 390 px on the joined branch.
- Still open: the end of journey 3, the wait after a number move.
