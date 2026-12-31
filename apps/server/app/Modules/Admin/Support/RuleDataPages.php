<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Core\Http\PublicUrl;
use App\Core\RuleSets\Contracts\RuleEntries;
use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetStatus;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Contracts\AuditActorLabels;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The URLs and the shared props of the rule data pages (AD-25 to AD-27, AD-35; plan-WP-09 decisions 12 to 21 and 46).
 * Each kind has one literal URL word with dashes (/admin/rule-data/medicine-rules ...); the route says which kind it
 * serves, a version is found only under its own kind (404 otherwise), and every URL a page posts to is a prop.
 */
final class RuleDataPages
{
    /** kind => its URL word */
    public const array WORDS = [
        'medicine_rules' => 'medicine-rules',
        'danger_signs' => 'danger-signs',
        'critical_values' => 'critical-values',
        'helplines' => 'helplines',
        'hospitals' => 'hospitals',
        'helper_topics' => 'helper-topics',
        'medicine_explanations' => 'medicine-explanations',
    ];

    public function __construct(private readonly AuditActorLabels $labels) {}

    /** The kind a route serves (its `ruleKind` default). */
    public static function kind(mixed $value): RuleSetKind
    {
        return (is_string($value) ? RuleSetKind::tryFrom($value) : null) ?? throw new NotFoundHttpException('Not a rule data kind.');
    }

    /** The version $id of $kind; 404 for any other id, a version of another kind included. */
    public static function set(RuleSetKind $kind, string $id): RuleSet
    {
        $set = RuleSet::query()->whereKey(strtolower($id))->where('kind', $kind->value)->first();

        return $set ?? throw new NotFoundHttpException('No such version of this rule data.');
    }

    public static function listUrl(RuleSetKind $kind): string
    {
        return PublicUrl::to('/admin/rule-data/'.self::WORDS[$kind->value]);
    }

    public static function setUrl(RuleSet $set, string $tail = ''): string
    {
        return self::listUrl($set->kind).'/'.$set->id.($tail === '' ? '' : '/'.$tail);
    }

    /**
     * Version rows (types/admin-pages.d.ts RuleSetVersionRow), the author and publisher named in one call.
     *
     * @param  list<RuleSet>  $sets
     * @return list<array<string, mixed>>
     */
    public function versionRows(array $sets): array
    {
        $users = [];
        foreach ($sets as $set) {
            foreach ([$set->created_by, $set->published_by] as $id) {
                if (is_string($id)) {
                    $users[$id] = ['user_id' => $id, 'role' => null];
                }
            }
        }
        $names = $users === [] ? [] : array_combine(array_keys($users), $this->labels->labels(array_values($users)));
        $name = fn (?string $id): ?string => $id === null ? null : ($names[$id] ?? null) ?? substr(str_replace('-', '', $id), -8);

        return array_map(fn (RuleSet $set): array => [
            'id' => $set->id,
            'versionNo' => $set->version_no,
            'status' => $set->status->value,
            'title' => $set->title,
            'author' => (string) $name($set->created_by),
            'publisher' => $name($set->published_by),
            'publishedAt' => $set->published_at === null ? null : DhakaTime::toDhaka($set->published_at)->toIso8601String(),
            'sampleMode' => $set->sample_mode,
            'showUrl' => self::setUrl($set),
        ], $sets);
    }

    /**
     * The columns of the kind's table (RuleEntryColumn): key, label in both languages, type and allowed values.
     *
     * @return list<array{key: string, label: array{bn: string, en: string}, type: string, allowed: list<string>|null}>
     */
    public static function columns(RuleEntries $handler): array
    {
        $columns = [];
        foreach ($handler->columnTypes() as $key => $type) {
            $words = "admin_rules.column.{$handler->kind()->value}.{$key}";
            $columns[] = [
                'key' => $key,
                'label' => ['bn' => self::word($words, 'bn'), 'en' => self::word($words, 'en')],
                'type' => $type['type'],
                'allowed' => $type['allowed'],
            ];
        }

        return $columns;
    }

    /** Whether the version is a draft that a manager may change now. */
    public static function editable(RuleSet $set, bool $canManage): bool
    {
        return $canManage && $set->status === RuleSetStatus::Draft;
    }

    private static function word(string $key, string $locale): string
    {
        $text = __($key, [], $locale);

        return is_string($text) ? $text : $key;
    }
}
