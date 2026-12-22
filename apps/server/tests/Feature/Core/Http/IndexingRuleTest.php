<?php

declare(strict_types=1);

use App\Core\Http\IndexingRule;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Models\User;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\FactorsFixtures;

/*
 * The indexing rule of the shared base of WP-10 and WP-11 (plan-WP-10 "Shared base" item 5, decision 12): search
 * engines stay out until two things are true. A build may be indexed only when system.sample_mode is false AND
 * site.indexing_enabled is true. The rule lives in one class, App\Core\Http\IndexingRule, so the page head, the
 * robots file, the sitemap and the X-Robots-Tag header can never disagree.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);
    $this->actingAs(User::factory()->create());
    FactorsFixtures::allowSettings();
});

/** Saves the two settings the rule reads (a fresh database has no sample doctor and no rule set, so "off" is accepted). */
function indexingRuleCell(bool $sampleMode, bool $indexing): IndexingRule
{
    $settings = app(SettingsService::class);
    // The defaults are sample mode on and indexing off: only a value that differs is saved.
    if (! $sampleMode) {
        $settings->set('system.sample_mode', false, SettingScope::global(), 'Going live in the test');
    }
    if ($indexing) {
        $settings->set('site.indexing_enabled', true, SettingScope::global(), 'The owner opens the site to search engines');
    }
    app()->forgetScopedInstances();

    return app(IndexingRule::class);
}

it('lets a build be indexed only with sample mode off and indexing on (the four cells)', function (bool $sampleMode, bool $indexing, bool $allowed): void {
    expect(indexingRuleCell($sampleMode, $indexing)->allowed())->toBe($allowed);
})->with([
    'sample mode on, indexing off (the defaults)' => [true, false, false],
    'sample mode on, indexing on' => [true, true, false],
    'sample mode off, indexing off' => [false, false, false],
    'sample mode off, indexing on' => [false, true, true],
]);

it('follows the settings as they change, with no copy of its own', function (): void {
    $rule = indexingRuleCell(sampleMode: false, indexing: true);
    expect($rule->allowed())->toBeTrue();

    // The cell above forgot the scoped instances, the fixture's step-up gate among them.
    FactorsFixtures::allowSettings();
    app(SettingsService::class)->set('site.indexing_enabled', false, SettingScope::global(), 'Closed again');
    app()->forgetScopedInstances();

    expect(app(IndexingRule::class)->allowed())->toBeFalse();
});

it('says no while the setting is not defined (a database that was never seeded stays closed)', function (): void {
    DB::table('setting_definitions')->where('key', 'site.indexing_enabled')->delete();
    app(SettingsService::class)->forget(['site.indexing_enabled']);
    app(SettingsService::class)->set('system.sample_mode', false, SettingScope::global(), 'Going live in the test');
    app()->forgetScopedInstances();

    expect(app(IndexingRule::class)->allowed())->toBeFalse();
});

it('defines site.indexing_enabled as the shared base says: off by default, changed with a fresh step-up, class role', function (): void {
    $row = collect(SettingDefinitionSeeder::catalogue())->firstWhere('key', 'site.indexing_enabled');

    expect($row)->not->toBeNull()
        ->and($row)->toMatchArray([
            'spec_row' => null, 'type' => 'bool', 'default' => false, 'min' => null, 'max' => null, 'allowed' => null,
            'scopes' => ['global'], 'who' => 'settings.edit', 'effect' => 'now',
            'sensitive' => false, 'step_up' => true, 'step_up_class' => 'role',
        ])
        ->and(DB::table('setting_definitions')->where('key', 'site.indexing_enabled')->value('default_value'))->toBe('false')
        ->and(app(SettingsService::class)->bool('site.indexing_enabled'))->toBeFalse();
});

it('opens a scheduled switch only at its time', function (): void {
    // Class role may be scheduled (class brand may not): the step-up is asked when the change is saved.
    $rule = indexingRuleCell(sampleMode: false, indexing: false);
    FactorsFixtures::allowSettings();
    $later = app(Clock::class)->now()->addDay();
    app(SettingsService::class)->set('site.indexing_enabled', true, SettingScope::global(), 'Open tomorrow', $later);

    expect($rule->allowed())->toBeFalse();
    $this->clock->advance('25 hours');
    expect($rule->allowed())->toBeTrue();
});

it('has a label and a description for the setting and a name for its group, in English and in Bangla', function (string $locale): void {
    /** @var array<string, string> $words */
    $words = json_decode((string) file_get_contents(lang_path("json/settings_catalogue/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
    $texts = [
        $words['settings_catalogue.site.indexing_enabled.label'] ?? '',
        $words['settings_catalogue.site.indexing_enabled.description'] ?? '',
        $words['settings_catalogue.group.site'] ?? '',
    ];

    expect(array_filter($texts, fn (string $text): bool => trim($text) === ''))->toBe([]);
    if ($locale === 'bn') {
        expect(array_filter($texts, fn (string $text): bool => preg_match('/\p{Bengali}/u', $text) !== 1))->toBe([])
            ->and(array_filter($texts, fn (string $text): bool => preg_match('/[০-৯]/u', $text) === 1))->toBe([]);
    }
})->with(['en', 'bn']);
