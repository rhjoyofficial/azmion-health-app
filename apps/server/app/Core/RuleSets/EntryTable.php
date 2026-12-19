<?php

declare(strict_types=1);

namespace App\Core\RuleSets;

use App\Core\Database\Casts\PgArray;
use App\Core\RuleSets\Contracts\RuleEntries;
use App\Core\RuleSets\Models\RuleSet;
use App\Core\Time\Clock;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use stdClass;

/**
 * The table work every entry kind shares (plan-WP-09 decisions 17 to 20), used by each module's RuleEntries handler
 * (Core classes are final, so the handlers hold one of these instead of extending a base). Every write takes the
 * draft's row FOR UPDATE first and refuses anything but a draft of this kind; the WP-04 entry guard refuses it again
 * in the database. Ids come from the column default (uuidv7(), monotonic in one session), so entries without an order
 * of their own list in the order they were written.
 */
final class EntryTable
{
    /**
     * @param  string  $table  the entry table (a constant of the handler, never input)
     * @param  bool  $ordered  the table has a `sort` column
     * @param  list<string>  $copied  the entry columns a copy carries (every column but id, rule_set_id, sort and the times)
     */
    public function __construct(
        public readonly RuleSetKind $kind,
        public readonly string $table,
        public readonly bool $ordered,
        private readonly array $copied,
        private readonly Clock $clock,
    ) {}

    /**
     * $cells as prepare() starts them: one value per column, text trimmed, empty text as null, a number as text.
     *
     * @param  array<string, mixed>  $cells
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    public static function trimmed(array $cells, array $columns): array
    {
        $values = [];
        foreach ($columns as $column) {
            $value = $cells[$column] ?? null;
            if (is_int($value) || is_float($value)) {
                $value = (string) $value;
            }
            if (is_string($value)) {
                $value = trim($value);
            }
            $values[$column] = $value === '' ? null : $value;
        }

        return $values;
    }

    /** The draft's row, held FOR UPDATE until the transaction ends; refused unless it is a draft of this kind. */
    public function lockDraft(RuleSet $draft): void
    {
        $row = DB::table('rule_sets')->where('id', $draft->id)->lockForUpdate()->first(['kind', 'status']);
        if ($row === null) {
            throw new RuleSetRefused("Rule set {$draft->id} does not exist.");
        }
        if ($row->kind !== $this->kind->value) {
            throw new RuleSetRefused("Rule set {$draft->id} is a {$row->kind} version, not {$this->kind->value}.");
        }
        if ($row->status !== RuleSetStatus::Draft->value) {
            throw new RuleSetRefused("Rule set {$draft->id} is {$row->status}, not draft.");
        }
    }

    /** @return list<stdClass> every entry of $set, in the list's order (sort, then the order written) */
    public function rawRows(RuleSet $set): array
    {
        $query = DB::table($this->table)->where('rule_set_id', $set->id);
        if ($this->ordered) {
            $query->orderBy('sort');
        }

        return array_values($query->orderBy('id')->get()->all());
    }

    /**
     * Whether another entry of the draft (not $entryId) matches $where: the natural key taken twice, said in words
     * before the database would refuse it.
     *
     * @param  Closure(Builder): mixed  $where
     */
    public function taken(RuleSet $draft, ?string $entryId, Closure $where): bool
    {
        $query = DB::table($this->table)->where('rule_set_id', $draft->id);
        if ($entryId !== null && Str::isUuid($entryId)) {
            $query->where('id', '<>', $entryId);
        }
        $where($query);

        return $query->exists();
    }

    /**
     * Adds one entry; an ordered kind puts it last.
     *
     * @param  array<string, mixed>  $values  column values
     */
    public function insert(RuleSet $draft, array $values): string
    {
        $this->lockDraft($draft);
        if ($this->ordered) {
            $last = DB::table($this->table)->where('rule_set_id', $draft->id)->max('sort');
            $values['sort'] = (is_numeric($last) ? (int) $last : 0) + 1;
        }

        return (string) DB::table($this->table)->insertGetId([...$values, 'rule_set_id' => $draft->id]);
    }

    /**
     * Changes one entry of the draft in place (its place in the order stays).
     *
     * @param  array<string, mixed>  $values  column values
     */
    public function update(RuleSet $draft, string $entryId, array $values): void
    {
        $this->lockDraft($draft);
        $changed = Str::isUuid($entryId)
            ? DB::table($this->table)->where('id', $entryId)->where('rule_set_id', $draft->id)->update([...$values, 'updated_at' => $this->now()])
            : 0;
        if ($changed === 0) {
            throw new RuleSetRefused("Entry {$entryId} is not in rule set {$draft->id}.");
        }
    }

    public function delete(RuleSet $draft, string $entryId): void
    {
        $this->lockDraft($draft);
        $deleted = Str::isUuid($entryId) ? DB::table($this->table)->where('id', $entryId)->where('rule_set_id', $draft->id)->delete() : 0;
        if ($deleted === 0) {
            throw new RuleSetRefused("Entry {$entryId} is not in rule set {$draft->id}.");
        }
    }

    /**
     * The new order of the draft's entries, in one statement. Every entry of the draft must be named exactly once.
     *
     * @param  list<string>  $ids
     */
    public function reorder(RuleSet $draft, array $ids): void
    {
        if (! $this->ordered) {
            throw new RuleSetRefused("The {$this->kind->value} entries have no order of their own, so there is no order to change.");
        }
        $this->lockDraft($draft);

        $given = array_map(fn (string $id): string => strtolower($id), $ids);
        $current = DB::table($this->table)->where('rule_set_id', $draft->id)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
        if (count($given) !== count(array_unique($given)) || count($given) !== count($current) || array_diff($current, $given) !== []) {
            throw new RuleSetRefused('A new order must name every entry of the draft exactly once.');
        }
        if ($given === []) {
            return;
        }

        DB::update(
            "UPDATE {$this->table} AS e SET sort = o.position, updated_at = ?
               FROM unnest(?::uuid[]) WITH ORDINALITY AS o(id, position)
              WHERE e.id = o.id AND e.rule_set_id = ?",
            [$this->now(), PgArray::literal($given), $draft->id],
        );
    }

    /**
     * Every entry of the draft replaced by $rows, in their order (decision 20: the delete and the insert in the
     * caller's one transaction). Returns how many entries were removed.
     *
     * @param  list<array<string, mixed>>  $rows  column values, every row with the same columns
     */
    public function replace(RuleSet $draft, array $rows): int
    {
        $this->lockDraft($draft);
        $removed = DB::table($this->table)->where('rule_set_id', $draft->id)->delete();

        // 500 rows a statement keeps the bound values far below PostgreSQL's 65,535.
        foreach (array_chunk($rows, 500) as $chunk => $part) {
            $insert = [];
            foreach ($part as $index => $values) {
                $row = [...$values, 'rule_set_id' => $draft->id];
                if ($this->ordered) {
                    $row['sort'] = $chunk * 500 + $index + 1;
                }
                $insert[] = $row;
            }
            DB::table($this->table)->insert($insert);
        }

        return $removed;
    }

    /** Every entry of $from copied into the draft $to, in the same order, with new ids (one statement). */
    public function copy(RuleSet $from, RuleSet $to): void
    {
        if ($from->kind !== $this->kind) {
            throw new RuleSetRefused("A {$this->kind->value} draft cannot copy a {$from->kind->value} version.");
        }
        $this->lockDraft($to);

        $columns = implode(', ', [...$this->copied, ...($this->ordered ? ['sort'] : [])]);
        $order = $this->ordered ? 'sort, id' : 'id';
        DB::insert(
            "INSERT INTO {$this->table} (rule_set_id, {$columns}) SELECT ?, {$columns} FROM {$this->table} WHERE rule_set_id = ? ORDER BY {$order}",
            [$to->id, $from->id],
        );
    }

    /**
     * Every entry of $rows checked again with the handler's rules, and every natural key that appears twice: one line
     * per problem, "<natural key>: <field>: <message>" (decision 18, at publish).
     *
     * @param  list<array<string, mixed>>  $rows  cells, with or without their id
     * @return list<string>
     */
    public function problems(RuleEntries $handler, array $rows): array
    {
        $rules = $handler->rules();
        $problems = [];
        $seen = [];
        foreach ($rows as $row) {
            $cells = array_diff_key($row, ['id' => true]);
            $key = $handler->naturalKey($cells);
            foreach (Validator::make($handler->prepare($cells), $rules)->errors()->messages() as $field => $messages) {
                foreach ($messages as $message) {
                    $problems[] = "{$key}: {$field}: {$message}";
                }
            }
            if (isset($seen[$key])) {
                $problems[] = "{$key}: this entry is in the version twice.";
            }
            $seen[$key] = true;
        }

        return $problems;
    }

    /** Now as the timestamptz(6) text the column stores (the query builder would drop the microseconds). */
    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s.uP');
    }
}
