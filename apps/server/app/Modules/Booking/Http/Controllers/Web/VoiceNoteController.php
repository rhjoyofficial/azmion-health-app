<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Modules\Booking\Http\Controllers\NotBuiltYet;
use Symfony\Component\HttpFoundation\Response;

/** WP-12a group C: the voice note (decision 24). show() is a signed link; it asks for the access again. */
final class VoiceNoteController
{
    use NotBuiltYet;

    public function store(): Response
    {
        self::notBuiltYet();
    }

    public function destroy(): Response
    {
        self::notBuiltYet();
    }

    public function show(): Response
    {
        self::notBuiltYet();
    }
}
