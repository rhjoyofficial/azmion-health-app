<?php

declare(strict_types=1);

namespace App\Core\Files\Scan;

/** The answer about one file. There is no other one: whoever cannot say throws ScannerUnavailable. */
final readonly class Verdict
{
    public bool $isClean;

    private function __construct(public ScanState $state, public ?string $found)
    {
        $this->isClean = $state === ScanState::Clean;
    }

    public static function clean(): self
    {
        return new self(ScanState::Clean, null);
    }

    /** @param  string  $found  the name the scanner gives it; for the office and the log, never for the person */
    public static function refused(string $found): self
    {
        return new self(ScanState::Refused, $found);
    }

    /**
     * Not read to the end.
     *
     * @param  string  $limit  the name of the limit
     */
    public static function unchecked(string $limit): self
    {
        return new self(ScanState::Unchecked, $limit);
    }
}
