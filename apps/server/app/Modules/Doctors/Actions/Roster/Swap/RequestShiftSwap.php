<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Roster\Swap;

use App\Core\Audit\AuditLogger;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\SwapKind;
use App\Modules\Doctors\Enums\SwapStatus;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Doctors\Support\SeatRules;
use App\Modules\Doctors\Support\SwapNotices;
use App\Modules\Doctors\Support\SwapRequests;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * A doctor asks a colleague to take the own seat, or gives it up (plan-WP-11 decision 45), before the shift starts. The seat
 * stays theirs until somebody decides.
 *
 * A colleague who cannot come is refused with ONE answer, whatever the cause (review M4): a doctor never learns here that
 * another one is suspended, booked or on another shift. The check is a help only; the approval asks it again under the locks.
 */
final class RequestShiftSwap
{
    public function __construct(
        private readonly SwapRequests $requests,
        private readonly SeatRules $rules,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws DoctorProblem|StaleWrite */
    public function handle(User $actor, DutyShift $shift, SwapKind $kind, ?string $toDoctorId, ?string $note): DutyShiftSwapRequest
    {
        // An own seat, and the key. Whether the shift has started is asked under its lock, where the answer is a 409.
        Gate::forUser($actor)->authorize('viewOwn', $shift);
        Gate::forUser($actor)->authorize(PermissionKeys::SHIFT_SWAPS_REQUEST_OWN);
        if ($toDoctorId === null && $kind === SwapKind::Swap) {
            throw SwapRequests::refuse('colleague_needed', 422, 'to_doctor_id');
        }
        $toDoctorId = $toDoctorId === null ? null : strtolower($toDoctorId);
        $note = trim((string) $note);

        return DB::transaction(function () use ($actor, $shift, $kind, $toDoctorId, $note): DutyShiftSwapRequest {
            $shift = $this->requests->coming($shift->id);
            $seat = DutyShiftMember::query()->where('duty_shift_id', $shift->id)->whereIn('doctor_id', DoctorRows::ownIds($actor))->whereNull('checked_out_at')->first()
                ?? throw new StaleWrite;
            if (DutyShiftSwapRequest::query()->where('duty_shift_member_id', $seat->id)->where('status', SwapStatus::Open->value)->exists()) {
                throw SwapRequests::refuse('swap_open');
            }
            if ($toDoctorId !== null && ! $this->canTake($shift, $seat, $toDoctorId)) {
                throw SwapRequests::refuse('colleague_not_available', 422, 'to_doctor_id');
            }

            $request = DutyShiftSwapRequest::query()->create([
                'duty_shift_id' => $shift->id, 'duty_shift_member_id' => $seat->id, 'requested_by' => $actor->id, 'kind' => $kind->value,
                'note' => $note === '' ? null : $note, 'to_doctor_id' => $toDoctorId, 'colleague_answer' => $toDoctorId === null ? null : 'waiting',
                'status' => SwapStatus::Open->value,
            ]);
            $this->audit->audit('duty_swap.requested', $request, after: [
                'duty_shift_id' => $shift->id, 'kind' => $kind->value, 'to_doctor_id' => $toDoctorId, 'note' => $request->note, 'status' => $request->status,
            ]);
            if ($toDoctorId === null) {
                SwapNotices::waiting($shift, $actor->id);
            } else {
                SwapNotices::send(SwapNotices::ASKED, $shift, $request->colleague?->user_id);
            }

            return $request->refresh();
        }, 3);
    }

    /** Not on this shift in any way (the one who asks is), and free and allowed to take the seat. */
    private function canTake(DutyShift $shift, DutyShiftMember $seat, string $doctorId): bool
    {
        return ! DutyShiftMember::query()->where('duty_shift_id', $shift->id)->where('doctor_id', $doctorId)->exists()
            && $this->rules->refusal($doctorId, MemberRole::from($seat->role), $shift->speciality_id, $shift->starts_at, $shift->ends_at, $shift->id) === null;
    }
}
