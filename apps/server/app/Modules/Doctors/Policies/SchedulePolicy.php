<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Policies;

use App\Core\Auth\BasePolicy;
use App\Models\User;
use App\Modules\Doctors\Enums\ExceptionKind;
use App\Modules\Doctors\Models\ScheduleException;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\PermissionKeys;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\Response;

/**
 * Leave, breaks, extra hours and blocked times of one doctor (plan-WP-11 decisions 35 and 39), the Policy of
 * ScheduleException. An ability that is not written is refused. A row of another doctor is not found.
 */
final class SchedulePolicy extends BasePolicy
{
    /** Whose row it is, and that only staff lift a block of staff. That it is not over yet is asked under the lock. */
    public function remove(User $user, ScheduleException $exception): Response
    {
        $isStaff = DoctorRows::staffHolds($user, PermissionKeys::DOCTOR_SCHEDULES_EDIT_ANY);
        if (! $isStaff && ! DoctorRows::ownIds($user)->where('id', $exception->doctor_id)->exists()) {
            return $this->notFound();
        }

        return $isStaff || $exception->kind !== ExceptionKind::Blocked->value ? Response::allow() : Response::deny();
    }

    /** The whole rule for one row, for the page (is there a button) and for RemoveScheduleException: nothing that is over changes. */
    public static function mayRemove(bool $isStaff, string $kind, CarbonInterface $endsAt, CarbonInterface $now): bool
    {
        return $endsAt > $now && ($isStaff || $kind !== ExceptionKind::Blocked->value);
    }
}
