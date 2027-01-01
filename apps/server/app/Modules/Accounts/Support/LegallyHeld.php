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
        $isHeld = LegalHolds::sql('owner.id');

        return '('.LegalHolds::sql($person)." OR EXISTS (SELECT 1 FROM persons owner WHERE owner.user_id = {$login} AND {$isHeld})
            OR EXISTS (SELECT 1 FROM users mine JOIN users same ON same.phone_hash = mine.phone_hash JOIN persons owner ON owner.user_id = same.id WHERE mine.id = {$login} AND {$isHeld}))";
    }

    public function lock(array $people, array $logins): void
    {
        $owners = array_column(DB::select('SELECT unnest(?::uuid[]) AS id UNION SELECT same.id FROM users mine JOIN users same ON same.phone_hash = mine.phone_hash WHERE mine.id = ANY (?::uuid[])',
            [PgArray::literal($logins), PgArray::literal($logins)]), 'id');
        $found = array_map(strval(...), array_column(DB::select('SELECT p.id FROM persons p WHERE p.id = ANY (?::uuid[]) OR p.user_id = ANY (?::uuid[]) ORDER BY p.id FOR UPDATE',
            [PgArray::literal($people), PgArray::literal(array_values(array_map(strval(...), $owners)))]), 'id'));
        if ($found !== []) {
            DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ANY (?::uuid[])', [PgArray::literal($found)]);
        }
    }
}
