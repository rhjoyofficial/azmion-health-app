<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Policies;

use App\Core\Auth\BasePolicy;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Auth\Access\Response;

/**
 * The duty roster (plan-WP-11 decisions 42 and 45). Operations, the medical lead and an admin manage every shift. A
 * supervisor holds the same key as a doctor and manages only the members of a published shift with an own supervisor seat:
 * never its times, never that own seat. Nobody decides an own swap request. A shift one has no part in is a 404.
 */
final class DutyShiftPolicy extends BasePolicy
{
    public function __construct(
        private readonly Clock $clock,
        private readonly NotSelfRule $self,
    ) {}

    /** The own shifts page: every doctor with a duty role, and whoever still has a seat in a published shift. With a shift: an own seat in it. */
    public function viewOwn(User $user, ?DutyShift $shift = null): Response
    {
        if ($shift === null) {
            $allowed = $user->account_kind === 'doctor'
                && ($user->can(PermissionKeys::DUTY_STATUS_SET_OWN) || DutyShift::query()->visibleTo($user)->exists());
        } else {
            $allowed = $shift->published_at !== null && $this->ownSeat($user, $shift) !== null;
        }

        return $allowed ? Response::allow() : $this->notFound();
    }

    /** A new shift, its kind and times, publish, cancel, copy a week: staff only, never a supervisor. */
    public function manage(User $user, ?DutyShift $shift = null): Response
    {
        return $this->isPlanner($user) ? Response::allow() : $this->notFound();
    }

    /**
     * Add or remove a member, or decide a swap request. The second subject is the member or the request of the route; it
     * must belong to the shift.
     */
    public function manageMembers(User $user, DutyShift $shift, DutyShiftMember|DutyShiftSwapRequest|null $subject = null): Response
    {
        $seat = $this->isPlanner($user) ? null : $this->supervisorSeat($user, $shift);
        if (! $this->isPlanner($user) && $seat === null) {
            return $this->notFound();
        }
        if ($subject !== null && $subject->duty_shift_id !== $shift->id) {
            return $this->notFound();
        }
        if ($subject instanceof DutyShiftMember && $seat !== null && $subject->id === $seat->id) {
            return Response::deny();
        }

        return $subject instanceof DutyShiftSwapRequest && $this->isOwnRequest($user, $subject) ? Response::deny() : Response::allow();
    }

    /** An own seat on a published shift that has not started; the Action asks again under the lock of the shift. */
    public function requestSwap(User $user, DutyShift $shift): Response
    {
        if ($shift->published_at === null || $this->ownSeat($user, $shift) === null) {
            return $this->notFound();
        }

        return $user->can(PermissionKeys::SHIFT_SWAPS_REQUEST_OWN) && $shift->isLive() && $shift->starts_at > $this->clock->now()
            ? Response::allow()
            : Response::deny();
    }

    /** Only the colleague the request names. */
    public function answerSwap(User $user, DutyShift $shift, DutyShiftSwapRequest $request): Response
    {
        $isNamed = $request->duty_shift_id === $shift->id && $request->to_doctor_id !== null
            && DoctorRows::ownIds($user)->where('id', $request->to_doctor_id)->exists();
        if (! $isNamed) {
            return $this->notFound();
        }

        return $user->can(PermissionKeys::SHIFT_SWAPS_REQUEST_OWN) ? Response::allow() : Response::deny();
    }

    /** Only the one who asked. */
    public function withdrawSwap(User $user, DutyShift $shift, DutyShiftSwapRequest $request): Response
    {
        if ($request->duty_shift_id !== $shift->id || $request->requested_by !== $user->id) {
            return $this->notFound();
        }

        return $user->can(PermissionKeys::SHIFT_SWAPS_REQUEST_OWN) ? Response::allow() : Response::deny();
    }

    private function isPlanner(User $user): bool
    {
        return DoctorRows::staffHolds($user, PermissionKeys::DOCTOR_ROSTER_MANAGE);
    }

    /** The seat alone is not enough: a doctor who is suspended or has left keeps it on paper and manages nobody. */
    private function supervisorSeat(User $user, DutyShift $shift): ?DutyShiftMember
    {
        if ($shift->published_at === null || $shift->status === ShiftStatus::Cancelled->value || ! $user->can(PermissionKeys::DOCTOR_ROSTER_MANAGE)) {
            return null;
        }
        $seat = $this->ownSeat($user, $shift);

        if ($seat?->role !== MemberRole::Supervisor->value) {
            return null;
        }

        return Doctor::query()->whereKey($seat->doctor_id)->where('status', DoctorStatus::Approved->value)->exists() ? $seat : null;
    }

    private function ownSeat(User $user, DutyShift $shift): ?DutyShiftMember
    {
        return DutyShiftMember::query()->where('duty_shift_id', $shift->id)->whereIn('doctor_id', DoctorRows::ownIds($user))->first();
    }

    /** One person may hold a staff login and a doctor login, so the seat's doctor is compared by NotSelfRule too. */
    private function isOwnRequest(User $user, DutyShiftSwapRequest $request): bool
    {
        if ($request->requested_by === $user->id) {
            return true;
        }
        $doctorId = $request->member?->doctor_id;

        return $doctorId !== null && $this->self->isSelf($user, $doctorId);
    }
}
