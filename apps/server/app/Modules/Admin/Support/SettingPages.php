<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Core\Http\PublicUrl;
use App\Core\Ids\SystemActor;
use App\Core\Settings\Models\SettingChange;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\ScopeTargetDirectory;
use App\Core\Settings\ScopeType;
use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Core\Ui\ShortAuditActorLabels;
use App\Core\Ui\Words;
use App\Modules\Admin\Policies\SettingDefinitionPolicy;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * The props of the three settings pages (AD-32 list, AD-33 editor, history; resources/js/types/admin-pages.d.ts),
 * built for the keys the user holds (SettingDefinitionPolicy::heldKeys(), asked once per page). Every URL a page
 * posts to is made here. Names of scope targets and of the people who changed a value are loaded once per page,
 * one query per scope type and per account kind (no N+1).
 */
final class SettingPages
{
    /** Brand keys are edited on AD-38 only (decision 10): the list links there and the editor writes nothing. */
    public const string BRAND_PAGE = '/admin/brand';

    public function __construct(
        private readonly SettingsService $settings,
        private readonly ScopeTargetDirectory $targets,
        private readonly AuditActorLabels $actors,
    ) {}

    /**
     * May this user write this key through the settings editor? The policy's edit right, never on a brand key.
     *
     * @param  list<string>  $held
     */
    public static function writable(array $held, SettingDefinition $definition): bool
    {
        return SettingDefinitionPolicy::edits($held, $definition) && $definition->step_up_class !== 'brand';
    }

    /**
     * The address of a page of this server, from the configured public address (APP_URL), never from the request:
     * tests/Architecture/OutboundLinksTest keeps the URL generator out of app/.
     */
    public static function address(string $path): string
    {
        return PublicUrl::to($path);
    }

    public static function showUrl(SettingDefinition $definition): string
    {
        return self::address('/admin/settings/'.$definition->key);
    }

    /**
     * One row of AD-32.
     *
     * @param  list<string>  $held
     * @param  array{global: mixed, overrides: int, next_scheduled_at: CarbonInterface|null}  $summary
     * @return array<string, mixed>
     */
    public function listRow(array $held, SettingDefinition $definition, array $summary): array
    {
        $value = SettingDefinitionPolicy::seesValue($held, $definition);
        $history = SettingDefinitionPolicy::seesHistory($held, $definition);
        $next = $summary['next_scheduled_at'];
        $url = match (true) {
            $definition->step_up_class === 'brand' => self::address(self::BRAND_PAGE),
            ! $value && $history => self::showUrl($definition).'/history',
            default => self::showUrl($definition),
        };

        return [
            'key' => $definition->key,
            'group' => $definition->group,
            'label' => self::words($definition->key, 'label'),
            'type' => $definition->type->value,
            'value' => $value ? $summary['global'] : null,
            'canSeeValue' => $value,
            'canEdit' => SettingDefinitionPolicy::edits($held, $definition),
            'canSeeHistory' => $history,
            'sensitive' => $definition->is_sensitive,
            'stepUpClass' => $definition->step_up_class,
            'overrideCount' => $summary['overrides'],
            'nextScheduledAt' => $value && $next !== null ? self::iso($next) : null,
            'showUrl' => $url,
        ];
    }

    /**
     * @param  list<string>  $groups
     * @return list<array{key: string, label: array{en: string, bn: string}}>
     */
    public function groups(array $groups): array
    {
        return array_map(fn (string $group): array => [
            'key' => $group,
            'label' => ['en' => self::word("settings_catalogue.group.{$group}", 'en'), 'bn' => self::word("settings_catalogue.group.{$group}", 'bn')],
        ], $groups);
    }

    /**
     * The props of AD-33.
     *
     * @param  list<string>  $held
     * @return array<string, mixed>
     */
    public function show(array $held, SettingDefinition $definition, ?string $use): array
    {
        $key = $definition->key;
        $base = self::showUrl($definition);
        $canEdit = self::writable($held, $definition);
        $canSeeHistory = SettingDefinitionPolicy::seesHistory($held, $definition);
        $levels = $this->settings->levels($key);
        $scheduled = $this->settings->scheduled($key);
        $names = $this->targetNames([...$levels, ...$scheduled]);
        $people = $this->people(array_column($scheduled, 'changed_by'));

        $level = fn (array $row): array => [
            'scope' => $row['scope_type'],
            'scopeId' => $row['scope_id'],
            'scopeLabel' => $row['scope_id'] === null ? null : ($names[$row['scope_type']][$row['scope_id']] ?? null),
            'value' => $row['value'],
            'isCleared' => $row['is_cleared'],
            'expectedVersion' => $row['version'],
            'clearUrl' => $canEdit && $row['scope_id'] !== null && $row['standing'] ? "{$base}/overrides/{$row['scope_type']}/{$row['scope_id']}" : null,
        ];

        $props = [
            'definition' => $this->definition($definition),
            'canEdit' => $canEdit,
            'canSeeHistory' => $canSeeHistory,
            'global' => $level($levels[0]),
            'overrides' => array_map($level, array_slice($levels, 1)),
            'scheduled' => array_map(fn (array $change): array => [
                'changeId' => $change['id'],
                'scope' => $change['scope_type'],
                'scopeId' => $change['scope_id'],
                'scopeLabel' => $change['scope_id'] === null ? null : ($names[$change['scope_type']][$change['scope_id']] ?? null),
                'action' => $change['action'],
                'value' => $change['value'],
                'effectiveFrom' => self::iso($change['effective_from']),
                'changedBy' => $people[strtolower($change['changed_by'])] ?? $change['changed_by'],
                'cancelUrl' => $canEdit ? "{$base}/scheduled/{$change['id']}/cancel" : null,
            ], $scheduled),
            'write' => ['stepUp' => $definition->needs_step_up],
            'actions' => [
                'preview' => $canEdit ? "{$base}/preview" : null,
                'save' => $canEdit ? $base : null,
                'history' => $canSeeHistory ? "{$base}/history" : null,
                'scopeTargets' => $this->scopeTargetUrls($definition),
                'back' => self::address('/admin/settings'),
            ],
        ];

        // "Use this value again" (decision 11): a set of this key, for someone who may write it.
        if ($canEdit && $use !== null && Str::isUuid($use)) {
            $change = SettingChange::query()->whereKey(strtolower($use))->where('key', $key)->where('action', 'set')->first(['id', 'new_value']);
            if ($change !== null) {
                $props['prefill'] = $change->new_value;
            }
        }

        return $props;
    }

    /**
     * The rows of one history page, newest first (decision 11).
     *
     * @param  list<string>  $held
     * @param  list<SettingChange>  $changes
     * @return list<array<string, mixed>>
     */
    public function historyRows(array $held, SettingDefinition $definition, array $changes): array
    {
        $canEdit = self::writable($held, $definition);
        $ids = array_map(fn (SettingChange $change): string => $change->id, $changes);
        $cancels = [];
        if ($ids !== []) {
            foreach (SettingChange::query()->whereIn('cancels_change_id', $ids)->get(['cancels_change_id', 'changed_by', 'changed_at']) as $cancel) {
                $cancels[(string) $cancel->cancels_change_id] = $cancel;
            }
        }
        $names = $this->targetNames(array_map(fn (SettingChange $change): array => ['scope_type' => $change->scope_type, 'scope_id' => $change->scope_id], $changes));
        $people = $this->people([
            ...array_map(fn (SettingChange $change): string => $change->changed_by, $changes),
            ...array_map(fn (SettingChange $cancel): string => $cancel->changed_by, array_values($cancels)),
        ]);
        $person = fn (string $id): string => $people[strtolower($id)] ?? $id;

        return array_map(function (SettingChange $change) use ($cancels, $names, $person, $canEdit, $definition): array {
            $cancel = $cancels[$change->id] ?? null;

            return [
                'id' => $change->id,
                'action' => $change->action,
                'scope' => $change->scope_type,
                'scopeLabel' => $change->scope_id === null ? null : ($names[$change->scope_type][$change->scope_id] ?? null),
                'oldValue' => $change->old_value,
                'newValue' => $change->new_value,
                'reason' => (string) $change->reason,
                'changedBy' => $person($change->changed_by),
                'changedAt' => self::iso($change->changed_at),
                'effectiveFrom' => self::iso($change->effective_from),
                'cancelled' => $cancel === null ? null : ['by' => $person($cancel->changed_by), 'at' => self::iso($cancel->changed_at)],
                'useAgainUrl' => $canEdit && $change->action === 'set' ? self::showUrl($definition).'?use='.$change->id : null,
            ];
        }, $changes);
    }

    /** @return array{key: string, label: array{en: string, bn: string}, type: string} */
    public function historyDefinition(SettingDefinition $definition): array
    {
        return ['key' => $definition->key, 'label' => self::words($definition->key, 'label'), 'type' => $definition->type->value];
    }

    /** @return array<string, mixed> */
    private function definition(SettingDefinition $definition): array
    {
        return [
            'key' => $definition->key,
            'label' => self::words($definition->key, 'label'),
            'description' => self::words($definition->key, 'description'),
            'type' => $definition->type->value,
            'min' => $definition->min_value,
            'max' => $definition->max_value,
            'allowed' => $definition->allowed,
            'scopes' => $definition->scopeTypes(),
            'effect' => $definition->takes_effect,
            'sensitive' => $definition->is_sensitive,
            'needsStepUp' => $definition->needs_step_up,
            'stepUpClass' => $definition->step_up_class,
            'default' => $definition->default_value,
        ];
    }

    /** @return array<string, string> scope type => picker URL, for each scope of the key but global */
    private function scopeTargetUrls(SettingDefinition $definition): array
    {
        $urls = [];
        foreach ($definition->scopeTypes() as $scope) {
            if ($scope !== ScopeType::Global->value) {
                $urls[$scope] = self::address('/admin/settings/scope-targets/'.$scope);
            }
        }

        return $urls;
    }

    /**
     * The names of the scope targets these rows name: one labels() call per scope type.
     *
     * @param  list<array{scope_type: string, scope_id: string|null}>  $rows
     * @return array<string, array<string, string>> scope type => id => name
     */
    private function targetNames(array $rows): array
    {
        $byType = [];
        foreach ($rows as $row) {
            if ($row['scope_id'] !== null) {
                $byType[$row['scope_type']][strtolower($row['scope_id'])] = true;
            }
        }
        $names = [];
        foreach ($byType as $type => $ids) {
            $scope = ScopeType::tryFrom($type);
            $names[$type] = $scope === null ? [] : $this->targets->labels($scope, array_keys($ids));
        }

        return $names;
    }

    /**
     * The people who changed something, by user id: the system actor by its word, anyone else by the shared
     * display-name contract (one query per account kind), the short id when nobody names them.
     *
     * @param  list<string>  $userIds
     * @return array<string, string> lower-case user id => label
     */
    private function people(array $userIds): array
    {
        $ids = array_values(array_unique(array_map(strtolower(...), $userIds)));
        $people = [];
        $others = [];
        foreach ($ids as $id) {
            if ($id === SystemActor::ID) {
                $people[$id] = Words::get('admin_settings.system_actor');
            } else {
                $others[] = $id;
            }
        }
        if ($others !== []) {
            $labels = $this->actors->labels(array_map(fn (string $id): array => ['user_id' => $id, 'role' => null], $others));
            foreach ($others as $i => $id) {
                $people[$id] = $labels[$i] ?? ShortAuditActorLabels::short($id);
            }
        }

        return $people;
    }

    /** @return array{en: string, bn: string} */
    private static function words(string $key, string $part): array
    {
        return ['en' => self::word("settings_catalogue.{$key}.{$part}", 'en'), 'bn' => self::word("settings_catalogue.{$key}.{$part}", 'bn')];
    }

    private static function word(string $key, string $locale): string
    {
        $text = __($key, [], $locale);

        return is_string($text) ? $text : $key;
    }

    private static function iso(CarbonInterface $moment): string
    {
        return DhakaTime::toDhaka($moment)->toIso8601String();
    }

    /** A refusal of the settings service with the settings named as the page names them, in its language, and not by their keys. */
    public static function named(string $problem): string
    {
        return (string) preg_replace_callback('/\b[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)+\b/', function (array $key): string {
            $label = "settings_catalogue.{$key[0]}.label";
            $name = Words::get($label);

            return $name === $label ? $key[0] : "“{$name}”";
        }, $problem);
    }
}
