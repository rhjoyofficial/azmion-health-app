<?php

declare(strict_types=1);

namespace App\Core\Time;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Times are stored in UTC and shown in Asia/Dhaka (spec/02, BR-12). This is the one place that
 * moves between the two. It never reads "now": callers pass the Clock's time.
 */
final class DhakaTime
{
    public const string ZONE = 'Asia/Dhaka';

    /** The same moment on a Dhaka wall clock, for display. */
    public static function toDhaka(CarbonInterface $moment): CarbonImmutable
    {
        return CarbonImmutable::instance($moment)->setTimezone(self::ZONE);
    }

    /**
     * A Dhaka wall-clock time typed by a person ("2027-01-15 08:30" or "2027-01-15 08:30:00")
     * as the UTC moment to store. Refuses anything else, including dates that do not exist.
     */
    public static function fromDhaka(string $wallClock): CarbonImmutable
    {
        foreach (['Y-m-d H:i', 'Y-m-d H:i:s'] as $format) {
            $parsed = self::parseExact($format, $wallClock);
            if ($parsed !== null) {
                return $parsed->utc();
            }
        }

        throw new InvalidArgumentException("Not a Dhaka wall-clock time (YYYY-MM-DD HH:MM): {$wallClock}");
    }

    /** The Dhaka calendar date ("2027-01-15") a moment falls on. */
    public static function date(CarbonInterface $moment): string
    {
        return self::toDhaka($moment)->format('Y-m-d');
    }

    /**
     * The UTC moment a Dhaka day starts (Dhaka 00:00). The day is a moment on it, or a Dhaka date
     * "YYYY-MM-DD".
     */
    public static function dayStart(CarbonInterface|string $day): CarbonImmutable
    {
        return self::dhakaMidnight($day)->utc();
    }

    /**
     * The UTC moment the NEXT Dhaka day starts. Exclusive: select a day with
     * `at >= dayStart(day) AND at < dayEnd(day)`, so no moment is counted on two days.
     */
    public static function dayEnd(CarbonInterface|string $day): CarbonImmutable
    {
        return self::dhakaMidnight($day)->addDay()->utc();
    }

    private static function dhakaMidnight(CarbonInterface|string $day): CarbonImmutable
    {
        if ($day instanceof CarbonInterface) {
            return self::toDhaka($day)->startOfDay();
        }

        // "!" sets every field not in the format to zero, so this is 00:00:00 Dhaka.
        return self::parseExact('!Y-m-d', $day)
            ?? throw new InvalidArgumentException("Not a date (YYYY-MM-DD): {$day}");
    }

    /** Parses in Dhaka time, or null. The round trip refuses rollovers such as 30 February. */
    private static function parseExact(string $format, string $value): ?CarbonImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone(self::ZONE));
        if ($parsed === false || $parsed->format(ltrim($format, '!')) !== $value) {
            return null;
        }

        return CarbonImmutable::instance($parsed);
    }
}
