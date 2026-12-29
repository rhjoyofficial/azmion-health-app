<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use Carbon\CarbonImmutable;

/** What is written down when a doctor cannot come. Its id is made before: the task of the office names it, and it names the task. */
final readonly class NewIntervention
{
    public function __construct(
        public string $id,
        public string $bookingId,
        public string $doctorId,
        /** cancel, pass or reschedule */
        public string $action,
        #[\SensitiveParameter] public string $reason,
        public string $actedBy,
        public string $onceKey,
        public string $supportTaskId,
        public CarbonImmutable $oldStart,
        public ?CarbonImmutable $newStart = null,
        public ?string $newDoctorId = null,
        public ?string $newSlotId = null,
        public ?int $oldFeeTaka = null,
        public ?int $newFeeTaka = null,
        /** Set: a dearer doctor, and the patient decides until then. */
        public ?CarbonImmutable $decisionDueAt = null,
    ) {}
}
