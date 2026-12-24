
### Step 2, group D2: staff look-ups and phone number moves (decisions 36 and 37)

Each pair: the failing tests committed and pushed alone, shown red with the code moved aside, then the code with the test files unchanged.

| Part | Tests | Red | Code |
|---|---|---|---|
| Support\StaffLookups (decision 36) | StaffLookupsTest, SettingsReadInCodeTest | 302f0e5, 337d151 | e8f610b |
| AD-09, patient accounts (decision 36) | AccountLookupTest | 30fcb95 | f01dc06 |
| 37 a, the guest's code and ticket | NumberMoveCodeTest, RouteCoverageTest | 16443fc | 3096cc5 |
| 37 b, submit, photo, queued job | SupportNumberMoveTest | cc3ba11 | 59e1c42 |
| 37 c, the owner's objection | NumberMoveObjectionTest, ConsentGateRoutesTest | 22271c9 | 59e1c42 |
| 37 d, check, approval, refusal, staff pages | SupportNumberMoveDecisionTest | 436b77e | eaa1850 |
| 37 e, purge of the photos | PurgePhoneMoveEvidenceTest, SettingsReadInCodeTest | 977b49f | aea78a0 |
| 37 f, races and the limits one by one | AccountsD2RaceTest, NumberMoveLimitsTest | shown red without the guards | 4fd7e23 |
| Sign out everywhere spends the tickets (security finding) | SignOutAllSpendsTicketsTest | 52db884 | fc34ce7 |
| Corrected twins and the limits one by one | SupportNumberMoveWebTest, NumberMoveLimitsTest | tests only | 9c7f7e3, 4fd7e23 |
| Security review: the checker asked as the approver, the owner's lock link | NumberMoveCheckerTest, NumberMoveOwnerLockTest | 38287e44 | bd04e1f5 |
| CR-33, the wait before an approval | NumberMoveWaitTest, SettingCatalogueTest | 114aa111 | f01bd42b |
| One `phone_changed` event per moved number (CR-28) | PhoneChangedEventTest | green at once: both ways already wrote it | 4fd7e23 |

**The security finding on "sign out everywhere"** (lead, 22 Dec): the devices were revoked, open tickets were not. The red run showed it as reported: a forgot-PIN ticket won before the sign-out still reset the PIN (204) and a sign-in ticket still signed in (200). `SignOutPatientDevices` now spends the tickets under the account lock before the devices, the order of `LockAccount`. The approval of a support move does the same; its test holds a forgot-PIN ticket, a sign-in ticket, a trusted device and an app token from before the move, and none of them works after it.

**What was found while building and closed in the same pairs:** the owner's freeze link and the owner's own number change stopped only a `pending` request, so a support move that one person had already checked stayed approvable; both now stop `verified` too. The page of the objection link sends `Referrer-Policy: no-referrer`, because its token is in the URL.

**Races** (`AccountsD2RaceTest`, real commits, READ COMMITTED and REPEATABLE READ, 10 passed): two submits of one account, two accounts and one new number, two approvals, an objection just before and just after an approval. With the two partial UNIQUEs, the transition trigger, the row locks and the conditional UPDATE taken out, 7 of the 10 fail (`out/W8D2-race-unguarded.txt`). The three that still pass are the approval cases at REPEATABLE READ, where the database itself ends the second transaction.

**Cases of this group with a wrong fixture.** They were committed red and are not edited here; a corrected twin stands beside each. The exact change of each is in `H:/WORK/AZMION/wp08-scratch/review-W8D2/proposed.diff` for an independent reviewer:

- `NumberMoveCodeTest`: the two joint limit cases (web and API, 4 runs) change a setting after a request. Twins: `NumberMoveLimitsTest`.
- `SupportNumberMoveTest`: 11 runs. Web cases ask for English words on a page that speaks Bangla (6), one web form types the date as the API does, and three cases (4 runs) hold back every job, the one that sends the code too. Twins: `SupportNumberMoveWebTest`.
- `SupportNumberMoveDecisionTest` (2 runs) and `NumberMoveObjectionTest` (1 run): right when written, changed by the security review: one ticket (the freeze link) is open after an approval, and the objection link of an approved move shows `moved`.
- `AccountsD2RaceTest`: the two races in which an approval succeeds (4 runs) make a request that has not waited (CR-33); the fixture line that ages it is in the diff.
- `NumberMoveLimitsTest`: the web halves of the two send cases ask for 2xx, the web answers 303. Twins at the end of the same file.

**The security review of 22 Dec** (two findings on the approval, checked by the lead in the code):

- The approval asked of the person who checked only that the account was active. It now asks the same as of the approver, from the tables and under the locks (`MoveDeciders`): a revoked role, a key taken from the role, or a locked account sends the request back to be checked again (409 `phone_move_check_again`).
- The text to the old number promised 72 hours to object, while two staff could approve within minutes. The text at the request now names no time. The text after the approval carries WP-07's own freeze link (72 hours, once): it locks the moved account, ends every session of the new number, and still works after the holder of the new number has reset the PIN and moved the account on. When no public address is configured nothing moves. The objection link of an approved move shows the new state `moved`.

**The wait before an approval** (CR-33, owner decision): `accounts.phone_move_wait_hours`, 24 by default, 0 to 72, from the moment of the request. Too early is 409 `phone_move_too_early` with the time from which it is possible, and writes nothing. The staff page shows `approvableAt` and gives the button only from then.

**Last runs on f01bd42b:** 223 passed (the group's other files, shared guards, Architecture, WP-07's phone change; `out/W8D2-final-b.txt`). With the proposed diff applied: 123 passed in the five files it changes and 10 of 10 races (`out/W8D2-final-c-*.txt`); the diff was taken out again. Larastan and Pint clean.

### Group D2, the repair after review RW8D2 (22 and 23 Dec 2026)

Each pair: the failing tests alone, then the code with no test edited in it. Corrections of tests stand in commits of their own.

| Finding | Tests | Red | Code |
|---|---|---|---|
| H-2, AD-09 finds an account by the number it left; one read logged for each person shown | AccountLookupLeftNumberTest, AccountLookupTest | 8153b19c | a3e7ad8a |
| H-3, staff call both numbers themselves; a check says what both calls gave | NumberMoveCallsTest | a95192cc | 17f2ee6b |
| M-2, the wait counts from the warning that was sent | NumberMoveWarningTest | 0c6dc07c | 4c0b0133 |
| M-3, a request nobody decided closes after 14 days | NumberMoveExpiryTest | c8d4725e | a63ec203 |
| M-1, earlier requests shown; an admin approves after an objection | NumberMoveHistoryTest | 3886590c | 14c07691 |
| M-4 and L-1, a second try and a rival claim | NumberMoveClaimsTest | 73b5ca32 | ceb08b06 |
| M-5, a support move asks for a new PIN | SupportNumberMoveDecisionTest | 10945da8 | 83f265aa |
| M-7 and L-2, whatever settles the number closes the waiting requests | NumberMoveClosingTest | d74a7f22 | 9e615568 |
| L-3, no referrer on the freeze page | FreezeLinkTest | 02db9f3f | 4d3da213 |
| L-4, sign out everywhere ends the codes too | SignOutAllSpendsTicketsTest, AccountsD2RaceTest | e238b2a6 | e356bfc9 |
| L-5, nobody decides about their own account | SupportNumberMoveDecisionTest | 467b273c | 59291393 |
| L-6, a request keeps its wait; a wait under a day is told to the admins | NumberMoveWaitTest | fee6538a | c773f130 |
| L-7, an approval names the check it read | SupportNumberMoveDecisionTest | 28651654 | 9ea83ecd |
| Invitations end with a support move and with sign out everywhere | SupportEndsInvitationsTest | 77271d37 | 9ed1db39 |
| H-1 a, the mark on the account | AccountReturnMarkTest, AccountsSchemaTest | 2bac345f | feaca32c |
| H-1 b, the request for the way back | NumberMoveWayBackTest | d870893e | e9742015 |
| H-1 c, the decision and what it ends | NumberMoveWayBackTest | 197b798a | 110c5af4 |
| H-1 d, races; the freeze link takes the account before its ticket | AccountsD2RaceTest | 493bc503 | 76651deb |
| H-1 point 9, the families since the move | NumberMoveWayBackFamilyTest, AccountsD2RaceTest | 5b075561 | b79f1742 |
| Point 9, the account holds a second family | NumberMoveWayBackFamilyTest | 269b323a | b3fcef32 |
| A check note is 10 to 500 characters | NumberMoveCallsTest | 3d59c210 | 9e9ac2c6 |
| No model of Foundation in Accounts; the type of a change since the move | RulesTest, AccountsPagesContractTest (existing) | red at 9e9ac2c6 | 52f614c3 |
| The wait setting is read by its literal key | SettingsReadInCodeTest (existing) | red at 52f614c3 | b1430889 |
| Guards U2, U5, U6, U7, U11, U12 (U8 = the race of L-4) | AccountsD2RaceTest, NumberMoveJobGuardsTest | with the guard out | 3f9dd555 |

**Lock order of the way back, point 9.** The approval of a way back takes the family groups, then the persons, then every user row in id order, and only then what an approval always took (the account, its tickets, the requests). This is the order of the family Actions. The set cannot grow in between: the account is locked, and an accept needs an active sender. The race "takes the families before the account" runs it against `RemoveFamilyAdult`, which holds a group and then syncs the role of the account.

**Seven cases corrected after the first run of the repair at 9ea83ecd** (391 passed, 7 failed; 24f3b6c0, tests only). The product was right in all seven: the API says `gate: pin_reset_required` and not `next_step` (3), a published template is retired and never deleted (1), a clock moved 90 days on leaves the monthly partitions (1), the helper does not know `CodeProblem` (1), a form lacked `checked_at`, required since L-7 (1). Two cases of StaffLookupsTest: 2eec7d39.

**Other commits.** Tests only: 2eec7d39, 24f3b6c0, a7385ec9, 14404a19, f94831e5 (a race sees a second attempt also when it ends in a refusal), ee002088 (NumberMoveOwnerLockTest expected a second support move on an account the owner had locked by the link; since H-1 none opens). Types on models only: 591e495b.

**Red.** Every red commit was run alone and failed (d2f-red1, d2f-red2). In 5b075561 (five of six) and 269b323a most cases failed for a missing step-up of the fixture and not for the missing code. So the family tests of f94831e5 were run against the older code: 8 of 8 failed on the code before point 9 (3f9dd555), and the case `phone_move_family_without_holder` failed on the code before the second family (b79f1742; the other 7 passed there).

**Guards taken out one by one** (AccountsD2RaceTest and NumberMoveJobGuardsTest, each alone): U2, U5, U6, U7, U8, U11, U12, the family order and the order of the freeze link all red. U2, U11 and both orders were run again at f94831e5: red at both isolation levels. The first run at 14404a19 had caught U2 at one level and the freeze order in one case only; the check for a second attempt was made stricter for that.

**Runs.** Code of 9e9ac2c6 unless named; ee002088 and f94831e5 change tests only, 52f614c3 changes GrantsSinceMove, one new Action and one page type.

| What | At | Result |
|---|---|---|
| Look-up, calls, checker, claims, codes, expiry, limits, objection, owner lock, wait, support move (API and web), evidence purge, sign out | 9e9ac2c6 | 194 passed, 1 failed (NumberMoveOwnerLockTest, corrected in ee002088: 11 passed) |
| PhoneChangeTest, the freeze files, repeat and round 4, notices, contracts, StepUpListTest, family files, RouteCoverageTest, LangPlaceholdersTest, tests/Architecture, two schema files | 9e9ac2c6 | 268 passed, 2 failed (both fixed in 52f614c3: contract file and tests/Architecture 60 passed) |
| Way back, families, job guards, mark, look-up, invitations, closing, history, warning, decision, AccountsSchemaTest | 52f614c3 | 341 passed |
| Code request, code verify, tickets, lock, unlock, PIN reset, sign-in matrix, settings, data map | 52f614c3 | 246 passed, 1 failed (SettingsReadInCodeTest: the wait was read through a constant; fixed in b1430889) |
| Settings (2 files), wait, support move, claims, way back, tests/Architecture; Larastan app/ | b1430889 | 170 passed (4037 assertions); no errors |
| AccountsD2RaceTest | 52f614c3 | 42 passed |
| AccountsRaceTest, PhoneMoveRaceTest, PhoneMoveNeighbourRaceTest | 14404a19 | 155 passed |
| Larastan, whole config; Pint, app tests database config routes | 52f614c3 | no errors; 1569 files passed |
| Migration 003080 on a fresh database: up, down, up | 14404a19 | passed |

Not run: the whole PHP suite, the browser tests and the TypeScript check.
