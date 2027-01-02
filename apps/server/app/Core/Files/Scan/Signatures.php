<?php

declare(strict_types=1);

namespace App\Core\Files\Scan;

use Carbon\CarbonImmutable;

/** What the scanner knows now: its own version with the number of its signatures, and the moment they were made. */
final readonly class Signatures
{
    public function __construct(public string $version, public CarbonImmutable $madeAt) {}
}
