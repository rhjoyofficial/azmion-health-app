<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Enums\SwapCloseReason;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use Illuminate\Support\Facades\DB;

/**
 * The ends of a swap request that nobody decided (plan-WP-11 decision 45). Whoever removes a seat, cancels a shift or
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

    /** The open request of one seat, before the seat goes. @return int how many were closed */
    public function closeForMember(string $memberId, User $actor, SwapCloseReason $reason): int
    {
        return $this->close('duty_shift_member_id', $memberId, $actor, $reason);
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
                $this->tell($request);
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

    /** The one who asked and the named colleague, if there is one. */
    private function tell(DutyShiftSwapRequest $request): void
    {
        $start = DhakaTime::toDhaka($request->dutyShift->starts_at);
        $values = ['date' => DateFormat::date($start), 'time' => DateFormat::time($start)];
        foreach (array_unique(array_filter([$request->requested_by, $request->colleague?->user_id])) as $userId) {
            DoctorNotices::sendAfterCommit($userId, 'doctor.shift_swap_closed', $values);
        }
    }
}
