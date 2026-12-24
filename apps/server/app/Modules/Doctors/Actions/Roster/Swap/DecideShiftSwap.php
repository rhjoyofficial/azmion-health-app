<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Roster\Swap;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\SwapStatus;
use App\Modules\Doctors\Events\DutyMemberReplaced;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\SeatRules;
use App\Modules\Doctors\Support\ShiftDesk;
use App\Modules\Doctors\Support\ShiftLock;
use App\Modules\Doctors\Support\ShiftSeats;
use App\Modules\Doctors\Support\SwapNotices;
use App\Modules\Doctors\Support\SwapRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Operations, or the supervisor of the shift, decide a swap request, never an own one (plan-WP-11 decision 45): not one about
 * the seat they give away, and not one that gives them the seat (403 `own_record`). A yes puts the colleague into the seat in
 * one transaction: a seat given up always gets somebody else (Joy, CR-32), so an open request needs a colleague named here,
 * and a request that names one waits for that colleague's yes.
 *
 * Lock order (decision 31): both calendars, the shift row, the request, the seat. Everything that was true when the page was
 * opened is asked again after those locks: the start of the shift, who may decide, the request, and the new doctor.
 */
final class DecideShiftSwap
{
    public function __construct(
        private readonly ShiftDesk $desk,
        private readonly SwapRequests $requests,
        private readonly SeatRules $rules,
        private readonly NotSelfRule $self,
        private readonly ShiftSeats $seats,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  string|null  $doctorId  who takes the seat of an open request
     * @param  string|null  $version  the version of the request the page showed: new hours of the shift make it stale
     *
     * @throws DoctorProblem|StaleWrite
     */
    public function handle(User $actor, DutyShiftSwapRequest $request, bool $approves, ?string $doctorId, ?string $reason, ?string $version): DutyShiftSwapRequest
    {
        $reason = $this->desk->memberEditor($actor, $request->dutyShift, $reason, $request);
        if (! $approves && $reason === null) {
            throw SwapRequests::refuse('reason_needed', 422, 'reason');
        }
        $doctorId = $doctorId === null ? null : strtolower($doctorId);

        return $this->desk->write(fn (): DutyShiftSwapRequest => $approves
            ? $this->approve($actor, $request->id, $doctorId, $reason, $version)
            : $this->decline($actor, $request->id, (string) $reason, $version));
    }

    private function decline(User $actor, string $requestId, string $reason, ?string $version): DutyShiftSwapRequest
    {
        $request = DutyShiftSwapRequest::query()->findOrFail($requestId);
        $shift = $this->requests->coming($request->duty_shift_id);
        $this->assertMayDecide($actor, $shift, $request, $request->to_doctor_id);
        $this->assertSeen($request, $version);
        $this->decide($request, $actor, SwapStatus::Declined, null, $reason);
        SwapNotices::send(SwapNotices::DECIDED, $shift, $request->requested_by, $request->colleague?->user_id);

        return $request;
    }

    private function approve(User $actor, string $requestId, ?string $doctorId, ?string $reason, ?string $version): DutyShiftSwapRequest
    {
        // Without a lock, only to learn whose calendars to take.
        $request = DutyShiftSwapRequest::query()->with('member')->findOrFail($requestId);
        $from = $request->member->doctor_id ?? throw SwapRequests::refuse('swap_already_decided');
        if ($request->to_doctor_id !== null && $doctorId !== null && $doctorId !== $request->to_doctor_id) {
            throw SwapRequests::refuse('colleague_named', 422, 'doctor_id');
        }
        $to = $request->to_doctor_id ?? $doctorId ?? throw SwapRequests::refuse('colleague_needed', 422, 'doctor_id');

        $members = ShiftLock::takeForSwap($request->duty_shift_id, $from, $to);
        $shift = $this->requests->coming($request->duty_shift_id);
        $this->assertMayDecide($actor, $shift, $request, $to);
        $this->assertSeen($request, $version);
        // The request first: once it is approved, the seat that goes closes nothing (ShiftSeats::vacate).
        $this->decide($request, $actor, SwapStatus::Approved, $to, $reason);

        $seat = DutyShiftMember::query()->whereKey($request->duty_shift_member_id)->where('doctor_id', $from)->whereNull('checked_out_at')->first() ?? throw new StaleWrite;
        if (in_array($to, $members, true)) {
            throw ShiftDesk::refuse('already_on_shift', 422, 'doctor_id');
        }
        $role = MemberRole::from($seat->role);
        $this->rules->assertFits($actor, $to, $role, $shift->speciality_id, $shift->starts_at, $shift->ends_at, $shift->id);

        // The old seat goes before the new one comes: a shift has one supervisor at every moment (decision 42).
        $this->seats->vacate($seat, $actor, $reason);
        $new = DutyShiftMember::query()->create(['duty_shift_id' => $shift->id, 'doctor_id' => $to, 'role' => $role->value, 'availability' => DutyAvailability::Off->value]);
        $this->audit->audit('duty_member.added', $new, [], ['doctor_id' => $to, 'role' => $role->value, 'duty_shift_id' => $shift->id], $reason);
        $this->desk->reconcile([$from, $to]);
        ShiftLock::touch($shift->id);

        event(new DutyMemberReplaced($shift->id, $from, $to));
        // "Decided" goes to who knew of the request; the duty itself is told to both, so nobody has to guess what it means.
        SwapNotices::send(SwapNotices::DECIDED, $shift, $request->requested_by, $request->colleague?->user_id);
        $this->desk->tell($shift, [$from], 'doctor.shift_cancelled');
        $this->desk->tell($shift, [$to], 'doctor.shift_published');

        return $request->refresh();
    }

    /**
     * Again under the lock of the shift: a supervisor who was replaced a moment ago decides nothing any more. The policy
     * looks at the side that gives the seat away; $to is the doctor who would get it.
     */
    private function assertMayDecide(User $actor, DutyShift $shift, DutyShiftSwapRequest $request, ?string $to): void
    {
        Gate::forUser($actor)->authorize('manageMembers', [$shift, $request]);
        if ($to !== null) {
            $this->self->assertNotSelf($actor, $to);
        }
    }

    /**
     * The decider read these hours and this seat (SwapRequests::askAgain moves the version with them). A request that is
     * decided already is told as that, by decide(), and not as an old page.
     */
    private function assertSeen(DutyShiftSwapRequest $request, ?string $version): void
    {
        if ($request->refresh()->status === SwapStatus::Open->value && ! ETag::matches($version, ETag::forModel($request))) {
            throw new StaleWrite;
        }
    }

    /** Only while it is open, and with the yes of the colleague it names: the later of two deciders changes nothing. */
    private function decide(DutyShiftSwapRequest $request, User $actor, SwapStatus $to, ?string $doctorId, ?string $reason): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        $needsYes = $to === SwapStatus::Approved ? " AND (to_doctor_id IS NULL OR colleague_answer = 'accepted')" : '';
        $decided = DB::update(
            "UPDATE duty_shift_swap_requests SET status = ?, replaced_by_doctor_id = ?, decided_by = ?, decided_at = ?, decided_reason = ?, updated_at = ?
              WHERE id = ? AND status = 'open'{$needsYes}",
            [$to->value, $doctorId, $actor->id, $now, $reason, $now, $request->id],
        );
        $request->refresh();
        if ($decided === 0) {
            throw SwapRequests::refuse($request->status === SwapStatus::Open->value ? 'swap_not_accepted' : 'swap_already_decided');
        }
        $this->audit->audit('duty_swap.decided', $request, ['status' => SwapStatus::Open->value], ['status' => $to->value, 'replaced_by_doctor_id' => $doctorId], $reason);
    }
}
