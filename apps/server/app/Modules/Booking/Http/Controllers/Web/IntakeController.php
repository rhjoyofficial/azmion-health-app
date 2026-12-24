<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Modules\Booking\Http\Controllers\NotBuiltYet;
use Symfony\Component\HttpFoundation\Response;

/** WP-12a group C: the form before the consult (decision 27). */
final class IntakeController
{
    use NotBuiltYet;

    public function update(): Response
    {
        self::notBuiltYet();
    }
}
