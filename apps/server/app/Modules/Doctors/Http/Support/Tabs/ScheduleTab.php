<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support\Tabs;

use App\Models\User;
use App\Modules\Doctors\Http\Support\WeeklyPlanProps;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Http\Request;

/** AD-12, tab "schedule": group D builds it. */
final class ScheduleTab implements DoctorTab
{
    public function __construct(private readonly WeeklyPlanProps $tab) {}

    public function props(Request $request, User $reader, Doctor $doctor): array
    {
        return $this->tab->staffTab($doctor, $reader);
    }
}
