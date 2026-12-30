<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Models\User;
use App\Modules\Booking\Contracts\OwnMoney;

/** Asks TwoPeople about every login that paid for a booking, and about its patient. */
final class OwnBookingMoney implements OwnMoney
{
    public function __construct(private readonly TwoPeople $people, private readonly ConsultMoneyReader $reader, private readonly Purposes $purposes) {}

    public function isOwn(User $user, string $bookingId): bool
    {
        $personId = $this->purposes->of('booking')->facts($bookingId)->personId;

        return collect($this->reader->payersOf($bookingId))->contains(fn (string $payer): bool => $this->people->isOwn($user, $payer, $personId));
    }

    public function payersOf(string $bookingId): array
    {
        return $this->reader->payersOf($bookingId);
    }
}
