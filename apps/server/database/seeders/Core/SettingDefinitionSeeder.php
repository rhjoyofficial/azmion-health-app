<?php

declare(strict_types=1);

namespace Database\Seeders\Core;

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Every setting definition of spec/08 section 2, read from the one catalogue file `database/data/settings-catalogue.php`
 * (plan-WP-05 decision 17; SettingCatalogueTest compares that file with the spec text). Upserts by key, so it can run
 * again: definitions follow the catalogue, values an admin saved (`settings`, `setting_changes`) are not touched, but for the keys
 * of LOWERED: there a saved value above the new largest one is brought down to it, as a change of its own with its reason.
 * Defaults are SAMPLES (spec/08 status).
 */
final class SettingDefinitionSeeder extends Seeder
{
    /** Their largest value became smaller after an office could have saved more. Global settings only. */
    private const array LOWERED = [
        'calls.token_minutes' => 'The largest value is 20 now: the call server forgets after 30 minutes who was taken out of a call.',
    ];

    public function run(): void
    {
        $rows = array_map(fn (array $row): array => [
            'key' => $row['key'],
            'group' => explode('.', $row['key'])[0],
            'type' => $row['type'],
            'default_value' => json_encode($row['default'], JSON_THROW_ON_ERROR),
            'min_value' => $row['min'] === null ? null : json_encode($row['min'], JSON_THROW_ON_ERROR),
            'max_value' => $row['max'] === null ? null : json_encode($row['max'], JSON_THROW_ON_ERROR),
            'allowed' => $row['allowed'] === null ? null : json_encode($row['allowed'], JSON_THROW_ON_ERROR),
            'scope_types' => '{'.implode(',', $row['scopes']).'}',
            'edit_permission' => $row['who'],
            'takes_effect' => $row['effect'],
            'is_sensitive' => $row['sensitive'],
            'needs_step_up' => $row['step_up'],
            'step_up_class' => $row['step_up_class'],
            'description_en' => $row['description'],
            'updated_at' => DB::raw('now()'),
        ], self::catalogue());

        DB::table('setting_definitions')->upsert(
            $rows,
            ['key'],
            ['group', 'type', 'default_value', 'min_value', 'max_value', 'allowed', 'scope_types', 'edit_permission',
                'takes_effect', 'is_sensitive', 'needs_step_up', 'step_up_class', 'description_en', 'updated_at'],
        );

        app(SettingsService::class)->forget(array_column($rows, 'key'));
        $this->bringDown(array_column(self::catalogue(), 'max', 'key'));
    }

    /**
     * What holds now and what is planned for later. The history keeps what was saved before.
     *
     * @param  array<string, int|null>  $largest
     */
    private function bringDown(array $largest): void
    {
        $settings = app(SettingsService::class)->asSystem();
        $now = CarbonImmutable::now();
        foreach (self::LOWERED as $key => $why) {
            $judged = [];
            foreach ($settings->valuesFrom($key, $now) as $saved) {
                // Two changes for one moment: the newer one counts and comes first.
                $moment = $saved['from']->format('Uu');
                if (! isset($judged[$moment]) && $saved['value'] > $largest[$key]) {
                    $settings->set($key, $largest[$key], SettingScope::global(), $why, $saved['from']->greaterThan($now) ? $saved['from'] : null);
                }
                $judged[$moment] = true;
            }
        }
    }

    /**
     * The catalogue rows (fields: see the header of the catalogue file).
     *
     * @return list<array{key: string, spec_row: string|null, type: string, default: mixed, min: int|null, max: int|null,
     *     allowed: mixed, scopes: list<string>, who: string, effect: string, sensitive: bool, step_up: bool, step_up_class: string, description: string, personal?: bool}>
     */
    public static function catalogue(): array
    {
        /** @var list<array{key: string, spec_row: string|null, type: string, default: mixed, min: int|null, max: int|null, allowed: mixed, scopes: list<string>, who: string, effect: string, sensitive: bool, step_up: bool, step_up_class: string, description: string, personal?: bool}> $rows */
        $rows = require database_path('data/settings-catalogue.php');

        return $rows;
    }
}
