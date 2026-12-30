<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Prescriptions\Enums\ScheduleKind;
use App\Modules\Prescriptions\Support\Words\PatientWords;

/**
 * What "Today" says about each medicine of a signed prescription (plan-WP-17 decisions 36 and 37), in the order of the words. A medicine
 * "until the next visit" never ends in silence: after its last day the line stays, with the words that say to ask the doctor.
 */
final readonly class TodayLines
{
    public function __construct(private CourseDays $days, private DosePlan $plan) {}

    /**
     * @param  string|null  $firstDay  as the patient said it
     * @return list<array{index: int, state: 'on'|'not_today'|'later'|'when_needed'|'over'|'visit_due', begins: string|null, last: string|null, next: string|null}>
     */
    public function of(PatientWords $words, ?string $firstDay, string $today): array
    {
        $visit = $this->days->visitOn($words);
        $lines = [];
        foreach ($this->days->of($words, $firstDay) as $index => $days) {
            $dose = $words->lines[$index]->dose;
            [$begins, $last] = [$days->begins, $days->last];
            $isOver = $last !== null && $last < $today;
            $state = match (true) {
                $begins === null || $begins > $today => 'later',
                $dose->untilNextVisit && ($last === null || $isOver) => 'visit_due',
                $isOver => 'over',
                $dose->kind === ScheduleKind::AsNeeded => 'when_needed',
                $this->plan->isOn($dose, $begins, $today, $visit) => 'on',
                default => 'not_today',
            };
            $lines[] = [
                'index' => $index, 'state' => $state, 'begins' => $begins, 'last' => $last,
                'next' => $state === 'not_today' && $begins !== null ? $this->plan->nextAfter($dose, $begins, $today, $visit) : null,
            ];
        }

        return $lines;
    }
}
