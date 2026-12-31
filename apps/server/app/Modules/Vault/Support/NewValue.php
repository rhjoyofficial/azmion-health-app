<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use Carbon\CarbonImmutable;

/** One number as somebody typed it (RecordObservations). The type names the unit too, so a list that changed meanwhile mixes nothing up. */
final readonly class NewValue
{
    /**
     * @param  string|null  $refLow  the normal range the report prints
     */
    public function __construct(
        public string $typeId,
        public string $number,
        public CarbonImmutable $observedAt,
        public ?string $refLow = null,
        public ?string $refHigh = null,
    ) {}
}
