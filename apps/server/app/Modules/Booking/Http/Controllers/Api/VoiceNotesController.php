<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Modules\Booking\Http\Controllers\NotBuiltYet;
use Symfony\Component\HttpFoundation\Response;

/** WP-12a group C: the voice note of the app. */
final class VoiceNotesController
{
    use NotBuiltYet;

    public function store(): Response
    {
        self::notBuiltYet();
    }

    public function show(): Response
    {
        self::notBuiltYet();
    }

    /** The sound itself, for the app: the token is the key, and the access is asked again at every play. */
    public function sound(): Response
    {
        self::notBuiltYet();
    }
}
