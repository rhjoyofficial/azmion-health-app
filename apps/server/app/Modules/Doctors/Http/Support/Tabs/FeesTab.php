<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support\Tabs;

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Payments\Support\DoctorFeesTab;
use Illuminate\Http\Request;

/** AD-12, tab "fees": group C builds it (plan-WP-11 decisions 29 and 30). */
final class FeesTab implements DoctorTab
{
    public function __construct(private readonly DoctorFeesTab $tab) {}

    public function props(Request $request, User $reader, Doctor $doctor): array
    {
        return $this->tab->props($reader, $doctor->id);
    }
}
