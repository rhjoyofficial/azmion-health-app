<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use Carbon\CarbonImmutable;

/** One row of `booking_interventions` as other modules may see it. The words of the reason stay behind: nobody outside needs them. */
final readonly class Intervention
{
    public const string PENDING = 'pending';

    public const string ACCEPTED = 'accepted';

    public const string DECLINED = 'declined';

    public const string LAPSED = 'lapsed';

    public const string NOT_NEEDED = 'not_needed';

    public function __construct(
        public string $id,
        public string $bookingId,
        public string $doctorId,
        /** The doctor, or whoever acted for them. */
        public string $actedBy,
        /** cancel, pass or reschedule */
        public string $action,
        /** One of the five words above. */
        public string $decision,
        public CarbonImmutable $oldStart,
        public ?CarbonImmutable $newStart,
        public ?string $newDoctorId,
        public ?string $newSlotId,
        public ?int $oldFeeTaka,
        public ?int $newFeeTaka,
        public ?int $differenceTaka,
        public ?CarbonImmutable $decisionDueAt,
        public CarbonImmutable $createdAt,
    ) {}

    public function isPending(): bool
    {
        return $this->decision === self::PENDING;
    }
}
