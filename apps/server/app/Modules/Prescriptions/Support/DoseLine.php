<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Prescriptions\Enums\DoseUnit;
use App\Modules\Prescriptions\Enums\ScheduleKind;
use App\Modules\Prescriptions\Models\PrescriptionItem;

/**
 * How one medicine is taken, as fields: from a line of a draft, or from the signed words. Amounts are tenths (DoseAmount).
 * The database holds which kind has which fields; this only carries them to DosePlan.
 */
final readonly class DoseLine
{
    /** @param  list<int>|null  $weekDays  1 = Monday to 7 = Sunday, in this order */
    public function __construct(
        public ScheduleKind $kind,
        public DoseUnit $unit,
        public ?int $morning = null,
        public ?int $noon = null,
        public ?int $night = null,
        public ?int $amount = null,
        public ?int $maxPerDay = null,
        public ?int $everyHours = null,
        public ?int $stepDays = null,
        public ?array $weekDays = null,
        public ?int $monthDay = null,
        public ?string $food = null,
        public ?int $foodMinutes = null,
        public ?int $days = null,
        public bool $untilNextVisit = false,
        public ?int $times = null,
    ) {}

    public static function of(PrescriptionItem $item): self
    {
        return self::fromFields([
            'kind' => $item->schedule_kind, 'unit' => $item->dose_unit,
            'morning' => $item->dose_morning, 'noon' => $item->dose_noon, 'night' => $item->dose_night,
            'amount' => $item->dose_amount, 'max_per_day' => $item->max_per_day, 'every_hours' => $item->every_hours,
            'step_days' => $item->step_days, 'week_days' => $item->week_days, 'month_day' => $item->month_day,
            'food' => $item->timing_kind, 'food_minutes' => $item->timing_minutes, 'days' => $item->duration_days,
            'until_next_visit' => $item->until_next_visit, 'times' => $item->times_total,
        ]);
    }

    /**
     * @param  array{kind: string, unit: string, morning?: string|null, noon?: string|null, night?: string|null, amount?: string|null,
     *     max_per_day?: string|null, every_hours?: int|null, step_days?: int|null, week_days?: list<int>|null, month_day?: int|null,
     *     food?: string|null, food_minutes?: int|null, days?: int|null, until_next_visit?: bool, times?: int|null}  $fields
     */
    public static function fromFields(array $fields): self
    {
        $weekDays = $fields['week_days'] ?? null;
        if ($weekDays !== null) {
            sort($weekDays);
        }

        return new self(
            ScheduleKind::from($fields['kind']),
            DoseUnit::from($fields['unit']),
            DoseAmount::tenths($fields['morning'] ?? null),
            DoseAmount::tenths($fields['noon'] ?? null),
            DoseAmount::tenths($fields['night'] ?? null),
            DoseAmount::tenths($fields['amount'] ?? null),
            DoseAmount::tenths($fields['max_per_day'] ?? null),
            $fields['every_hours'] ?? null,
            $fields['step_days'] ?? null,
            $weekDays,
            $fields['month_day'] ?? null,
            $fields['food'] ?? null,
            $fields['food_minutes'] ?? null,
            $fields['days'] ?? null,
            $fields['until_next_visit'] ?? false,
            $fields['times'] ?? null,
        );
    }

    /**
     * The same fields again, amounts as text: this is what the signed words carry.
     *
     * @return array{kind: string, unit: string, morning: string|null, noon: string|null, night: string|null, amount: string|null,
     *     max_per_day: string|null, every_hours: int|null, step_days: int|null, week_days: list<int>|null, month_day: int|null,
     *     food: string|null, food_minutes: int|null, days: int|null, until_next_visit: bool, times: int|null}
     */
    public function fields(): array
    {
        $text = static fn (?int $tenths): ?string => $tenths === null ? null : DoseAmount::text($tenths);

        return [
            'kind' => $this->kind->value, 'unit' => $this->unit->value,
            'morning' => $text($this->morning), 'noon' => $text($this->noon), 'night' => $text($this->night),
            'amount' => $text($this->amount), 'max_per_day' => $text($this->maxPerDay), 'every_hours' => $this->everyHours,
            'step_days' => $this->stepDays, 'week_days' => $this->weekDays, 'month_day' => $this->monthDay,
            'food' => $this->food, 'food_minutes' => $this->foodMinutes, 'days' => $this->days,
            'until_next_visit' => $this->untilNextVisit, 'times' => $this->times,
        ];
    }
}
