
### Step 2, group B: sharing, hidden items, access log, patient display names (decisions 17 to 20, 45, 46, 48)

Each pair: the failing tests committed and pushed alone, shown red with the code moved aside, then the code with the test files unchanged.

| Part | Tests | Red | Code |
|---|---|---|---|
| 1. `Person::open()` and `PatientDisplayNames` (decision 45) | PersonOpenScopeTest, PatientDisplayNamesTest | eb5405d | f5a43e7 |
| 2. Sharing page, hidden items, `PrivacyFilter`, races (decisions 8, 17, 18, 46, 48) | SharingTest, HiddenItemTest, AccountsRoutesTest, AccountsBRaceTest | 3bc14df | 83f6844 |
| 3. "Who opened my record", acting-for audit, nested ids (decisions 19, 20, 40) | AccessLogPageTest, ActingForAuditTest, NestedIdTest | c69748b | 4bd2a7e |
| 4. Links to removed people, invitations of a locked inviter | EndedPeopleListsTest | 387bf4b | 167789b |
| 5. The access log is read through Core `AccessLogReader` (the rule "only the audit tool uses the audit models") | AccessLogReaderTest, RulesTest | 664854c | 9638ce47 |

Outputs: `out/W8B-red-1-2.txt`, `W8B-red-3-7.txt`, `W8B-red-race.txt`, `W8B-red-changed.txt` (red), `W8B-green-all.txt`, `W8B-green-race.txt`, `W8B-race-mutants.txt`, `W8B-stan.txt`, `W8B-types.txt`, `W8B-neighbours.txt`, `W8B-red-reader.txt`, `W8B-green-reader.txt`.

What the tests show:

- **Sharing (17, 8, 46).** A save is a full replacement worked out as a difference: a scope that goes is revoked, one that comes is a new row, one that stays keeps its row. Grants of a caregiver link and of a doctor are never touched. Sharing more asks for a step-up and waits for the cool-off, sharing less never does. The API needs `If-Match` (428), an old version gets 412 in the app and 409 on the web. Refused on web and API: stranger, sharer, caregiver with and without a scope, other account kinds.
- **A share to somebody who left, was removed, locked, closed or erased gives nothing at once**, one case each. `PersonAccess` did not ask for the removed profile and the locked or closed account before; it does now.
- **Hidden items (18).** `hiddenIds()`, `hides()` and the query scope give the same answer in one table-driven test. No basis, an unknown item type, or a missing, removed or erased person: nothing is shown. `EXPLAIN` shows the index of `privacy_rules` (asked with sequential scans off, because the test table is tiny: it proves the index can serve the scope, not a speed). `ItemHidden` and `ItemShown` are sent inside the transaction; a listener that throws takes the hide back.
- **Access log (20).** Role, display label, basis and time. No reason text, address, item or user id. Only under `manage`.
- **Acting for (19).** Each write of the group carries the dependant in its audit row.
- **Races.** Read committed and repeatable read, each with two real connections.
- **The race tests prove the lock.** With parts of `AccessLock` taken out: no lock at all, 8 of 10 fail; no family lock, the 2 removal races fail; no person lock, the 2 double hides fail; `FOR UPDATE` in place of the no-op update, 1 double hide fails. The 2 cases that never fail are the live-scope race: the unique index of `access_grants` holds that one, not the lock.

Numbers: own files 180 passed at 167789b (881 assertions), races 10 passed, neighbours 433 of 434 at 167789b; the one red was the architecture rule of pair 5. After pair 5: RulesTest, AccessLogReaderTest, AccessLogPageTest and ActingForAuditTest 81 passed; Larastan clean on Accounts and Core/Audit; types:check clean at 167789b (no TypeScript changed after it).

#### Fix round after the independent review (W8BF)

The review (`review-W8B/REPORT.md`) found 0 blocker, 0 high, 2 medium, 11 low. Every finding is closed here except the ones named at the end.

| Part | Tests | Red | Code |
|---|---|---|---|
| M1, M2, L8, L7 | SharingTest, HiddenItemTest | bafb1607 | 15773d45 |
| L1, L3, L6, L9, L10, L11 | SharingTest, AccessLogPageTest, AccessLogReaderTest, HiddenItemTest, AccountsBRaceTest | b3786371 | 15e64537 |
| The 11 guards no test held, and the "closed" case | the same files and AccountsRoutesTest | shown red with the guards out | d6ba9e36 (tests only) |

- **M1, L8. An adult whose account is off for now stays on the sharing page while they hold a share.** A save can keep the share, take from others without being refused, and end it. An item can be hidden from them. Nothing new can be shared with them, and an adult whose account is off and who holds nothing is not offered. The review tried this for `locked`; `closed` is treated the same, because decision 33 lets a closed account come back with its grants.
  A save may name an adult who is neither active nor shown when it asks nothing new for them. That is harmless: nothing is written, and PersonAccess goes on answering what it answered before.
- **M2. The filter holds when the query already has an OR**, for a hidden item and for an item of another person. `PrivacyFilter::apply()` is private and `withoutHiddenFor()` is its only door. An `orWhere()` written after the scope still stands beside it: the class comment says to call the scope last.
- **L1. A locked or closed account holds nothing but its own record**, in `PersonAccess` itself: manager, manager of a removed dependant, caregiver, family share and doctor share, each tried with both statuses. The own record stays, for the way back of CR-28.
- **L3. No part of a user id is shown.** An account nobody names has no label (`viewerLabel` is null): the page shows the role alone. The type changed to `string | null`.
- **L6.** Without the permission to act for others the page of the access log shows the own person alone, as the app does.
- **L9.** The cap of hidden items has words of its own (`hidden_list_full`), in Bangla and English.
- **L10.** `AccessLock` reads the families again under the locks. When they changed it lets the locks go and starts over, three times at most, then answers `stale_write`. Left open: joining a family does not lock the person, so somebody who joins after the second read and before the commit is not seen. Then a share could stay live without a common family. PersonAccess answers null for it.
- **L11. "Show again" asks for a fresh step-up and waits for the cool-off**, on the web and in the app, for the person and for a dependant, on the route and in the Action. Hiding asks for neither.
- **The claim corrected.** The first text said "closed" was among the cases of a share that gives nothing at once. It was not; it is now.
- **L4, as it is for now.** The label in the access log is the name of today; the role and the basis beside it are facts of the row.
- **L5 and L2** are words on the pages of group E1.
- **The guards of the review.** All 11 taken out together (and a twelfth, the permission in `PeopleLists::managed()`): 13 cases and 6 races red, each guard by its own case (`out/W8BF-guards-out.txt`). Numbers 1 to 3 are races: the save, the hide and the "show again" of a removed manager wait for the removal, then answer 404 and write nothing. The files were put back and the tree was clean.
- **Test edit after its red commit.** 590564b6 changes one race test only: its counter was read by value, so it could never pass.

Numbers at d6ba9e36: the group's seven files and AccessLogReaderTest 248 passed; all other files of tests/Feature/Accounts 622 passed (356, 137, 129); RouteCoverageTest, tests/Architecture, LangPlaceholdersTest, BasePolicyTest, SettingsReadInCodeTest and Core/Audit 164 passed; races (AccountsRaceTest, AccountsBRaceTest) 130 passed; Larastan clean on app/Core and Accounts; Pint clean on 277 files; types:check clean. The 248 ran before the commit on the same content. Not run: the whole suite, browser tests, a merge with wp/08-accounts after 06f8ea54.
Outputs: `out/W8BF-red.txt`, `W8BF-green-a.txt`, `W8BF-green-b.txt`, `W8BF-green-b-race.txt`, `W8BF-guards-out.txt`, `W8BF-final-1.txt`, `W8BF-final-2a.txt`, `W8BF-final-2b.txt`, `W8BF-final-3a.txt`, `W8BF-final-3b.txt`, `W8BF-types.txt`.
