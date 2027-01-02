<?php

declare(strict_types=1);

namespace App\Modules\Booking\Contracts;

use App\Models\User;

/**
 * The way from a booking into its call (plan-WP-16 decision 8). Bound by the Calls module, because only that knows whether anybody
 * may come in; the call page asks every right again. Null: the page shows no way in.
 */
interface CallDoor
{
    /** The call for this login of the patient's side; null also for a caregiver without the right to join calls, whom the call page answers with 404. */
    public function forPatient(User $viewer, string $bookingId, string $personId): ?string;

    /** Is there a call somebody may still come into, whoever asks? */
    public function isOpen(string $bookingId): bool;

    /** Null also for a login whose roles open no call. */
    public function forDoctor(User $doctor, string $bookingId): ?string;

    /** The page of the recording for this login of the patient's side, also when its time is over: there they may ask for it. */
    public function recordingForPatient(User $viewer, string $bookingId, string $personId): ?string;

    public function recordingForDoctor(User $doctor, string $bookingId): ?string;
}
