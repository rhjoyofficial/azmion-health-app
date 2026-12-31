<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support\Review;

use App\Core\Http\PublicUrl;
use App\Models\User;
use App\Modules\Doctors\Actions\Review\SetDoctorStatus;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Http\Support\Tabs\DoctorTabs;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Policies\DoctorAdminPolicy;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\SupervisedShifts;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * AD-12, one doctor: the facts, the status card and the tabs, each asked with the reader's own keys (plan-WP-11 decision 23
 * and R9). The account card (decision 50) is made by AccountCard, never for the reader's own row.
 */
final class DoctorPage
{
    private const array APPROVER_KEYS = [PermissionKeys::DOCTOR_APPLICATIONS_DECIDE, PermissionKeys::DOCTORS_SUSPEND, PermissionKeys::ROLES_MANAGE];

    private const array AT_WORK_ONCE = [DoctorStatus::Approved->value, DoctorStatus::Suspended->value, DoctorStatus::Left->value];

    public function __construct(
        private readonly DoctorAdminPolicy $policy,
        private readonly NotSelfRule $notSelf,
        private readonly SupervisedShifts $supervised,
    ) {}

    /**
     * @param  string  $version  of the row, read before the row (as in ApplicationPage)
     * @return array<string, mixed> `DoctorShowPageProps`
     *
     * @throws NotFoundHttpException for a tab that is not the reader's
     */
    public function props(Request $request, User $reader, Doctor $doctor, string $version): array
    {
        $isOwn = $this->notSelf->isSelf($reader, $doctor->id);
        $tabs = $this->policy->tabsFor($reader, $doctor);
        $asked = $request->query('tab');
        if ($asked !== null && ! in_array($asked, $tabs, true)) {
            throw new NotFoundHttpException;
        }
        $open = $asked ?? $tabs[0] ?? null;
        $wasApproved = in_array($doctor->status, self::AT_WORK_ONCE, true);
        $approver = ! $isOwn && $doctor->approved_by !== null && DoctorRows::staffHolds($reader, ...self::APPROVER_KEYS) ? $doctor->approved_by : null;

        return [
            'version' => $version,
            'doctor' => [
                'name' => $doctor->full_name,
                'title' => $doctor->title,
                'bmdcNumber' => $doctor->bmdc_number,
                'status' => $doctor->status,
                'isHidden' => $doctor->is_hidden,
                'isBookable' => $doctor->is_bookable,
                'credentialsValidUntil' => ReviewWords::day($doctor->credentials_valid_until),
                'approvedAt' => ReviewWords::time($doctor->approved_at),
                'approvedBy' => $approver === null ? null : (ReviewWords::people([$approver])[$approver] ?? null),
                'isSample' => $doctor->is_sample,
            ],
            'tabs' => array_map(fn (string $tab): array => ['key' => $tab, 'url' => PublicUrl::to("/admin/doctors/{$doctor->id}?tab={$tab}")], $tabs),
            'tab' => $open,
            ...DoctorTabs::props($request, $reader, $doctor, $open),
            'status' => $isOwn || ! $wasApproved || ! DoctorRows::staffHolds($reader, PermissionKeys::DOCTORS_SUSPEND) ? null : $this->status($reader, $doctor),
            'account' => $isOwn ? null : AccountCard::props($reader, $doctor->id),
            'actions' => [
                'back' => PublicUrl::to('/admin/doctors'),
                // The page of WP-19; it asks the right again.
                'performance' => $wasApproved && $reader->can('doctor_portal.performance.read') ? PublicUrl::to("/admin/doctors/{$doctor->id}/performance") : null,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function status(User $reader, Doctor $doctor): array
    {
        $seesRoster = DoctorRows::staffHolds($reader, PermissionKeys::DOCTOR_ROSTER_MANAGE);

        return [
            'save' => ReviewWords::write("/admin/doctors/{$doctor->id}/status"),
            'allowed' => array_values(array_intersect(SetDoctorStatus::possible($doctor), SetDoctorStatus::OFFERED)),
            'supervisedShifts' => array_map(fn (DutyShift $shift): array => [
                'id' => $shift->id,
                'startsAt' => ReviewWords::time($shift->starts_at),
                'endsAt' => ReviewWords::time($shift->ends_at),
                'rosterUrl' => $seesRoster ? PublicUrl::to('/admin/roster?week='.SupervisedShifts::weekOf($shift)) : null,
            ], $doctor->status === DoctorStatus::Left->value ? [] : $this->supervised->of($doctor->id)),
        ];
    }
}
