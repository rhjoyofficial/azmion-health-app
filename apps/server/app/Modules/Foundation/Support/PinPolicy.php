<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

/**
 * What a PIN must be (plan-WP-07 decision 10, spec/03 5.1 and 6.3): exactly 6 digits, and not easy to guess. The
 * same PIN is the patient second step, the staff PIN second step and the app lock PIN (G1, G2, CR-03).
 *
 * Refused as too easy: one digit repeated (111111), an ascending or descending run (123456, 987654), and the 20
 * most common 6-digit PINs below.
 */
final class PinPolicy
{
    public const int LENGTH = 6;

    /** The PIN is not exactly 6 Latin digits (the form turns Bangla digits into Latin before this check). */
    public const string FORMAT = 'pin_format';

    /** The PIN is 6 digits but easy to guess. */
    public const string TOO_EASY = 'pin_too_easy';

    /**
     * The 20 most common 6-digit PINs, merged from the top-10 tables of the English (RockYou) and Chinese
     * (Dodonew, CSDN) 6-digit PIN lists in D. Wang, Q. Gu, X. Huang, P. Wang, "Understanding Human-Chosen PINs:
     * Characteristics, Distribution and Security", ACM AsiaCCS 2017, filled up with the next most frequent entries
     * of the same tables. Repeats and runs are refused by their own rules as well.
     */
    public const array COMMON = [
        '123456', '654321', '111111', '000000', '123123', '666666', '121212', '112233', '789456', '159753',
        '888888', '520520', '147258', '123321', '222222', '131313', '777777', '696969', '456789', '102030',
    ];

    /** Null when the PIN may be used, else FORMAT or TOO_EASY. */
    public static function problem(string $pin): ?string
    {
        if (preg_match('/^[0-9]{6}$/D', $pin) !== 1) {
            return self::FORMAT;
        }

        return self::isRepeated($pin) || self::isRun($pin) || in_array($pin, self::COMMON, true)
            ? self::TOO_EASY
            : null;
    }

    public static function accepts(string $pin): bool
    {
        return self::problem($pin) === null;
    }

    private static function isRepeated(string $pin): bool
    {
        return count(array_unique(str_split($pin))) === 1;
    }

    /** Every next digit one up (012345 ... 456789) or one down (987654 ... 543210); no wrap past 9 or 0. */
    private static function isRun(string $pin): bool
    {
        $digits = array_map('intval', str_split($pin));
        $up = true;
        $down = true;
        for ($i = 1; $i < self::LENGTH; $i++) {
            $up = $up && $digits[$i] === $digits[$i - 1] + 1;
            $down = $down && $digits[$i] === $digits[$i - 1] - 1;
        }

        return $up || $down;
    }
}
