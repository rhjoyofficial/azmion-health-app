<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Modules\Booking\Http\Controllers\NotBuiltYet;
use Symfony\Component\HttpFoundation\Response;

/** WP-12a group B: move and cancel (decisions 28 to 30). */
final class BookingChangeController
{
    use NotBuiltYet;

    public function move(): Response
    {
        self::notBuiltYet();
    }

    public function cancel(): Response
    {
        self::notBuiltYet();
    }
}
