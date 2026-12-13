<?php

declare(strict_types=1);

namespace App\Core\Time;

use Carbon\CarbonInterface;

/**
 * Shows a stored (UTC) moment the way every screen and document shows it (BR-12): in Dhaka time,
 * date DD/MM/YYYY, time on a 12-hour clock with "am"/"pm" in English letters, digits by the
 * `lang.digits` setting the caller passes in.
 */
final class DateFormat
{
    public const string DATE = 'd/m/Y';

    public const string TIME = 'g:i a';

    /** "15/01/2027" */
    public static function date(CarbonInterface $moment, DigitStyle $digits = DigitStyle::Latin): string
    {
        return self::format($moment, self::DATE, $digits);
    }

    /** "8:05 pm" */
    public static function time(CarbonInterface $moment, DigitStyle $digits = DigitStyle::Latin): string
    {
        return self::format($moment, self::TIME, $digits);
    }

    /** "15/01/2027 8:05 pm" */
    public static function dateTime(CarbonInterface $moment, DigitStyle $digits = DigitStyle::Latin): string
    {
        return self::format($moment, self::DATE.' '.self::TIME, $digits);
    }

    private static function format(CarbonInterface $moment, string $pattern, DigitStyle $digits): string
    {
        // format() follows PHP date letters, so "am"/"pm" stay English whatever the app locale is.
        return $digits->apply(DhakaTime::toDhaka($moment)->format($pattern));
    }
}
