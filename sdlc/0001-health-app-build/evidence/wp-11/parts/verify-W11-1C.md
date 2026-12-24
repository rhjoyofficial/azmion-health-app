# Verify W11-1C, the calendar core

Branch wp/11-1c-calendar, head 37c18d9d, base 37c8c0be.

## Red, then code (outputs out/W11-1C-red-*.txt, green in out/W11-1C-green-1-to-6.txt: 123 passed)
| Pair | red commit | code commit | red run |
|---|---|---|---|
| SlotMath + SlotRule | 764366be | 5ed554f8 | 33 of 33 red, classes missing |
| CalendarLock | e6390c13 | f99dd2d0 | 4 of 4 red |
| ReconcileSlots + settings pin | 6bed958c | 63f8f282 | 64 red, 2 green (the two settings cases that do not depend on it) |
| RecomputeBookability | f78802b9 | d71f83a7 | 11 of 11 red |
| ShiftLock | 36a93608 | 1e0bc3ec | 5 of 5 red |
| ReconcileDoctorSlotsJob | a6f0498b | 70799bf8 | 4 of 4 red |
| races, ReconcileSlotsNaive | 37c18d9d | none needed | see below |

How the reds were made: fixtures were tried against a draft of the code first (out/W11-1C-draft-main.txt), then the code was moved out of the tree for each red run and put back. The commits were made after these runs, test commit before code commit.

## Races (out/W11-1C-race-*.txt), RC = READ COMMITTED, RR = REPEATABLE READ
| Shape | 5 RC/RR | 7 RC/RR | 13 RC/RR | 20 RC/RR |
|---|---|---|---|---|
| mark_then_withdraw | red/green | red/green | green/green | red/green |
| withdraw_then_mark | green/green | green/green | red/green | green/green |
| skip_locked | red/red | red/red | red/red | red/red |
| real | green/green | green/green | green/green | green/green |

Race 36 without the second read and without touch(): RC red (free slots of the new doctor inside the shift), RR red (the old page was accepted; the slots came out right). Races 4, 6, 8, 9: real code only, green at both levels; no wrong shape was run for them.

Thrown away: a first race batch had false reds (the wrong class gave back no list) and race 5 did not test the reconcile, because my stand-in deleted the old blocks and the foreign key ON DELETE SET NULL waited for the hold by itself. Both put right before the commit; old outputs in w11c/old.

## Numbers (out/W11-1C-measure.txt; busy PC, one run each)
One doctor, 60 days, 1,931 slots: 10 statements always. All new 409 ms, nothing to change 447 to 917 ms, new length in the morning 641 ms, suspension 382 ms.
1,000 doctors one after the other, 31 days, 16 slots a day: 11 statements each. First night 148 s (421,569 slots, WAL 554 MB), nothing to do 58 s (WAL 697 MB), next night 64 s (WAL 796 MB).

## Once at the end
Architecture 48 passed, Wp11SchemaTest + ConcurrencyTest 185 passed, Larastan no errors, Pint pass.

## On the migrations of 1SF (9b5519d8 with its two factories), tried in this worktree and taken out again
With out/W11-1C-tests-for-R10.patch: tests/Feature/Doctors 102 passed on the new schema and 102 on the old one; the races (committed file, patched fixture) 31 passed on the new schema; skip_locked still red in 5, 7, 13, 20 at both levels. Outputs out/W11-1C-r10-*.txt. Later commits of 1SF: not run.

## Not run
out/W11-1C-bookability-event.patch (needs the event class of 1K-b). The whole PHP suite.

## ROUND 2 MUST
- After every change of a doctor's status, hidden mark, credential or primary speciality: RecomputeBookability in the same transaction, with `was:` when a credential changed.
- WHOEVER SWITCHES A SPECIALITY ON OR OFF reconciles EVERY doctor who has it on a link (doctor_specialities, primary or not), on a weekly block (schedule_templates.speciality_id) or on an exception (schedule_exceptions.speciality_id). Doctors with it as primary go through RecomputeBookability, the others through ReconcileDoctorSlotsJob::queueFor() after the change.
- Plan and exceptions: CalendarLock::check, write, raise, ReconcileSlots. A used block is ended with valid_to, not deleted.
- Shifts: ShiftLock::take / takeForSwap / takeSeatsOf, write, ReconcileSlots for each doctor (the one who left too), touch.
- Fees: ReconcileDoctorSlotsJob::queueFor() for each doctor of that speciality.

## Follow-up (a), a speciality that is switched off: 19d86940 > 80f8bbf2
Red 3 of 109 (out/W11-1C-fu-a-red.txt). Changed on the lead's word: RecomputeBookabilityTest, primary switched off, the free times are now void and not blocked.

## Follow-up (b), only changed rows are written: 822c4871 > 159cbc62
Red: the no-change case (xmin and ctid moved, out/W11-1C-fu-b-red.txt) and 6 of 6 new race cases, 3 at each level (the old form waited; at REPEATABLE READ it failed with 40001 for nothing).
Green: Doctors 123, races 37, both levels. stale_cte is red in 5, 7, 13 and 20 at READ COMMITTED and green at REPEATABLE READ. The other three wrong shapes were not run again.
Numbers with (b), out/W11-1C-fu-measure.txt; before (b) in brackets, other load on the PC, so only WAL and statements compare well:
11 statements a doctor (10), 12 with the job (11). 1,000 doctors: first night 62 s, WAL 489 MB (148 s, 554); no change 25 s, WAL 24 MB (58 s, 697); next night 27 s, WAL 68 MB (64 s, 796).
Taken before a last change of the PHP loop that builds kept (types for Larastan); statements unchanged by it. After it: Doctors, races, Architecture 48, Larastan, Pint once more.
Changed lines in my own older tests: the statement limit 10 to 11 (the read of kept).
Hole in "a release goes by release_to": inside a live shift R10 ends it blocked with release_to open. If such a release is not committed while the shift is cancelled and reconciled, the row is left out and stays blocked until the next run. Not reachable while no taken slot can stand in a live shift (needs the publish check of 1SF). No test.
Not run with (a) and (b): the migrations of 1SF.
