<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Audit\AuditLogger;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\RecoveryPairRule;
use App\Modules\Doctors\Support\ReviewGuard;
use App\Modules\Foundation\Actions\UnlockAccount;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * An admin opens the login of a doctor or an applicant that was locked, as a rule by the link "this was not me" that a change
 * of the number sends to the old one (plan-WP-11 decision 50). Foundation's UnlockAccount behind the rule of the two admins:
 * the lock says that the change may have been wrong, so whoever made it a short time ago is not the one who lifts it. The
 * number, the PIN and the second step stay as they are and every device stays forgotten.
 */
final class UnlockDoctorLogin
{
    public function __construct(
        private readonly ReviewGuard $guard,
        private readonly RecoveryPairRule $pair,
        private readonly UnlockAccount $unlock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  string|null  $expected  RecoveryPairRule::lockVersion, as the page showed it
     *
     * @throws DoctorProblem|StaleWrite|AuthProblem|AuthorizationException|ModelNotFoundException
     */
    public function handle(User $actor, string $doctorId, string $reason, ?string $expected): void
    {
        $this->guard->check($actor, PermissionKeys::USERS_UNLOCK);
        $reason = ReviewGuard::reason($reason);

        DB::transaction(function () use ($actor, $doctorId, $reason, $expected): void {
            $doctor = $this->pair->openLocked($actor, $doctorId, $expected);
            $this->unlock->handle($actor, $doctor->user_id, $reason);
            $this->audit->audit('doctor.login_unlocked', $doctor, [], [], $reason);
        }, 3);
    }
}
