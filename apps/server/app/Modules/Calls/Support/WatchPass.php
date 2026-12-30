<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Audit\AccessBasis;
use App\Modules\Calls\Enums\CaseKind;
use App\Modules\Calls\Enums\CopyKind;
use Carbon\CarbonImmutable;

/** The yes of MayWatch: as whom, what for, and which copy (plan-WP-16 decision 33). Its words are those of `recording_access_logs`. */
final readonly class WatchPass
{
    /** @param  'patient_replay'|'consult_doctor'|'medical_lead'|'quality_review'|'complaint'|'incident'|'request_delivery'  $purpose */
    public function __construct(
        public string $role,
        public string $purpose,
        public CopyKind $kind,
        public AccessBasis $basis,
        public ?string $reason = null,
        public ?CaseKind $case = null,
        public ?string $caseId = null,
        public ?CarbonImmutable $until = null,
    ) {}
}
