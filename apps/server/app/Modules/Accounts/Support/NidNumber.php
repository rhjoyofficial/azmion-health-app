<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

/**
 * A Bangladesh national id number (plan-WP-08 decision 7): digits only after Bangla digits became Latin ones, 10 (smart
 * card), 13 or 17 long. Blanks and hyphens people type between the groups are taken off.
 */
final class NidNumber
{
    public const array LENGTHS = [10, 13, 17];

    private const array BANGLA = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];

    /** The digits of a typed number, or null when it is not a NID. */
    public static function tryParse(string $typed): ?string
    {
        $digits = (string) preg_replace('/[\s-]+/u', '', strtr($typed, self::BANGLA));

        return preg_match('/\A[0-9]+\z/', $digits) === 1 && in_array(strlen($digits), self::LENGTHS, true) ? $digits : null;
    }

    /** What a page shows until "show": stars and the last 4 digits; null when none is saved. */
    public static function mask(?string $digits): ?string
    {
        return $digits === null || $digits === '' ? null : str_repeat('*', max(0, strlen($digits) - 4)).substr($digits, -4);
    }
}
