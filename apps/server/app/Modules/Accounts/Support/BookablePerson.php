<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * May this person still be booked for (plan-WP-12 decision 13)? No for a person who was removed from the family, who was
 * erased, or who is on the way to deletion. It says nothing about who asks: that is PersonGuard. The three writers that need a
 * live person (a booking, a payment that comes, a move) ask it under PersonGuard::lock(), so the answer holds to their commit.
 */
final class BookablePerson
{
    public function is(string $personId): bool
    {
        return Str::isUuid($personId)
            && (bool) DB::scalar('SELECT EXISTS (SELECT 1 FROM persons p WHERE p.id = ? AND '.SwitchedOff::openSql('p').')', [$personId]);
    }
}
