<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Enums;

/** `doctor_credentials.status` (spec/02). Pending is the only one that waits for a reviewer. */
enum CredentialStatus: string
{
    case Pending = 'pending';
    case Verified = 'verified';
    case Rejected = 'rejected';
    case Expired = 'expired';
    case Superseded = 'superseded';
}
