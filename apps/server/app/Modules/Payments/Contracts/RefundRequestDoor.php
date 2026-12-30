<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use App\Models\User;

/** For the page of one booking in the office: where a colleague writes down that the patient wants money back (plan-WP-13 decision 26). */
interface RefundRequestDoor
{
    /** Null: no right, nothing was paid or all of it went back, a request is open already, or it is the own side of this colleague. */
    public function of(User $colleague, string $bookingId): ?string;

    /** The page of the payment, where finance gives money back by hand. Null: no right, or nothing was paid. The page asks again. */
    public function byHand(User $colleague, string $bookingId): ?string;
}
