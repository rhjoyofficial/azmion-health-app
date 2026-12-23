<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Database\Casts\PgArray;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The working blocks of one doctor as rows (plan-WP-11 decision 32): reads them, and writes a whole new plan from one day
 * on. The save and the preview both write through here, so the numbers of a preview are the numbers of the save.
 * Everything that writes or checks runs under the calendar lock the Action holds.
 *
 * @phpstan-type Block array{weekday: int, start: string, end: string, slot_minutes: int, modes: list<string>, speciality_id: string|null}
 * @phpstan-type DatedBlock array{weekday: int, start: string, end: string, slot_minutes: int, modes: list<string>, speciality_id: string|null, valid_from: string, valid_to: string|null}
 */
final readonly class WeeklyPlan
{
    /** The most blocks one plan holds: four a day. */
    public const int MAX_BLOCKS = 28;

    public function __construct(private Clock $clock, private SettingsService $settings) {}

    /** The first day a new plan may start on: today in Dhaka. */
    public function firstDay(): string
    {
        return DhakaTime::date($this->clock->now());
    }

    /** The last one: the end of the horizon, as ReconcileSlots makes it (decision 36). */
    public function lastDay(): string
    {
        return CarbonImmutable::parse($this->firstDay(), 'UTC')->addDays($this->settings->int('slots.generate_ahead_days') + 1)->format('Y-m-d');
    }

    /** @return list<DatedBlock> the blocks that are valid on this day or start later, in the order of the week */
    public function from(string $doctorId, string $day): array
    {
        /** @var list<object{weekday: int, start: string, end: string, slot_minutes: int, modes: string, speciality_id: string|null, valid_from: string, valid_to: string|null}> $rows */
        $rows = DB::select(<<<'SQL'
            SELECT weekday, left(start_time::text, 5) AS start, left(end_time::text, 5) AS "end", slot_minutes, modes, speciality_id, valid_from, valid_to
              FROM schedule_templates
             WHERE doctor_id = ?::uuid AND (valid_to IS NULL OR valid_to >= ?::date)
             ORDER BY valid_from, weekday, start_time
            SQL, [$doctorId, $day]);

        return array_map(fn (object $row): array => [
            'weekday' => (int) $row->weekday,
            'start' => (string) $row->start,
            'end' => (string) $row->end,
            'slot_minutes' => (int) $row->slot_minutes,
            'modes' => PgArray::parse($row->modes),
            'speciality_id' => $row->speciality_id === null ? null : (string) $row->speciality_id,
            'valid_from' => (string) $row->valid_from,
            'valid_to' => $row->valid_to === null ? null : (string) $row->valid_to,
        ], $rows);
    }

    /**
     * The new plan from this day on: what was valid ends the day before, what would have started on the day or later goes,
     * the new blocks come. Blocks of the past stay for the history.
     *
     * @param  list<Block>  $blocks
     *
     * @throws DoctorProblem 422 a day outside the horizon, a speciality that is not the doctor's own, hours over extra hours
     */
    public function replaceFrom(string $doctorId, string $day, array $blocks): void
    {
        if ($day < $this->firstDay() || $day > $this->lastDay()) {
            throw new DoctorProblem('day_out_of_range', 422, 'effective_from', 'schedule');
        }
        $this->assertOwnSpecialities($doctorId, $blocks);

        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        DB::update(<<<'SQL'
            UPDATE schedule_templates SET valid_to = ?::date - 1, updated_at = ?::timestamptz
             WHERE doctor_id = ?::uuid AND valid_from < ?::date AND (valid_to IS NULL OR valid_to >= ?::date)
            SQL, [$day, $now, $doctorId, $day, $day]);
        DB::delete('DELETE FROM schedule_templates WHERE doctor_id = ?::uuid AND valid_from >= ?::date', [$doctorId, $day]);
        if ($blocks !== []) {
            DB::table('schedule_templates')->insert(array_map(fn (array $block): array => [
                'doctor_id' => $doctorId,
                'weekday' => $block['weekday'],
                'start_time' => $block['start'],
                'end_time' => $block['end'],
                'slot_minutes' => $block['slot_minutes'],
                'modes' => PgArray::literal($block['modes']),
                'speciality_id' => $block['speciality_id'],
                'valid_from' => $day,
                'created_at' => $now,
                'updated_at' => $now,
            ], $blocks));
        }

        $this->assertExtraHoursStandFree($doctorId, 'blocks');
    }

    /**
     * Extra hours never lie over the working hours of their day (decision 32), or the slots would depend on which row is
     * read first. Asked after the write, by the plan and by the new extra hours alike: the refusal rolls it back. Two extra
     * hours over each other are held apart by the database and asked for in AddScheduleException.
     *
     * @throws DoctorProblem 422 `overlaps_working_hours`
     */
    public function assertExtraHoursStandFree(string $doctorId, string $field): void
    {
        $overlaps = DB::scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM schedule_exceptions e
                 CROSS JOIN LATERAL generate_series((e.starts_at AT TIME ZONE 'Asia/Dhaka')::date::timestamp,
                                                    (e.ends_at AT TIME ZONE 'Asia/Dhaka')::date::timestamp, interval '1 day') AS day (d)
                  JOIN schedule_templates t ON t.doctor_id = e.doctor_id AND t.weekday = extract(isodow FROM day.d)
                   AND t.valid_from <= day.d::date AND (t.valid_to IS NULL OR t.valid_to >= day.d::date)
                 WHERE e.doctor_id = ?::uuid AND e.kind = 'extra_hours' AND e.ends_at > ?::timestamptz
                   AND (day.d + t.start_time) AT TIME ZONE 'Asia/Dhaka' < e.ends_at
                   AND (day.d + t.end_time) AT TIME ZONE 'Asia/Dhaka' > e.starts_at)
            SQL, [$doctorId, $this->clock->now()->format('Y-m-d H:i:s.uP')]);

        if ($overlaps === true) {
            throw new DoctorProblem('overlaps_working_hours', 422, $field, 'schedule');
        }
    }

    /**
     * The speciality that extra hours name: the doctor's own, and one that is still offered.
     *
     * @throws DoctorProblem 422 `not_own_speciality`
     */
    public function assertOwnActiveSpeciality(string $doctorId, string $specialityId, string $field): void
    {
        $isOwn = DB::table('doctor_specialities as d')->join('specialities as s', 's.id', '=', 'd.speciality_id')
            ->where('d.doctor_id', $doctorId)->where('d.speciality_id', $specialityId)->where('s.is_active', true)->exists();
        if (! $isOwn) {
            throw new DoctorProblem('not_own_speciality', 422, $field, 'schedule');
        }
    }

    /** @param  list<Block>  $blocks */
    private function assertOwnSpecialities(string $doctorId, array $blocks): void
    {
        $named = array_values(array_unique(array_filter(array_column($blocks, 'speciality_id'))));
        if ($named !== [] && DB::table('doctor_specialities')->where('doctor_id', $doctorId)->whereIn('speciality_id', $named)->count() !== count($named)) {
            throw new DoctorProblem('not_own_speciality', 422, 'blocks', 'schedule');
        }
    }
}
