<?php

declare(strict_types=1);

namespace App\Core\Files\Scan;

/** The answer about one file. There is no third one: whoever cannot say throws ScannerUnavailable. */
final readonly class Verdict
{
    private function __construct(public bool $isClean, public ?string $found) {}

    public static function clean(): self
    {
        return new self(true, null);
    }

    /** @param  string  $found  the name the scanner gives it; for the office and the log, never for the person */
    public static function refused(string $found): self
    {
        return new self(false, $found);
    }
}
