<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Schedule;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Support\CalendarLock;
use App\Modules\Doctors\Support\SlotRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Makes a doctor's `slots` equal to what the calendar asks for (plan-WP-11 decision 34). The only code outside booking that
 * writes `slots`. It never moves, shortens or takes away a time a patient holds or has booked: such a slot only gets
 * `release_to`, what it becomes when the patient lets go.
 *
 * It runs inside the transaction of the Action that changed the calendar (the one that owns the retry) and takes the
 * calendar lock itself, so nobody can forget it; an Action that needs more locks takes them first, in the order written in
 * CalendarLock.
 *
 * A hold does not take the calendar lock: the two meet on the slot row alone. That is why MARK_AND_WITHDRAW is ONE statement
 * over every live row. If a hold on a row is not committed yet, the UPDATE waits for it and then judges the newest version
 * of the row; if the UPDATE came first, the hold waits and then finds no open row. Split into "mark the taken ones" and
 * "withdraw the free ones", in either order, a hold that commits in between is missed and its time comes back on sale
 * (Wp11RaceTest shows it with ReconcileSlotsNaive).
 *
 * Which conditions its WHERE may have. PostgreSQL first picks rows by the version it saw when the statement began, waits for
 * who is writing them, and then checks the WHERE again on the newest version. A row that is not picked is never looked at
 * again. So a condition is safe only if a row it leaves out stays right whatever a patient does to it meanwhile:
 * - safe: doctor, start time, `status <> 'void'`. A patient changes none of them, and a void slot cannot be taken.
 * - safe: "status and release_to are not yet what they must be". A row left out has the right mark already. A hold does not
 *   touch the mark, and a release goes by it. (A release inside a live shift ends `blocked` and not by its mark, but no
 *   taken slot can stand in a live shift: giving a seat, moving the times and publishing each refuse it.)
 * - NOT safe: a condition on open, held or booked alone, SKIP LOCKED, or a value worked out outside the row, in a CTE or a
 *   second look at `slots`: after the wait only the row is read anew.
 *
 * `kept` is read after that statement: rows with nothing to change are not in its RETURNING. A slot that is being let go at
 * that moment may still be in the list; the next run has it right.
 *
 * @phpstan-type KeptSlot array{id: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable, status: string, release_to: string}
 * @phpstan-type SlotChanges array{kept: list<KeptSlot>, made: int, withdrawn: int, blocked: int, reopened: int}
 */
final class ReconcileSlots
{
    /**
     * What the live row `s` must be: (status, release_to). A slot is the wanted one when its times, speciality and set of
     * modes are the same. One text for the SET and the WHERE of MARK_AND_WITHDRAW, so the two cannot drift apart.
     */
    private const string BECOMES = <<<'SQL'
        (SELECT CASE WHEN s.status IN ('open','blocked') THEN m.mark ELSE s.status END, m.mark
           FROM (SELECT CASE WHEN EXISTS (SELECT 1 FROM wanted_slots w
                                           WHERE w.starts_at = s.starts_at AND w.ends_at = s.ends_at AND w.speciality_id = s.speciality_id
                                             AND w.modes @> s.modes AND w.modes <@ s.modes)
                             THEN :target::text ELSE 'void' END AS mark) m)
        SQL;

    /** `<>` and not IS DISTINCT FROM: PostgreSQL takes a subquery only with `<>`, and no value here is ever NULL. */
    private const string MARK_AND_WITHDRAW = 'UPDATE slots s SET (status, release_to) = '.self::BECOMES.<<<'SQL'

         WHERE s.doctor_id = :doctor::uuid AND s.status <> 'void' AND s.starts_at >= :from::timestamptz AND s.starts_at < :to::timestamptz
           AND (s.status, s.release_to) <>
        SQL.self::BECOMES.<<<'SQL'

        RETURNING s.id, old.status AS was, new.status
        SQL;

    private const string KEPT = <<<'SQL'
        SELECT id, starts_at, ends_at, status, release_to FROM slots
         WHERE doctor_id = :doctor::uuid AND status IN ('held','booked') AND release_to <> 'open'
           AND starts_at >= :from::timestamptz AND starts_at < :to::timestamptz
         ORDER BY starts_at
        SQL;

    /** The rest of the wanted times; ON CONFLICT is a belt, the EXCLUDE slots_doctor_overlap_excl is the wall. */
    private const string MAKE_MISSING = <<<'SQL'
        INSERT INTO slots (doctor_id, speciality_id, starts_at, ends_at, modes, status, release_to, generated_from_template_id)
        SELECT :doctor::uuid, w.speciality_id, w.starts_at, w.ends_at, w.modes, :target::text, :target::text, w.template_id
          FROM wanted_slots w
         WHERE NOT EXISTS (SELECT 1 FROM slots s
                            WHERE s.doctor_id = :doctor::uuid AND s.status <> 'void' AND s.during && tstzrange(w.starts_at, w.ends_at, '[)'))
         ORDER BY w.starts_at
        ON CONFLICT DO NOTHING
        SQL;

    public function __construct(private readonly Clock $clock, private readonly SettingsService $settings) {}

    /**
     * With no days: from now to the end of the horizon, which is what every writer wants. With days ("YYYY-MM-DD", Dhaka,
     * both included) only the slots that start on them; `generated_through` then stays as it is.
     *
     * `kept` lists the coming slots a patient holds or has booked that no longer fit: outside the hours (`void`) or of a
     * doctor who cannot be booked now (`blocked`). It is the list the Action shows and puts into DoctorScheduleClashFound.
     *
     * @return SlotChanges
     */
    public function handle(string $doctorId, ?string $fromDay = null, ?string $toDay = null): array
    {
        CalendarLock::take($doctorId);

        $now = $this->clock->now();
        $today = DhakaTime::date($now);
        // One day more than a patient may book: that day opens at midnight, before the night job runs (decision 36).
        $horizon = $this->plusDays($today, $this->settings->int('slots.generate_ahead_days') + 1);
        $doctor = DB::selectOne(<<<'SQL'
            SELECT d.is_bookable, (SELECT max(s.starts_at) FROM slots s WHERE s.doctor_id = d.id AND s.status <> 'void') AS last_slot_at
              FROM doctors d WHERE d.id = ?::uuid
            SQL, [$doctorId]);

        $from = max($fromDay ?? $today, $today);
        // Slots made under a longer horizon setting are reached too, or a suspension would leave them open.
        $to = $toDay ?? max($horizon, $doctor->last_slot_at === null ? $horizon : DhakaTime::date(CarbonImmutable::parse($doctor->last_slot_at)));
        $target = $doctor->is_bookable ? 'open' : 'blocked';

        SlotRule::wanted($doctorId, $from, $to, $now);

        $window = [
            'doctor' => $doctorId,
            // What has started is over for the plan: the first moment the rule can want is the one after now.
            'from' => max(DhakaTime::dayStart($from), $now->addMicrosecond())->format('Y-m-d H:i:s.uP'),
            'to' => DhakaTime::dayEnd($to)->format('Y-m-d H:i:s.uP'),
        ];
        $rows = DB::select(self::MARK_AND_WITHDRAW, ['target' => $target, ...$window]);
        $kept = DB::select(self::KEPT, $window);
        $made = DB::affectingStatement(self::MAKE_MISSING, ['doctor' => $doctorId, 'target' => $target]);

        DB::update(<<<'SQL'
            UPDATE doctor_calendars SET reconciled_at = ?::timestamptz, generated_through = coalesce(?::date, generated_through) WHERE doctor_id = ?::uuid
            SQL, [$now->format('Y-m-d H:i:s.uP'), $fromDay === null && $toDay === null ? $horizon : null, $doctorId]);

        return $this->changes($rows, $kept, $made);
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @param  array<array-key, mixed>  $kept
     * @return SlotChanges
     */
    private function changes(array $rows, array $kept, int $made): array
    {
        $changes = ['kept' => [], 'made' => $made, 'withdrawn' => 0, 'blocked' => 0, 'reopened' => 0];
        foreach ($kept as $row) {
            $changes['kept'][] = [
                'id' => $row->id, 'starts_at' => CarbonImmutable::parse($row->starts_at)->utc(), 'ends_at' => CarbonImmutable::parse($row->ends_at)->utc(),
                'status' => $row->status, 'release_to' => $row->release_to,
            ];
        }
        foreach ($rows as $row) {
            if ($row->was !== $row->status) {
                $changes[match ($row->status) {
                    'void' => 'withdrawn', 'blocked' => 'blocked', default => 'reopened'
                }]++;
            }
        }

        return $changes;
    }

    private function plusDays(string $day, int $days): string
    {
        return CarbonImmutable::parse($day, 'UTC')->addDays($days)->format('Y-m-d');
    }
}
