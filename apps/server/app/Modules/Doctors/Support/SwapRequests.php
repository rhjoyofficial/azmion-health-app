<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\ShiftStatus;
use App\Modules\Doctors\Enums\SwapCloseReason;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use Illuminate\Support\Facades\DB;

/**
 * What the Actions on a swap request share: the shift under its lock, the refusals, and a question that is asked again.
 * And the ends of a swap request that nobody decided (plan-WP-11 decision 45). Whoever removes a seat, cancels a shift or
 * marks a doctor as left closes the open requests first, in the same transaction, and both doctors are told. The caller
 * holds the shift row already (lock order of decision 31), so an approval and a removal of one seat never both happen:
 * each takes the request only while it is `open`.
 */
final class SwapRequests
{
    public function __construct(
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    public static function refuse(string $problem, int $status = 409, string $field = 'form'): DoctorProblem
    {
        return new DoctorProblem($problem, $status, $field, 'roster_swaps');
    }

    /**
     * The shift, with its row locked: published, not cancelled, and not started by the clock. A stopped tick opens nothing.
     *
     * @throws DoctorProblem 409 `shift_cancelled`, `shift_started`
     */
    public function coming(string $shiftId): DutyShift
    {
        if (DB::update('UPDATE duty_shifts SET updated_at = updated_at WHERE id = ?::uuid', [$shiftId]) === 0) {
            throw new StaleWrite;
        }
        $shift = DutyShift::query()->findOrFail($shiftId);
        if ($shift->status === ShiftStatus::Cancelled->value) {
            throw ShiftDesk::refuse('shift_cancelled');
        }
        if ($shift->published_at === null || ! $shift->isLive() || $shift->starts_at <= $this->clock->now()) {
            throw ShiftDesk::refuse('shift_started');
        }

        return $shift;
    }

    /**
     * Whether a request on this shift still waits for a decision. The caller holds the shift row, which RequestShiftSwap
     * takes too. By the clock: once the shift has started its requests are over, also when the tick is late.
     */
    public function isOpenOn(DutyShift $shift): bool
    {
        return $shift->starts_at > $this->clock->now()
            && DutyShiftSwapRequest::query()->where('duty_shift_id', $shift->id)->where('status', 'open')->exists();
    }

    /** The same question for one seat of the shift. */
    public function isOpenFor(DutyShift $shift, string $memberId): bool
    {
        return $shift->starts_at > $this->clock->now()
            && DutyShiftSwapRequest::query()->where('duty_shift_member_id', $memberId)->where('status', 'open')->exists();
    }

    /**
     * The hours of the shift or the role of the seat changed: a yes was given for something else, so the named colleague is
     * asked again. The version of every open request moves, so an answer or a decision from the older page is stale. The
     * caller holds the shift row and has saved the change.
     * Nothing for a shift that has started: its requests are over.
     */
    public function askAgain(DutyShift $shift, ?string $memberId = null): void
    {
        if ($shift->starts_at <= $this->clock->now()) {
            return;
        }
        $open = DutyShiftSwapRequest::query()->with('colleague')->where('duty_shift_id', $shift->id)->where('status', 'open')
            ->when($memberId !== null, fn ($query) => $query->where('duty_shift_member_id', $memberId))->orderBy('id')->get();
        foreach ($open as $request) {
            // The one who asked may take it back at this moment: only what is open still is asked again.
            if (DB::update("UPDATE duty_shift_swap_requests SET colleague_answer = CASE WHEN to_doctor_id IS NOT NULL THEN 'waiting' END, colleague_answered_at = NULL
                             WHERE id = ? AND status = 'open'", [$request->id]) === 0) {
                continue;
            }
            // Also when no column changed: whoever decides on it read the old hours.
            ETag::touch('duty_shift_swap_requests', $request->id);
            if ($request->to_doctor_id === null) {
                continue; // nobody is named, so nobody is asked
            }
            if ($request->colleague_answer !== 'waiting') {
                $this->audit->audit('duty_swap.answered', $request, ['colleague_answer' => $request->colleague_answer], ['colleague_answer' => 'waiting'], 'shift changed');
            }
            SwapNotices::send(SwapNotices::ASKED, $shift, $request->colleague?->user_id);
        }
    }

    /** The open request of one seat, before the seat goes. @return int how many were closed */
    public function closeForMember(string $memberId, User $actor, SwapCloseReason $reason): int
    {
        return $this->close('duty_shift_member_id', $memberId, $actor, $reason);
    }

    /** The open requests that ask this doctor for a yes: one who leaves answers no more. @return int how many were closed */
    public function closeForColleague(string $doctorId, User $actor, SwapCloseReason $reason): int
    {
        return $this->close('to_doctor_id', $doctorId, $actor, $reason);
    }

    /** Every open request of a shift that is cancelled. @return int how many were closed */
    public function closeForShift(string $shiftId, User $actor): int
    {
        return $this->close('duty_shift_id', $shiftId, $actor, SwapCloseReason::ShiftCancelled);
    }

    /**
     * The open requests of a shift that has started, by the clock; nothing for a shift that has not. Called by the shift
     * tick. Nobody decided them, so no name stands beside them.
     *
     * @return int how many expired
     */
    public function expireStarted(string $shiftId): int
    {
        return DB::transaction(function () use ($shiftId): int {
            $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
            $rows = DB::select(
                "UPDATE duty_shift_swap_requests r SET status = 'expired', updated_at = ?
                   FROM duty_shifts s
                  WHERE s.id = r.duty_shift_id AND r.duty_shift_id = ? AND r.status = 'open' AND s.starts_at <= ?
                 RETURNING r.id",
                [$now, $shiftId, $now],
            );
            foreach ($this->requests($rows) as $request) {
                $this->audit->audit('duty_swap.expired', $request, ['status' => 'open'], ['status' => 'expired']);
            }

            return count($rows);
        });
    }

    private function close(string $column, string $id, User $actor, SwapCloseReason $reason): int
    {
        return DB::transaction(function () use ($column, $id, $actor, $reason): int {
            $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
            $rows = DB::select(
                "UPDATE duty_shift_swap_requests SET status = 'closed', decided_by = ?, decided_at = ?, decided_reason = ?, updated_at = ?
                  WHERE {$column} = ? AND status = 'open' RETURNING id",
                [$actor->id, $now, $reason->value, $now, $id],
            );
            foreach ($this->requests($rows) as $request) {
                $this->audit->audit('duty_swap.closed', $request, ['status' => 'open'], ['status' => 'closed'], $reason->value);
                SwapNotices::send(SwapNotices::CLOSED, $request->dutyShift, $request->requested_by, $request->colleague?->user_id);
            }

            return count($rows);
        });
    }

    /**
     * @param  array<array-key, object>  $rows
     * @return iterable<DutyShiftSwapRequest>
     */
    private function requests(array $rows): iterable
    {
        return DutyShiftSwapRequest::query()->with(['dutyShift', 'colleague'])->whereKey(array_column($rows, 'id'))->orderBy('id')->get();
    }
}
