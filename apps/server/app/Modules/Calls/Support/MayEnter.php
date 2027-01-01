<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\NeedsAdult;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Contracts\BookableCheck;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use App\Modules\Doctors\Support\NotSelfRule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who may come into the room of a consult, and as whom (plan-WP-16 decision 6): the one class that decides. Asked at every token and
 * page, at every line of the channel, and again at every look, so whoever loses the right is out within seconds. It reads what is true
 * now and keeps nothing.
 *
 * - the doctor of the consult, by the same three questions as everywhere: approved, the registration in date, the consent of the
 *   onboarding current;
 * - the patient; a manager of the family for a dependant; a caregiver with the scope `consults`, unless the person hid this
 *   consult from them;
 * - somebody with an account who took a code and ticked the terms;
 * - nobody else. No role of the office opens a room, and somebody with whom the consults were only shared reads them and stays out.
 *
 * - a health worker, while their session with the patient is open, into a consult that was booked with help, and never as the doctor of it
 *   under another login (plan-WP-24 decision 27). The patient sits beside them, so they count as the side of the patient.
 */
final class MayEnter
{
    /** What it reads, for SettingsService::readAhead(). */
    public const array SETTINGS = ['accounts.own_account_age'];

    public function __construct(
        private readonly PersonGuard $people,
        private readonly PrivacyFilter $hidden,
        private readonly BookableCheck $doctors,
        private readonly DoctorConsentStatus $doctorConsent,
        private readonly NeedsAdult $needsAdult,
        private readonly NotSelfRule $notSelf,
    ) {}

    public function role(User $user, Consult $consult): ?CallRole
    {
        if ($user->status !== 'active') {
            return null;
        }
        if ($consult->doctor_id !== null && ApprovedDoctor::idOf($user) === $consult->doctor_id) {
            return $this->doctors->mayPractise($consult->doctor_id) && $this->doctorConsent->isCurrent($consult->doctor_id) ? CallRole::Doctor : null;
        }

        return $this->sideRole($user, $consult) ?? $this->helperRole($user, $consult) ?? $this->guestRole($user, $consult);
    }

    /** @throws NotFoundHttpException the same answer as for a consult that does not exist */
    public function assert(User $user, Consult $consult): CallRole
    {
        return $this->role($user, $consult) ?? throw new NotFoundHttpException;
    }

    /**
     * Does this person stand for the patient (decision 11)? The patient, a manager, and a caregiver only with the right to consult for
     * them. A guest never does, and neither does a caregiver who may only listen in.
     */
    public function isPatientSide(User $user, CallRole $role, Consult $consult): bool
    {
        return match ($role) {
            CallRole::Patient, CallRole::Guardian, CallRole::HealthWorker => true,
            CallRole::Caregiver => $this->people->basisOf($user, $consult->person_id, Scope::ConsultOnBehalf) === PersonBasis::Caregiver,
            default => false,
        };
    }

    /** Is there no consult of this person without an adult who manages them? */
    public function needsAdult(Consult $consult): bool
    {
        return $this->needsAdult->is($consult->person_id);
    }

    private function sideRole(User $user, Consult $consult): ?CallRole
    {
        $role = match ($this->people->basisOf($user, $consult->person_id, Scope::Consults)) {
            PersonBasis::Own => CallRole::Patient,
            PersonBasis::FamilyManager => CallRole::Guardian,
            PersonBasis::Caregiver => CallRole::Caregiver,
            default => null,
        };

        return $role !== null && $this->hidden->hides($user, $consult->person_id, HiddenItemType::Consult->value, $consult->id) ? null : $role;
    }

    private function helperRole(User $user, Consult $consult): ?CallRole
    {
        $isHelper = $consult->assisted_by_user_id !== null && $user->account_kind === 'staff' && $this->people->isHelper($user, $consult->person_id);

        return $isHelper && ($consult->doctor_id === null || ! $this->notSelf->isSelf($user, $consult->doctor_id)) ? CallRole::HealthWorker : null;
    }

    /** The invitation as it stands: taken with its terms, not taken back. Its end counts for the code only, not for who is in. */
    private function guestRole(User $user, Consult $consult): ?CallRole
    {
        $taken = CallInvite::query()->where('consult_id', $consult->id)->where('invited_user_id', $user->id)
            ->whereNotNull('accepted_at')->whereNull('revoked_at')->exists();

        return $taken ? CallRole::Invitee : null;
    }
}
