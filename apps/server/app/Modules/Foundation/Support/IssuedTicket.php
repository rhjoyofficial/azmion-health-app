<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Modules\Foundation\Models\AuthTicket;

/**
 * A ticket just issued: the plain ticket goes to the web session or the app's JSON body ONCE and is never stored, logged
 * or put in a URL (plan-WP-07 decision 9); the row holds only its SHA-256.
 */
final readonly class IssuedTicket
{
    public function __construct(
        public string $ticket,
        public AuthTicket $model,
    ) {}
}
