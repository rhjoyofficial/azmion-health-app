<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\DigitStyle;

/**
 * A BMDC registration number as typed (plan-WP-11 decision 8): trimmed, in upper case, 3 to 20 letters, digits and
 * dashes. Digits typed in Bangla are kept as Latin ones (R10 (d)). No other rule on its form: the check against the BMDC register is a person's work. A form never says that a
 * number is taken; the reviewer sees the clash.
 */
final readonly class BmdcNumber
{
    private function __construct(public string $value) {}

    /** Null when it is not a number we can keep. */
    public static function tryFrom(string $typed): ?self
    {
        $value = strtoupper(DigitStyle::Latin->apply(trim($typed)));

        return preg_match('/\A[A-Z0-9-]{3,20}\z/', $value) === 1 && self::fold($value) !== '' ? new self($value) : null;
    }

    /** Why tryFrom() took nothing: `bmdc_has_space` when it is a number but for the spaces in it, else `bmdc_not_valid`. */
    public static function whyNot(string $typed): string
    {
        $closed = (string) preg_replace('/\s+/u', '', trim($typed));

        return $closed !== trim($typed) && self::tryFrom($closed) !== null ? 'bmdc_has_space' : 'bmdc_not_valid';
    }

    /** The number as `doctors.bmdc_number_key` and the staff reader compare it: letters and digits only. */
    public function key(): string
    {
        return self::fold($this->value);
    }

    private static function fold(string $value): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', $value);
    }
}
