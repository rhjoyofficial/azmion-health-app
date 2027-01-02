<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support\LiveKit;

use Carbon\CarbonImmutable;

/** One job of the recorder, as the call server tells it. Its place in the room carries the same id. */
final readonly class RecorderJob
{
    /** @param  string|null  $file  the name in `intake`, once the recorder has one */
    public function __construct(
        public string $id,
        public ?string $pieceId,
        public bool $hasEnded,
        public ?CarbonImmutable $startedAt = null,
        public ?CarbonImmutable $endedAt = null,
        public ?string $file = null,
        public ?string $problem = null,
    ) {}
}
