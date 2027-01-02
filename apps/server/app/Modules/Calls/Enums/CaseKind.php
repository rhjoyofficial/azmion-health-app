<?php

declare(strict_types=1);

namespace App\Modules\Calls\Enums;

/** Why staff open a recording: the words of `recording_access_logs.basis_type`. */
enum CaseKind: string
{
    case Complaint = 'complaint';
    case Incident = 'incident';
    case QualitySample = 'quality_sample';
    case Request = 'recording_request';
}
