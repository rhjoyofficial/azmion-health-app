<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Defaults;

use App\Modules\Prescriptions\Contracts\LockNotes;

/** Nobody keeps notes yet (WP-19 replaces this). */
final class NoNotesYet implements LockNotes
{
    public function lock(string $consultId, string $byUserId): void {}
}
