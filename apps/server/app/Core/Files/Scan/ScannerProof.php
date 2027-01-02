<?php

declare(strict_types=1);

namespace App\Core\Files\Scan;

use App\Core\Time\Clock;

/**
 * Whether the scanner does what it is there for, asked and not believed: a container with other limits, or without AlertExceedsMax, would say
 * "clean" to a file it did not read to the end. One for each process, so a worker asks before its first file, then every ten minutes and when
 * there are new signatures; not for every file.
 */
final class ScannerProof
{
    private const int HOLDS_SECONDS = 600;

    private ?int $provenAt = null;

    private ?string $version = null;

    public function __construct(private readonly Clock $clock) {}

    /** @throws ScannerUnavailable when it does not answer */
    public function holds(Scanner $scanner, string $version): bool
    {
        $now = $this->clock->now()->getTimestamp();
        if ($this->provenAt !== null && $this->version === $version && $now - $this->provenAt < self::HOLDS_SECONDS) {
            return true;
        }
        $this->provenAt = null;
        if (! $scanner->isSound()) {
            return false;
        }
        $this->provenAt = $now;
        $this->version = $version;

        return true;
    }
}
