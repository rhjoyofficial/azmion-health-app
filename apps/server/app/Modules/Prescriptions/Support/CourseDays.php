<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Settings\SettingsService;
use App\Modules\Prescriptions\Support\Words\PatientWords;
use Carbon\CarbonImmutable;

/**
 * On which days each medicine of a signed prescription begins and ends (plan-WP-17 decisions 5 and 37), for the paper's check page, the
 * patient's page and the reminders alike. The first day is the one the patient named; without it, the morning after the signature. A line
 * that continues another begins on the day after its last one.
 */
final readonly class CourseDays
{
    public function __construct(private DosePlan $plan, private SettingsService $settings) {}

    /** @return list<LineDays> one for each line of the words, in their order */
    public function of(PatientWords $words, ?string $firstDay = null): array
    {
        $first = $firstDay ?? self::plus($words->date, 1);
        $visit = $this->visitOn($words);
        $all = [];
        $begins = $first;
        $before = null;
        foreach ($words->lines as $line) {
            // Behind a line without an end nothing can begin; the writing does not allow it, and here it is not guessed at.
            $begins = ! $line->continues || $before === null ? $first : ($begins === null ? null : $this->plan->followsOn($before->dose, $begins));
            $all[] = new LineDays($begins, $begins === null ? null : $this->plan->lastDay($line->dose, $begins, $visit));
            $before = $line;
        }

        return $all;
    }

    /** The last day of the whole prescription. Null: nobody can know it, or there is no medicine. */
    public function end(PatientWords $words, ?string $firstDay = null): ?string
    {
        $last = array_map(static fn (LineDays $line): ?string => $line->last, $this->of($words, $firstDay));

        return $last === [] || in_array(null, $last, true) ? null : max($last);
    }

    /** Where "until the next visit" ends: at the visit, and at the latest after `reminders.medicine_max_days` (90). */
    public function visitOn(PatientWords $words): string
    {
        $latest = self::plus($words->date, $this->settings->int('reminders.medicine_max_days'));

        return $words->followUpOn === null ? $latest : min($words->followUpOn, $latest);
    }

    private static function plus(string $day, int $days): string
    {
        return CarbonImmutable::parse($day, 'UTC')->addDays($days)->toDateString();
    }
}
