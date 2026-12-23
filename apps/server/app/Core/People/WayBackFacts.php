<?php

declare(strict_types=1);

namespace App\Core\People;

use Carbon\CarbonImmutable;

/** The last day to come back, and whether the required consent must be given again to keep the account. */
final readonly class WayBackFacts
{
    public function __construct(public CarbonImmutable $eraseAfter, public bool $consentNeeded) {}
}
