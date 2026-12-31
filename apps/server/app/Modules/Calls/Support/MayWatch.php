<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Audit\AccessBasis;
use App\Core\Database\Casts\Bytea;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Calls\Contracts\OwnConsults;
use App\Modules\Calls\Contracts\RecordingBasis;
use App\Modules\Calls\Enums\CaseKind;
use App\Modules\Calls\Enums\CopyKind;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingAccessLog;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Support\Facades\DB;

/**
 * Who may watch the recording of a consult, and as whom (plan-WP-16 decision 33): the one class that decides. Asked at the page, at the
 * press on "play" and for every MB. It reads what is true now and keeps nothing.
 *
 * - the patient's side as long as its window is open: the patient, a manager of the family, a caregiver with the scope `recordings`,
 *   unless the person hid this consult from them. The window is the one of the consult, or a new one after a request;
 * - the doctor of the consult, while approved;
 * - staff only behind an open case of this consult, with a reason, and never for a consult they were part of. Whoever is neither
 *   medical lead nor admin gets the sound alone.
 *
 * A consent that was taken back in the call shuts the recording for everybody.
 */
final class MayWatch
{
    public const int REASON_LETTERS = 10;

    /** Role => the cases it may open a recording for, the strongest role first. */
    private const array STAFF = [
        'ML' => [CaseKind::QualitySample, CaseKind::Complaint, CaseKind::Incident],
        'ADM' => [CaseKind::QualitySample, CaseKind::Complaint, CaseKind::Incident],
        'OPS' => [CaseKind::Complaint, CaseKind::Request],
        'SUP' => [CaseKind::Complaint, CaseKind::Incident],
    ];

    /** These see the picture too. */
    private const array WITH_PICTURE = ['ML', 'ADM'];

    public function __construct(
        private readonly PersonGuard $people,
        private readonly PrivacyFilter $hidden,
        private readonly PermissionSet $permissions,
        private readonly OwnConsults $own,
        private readonly RecordingBasis $cases,
        private readonly Clock $clock,
    ) {}

    /** Is this somebody of the patient's side who may see this page, whether the window is open or over? Over: they may ask (decision 36). */
    public function isPatientSide(User $user, Recording $recording): bool
    {
        return $this->sideOf($user, $recording) !== null;
    }

    public function asPatientSide(User $user, Recording $recording): ?WatchPass
    {
        $basis = $this->sideOf($user, $recording);
        if ($basis === null) {
            return null;
        }
        $role = match ($basis) {
            PersonBasis::Own => 'PAT',
            PersonBasis::Caregiver => 'CG',
            default => 'FAD',
        };
        $access = PersonAccess::accessBasis($basis);
        if ($recording->patient_replay_until?->greaterThan($this->clock->now()) === true) {
            return new WatchPass($role, 'patient_replay', CopyKind::Full, $access);
        }
        $again = $this->cases->deliveredTo($recording->id);

        return $again === null || $again->until->lessThanOrEqualTo($this->clock->now()) ? null
            : new WatchPass($role, 'patient_replay', CopyKind::Full, $access, case: CaseKind::Request, caseId: $again->requestId, until: $again->until);
    }

    public function asDoctor(User $user, Recording $recording): ?WatchPass
    {
        $consult = $this->watchable($user, $recording);

        return $consult?->doctor_id !== null && ApprovedDoctor::idOf($user) === $consult->doctor_id
            ? new WatchPass('DOC', 'consult_doctor', CopyKind::Full, AccessBasis::Consult) : null;
    }

    /** The copy that this case opens for this login once a reason is given; null: none. For the page that shows the button. */
    public function copyForCase(User $user, Recording $recording, CaseKind $case, string $caseId): ?CopyKind
    {
        $role = $this->roleFor($user, $recording, $case, $caseId);

        return $role === null ? null : self::copyOf($role);
    }

    public function asStaff(User $user, Recording $recording, CaseKind $case, string $caseId, string $reason): ?WatchPass
    {
        $reason = trim($reason);
        $role = $this->roleFor($user, $recording, $case, $caseId);
        if ($role === null || mb_strlen($reason) < self::REASON_LETTERS) {
            return null;
        }
        $purpose = match ($case) {
            CaseKind::QualitySample => 'quality_review',
            CaseKind::Complaint => 'complaint',
            CaseKind::Incident => 'incident',
            CaseKind::Request => 'request_delivery',
        };

        return new WatchPass($role, $purpose, self::copyOf($role), AccessBasis::StaffPermission, $reason, $case, $caseId);
    }

    /**
     * The same rule for the text of the call (plan-WP-20 decision 24), which may be there when the recording is not: an open case of this
     * consult that this reader works on, and never a consult of their own side. An incident the reader wrote down themselves opens nothing.
     */
    public function opensTalk(User $user, string $consultId, CaseKind $case, string $caseId): bool
    {
        $consult = $user->status === 'active' && ! OpenPiece::isShutByPatient($consultId) ? Consult::query()->find($consultId) : null;

        return $consult !== null && $this->roleOn($user, $consult, $case, $caseId) !== null && ! ($case === CaseKind::Incident && self::wroteItDown($user, $caseId));
    }

    /** The same question again for a viewing that has begun. */
    public function stillMay(User $user, Recording $recording, RecordingAccessLog $viewing): ?WatchPass
    {
        return match ($viewing->purpose) {
            'patient_replay' => $this->asPatientSide($user, $recording),
            'consult_doctor' => $this->asDoctor($user, $recording),
            default => $this->asStaff($user, $recording, CaseKind::from((string) $viewing->basis_type), (string) $viewing->basis_id, (string) $viewing->reason),
        };
    }

    private function sideOf(User $user, Recording $recording): ?PersonBasis
    {
        $consult = $this->watchable($user, $recording);
        $basis = $consult === null ? null : $this->people->basisOf($user, $consult->person_id, Scope::Recordings);

        return $consult === null || $basis === PersonBasis::Shared || $this->hidden->hides($user, $consult->person_id, HiddenItemType::Consult->value, $consult->id) ? null : $basis;
    }

    private function roleFor(User $user, Recording $recording, CaseKind $case, string $caseId): ?string
    {
        $consult = $this->watchable($user, $recording);

        return $consult === null ? null : $this->roleOn($user, $consult, $case, $caseId);
    }

    private function roleOn(User $user, Consult $consult, CaseKind $case, string $caseId): ?string
    {
        $roles = $this->permissions->rolesFor($user);
        $role = array_find_key(self::STAFF, static fn (array $cases, string $role): bool => in_array($role, $roles, true) && in_array($case, $cases, true));

        return $role === null || $this->own->isOwn($user, $consult->id) || ! $this->cases->isOpenFor($user, $consult->id, $case, $caseId) ? null : $role;
    }

    /** With any login that has the same phone number, as everywhere where nobody may open a door for themselves. */
    private static function wroteItDown(User $user, string $incidentId): bool
    {
        return DB::table('incidents as i')->join('users as by', 'by.id', '=', 'i.reported_by')->where('i.id', $incidentId)
            ->where(static fn ($same) => $same->where('by.id', $user->id)->when($user->phone_hash !== null, static fn ($or) => $or->orWhere('by.phone_hash', Bytea::literal((string) $user->phone_hash))))->exists();
    }

    private static function copyOf(string $role): CopyKind
    {
        return in_array($role, self::WITH_PICTURE, true) ? CopyKind::Full : CopyKind::Sound;
    }

    private function watchable(User $user, Recording $recording): ?Consult
    {
        return $user->status === 'active' && in_array($recording->status, ['ready', 'partial'], true) && ! OpenPiece::isShutByPatient($recording->consult_id)
            ? Consult::query()->find($recording->consult_id) : null;
    }
}
