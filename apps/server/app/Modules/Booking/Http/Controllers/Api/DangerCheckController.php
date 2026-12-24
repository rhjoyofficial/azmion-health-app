<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Modules\Booking\Http\Controllers\NotBuiltYet;
use Symfony\Component\HttpFoundation\Response;

/** WP-12a group A: the danger check of the app and of a guest. */
final class DangerCheckController
{
    use NotBuiltYet;

    public function store(): Response
    {
        self::notBuiltYet();
    }
}
