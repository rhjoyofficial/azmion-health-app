<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Modules\Booking\Http\Controllers\NotBuiltYet;
use Symfony\Component\HttpFoundation\Response;

/** WP-12a group C: the form of the app. */
final class IntakeController
{
    use NotBuiltYet;

    public function show(): Response
    {
        self::notBuiltYet();
    }

    public function update(): Response
    {
        self::notBuiltYet();
    }
}
