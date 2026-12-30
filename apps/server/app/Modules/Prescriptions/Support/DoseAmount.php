<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use InvalidArgumentException;

/** An amount of a medicine in whole tenths, never a floating point number: "2.5" is 25. */
final class DoseAmount
{
    /** @throws InvalidArgumentException not a number with at most one digit behind the point */
    public static function tenths(string|int|null $amount): ?int
    {
        if ($amount === null) {
            return null;
        }
        if (preg_match('/\A(\d{1,4})(?:\.(\d))?\z/', (string) $amount, $found) !== 1) {
            throw new InvalidArgumentException('An amount is a number with at most one digit behind the point.');
        }

        return (int) $found[1] * 10 + (int) ($found[2] ?? 0);
    }

    /** "2.5" or "2": a zero behind the point is read as ten times as much (ISMP), so it is never written. */
    public static function text(int $tenths): string
    {
        $whole = intdiv($tenths, 10);

        return $tenths % 10 === 0 ? (string) $whole : $whole.'.'.($tenths % 10);
    }
}
