<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support\Tabs;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Models\User;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Http\Support\Review\CredentialRows;
use App\Modules\Doctors\Http\Support\Review\ReviewWords;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\SupervisedShifts;
use App\Modules\Doctors\Support\WorkAfterEnd;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Http\Request;

/** AD-12, tab "credentials" (plan-WP-11 decisions 14 and 16): every document with its state, and what is still asked for. */
final class CredentialsTab implements DoctorTab
{
    public function __construct(private readonly CredentialRows $rows, private readonly NotSelfRule $notSelf, private readonly WorkAfterEnd $afterEnd) {}

    public function props(Request $request, User $reader, Doctor $doctor): array
    {
        $isOwn = $this->notSelf->isSelf($reader, $doctor->id);
        $isAtWork = in_array($doctor->status, [DoctorStatus::Approved->value, DoctorStatus::Suspended->value], true);
        $canDecide = ! $isOwn && $isAtWork && DoctorRows::staffHolds($reader, PermissionKeys::DOCTOR_CREDENTIALS_APPROVE);

        // The versions first, then the documents with their pages: a page that is added in between is not on the screen, so the
        // version must be the one from before it. One that came as a whole in between has none, and no version is refused.
        ['shown' => $shown, 'folded' => $folded] = $request->boolean('older')
            ? ['shown' => array_values(DoctorCredential::query()->where('doctor_id', $doctor->id)->get(['id'])->map(fn (DoctorCredential $row): string => $row->id)->all()), 'folded' => 0]
            : $this->rows->newest($doctor->id);
        $versions = [];
        foreach ($shown as $id) {
            $versions[$id] = (string) ETag::of('doctor_credentials', $id);
        }

        return [
            'credentials' => array_map(fn (array $row): array => [
                ...$row,
                'version' => $versions[$row['id']] ?? '',
                'decide' => $canDecide && $row['status'] === CredentialStatus::Pending->value
                    ? ReviewWords::write("/admin/doctors/{$doctor->id}/credentials/{$row['id']}/decision")
                    : null,
                'correctDates' => $canDecide && $row['status'] === CredentialStatus::Verified->value
                    ? ReviewWords::write("/admin/doctors/{$doctor->id}/credentials/{$row['id']}/dates")
                    : null,
            ], $this->rows->of($reader, $doctor, $isOwn, $shown)),
            'older' => $folded === 0 ? null : ['count' => $folded, 'url' => PublicUrl::to("/admin/doctors/{$doctor->id}?tab=credentials&older=1")],
            'missingDocuments' => $this->rows->missing($doctor),
            'afterEnd' => $isOwn || ! $isAtWork ? null : $this->afterEnd($reader, $doctor),
        ];
    }

    /** @return array<string, mixed>|null null when nothing stands after the last day */
    private function afterEnd(User $reader, Doctor $doctor): ?array
    {
        $left = $this->afterEnd->of($doctor->id);
        if ($left['slotCount'] === 0 && $left['shifts'] === []) {
            return null;
        }
        $seesRoster = DoctorRows::staffHolds($reader, PermissionKeys::DOCTOR_ROSTER_MANAGE);

        return [
            'until' => $left['until'],
            // The times alone: who holds them is not a matter of the documents.
            'slots' => array_map(fn (array $slot): array => [
                'id' => $slot['id'], 'startsAt' => ReviewWords::time($slot['starts_at']), 'endsAt' => ReviewWords::time($slot['ends_at']),
            ], $left['slots']),
            'slotCount' => $left['slotCount'],
            'shifts' => array_map(fn (DutyShift $shift): array => [
                'id' => $shift->id,
                'startsAt' => ReviewWords::time($shift->starts_at),
                'endsAt' => ReviewWords::time($shift->ends_at),
                'rosterUrl' => $seesRoster ? PublicUrl::to('/admin/roster?week='.SupervisedShifts::weekOf($shift)) : null,
            ], $left['shifts']),
        ];
    }
}
