# verify W8F3: own-account move, stay as an adult, deletion of a withdrawn consent (plan-WP-08 decisions 24, 38, 14, 46, 48, 51)

Runs: `sh runs-W8F3.sh`. Everything is on wp/08-f3-moves, joined with wp/08-joins (61fa6dc5); there is no separate patch.

## Where each rule is held
- Start: StartOwnAccountMove (manager under the lock, step-up and cool-off, invite limit, own number refused, one pending per child by the partial unique index, age, no live deletion).
- Conditions (a) to (g): OwnAccountRefusals, asked under the locks of the accept. (h), the starter still may: AcceptOwnAccountMove. Every doubt is a no, the reason is in the audit row only.
- Another work package that knows the login or the profile: read from the person-data map, so a table of a later package counts the day its row is in the map; a mapped column the database lacks counts as used.
- Merge: MergedProfile (tombstone + deletion_logs row), FamilyAccessEnd (shares, caregiver links, waiting caregiver invitations), LostRequests (requests about the child).
- Wait: OwnAccountWait. The in-app notice is what the wait of each other manager is counted from, asked at the start, at each new adult and at the accept.
- Stay: StayOffer, StayInFamily (can_manage_dependants false, text family_membership, shares nothing).
- Withdrawal: DeletionOfWithdrawal opens or reuses; giving the consent back cancels only a request of origin consent_withdrawal that is not accepted.

## Open, for the lead to know
- A sole manager with a second SIM: nobody is there to object, so there is no wait. Against it stand the audit rows, the birth date the second login must have given at sign-up, and that the login must be new and empty.
- A holder cannot end the wait by removing the other manager (409 own_account_move_waiting until their days are over). A manager whose account staff lock still counts, but their days run on while they cannot sign in.
- The accepting login may have an open number move or a fresh PIN reset: not refused.
- What a doctor was given stays (doctor_share).
- The accept has no API route; POST /profiles/{id}/move-to-own-account is the start only, as the plan says. POST /invitations/{id}/accept answers 404 for this kind.
- If WP-14 writes an invite_codes row for every new login and maps it as `person`, condition (d) refuses every move. That map row then needs a rule of its own.
- AddAllergy, AddCondition and SaveIdentity asked for the right BEFORE they held the person row, so a write that waited behind the merge landed on the tombstone. They ask again under the lock now.
- KNOWN LIMIT, not closed by decision of the lead (plan decision 38): a holder can cancel the move, remove the other manager and start again. Without a waiting move the removal is the holder's right; the removed adult loses the access in that moment, is told, and could not object to a later move. The guard of a waiting deletion has the same limit.
