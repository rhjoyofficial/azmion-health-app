<?php

declare(strict_types=1);

namespace App\Modules\Support\RuleData;

use App\Core\Areas\AreaTree;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\RuleSets\Contracts\RuleEntries;
use App\Core\RuleSets\EntryCheck;
use App\Core\RuleSets\EntryTable;
use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\Time\Clock;
use App\Modules\Support\Models\Helpline;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * The helplines of a version (plan-WP-09 decisions 18 and 19, spec/08 3.6): both names, a number of digits only (3 to
 * 15), a scope, and an area that agrees with it: none for a national helpline, the code of a district or of an
 * upazila otherwise. The list has an order. A version is published only with the national 999 row (checked here and
 * by `rule_sets_publish_guard`).
 */
final class HelplineEntries implements RuleEntries
{
    public const array SCOPES = ['national', 'district', 'upazila'];

    private const array COLUMNS = ['name_en', 'name_bn', 'number', 'scope', 'area_code', 'available'];

    private readonly EntryTable $table;

    public function __construct(Clock $clock, private readonly AreaTree $areas)
    {
        $this->table = new EntryTable(RuleSetKind::Helplines, 'helplines', true, ['name_en', 'name_bn', 'number', 'scope', 'area_id', 'available'], $clock);
    }

    public function kind(): RuleSetKind
    {
        return RuleSetKind::Helplines;
    }

    public function columns(): array
    {
        return self::COLUMNS;
    }

    public function columnTypes(): array
    {
        return [
            'name_en' => ['type' => 'text', 'allowed' => null],
            'name_bn' => ['type' => 'text', 'allowed' => null],
            'number' => ['type' => 'text', 'allowed' => null],
            'scope' => ['type' => 'enum', 'allowed' => self::SCOPES],
            'area_code' => ['type' => 'area', 'allowed' => null],
            'available' => ['type' => 'text', 'allowed' => null],
        ];
    }

    public function ordered(): bool
    {
        return true;
    }

    public function prepare(array $cells): array
    {
        return EntryTable::trimmed($cells, self::COLUMNS);
    }

    public function rules(): array
    {
        $codes = new AreaCodes($this->areas);

        return [
            'name_en' => ['required', 'string', 'max:200'],
            'name_bn' => ['required', 'string', 'max:200'],
            'number' => ['required', 'string', 'regex:/^[0-9]{3,15}$/'],
            'scope' => ['required', Rule::in(self::SCOPES)],
            'area_code' => [new EntryCheck(fn (mixed $value, array $entry): ?string => match ($entry['scope'] ?? null) {
                'national' => $value === null ? null : 'A national helpline has no area.',
                'district', 'upazila' => match (true) {
                    $value === null => "A {$entry['scope']} helpline needs the code of its {$entry['scope']}.",
                    $codes->id($value, (string) $entry['scope']) === null => '"'.(is_scalar($value) ? (string) $value : '').'" is not the code of a '.$entry['scope'].'.',
                    default => null,
                },
                default => null,
            })],
            'available' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function list(RuleSet $set, ListQuery $query): Paginated
    {
        $codes = new AreaCodes($this->areas);
        $page = $query
            ->filters(['q' => function (Builder $helplines, string $words): void {
                $like = '%'.addcslashes($words, '%_\\').'%';
                $helplines->where('name_en', 'ilike', $like)->orWhere('name_bn', 'ilike', $like)->orWhere('number', 'ilike', $like);
            }])
            ->sorts()
            ->defaultSort('sort')
            ->pages(Helpline::query()->where('rule_set_id', $set->id));

        return $page->through(fn (Helpline $helpline): array => $this->row((object) $helpline->getAttributes(), $codes));
    }

    public function rows(RuleSet $set): array
    {
        $codes = new AreaCodes($this->areas);

        return array_map(fn (stdClass $raw): array => $this->row($raw, $codes), $this->table->rawRows($set));
    }

    public function write(RuleSet $draft, ?string $entryId, array $data): string
    {
        $this->table->lockDraft($draft);
        $values = $this->values($data, new AreaCodes($this->areas));
        $taken = $this->table->taken($draft, $entryId, fn (QueryBuilder $helplines) => $helplines
            ->where('scope', $values['scope'])->where('area_id', $values['area_id'])->where('number', $values['number']));
        if ($taken) {
            throw ValidationException::withMessages(['number' => 'This draft already lists this number for this area.']);
        }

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
        $codes = new AreaCodes($this->areas);

        return $this->table->replace($draft, array_map(fn (array $entry): array => $this->values($entry, $codes), $entries));
    }

    public function copy(RuleSet $from, RuleSet $to): void
    {
        $this->table->copy($from, $to);
    }

    public function naturalKey(array $entry): string
    {
        $part = fn (string $column): string => is_string($entry[$column] ?? null) ? trim($entry[$column]) : '';

        return $part('scope').'|'.$part('area_code').'|'.$part('number');
    }

    public function validateForPublish(RuleSet $set): array
    {
        $rows = $this->rows($set);
        $problems = $this->table->problems($this, $rows);
        $national999 = array_filter($rows, fn (array $row): bool => $row['scope'] === 'national' && $row['number'] === '999');
        if ($national999 === []) {
            $problems[] = 'The national 999 row is missing: helplines are published only with it (spec/08 3.6).';
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function values(array $data, AreaCodes $codes): array
    {
        $scope = is_string($data['scope'] ?? null) ? $data['scope'] : '';

        return [
            'name_en' => $data['name_en'],
            'name_bn' => $data['name_bn'],
            'number' => $data['number'],
            'scope' => $scope,
            'area_id' => $scope === 'national' ? null : $codes->id($data['area_code'] ?? null, $scope),
            'available' => $data['available'] ?? null,
        ];
    }

    /** @return array<string, mixed> the id and the cells of one stored helpline */
    private function row(stdClass $raw, AreaCodes $codes): array
    {
        return [
            'id' => (string) $raw->id,
            'name_en' => $raw->name_en,
            'name_bn' => $raw->name_bn,
            'number' => $raw->number,
            'scope' => $raw->scope,
            'area_code' => $codes->code($raw->area_id),
            'available' => $raw->available,
        ];
    }
}
