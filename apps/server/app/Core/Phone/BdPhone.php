<?php

declare(strict_types=1);

namespace App\Core\Phone;

use App\Core\Auth\Defaults\MaskedPhoneName;
use App\Core\Time\DigitStyle;

/**
 * A Bangladesh mobile number (plan-WP-07 decision 4, plan-WP-03 decision 9): the one place that decides what a phone
 * number is, so the same person always gives the same blind index (`BlindIndex::of(BlindIndex::PHONE, $e164)`).
 *
 *   BdPhone::parse('০১৭১২-৩৪৫৬৭৮')   '+8801712345678'  (InvalidPhone for anything else)
 *   BdPhone::tryParse('012...')       null
 *   BdPhone::mask('+8801712345678')   '*******678'      (spec/03 8.6: last 3 digits only)
 *
 * Accepted: `01XXXXXXXXX`, `8801XXXXXXXXX`, `+8801XXXXXXXXX`, with spaces or dashes anywhere and Bangla digits,
 * operator prefix 013 to 019. Not accepted: `00880`, landlines, any other country.
 */
final class BdPhone
{
    private const string MOBILE = '/^(?:\+?880|0)(1[3-9]\d{8})$/';

    /** @throws InvalidPhone */
    public static function parse(string $typed): string
    {
        return self::tryParse($typed) ?? throw new InvalidPhone;
    }

    public static function tryParse(string $typed): ?string
    {
        // Spaces (also no-break) and dashes are typing aids; every other character must be part of the number.
        $plain = preg_replace('/[\s\x{00A0}\-]+/u', '', DigitStyle::Latin->apply($typed));
        if (! is_string($plain) || preg_match(self::MOBILE, $plain, $match) !== 1) {
            return null;
        }

        return '+880'.$match[1];
    }

    /** Does a free text hold a mobile number? With one space or dash between its digits at most, in Bangla or Latin digits. */
    public static function isIn(string $words): bool
    {
        return preg_match('/(?<!\d)(?:\+?88[\s\x{00A0}\-]?)?0[\s\x{00A0}\-]?1[\s\x{00A0}\-]?[3-9](?:[\s\x{00A0}\-]?\d){8}(?!\d)/u', DigitStyle::Latin->apply($words)) === 1;
    }

    /** `+8801712345678` -> `*******678`: the one display format, owned by the Core default display name. */
    public static function mask(string $e164): string
    {
        return MaskedPhoneName::mask($e164);
    }
}
