<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support\Tabs;

use App\Models\User;
use App\Modules\Doctors\Http\Support\DoctorDutyTab;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Http\Request;

/** AD-12, tab "duty": group E1 builds it (plan-WP-11 decision 57). */
final class DutyTab implements DoctorTab
{
    public function __construct(private readonly DoctorDutyTab $tab) {}

    public function props(Request $request, User $reader, Doctor $doctor): array
    {
        return $this->tab->props($reader, $doctor);
    }
}
