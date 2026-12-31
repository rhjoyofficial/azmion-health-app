<?php

declare(strict_types=1);

namespace App\Core\DataRights\Retention;

use App\Core\Database\Casts\PgArray;
use App\Core\DataRights\ErasureRun;
use App\Core\People\Contracts\HeldPeople;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The rows of one table that are past their time: counts them and takes them, for a rule whose rows simply go. The columns are written
 * in the code of the rule, over the row `old`, never input.
 *
 * A row under a legal hold stays: asked in the list, and again after the rows of the people are written without a change, which a new
 * hold takes too. Nobody bound as HeldPeople is an error, not "nobody is held".
 */
final readonly class RetentionRows
{
    private const string NOBODY = 'NULL::uuid';

    /**
     * @param  literal-string  $table  its key is `id`
     * @param  literal-string  $moment  when the time of the row began
     * @param  literal-string|null  $person  the person the row is about; null with $login null: the row leads to nobody
     * @param  literal-string|null  $login  the login the row belongs to
     * @param  literal-string  $which  which rows the rule is about at all
     * @param  literal-string|null  $door  the flag the guard of an append-only table asks for
     * @param  bool  $isListed  every row gets its line in `deletion_logs`; false: the run says how many
     */
    public function __construct(
        private HeldPeople $people,
        private string $table,
        private string $moment,
        private ?string $person = null,
        private ?string $login = null,
        private string $which = 'TRUE',
        private ?string $door = null,
        private bool $isListed = true,
    ) {}

    /** @param  Builder|null  $among  only rows of these people, a question that selects their ids */
    public function count(RetentionTerm $term, ?Builder $among = null): RetentionCount
    {
        [$which, $bindings] = $this->which($among);
        $row = DB::selectOne("SELECT count(*) AS past, count(*) FILTER (WHERE {$this->held()}) AS held
            FROM (SELECT * FROM {$this->table} old WHERE {$this->moment} < ? AND {$which}) old", [$term->beforeSql(), ...$bindings]);

        return new RetentionCount((int) $row->past - (int) $row->held, (int) $row->held, DB::table($this->table)->count());
    }

    /** @param  int<1, max>  $limit */
    public function sweep(RetentionTerm $term, ErasureRun $run, ?string $after, int $limit, ?Builder $among = null): RetentionSwept
    {
        [$which, $bindings] = $this->which($among);

        return DB::transaction(function () use ($term, $run, $after, $limit, $which, $bindings): RetentionSwept {
            $found = DB::select("SELECT old.id FROM {$this->table} old
                WHERE old.id > ? AND {$this->moment} < ? AND {$which} AND NOT {$this->held()} ORDER BY old.id LIMIT ?",
                [$after ?? '00000000-0000-0000-0000-000000000000', $term->beforeSql(), ...$bindings, $limit]);
            if ($found === []) {
                return new RetentionSwept(0, 0, null);
            }
            $ids = self::ids($found);
            $this->lockPeople($ids);
            $this->openDoor(true);
            $gone = DB::select("DELETE FROM {$this->table} old WHERE old.id = ANY (?::uuid[]) AND {$this->moment} < ? AND {$which} AND NOT {$this->held()}
                RETURNING old.id, coalesce({$this->personSql()}, (SELECT owner.id FROM persons owner WHERE owner.user_id = {$this->loginSql()})) AS person_id",
                [PgArray::literal($ids), $term->beforeSql(), ...$bindings]);
            $this->openDoor(false);
            if ($this->isListed) {
                DeletionLines::write($run, $this->table, array_column($gone, 'person_id', 'id'), $term->now);
            }

            return new RetentionSwept(count($gone), 0, $ids[array_key_last($ids)] ?? null);
        }, 2);
    }

    /** @return array{string, list<mixed>} the condition and what is bound in it */
    private function which(?Builder $among): array
    {
        return $among === null ? [$this->which, []] : ["{$this->which} AND {$this->personSql()} IN ({$among->toSql()})", $among->getBindings()];
    }

    /** @return literal-string */
    private function held(): string
    {
        return $this->person === null && $this->login === null ? 'FALSE' : $this->people->sql($this->personSql(), $this->loginSql());
    }

    /** @return literal-string */
    private function personSql(): string
    {
        return $this->person ?? self::NOBODY;
    }

    /** @return literal-string */
    private function loginSql(): string
    {
        return $this->login ?? self::NOBODY;
    }

    /**
     * In the order of their ids, so that two runs never wait for each other in a circle.
     *
     * @param  list<string>  $ids
     */
    private function lockPeople(array $ids): void
    {
        if ($this->person === null && $this->login === null) {
            return;
        }
        $people = self::ids(DB::select("SELECT p.id FROM persons p WHERE p.id IN (
                SELECT {$this->personSql()} FROM {$this->table} old WHERE old.id = ANY (?::uuid[]))
            OR p.user_id IN (SELECT {$this->loginSql()} FROM {$this->table} old WHERE old.id = ANY (?::uuid[])) ORDER BY p.id FOR UPDATE", [PgArray::literal($ids), PgArray::literal($ids)]));
        if ($people !== []) {
            DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ANY (?::uuid[])', [PgArray::literal($people)]);
        }
    }

    /**
     * @param  array<mixed>  $rows
     * @return list<string>
     */
    private static function ids(array $rows): array
    {
        return array_values(array_map(static fn (mixed $row): string => (string) data_get($row, 'id'), $rows));
    }

    private function openDoor(bool $isOpen): void
    {
        if ($this->door !== null) {
            DB::select('SELECT set_config(?, ?, true)', [$this->door, $isOpen ? 'on' : '']);
        }
    }
}
