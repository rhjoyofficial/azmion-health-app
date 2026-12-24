<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Policies;

use App\Core\Auth\BasePolicy;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\ApplicationWindow;
use App\Modules\Doctors\Support\OwnDoctor;
use Illuminate\Auth\Access\Response;

/**
 * The own application of a doctor login (plan-WP-11 decisions 4, 7, 9 and 11). The routes have no doctor in the address, so
 * each ability finds the row of the login itself: `can:doctor_application_view`, `can:doctor_application_edit` and so on. An
 * applicant holds no role, so no key is asked. Every refusal is a 404: a staff member, a patient and a doctor in another
 * status learn nothing.
 */
final class DoctorApplicationPolicy extends BasePolicy
{
    /** Ability of the Gate => method, defined by the provider. No dot in a name: a name with a dot is a permission key. @var array<string, string> */
    public const array ABILITIES = [
        'doctor_application_view' => 'view',
        'doctor_application_edit' => 'edit',
        'doctor_application_submit' => 'submit',
        'doctor_application_withdraw' => 'withdraw',
        'doctor_consent_give' => 'giveConsent',
    ];

    public function __construct(
        private readonly OwnDoctor $own,
        private readonly ApplicationWindow $window,
    ) {}

    public function view(User $user): Response
    {
        return $this->when($user, fn (Doctor $doctor): bool => true);
    }

    /**
     * For `draft` and `changes_requested`, and for `rejected` from COALESCE(reapply_allowed_from, rejected time +
     * `doctors.reapply_after_days`) on, never before (plan-WP-11 R8 (1)).
     */
    public function edit(User $user): Response
    {
        return $this->when($user, $this->window->isEditable(...));
    }

    public function submit(User $user): Response
    {
        return $this->edit($user);
    }

    /** Only what was never sent. */
    public function withdraw(User $user): Response
    {
        return $this->when($user, fn (Doctor $doctor): bool => $doctor->status === DoctorStatus::Draft->value);
    }

    /**
     * The consent page: after the approval only, and only for the own record (word of the lead, 23 Dec). An applicant agrees
     * with the last step of the form (decision 9). The Action names the row it is about to write for.
     */
    public function giveConsent(User $user, ?Doctor $record = null): Response
    {
        return $this->when($user, fn (Doctor $own): bool => OwnDoctor::isPractising($own) && ($record === null || $record->is($own)));
    }

    /** @param  callable(Doctor): bool  $rule */
    private function when(User $user, callable $rule): Response
    {
        $doctor = $this->own->of($user);

        return $doctor !== null && $rule($doctor) ? Response::allow() : $this->notFound();
    }
}
