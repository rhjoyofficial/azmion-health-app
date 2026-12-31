<?php

declare(strict_types=1);

namespace App\Core\DataRights;

use App\Core\Database\Casts\PgArray;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The ids of everything that belongs to some people: what points at them, what points at that, and so on, along the foreign keys of the
 * tables themselves. So a new table needs no line here. Meant for a handful of people, as the own side of one reader; each step is one
 * statement, and every foreign key has an index.
 */
final class ThingsOfPeople
{
    /** Further than any table is from a person today; a ring of keys ends by itself, because an id is followed once. */
    private const int STEPS = 12;

    /** A slot is used again by another patient. A person is never found this way: somebody whom this login has entered is not theirs by that. */
    private const array NOT_FOLLOWED = ['slots'];

    /** @var list<array{child: string, column: string, parent: string}>|null */
    private ?array $keys = null;

    /**
     * @param  list<string>  $personIds
     * @param  list<string>  $loginIds  logins of patients
     * @return list<string> with the people and logins themselves
     */
    public function ids(array $personIds, array $loginIds): array
    {
        $new = array_filter(['persons' => $personIds, 'users' => $loginIds], static fn (array $ids): bool => $ids !== []);
        $all = array_fill_keys([...$personIds, ...$loginIds], true);
        for ($step = 0; $new !== [] && $step < self::STEPS; $step++) {
            $asked = array_values(array_filter($this->keys(), static fn (array $key): bool => isset($new[$key['parent']])));
            $literals = array_map(PgArray::literal(...), $new);
            $new = [];
            $parts = $values = [];
            foreach ($asked as $key) {
                $parts[] = "SELECT '{$key['child']}' AS found_in, id::text AS id FROM \"{$key['child']}\" WHERE \"{$key['column']}\" = ANY (?::uuid[])";
                $values[] = $literals[$key['parent']];
            }
            if ($parts === []) {
                break;
            }
            foreach (DB::select(implode(' UNION ALL ', $parts), $values) as $row) {
                if (! isset($all[$row->id])) {
                    $all[$row->id] = true;
                    if (! in_array($row->found_in, self::NOT_FOLLOWED, true)) {
                        $new[$row->found_in][] = $row->id;
                    }
                }
            }
        }

        return array_keys($all);
    }

    /** @return list<array{child: string, column: string, parent: string}> every foreign key of a table whose rows have an id */
    private function keys(): array
    {
        return $this->keys ??= array_values(array_map(static fn (stdClass $row): array => ['child' => (string) $row->child, 'column' => (string) $row->col, 'parent' => (string) $row->parent], DB::select(<<<'SQL'
            SELECT c.relname AS child, a.attname AS col, f.relname AS parent
            FROM pg_constraint k
            JOIN pg_class c ON c.oid = k.conrelid
            JOIN pg_class f ON f.oid = k.confrelid
            JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = current_schema()
            JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = k.conkey[1] AND a.atttypid = 'uuid'::regtype
            WHERE k.contype = 'f' AND cardinality(k.conkey) = 1 AND NOT c.relispartition AND c.relname NOT IN ('persons', 'users')
              AND EXISTS (SELECT 1 FROM pg_attribute i WHERE i.attrelid = c.oid AND i.attname = 'id' AND i.atttypid = 'uuid'::regtype)
            ORDER BY 1, 2
            SQL)));
    }
}
