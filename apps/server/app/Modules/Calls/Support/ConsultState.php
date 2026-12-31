<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;

/**
 * One consult as plain values, for the module that writes prescriptions and ends consults (plan-WP-17): only the Calls module uses its own
 * models. No health word is in it, and nothing in it can be written back; WriteConsultEnd does that.
 */
final readonly class ConsultState
{
    public function __construct(
        public string $id,
        public string $bookingId,
        public string $personId,
        public ?string $doctorId,
        public string $status,
        public string $mode,
        public string $label,
        public ?CarbonImmutable $endedAt,
        public ?CarbonImmutable $closedAt,
        public ?string $closeKind,
        public ?string $closedBy,
        public bool $closedForDoctor,
        public ?string $serviceOutcome,
        public ?CarbonImmutable $followupUntil = null,
        /** The shift whose doctor took it; null: a booked one. */
        public ?string $dutyShiftId = null,
    ) {}

    public static function of(Consult $consult): self
    {
        return new self($consult->id, $consult->booking_id, $consult->person_id, $consult->doctor_id, $consult->status, $consult->mode, $consult->label, $consult->ended_at,
            $consult->closed_at, $consult->close_kind, $consult->closed_by, $consult->closed_for_doctor, $consult->service_outcome, $consult->followup_window_until, $consult->duty_shift_id);
    }
}
