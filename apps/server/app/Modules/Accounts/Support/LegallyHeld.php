<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\People\Contracts\HeldPeople;

/** The legal holds of LegalHolds for the clean-ups of Core. A row with a login alone is asked for the person of that login. */
final class LegallyHeld implements HeldPeople
{
    public function sql(string $person, string $login): string
    {
        return '('.LegalHolds::sql($person)." OR EXISTS (SELECT 1 FROM persons owner WHERE owner.user_id = {$login} AND ".LegalHolds::sql('owner.id').'))';
    }
}
