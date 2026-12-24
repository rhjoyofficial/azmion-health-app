<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support\Tabs;

use App\Core\Audit\AuditTrailReader;
use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Http\Support\Review\ReviewRows;
use App\Modules\Doctors\Http\Support\Review\ReviewWords;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorStatusHistory;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Http\Request;

/**
 * AD-12, tab "history" (R9): what happened to this doctor, as far as the reader's own keys go. Two keys open the tab and
 * they do not cover the same: who suspends a doctor reads the moves of the status and not what a reviewer ticked. An action
 * that is in no list below is not shown to anybody: a new one is added on purpose. The list is asked in the SQL, so a page
 * is never short and never tells that something was left out.
 */
final class HistoryTab implements DoctorTab
{
    private const array BOTH = ['doctor.registered', 'doctor.application_submitted', 'doctor.status_changed', 'doctor.hidden'];

    private const array DECIDE = [
        'doctor.application_decided', 'doctor.application_retention_changed', 'doctor.profile_updated', 'doctor.profile_change_decided', 'doctor.bmdc_corrected',
    ];

    /** The steps on the login itself: a changed number, a PIN reset, an unlock, somebody who looked the login up by its number. */
    private const array ACCOUNT = ['doctor.phone_changed', 'doctor.second_step_reset', 'doctor.login_unlocked', 'doctor.looked_up'];

    private const array DUTY = ['doctor.duty_roles_changed'];

    /** A reason of these moves was written for everybody who manages the doctor, not for the reviewers alone. */
    private const array OPEN_MOVES = [DoctorStatus::Suspended->value, DoctorStatus::Left->value];

    public function __construct(private readonly AuditTrailReader $trail) {}

    public function props(Request $request, User $reader, Doctor $doctor): array
    {
        $decides = DoctorRows::staffHolds($reader, PermissionKeys::DOCTOR_APPLICATIONS_DECIDE);

        return [
            'statuses' => $this->statuses($doctor, $decides),
            'reviews' => $decides ? ReviewRows::of($doctor->id) : null,
            'audit' => $this->trail->forModel($doctor, ListQuery::from($request), self::actionsFor($reader))->toArray(),
        ];
    }

    /** @return list<string> */
    public static function actionsFor(User $reader): array
    {
        $holds = fn (string ...$keys): bool => DoctorRows::staffHolds($reader, ...$keys);

        return [
            ...self::BOTH,
            ...($holds(PermissionKeys::DOCTOR_APPLICATIONS_DECIDE) ? self::DECIDE : []),
            ...($holds(PermissionKeys::ROLES_MANAGE, PermissionKeys::SECOND_STEP_RESET) ? self::ACCOUNT : []),
            ...($holds(PermissionKeys::ROLES_MANAGE, PermissionKeys::DOCTOR_ROSTER_MANAGE) ? self::DUTY : []),
        ];
    }

    /** @return list<array<string, string|null>> newest first */
    private function statuses(Doctor $doctor, bool $decides): array
    {
        $moves = DoctorStatusHistory::query()->where('doctor_id', $doctor->id)->orderByDesc('changed_at')->orderByDesc('id')->get();
        // The doctor's own steps and the system's carry no name.
        $people = ReviewWords::people($moves->pluck('changed_by')->reject(fn (?string $id): bool => $id === null || $id === $doctor->user_id)->all());

        return array_values($moves->map(fn (DoctorStatusHistory $move): array => [
            'from' => $move->from_status,
            'to' => $move->to_status,
            'at' => ReviewWords::time($move->changed_at),
            'by' => $people[$move->changed_by] ?? null,
            'reason' => $decides || in_array($move->to_status, self::OPEN_MOVES, true) || $move->from_status === DoctorStatus::Suspended->value ? $move->reason : null,
        ])->all());
    }
}
