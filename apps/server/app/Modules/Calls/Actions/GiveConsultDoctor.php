<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions;

use App\Core\Time\Clock;
use App\Modules\Calls\Models\Consult;
use LogicException;

/**
 * The consult of an instant booking gets its doctor, or loses it again while the patient waits (plan-WP-12 decision 39). The booking is
 * written before: the database lets a consult name only the doctor of its booking, and none once the call has started.
 */
final class GiveConsultDoctor
{
    public function __construct(private readonly Clock $clock) {}

    /** @param  string|null  $doctorId  null: the patient is back in the line */
    public function handle(string $bookingId, ?string $doctorId, ?string $shiftId, string $label): void
    {
        $changed = Consult::query()->where('booking_id', $bookingId)->where('status', 'waiting')
            ->update(['doctor_id' => $doctorId, 'duty_shift_id' => $shiftId, 'label' => $label, 'updated_at' => $this->clock->now()]);
        if ($changed !== 1) {
            throw new LogicException("the consult of booking {$bookingId} does not wait for a doctor");
        }
    }
}
