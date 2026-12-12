<?php

declare(strict_types=1);

namespace App\Core\Sample;

use RuntimeException;

/** SampleMode said no. `reason` is a stable code a module can send as the problem `code` (spec/05 1.4). */
final class SampleModeRefusal extends RuntimeException
{
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function modeOff(string $what): self
    {
        return new self('sample_mode_off', "{$what} is allowed only while the setting system.sample_mode is on.");
    }

    public static function realBmdc(): self
    {
        return new self('sample_bmdc_required', 'A sample doctor, or a doctor added while sample mode is on, needs a BMDC number starting with '
            .SampleMode::BMDC_PREFIX.'.');
    }

    public static function commands(string $why): self
    {
        return new self('sample_commands_refused', "Sample commands refused: {$why}");
    }
}
