<?php

declare(strict_types=1);

namespace App\Modules\AI\RuleData;

use App\Core\Database\Casts\PgArray;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\RuleSets\Contracts\RuleEntries;
use App\Core\RuleSets\EntryCheck;
use App\Core\RuleSets\EntryTable;
use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\Time\Clock;
use App\Modules\AI\Models\HelperTopic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * The topics of the patient helper (plan-WP-21 decision 7): a code unique in the version, title and text in both languages, the phrases
 * people use for it (split on "|", at least one in one of the languages), the kind of doctor by its address word (may be empty), and
 * where the text comes from. The helper shows these texts and no other.
 */
final class HelperTopicEntries implements RuleEntries
{
    private const array COLUMNS = ['code', 'title_bn', 'title_en', 'body_bn', 'body_en', 'phrases_bn', 'phrases_en', 'speciality', 'source'];

    private const array PHRASES = ['phrases_bn', 'phrases_en'];

    private readonly EntryTable $table;

    public function __construct(Clock $clock)
    {
        $this->table = new EntryTable(RuleSetKind::HelperTopics, 'helper_topics', true,
            ['code', 'title_bn', 'title_en', 'body_bn', 'body_en', 'phrases_bn', 'phrases_en', 'speciality_id', 'source'], $clock);
    }

    public function kind(): RuleSetKind
    {
        return RuleSetKind::HelperTopics;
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
        $specialities = $this->specialities();

        return [
            'code' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/D'],
            'title_bn' => ['required', 'string', 'max:200'],
            'title_en' => ['required', 'string', 'max:200'],
            'body_bn' => ['required', 'string', 'max:4000'],
            'body_en' => ['required', 'string', 'max:4000'],
            'phrases_bn' => ['array', 'max:50'],
            'phrases_bn.*' => ['string', 'max:200'],
            'phrases_en' => ['array', 'max:50', new EntryCheck(static fn (mixed $value, array $entry): ?string => $value === [] && ($entry['phrases_bn'] ?? []) === []
                ? 'Give at least one phrase in one of the languages.' : null)],
            'phrases_en.*' => ['string', 'max:200'],
            'speciality' => ['nullable', 'string', new EntryCheck(static fn (mixed $value): ?string => is_string($value) && ! in_array($value, $specialities, true)
                ? "\"{$value}\" is not a kind of doctor on our list." : null)],
            'source' => ['required', 'string', 'max:500'],
        ];
    }

    public function list(RuleSet $set, ListQuery $query): Paginated
    {
        $page = $query
            ->filters(['q' => function (Builder $topics, string $words): void {
                $like = '%'.addcslashes($words, '%_\\').'%';
                $topics->where('code', 'ilike', $like)->orWhere('title_en', 'ilike', $like)->orWhere('title_bn', 'ilike', $like);
            }])
            ->sorts()
            ->defaultSort('sort')
            ->pages(HelperTopic::query()->where('rule_set_id', $set->id));
        $specialities = $this->specialities();

        return $page->through(fn (HelperTopic $topic): array => self::row((object) $topic->getAttributes(), $specialities));
    }

    public function rows(RuleSet $set): array
    {
        $specialities = $this->specialities();

        return array_map(static fn (stdClass $raw): array => self::row($raw, $specialities), $this->table->rawRows($set));
    }

    public function write(RuleSet $draft, ?string $entryId, array $data): string
    {
        $this->table->lockDraft($draft);
        if ($this->table->taken($draft, $entryId, fn (QueryBuilder $topics) => $topics->where('code', $data['code'] ?? null))) {
            throw ValidationException::withMessages(['code' => 'This draft already has a topic with this code.']);
        }
        $values = self::values($data, $this->specialities());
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
        $specialities = $this->specialities();

        return $this->table->replace($draft, array_map(static fn (array $entry): array => self::values($entry, $specialities), $entries));
    }

    public function copy(RuleSet $from, RuleSet $to): void
    {
        $this->table->copy($from, $to);
    }

    public function naturalKey(array $entry): string
    {
        return is_string($entry['code'] ?? null) ? trim($entry['code']) : '';
    }

    public function validateForPublish(RuleSet $set): array
    {
        return $this->table->problems($this, $this->rows($set));
    }

    /** @return array<string, string> id => address word */
    private function specialities(): array
    {
        return DB::table('specialities')->pluck('slug', 'id')->all();
    }

    /** Text split on "|", or a list; empty ones dropped. Anything else stays as given, so rules() names it. */
    private static function phrases(mixed $value): mixed
    {
        $parts = is_string($value) ? explode('|', $value) : ($value ?? []);
        if (! is_array($parts)) {
            return $value;
        }

        return array_values(array_filter(array_map(static fn (mixed $part): mixed => is_string($part) ? trim($part) : $part, $parts), static fn (mixed $part): bool => $part !== '' && $part !== null));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $specialities
     * @return array<string, mixed>
     */
    private static function values(array $data, array $specialities): array
    {
        $values = array_intersect_key($data, array_flip(['code', 'title_bn', 'title_en', 'body_bn', 'body_en', 'source']));
        foreach (self::PHRASES as $column) {
            $values[$column] = PgArray::literal(array_values(array_map(strval(...), $data[$column] ?? [])));
        }
        $id = array_search($data['speciality'] ?? null, $specialities, true);

        return [...$values, 'speciality_id' => $id === false ? null : $id];
    }

    /**
     * @param  array<string, string>  $specialities
     * @return array<string, mixed> the id and the cells of one stored topic
     */
    private static function row(stdClass $raw, array $specialities): array
    {
        $phrases = static fn (string $column): string => implode(' | ', PgArray::parse((string) $raw->{$column}));

        return [
            'id' => (string) $raw->id, 'code' => $raw->code, 'title_bn' => $raw->title_bn, 'title_en' => $raw->title_en, 'body_bn' => $raw->body_bn, 'body_en' => $raw->body_en,
            'phrases_bn' => $phrases('phrases_bn'), 'phrases_en' => $phrases('phrases_en'),
            'speciality' => $raw->speciality_id === null ? null : ($specialities[$raw->speciality_id] ?? null), 'source' => $raw->source,
        ];
    }
}
