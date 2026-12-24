<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Intake;

use App\Modules\Booking\Models\Booking;
use LogicException;

/**
 * The form and the recording of a booking, for whoever may read them. It asks nobody: the caller has asked
 * BookingAccess::side() or BookingAccess::doctorMayRead(), and writes the access log.
 *
 * NOT BUILT YET: the lead fixed the signature, so that group D writes against it; group C fills it in.
 *
 * @phpstan-type Question array{id: string, type: string, labelBn: string, labelEn: string, required: bool, options: list<array{id: string, labelBn: string, labelEn: string}>}
 * @phpstan-type Intake array{questions: list<Question>, answers: list<array{question: string, answer: string}>, version: string|null, voice: array{id: string, fileId: string, seconds: int, recordedAt: string}|null}
 */
final class ReadIntake
{
    /** @return Intake questions of the template the form was begun with, or of the published one; no answers before the first save */
    public function handle(Booking $booking): array
    {
        throw new LogicException("group C of WP-12a builds the reading of the form of {$booking->id}");
    }
}
