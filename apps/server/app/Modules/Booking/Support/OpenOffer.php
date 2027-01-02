<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\DoctorPortal\Support\Intervention;
use App\Modules\DoctorPortal\Support\Interventions;
use App\Modules\Doctors\Support\SlotDesk;
use App\Modules\Payments\Contracts\PassMoney;
use LogicException;

/**
 * The offer of a dearer doctor that waits for the patient, for everybody who changes its booking (plan-WP-19 decisions 16 and 17). Such a
 * booking has two times: its own, and the one that is held for the offer. Both are locked, by their ids, before the booking; and
 * whatever ends or moves the booking ends the offer too, or a time stays held for nobody.
 */
final class OpenOffer
{
    public function __construct(
        private readonly Interventions $interventions,
        private readonly SlotDesk $slots,
        private readonly PassMoney $money,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Ends the offer of this booking, if one is open. Under the locks of TimesOfBooking and of the booking.
     *
     * @param  Intervention::DECLINED|Intervention::LAPSED  $decision
     * @param  string|null  $lockedSlotId  the answer of TimesOfBooking::lock()
     *
     * @throws BookingProblem not_open_any_more: an offer was made between the first look and the locks
     */
    public function end(Booking $booking, string $decision, ?User $by, ?string $lockedSlotId): ?Intervention
    {
        $offer = $this->interventions->pendingOf($booking->id);
        if ($offer === null) {
            return null;
        }
        if ($offer->newSlotId === null || $offer->newSlotId !== $lockedSlotId) {
            throw new BookingProblem('not_open_any_more');
        }
        $this->interventions->decide($offer->id, $decision);
        $this->money->lapse($offer->id);
        $this->slots->freeHeldUntil($offer->newSlotId, $offer->decisionDueAt ?? throw new LogicException('an open offer has an end'));
        $this->audit->audit("booking.pass_{$decision}", $booking, [], ['intervention_id' => $offer->id, 'by_patient' => $decision === Intervention::DECLINED]);

        return $offer;
    }
}
