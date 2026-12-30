<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Time\DigitStyle;
use App\Modules\Prescriptions\Enums\ScheduleKind;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The one place that turns the fields of a line into words, pictures, the days of taking and the pattern of the reminder (plan-WP-17
 * decisions 5, 6 and 37). Paper, page and phone ask it and nothing else, so they cannot differ.
 *
 * Days are Dhaka dates ("2027-01-15"). `$begins` is the first day of the line: of a line that stands alone the day the patient named,
 * of a line that continues another the day after the last day of that one (followsOn()). The same sums stand in the database for the
 * reminders (medication_reminder_rings_on, medication_reminder_last_day).
 */
final class DosePlan
{
    /** Hours that ring at the same times every day. */
    private const array HOURS_OF_A_DAY = [1, 2, 3, 4, 6, 8, 12, 24];

    /** Hours that are whole days: a step of 2 or 3 days. */
    private const array HOURS_OF_SEVERAL_DAYS = [48, 72];

    /** Longest course that is counted day by day: ten years of a monthly medicine ends the loop, not the server. */
    private const int MAX_DAYS = 3700;

    /** The whole sentence of a line, in one language. */
    public function sentence(DoseLine $line, string $locale, DigitStyle $digits = DigitStyle::Latin, bool $continues = false): string
    {
        $words = new DoseWords($locale);
        $core = match ($line->kind) {
            ScheduleKind::Marks => $this->marks($line, $locale).'. '.$words->marks($line),
            ScheduleKind::EveryDays => $words->get('kind.every_days', ['step' => $words->ordinal((int) $line->stepDays), 'dose' => $words->marks($line)]),
            ScheduleKind::Weekly => $words->get('kind.weekly', ['days' => $words->weekDays($line->weekDays ?? []), 'dose' => $words->marks($line)]),
            ScheduleKind::Monthly => $words->get('kind.monthly', ['day' => $words->ordinal((int) $line->monthDay), 'dose' => $words->marks($line)]),
            ScheduleKind::EveryHours => $words->get('kind.every_hours', [
                'hours' => $words->count('hours', (int) $line->everyHours), 'dose' => $words->amount((int) $line->amount, $line->unit),
            ]),
            ScheduleKind::AsNeeded => $words->get('kind.as_needed', [
                'dose' => $words->amount((int) $line->amount, $line->unit), 'most' => $words->amount((int) $line->maxPerDay, $line->unit),
            ]),
            ScheduleKind::Once => $words->get('kind.once', ['dose' => $words->amount((int) $line->amount, $line->unit)]),
        };
        $parts = array_filter([$core, $words->between($line), $words->food($line), $words->howLong($line)], static fn (?string $part): bool => $part !== null);
        $sentence = implode(', ', $parts);

        return $digits->apply($continues ? $words->get('then', ['sentence' => $sentence]) : $sentence);
    }

    /** "1+0+1", as every pharmacy in Bangladesh reads it; a half is a word. Only for a medicine of every day. */
    public function marks(DoseLine $line, string $locale, DigitStyle $digits = DigitStyle::Latin): ?string
    {
        if ($line->kind !== ScheduleKind::Marks) {
            return null;
        }
        $words = new DoseWords($locale);

        return $digits->apply(implode('+', array_map(
            static fn (?int $tenths): string => $words->number((int) $tenths, $line->unit),
            [$line->morning, $line->noon, $line->night],
        )));
    }

    /**
     * The row of pictures, in order. It says what is drawn and never how: amounts are text ("0.5"), and the page writes a half in words.
     *
     * @return list<array{picture: string, amount?: string, step?: int, days?: list<int>, day?: int, hours?: int, minutes?: int, when?: string}>
     */
    public function pictures(DoseLine $line): array
    {
        $row = match ($line->kind) {
            ScheduleKind::Marks => [],
            ScheduleKind::EveryDays => [['picture' => 'day_strip', 'step' => (int) $line->stepDays]],
            ScheduleKind::Weekly => [['picture' => 'week', 'days' => $line->weekDays ?? []]],
            ScheduleKind::Monthly => [['picture' => 'calendar_sheet', 'day' => (int) $line->monthDay]],
            ScheduleKind::EveryHours => [['picture' => 'clock_hours', 'hours' => (int) $line->everyHours]],
            ScheduleKind::AsNeeded => [['picture' => 'word_as_needed']],
            ScheduleKind::Once => [['picture' => 'word_once']],
        };
        if ($line->kind->hasMarks()) {
            foreach (['sunrise' => $line->morning, 'sun' => $line->noon, 'moon' => $line->night] as $picture => $tenths) {
                $row[] = ['picture' => $picture, 'amount' => DoseAmount::text((int) $tenths)];
            }
        } else {
            $row[] = ['picture' => 'amount', 'amount' => DoseAmount::text((int) $line->amount)];
        }
        if ($line->kind === ScheduleKind::AsNeeded) {
            $row[] = ['picture' => 'at_most', 'amount' => DoseAmount::text((int) $line->maxPerDay)];
        }
        if (in_array($line->food, ['before_food', 'after_food', 'with_food'], true)) {
            $row[] = ['picture' => 'plate', 'when' => $line->food];
        }
        if ($line->foodMinutes !== null) {
            $row[] = ['picture' => 'clock_minutes', 'minutes' => $line->foodMinutes];
        }

        return $row;
    }

    /** Is the medicine taken on this day? "When needed" has no days; a line until the next visit runs to `$visitOn`. */
    public function isOn(DoseLine $line, string $begins, string $day, ?string $visitOn = null): bool
    {
        $last = $this->lastDay($line, $begins, $visitOn);
        if ($last === null || $day < $begins || $day > $last) {
            return false;
        }

        return $this->fitsPattern($line, $begins, $day);
    }

    /** The next day of taking after this one, or null when the course is over: "Not today. Next: Thursday". */
    public function nextAfter(DoseLine $line, string $begins, string $day, ?string $visitOn = null): ?string
    {
        $last = $this->lastDay($line, $begins, $visitOn);
        for ($next = max(self::plus($day, 1), $begins); $last !== null && $next <= $last; $next = self::plus($next, 1)) {
            if ($this->fitsPattern($line, $begins, $next)) {
                return $next;
            }
        }

        return null;
    }

    /**
     * Every day of taking, in order.
     *
     * @return list<string>
     */
    public function days(DoseLine $line, string $begins, ?string $visitOn = null): array
    {
        $last = $this->lastDay($line, $begins, $visitOn);
        $days = [];
        for ($day = $begins; $last !== null && $day <= $last; $day = self::plus($day, 1)) {
            if ($this->fitsPattern($line, $begins, $day)) {
                $days[] = $day;
            }
        }

        return $days;
    }

    /** The day of the last time. Null: nobody can know it ("when needed" without days, "until the next visit" without a date). */
    public function lastDay(DoseLine $line, string $begins, ?string $visitOn = null): ?string
    {
        if ($line->kind === ScheduleKind::Once) {
            return $begins;
        }
        if ($line->untilNextVisit) {
            return $visitOn !== null && $visitOn >= $begins ? $visitOn : null;
        }
        if ($line->times === null) {
            // The last day that fits the pattern, not the last day of the count: every 48 hours for 4 days ends on the third.
            return $line->days === null ? null : self::plus($begins, intdiv($line->days - 1, $this->step($line)) * $this->step($line));
        }
        if ($line->kind === ScheduleKind::EveryDays) {
            return self::plus($begins, ($line->times - 1) * $this->step($line));
        }
        $found = 0;
        for ($ahead = 0; $ahead <= self::MAX_DAYS; $ahead++) {
            $day = self::plus($begins, $ahead);
            if ($this->fitsPattern($line, $begins, $day) && ++$found === $line->times) {
                return $day;
            }
        }

        throw new InvalidArgumentException('A course is not longer than ten years.');
    }

    /** The first day of the line that continues this one: the day after its last. Null: this one has no end. */
    public function followsOn(DoseLine $line, string $begins): ?string
    {
        if ($line->days === null) {
            return null;
        }
        $last = in_array($line->kind, [ScheduleKind::Weekly, ScheduleKind::Monthly], true)
            ? $this->lastDay($line, $begins)
            : self::plus($begins, $line->days - 1);

        return $last === null ? null : self::plus($last, 1);
    }

    /**
     * What rings: the pattern of days for the reminder. Null: nothing rings, and the page says so.
     *
     * @return array{step_days: int, week_days: list<int>|null, month_day: int|null, minutes_before: int}|null
     */
    public function reminder(DoseLine $line): ?array
    {
        $rings = match ($line->kind) {
            ScheduleKind::AsNeeded, ScheduleKind::Once => false,
            ScheduleKind::EveryHours => in_array($line->everyHours, [...self::HOURS_OF_A_DAY, ...self::HOURS_OF_SEVERAL_DAYS], true),
            default => true,
        };

        return $rings ? [
            'step_days' => $this->step($line),
            'week_days' => $line->weekDays,
            'month_day' => $line->monthDay,
            'minutes_before' => $line->food === 'before_food' ? $line->foodMinutes ?? 0 : 0,
        ] : null;
    }

    /**
     * The times of one day ("08:00"), before "minutes before food" is taken off.
     *
     * @param  array{0: string, 1: string, 2: string}  $dayTimes  morning, noon, night
     * @param  string|null  $firstDose  of an "every N hours" medicine; without it the morning
     * @return list<string> empty for a medicine that nothing rings for
     */
    public function timesOfDay(DoseLine $line, array $dayTimes, ?string $firstDose = null): array
    {
        if ($line->kind->hasMarks()) {
            return array_values(array_filter($dayTimes, static fn (int $i): bool => [$line->morning, $line->noon, $line->night][$i] > 0, ARRAY_FILTER_USE_KEY));
        }
        if ($this->reminder($line) === null) {
            return [];
        }
        [$hour, $minute] = explode(':', $firstDose ?? $dayTimes[0]);
        $times = [];
        for ($ahead = 0; $ahead < 24; $ahead += min(24, (int) $line->everyHours)) {
            $times[] = sprintf('%02d:%s', ((int) $hour + $ahead) % 24, $minute);
        }
        sort($times);

        return $times;
    }

    /** What the pharmacy sells for the whole course, in tablets or capsules. Null: it cannot be counted. Halves are rounded up. */
    public function piecesToSell(DoseLine $line): ?int
    {
        if (! $line->unit->isCounted()) {
            return null;
        }
        $perDay = $line->kind->hasMarks()
            ? (int) $line->morning + (int) $line->noon + (int) $line->night
            : (int) $line->amount * match (true) {
                $line->kind === ScheduleKind::Once, in_array($line->everyHours, self::HOURS_OF_SEVERAL_DAYS, true) => 1,
                $line->kind === ScheduleKind::EveryHours && in_array($line->everyHours, self::HOURS_OF_A_DAY, true) => intdiv(24, (int) $line->everyHours),
                default => 0,
            };
        $days = match (true) {
            $line->kind === ScheduleKind::Once => 1,
            $line->times !== null => $line->times,
            $line->days !== null => intdiv($line->days - 1, $this->step($line)) + 1,
            default => 0,
        };
        $tenths = $perDay * $days;

        return $tenths === 0 ? null : intdiv($tenths + 9, 10);
    }

    private function step(DoseLine $line): int
    {
        return $line->stepDays ?? (in_array($line->everyHours, self::HOURS_OF_SEVERAL_DAYS, true) ? intdiv((int) $line->everyHours, 24) : 1);
    }

    private function fitsPattern(DoseLine $line, string $begins, string $day): bool
    {
        $date = self::date($day);

        return match ($line->kind) {
            ScheduleKind::AsNeeded => false,
            ScheduleKind::Weekly => in_array($date->dayOfWeekIso, $line->weekDays ?? [], true),
            ScheduleKind::Monthly => $date->day === $line->monthDay,
            default => (int) self::date($begins)->diffInDays($date) % $this->step($line) === 0,
        };
    }

    private static function plus(string $day, int $days): string
    {
        return self::date($day)->addDays($days)->format('Y-m-d');
    }

    /** A calendar day has no zone: counted in UTC, where every day has 24 hours. */
    private static function date(string $day): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $day, 'UTC') ?? throw new InvalidArgumentException("Not a date: {$day}");
    }
}
