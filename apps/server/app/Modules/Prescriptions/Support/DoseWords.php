<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Prescriptions\Enums\DoseUnit;

/**
 * The parts of DosePlan's sentence in one language, from lang/json/rx_dose. A half is a word ("half a tablet"), never "0.5" or a sign
 * (ISMP 2024); only ml has a digit behind the point. Both languages stand on every paper, so the locale is given and never read.
 */
final readonly class DoseWords
{
    public function __construct(private string $locale) {}

    /** @param  array<string, string>  $values */
    public function get(string $key, array $values = []): string
    {
        return RxText::in($this->locale, "rx_dose.{$key}", $values);
    }

    public function count(string $what, int $n): string
    {
        return $this->get($n === 1 ? "{$what}.one" : "{$what}.many", ['n' => (string) $n]);
    }

    /** "1 tablet", "half a tablet", "1 and a half tablets", "2.5 ml". */
    public function amount(int $tenths, DoseUnit $unit): string
    {
        if (! $unit->hasHalves() || $tenths % 10 === 0) {
            return $this->get("unit.{$unit->value}.".($tenths === 10 ? 'one' : 'many'), ['n' => DoseAmount::text($tenths)]);
        }

        return $this->get("unit.{$unit->value}.".($tenths < 10 ? 'half' : 'and_half'), ['half' => $this->halves($tenths)]);
    }

    /** The bare number of the marks: "1", "half", "1 and a half". */
    public function number(int $tenths, DoseUnit $unit): string
    {
        return $unit->hasHalves() && $tenths % 10 !== 0 ? $this->halves($tenths) : DoseAmount::text($tenths);
    }

    /** "1 tablet in the morning, 1 tablet at night"; a time without a dose is not named. */
    public function marks(DoseLine $line): string
    {
        $parts = [];
        foreach (['morning' => $line->morning, 'noon' => $line->noon, 'night' => $line->night] as $time => $tenths) {
            if ((int) $tenths > 0) {
                $parts[] = $this->get("time.{$time}", ['dose' => $this->amount((int) $tenths, $line->unit)]);
            }
        }

        return implode(', ', $parts);
    }

    /** @param  list<int>  $days */
    public function weekDays(array $days): string
    {
        $names = array_map(fn (int $day): string => $this->get("day.{$day}"), $days);
        $last = array_pop($names);

        return $names === [] ? (string) $last : $this->get('and', ['first' => implode(', ', $names), 'last' => (string) $last]);
    }

    /** "2nd", "5th"; the Bangla sentence takes the bare number. */
    public function ordinal(int $n): string
    {
        if ($this->locale !== 'en') {
            return (string) $n;
        }
        $ending = in_array($n % 100, [11, 12, 13], true) ? 'th' : ['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th';

        return $n.$ending;
    }

    /** "at least 6 hours between two", only for "when needed". */
    public function between(DoseLine $line): ?string
    {
        return $line->maxPerDay === null || $line->everyHours === null ? null
            : $this->get('between', ['hours' => $this->count('hours', $line->everyHours)]);
    }

    public function food(DoseLine $line): ?string
    {
        return match (true) {
            $line->food === null => null,
            $line->foodMinutes === null => $this->get("food.{$line->food}"),
            default => $this->get("food.{$line->food}_minutes", ['minutes' => $this->count('minutes', $line->foodMinutes)]),
        };
    }

    /** The number of times stands in the sentence, never "28 days" for a weekly medicine. */
    public function howLong(DoseLine $line): ?string
    {
        if ($line->untilNextVisit) {
            return $this->get('until_next_visit');
        }
        if ($line->times === null) {
            return $line->days === null ? null : $this->get('for_days', ['days' => $this->count('days', $line->days)]);
        }
        // Two doses on one day are one day of taking, so "times" would be read as half the course.
        $doses = count(array_filter([$line->morning, $line->noon, $line->night], static fn (?int $tenths): bool => (int) $tenths > 0));
        $times = $this->count($doses === 1 ? 'times' : 'taking_days', $line->times);

        return match (true) {
            $line->monthDay !== null => $times,
            $line->weekDays !== null => $this->get('times_in', ['times' => $times, 'span' => $this->count('weeks', intdiv((int) $line->days, 7))]),
            default => $this->get('times_in', ['times' => $times, 'span' => $this->count('days', (int) $line->days)]),
        };
    }

    private function halves(int $tenths): string
    {
        $whole = intdiv($tenths, 10);

        return $this->get(match ($whole) {
            0 => 'half.0',
            1 => 'half.1',
            2 => 'half.2',
            default => 'half.more',
        }, ['n' => (string) $whole]);
    }
}
