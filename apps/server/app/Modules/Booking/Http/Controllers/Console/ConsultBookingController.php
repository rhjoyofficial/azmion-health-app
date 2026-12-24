<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Console;

use App\Modules\Booking\Http\Controllers\NotBuiltYet;
use Symfony\Component\HttpFoundation\Response;

/** WP-12a group D: the doctor's own bookings, in the states of decision 6 only. */
final class ConsultBookingController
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

    public function voiceNote(): Response
    {
        self::notBuiltYet();
    }
}
