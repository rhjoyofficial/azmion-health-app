<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Danger;

use Carbon\CarbonImmutable;

/** What CheckDangerSigns says: get help first, or go on; and the stored check, when one was stored. */
final readonly class DangerVerdict
{
    public function __construct(
        public bool $isEmergency,
        /** Null for a guest, and for a tick that could not be stored: the way to the emergency page does not wait for it. */
        public ?string $checkId = null,
        /** Until when a clear check counts; null after a tick and for a guest. */
        public ?CarbonImmutable $validUntil = null,
    ) {}
}
