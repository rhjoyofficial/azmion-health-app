<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\SwapCloseReason;
use App\Modules\Doctors\Events\DoctorStatusChanged;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\DoctorNotices;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\EmptySeats;
use App\Modules\Doctors\Support\LeftDoctorData;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\ReviewGuard;
use App\Modules\Doctors\Support\ShiftLock;
use App\Modules\Doctors\Support\SupervisedShifts;
use App\Modules\Doctors\Support\SwapRequests;
use App\Modules\Foundation\Actions\RevokeRole;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\SecondStepLock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Suspend, bring back, hide, show again, mark as left (plan-WP-11 decision 23). Suspension stops all work. Hiding takes the
 * doctor off the public list and off sale and nothing else: duty goes on. Leaving is final.
 *
 * Mark as left never leaves a published shift without a supervisor. The order of its locks is the order of decision 31: the
 * `users` row (RevokeRole takes it again), the `doctors` row, the calendar, every shift the doctor has a seat on; and only
 * then the shifts are read again and judged. A publish takes the calendar of every member first, so it is either seen here
 * or finds the seat gone.
 *
 * Its last step removes what the doctor needed to work here (`LeftDoctorData`). While a hold keeps that data the doctor has
 * left all the same, and the night job asks again.
 */
final class SetDoctorStatus
{
    public const string SUSPEND = 'suspend';

    public const string REINSTATE = 'reinstate';

    public const string HIDE = 'hide';

    public const string UNHIDE = 'unhide';

    public const string MARK_LEFT = 'mark_left';

    /**
     * What the page and the request take.
     *
     * @var list<string>
     */
    public const array OFFERED = [self::SUSPEND, self::REINSTATE, self::HIDE, self::UNHIDE, self::MARK_LEFT];

    private const array ROLES = ['DOC', 'DUT', 'SUP'];

    public function __construct(
        private readonly Clock $clock,
        private readonly ReviewGuard $guard,
        private readonly NotSelfRule $notSelf,
        private readonly SecondStepLock $lock,
        private readonly RecomputeBookability $recompute,
        private readonly TakeWorkAway $takeAway,
        private readonly SupervisedShifts $supervised,
        private readonly SwapRequests $swaps,
        private readonly EmptySeats $empty,
        private readonly RevokeRole $revoke,
        private readonly LeftDoctorData $leftData,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<string> what can be done with this doctor now */
    public static function possible(Doctor $doctor): array
    {
        $hide = $doctor->is_hidden ? self::UNHIDE : self::HIDE;

        return match ($doctor->status) {
            DoctorStatus::Approved->value => [self::SUSPEND, $hide, self::MARK_LEFT],
            DoctorStatus::Suspended->value => [self::REINSTATE, $hide, self::MARK_LEFT],
            default => [],
        };
    }

    /** @throws DoctorProblem|StaleWrite */
    public function handle(User $actor, string $doctorId, string $action, string $reason, ?string $version): void
    {
        $this->guard->check($actor, PermissionKeys::DOCTORS_SUSPEND);
        $reason = ReviewGuard::reason($reason);

        DB::transaction(function () use ($actor, $doctorId, $action, $reason, $version): void {
            if ($action === self::MARK_LEFT) {
                $this->lock->lockUser(DB::table('doctors')->where('id', $doctorId)->value('user_id') ?? throw new ModelNotFoundException);
            }
            ETag::check('doctors', $doctorId, $version);
            $doctor = Doctor::query()->whereNull('erased_at')->findOrFail($doctorId);
            $this->guard->stillHolds($actor, PermissionKeys::DOCTORS_SUSPEND);
            $this->notSelf->assertNotSelf($actor, $doctorId);
            if (! in_array($action, self::possible($doctor), true)) {
                throw new DoctorProblem('status_not_possible', 409, namespace: 'doctors_admin');
            }

            match ($action) {
                self::SUSPEND => $this->suspend($doctor, $actor, $reason),
                self::REINSTATE => $this->reinstate($doctor, $actor, $reason),
                self::MARK_LEFT => $this->markLeft($doctor, $actor, $reason),
                default => $this->hide($doctor, $action === self::HIDE, $reason),
            };
            ETag::touch('doctors', $doctorId);
        }, 3);
    }

    private function suspend(Doctor $doctor, User $actor, string $reason): void
    {
        $was = $doctor->is_bookable;
        $this->move($doctor, DoctorStatus::Suspended, $actor, $reason);
        $this->takeAway->handle($doctor->id, 'suspended', $was, $actor);
        DoctorNotices::sendAfterCommit($doctor->user_id, 'doctor.status_suspended');
    }

    private function reinstate(Doctor $doctor, User $actor, string $reason): void
    {
        $this->move($doctor, DoctorStatus::Approved, $actor, $reason);
        $this->recompute->handle($doctor->id, false);
        DoctorNotices::sendAfterCommit($doctor->user_id, 'doctor.status_reinstated');
    }

    private function hide(Doctor $doctor, bool $hidden, string $reason): void
    {
        $was = $doctor->is_bookable;
        // The database lets no hidden doctor be bookable, so both go in one statement.
        $doctor->fill(['is_hidden' => $hidden, ...($hidden ? ['is_bookable' => false] : [])])->save();
        $this->audit->audit('doctor.hidden', $doctor, ['is_hidden' => ! $hidden], ['is_hidden' => $hidden], $reason);
        $changes = $this->recompute->handle($doctor->id, $was);
        if ($hidden) {
            ScheduleClash::tell($doctor->id, 'hidden', $changes);
        }
    }

    private function markLeft(Doctor $doctor, User $actor, string $reason): void
    {
        $was = $doctor->is_bookable;
        $shiftIds = ShiftLock::takeSeatsOf($doctor->id);
        // Read again under the locks: what the page showed may be old.
        $supervised = $this->supervised->of($doctor->id);
        if ($supervised !== []) {
            throw new DoctorProblem('supervises_shifts', 409, namespace: 'doctors_admin', facts: ['shifts' => SupervisedShifts::facts($supervised)]);
        }
        $now = $this->clock->now();
        $shifts = DutyShift::query()->whereKey($shiftIds)->orderBy('id')->get();
        if ($shifts->contains(fn (DutyShift $shift): bool => $shift->isRunningAt($now))) {
            throw new DoctorProblem('on_shift_now', 409, namespace: 'doctors_admin');
        }

        // A suspended doctor's seats were empty already, and operations were told then.
        $lost = $doctor->status === DoctorStatus::Approved->value ? $this->empty->of($doctor->id) : [];
        foreach ($shifts as $shift) {
            foreach (DutyShiftMember::query()->where('duty_shift_id', $shift->id)->where('doctor_id', $doctor->id)->orderBy('id')->get() as $seat) {
                $this->swaps->closeForMember($seat->id, $actor, SwapCloseReason::DoctorLeft);
                $this->giveUp($seat, $actor);
            }
            ShiftLock::touch($shift->id);
        }
        // What others ask this doctor for ends too: nobody is there to answer, and one open request blocks the next.
        $this->swaps->closeForColleague($doctor->id, $actor, SwapCloseReason::DoctorLeft);
        // With no plan left the slot rule wants nothing, so every free time goes.
        DB::table('schedule_templates')->where('doctor_id', $doctor->id)->delete();
        DB::table('schedule_exceptions')->where('doctor_id', $doctor->id)->where('ends_at', '>', $now->format('Y-m-d H:i:s.uP'))->delete();

        $this->move($doctor, DoctorStatus::Left, $actor, $reason);
        $this->takeAway->handle($doctor->id, 'left', $was, $actor, $lost);
        $user = $doctor->user()->sole();
        foreach (self::ROLES as $role) {
            $this->revoke->handle($user, $role);
        }
        $this->leftData->handle($doctor->id);
    }

    /**
     * The seat goes. One in which the doctor was on duty once is evidence and stays as an empty duty seat that is off (R10
     * (g)); the database would refuse the DELETE.
     */
    private function giveUp(DutyShiftMember $seat, User $actor): void
    {
        $before = ['role' => $seat->role];
        if ($seat->statusEvents()->exists()) {
            $seat->update(['role' => 'duty_doctor']);
        } else {
            $seat->delete();
        }
        $this->audit->audit('duty_member.removed', $seat, $before, ['role' => null], SwapCloseReason::DoctorLeft->value);
    }

    private function move(Doctor $doctor, DoctorStatus $to, User $actor, string $reason): void
    {
        $from = $doctor->status;
        // The floor of the database: only an approved doctor may be bookable. RecomputeBookability says what is true after.
        $doctor->is_bookable = false;
        $doctor->transitionTo($to, $reason, $actor);
        $this->audit->audit('doctor.status_changed', $doctor, ['status' => $from], ['status' => $to->value], $reason);
        event(new DoctorStatusChanged($doctor->id, $from, $to->value));
    }
}
