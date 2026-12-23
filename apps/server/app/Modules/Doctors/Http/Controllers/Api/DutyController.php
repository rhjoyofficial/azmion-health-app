<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Doctors\Actions\Roster\SetDutyStatus;
use App\Modules\Doctors\Http\Requests\Roster\DutyStatusRequest;
use App\Modules\Doctors\Http\Support\OwnShifts;
use App\Modules\Doctors\Http\Support\RosterView;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The app twins of DC-18: the own shifts of one week, and the duty switch (plan-WP-11 routes). */
final class DutyController
{
    public function __construct(
        private readonly OwnShifts $own,
        private readonly RosterView $view,
        private readonly DoctorConsentStatus $consent,
    ) {}

    public function shifts(Request $request): JsonResponse
    {
        [$reader, $doctor] = self::reader($request);
        $monday = $this->view->monday($request);
        $shifts = $this->own->own($doctor, $monday);
        $seats = $shifts->map(fn (DutyShift $shift): ?DutyShiftMember => $shift->members->firstWhere('doctor_id', $doctor->id))->filter()->values();

        return new JsonResponse(['data' => [
            'week' => ['monday' => $monday],
            'duty' => $this->duty($doctor),
            'shifts' => array_map(fn (array $row): array => ['shift' => $row['shift'], 'myRole' => $row['myRole'], 'supervisorName' => $row['supervisorName']],
                $this->own->rows($reader, $doctor, $shifts, $seats)),
        ]]);
    }

    public function status(DutyStatusRequest $request, SetDutyStatus $set): JsonResponse
    {
        [$reader, $doctor] = self::reader($request);
        $set->handle($reader, $request->status());

        return new JsonResponse(['data' => $this->duty($doctor)]);
    }

    /** @return array<string, mixed> the switch without the web address */
    private function duty(Doctor $doctor): array
    {
        return array_diff_key($this->own->duty($doctor, $this->consent->isCurrent($doctor->id)), ['setUrl' => null]);
    }

    /** @return array{User, Doctor} */
    private static function reader(Request $request): array
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return [$user, Doctor::query()->where('user_id', $user->id)->whereNull('erased_at')->firstOrFail()];
    }
}
