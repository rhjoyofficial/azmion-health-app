# verify-W8F0 (WP-08 group F, part F0, the base): text for verify-WP-08.md, and what F1, F2, F3 and F4 may call

Branch `wp/08-f0-base`. Outputs in `H:/WORK/AZMION/wp08-scratch/out/W8F0-*.txt`.

## What was shown

Red, then code (all on `wp/08-f0-base`; the red output is read before each red commit):

| Part | Red commit (tests) | Red run | Code commit |
|---|---|---|---|
| 1 schema 003090 | 628de0eb | 96 failed, 11 passed: the columns, CHECKs and guards are missing | 73722840 |
| 2 queue `reports`, exports, `ErasureReport::files`, `SwitchedOffPeople` | 99c946f9 | 23 failed, 41 passed | 76f86484 |
| 3 who sees a switched-off person, dates, checks, setting | 8e2a916c | 122 failed, 116 passed | 2d849778 |
| 4 sign-in gate, PIN reset, lock and unlock | 84c102ae | in 77 failed, 129 passed (parts 4 to 7 in one run) | 6e43b488 |
| 5 notices, request, policy, permission | bac0720c | same run | 258583ef |
| 6 family and caregiver actions, lock order, words | b784ca1d | same run | 60ee6447 |
| 7 routes, schedule, refusing classes, props, openapi | 0885d4de | same run | 2e8e20c8 |

Merge of `wp/08-accounts` ba44785e: f28f3f7a (both policy cases stay; 84 settings ask for the step-up).

Existing tests that changed, each with its reason: `DataRequestRightTest` (a closed login has its `closed_at`, 003090; "is taken out" + "deletion" is now a refusal, decision 16), `ExportFileCareTest` (a running export is not built twice, a failed try waits again: decision 30), `SettingCatalogueTest` and `SettingsVisibilityTest` (one more setting, role class, step-up: decision 47), `PermissionCatalogueTest`, `PolicyScopeTest` (`accept`, `undoAccept`), `RouteCoverageTest`, `ConsentGateRoutesTest` (the keep routes), `PersonAccessMatrixTest` (one more scope), `SignInFlowMatrixTest`, `TombstoneLoginTest`, `CrossForeignKeysTest` (see the final runs).

Four corrections of my own committed cases (fixtures, no rule weaker), as patches `out/W8F0-fix-*.patch`, committed by the lead in 9faa39e4: `DeletionWaitSchemaTest` (the cast takes a list, not `'{}'`), `DeletionChecksTest` (the comparison "writes nothing" was empty on both sides, because json_encode refuses a bytea stream; it compares the rows as text now), `DeletionNoticesTest` (an access log row needs the signed-in staff), `DeletionNotBuiltYetTest` (the staff logins are made before the picture is taken).

Final runs on the merge, 23 Dec, in 29 batches, outputs `out/W8F0-q/<batch>.txt`: 4,328 cases, all green.
- `tests/Feature/Accounts`, all 118 files (100-acc to 113-acc): 1,881. `tests/Feature/Foundation`, all 75 files (400 to 405): 1,081.
- `tests/Architecture` with QueuesTest: 67. RouteCoverageTest, RecordHistoryTest, `Core/Settings`, Wp09ContractsTest: 281. `Core/DataRights` and `Core/People`: 43. `Core/Notify` and `Core/Audit`: 93.
- Schema, 14 files (200 to 202): 596, with 003090 up, down and up again with rows inside. Races of Accounts, Flows and the user row lock (300, 301): 286.
- 200-schema had one red: `CrossForeignKeysTest`, "refuses early, naming sample:reset". It makes a login and changes the table `users` in one transaction, and the commit check of 003090 was still waiting (55006). The test now makes the check first, as a real rollback comes after the commit. Run again in 203-ddl with every test that changes tables: 418 green.
- Larastan over the whole project on d939f342: no errors (`out/W8F0-stan3.txt`); after it only test files changed. Pint: clean on every changed file.
- Two outputs in `out/W8F0-false/` do not count: two of my own runs met on one database. Both batches were run again, green.

Not run: the other modules' folders and the rest of `Feature/Admin` and `Feature/Core`, the type check and the JS tests (this worktree has no node_modules, and both type files changed), a browser.

## What F1, F2, F3 and F4 may call

All paths under `apps/server/app/`. "Under the locks" = in one transaction, after the lock order of decision 33: groups (id order), persons (id order), all user rows (id order, `SecondStepLock::lockUser`), links/grants/members, tickets and sessions, the request.

### Who is switched off
- `Core\People\Contracts\SwitchedOffPeople::isOff(string $personId): bool` (every module). SQL for lists: `Accounts\Support\SwitchedOff::sql(string $person)`, `::openSql(string $persons)` (text written in code, never input). `::requestsOf(list<string> $personIds): array<personId, DataRightsRequest>`.
- `Person::open()` = not removed, not erased, not switched off. RulesTest refuses any second copy of that filter.
- `PersonAccess` gives null for a switched-off person under every scope but `Scope::SwitchedOffRecord` (managing adult of today, for a dependant only; no step-up). KeepDependant: `PersonGuard::authorize($actor, $personId, Scope::SwitchedOffRecord)`, and again under the locks.
- `Core\People\Contracts\WayBack::of(string $userId): ?WayBackFacts` (`eraseAfter`, `consentNeeded`): the web keep page uses the same facts as the app's gate answer. Only after code and PIN.

### Dates: `Support\DeletionDates`
- `LAST_NOTICE_DAYS = 7`; `eraseAfter(CarbonImmutable $acceptedAt)`; `noticeFrom(CarbonImmutable $eraseAfter)`; `afterNotice(CarbonImmutable $eraseAfter, CarbonImmutable $sentAt)`. All return `CarbonImmutable`, the last second of a Dhaka day. Never compute a date elsewhere.

### The one list of refusals: `Support\DeletionChecks` (under the locks, with the request re-read)
- `atAccept(DataRightsRequest $request, User $acceptedBy): ?DeletionStop`, `atNotice(DataRightsRequest $request): ?DeletionStop`, `atEnd(DataRightsRequest $request): ?DeletionStop`; null = nothing stands in the way. `keepers(string $personId): list<User>` = the managers who can keep a dependant now (F2: "the notice still counts").
- `DeletionStop`: `refusal` (code of `accounts_errors`, for `AccountsProblem($stop->refusal, 409)`), `stoppedBy` (word for `stopped_by`; null = the job does nothing), `blockers` (for `erasure_blocked`: a sentence each on the page, never the word), `until`, `cancelsRequest` (the accept also cancels the request).
- `atAccept` does NOT check role, permission, step-up or the typed characters: AcceptDeletion does.
- Until F2 marks the rows of `database/data/person-data-map.php` as implemented, every deletion is `erasure_blocked` (fail closed). Tests of F1 and F2: `Tests\Support\DeletionFixtures::everythingIsBuilt(string ...$except)`.

### Requests: `Support\DataRequests`, `Models\DataRightsRequest`
- `DataRequests::LIVE` = open + `switched_off`; `OPEN` unchanged; `ACCEPT_DELETION = 'accounts.deletion.accept'` (ADM).
- Policy: `Gate::authorize('accept', $request)`, `'undoAccept'`.
- Columns of 003090: `accepted_by`, `switched_off_at`, `erase_after`, `last_notice_at`, `last_notice_to` (uuid[]), `stopped_at`, `stopped_by`. The database refuses: a wrong step, an earlier `erase_after`, `done` before the date or without a notice, a request `switched_off` whose login is not `closed` (and the reverse, at commit), the opener of an `operations` request as accepter, and a changed `accepted_by` or `switched_off_at`. Every status change in a test ends with `SET CONSTRAINTS ALL IMMEDIATE`.
- Factory state `DataRightsRequest::factory()->switchedOff()` (closes the login too); `DeletionFixtures::off($person, $askedBy)`, `::asked($person, $askedBy)`.

### Notices: `Support\DeletionNotices`
- After the commit: `started($r)`, `requested($r, User $askedBy)` (MakeDataRequest calls it), `accepted($r)`, `kept($r)`, `acceptUndone($r)`, `stopped($r)` (once per reason: the caller decides that).
- `receivers($r): list<User>` under the locks; `lastNotice($r, list<User> $receivers, CarbonInterface $eraseAfter): list<string>` outside every transaction: texts at once and returns the user ids for `last_notice_to`; throws `SmsUnavailable` (stop with `sms_unavailable`) and a LogicException for an empty list of a person who is not removed (stop with `no_manager`).

### The classes to fill (signatures stand; each refuses today)
F1: `AcceptDeletion::handle(User $admin, string $requestId, string $typed): DataRightsRequest`; `UndoDeletionAccept::handle(User $admin, string $requestId, string $reason): DataRightsRequest`; `KeepAccount::handle(Surface $surface, string $ticket, array $ticks, array $versions, string $shownLocale): User`; `KeepDependant::handle(User $actor, string $requestId): DataRightsRequest`; `Web\KeepAccountController::show/submit`; `Api\GateKeepAccountController`; the methods `keep` (web and API data requests), `acceptDeletion`, `undoAccept` (admin).
F2: `RunDeletion::handle(string $requestId): void`; `EraseAccount::handle(DataRightsRequest $request): void`; `EraseDependant::handle(DataRightsRequest $request): void`; `SendDeletionNoticeJob(string $requestId)`, `EraseDuePersonJob(string $requestId)` (unique, 3 tries, maintenance); `DeleteErasedFilesJob(list<string> $fileIds, string $requestId, string $jobRunId)`; `RunDueDeletionsJob`. `ErasureReport::files(list<string>)`, `fileIds(): list<string>`; `PersonDataMap::unhandledFor(...)`.
F3: `StartOwnAccountMove::handle(User $actor, string $personId, string $phone): AccountInvitation`; `AcceptOwnAccountMove::handle(User $youngPerson, string $invitationId, array $ticks, array $versions, string $shownLocale): void`; `OwnAccountAgeJob`; `Web\` and `Api\OwnAccountController`; `DeletionOfWithdrawal` (the lead changes the binding). It calls `MakeDataRequest::handle($actor, $personId, 'deletion', null, 'consent_withdrawal')` in its own transaction.
A signature may grow; tell the lead when one that another part calls changes.
Whoever fills a class deletes ITS lines from `tests/Feature/Accounts/DeletionNotBuiltYetTest.php` in the same step.

### Sign-in gate
`SignInStep::GateSwitchedOff`: `SignInFlow::atGate($surface, $ticket, SignInStep::GateSwitchedOff)` and `continueAfterGate(...)`, as the consent gate. A ticket without `second_step = true` never stands there. The app's answer has `gate: switched_off`, `erase_after`, `consent_needed`. A sign-in that finds the account switched off only at its last step answers `ticket_invalid`.

### Locks
`CaregiverLinks::lockLogins(CaregiverLink $link): void` before the link row. `PersonGuard::lock($personId)` = groups, then the person. F2 owns the races of FreezeFromLink, EndCaregiverLink, ExpireCaregiverLinksJob.

### Page props (F4), optional until sent
- Family page, sent now: `members[].notInUse`, `members[].keep {url, until}`. Caregivers page, sent now: `given[].notInUse`, `notInUseCaringFor[]`.
- F1 sends: `requests[].switchedOff {eraseAfter, datePassed, keepUrl}`, `people[].soleManagerOf`, `deletionWaitDays`; admin `request.switchedOff {acceptedAt, eraseAfter, lastNoticeAt, stopped {at, reason}}`, `actions.acceptDeletion`, `actions.undoAccept`; `KeepAccountPageProps` for `patient/auth/keep-account`.
- The lead at the merge of F4: `KeepAccountPageProps` into `AccountsPageComponents` (AccountsPagesContractTest wants the page file first) and its list; `switched_off` into both status unions; `runDeletion` out.

## Left for F1, by name
1. The way back after a wrong number move (ApproveSupportNumberMove, a request with `returns`): in the SAME transaction cancel every live deletion request of the person made after `$wrong->completed_at`, and an account switched off by such a request is on again. Today that code writes `status = active` alone; on an account with `closed_at` the CHECK `users_status_closed_at_check` refuses it, so nothing opens by accident, but the way back answers 500 until F1 builds it. When the deletion is older than the move: `closed`, not `active`. Test it with the 60 days.
2. `OpenSupportNumberMoveJob::STATUSES` gains `closed`, and `ApproveSupportNumberMove` reads the same constant.
3. `FamiliesSinceMove::settle` can choose a switched-off adult as the heir of a family.
4. The own-account invitation has no cancel route of its own in the route table (decision 38 lets every other manager cancel it): F3 asks the lead.

## Departures from the plan text, and things seen

1. `managersOfRemoved` is not built: `FormerFamily` (newer and stricter) answers it. The plan says `afterAccount`, the code has `openAccount`.
2. The hourly run is the cron line `0 10-17 * * *` Asia/Dhaka: `between` would drop the run of 17:00.
3. Migration 003090 also freezes `accepted_by` and `switched_off_at`. Its down() opens patient logins only.
4. 229 settings and 36 of the role class (the plan counts 228 and 35 before this one).
5. `RemoveFamilyAdult` refuses from the ASK of a deletion on, not only after the accept (decision 16: "open or switched-off"). So a manager who asked for a deletion cannot be taken out until it is closed.
6. A share given by a switched-off adult is hidden, so it cannot be withdrawn while the wait lasts.
7. A sign-in that finds the account switched off only at its last step answers `ticket_invalid`.
8. Operations get the notice of a removed child in the app only, no text: the table of the plan can be read both ways.
9. A check at commit now follows every new login: a test that makes a login and then changes the table `users` needs `SET CONSTRAINTS ALL IMMEDIATE` between the two.
10. For a native reader: the Bangla in-app titles of the new notices are mine. Old words in `accounts.data_rights.deletion_started` are F4's.
11. The API document has the paths of F0 only; the other WP-08 paths are missing (the lead's step 4).
