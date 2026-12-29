<?php

declare(strict_types=1);

namespace App\Modules\Booking\Contracts;

/**
 * What goes back to the patient for a booking, as the rows of the money say it, never worked out from a share again: after a "no" of the
 * second person, a cut for the own side or an open due that was closed, less comes back than the share says. The Payments module binds it.
 */
interface MoneyBack
{
    /**
     * @param  array<int, string>  $bookingIds
     * @return array<string, BackSum> by booking; one that nothing went back for, and no due was closed on, is not in it
     */
    public function of(array $bookingIds): array;

    /**
     * What a cancel gives back now: an open due of the booking is closed first.
     *
     * @param  array<string, array{feeTaka: int, bp: int}>  $shares  by booking
     * @return array<string, array{backTaka: int, dueTaka: int, payerIds: list<string>}> by booking; the due that is taken off is not in what
     *                                                                                 comes back. Each login gets back what it paid.
     */
    public function offered(array $shares): array;
}
