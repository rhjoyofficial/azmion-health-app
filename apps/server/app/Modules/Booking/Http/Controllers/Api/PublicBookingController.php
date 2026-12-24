<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Modules\Booking\Http\Controllers\NotBuiltYet;
use Symfony\Component\HttpFoundation\Response;

/** WP-12a group A: what a guest may read: the free times of a doctor, and who to call. */
final class PublicBookingController
{
    use NotBuiltYet;

    public function slots(): Response
    {
        self::notBuiltYet();
    }

    public function emergencyHelp(): Response
    {
        self::notBuiltYet();
    }
}
