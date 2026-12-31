<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Models\User;
use App\Modules\Accounts\Support\PatientIds;
use App\Modules\Admin\Models\Incident;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Whose work an incident is (plan-WP-24 decision 16): the medical lead and an admin read all, a supervisor those of the shifts they ran.
 * Never their own case: what they served or were in, what is about them or their family, with any login of the same phone. The database
 * says the same of whoever would take it: `incident_party()`.
 */
final class IncidentReaders
{
    public const string INVESTIGATE = 'admin.incidents.investigate';

    private const array LEADS = ['ML', 'ADM'];

    public function __construct(private readonly PermissionSet $roles, private readonly PatientIds $patients) {}

    /** @return Builder<Incident> */
    public function readable(User $staff): Builder
    {
        $incidents = Incident::query();
        if (! $staff->can(self::INVESTIGATE)) {
            return $incidents->whereRaw('false');
        }
        $family = $this->patients->sideOf($staff)['persons'];

        return $incidents->whereRaw('NOT incident_party(incidents, ?)', [$staff->id])
            ->when($family !== [], static fn (Builder $q) => $q->where(static fn (Builder $any) => $any->whereNull('person_id')->orWhereNotIn('person_id', $family)))
            ->when(! $this->isLead($staff), static fn (Builder $q) => $q->whereIn('duty_shift_id', DB::table('duty_shift_members')->select('duty_shift_id')
                ->where('role', MemberRole::Supervisor->value)->whereIn('doctor_id', DoctorRows::supervisingIds($staff))));
    }

    /** Whoever closes one, opens it again, and takes it from somebody else. */
    public function isLead(User $staff): bool
    {
        return $staff->can(self::INVESTIGATE) && array_intersect(self::LEADS, $this->roles->rolesFor($staff)) !== [];
    }
}
