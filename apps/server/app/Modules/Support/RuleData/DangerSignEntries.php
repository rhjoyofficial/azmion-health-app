<?php

declare(strict_types=1);

namespace App\Modules\Support\RuleData;

use App\Core\Database\Casts\PgArray;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\RuleSets\Contracts\RuleEntries;
use App\Core\RuleSets\EntryTable;
use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\Time\Clock;
use App\Modules\Support\Models\DangerSign;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * The danger signs of a version (plan-WP-09 decisions 18 and 19, spec/08 3.5): a code unique in the version, both
 * labels, who the sign applies to, the action, and at least one AI trigger phrase in each language. A cell holds the
 * phrases of one language as one text, split on "|" (empty phrases dropped). The list has an order: a new sign goes
 * last.
 */
final class DangerSignEntries implements RuleEntries
{
    public const array APPLIES_TO = ['all', 'child', 'adult', 'pregnancy', 'elderly'];

    public const array ACTIONS = ['emergency_first', 'duty_doctor_now'];

    private const array COLUMNS = ['code', 'label_bn', 'label_en', 'applies_to', 'action', 'ai_trigger_phrases_bn', 'ai_trigger_phrases_en'];

    private const array PHRASES = ['ai_trigger_phrases_bn', 'ai_trigger_phrases_en'];

    private readonly EntryTable $table;

    public function __construct(Clock $clock)
    {
        $this->table = new EntryTable(RuleSetKind::DangerSigns, 'danger_signs', true, self::COLUMNS, $clock);
    }

    public function kind(): RuleSetKind
    {
        return RuleSetKind::DangerSigns;
    }

    public function columns(): array
    {
        return self::COLUMNS;
    }

    public function columnTypes(): array
    {
        return [
            'code' => ['type' => 'text', 'allowed' => null],
            'label_bn' => ['type' => 'text', 'allowed' => null],
            'label_en' => ['type' => 'text', 'allowed' => null],
            'applies_to' => ['type' => 'enum', 'allowed' => self::APPLIES_TO],
            'action' => ['type' => 'enum', 'allowed' => self::ACTIONS],
            'ai_trigger_phrases_bn' => ['type' => 'text', 'allowed' => null],
            'ai_trigger_phrases_en' => ['type' => 'text', 'allowed' => null],
        ];
    }

    public function ordered(): bool
    {
        return true;
    }

    public function prepare(array $cells): array
    {
        $values = EntryTable::trimmed($cells, self::COLUMNS);
        foreach (self::PHRASES as $column) {
            $values[$column] = self::phrases($values[$column]);
        }

        return $values;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'],
            'label_bn' => ['required', 'string', 'max:200'],
            'label_en' => ['required', 'string', 'max:200'],
            'applies_to' => ['required', Rule::in(self::APPLIES_TO)],
            'action' => ['required', Rule::in(self::ACTIONS)],
            'ai_trigger_phrases_bn' => ['required', 'array', 'min:1', 'max:50'],
            'ai_trigger_phrases_bn.*' => ['string', 'max:200'],
            'ai_trigger_phrases_en' => ['required', 'array', 'min:1', 'max:50'],
            'ai_trigger_phrases_en.*' => ['string', 'max:200'],
        ];
    }

    public function list(RuleSet $set, ListQuery $query): Paginated
    {
        $page = $query
            ->filters(['q' => function (Builder $signs, string $words): void {
                $like = '%'.addcslashes($words, '%_\\').'%';
                $signs->where('code', 'ilike', $like)->orWhere('label_en', 'ilike', $like)->orWhere('label_bn', 'ilike', $like);
            }])
            ->sorts()
            ->defaultSort('sort')
            ->pages(DangerSign::query()->where('rule_set_id', $set->id));

        return $page->through(fn (DangerSign $sign): array => $this->row((object) $sign->getAttributes()));
    }

    public function rows(RuleSet $set): array
    {
        return array_map($this->row(...), $this->table->rawRows($set));
    }

    public function write(RuleSet $draft, ?string $entryId, array $data): string
    {
        $this->table->lockDraft($draft);
        if ($this->table->taken($draft, $entryId, fn (QueryBuilder $signs) => $signs->where('code', $data['code'] ?? null))) {
            throw ValidationException::withMessages(['code' => 'This draft already has a sign with this code.']);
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

        return is_string($code) ? trim($code) : '';
    }

    public function validateForPublish(RuleSet $set): array
    {
        return $this->table->problems($this, $this->rows($set));
    }

    /**
     * The phrases of one language: a "|" separated text or a list, trimmed, empty ones dropped. Anything else stays as
     * given, so rules() names it.
     */
    private static function phrases(mixed $value): mixed
    {
        if ($value === null) {
            return [];
        }
        $parts = is_string($value) ? explode('|', $value) : $value;
        if (! is_array($parts)) {
            return $value;
        }

        $phrases = [];
        foreach ($parts as $part) {
            $phrase = is_string($part) ? trim($part) : $part;
            if ($phrase !== '' && $phrase !== null) {
                $phrases[] = $phrase;
            }
        }

        return $phrases;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function values(array $data): array
    {
        $values = [
            'code' => $data['code'],
            'label_bn' => $data['label_bn'],
            'label_en' => $data['label_en'],
            'applies_to' => $data['applies_to'],
            'action' => $data['action'],
        ];
        foreach (self::PHRASES as $column) {
            $phrases = is_array($data[$column] ?? null) ? $data[$column] : [];
            $values[$column] = PgArray::literal(array_values(array_map(fn (mixed $phrase): string => (string) $phrase, $phrases)));
        }

        return $values;
    }

    /** @return array<string, mixed> the id and the cells of one stored sign */
    private function row(stdClass $raw): array
    {
        $row = ['id' => (string) $raw->id];
        foreach (['code', 'label_bn', 'label_en', 'applies_to', 'action'] as $column) {
            $row[$column] = $raw->{$column};
        }
        foreach (self::PHRASES as $column) {
            $row[$column] = implode(' | ', PgArray::parse(is_string($raw->{$column}) ? $raw->{$column} : '{}'));
        }

        return $row;
    }
}
