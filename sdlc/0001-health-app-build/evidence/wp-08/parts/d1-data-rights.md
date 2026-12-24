# verify-D1 (WP-08 group D1, data rights): text for verify-WP-08.md

Branch `wp/08-d1-rights`. Every output named here is in `H:/WORK/AZMION/wp08-scratch/out/`.

| Decision | What was shown | Test |
|---|---|---|
| 29 | Ask, one open per person, cancel, due day from `data_rights.response_days`, step-up and cool-off, 404 for caregiver, stranger and plain adult, web and app, IDEM | `DataRequestApiTest`, `DataRequestLifeTest` |
| 29 (R13) | A deletion never starts unannounced: in-app and SMS to every live manager, none to a plain adult, no name in the SMS | `DataRequestAdminTest` |
| 30 | One encrypted zip (Garage, test bucket, ciphertext read back), FHIR shape check, page in the person's language, escaped, consent texts; three tries then `failed` and operations told | `ExportTest` |
| 30 | Download: second step-up, cool-off, counted by one conditional UPDATE, access log and audit row, streamed in the answer with no link; hour and count over = 410; hourly expiry, file gone after `retention.exports.days` with one `deletion_logs` row; kept under a legal hold | `ExportDownloadTest` |
| 48, 49 | A manager exporting a dependant gets none of their own NID, address, number, devices or health rows; a removed dependant inside the window can be exported and downloaded, past it 404 | `ExportTest`, `ExportDownloadTest` |
| 32 | Operations correct five profile fields with the version they were typed on, in one save with the step; one audit row naming the request; birth date rules | `CorrectionTest` |
| 35, 49 | AD-23: queue, overdue, ML only what is assigned, a role without a rule gets nothing even with the key, masked phone, access log row, assign to me only, retry of a failed export, a request for a dependant removed past the window | `DataRequestAdminTest` |
| 34 | Legal holds: ADM only, step-up on both writes, reason of 20 characters, erased person refused, released once, every active admin told | `LegalHoldAdminTest` |
| 29, 30, 34 | Races with real commits at READ COMMITTED and REPEATABLE READ, each shown failing without its guard | `AccountsD1RaceTest`, `D1-race-noguard-*.txt` |
| 30 (narrowed by the lead, 22 Dec) | An ended caregiver has no name in the export. What an asker wrote and what operations answered are in an export only when the person asked themself; on My data and in the app only that login reads the answer; digits of an invited number only for a waiting caregiver invitation | `ExportThirdPartyTest` |
| 30 (lead, 22 Dec) | A stored file, an unknown key or a wrong shape makes the export fail the normal way, naming section and part and never a value | `ExportRefusesTest` |
| 32, 34, CR-28 | One table of staff steps, no way to `done` for a deletion by hand, a legal hold in every status and with the login closed | `DataRequestStepsTest` |
| 30, 35, 41 (lead, 22 Dec) | The page's Inertia request for the file is checked in full, counts and logs nothing and names the path for the plain GET; download on `throttle:api`, the ask on `exports`; a request waits for the patient only with words; `?person=` only for a person the page offers | `DataRightsPageTest` |

Final numbers (22 Dec, after the merge of wp/08-accounts): final-b 129 passed (races included); final-c 200 passed with the changes of `review-W8D1/proposed.diff` in throwaway copies, 2 failed: OutboundLinksTest (fixed after it: final-d 29 passed, only QueuesTest fails) and QueuesTest (`reports` has no supervisor until the lead joins it). Larastan 0, Pint clean.

## Fix round after review RW8D1 (W8D1F)

| Finding | What it does now | Test |
|---|---|---|
| H1 | An export that operations opened for a dependant removed past the window is shown, announced and given to the managers of the group they were removed from who manage it today and managed it at that moment (`FormerFamily`, decision 49 after the security check of 23 Dec; leaving and coming back keeps it, joining afterwards does not), with step-up, cool-off, hour and count as for any export. The door leads to that one request: no correction, no deletion, no older export of the family, no page of the person | `ExportFormerFamilyTest` |
| The rule on the asker's right | A request does not outlive the right of the one who asked: `DataRequests::askerRight` (holds, paused, lost), asked under the locks by every staff step, by the export job before it reads and again before `ready`, and by a new ask that meets an open one. Lost = `cancelled` with an audit row and no outcome, the export stopped, the asker and those who may ask now told, never why. Leaving a family, taking an adult out and removing a dependant close at once | `DataRequestRightTest` |
| M1 | A consent names its giver only when that is the person, a manager or a caregiver of today; else "a former member" | `ExportWordsTest` |
| M2 | A further try deletes what an earlier one left; the tidy-up deletes files in the exports bucket that no export names after `retention.exports.days`, with a `deletion_logs` row, not under a legal hold; no export becomes `ready` on a deleted file | `ExportFileCareTest` |
| M3 | A failing notice after `ready` keeps the file | `ExportFileCareTest` |
| M4 | The deletion of a removed dependant is announced to the managers they were removed from (in the app and by SMS); without one, operations are told that nobody could be | `CorrectionOutcomeTest` |
| M5 | A changed field needs words for the patient at every step; the history names the changed fields, never a value | `CorrectionOutcomeTest` |
| L1 to L7, L10 | Erased person refused in the correction; HEAD answers as the download and uses none up; shares by account and not by name; every manager who may take the copy hears that it is ready; a release says when another hold remains; a line only when shares with doctors exist; typed words are never taken for words of the export; each record Policy against every role without a rule | `ExportFileCareTest`, `ExportWordsTest`, `LegalHoldRemainsTest`, `PolicyScopeTest` |
| L8, L9 | Comments only | none |

**Lock order.** Family groups (id order), persons, users, request rows (id order), invitations. `DataRequests::lockPerson` takes the groups the person is or was a dependant of before the person row, so nobody can leave between the question about the right and the step. LeaveFamily, RemoveFamilyAdult and RemoveDependant have one new call each, after the roles and before the invitations; the order of their own locks is unchanged. Shown by `AccountsD1RaceTest` (leaves, is taken out, child removed, each in both orders and at both isolation levels).

**For F3 (reviewer's test 10, not built here).** Own-account move with an open deletion and a ready export of the parent: the deletion is closed, the young adult is told, the parent's download answers 404, the young adult's own ask makes a new export with their login data.

**For F.** A closed login keeps its own deletion that is `switched_off`: `askerRight` answers Lost for every login that is not active or locked, so F adds that case there. The accept step asks the same reader. The own-account move calls `LostRequests`; notices about a removed dependant use `FormerFamily`.

**For C and F.** `lockPerson` now takes the family groups first: a caller that already holds only the person row would turn the order round.

**Known and accepted.** An export asked by a manager who is locked waits. Another manager who wants a copy meanwhile meets that open request; they can cancel it and ask again.

**For E1 and E2.** New error keys `requester_locked`, `requester_without_right` (409, staff steps; after the second one the request is closed, so reload). `outcome_required` now also at every step that changes a field. `LegalHoldRow.otherHoldRemains`. `cancelUrl` is null for an export operations opened. "Try again" is also offered for an export that stopped without a file. New notices: `accounts.data_request_closed`, `accounts.data_request_unfinished`, `accounts.removed_deletion_in_progress` (also SMS), `accounts.removed_deletion_untold`, `accounts.legal_hold_released_other_remains`. New export words: `value.former_member`, `value.not_in_copy`, `label.shared_with_doctors`.

**Old cases that the decided rules overtake (not edited, exact change).** `ExportFormerFamilyTest`, "asks the former managers for the same step-up, cool-off, count and hours", data row `['cool-off', 403, 'cooloff_active']`: 403 becomes 409, as every export answers (right form in `DataRequestRightTest`). `DataRequestLifeTest`, "does not let a removed dependant's old deletion request be cancelled or seen", line 430: `'received'` becomes `'cancelled'`, because the removal closes a correction (right form in `DataRequestRightTest`).

**Against the finished staff screens (wp/08-e2-admin-pages 7d229373), read side by side.** Equal: `person.personId`, every correction field and `version`, whole-request refusals under `form`, `stale_write`, the words under `outcome` for `waiting_patient`, `done`, `refused` and a changed field, a legal hold by `person_id` and `reason`. Differences:
1. `retryExport` was also given while the login of the asker is locked; now null then (own pair).
2. `request_step_not_open` and `correction_with_refusal` come under `status`, not `form`; the page shows `errors.status` at the step field.
3. `LegalHoldRow.otherHoldRemains` is new and required: the page does not show it yet, and its two test files build rows without it, so the type check asks for it once the branches meet.
4. The server also accepts `consult_id` for a hold (decision 34); the page never sends it.
5. The page shows `requester_locked` and `requester_without_right` under `form`; after the second one the request is closed, and the page has fresh props after the redirect.

**Guards taken out** (`out/D1-f-guards-N, N2, N3, P, R, L2.txt`). Each of the 16 guards no test saw is red without it, with one exception: "erased before ready" is held twice now (`wanted()` and the rule on the asker's right), so taking out one of the two changes nothing (`out/D1-f-guards-E.txt`, green). Without the family groups in `lockPerson` the older races stay green, because the request row makes both sides wait; the race "an ask that goes first against the leaving" is the one that needs them.

**For the join with wp/08-e2-admin-pages.** `lang/json/accounts_errors/{en,bn}.json` merge without a conflict but then hold `requester_locked` and `requester_without_right` twice; the words are made equal on this branch (theirs), so one of each pair can simply go. `lang/json/accounts/{en,bn}.json` conflict at the top: both sides stay.

**Runs of the fix round** (head daf9b603, outputs `out/D1-f-*.txt`). Red first: f-red1 (12), f-red2 and f-red3, f-green2 (3 cases of who managed at the removal), f-red5. Then: f-green34 56 passed, 1 old case; f-group1 135 passed; f-final1 231 passed, 1 failed (QueuesTest: `reports` has no supervisor until the join); f-green5 71 passed; f-races 46 passed; Larastan 0; Pint clean on 276 files. The code of steps 3 and 4 was run together and committed in two parts, so commit 0957ab5c alone was never run.

f-final2 (Life, Steps, LangPlaceholders on daf9b603): 53 passed, 1 old case (DataRequestLifeTest line 430, above).
