<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Modules\Booking\Http\Controllers\NotBuiltYet;
use Symfony\Component\HttpFoundation\Response;

/** WP-12a group A: from the area question to a doctor and their free times. */
final class BookController
{
    use NotBuiltYet;

    public function doctor(): Response
    {
        self::notBuiltYet();
    }

    public function start(): Response
    {
        self::notBuiltYet();
    }

    public function doctors(): Response
    {
        self::notBuiltYet();
    }

    public function times(): Response
    {
        self::notBuiltYet();
    }
}
