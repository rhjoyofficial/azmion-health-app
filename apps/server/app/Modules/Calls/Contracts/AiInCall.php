<?php

declare(strict_types=1);

namespace App\Modules\Calls\Contracts;

/**
 * Does an AI make something of what is said in this call (FR-CALL-12)? The module of the AI answers, because it alone knows its
 * switches, who has said no, and whether there is an AI at all. Asked for the sign on the page, never to let it listen.
 */
interface AiInCall
{
    public function hears(string $bookingId): bool;
}
