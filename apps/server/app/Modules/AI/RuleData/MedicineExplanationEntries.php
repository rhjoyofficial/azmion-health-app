<?php

declare(strict_types=1);

namespace App\Modules\AI\RuleData;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\RuleSets\Contracts\RuleEntries;
use App\Core\RuleSets\EntryCheck;
use App\Core\RuleSets\EntryTable;
use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\Time\Clock;
use App\Modules\AI\Models\MedicineExplanation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * What a medicine is for, by its content and never by a brand (plan-WP-21 decision 11): one line for a content in a version, in both
 * languages, with where it comes from. A cell holds the name of the content as WP-17 knows it; its other names are found too.
 */
final class MedicineExplanationEntries implements RuleEntries
{
    private const array TEXTS = ['used_for_bn', 'used_for_en', 'cautions_bn', 'cautions_en', 'source'];

    private const array COLUMNS = ['content', ...self::TEXTS];

    private readonly EntryTable $table;

    /** @var array<string, array{id: string, name: string}> */
    private array $found = [];

    public function __construct(Clock $clock)
    {
        $this->table = new EntryTable(RuleSetKind::MedicineExplanations, 'medicine_explanations', false, ['ingredient_id', ...self::TEXTS], $clock);
    }

    public function kind(): RuleSetKind
    {
        return RuleSetKind::MedicineExplanations;
    }

    public function columns(): array
    {
        return self::COLUMNS;
    }

    public function columnTypes(): array
    {
        return array_fill_keys(self::COLUMNS, ['type' => 'text', 'allowed' => null]);
    }

    public function ordered(): bool
    {
        return false;
    }

    public function prepare(array $cells): array
    {
        $values = EntryTable::trimmed($cells, self::COLUMNS);
        if (is_string($values['content'])) {
            $name = trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($values['content'])));
            $values['content'] = $this->content($name)['name'] ?? $name;
        }

        return $values;
    }

    public function rules(): array
    {
        $text = ['required', 'string', 'max:2000'];

        return [
            'content' => ['required', 'string', 'max:200', new EntryCheck(fn (mixed $value): ?string => is_string($value) && $this->content($value) === null
                ? "\"{$value}\" is not a content on our list." : null)],
            'used_for_bn' => $text, 'used_for_en' => $text, 'cautions_bn' => $text, 'cautions_en' => $text,
            'source' => ['required', 'string', 'max:500'],
        ];
    }

    public function list(RuleSet $set, ListQuery $query): Paginated
    {
        $page = $query
            ->filters(['q' => function (Builder $lines, string $words): void {
                $like = '%'.addcslashes($words, '%_\\').'%';
                $lines->whereIn('ingredient_id', fn (QueryBuilder $names) => $names->from('ingredients')->select('id')->where('name', 'ilike', $like));
            }])
            ->sorts()
            ->defaultSort('id')
            ->pages(MedicineExplanation::query()->where('rule_set_id', $set->id));
        $names = self::names(array_column($page->data, 'ingredient_id'));

        return $page->through(static fn (MedicineExplanation $line): array => self::row((object) $line->getAttributes(), $names));
    }

    public function rows(RuleSet $set): array
    {
        $rows = $this->table->rawRows($set);
        $names = self::names(array_column($rows, 'ingredient_id'));

        return array_map(static fn (stdClass $raw): array => self::row($raw, $names), $rows);
    }

    public function write(RuleSet $draft, ?string $entryId, array $data): string
    {
        $this->table->lockDraft($draft);
        $values = $this->values($data);
        if ($this->table->taken($draft, $entryId, fn (QueryBuilder $lines) => $lines->where('ingredient_id', $values['ingredient_id']))) {
            throw ValidationException::withMessages(['content' => 'This draft already explains this content.']);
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
        return $this->table->replace($draft, array_map($this->values(...), $entries));
    }

    public function copy(RuleSet $from, RuleSet $to): void
    {
        $this->table->copy($from, $to);
    }

    /** prepare() has put the one name of the content here, so a file that holds two names of one content is refused in words. */
    public function naturalKey(array $entry): string
    {
        return is_string($entry['content'] ?? null) ? trim($entry['content']) : '';
    }

    public function validateForPublish(RuleSet $set): array
    {
        return $this->table->problems($this, $this->rows($set));
    }

    /** @return array{id: string, name: string}|null the content behind one of its names; what was found once is not asked again */
    private function content(string $name): ?array
    {
        if (! isset($this->found[$name])) {
            $row = DB::table('ingredients')->where('name', $name)->first(['id', 'name'])
                ?? DB::table('ingredients')->whereIn('id', fn (QueryBuilder $other) => $other->from('ingredient_names')->select('ingredient_id')->where('name', $name))->first(['id', 'name']);
            if ($row === null) {
                return null;
            }
            $this->found[$name] = ['id' => (string) $row->id, 'name' => (string) $row->name];
        }

        return $this->found[$name];
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<string, string>
     */
    private static function names(array $ids): array
    {
        return DB::table('ingredients')->whereIn('id', array_values($ids))->pluck('name', 'id')->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function values(array $data): array
    {
        return ['ingredient_id' => $this->content((string) $data['content'])['id'] ?? null, ...array_intersect_key($data, array_flip(self::TEXTS))];
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private static function row(stdClass $raw, array $names): array
    {
        return ['id' => (string) $raw->id, 'content' => $names[$raw->ingredient_id] ?? null, ...array_intersect_key((array) $raw, array_flip(self::TEXTS))];
    }
}
