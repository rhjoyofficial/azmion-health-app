<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Admin;

use App\Modules\Booking\Http\Controllers\NotBuiltYet;
use Symfony\Component\HttpFoundation\Response;

/** WP-12a group D: the office list, one booking of it, cancel, and "called" (decisions 31 and 46). */
final class OfficeBookingController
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

    public function cancel(): Response
    {
        self::notBuiltYet();
    }

    public function called(): Response
    {
        self::notBuiltYet();
    }
}
