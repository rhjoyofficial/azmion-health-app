<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Contracts\CallDoor;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;

/** The address of the call of a booking, while somebody may still come into its room and calls are switched on. "A doctor now" has none before a doctor said yes. A doctor comes to the workspace, where the call is one part (plan-WP-19 decision 4). And the address of its recording. */
final readonly class WayToCall implements CallDoor
{
    public function __construct(private PracticeLock $lock, private MayWatch $may, private PersonGuard $people) {}

    public function forPatient(User $viewer, string $bookingId, string $personId): ?string
    {
        $consult = $this->openConsult($bookingId);

        return $consult === null || $this->people->basisOf($viewer, $personId, Scope::Consults) === null ? null : "/app/people/{$personId}/consults/{$consult}/call";
    }

    public function isOpen(string $bookingId): bool
    {
        return $this->openConsult($bookingId) !== null;
    }

    public function forDoctor(User $doctor, string $bookingId): ?string
    {
        $consult = $doctor->can(CallPermissions::JOIN) ? $this->openConsult($bookingId) : null;

        return $consult === null ? null : "/console/consults/{$consult}/work";
    }

    public function recordingForPatient(User $viewer, string $bookingId, string $personId): ?string
    {
        $recording = $this->recordingOf($viewer, $bookingId);

        return $recording === null || ! $this->may->isPatientSide($viewer, $recording) ? null : "/app/people/{$personId}/consults/{$recording->consult_id}/recording";
    }

    public function recordingForDoctor(User $doctor, string $bookingId): ?string
    {
        $recording = $this->recordingOf($doctor, $bookingId);

        return $recording === null || $this->may->asDoctor($doctor, $recording) === null ? null : "/console/consults/{$recording->consult_id}/recording";
    }

    /** One that is made: the pages of a recording still being put together say 404. */
    private function recordingOf(User $viewer, string $bookingId): ?Recording
    {
        return $viewer->can(CallPermissions::WATCH)
            ? Recording::query()->whereIn('status', ['ready', 'partial'])->whereIn('consult_id', Consult::query()->select('id')->where('booking_id', $bookingId))->first() : null;
    }

    private function openConsult(string $bookingId): ?string
    {
        if (! $this->lock->isOpen()) {
            return null;
        }

        return Consult::query()->where('booking_id', $bookingId)->whereNotNull('doctor_id')->whereIn('status', ConsultStatus::OPEN)->first(['id'])?->id;
    }
}
