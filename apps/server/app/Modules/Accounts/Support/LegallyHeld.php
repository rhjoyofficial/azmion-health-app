<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Database\Casts\PgArray;
use App\Core\People\Contracts\HeldPeople;
use Illuminate\Support\Facades\DB;

/** The legal holds of LegalHolds for the clean-ups. A row with a login alone is asked for the person of that login, and for the one with its number. */
final class LegallyHeld implements HeldPeople
{
    public function sql(string $person, string $login): string
    {
        // From the few holds to their logins, so that the list is made once for the whole question and not again for each row.
        $held = 'FROM legal_holds hold LEFT JOIN consults held ON held.id = hold.consult_id JOIN persons owner ON owner.id IN (hold.person_id, held.person_id)';

        return '('.LegalHolds::sql($person)." OR coalesce({$login} IN (SELECT owner.user_id {$held} WHERE hold.released_at IS NULL AND owner.user_id IS NOT NULL
            UNION SELECT same.id {$held} JOIN users mine ON mine.id = owner.user_id JOIN users same ON same.phone_hash = mine.phone_hash WHERE hold.released_at IS NULL), FALSE))";
    }

    public function lock(array $people, array $logins): void
    {
        $owners = array_column(DB::select('SELECT unnest(?::uuid[]) AS id UNION SELECT same.id FROM users mine JOIN users same ON same.phone_hash = mine.phone_hash WHERE mine.id = ANY (?::uuid[])',
            [PgArray::literal($logins), PgArray::literal($logins)]), 'id');
        $found = array_map(strval(...), array_column(DB::select('SELECT p.id FROM persons p WHERE p.id = ANY (?::uuid[]) OR p.user_id = ANY (?::uuid[]) ORDER BY p.id FOR UPDATE',
            [PgArray::literal($people), PgArray::literal(array_map(strval(...), $owners))]), 'id'));
        if ($found !== []) {
            DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ANY (?::uuid[])', [PgArray::literal($found)]);
        }
    }
}
