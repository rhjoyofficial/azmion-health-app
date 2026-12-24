<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Enums\ShiftStatus;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\PermissionKeys;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * What every write of the roster shares (plan-WP-11 decisions 40 to 42): who may, the transaction with its retry, the
 * free times of the doctors it touches, and the message to them.
 */
final class ShiftDesk
{
    public function __construct(
        private readonly AccessGuard $guard,
        private readonly Clock $clock,
        private readonly ReconcileSlots $reconcile,
    ) {}

    /** A shift, its times, publish, cancel, copy: staff only. @return string the reason, trimmed */
    public function planner(User $actor, string $reason, ?DutyShift $shift = null): string
    {
        Gate::forUser($actor)->authorize('manage', $shift ?? DutyShift::class);

        return $this->guard->check($actor, PermissionKeys::DOCTOR_ROSTER_MANAGE, $reason, stepUp: false);
    }

    /**
     * The members of a shift: staff with a reason, or the supervisor of that shift, who is asked for none. $subject: the
     * seat that goes, or the swap request that is decided.
     */
    public function memberEditor(User $actor, DutyShift $shift, ?string $reason, DutyShiftMember|DutyShiftSwapRequest|null $subject = null): ?string
    {
        Gate::forUser($actor)->authorize('manageMembers', $subject === null ? $shift : [$shift, $subject]);
        if ($actor->account_kind === 'staff') {
            return $this->guard->check($actor, PermissionKeys::DOCTOR_ROSTER_MANAGE, (string) $reason, stepUp: false);
        }

        return trim((string) $reason) === '' ? null : $this->guard->check($actor, PermissionKeys::DOCTOR_ROSTER_MANAGE, (string) $reason, stepUp: false);
    }

    /**
     * The transaction of a roster write. A patient who takes a time between our own check and the write is found by the
     * overlap guard of the database: the same answer, without the times.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function write(Closure $work): mixed
    {
        try {
            return DB::transaction($work, 3);
        } catch (QueryException $e) {
            if ($e->getCode() === '23514' && str_contains($e->getMessage(), 'duty shift overlaps held or booked slot')) {
                throw new DoctorProblem('slot_clash', 422, 'doctor_id', 'roster');
            }
            throw $e;
        }
    }

    /** The shift as it stands now that its row is locked. */
    public function locked(DutyShift $shift): DutyShift
    {
        return DutyShift::query()->whereKey($shift->id)->firstOrFail();
    }

    /** @throws DoctorProblem 409 for a cancelled shift, and for one that is over */
    public function assertStillOpen(DutyShift $shift): void
    {
        if ($shift->status === ShiftStatus::Cancelled->value) {
            throw self::refuse('shift_cancelled');
        }
        if ($shift->status === ShiftStatus::Closed->value || $shift->ends_at <= $this->clock->now()) {
            throw self::refuse('shift_over');
        }
    }

    /** By the clock and never by the status: a stopped tick opens nothing. */
    public function hasStarted(DutyShift $shift): bool
    {
        return $shift->starts_at <= $this->clock->now();
    }

    public static function refuse(string $problem, int $status = 409, string $field = 'form'): DoctorProblem
    {
        return new DoctorProblem($problem, $status, $field, 'roster');
    }

    /**
     * Brings the free times of these doctors up to date: what stands inside a live shift goes, what is free again comes back.
     *
     * @param  list<string>  $doctorIds
     */
    public function reconcile(array $doctorIds): void
    {
        $ids = array_values(array_unique($doctorIds));
        sort($ids, SORT_STRING);
        foreach ($ids as $doctorId) {
            $this->reconcile->handle($doctorId);
        }
    }

    /**
     * After the commit: the date and the hours of the shift, never a reason typed by staff and never another name.
     *
     * @param  list<string>  $doctorIds
     */
    public function tell(DutyShift $shift, array $doctorIds, string $key): void
    {
        $from = DhakaTime::toDhaka($shift->starts_at);
        $values = ['date' => DateFormat::date($from), 'from' => DateFormat::time($from), 'to' => DateFormat::time(DhakaTime::toDhaka($shift->ends_at))];
        foreach (DB::table('doctors')->whereIn('id', $doctorIds)->orderBy('id')->pluck('user_id') as $userId) {
            DoctorNotices::sendAfterCommit((string) $userId, $key, $values);
        }
    }
}
