<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Directory\DoctorNow;
use App\Core\Time\Clock;
use App\Modules\Booking\Contracts\PaymentDoor;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Payments\Contracts\FeeLookup;

/**
 * Whether "a doctor now" is offered: the button of the website, the entry of the menu, the one on the emergency page and the address
 * itself all ask here. Asked anew each time (two statements), so an ended price takes the buttons away at once.
 */
final class DoctorNowOffer implements DoctorNow
{
    public function __construct(
        private readonly PaymentDoor $payments,
        private readonly FeeLookup $fees,
        private readonly Clock $clock,
    ) {}

    public function isOffered(): bool
    {
        if (! $this->payments->isOpen()) {
            return false;
        }
        $specialityId = GpSpeciality::id();

        return $specialityId !== null && $this->fees->hasPrice($specialityId, BookingKind::Instant->value, InstantDesk::MODES, $this->clock->now());
    }
}
