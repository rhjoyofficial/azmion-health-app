<?php

declare(strict_types=1);

namespace App\Core\Money;

/**
 * How long numbers are grouped on screens (setting `lang.number_grouping`, Joy 12 Dec 2026 decision J1).
 * Lakh is the default: Bangladeshi patients, banks and accountants read "12,50,000". International
 * ("1,250,000") stays available by setting. Exports never group: they write plain integers.
 * The values match the setting values, so NumberGrouping::from($setting) works.
 */
enum NumberGrouping: string
{
    case Lakh = 'lakh';
    case International = 'international';

    /** Groups a string of digits; no sign, no decimals (money is whole, non-negative taka). */
    public function apply(string $digits): string
    {
        if (strlen($digits) <= 3) {
            return $digits;
        }

        return match ($this) {
            self::International => strrev(implode(',', str_split(strrev($digits), 3))),
            // Last three digits, then pairs: 1234567 -> 12,34,567.
            self::Lakh => strrev(implode(',', str_split(strrev(substr($digits, 0, -3)), 2))).','.substr($digits, -3),
        };
    }
}
