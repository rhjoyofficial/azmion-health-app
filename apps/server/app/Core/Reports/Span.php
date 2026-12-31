<?php

declare(strict_types=1);

namespace App\Core\Reports;

use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** The days a number speaks of: days of Dhaka, the first and the last one counted (plan-WP-24 decision 2). */
final readonly class Span
{
    private function __construct(public string $from, public string $to) {}

    public static function day(string $day): self
    {
        return self::days($day, $day);
    }

    /** @throws InvalidArgumentException not a day as YYYY-MM-DD, or an end before the beginning */
    public static function days(string $from, string $to): self
    {
        if (DhakaTime::dayStart($from)->greaterThan(DhakaTime::dayStart($to))) {
            throw new InvalidArgumentException("{$to} comes before {$from}");
        }

        return new self($from, $to);
    }

    /** @param  string  $month  YYYY-MM */
    public static function month(string $month): self
    {
        return self::days("{$month}-01", DhakaTime::date(DhakaTime::toDhaka(DhakaTime::dayStart("{$month}-01"))->endOfMonth()));
    }

    public function begins(): CarbonImmutable
    {
        return DhakaTime::dayStart($this->from);
    }

    /** The first moment that is no longer in it. */
    public function ends(): CarbonImmutable
    {
        return DhakaTime::dayEnd($this->to);
    }

    public function length(): int
    {
        return (int) $this->begins()->diffInDays($this->ends());
    }

    /** @return list<string> every day of it */
    public function each(): array
    {
        $days = [];
        for ($at = $this->begins(); $at->lessThan($this->ends()); $at = $at->addDay()) {
            $days[] = DhakaTime::date($at);
        }

        return $days;
    }

    /** @return list<string> every month it touches, as YYYY-MM */
    public function months(): array
    {
        return array_values(array_unique(array_map(static fn (string $day): string => substr($day, 0, 7), $this->each())));
    }

    /** Whoever sees sums only picks such days: two reports that differ by one day would tell what happened on it (decision 9). */
    public function isMonthsThatAreOver(CarbonImmutable $now): bool
    {
        return str_ends_with($this->from, '-01') && str_ends_with(DhakaTime::date($this->ends()), '-01') && $this->ends()->lessThanOrEqualTo($now);
    }
}
