### Group A, round 2 (W8AF2): the points of review RW8AF and the hand-over

Branch `wp/08-a-fix2`, from ce52206. Every output is in `H:/WORK/AZMION/wp08-scratch/out/`.

| Point | Red | Code | What holds now | Proof |
|---|---|---|---|---|
| T1 | dc975a5 (tests only) | none | The L3 and L6 race cases force the order with `accountsRaceOverlap()` | green 14 passed (`W8AF2-t1-green`); without each guard 2 failed (`W8AF2-t1-without-*`: L3-nid-only, L6-widen, L6-invite, L6-accept) |
| F1, F10 | 04ab27d | d5ff3b5 | A lock (staff or freeze link) ends every invitation the account has sent, in the same transaction: `cancelled`, audit reason `account_locked`. The unlock does it once more. Received ones stay | red 23 failed with F3 to F6 (`W8AF2-red-accounts`); mutants F1-unlock and F1-leave-order: 1 failed each |
| F3 | 58b3d97 | bbfc6fd | Leaving is audited as FAD | `SecurityRoundRolesTest` |
| F4 | 58b3d97 | bbfc6fd | No field of the allergy and condition forms, nor `blood_group`, is flashed | `SecurityRoundSessionTest` |
| F5 | 58b3d97 | bbfc6fd | The accept of a caregiver invitation asks the sender's `accounts.acting_for.use` and that they still manage the person: `PersonGuard::basisOf`, the reader of the send | `SecurityRoundRolesTest` |
| F6 | 58b3d97 | bbfc6fd | `GET /api/v1/profiles` without the permission: the own person only | `SecurityRoundRolesTest` |
| F7 | 04ab27d | 63b9e8e | The cap of 200 holds at both isolation levels | red at REPEATABLE READ (`W8AF2-red-race`), at READ COMMITTED it was green before |
| F9 | 04ab27d | 63b9e8e | An accept locks all its user rows once, in id order | red: deadlock 40P01; green with one attempt at READ COMMITTED. At REPEATABLE READ the second attempt stays needed (40001 by design) |
| Hand-over | 13fbd21 | 8ee586e | Only the live holder with `accounts.family_adults.manage` lets an adult in, asked by one reader (`Families::mayInviteAdults`) at the send and, under the group lock, at the accept; else 409 `invitation_ended`. A hand-over ends the open family-adult invitations of the group: `cancelled`, reason `holder_transferred` | red 6 failed, 2 passed (`W8AF2-red2-accounts`), race 4 failed, 2 passed (`W8AF2-red2-race`); green 78 passed, race 6 passed (`W8AF2-green2-*`) |

The two hand-over cases green before the code are meant to be: the old holder keeps the caregiver invitations for dependants they manage. In the race, accept first keeps the member. The race has a third order: the hand-over happens after the code of the accept was checked.

The race helpers got the permission to invite adults in the tests commit 13fbd21, because these races have no permission catalogue.

F8 is one line in the plan's list "Not in WP-08", for WP-28. F2 is group B's.

#### Other pending things, when the right of the person who started them ends

| Pending thing | Checked at | State |
|---|---|---|
| Family-adult invitation | `AcceptInvitation.php:91`, ended at `TransferHolder.php:62`, `LockAccount.php:126`, `UnlockAccount.php:48` | fixed here |
| Caregiver invitation | `AcceptInvitation.php:121` (still manages, still has the permission), `:166` (account active) | fixed here (F5) |
| Own-account move | not built (group F). The lock ends it already (every kind) | OPEN for F: the conditions (a) to (g) of decision 38 do not ask that the starter still manages the dependant |
| Export | branch `wp/08-d1-rights`: `DownloadExport.php:107` asks the right at the download | nobody without the right gets the file. OPEN for D1: `ExportDataJob` does not ask the requester's right before it builds the file, and the "ready" notice goes to a former manager |
| Correction and deletion request | same branch: `CancelDataRequest.php:30` asks who cancels; no line asks about the person who made it | OPEN for the lead: a request made by a login that is locked later, or by a manager removed later, goes on; another manager or operations must stop it |
| Phone change by the owner | `ConfirmPhoneChange.php:191` (account active); tickets voided at the lock; `FreezeFromLink.php:55` | holds |
| Number move by support | branch `wp/08-d2-moves`: `ApproveSupportNumberMove.php:87` (checker's account active), `:97` (account unchanged) | OPEN for D2, small: a checker who lost the permission since, but whose account is still active, still counts as the first of the two people (`MoveDeciders::mayDecide` is asked of the approver only) |
| Staff approval | `ChangeStaffPhone.php:108`, `ResetSecondStep.php:98`, `SetStaffRoles.php:110` | holds |

The rows of D1 and D2 were read in their pushed branches on 22 Dec, not run.

#### Health words in the other forms of Accounts (F4)

`blood_group` in the profile form was the only other one; it is covered. No page script reads old input.

#### Final runs, at 1b8b6b9

| Batch | Result | Output |
|---|---|---|
| tests/Feature/Accounts, all | 659 passed (4419 assertions) | `W8AF2-final-accounts` |
| tests/Feature/Foundation, all | 1058 passed (9842 assertions), 23 minutes | `W8AF2-final-foundation` |
| tests/Feature/Schema/Concurrency, all | 261 passed (801 assertions) | `W8AF2-final-race` |
| tests/Architecture | 54 passed (1002 assertions) | `W8AF2-final-arch` |
| Pint, the 22 changed PHP files | clean | `W8AF2-final-pint` |
| Larastan, whole project | no errors | `W8AF2-final-stan` |

Not run: the browser tests, the JS tests, the rest of the PHP suite, anything merged with 8690f96 or with another group.

### Group A, round 3 (W8AF3): the findings of review RW8AF2

Branch `wp/08-a-fix3`, from 6d532ee (origin/wp/08-accounts). Every output is `out/W8AF3-*.txt` in `H:/WORK/AZMION/wp08-scratch/`.

| Point | Red | Code | What holds now | Proof |
|---|---|---|---|---|
| Three guards no test saw | 04e7e3d (tests only) | none | K1, K2 and K3 of the review are committed cases | green before and after (they guard what was built in round 2); each red without its guard: the review, section 5 |
| Finding 1 | 8ecdc33 | bba1db5 | `SentInvitations::endAll($userId, $reason)`; the reasons are constants of the contract (`ACCOUNT_LOCKED`, `SIGNED_OUT_EVERYWHERE`, `PHONE_MOVED`, `PIN_RESET`). `ResetPin` ends what the account has sent, under the user row, before the devices. `ChangePin` ends nothing. The cool-off refuses a new send for 24 hours, then the person sends again | red 10 failed (`red-app`: accept 200, undefined constant) and race 4 failed (`red-race`: accept `ok` after the reset). Green on purpose before the code: a PIN change, received invitations, race order "accept first" |
| Finding 2 | 8b49bf1 | fd8a369 | `joinFamily` takes the person row of the invitee (`for key share`) before the user rows | race, both orders, one attempt: 2 failed with 40P01 (`red-race`) |
| Finding 3 | c334f6e | 7074d81 | `LeaveFamily` and `RemoveFamilyAdult` end the leaver's waiting caregiver invitations for the people of that family: `cancelled`, reason `right_ended`, same transaction, after the user rows. The leaver's own invitations and those for another family stay | red 7 failed (`red-app`), race 4 failed (`red-race`). The case "leaves or is removed while their account is locked" is green before the code; with the call moved before the user rows: 2 failed with 40P01 (`mut-order`) |
| Finding 4 | e091ee7 | c4b9d0a | `dontFlash` holds `old_phone`, `details`, `note`, `outcome`, and also `reason`, `name`, `birth_date` | red 2 failed (`red-app`) |
| Finding 5 | cd85466 | 817d673 | The notice to the new holder says that waiting invitations to adults have ended and can be sent again, bn and en | red 2 failed, bn and en (`red-app`) |

Tests of earlier rounds changed in a red commit, and why:
- `a manager being removed cannot widen, invite, let one in` (c334f6e): the removal now ends the manager's own invitation, so the
  expected number of waiting rows is 0. The removal starts after the accept has passed its code check; else the ended row would
  answer and the guard under the family lock would no longer be met.
- `SecurityRoundSessionTest` (e091ee7): the "ordinary field" that is still kept is `relationship`, no longer `name`.

Fields read in the forms of B, C, D1 and D2 (pushed branches, 22 Dec, read only): D2 `old_phone`, `name`, `birth_date`, `note`, `reason`;
D1 `details`, `note`, `outcome`, `reason`, `name`, `birth_date`; C `phone`, `reason`. Not on the list: ids, choices from a list
(`sex`, `type`, `relationship`, `evidence_kind`), the consent texts of staff (`title`, `body`). An uploaded file is never flashed.

`RemoveDependant` is unchanged: a restore brings the dependant back as they were, links included (decision 49).

#### Open, seen in this round
- A send that commits in the instant after a PIN reset, a number move or a sign-out leaves its row waiting: the send takes no lock on the
  sender's row. A lock has the unlock and the accept's `active` check for it; these three have neither. By reading, not run.
- `ConfirmPhoneChange` (own move with both codes) and `SignOutOtherDevices` end no invitation. Not decided here.
- The seeder does not overwrite an existing template row (`insertOrIgnore`): a database seeded before keeps the old notice.

#### Final runs
At 817d673.

| Batch | Result | Output |
|---|---|---|
| Accounts: invitations, families, caregivers, dependants, sharing, roles, security rounds; Foundation: PIN, forgot PIN, notices, device sessions; LangPlaceholdersTest | 453 passed (2919 assertions) | `final-people` |
| tests/Feature/Schema/Concurrency, all | 274 passed (846 assertions) | `final-race` |
| tests/Architecture | 54 passed (1002 assertions) | `final-rest` |
| Larastan, whole project | no errors | `final-stan` |
| Pint, the 18 changed PHP files | clean | `final-pint` |

In the red run two older cases of HandOverInvitationsTest answered 500: the front-end build of this worktree was older than the page they open.
With a copy of the build of healthcare-app-wp08 they pass; the own build was put back at the end.

Not run: the browser tests, the JS tests, the rest of the PHP suite, anything merged with another group.
