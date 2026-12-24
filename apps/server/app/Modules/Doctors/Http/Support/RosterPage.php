<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support;

use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\FreeTimes;
use App\Modules\Doctors\Support\WorkingSeats;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** `RosterPageProps`: the week of AD-14 as operations plan it. */
final class RosterPage
{
    /** The session key of `leftOut`, kept for one page. */
    public const string LEFT_OUT = 'roster.left_out';

    public function __construct(
        private readonly RosterView $view,
        private readonly ShiftSwapView $swaps,
        private readonly FreeTimes $freeTimes,
        private readonly WorkingSeats $working,
        private readonly SettingsService $settings,
    ) {}

    /** @return array<string, mixed> */
    public function props(Request $request): array
    {
        $reader = $request->user();
        abort_unless($reader instanceof User, 401);
        $monday = $this->view->monday($request);
        $tab = $request->query('tab') === 'swap_requests' ? 'swap_requests' : 'week';
        $shifts = $this->view->shifts(DutyShift::query(), $monday);
        $leftOut = $request->session()->get(self::LEFT_OUT);

        return [
            'week' => $this->view->week('/admin/roster', $monday),
            'tab' => $tab,
            'shifts' => $this->rows($shifts),
            'seatChoices' => $this->view->choices([MemberRole::DutyDoctor, MemberRole::Supervisor]),
            'specialities' => $this->specialities(),
            'maxHours' => $this->settings->int('shifts.max_hours'),
            'leftOut' => is_array($leftOut) && $leftOut !== [] ? $leftOut : null,
            'swapRequests' => $tab === 'swap_requests' ? $this->swaps->open($reader) : [],
            'actions' => ['createShift' => PublicUrl::to('/admin/roster/shifts'), 'copyWeek' => PublicUrl::to('/admin/roster/copy-week')],
        ];
    }

    /**
     * @param  Collection<int, DutyShift>  $shifts
     * @return list<array<string, mixed>>
     */
    private function rows(Collection $shifts): array
    {
        $names = $this->view->names(array_values($shifts->flatMap(fn (DutyShift $shift) => $shift->members->pluck('doctor_id'))->all()));
        $problems = $this->working->problems($shifts);
        $free = $this->freeTimes->insideEach(array_values($shifts->whereNull('published_at')->pluck('id')->all()));

        return array_values($shifts->map(fn (DutyShift $shift): array => [
            'shift' => $this->view->facts($shift),
            'version' => RosterView::version($shift),
            'isPublished' => $shift->published_at !== null,
            'seats' => array_values($this->view->seats($shift)->map(fn (DutyShiftMember $seat): array => [
                'memberId' => $seat->id, 'doctorName' => $names[$seat->doctor_id] ?? '', 'role' => $seat->role,
                'removeUrl' => $this->mayRemove($shift, $seat) ? PublicUrl::to("/admin/roster/shifts/{$shift->id}/members/{$seat->id}") : null,
                'cannotWork' => $problems[$seat->id] ?? null,
            ])->all()),
            'freeTimesRemoved' => $free[$shift->id] ?? [],
            'actions' => $this->actions($shift),
        ])->all());
    }

    /** The supervisor of a published shift is replaced, never taken off. */
    private function mayRemove(DutyShift $shift, DutyShiftMember $seat): bool
    {
        return $this->view->isOpen($shift) && ! ($shift->published_at !== null && $seat->role === MemberRole::Supervisor->value);
    }

    /**
     * What the Actions would let through now.
     *
     * @return array{save: string|null, remove: string|null, addMember: string|null, publish: string|null, cancel: string|null}
     */
    private function actions(DutyShift $shift): array
    {
        $url = fn (string $path, bool $open): ?string => $open ? PublicUrl::to("/admin/roster/shifts/{$shift->id}{$path}") : null;
        $isDraft = $shift->published_at === null;
        $ahead = ! $this->view->hasStarted($shift);
        $open = $this->view->isOpen($shift);

        return [
            'save' => $url('', $isDraft || ($open && $ahead)),
            'remove' => $url('', $isDraft),
            'addMember' => $url('/members', $open),
            'publish' => $url('/publish', $isDraft && $ahead),
            'cancel' => $url('/cancel', ! $isDraft && $open && $ahead),
        ];
    }

    /**
     * `SpecialityChoice`: those that are switched on.
     *
     * @return list<array<string, mixed>>
     */
    private function specialities(): array
    {
        return array_values(Speciality::query()->where('is_active', true)->orderBy('sort')->orderBy('name_en')->get()
            ->map(fn (Speciality $one): array => ['id' => $one->id, 'name' => ['bn' => $one->name_bn, 'en' => $one->name_en]])->all());
    }
}
