<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Roster\Swap;

use App\Core\Audit\AuditLogger;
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
 * The one who asked takes it back, while it is open (plan-WP-11 decision 45). It takes the request row alone, so it needs no
 * other lock. The named colleague is told: they may have said yes and keep the day free.
 */
final class WithdrawShiftSwap
{
    public function __construct(
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws DoctorProblem 409 `swap_already_decided` */
    public function handle(User $actor, DutyShiftSwapRequest $request): void
    {
        Gate::forUser($actor)->authorize('withdrawSwap', [$request->dutyShift, $request]);

        DB::transaction(function () use ($request): void {
            $withdrawn = DB::update("UPDATE duty_shift_swap_requests SET status = 'withdrawn', updated_at = ? WHERE id = ? AND status = 'open'",
                [$this->clock->now()->format('Y-m-d H:i:s.uP'), $request->id]);
            if ($withdrawn === 0) {
                throw SwapRequests::refuse('swap_already_decided');
            }

            $request->refresh();
            $this->audit->audit('duty_swap.withdrawn', $request, ['status' => SwapStatus::Open->value], ['status' => $request->status]);
            SwapNotices::send(SwapNotices::CLOSED, $request->dutyShift, $request->colleague?->user_id);
        }, 3);
    }
}
