<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Auth\Contracts\StepUpGate;
use App\Models\User;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * What every Action of the review asks before it touches a row (plan-WP-11 decisions 16, 20 to 23): a staff login with the
 * key, a fresh confirmation of the person where the plan says STEP, and a reason of 1 to 500 characters. The routes ask the
 * first two as well; an Action never trusts that it was reached through one.
 */
final class ReviewGuard
{
    public const int REASON_MAX = 500;

    public function __construct(private readonly StepUpGate $stepUp) {}

    /** @throws AuthorizationException|AuthProblem */
    public function check(User $actor, string $key, bool $stepUp = true): void
    {
        if (! DoctorRows::staffHolds($actor, $key)) {
            throw new AuthorizationException("This needs {$key}.");
        }
        if ($stepUp && ! $this->stepUp->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }
    }

    /**
     * The key once more, behind the lock and from the tables: whoever waited for the row may have lost the role meanwhile.
     *
     * @throws AuthorizationException
     */
    public function stillHolds(User $actor, string $key): void
    {
        if (! LiveStaffKey::holds($actor->id, $key)) {
            throw new AuthorizationException("This needs {$key}.");
        }
    }

    /**
     * The reason, trimmed.
     *
     * @throws DoctorProblem 422 `reason_missing`
     */
    public static function reason(?string $typed, string $field = 'reason'): string
    {
        $reason = trim((string) $typed);

        return $reason !== '' && mb_strlen($reason) <= self::REASON_MAX
            ? $reason
            : throw new DoctorProblem('reason_missing', 422, $field, 'doctors_admin');
    }
}
