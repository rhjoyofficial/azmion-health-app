<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Danger;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Booking\Support\BookingAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "I am safe" on the emergency page (FL-07 step 6, plan-WP-12 decision 8): written once on the own check, however often it is
 * pressed. It opens no way into a booking: that takes a new answer to the questions.
 */
final class LeaveEmergency
{
    public function __construct(
        private readonly PersonGuard $guard,
        private readonly BookingAccess $access,
        private readonly StillSignedIn $signedIn,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws NotFoundHttpException not an emergency of this login for this person */
    public function handle(User $user, string $personId, string $checkId): void
    {
        DB::transaction(function () use ($user, $personId, $checkId): void {
            $this->guard->hold($personId);
            $this->access->side($user, $personId);
            $this->signedIn->assert($user->id);
            $check = $this->own($user, $personId, $checkId)->lockForUpdate()->first() ?? throw new NotFoundHttpException;
            if ($check->continued_to !== null) {
                return;
            }
            $check->update(['continued_to' => 'left']);
            $this->audit->audit('danger_check.left', $check);
        }, 3);
    }

    /** Can this login still say it of this check? */
    public function isOpen(User $user, string $personId, string $checkId): bool
    {
        return $this->own($user, $personId, $checkId)->whereNull('continued_to')->exists();
    }

    /** @return Builder<DangerSignCheck> */
    private function own(User $user, string $personId, string $checkId): Builder
    {
        return DangerSignCheck::query()->whereKey($checkId)->where('person_id', $personId)->where('checked_by_user_id', $user->id)->where('outcome', 'emergency_shown');
    }
}
