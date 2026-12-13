<?php

declare(strict_types=1);

namespace App\Core\Money;

use App\Core\Time\DigitStyle;

/**
 * Shows money the one way the product shows it (BR-11, spec/06): "1,250৳", the amount then the
 * taka sign with no space (Joy, 6 Dec). "BDT 1,250" is only for prose and export column headers.
 * The caller passes the digit style it read from the `lang.digits` setting.
 *
 * Grouping is international, in threes (1,250,000): the spec does not name a grouping rule.
 */
final class MoneyFormat
{
    public const string TAKA_SIGN = '৳';

    /** "1,250৳" (or "১,২৫০৳" in Bangla digits). */
    public static function short(Money $money, DigitStyle $digits = DigitStyle::Latin): string
    {
        return $digits->apply(self::grouped($money->taka)).self::TAKA_SIGN;
    }

    /** "BDT 1,250", for prose and export headers only. */
    public static function prose(Money $money, DigitStyle $digits = DigitStyle::Latin): string
    {
        return 'BDT '.$digits->apply(self::grouped($money->taka));
    }

    /**
     * Groups digits in threes as a string. number_format() is not used: it converts to a binary fraction type,
     * which loses whole taka above 2^53.
     */
    private static function grouped(int $taka): string
    {
        return strrev(implode(',', str_split(strrev((string) $taka), 3)));
    }
}
