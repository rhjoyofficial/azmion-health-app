<?php

declare(strict_types=1);

namespace App\Core\Notify;

/**
 * How many SMS a text is (plan-WP-15 decision 5), as the standard GSM 03.38 counts: a text of its alphabet has 160 letters in
 * one SMS, else 153 in each part, and the signs of EXTENDED count two. One letter outside the alphabet, so any Bangla
 * letter, and the whole text counts in UTF-16 units: 70, else 67 in each part; an emoji counts two. What counts two is
 * never cut in half: it moves to the next part.
 */
final class SmsLength
{
    /** The basic alphabet. */
    private const string BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    /** Sent as two letters each. */
    private const string EXTENDED = '^{}[]~\\|€';

    public static function parts(string $text): int
    {
        $letters = mb_str_split($text);
        $basic = array_flip(mb_str_split(self::BASIC));
        $extended = array_flip(mb_str_split(self::EXTENDED));

        $weights = [];
        foreach ($letters as $letter) {
            if (! isset($basic[$letter]) && ! isset($extended[$letter])) {
                return self::count(array_map(fn (string $one): int => mb_ord($one) > 0xFFFF ? 2 : 1, $letters), 70, 67);
            }
            $weights[] = isset($extended[$letter]) ? 2 : 1;
        }

        return self::count($weights, 160, 153);
    }

    /** @param  list<int>  $weights */
    private static function count(array $weights, int $alone, int $perPart): int
    {
        if (array_sum($weights) <= $alone) {
            return 1;
        }

        $parts = 1;
        $used = 0;
        foreach ($weights as $weight) {
            if ($used + $weight > $perPart) {
                $parts++;
                $used = 0;
            }
            $used += $weight;
        }

        return $parts;
    }
}
