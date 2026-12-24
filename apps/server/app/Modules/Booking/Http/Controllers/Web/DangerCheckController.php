<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Modules\Booking\Http\Controllers\NotBuiltYet;
use Symfony\Component\HttpFoundation\Response;

/** WP-12a group A: the danger check and the emergency page (decisions 7 to 11). */
final class DangerCheckController
{
    use NotBuiltYet;

    public function store(): Response
    {
        self::notBuiltYet();
    }

    public function emergency(): Response
    {
        self::notBuiltYet();
    }

    public function left(): Response
    {
        self::notBuiltYet();
    }
}
