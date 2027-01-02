<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Contracts;

/**
 * Asked inside the transaction that closes a consult, by whoever keeps the notes of the doctor (plan-WP-19): from then on they are
 * signed and nobody changes them. The default does nothing until that package plugs in.
 */
interface LockNotes
{
    public function lock(string $consultId, string $byUserId): void;
}
