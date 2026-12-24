<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Modules\Booking\Http\Controllers\NotBuiltYet;
use Symfony\Component\HttpFoundation\Response;

/** WP-12a group B: the bookings of the app: list, one, move, cancel. */
final class BookingsController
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

    public function reschedule(): Response
    {
        self::notBuiltYet();
    }

    public function cancel(): Response
    {
        self::notBuiltYet();
    }
}
