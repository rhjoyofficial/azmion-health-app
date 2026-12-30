<?php

declare(strict_types=1);

namespace App\Modules\Vault\RuleData;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\RuleSets\Contracts\RuleEntries;
use App\Core\RuleSets\EntryCheck;
use App\Core\RuleSets\EntryTable;
use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\Time\Clock;
use App\Modules\Vault\Models\CriticalValueRule;
use App\Modules\Vault\Models\ObservationType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * The critical values of a version (plan-WP-09 decisions 18 and 19, spec/08 3.7): a value code and its unit (one entry
 * per code and unit in a version), at least one limit, the low limit below the high one, numbers that fit the
 * numeric(14,4) columns, and the message in Bangla and English. The list has no order of its own.
 *
 * A value and its rule meet only on exactly the same code and unit (plan-WP-18 decision 25 b). So the list takes only what people can type
 * today (`observation_types`), only limits that a typed number can pass, and is published only when nothing that needs limits is missing.
 */
final class CriticalValueEntries implements RuleEntries
{
    /** A number numeric(14,4) holds: at most 10 digits before the point and 4 after. */
    private const string LIMIT = '/^-?\d{1,10}(\.\d{1,4})?$/';

    private const array COLUMNS = ['code', 'unit', 'low_critical', 'high_critical', 'message_bn', 'message_en'];

    private readonly EntryTable $table;

    public function __construct(Clock $clock)
    {
        $this->table = new EntryTable(RuleSetKind::CriticalValues, 'critical_value_rules', false, self::COLUMNS, $clock);
    }

    public function kind(): RuleSetKind
    {
        return RuleSetKind::CriticalValues;
    }

    public function columns(): array
    {
        return self::COLUMNS;
    }

    public function columnTypes(): array
    {
        return [
            'code' => ['type' => 'enum', 'allowed' => array_keys($this->types())],
            'unit' => ['type' => 'enum', 'allowed' => array_values(array_unique(array_column($this->types(), 'unit')))],
            'low_critical' => ['type' => 'number', 'allowed' => null],
            'high_critical' => ['type' => 'number', 'allowed' => null],
            'message_bn' => ['type' => 'text', 'allowed' => null],
            'message_en' => ['type' => 'text', 'allowed' => null],
        ];
    }

    public function ordered(): bool
    {
        return false;
    }

    public function prepare(array $cells): array
    {
        return EntryTable::trimmed($cells, self::COLUMNS);
    }

    public function rules(): array
    {
        $number = fn (mixed $value): bool => is_string($value) && preg_match(self::LIMIT, $value) === 1;
        $types = $this->types();
        $typeOf = fn (array $entry): ?array => is_string($entry['code'] ?? null) ? $types[$entry['code']] ?? null : null;
        $reachable = new EntryCheck(function (mixed $value, array $entry) use ($number, $typeOf): ?string {
            $type = $typeOf($entry);
            if ($type === null || ! $number($value)) {
                return null;
            }

            return ($type['min'] !== null && (float) $value < (float) $type['min']) || ($type['max'] !== null && (float) $value > (float) $type['max'])
                ? "The form takes only {$type['min']} to {$type['max']} {$type['unit']}, so no number could ever pass this limit." : null;
        });

        return [
            'code' => ['bail', 'required', 'string', new EntryCheck(fn (mixed $value): ?string => is_string($value) && isset($types[$value])
                ? null : 'Nobody can type a value with this code. Pick one of: '.implode(', ', array_keys($types)).'.')],
            'unit' => ['bail', 'required', 'string', new EntryCheck(function (mixed $value, array $entry) use ($typeOf): ?string {
                $type = $typeOf($entry);

                return $type === null || $type['unit'] === $value ? null : "This value is typed in {$type['unit']}, so a limit in another unit would never be asked.";
            })],
            'low_critical' => [
                new EntryCheck(fn (mixed $value, array $entry): ?string => $value === null && ($entry['high_critical'] ?? null) === null
                    ? 'A critical value needs at least one limit.' : null),
                'nullable', 'string', 'regex:'.self::LIMIT,
                // Compared as decimals of at most 14 digits: exact enough for a limit (never money).
                new EntryCheck(fn (mixed $value, array $entry): ?string => $number($value) && $number($entry['high_critical'] ?? null)
                    && (float) $value >= (float) $entry['high_critical'] ? 'The low limit must be below the high limit.' : null),
                $reachable,
            ],
            'high_critical' => ['nullable', 'string', 'regex:'.self::LIMIT, $reachable],
            'message_bn' => ['required', 'string', 'max:500'],
            'message_en' => ['required', 'string', 'max:500'],
        ];
    }

    public function list(RuleSet $set, ListQuery $query): Paginated
    {
        $page = $query
            ->filters(['q' => function (Builder $values, string $words): void {
                $like = '%'.addcslashes($words, '%_\\').'%';
                $values->where('code', 'ilike', $like)->orWhere('unit', 'ilike', $like)->orWhere('message_en', 'ilike', $like);
            }])
            ->sorts()
            ->defaultSort('id')
            ->pages(CriticalValueRule::query()->where('rule_set_id', $set->id));

        return $page->through(fn (CriticalValueRule $rule): array => $this->row((object) $rule->getAttributes()));
    }

    public function rows(RuleSet $set): array
    {
        return array_map($this->row(...), $this->table->rawRows($set));
    }

    public function write(RuleSet $draft, ?string $entryId, array $data): string
    {
        $this->table->lockDraft($draft);
        $taken = $this->table->taken($draft, $entryId, fn (QueryBuilder $values) => $values
            ->where('code', $data['code'] ?? null)->where('unit', $data['unit'] ?? null));
        if ($taken) {
            throw ValidationException::withMessages(['code' => 'This draft already has this value in this unit.']);
        }

        $values = $this->values($data);
        if ($entryId === null) {
            return $this->table->insert($draft, $values);
        }
        $this->table->update($draft, $entryId, $values);

        return strtolower($entryId);
    }

    public function delete(RuleSet $draft, string $entryId): void
    {
        $this->table->delete($draft, $entryId);
    }

    public function reorder(RuleSet $draft, array $ids): void
    {
        $this->table->reorder($draft, $ids);
    }

    public function replace(RuleSet $draft, array $entries): int
    {
        return $this->table->replace($draft, array_map($this->values(...), $entries));
    }

    public function copy(RuleSet $from, RuleSet $to): void
    {
        $this->table->copy($from, $to);
    }

    public function naturalKey(array $entry): string
    {
        $code = $entry['code'] ?? null;
        $unit = $entry['unit'] ?? null;

        return (is_string($code) ? trim($code) : '').'|'.(is_string($unit) ? trim($unit) : '');
    }

    public function validateForPublish(RuleSet $set): array
    {
        return [...$this->table->problems($this, $this->rows($set)), ...$this->without($set)];
    }

    /** @return list<string> what needs limits and has none here: such a number could not be saved any more */
    private function without(RuleSet $set): array
    {
        $given = CriticalValueRule::query()->where('rule_set_id', $set->id)->get(['code', 'unit'])
            ->map(fn (CriticalValueRule $rule): string => "{$rule->code}|{$rule->unit}")->all();
        $missing = [];
        foreach ($this->types() as $code => $type) {
            if ($type['needsLimits'] && ! in_array("{$code}|{$type['unit']}", $given, true)) {
                $missing[] = "{$code} ({$type['unit']})";
            }
        }

        return $missing === [] ? [] : ['These values need a danger limit and have none in this version: '.implode(', ', $missing).'.'];
    }

    /**
     * What people can type today, by code: each code has one active unit.
     *
     * @return array<string, array{unit: string, min: string|null, max: string|null, needsLimits: bool}>
     */
    private function types(): array
    {
        $types = [];
        foreach (ObservationType::query()->active()->get() as $type) {
            $types[$type->code] = ['unit' => $type->unit, 'min' => $type->plausible_min, 'max' => $type->plausible_max, 'needsLimits' => $type->needsLimits()];
        }

        return $types;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function values(array $data): array
    {
        $values = [];
        foreach (self::COLUMNS as $column) {
            $values[$column] = $data[$column] ?? null;
        }

        return $values;
    }

    /** @return array<string, mixed> the id and the cells of one stored value (limits as the database writes them) */
    private function row(stdClass $raw): array
    {
        $row = ['id' => (string) $raw->id];
        foreach (self::COLUMNS as $column) {
            $row[$column] = $raw->{$column};
        }

        return $row;
    }
}
