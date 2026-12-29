<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support\Tabs;

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Http\Request;

/**
 * What one tab of AD-12 sends. The page has asked DoctorAdminPolicy already whether this reader may open the tab on this
 * doctor; the tab decides what of its content the reader's keys cover. One class for each tab, one group for each class.
 */
interface DoctorTab
{
    /** @return array<string, mixed> the props of the tab, as `doctors-pages.d.ts` names them */
    public function props(Request $request, User $reader, Doctor $doctor): array;
}
