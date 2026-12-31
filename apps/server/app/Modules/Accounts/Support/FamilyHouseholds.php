<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Database\Casts\PgArray;
use App\Core\People\Contracts\Households;
use Illuminate\Support\Facades\DB;

/** Families as households: whoever is in one family group today. Somebody in two families joins both into one household. */
final readonly class FamilyHouseholds implements Households
{
    /** BesideThem asks for a patient too; here there is none. */
    private const string NOBODY = '00000000-0000-0000-0000-000000000000';

    public function __construct(private BesideThem $beside) {}

    public function of(array $logins): array
    {
        $home = array_combine($logins, $logins);
        if ($logins === []) {
            return $home;
        }
        /** @var list<object{login: string, family: string}> $rows */
        $rows = DB::select('SELECT p.user_id AS login, m.family_group_id AS family FROM persons p JOIN family_members m ON m.person_id = p.id AND m.left_at IS NULL
            WHERE p.user_id = ANY (?::uuid[]) ORDER BY m.family_group_id, p.user_id', [PgArray::literal($logins)]);
        $first = [];
        foreach ($rows as $row) {
            $first[$row->family] ??= $row->login;
            $from = $home[$row->login];
            $to = $home[$first[$row->family]];
            $home = $from === $to ? $home : array_map(static fn (string $one): string => $one === $from ? $to : $one, $home);
        }

        return $home;
    }

    public function isClose(string $login, array $others): bool
    {
        return $others !== [] && $this->beside->among([$login], $others, self::NOBODY) !== [];
    }
}
