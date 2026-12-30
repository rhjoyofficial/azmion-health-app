<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

/**
 * A number of `numeric(14,4)`, compared without a float: at a danger limit the last digit decides. It comes as text, from the form and from
 * the database, and is counted in steps of 0.0001.
 */
final readonly class ExactNumber
{
    private const string SHAPE = '/^(-?)(\d{1,10})(?:\.(\d{1,4}))?$/D';

    private function __construct(public string $text, private int $steps) {}

    /** Null: not a number, or one the column cannot hold as it is. It is never rounded. */
    public static function of(?string $text): ?self
    {
        if ($text === null || preg_match(self::SHAPE, $text, $part) !== 1) {
            return null;
        }
        $steps = (int) $part[2] * 10_000 + (int) str_pad($part[3] ?? '', 4, '0');

        return new self($text, $part[1] === '-' ? -$steps : $steps);
    }

    /** As a person writes it, without the empty zeros the column adds: 4.2500 is 4.25. */
    public static function plain(string $stored): string
    {
        return str_contains($stored, '.') ? rtrim(rtrim($stored, '0'), '.') : $stored;
    }

    /** Below the lower limit or above the upper one; a limit that is not given is none. On the limit is inside. */
    public function isOutside(?string $low, ?string $high): bool
    {
        [$from, $to] = [self::of($low), self::of($high)];

        return ($from !== null && $this->steps < $from->steps) || ($to !== null && $this->steps > $to->steps);
    }
}
