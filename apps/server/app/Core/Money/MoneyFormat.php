<?php

declare(strict_types=1);

namespace App\Core\Money;

use App\Core\Time\DigitStyle;

/**
 * Shows money the one way the product shows it (BR-11, spec/06): "1,250৳", the amount then the
 * taka sign with no space (Joy, 6 Dec). "BDT 1,250" is only for prose and export column headers.
 * The caller passes the digit style it read from the `lang.digits` setting and the grouping it read from
 * `lang.number_grouping` (default lakh, "12,50,000৳", Joy 12 Dec 2026 decision J1).
 */
final class MoneyFormat
{
    public const string TAKA_SIGN = '৳';

    /** "12,50,000৳" (or "১২,৫০,০০০৳" in Bangla digits, "1,250,000৳" with international grouping). */
    public static function short(
        Money $money,
        DigitStyle $digits = DigitStyle::Latin,
        NumberGrouping $grouping = NumberGrouping::Lakh,
    ): string {
        return $digits->apply($grouping->apply((string) $money->taka)).self::TAKA_SIGN;
    }

    /** "BDT 1,250", for prose and export headers only. */
    public static function prose(
        Money $money,
        DigitStyle $digits = DigitStyle::Latin,
        NumberGrouping $grouping = NumberGrouping::Lakh,
    ): string {
        // Grouping works on the digit string: number_format() would pass through a float and lose taka above 2^53.
        return 'BDT '.$digits->apply($grouping->apply((string) $money->taka));
    }
}
