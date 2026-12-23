<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Policies;

use App\Core\Auth\BasePolicy;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * The own application of an applicant (plan-WP-11 decisions 4, 7, 11; group A writes the rules here). Until then every
 * answer is a 404. The routes have no doctor in the address, so each ability asks for the row of the login itself:
 * `can:doctor_application.view`, `can:doctor_application.edit` and so on.
 */
final class DoctorApplicationPolicy extends BasePolicy
{
    /** Ability of the Gate => method, defined by the provider. @var array<string, string> */
    public const array ABILITIES = [
        'doctor_application.view' => 'view',
        'doctor_application.edit' => 'edit',
        'doctor_application.submit' => 'submit',
        'doctor_application.withdraw' => 'withdraw',
    ];

    public function view(User $user): Response
    {
        return $this->notFound();
    }

    /**
     * For `draft` and `changes_requested`, and for `rejected` from COALESCE(reapply_allowed_from, rejected time +
     * `doctors.reapply_after_days`) on, never before (plan-WP-11 R8 (1)).
     */
    public function edit(User $user): Response
    {
        return $this->notFound();
    }

    public function submit(User $user): Response
    {
        return $this->notFound();
    }

    public function withdraw(User $user): Response
    {
        return $this->notFound();
    }
}
