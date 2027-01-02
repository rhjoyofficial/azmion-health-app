<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Prescriptions\Enums\DoseUnit;
use App\Modules\Prescriptions\Enums\ScheduleKind;
use InvalidArgumentException;

/**
 * What the page sends about the taking of one medicine, as the columns of the line (plan-WP-17 decision 5). Fields that do not belong to
 * the kind are dropped, the number of times is worked out here and nowhere else, and what the database would refuse is refused before in
 * words, on the field it is about.
 */
final class DoseFields
{
    private const array MARKS = ['morning' => 'dose_morning', 'noon' => 'dose_noon', 'night' => 'dose_night'];

    /**
     * @param  array<string, mixed>  $in  checked by the request: types and lists
     * @return array<string, mixed> columns of prescription_items
     *
     * @throws DoseFieldProblem
     */
    public static function columns(array $in): array
    {
        $kind = ScheduleKind::from((string) $in['kind']);
        $unit = DoseUnit::from((string) $in['unit']);
        $until = $kind !== ScheduleKind::Once && ($in['untilNextVisit'] ?? false) === true;
        $days = $kind === ScheduleKind::Once || $until ? null : ($in['days'] ?? throw new DoseFieldProblem('days', 'days_missing'));
        $columns = [
            'schedule_kind' => $kind->value, 'dose_unit' => $unit->value, 'until_next_visit' => $until, 'duration_days' => $days,
            'dose_morning' => null, 'dose_noon' => null, 'dose_night' => null, 'dose_amount' => null, 'max_per_day' => null, 'every_hours' => null,
            'step_days' => null, 'week_days' => null, 'month_day' => null, 'times_total' => null,
            'timing_kind' => $in['food'] ?? null,
            'timing_minutes' => in_array($in['food'] ?? null, ['before_food', 'after_food'], true) ? ($in['foodMinutes'] ?? null) : null,
        ];
        if ($kind->hasMarks()) {
            $sum = 0;
            foreach (self::MARKS as $field => $column) {
                $tenths = self::amount($in[$field] ?? '0', $unit, $field);
                $sum += $tenths;
                $columns[$column] = DoseAmount::text($tenths);
            }
            if ($sum === 0) {
                throw new DoseFieldProblem('morning', 'amount_missing');
            }
        } else {
            $tenths = self::amount($in['amount'] ?? '0', $unit, 'amount');
            if ($tenths === 0) {
                throw new DoseFieldProblem('amount', 'amount_missing');
            }
            $columns['dose_amount'] = DoseAmount::text($tenths);
        }

        return match ($kind) {
            ScheduleKind::EveryDays => self::everyDays($columns, $in['stepDays'] ?? null),
            ScheduleKind::Weekly => self::weekly($columns, $in['weekDays'] ?? null),
            ScheduleKind::Monthly => self::monthly($columns, $in['monthDay'] ?? null),
            ScheduleKind::EveryHours => [...$columns, 'every_hours' => $in['everyHours'] ?? throw new DoseFieldProblem('everyHours', 'hours_missing')],
            ScheduleKind::AsNeeded => self::asNeeded($columns, $in, $unit),
            default => $columns,
        };
    }

    /**
     * @param  array<string, mixed>  $columns
     * @return array<string, mixed>
     */
    private static function everyDays(array $columns, ?int $step): array
    {
        $step ?? throw new DoseFieldProblem('stepDays', 'step_missing');
        $days = $columns['duration_days'];

        return [...$columns, 'step_days' => $step, 'times_total' => is_int($days) ? intdiv($days + $step - 1, $step) : null];
    }

    /**
     * @param  array<string, mixed>  $columns
     * @param  list<int>|null  $weekDays
     * @return array<string, mixed>
     */
    private static function weekly(array $columns, ?array $weekDays): array
    {
        if ($weekDays === null || $weekDays === []) {
            throw new DoseFieldProblem('weekDays', 'week_days_missing');
        }
        $weekDays = array_values(array_unique($weekDays));
        sort($weekDays);
        $days = $columns['duration_days'];
        if (is_int($days) && $days % 7 !== 0) {
            throw new DoseFieldProblem('days', 'whole_weeks');
        }

        return [...$columns, 'week_days' => $weekDays, 'times_total' => is_int($days) ? count($weekDays) * intdiv($days, 7) : null];
    }

    /**
     * @param  array<string, mixed>  $columns
     * @return array<string, mixed>
     */
    private static function monthly(array $columns, ?int $day): array
    {
        $day ?? throw new DoseFieldProblem('monthDay', 'month_day_missing');
        $days = $columns['duration_days'];
        if (is_int($days) && $days % 30 !== 0) {
            throw new DoseFieldProblem('days', 'whole_months');
        }

        return [...$columns, 'month_day' => $day, 'times_total' => is_int($days) ? intdiv($days, 30) : null];
    }

    /**
     * @param  array<string, mixed>  $columns
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private static function asNeeded(array $columns, array $in, DoseUnit $unit): array
    {
        $most = self::amount($in['maxPerDay'] ?? '0', $unit, 'maxPerDay');
        if ($most === 0) {
            throw new DoseFieldProblem('maxPerDay', 'most_missing');
        }
        if ($most < (int) DoseAmount::tenths((string) $columns['dose_amount'])) {
            throw new DoseFieldProblem('maxPerDay', 'most_too_small');
        }

        return [...$columns, 'max_per_day' => DoseAmount::text($most), 'every_hours' => $in['everyHours'] ?? null];
    }

    /** Tenths. Halves where the unit has them, tenths for ml, else whole ones; and the plain top against typing errors. */
    private static function amount(mixed $text, DoseUnit $unit, string $field): int
    {
        try {
            $tenths = DoseAmount::tenths(is_int($text) ? $text : (string) $text) ?? 0;
        } catch (InvalidArgumentException) {
            throw new DoseFieldProblem($field, 'amount_unreadable');
        }
        $step = match (true) {
            $unit === DoseUnit::Ml => 1,
            $unit->hasHalves() => 5,
            default => 10,
        };
        if ($tenths % $step !== 0) {
            throw new DoseFieldProblem($field, $step === 5 ? 'only_halves' : 'only_whole');
        }
        if ($tenths > match ($unit) {
            DoseUnit::Ml => 50_000,
            DoseUnit::Unit => 9_990,
            default => 995
        }) {
            throw new DoseFieldProblem($field, 'amount_too_big');
        }

        return $tenths;
    }
}
