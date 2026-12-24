# W11-E2, swap and give-up requests. Folder healthcare-app-wp09, branch wp/11-e2-swaps (from ec9de529), database dorodi_test_wp11_e2

## The attack, before the code (each line: what goes wrong, what stops it, which test)
1. Two deciders at once: calendars, then the shift row, then `UPDATE ... WHERE status = 'open'`; the later one gets 409 `swap_already_decided` and changes nothing (race 32, also decline against approve).
2. Approve against the start: `starts_at` against the Clock on the LOCKED shift row, never the status, so a stopped tick opens nothing: 409 `shift_started` (race 34).
3. Approve against a removal, a cancel, a change of times: all meet on the calendar of the leaving doctor and on the shift row. A removal or cancel first = request `closed`; an approval first = their page is stale (races 33, 36, and cancel).
4. A suspension or an ended licence of the colleague: SeatRules is asked under the colleague's calendar lock, at the approval, whatever they answered before. The one who LEAVES the seat may be suspended or expired: handing it over is then what everybody wants.
5. The colleague says yes and then no: one answer, compare-and-set on `waiting`; the second is 409 `swap_already_answered`. A yes was for these hours: new hours or another role of the seat ask the colleague AGAIN, and a yes from the older page is a stale write.
6. A request on a seat that changed hands: every seat has its own row; the request points at it and is closed with it. The seat is read again under the lock, so nobody hands on a seat they no longer have.
7. The supervisor and the own request: the Policy says no (also for one person with a staff and a doctor login). A supervisor who lost the seat while waiting for the lock is asked again under it.
8. Two swaps that cross: calendars in id order, so no deadlock. In shifts that do not overlap both go through; in overlapping shifts neither can (`shift_overlap`), and operations plan it by hand.
9. What a doctor must not see: one refusal for the one who asks, whatever the cause; bare codes for a supervisor; times only for staff; a staff reason only on `declined`; no name or reason in any notice; an ask is gone once the request is closed.
10. A double click or two tabs: the shift row, then "is there an open request", then the partial unique index: 409 `swap_open`.

## State, 23 Dec 2026, evening: built, run, committed, pushed
- Branch wp/11-e2-swaps: merge of origin/wp/11-doctors (6efa0c68) = e42e7b5b, tests in their own commits (e82b3693 up to the page test of the silent form), code in the commit "feat: WP-11 E2". `out/W11-E2-lead.patch` and `-tests.patch` were confirmed and are in.
- WAITS FOR THE LEAD, not committed, lies in the folder: `out/W11-E2-tests2.patch`. Two shared tests did not know E2: DoctorSharedRulesTest made the notice `doctor.shift_swap_closed` itself (the seeder has it now), Wp11SampleDoctorsTest expected one sample shift only (the two of decision 49 came).
- Version of a decision: `SwapDecisionRow.version`, sent by both forms (ETag::sent), checked in DecideShiftSwap::assertSeen under the lock of the shift. SwapRequests::askAgain moves the version of EVERY open request; only a named colleague is asked again. RowVersion::guard on the table in migration 011050.
- A refusal about a field the form does not show closes the form and is told on the page (swap-parts.tsx, `shown`).

## Runs (results in out/W11-E2-*.txt; steps in w11-e2/php.sh, js.sh, mutants.sh)
- Red: without the code 132 of 132 PHP and 26 of 27 page tests; the findings with the code of the day before: 12 red (hours, role, version on both addresses, row version guard); the silent form: 3 red.
- Green: E2 132 of 132, pages 223 of 223, browser 46 of 46 with axe, all 20 pictures looked at.
- Eleven guards taken out, each alone: every one is red. For "removal closes no request" it is the CHECK of the database that refuses, so that guard stands twice.

## Learned
- A form request may not have a method `accepts()`: Illuminate\Http\Request has one with another signature (fatal error, `php -l` does not see it).
- `SET CONSTRAINTS ALL IMMEDIATE` in a test stays for the rest of its transaction: set it back to DEFERRED before the next seed.

## Open points and assumptions
1. ASSUMPTION, not in the plan: a colleague's yes is for the hours they saw. When the times or the kind change, or the duty doctor becomes the supervisor, the colleague is asked again, and a yes from an older page is a stale write. It needs `version` in SwapAsk. ACCEPTED by the lead. To take it out: `SwapRequests::askAgain`, its two calls, the version check in AnswerShiftSwap.
2. A cancelled shift answers `shift_cancelled`, not `shift_started`.
3. `{shift}` on the answer route is a plain id: the binding shows a shift only to its members, and the named colleague is none. The request is compared with the address.
4. Two swaps that cross in overlapping shifts cannot go through (`shift_overlap`): operations plan it by hand.
5. A request whose colleague leaves later stays open until declined, taken back or expired; an approval refuses.
6. No "person data map" file that lists these tables was found in the repo, so there is no patch for it.
7. Sample data: two requests on two coming shifts; on the day of such a shift a new seed removes it first (LoginsSample::makeRoom), except one with duty history.
