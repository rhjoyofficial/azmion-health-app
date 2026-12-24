<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Phone\BdPhone;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Policies\DoctorAdminPolicy;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\ReviewGuard;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * The one doctor login with this exact number (plan-WP-11 decision 4, R9 (a)): somebody who forgot the PIN before the
 * application was sent stands on no list. Every number that leads nowhere gets one answer: nobody's, a patient's, a
 * colleague's, an erased application's, or a doctor this admin may not open. Each look-up is written down with its reason,
 * never with the number; one that found nobody stands on the admin who asked.
 */
final class FindDoctorByPhone
{
    public function __construct(
        private readonly ReviewGuard $guard,
        private readonly DoctorAdminPolicy $policy,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return string the id of the doctor
     *
     * @throws DoctorProblem|AuthProblem|AuthorizationException
     */
    public function handle(User $actor, string $phone, string $reason): string
    {
        $this->guard->check($actor, PermissionKeys::SECOND_STEP_RESET, stepUp: false);
        $reason = ReviewGuard::reason($reason);
        $number = BdPhone::tryParse($phone) ?? throw new DoctorProblem('phone_wrong', 422, 'phone', 'doctors_admin');

        $doctor = Doctor::query()->whereNull('erased_at')->whereHas('user', fn ($login) => $login->where('account_kind', 'doctor')
            ->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $number))))->first();
        $found = $doctor !== null && $this->policy->view($actor, $doctor)->allowed() ? $doctor : null;
        $this->audit->audit('doctor.looked_up', $found ?? $actor, [], [], $reason);

        return $found->id ?? throw new DoctorProblem('phone_unknown', 404, 'phone', 'doctors_admin');
    }
}
