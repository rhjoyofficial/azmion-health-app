<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Roster\Swap;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\SwapStatus;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\SwapNotices;
use App\Modules\Doctors\Support\SwapRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The named colleague says yes or no, once (plan-WP-11 decision 45). A no ends the request, and the seat is free for a new
 * one at once. A yes moves nobody: it lets operations or the supervisor decide.
 */
final class AnswerShiftSwap
{
    public function __construct(
        private readonly SwapRequests $requests,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  string|null  $version  the version of the request the page showed: new hours of the shift make it stale
     *
     * @throws DoctorProblem|StaleWrite
     */
    public function handle(User $actor, DutyShiftSwapRequest $request, bool $accepts, ?string $version): DutyShiftSwapRequest
    {
        Gate::forUser($actor)->authorize('answerSwap', [$request->dutyShift, $request]);

        return DB::transaction(function () use ($actor, $request, $accepts, $version): DutyShiftSwapRequest {
            // Under the lock of the shift row nobody changes its hours, so the version cannot move after this line.
            $shift = $this->requests->coming($request->duty_shift_id);
            $now = DutyShiftSwapRequest::query()->findOrFail($request->id);
            $waits = $now->status === SwapStatus::Open->value && $now->colleague_answer === 'waiting';
            if ($waits && ! ETag::matches($version, ETag::forModel($now))) {
                throw new StaleWrite;
            }

            $after = $accepts ? ['colleague_answer' => 'accepted', 'status' => SwapStatus::Open->value] : ['colleague_answer' => 'declined', 'status' => SwapStatus::ColleagueDeclined->value];
            $at = $this->clock->now()->format('Y-m-d H:i:s.uP');
            $answered = DB::update(
                "UPDATE duty_shift_swap_requests SET colleague_answer = ?, status = ?, colleague_answered_at = ?, updated_at = ?
                  WHERE id = ? AND status = 'open' AND colleague_answer = 'waiting'",
                [$after['colleague_answer'], $after['status'], $at, $at, $request->id],
            );
            $now->refresh();
            if ($answered === 0) {
                throw SwapRequests::refuse(in_array($now->colleague_answer, ['accepted', 'declined'], true) ? 'swap_already_answered' : 'swap_already_decided');
            }

            $this->audit->audit('duty_swap.answered', $now, ['colleague_answer' => 'waiting', 'status' => SwapStatus::Open->value], $after);
            SwapNotices::send(SwapNotices::ANSWERED, $shift, $now->requested_by);
            if ($accepts) {
                SwapNotices::waiting($shift, $now->requested_by);
            }

            return $now;
        }, 3);
    }
}
