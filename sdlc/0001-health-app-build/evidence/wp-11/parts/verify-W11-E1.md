# W11-E1, duty roster and who is on duty now (branch wp/11-e1-roster)

## 1. For group E2 (swaps): the Actions you build on

All in `App\Modules\Doctors\Actions\Roster`. Each opens its own transaction (3 tries) and nests safely in yours; take ShiftLock first in yours,
it is the same lock order. `$version` = `ETag::of('duty_shifts', $shift->id)` as the page showed it, null = refused as stale.

| Action | Signature of `handle` |
|---|---|
| SaveShift | `(User $actor, ?DutyShift $shift, ShiftKind $kind, ?string $specialityId, CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?string $version, string $reason): DutyShift` |
| DeleteDraftShift | `(User $actor, DutyShift $shift, ?string $version, string $reason): void` |
| AddShiftMember | `(User $actor, DutyShift $shift, string $doctorId, MemberRole $role, ?string $version, ?string $reason): DutyShiftMember` |
| RemoveShiftMember | `(User $actor, DutyShift $shift, DutyShiftMember $member, ?string $version, ?string $reason): void` |
| PublishShift | `(User $actor, DutyShift $shift, bool $confirm, ?string $version, string $reason): DutyShift` |
| CancelShift | `(User $actor, DutyShift $shift, ?string $version, string $reason): DutyShift` |
| CopyRosterWeek | `(User $actor, string $from, string $to, string $reason): array{made: int, leftOut: list}` |
| TickShifts | `(): int` |
| SetDutyStatus | `(User $user, DutyAvailability $wanted): DutyShiftMember` |
| SetDoctorDutyRoles | `(User $actor, Doctor $doctor, list $roles, ?string $expected, string $reason): void` |

Pieces to reuse, in `App\Modules\Doctors\Support`:
- CHANGED in E1b: `SeatRules::refusal(doctorId, MemberRole, ?specialityId, startsAt, endsAt, ?exceptShiftId): ?SeatRefusal` and `assertFits(User $actor, ...)`
  (third argument: `$shift->speciality_id`; a call in the old order stops with a TypeError): may this doctor sit here.
  Asked under the doctor's calendar lock. A supervisor gets the bare code, staff the times too.
- `ShiftSeats::vacate(DutyShiftMember, User, ?reason)`: takes a doctor out of a seat (closes the open swap request, refuses while with a patient,
  deletes a seat without history, ends one that has some). It does not reconcile and tells nobody: the caller does.
- `ShiftDesk::write(Closure)`: the transaction; a patient who books between check and write becomes `slot_clash`. `locked()`, `assertStillOpen()`,
  `reconcile(doctorIds)`, `tell(shift, doctorIds, key)`, `ShiftDesk::refuse(code, status, field)` (words `roster.problem.<code>`).
- `SwapCloseReason::SeatRemoved` and the start of a shift already close your requests (through SwapRequests).

Pages: fill the four methods of `Http/Support/ShiftSwapView` (`own`, `asks`, `decisions`, `open`) and your three `.tsx` files. The pages call them already.
`open()` is asked only while the tab `swap_requests` is open (review L7).

For WP-12 (instant doctor): `DoctorsOnDuty::now(ShiftKind, ?specialityId)` / `query(...)->lock('FOR UPDATE OF m SKIP LOCKED')`, and
`DutyAvailabilityPort::markBusy/markFree/markAway`.

## 2. What was checked (23 Dec 2026)

- `out/W11-E1-green-5.txt`: Larastan on the doctors module and SamplePart clean; 218 tests (all E1 files, races, Architecture, translations);
  then with the lead patch in place 89 tests (console, AdminNav, SettingsReadInCode, RouteCoverage, notices), schedule and two API routes listed.
  These runs hold `out/W11-E1-tests.patch`; without it 5 test lines of E1 are wrong (section 4).
- Seat fault of the lead: red 1565ea79 (`out/W11-E1-green-3.txt`, first block), fix 7de0ea6c.
- Race mutants: `out/W11-E1-green-2.txt`, 9 of 10 turn red. M6 survives: the no-op UPDATE in `DutyAvailabilityPort::move` (WP-12's offer locks the seat itself).
- Screens: `out/W11-E1-browser-2.txt`, 42 unit and 26 browser tests; pictures `node_modules/.cache/dorodi-evidence/wp-09/W11-*.png`, looked at.
- Red runs: `out/W11-E1-red-1a.txt`, `red-1b.txt`, `js-red.txt`, `green-2.txt` (block ROUTES RED).

## 3. For WP-13: how hours are counted

From `duty_status_events` of the seat: each move out of `off` to the next move into `off`. EndedSeatTest proves two stretches (60 and 45 minutes) stay after a
planner opened the seat again. Never from `checked_in_at` to `checked_out_at`: they are the first in and the last out, the pause included (180 minutes there).

## 4. `out/W11-E1-tests.patch`, hunk by hunk

1. ConsoleShiftsTest: the consent record was deleted, which the database refuses (append-only); now it is withdrawn. Two hunks (import, line).
2. roster/index.test.tsx, shifts/index.test.tsx: the English name of the button is "Take off Dr. X from this shift", because axe wants the visible "Take off" in it.
3. roster.browser.test.tsx: the kit calendar is a plain table (role `cell`, not `gridcell`).

## 5. Open points

- One small read per shift for its version (`ETag::of`): a form for many rows in Core would end it.
- AdminPage head on a phone: with two buttons the grey line is squeezed under them (`min-w-0 flex-1`). E1 went round it (Copy a week stands in the week row).
- A duty doctor on a `speciality` shift need not hold that speciality: no rule in the plan.
- The last duty doctor of a published shift can be taken off: no rule in the plan.
- Until E2, the swap tab and swap parts are empty.

## 6. W11-E1b, the two rules of the lead (23 Dec 2026; not run yet, see PROGRESS)

- Rule 1: `SeatRefusal::SPECIALITY_MISSING`, for a duty doctor only. Asked in AddShiftMember, SaveShift, PublishShift, CopyRosterWeek and again in DoctorsOnDuty.
  Staff read the reason; a supervisor reads `doctor_not_available`, as for every reason that is not about times (M4).
- The sample data fits: its only shift is `instant_gp` (LoginsSample).
- Rule 2: `MissingSeats` and `TakeOffWords` in kit/doctors/shift-parts, used by both pages. The server refuses nothing new.
- Found on the way: a refusal at `doctor_id` was shown nowhere while the form of a shift was open (AD-14). Now that form closes and the page tells the reason and the doctor.
- Not changed: SetDutyStatus does not ask for the speciality. An approved doctor cannot change specialities today, so a seat cannot lose it after publish.
