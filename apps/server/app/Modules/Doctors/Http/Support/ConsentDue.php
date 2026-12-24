<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support;

use App\Core\Http\PublicUrl;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use App\Modules\Doctors\Support\OwnDoctor;

/** The banner "a new text waits" of the console pages (plan-WP-11 decision 46): the address of the consent page, or null. */
final class ConsentDue
{
    public function __construct(private readonly DoctorConsentStatus $status) {}

    public function addressWhenDue(Doctor $doctor): ?string
    {
        // With no published text there is nothing to agree to, and an applicant agrees with the last step of the form.
        return OwnDoctor::isPractising($doctor) && $this->status->currentVersion() !== null && ! $this->status->isCurrent($doctor->id)
            ? PublicUrl::to('/console/consent/doctor') : null;
    }
}
