<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support;

use App\Core\Http\PublicUrl;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Actions\Roster\SetDoctorDutyRoles;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\ShiftStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\WorkingSeats;
use App\Modules\Foundation\Support\PermissionKeys;

/** The content of the tab `duty` of AD-12 (`DoctorDutyTab` in doctors-pages.d.ts); the page asks for it when the tab is open. */
final class DoctorDutyTab
{
    public function __construct(
        private readonly RosterView $view,
        private readonly NotSelfRule $self,
        private readonly WorkingSeats $working,
        private readonly Clock $clock,
    ) {}

    /** @return array{roles: list<string>, rolesVersion: string, shifts: list<array{shift: array<string, mixed>, role: string, cannotWork: string|null, lacks: list<string>}>, saveRoles: array{url: string, stepUp: bool}|null} */
    public function props(User $viewer, Doctor $doctor): array
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        $seats = DutyShiftMember::query()->where('doctor_id', $doctor->id)->whereNull('checked_out_at')
            ->whereHas('dutyShift', fn ($shift) => $shift->whereNotNull('published_at')
                ->whereIn('status', [ShiftStatus::Planned->value, ShiftStatus::Active->value])->where('ends_at', '>', $now))
            ->with(['dutyShift.speciality', 'dutyShift.members'])->get()->sortBy(fn (DutyShiftMember $seat): string => $seat->dutyShift->starts_at->format('U').$seat->id);
        $problems = $this->working->problems($seats->toBase()->map(fn (DutyShiftMember $seat): DutyShift => $seat->dutyShift)->values());
        $maySave = $viewer->can(PermissionKeys::ROLES_MANAGE) && $doctor->status === DoctorStatus::Approved->value && ! $this->self->isSelf($viewer, $doctor->id);

        return [
            'roles' => array_values(SetDoctorDutyRoles::held($doctor->user_id)),
            'rolesVersion' => SetDoctorDutyRoles::version($doctor->user_id),
            'shifts' => array_values($seats->map(fn (DutyShiftMember $seat): array => [
                'shift' => $this->view->facts($seat->dutyShift), 'role' => $seat->role,
                'cannotWork' => $problems[$seat->id] ?? null, 'lacks' => $this->working->lacks($seat->dutyShift, $problems),
            ])->all()),
            'saveRoles' => $maySave ? ['url' => PublicUrl::to("/admin/doctors/{$doctor->id}/duty-roles"), 'stepUp' => true] : null,
        ];
    }
}
