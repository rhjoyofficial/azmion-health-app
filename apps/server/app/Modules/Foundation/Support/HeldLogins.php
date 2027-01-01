<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\People\Contracts\HeldPeople;
use Illuminate\Support\Facades\DB;

/**
 * A login of staff, a partner or a doctor leads to no person. But the patient account with the same number may be the same human, so a
 * legal hold on that one keeps this login too (as Doctors\Support\ErasureHold does for an application).
 */
final readonly class HeldLogins
{
    public function __construct(private HeldPeople $held) {}

    /**
     * An SQL condition over one row of `users`. Never NULL.
     *
     * @param  literal-string  $users  the name the row has in the question, written in the code, never input
     * @return literal-string
     */
    public function sql(string $users): string
    {
        return "EXISTS (SELECT 1 FROM users same CROSS JOIN (SELECT NULL::uuid AS person) nobody
            WHERE (same.id = {$users}.id OR same.phone_hash = {$users}.phone_hash) AND ".$this->held->sql('nobody.person', 'same.id').')';
    }

    public function isHeld(string $userId): bool
    {
        return DB::table('users as mine')->where('mine.id', $userId)->whereRaw($this->sql('mine'))->exists();
    }

    /** The people a hold could be on, written without a change and in the order of their ids: a new hold waits for us, and we for one that is on its way. */
    public function lockPeople(string $userId): void
    {
        $people = DB::select('SELECT p.id FROM persons p JOIN users same ON same.id = p.user_id JOIN users mine ON same.id = mine.id OR same.phone_hash = mine.phone_hash
            WHERE mine.id = ? ORDER BY p.id FOR UPDATE OF p', [$userId]);
        foreach ($people as $person) {
            DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [(string) data_get($person, 'id')]);
        }
    }
}
