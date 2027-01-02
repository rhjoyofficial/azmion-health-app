<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

/**
 * How loud a finding is (plan-WP-17 decision 18). A new kind of Serious needs the medical lead: doctors click away what shouts too often.
 */
enum Level: string
{
    /** Cannot be signed. */
    case Stop = 'stop';
    /** The line opens, a reason of the doctor is needed. */
    case Serious = 'serious';
    /** One tick: "I have read this". */
    case Tick = 'tick';
    /** One line, no tap. */
    case Quiet = 'quiet';

    /** `prescription_warnings.severity`. A stop is never stored: it is never signed. */
    public function severity(): ?string
    {
        return match ($this) {
            self::Stop => null,
            self::Serious => 'serious',
            self::Tick => 'warning',
            self::Quiet => 'info',
        };
    }

    public function needsAnswer(): bool
    {
        return $this === self::Serious || $this === self::Tick;
    }
}
