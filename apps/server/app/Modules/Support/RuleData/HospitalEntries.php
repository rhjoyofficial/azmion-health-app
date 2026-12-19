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
use App\Modules\Support\Models\Hospital;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * The hospitals of a version (plan-WP-09 decisions 18 and 19, spec/08 3.6): the code of an upazila, both names, the
 * kind, a phone and an address, emergency yes or no, and a map point with both coordinates or neither. The list has
 * an order. The partner link (Services module) is not edited here: a change keeps it, a copy carries it.
 */
final class HospitalEntries implements RuleEntries
{
    public const array KINDS = ['upazila_health_complex', 'district_hospital', 'medical_college', 'private', 'clinic'];

    private const array COLUMNS = ['upazila_code', 'name_en', 'name_bn', 'kind', 'phone', 'address', 'has_emergency', 'lat', 'lng'];

    private const array YES = ['yes', 'true', '1'];

    private const array NO = ['no', 'false', '0'];

    private readonly EntryTable $table;

    public function __construct(Clock $clock, private readonly AreaTree $areas)
    {
        $this->table = new EntryTable(RuleSetKind::Hospitals, 'hospitals', true, [
            'upazila_id', 'name_en', 'name_bn', 'kind', 'phone', 'address', 'has_emergency', 'lat', 'lng', 'partner_id',
        ], $clock);
    }

    public function kind(): RuleSetKind
    {
        return RuleSetKind::Hospitals;
    }

    public function columns(): array
    {
        return self::COLUMNS;
    }

    public function columnTypes(): array
    {
        return [
            'upazila_code' => ['type' => 'area', 'allowed' => null],
            'name_en' => ['type' => 'text', 'allowed' => null],
            'name_bn' => ['type' => 'text', 'allowed' => null],
            'kind' => ['type' => 'enum', 'allowed' => self::KINDS],
            'phone' => ['type' => 'text', 'allowed' => null],
            'address' => ['type' => 'text', 'allowed' => null],
            'has_emergency' => ['type' => 'bool', 'allowed' => null],
            'lat' => ['type' => 'number', 'allowed' => null],
            'lng' => ['type' => 'number', 'allowed' => null],
        ];
    }

    public function ordered(): bool
    {
        return true;
    }

    public function prepare(array $cells): array
    {
        $values = EntryTable::trimmed($cells, self::COLUMNS);
        $emergency = $values['has_emergency'];
        if (is_string($emergency)) {
            $word = strtolower($emergency);
            $values['has_emergency'] = in_array($word, self::YES, true) ? true : (in_array($word, self::NO, true) ? false : $emergency);
        }

        return $values;
    }

    public function rules(): array
    {
        $codes = new AreaCodes($this->areas);

        return [
            'upazila_code' => ['required', 'string', new EntryCheck(fn (mixed $value): ?string => is_string($value) && $codes->id($value, 'upazila') === null
                ? "\"{$value}\" is not the code of an upazila." : null)],
            'name_en' => ['required', 'string', 'max:200'],
            'name_bn' => ['required', 'string', 'max:200'],
            'kind' => ['required', Rule::in(self::KINDS)],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:300'],
            'has_emergency' => ['required', 'boolean'],
            'lat' => ['nullable', 'required_with:lng', 'numeric', 'between:-90,90', 'regex:/^-?[0-9]{1,2}(\.[0-9]{1,6})?$/'],
            'lng' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180', 'regex:/^-?[0-9]{1,3}(\.[0-9]{1,6})?$/'],
        ];
    }

    public function list(RuleSet $set, ListQuery $query): Paginated
    {
        $codes = new AreaCodes($this->areas);
        $page = $query
            ->filters(['q' => function (Builder $hospitals, string $words): void {
                $like = '%'.addcslashes($words, '%_\\').'%';
                $hospitals->where('name_en', 'ilike', $like)->orWhere('name_bn', 'ilike', $like)->orWhere('address', 'ilike', $like);
            }])
            ->sorts()
            ->defaultSort('sort')
            ->pages(Hospital::query()->where('rule_set_id', $set->id));

        return $page->through(fn (Hospital $hospital): array => $this->row((object) $hospital->getAttributes(), $codes));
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
        $taken = $this->table->taken($draft, $entryId, fn (QueryBuilder $hospitals) => $hospitals
            ->where('upazila_id', $values['upazila_id'])->whereRaw('lower(name_en) = ?', [mb_strtolower((string) $values['name_en'])]));
        if ($taken) {
            throw ValidationException::withMessages(['name_en' => 'This draft already lists a hospital of this name in this upazila.']);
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

        return $part('upazila_code').'|'.mb_strtolower($part('name_en'));
    }

    public function validateForPublish(RuleSet $set): array
    {
        return $this->table->problems($this, $this->rows($set));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function values(array $data, AreaCodes $codes): array
    {
        return [
            'upazila_id' => $codes->id($data['upazila_code'] ?? null, 'upazila'),
            'name_en' => $data['name_en'],
            'name_bn' => $data['name_bn'],
            'kind' => $data['kind'],
            'phone' => $data['phone'] ?? null,
            'address' => $data['address'] ?? null,
            'has_emergency' => (bool) $data['has_emergency'],
            'lat' => $data['lat'] ?? null,
            'lng' => $data['lng'] ?? null,
        ];
    }

    /** @return array<string, mixed> the id and the cells of one stored hospital (the map point as the database writes it) */
    private function row(stdClass $raw, AreaCodes $codes): array
    {
        return [
            'id' => (string) $raw->id,
            'upazila_code' => $codes->code($raw->upazila_id),
            'name_en' => $raw->name_en,
            'name_bn' => $raw->name_bn,
            'kind' => $raw->kind,
            'phone' => $raw->phone,
            'address' => $raw->address,
            'has_emergency' => (bool) $raw->has_emergency,
            'lat' => $raw->lat,
            'lng' => $raw->lng,
        ];
    }
}
