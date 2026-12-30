<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use Carbon\CarbonImmutable;

/** What the tap on "sign" gets: the time of the one signature, and whether it was there before. */
final readonly class Signed
{
    public function __construct(public string $prescriptionId, public string $versionId, public CarbonImmutable $at, public bool $wasThere) {}
}
