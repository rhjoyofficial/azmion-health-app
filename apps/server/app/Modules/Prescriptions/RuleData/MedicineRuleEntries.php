<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\RuleData;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\RuleSets\Contracts\RuleEntries;
use App\Core\RuleSets\EntryCheck;
use App\Core\RuleSets\EntryTable;
use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\Time\Clock;
use App\Modules\Prescriptions\Models\MedicineRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * The medicine rules of a version (plan-WP-09 decisions 18 and 19, spec/08 3.4): a rule names a generic of the active
 * medicine list (trimmed and stored in lower case, the form the prescription checker matches) or one medicine, a list
 * tag, a condition from the closed list with typed values, an outcome and, unless it allows, an English reason. A
 * blocked medicine always refuses. Rules have no order of their own (the table has no sort column).
 */
final class MedicineRuleEntries implements RuleEntries
{
    public const array LIST_TAGS = ['O', 'A', 'B1', 'B2', 'blocked'];

    public const array OUTCOMES = ['allow', 'warn', 'refuse'];

    public const array LABELS = ['first', 'follow_up', 'report_follow_up'];

    private const array COLUMNS = ['generic_name', 'medicine_id', 'list_tag', 'applies_when', 'on_violation', 'reason_en', 'reason_bn', 'note'];

    private const int JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    private readonly EntryTable $table;

    public function __construct(Clock $clock)
    {
        $this->table = new EntryTable(RuleSetKind::MedicineRules, 'medicine_rules', false, ['match_type', ...self::COLUMNS], $clock);
    }

    public function kind(): RuleSetKind
    {
        return RuleSetKind::MedicineRules;
    }

    public function columns(): array
    {
        return self::COLUMNS;
    }

    public function columnTypes(): array
    {
        return [
            'generic_name' => ['type' => 'text', 'allowed' => null],
            'medicine_id' => ['type' => 'text', 'allowed' => null],
            'list_tag' => ['type' => 'enum', 'allowed' => self::LIST_TAGS],
            'applies_when' => ['type' => 'text', 'allowed' => null],
            'on_violation' => ['type' => 'enum', 'allowed' => self::OUTCOMES],
            'reason_en' => ['type' => 'text', 'allowed' => null],
            'reason_bn' => ['type' => 'text', 'allowed' => null],
            'note' => ['type' => 'text', 'allowed' => null],
        ];
    }

    public function ordered(): bool
    {
        return false;
    }

    public function prepare(array $cells): array
    {
        $values = EntryTable::trimmed($cells, self::COLUMNS);
        if (is_string($values['generic_name'])) {
            $values['generic_name'] = mb_strtolower($values['generic_name']);
        }
        if (is_string($values['medicine_id'])) {
            $values['medicine_id'] = strtolower($values['medicine_id']);
        }
        $values['applies_when'] = self::condition($values['applies_when']);

        return $values;
    }

    public function rules(): array
    {
        // The active generics, read once for every entry these rules check (an import checks up to 5,000).
        $generics = null;
        $onList = function (string $generic) use (&$generics): bool {
            $generics ??= array_flip(DB::table('medicines')->where('is_active', true)
                ->selectRaw('DISTINCT lower(trim(generic_name)) AS generic')->pluck('generic')
                ->map(fn (mixed $name): string => (string) $name)->all());

            return isset($generics[$generic]);
        };

        return [
            'generic_name' => [
                new EntryCheck(fn (mixed $value, array $entry): ?string => $value === null && ($entry['medicine_id'] ?? null) === null
                    ? 'Name a generic of the medicine list or one medicine.' : null),
                'nullable', 'string', 'max:200',
                new EntryCheck(fn (mixed $value): ?string => is_string($value) && ! $onList($value)
                    ? "\"{$value}\" is not a generic of the active medicine list." : null),
            ],
            'medicine_id' => [
                'nullable', 'string',
                new EntryCheck(fn (mixed $value, array $entry): ?string => $value !== null && ($entry['generic_name'] ?? null) !== null
                    ? 'Name a generic or one medicine, not both.' : null),
                new EntryCheck(fn (mixed $value): ?string => is_string($value) && ! (Str::isUuid($value) && DB::table('medicines')->where('id', $value)->exists())
                    ? 'This medicine is not on the medicine list.' : null),
            ],
            'list_tag' => ['required', Rule::in(self::LIST_TAGS)],
            'applies_when' => [new EntryCheck(fn (mixed $value): ?string => is_array($value)
                ? self::conditionProblem($value)
                : 'Write the condition as a JSON object, for example {"label_not":"follow_up"}, or leave it empty.')],
            'on_violation' => [
                'required', Rule::in(self::OUTCOMES),
                new EntryCheck(fn (mixed $value, array $entry): ?string => ($entry['list_tag'] ?? null) === 'blocked' && $value !== 'refuse'
                    ? 'A blocked medicine always refuses.' : null),
            ],
            'reason_en' => [
                new EntryCheck(fn (mixed $value, array $entry): ?string => $value === null && in_array($entry['on_violation'] ?? null, ['warn', 'refuse'], true)
                    ? 'An English reason is needed unless the rule allows.' : null),
                'nullable', 'string', 'max:500',
            ],
            'reason_bn' => ['nullable', 'string', 'max:500'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function list(RuleSet $set, ListQuery $query): Paginated
    {
        $page = $query
            ->filters(['q' => function (Builder $rules, string $words): void {
                $like = '%'.addcslashes($words, '%_\\').'%';
                $rules->where('generic_name', 'ilike', $like)->orWhere('reason_en', 'ilike', $like)->orWhere('note', 'ilike', $like);
            }])
            ->sorts()
            ->defaultSort('id')
            ->pages(MedicineRule::query()->where('rule_set_id', $set->id));

        return $page->through(fn (MedicineRule $rule): array => $this->row((object) $rule->getAttributes()));
    }

    public function rows(RuleSet $set): array
    {
        return array_map($this->row(...), $this->table->rawRows($set));
    }

    public function write(RuleSet $draft, ?string $entryId, array $data): string
    {
        $this->table->lockDraft($draft);
        $generic = is_string($data['generic_name'] ?? null) ? $data['generic_name'] : null;
        $taken = $this->table->taken($draft, $entryId, function (QueryBuilder $rules) use ($generic, $data): void {
            $generic !== null ? $rules->where('generic_name', $generic) : $rules->where('medicine_id', $data['medicine_id'] ?? null);
            $rules->where('list_tag', $data['list_tag'] ?? null);
        });
        if ($taken) {
            throw ValidationException::withMessages([
                $generic !== null ? 'generic_name' : 'medicine_id' => 'This draft already has a rule for this medicine with this list tag.',
            ]);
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
        $generic = $entry['generic_name'] ?? null;
        $target = is_string($generic) && trim($generic) !== ''
            ? 'generic:'.mb_strtolower(trim($generic))
            : 'medicine:'.strtolower(trim(is_string($entry['medicine_id'] ?? null) ? $entry['medicine_id'] : ''));
        $tag = $entry['list_tag'] ?? null;

        return $target.'|'.(is_string($tag) ? trim($tag) : '');
    }

    public function validateForPublish(RuleSet $set): array
    {
        return $this->table->problems($this, $this->rows($set));
    }

    /**
     * A condition as prepare() leaves it: an array for a JSON object (or a form's object), the text as given for
     * anything else, so rules() names it. Empty means no condition.
     */
    private static function condition(mixed $value): mixed
    {
        if ($value === null) {
            return [];
        }
        if (! is_string($value)) {
            return $value;
        }
        $decoded = json_decode($value);

        return $decoded instanceof stdClass ? (array) json_decode($value, true) : $value;
    }

    /**
     * The closed list of conditions (spec/08 3.4) with the type of each value; null when every key passes.
     *
     * @param  array<array-key, mixed>  $when
     */
    private static function conditionProblem(array $when): ?string
    {
        foreach ($when as $key => $value) {
            $problem = match ($key) {
                'mode' => in_array($value, ['video', 'audio'], true) ? null : 'mode is video or audio',
                'video_seconds_below' => $value === 'setting' || (is_int($value) && $value >= 1) ? null : 'video_seconds_below is a whole number of seconds or "setting"',
                'label', 'label_not' => in_array($value, self::LABELS, true) ? null : "{$key} is first, follow_up or report_follow_up",
                'requires_prior_rx_days', 'max_days' => is_int($value) && $value >= 1 ? null : "{$key} is a whole number of days, at least 1",
                'age_below', 'age_at_least' => is_int($value) && $value >= 0 && $value <= 130 ? null : "{$key} is a whole number of years",
                'pregnancy' => is_bool($value) ? null : 'pregnancy is true or false',
                default => "\"{$key}\" is not on the list (mode, video_seconds_below, label, label_not, requires_prior_rx_days, age_below, age_at_least, pregnancy, max_days)",
            };
            if ($problem !== null) {
                return "The condition is refused: {$problem}.";
            }
        }

        return null;
    }

    /**
     * The column values of one prepared entry.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function values(array $data): array
    {
        $when = is_array($data['applies_when'] ?? null) ? $data['applies_when'] : [];

        return [
            'match_type' => ($data['generic_name'] ?? null) !== null ? 'generic' : 'medicine',
            'generic_name' => $data['generic_name'] ?? null,
            'medicine_id' => $data['medicine_id'] ?? null,
            'list_tag' => $data['list_tag'],
            'applies_when' => json_encode((object) $when, self::JSON),
            'on_violation' => $data['on_violation'],
            'reason_en' => $data['reason_en'] ?? null,
            'reason_bn' => $data['reason_bn'] ?? null,
            'note' => $data['note'] ?? null,
        ];
    }

    /** @return array<string, mixed> the id and the cells of one stored rule */
    private function row(stdClass $raw): array
    {
        $when = json_decode(is_string($raw->applies_when) ? $raw->applies_when : '{}');

        return [
            'id' => (string) $raw->id,
            'generic_name' => $raw->generic_name,
            'medicine_id' => $raw->medicine_id,
            'list_tag' => $raw->list_tag,
            'applies_when' => json_encode($when, self::JSON),
            'on_violation' => $raw->on_violation,
            'reason_en' => $raw->reason_en,
            'reason_bn' => $raw->reason_bn,
            'note' => $raw->note,
        ];
    }
}
