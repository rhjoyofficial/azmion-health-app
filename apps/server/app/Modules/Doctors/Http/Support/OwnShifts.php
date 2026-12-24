<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support;

use App\Core\Http\PublicUrl;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use App\Modules\Doctors\Support\SeatRules;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use LogicException;

/**
 * What a doctor reads about the own shifts (DC-18 and the app). Privacy (reviews R9 and M4): a duty doctor reads one name,
 * the supervisor's. A supervisor reads the names on the shift and nothing else about them.
 */
final class OwnShifts
{
    public function __construct(
        private readonly RosterView $view,
        private readonly ShiftSwapView $swaps,
        private readonly DoctorConsentStatus $consent,
        private readonly Clock $clock,
    ) {}

    /** @return array<string, mixed> `ShiftsPageProps` */
    public function page(Request $request): array
    {
        $reader = $request->user();
        abort_unless($reader instanceof User, 401);
        $doctor = Doctor::query()->where('user_id', $reader->id)->whereNull('erased_at')->firstOrFail();
        $monday = $this->view->monday($request);
        $agreed = $this->consent->isCurrent($doctor->id);

        $shifts = $this->own($doctor, $monday);
        $seats = $shifts->map(fn (DutyShift $shift): DutyShiftMember => $this->seat($shift, $doctor));
        $runs = $doctor->status === DoctorStatus::Approved->value;
        $supervised = $shifts->filter(fn (DutyShift $shift): bool => $runs && $this->seat($shift, $doctor)->role === MemberRole::Supervisor->value && $this->view->isOpen($shift))->values();
        $coming = $shifts->filter(fn (DutyShift $shift): bool => $shift->isLive() && ! $this->view->hasStarted($shift));
        $decisions = $this->swaps->decisions($reader);
        // One day for the whole list, the last of the week's coming shifts: a list for each shift would tell when a registration ends.
        $until = $coming->map(fn (DutyShift $shift): string => SeatRules::lastDay($shift->ends_at))->max();
        $handOver = array_values(array_unique($coming->map(fn (DutyShift $shift): string => $this->seat($shift, $doctor)->role)->all()));

        return [
            'consentDueUrl' => $agreed ? null : PublicUrl::to('/console/consent/doctor'),
            'week' => $this->view->week('/console/shifts', $monday),
            'duty' => $this->duty($doctor, $agreed),
            'shifts' => $this->rows($reader, $doctor, $shifts, $seats),
            'swapAsks' => $this->swaps->asks($reader),
            'colleagues' => $this->view->choices(array_map(MemberRole::from(...), $handOver), $doctor->id, $until),
            'supervised' => $this->supervised($doctor, $supervised),
            // Also for a request that waits on a shift of another week.
            'seatChoices' => $supervised->isEmpty() && $decisions === [] ? [] : $this->view->choices([MemberRole::DutyDoctor], $doctor->id),
            'swapDecisions' => $decisions,
        ];
    }

    /**
     * The published shifts of the week in which the doctor has a seat.
     *
     * @return Collection<int, DutyShift>
     */
    public function own(Doctor $doctor, string $monday): Collection
    {
        return $this->view->shifts(DutyShift::query()->whereNotNull('published_at')
            ->whereHas('members', fn ($seat) => $seat->where('doctor_id', $doctor->id)), $monday)
            ->filter(fn (DutyShift $shift): bool => $this->view->seats($shift)->contains('doctor_id', $doctor->id))->values();
    }

    /**
     * @param  Collection<int, DutyShift>  $shifts
     * @param  Collection<int, DutyShiftMember>  $seats
     * @return list<array<string, mixed>>
     */
    public function rows(User $reader, Doctor $doctor, Collection $shifts, Collection $seats): array
    {
        $bosses = $shifts->mapWithKeys(fn (DutyShift $shift): array => [$shift->id => $this->view->seats($shift)->firstWhere('role', MemberRole::Supervisor->value)?->doctor_id]);
        $names = $this->view->names(array_values($bosses->filter()->all()));
        $swaps = $this->swaps->own($reader, $seats);

        return array_values($shifts->map(function (DutyShift $shift) use ($doctor, $bosses, $names, $swaps): array {
            $seat = $this->seat($shift, $doctor);
            $boss = $bosses[$shift->id];

            return [
                'shift' => $this->view->facts($shift),
                'myRole' => $seat->role,
                'supervisorName' => $boss === null || $boss === $doctor->id ? null : ($names[$boss] ?? null),
                ...($swaps[$seat->id] ?? ['swapRequest' => null, 'requestSwapUrl' => null]),
            ];
        })->all());
    }

    /**
     * The switch.
     *
     * @return array{isOnShift: bool, shiftEndsAt: string|null, availability: string|null, blockedBy: string|null, setUrl: string|null}
     */
    public function duty(Doctor $doctor, bool $agreed): array
    {
        $now = $this->clock->now();
        $seat = DutyShiftMember::query()->where('doctor_id', $doctor->id)->whereNull('checked_out_at')->with('dutyShift')
            ->whereHas('dutyShift', fn ($shift) => $shift->where('starts_at', '<=', $now->format('Y-m-d H:i:s.uP'))->where('ends_at', '>', $now->format('Y-m-d H:i:s.uP')))
            ->get()->first(fn (DutyShiftMember $seat): bool => $seat->dutyShift->isRunningAt($now));
        // Who is on duty may always go off: the reasons below lock the way on, never the way off. Asked as SetDutyStatus asks.
        $isOff = $seat === null || $seat->availability === DutyAvailability::Off->value;
        $blockedBy = match (true) {
            $isOff && $doctor->status === DoctorStatus::Suspended->value => 'suspended',
            $seat === null => 'not_on_shift',
            $seat->availability === DutyAvailability::Busy->value => 'in_consult',
            $isOff && (CarbonImmutable::make($doctor->credentials_valid_until)?->format('Y-m-d') ?? '') < DhakaTime::date($now) => 'registration_ended',
            $isOff && ! $agreed => 'doctor_consent_required',
            default => null,
        };

        return [
            'isOnShift' => $seat !== null,
            'shiftEndsAt' => $seat === null ? null : RosterView::iso($seat->dutyShift->ends_at),
            'availability' => $seat?->availability,
            'blockedBy' => $blockedBy,
            'setUrl' => $blockedBy === null ? PublicUrl::to('/console/duty/status') : null,
        ];
    }

    /**
     * @param  Collection<int, DutyShift>  $shifts
     * @return list<array<string, mixed>>
     */
    private function supervised(Doctor $doctor, Collection $shifts): array
    {
        $names = $this->view->names(array_values($shifts->flatMap(fn (DutyShift $shift) => $this->view->seats($shift)->pluck('doctor_id'))->all()));

        return array_values($shifts->map(fn (DutyShift $shift): array => [
            'shift' => $this->view->facts($shift),
            'version' => RosterView::version($shift),
            'seats' => array_values($this->view->seats($shift)->map(fn (DutyShiftMember $seat): array => [
                'memberId' => $seat->id, 'doctorName' => $names[$seat->doctor_id] ?? '', 'role' => $seat->role,
                'removeUrl' => $seat->role === MemberRole::DutyDoctor->value ? PublicUrl::to("/console/shifts/{$shift->id}/members/{$seat->id}") : null,
            ])->all()),
            'addMemberUrl' => PublicUrl::to("/console/shifts/{$shift->id}/members"),
        ])->all());
    }

    private function seat(DutyShift $shift, Doctor $doctor): DutyShiftMember
    {
        return $shift->members->firstWhere('doctor_id', $doctor->id) ?? throw new LogicException('a shift without an own seat');
    }
}
