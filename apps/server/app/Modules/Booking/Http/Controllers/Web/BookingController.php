<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Modules\Booking\Http\Controllers\NotBuiltYet;
use Symfony\Component\HttpFoundation\Response;

/** WP-12a group B: the bookings of one person. show() gives the steps page of group C while the booking is unpaid. */
final class BookingController
{
    use NotBuiltYet;

    public function index(): Response
    {
        self::notBuiltYet();
    }

    public function show(): Response
    {
        self::notBuiltYet();
    }
}
