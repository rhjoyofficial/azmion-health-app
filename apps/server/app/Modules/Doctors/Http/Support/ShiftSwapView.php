<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftStatus;
use App\Modules\Doctors\Enums\SwapStatus;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\StaffBmdcReader;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as Rows;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The swap part of DC-18 and AD-14 (plan-WP-11 decision 45). Who reads what is the privacy review's (M4, M5, L7): a note is
 * for the named colleague while the question waits, for the supervisor and for operations; a reason goes back to the one who
 * asked only with a no; nobody is told who decided. A request counts as open until the shift starts, by the clock.
 */
final class ShiftSwapView
{
    public function __construct(
        private readonly RosterView $view,
        private readonly StaffBmdcReader $staff,
        private readonly Clock $clock,
    ) {}

    /**
     * `swapRequest` and `requestSwapUrl` of the reader's own seats: the newest request about each.
     *
     * @param  Collection<int, DutyShiftMember>  $ownSeats
     * @return array<string, array{swapRequest: array<string, mixed>|null, requestSwapUrl: string|null}> by member id
     */
    public function own(User $reader, Collection $ownSeats): array
    {
        $seats = (new Rows($ownSeats->all()))->loadMissing('dutyShift');
        $newest = DutyShiftSwapRequest::query()->whereIn('duty_shift_member_id', $seats->modelKeys())->where('requested_by', $reader->id)
            ->orderByDesc('created_at')->orderByDesc('id')->get()->unique('duty_shift_member_id')->keyBy('duty_shift_member_id');
        $names = $this->view->names(array_values($newest->pluck('to_doctor_id')->filter()->all()));
        $mayAsk = $reader->can(PermissionKeys::SHIFT_SWAPS_REQUEST_OWN);

        $rows = [];
        foreach ($seats as $seat) {
            $shift = $seat->dutyShift;
            $request = $newest->get($seat->id);
            $isAhead = $shift->isLive() && ! $this->view->hasStarted($shift);
            $isOpen = $request?->status === SwapStatus::Open->value;
            $url = PublicUrl::to("/console/shifts/{$shift->id}/swap-requests");
            $rows[$seat->id] = [
                'swapRequest' => $request === null ? null : [
                    'kind' => $request->kind,
                    'note' => $request->note,
                    'colleagueName' => $request->to_doctor_id === null ? null : ($names[$request->to_doctor_id] ?? ''),
                    'colleagueAnswer' => $request->colleague_answer,
                    'status' => $isOpen && ! $isAhead ? SwapStatus::Expired->value : $request->status,
                    'decidedReason' => self::reason($request),
                    'withdrawUrl' => $isOpen && $isAhead ? "{$url}/{$request->id}" : null,
                ],
                'requestSwapUrl' => $mayAsk && $isAhead && ! $isOpen && $seat->checked_out_at === null ? $url : null,
            ];
        }

        return $rows;
    }

    /**
     * `swapAsks`: requests that wait for the reader's yes or no.
     *
     * @return list<array<string, mixed>>
     */
    public function asks(User $reader): array
    {
        $open = $this->coming(DutyShiftSwapRequest::query()->whereIn('to_doctor_id', DoctorRows::ownIds($reader))->where('colleague_answer', 'waiting'));
        $names = $this->names($open);

        return array_values($open->map(fn (DutyShiftSwapRequest $request): array => [
            'shift' => $this->view->facts($request->dutyShift),
            'version' => ETag::forModel($request),
            'role' => $request->member->role ?? '',
            'requesterName' => $names[$request->member?->doctor_id] ?? '',
            'kind' => $request->kind,
            'note' => $request->note,
            'answerUrl' => PublicUrl::to("/console/shifts/{$request->duty_shift_id}/swap-requests/{$request->id}/answer"),
        ])->all());
    }

    /**
     * `swapDecisions` of a supervisor: the coming shifts they look after, whatever week is open, never the own request.
     *
     * @return list<array<string, mixed>>
     */
    public function decisions(User $reader): array
    {
        if (! $reader->can(PermissionKeys::DOCTOR_ROSTER_MANAGE)) {
            return [];
        }
        $supervised = DutyShiftMember::query()->select('duty_shift_id')->where('role', MemberRole::Supervisor->value)->whereIn('doctor_id', DoctorRows::supervisingIds($reader));

        return $this->toDecide($this->coming(DutyShiftSwapRequest::query()->whereIn('duty_shift_id', $supervised)->where('requested_by', '<>', $reader->id)),
            fn (DutyShiftSwapRequest $request): string => "/console/shifts/{$request->duty_shift_id}/swap-requests/{$request->id}/decision");
    }

    /**
     * `swapRequests` of AD-14: asked for while its tab is open only (review L7).
     *
     * @return list<array<string, mixed>>
     */
    public function open(User $reader): array
    {
        return $this->toDecide($this->coming(DutyShiftSwapRequest::query()), fn (DutyShiftSwapRequest $request): string => "/admin/roster/swap-requests/{$request->id}/decision",
            $this->ownDoctors($reader));
    }

    /**
     * Open requests of live shifts that have not started, the soonest shift first.
     *
     * @param  Builder<DutyShiftSwapRequest>  $query
     * @return Rows<int, DutyShiftSwapRequest>
     */
    private function coming(Builder $query): Rows
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');

        return $query->where('duty_shift_swap_requests.status', SwapStatus::Open->value)->with(['dutyShift.speciality', 'member'])
            ->whereHas('dutyShift', fn ($shift) => $shift->whereNotNull('published_at')->whereIn('status', [ShiftStatus::Planned->value, ShiftStatus::Active->value])->where('starts_at', '>', $now))
            ->get()->sortBy(fn (DutyShiftSwapRequest $request): string => $request->dutyShift->starts_at->utc()->format('Y-m-d H:i:s').$request->id)->values();
    }

    /**
     * `SwapDecisionRow`.
     *
     * @param  Rows<int, DutyShiftSwapRequest>  $open
     * @param  callable(DutyShiftSwapRequest): string  $path
     * @param  list<string>  $ownDoctors  requests of these, and requests that give one of these the seat, are the reader's own
     * @return list<array<string, mixed>>
     */
    private function toDecide(Rows $open, callable $path, array $ownDoctors = []): array
    {
        $names = $this->names($open);

        return array_values($open->map(function (DutyShiftSwapRequest $request) use ($names, $path, $ownDoctors): array {
            $canBeDecided = ($request->to_doctor_id === null || $request->colleague_answer === 'accepted')
                && array_intersect([$request->member?->doctor_id, $request->to_doctor_id], $ownDoctors) === [];

            return [
                'id' => $request->id,
                'version' => ETag::forModel($request),
                'shift' => $this->view->facts($request->dutyShift),
                'role' => $request->member->role ?? '',
                'requesterName' => $names[$request->member?->doctor_id] ?? '',
                'requesterDoctorId' => $request->member->doctor_id ?? null,
                'kind' => $request->kind,
                'note' => $request->note,
                'colleagueName' => $request->to_doctor_id === null ? null : ($names[$request->to_doctor_id] ?? ''),
                'colleagueAnswer' => $request->colleague_answer,
                'requestedAt' => RosterView::iso(CarbonImmutable::instance($request->created_at)),
                'needsColleague' => $request->to_doctor_id === null,
                'decideUrl' => $canBeDecided ? PublicUrl::to($path($request)) : null,
            ];
        })->all());
    }

    /**
     * @param  Rows<int, DutyShiftSwapRequest>  $requests
     * @return array<string, string>
     */
    private function names(Rows $requests): array
    {
        return $this->view->names(array_values($requests->flatMap(fn (DutyShiftSwapRequest $request): array => [$request->member?->doctor_id, $request->to_doctor_id])->filter()->all()));
    }

    /** What staff typed for a no; the fixed words of an end nobody chose; nothing for a yes. */
    private static function reason(DutyShiftSwapRequest $request): ?string
    {
        return match ($request->status) {
            SwapStatus::Declined->value => $request->decided_reason,
            SwapStatus::Closed->value => Words::get('roster_swaps.closed.'.str_replace(' ', '_', (string) $request->decided_reason)),
            default => null,
        };
    }

    /**
     * The doctor logins of the same person as this staff login. It only takes the button away: NotSelfRule refuses the
     * decision itself, and compares the same three things.
     *
     * @return list<string>
     */
    private function ownDoctors(User $reader): array
    {
        return array_column(DB::select(<<<'SQL'
            SELECT d.id FROM doctors d JOIN users u ON u.id = d.user_id
             WHERE u.id = ? OR u.phone_hash = (SELECT a.phone_hash FROM users a WHERE a.id = ?) OR d.bmdc_number_key = ?
            SQL, [$reader->id, $reader->id, $this->staff->keyFor($reader)]), 'id');
    }
}
