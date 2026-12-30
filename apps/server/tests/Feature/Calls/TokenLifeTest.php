<?php

declare(strict_types=1);

use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Calls\Support\LiveKit\CallToken;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;

/*
 * plan-WP-16 decision 5: whoever is taken out of a call stays out. The call server remembers "taken out" for `token_revocation.ttl`; a
 * token that lived longer would open the door again. So the largest value of `calls.token_minutes`, the signer and the file of the call
 * server are held together here.
 */

/** The clocks of two machines may differ, and "taken out" is written a moment after the last token was made. */
const TOKEN_LIFE_MARGIN_SECONDS = 300;

/** @return array<string, mixed> */
function call16_serverFile(): array
{
    $file = base_path('../../infra/local/livekit/livekit.yaml');
    expect(is_file($file))->toBeTrue("{$file} is not there: compose.yaml mounts it for the tests");

    return Yaml::parseFile($file);
}

function call16_seconds(string $length): int
{
    expect(preg_match('/^(\d+)([smh])$/', $length, $found))->toBe(1);

    return (int) $found[1] * ['s' => 1, 'm' => 60, 'h' => 3600][$found[2]];
}

/** The row of the catalogue as it was before: what an office could save then. */
function call16_oldLimit(): void
{
    DB::table('setting_definitions')->where('key', 'calls.token_minutes')->update(['max_value' => '60']);
}

beforeEach(fn () => $this->seed(SettingDefinitionSeeder::class));

it('lets no token live as long as the call server remembers who was taken out', function (): void {
    $server = call16_serverFile()['token_revocation'];
    $largest = array_column(SettingDefinitionSeeder::catalogue(), 'max', 'key')['calls.token_minutes'];

    expect($server['enabled'])->toBeTrue()
        ->and($largest * 60 + TOKEN_LIFE_MARGIN_SECONDS)->toBeLessThan(call16_seconds($server['ttl']))
        ->and($largest)->toBe(CallToken::MAX_MINUTES);
});

it('opens no room for a token alone', function (): void {
    expect(call16_serverFile()['room']['auto_create'])->toBeFalse();
});

it('refuses a longer life in the settings', function (): void {
    $settings = app(SettingsService::class)->asSystem();

    expect(fn () => $settings->set('calls.token_minutes', 21, SettingScope::global(), 'Too long'))->toThrow(InvalidSettingValue::class);
    $settings->set('calls.token_minutes', 20, SettingScope::global(), 'The longest there is');
    expect($settings->int('calls.token_minutes'))->toBe(20);
});

it('brings a longer life down that was saved before, now and for later, and keeps the shorter one', function (): void {
    $settings = app(SettingsService::class)->asSystem();
    $later = CarbonImmutable::now()->addMonth()->startOfDay();
    call16_oldLimit();
    $settings->set('calls.token_minutes', 45, SettingScope::global(), 'Saved before');
    $settings->set('calls.token_minutes', 60, SettingScope::global(), 'Planned before', $later);

    $this->seed(SettingDefinitionSeeder::class);

    expect($settings->fresh('calls.token_minutes'))->toBe(20)
        ->and($settings->fresh('calls.token_minutes', at: $later->addDay()))->toBe(20)
        ->and(DB::table('setting_changes')->where('key', 'calls.token_minutes')->count())->toBe(4);

    $settings->set('calls.token_minutes', 5, SettingScope::global(), 'Shorter');
    $this->seed(SettingDefinitionSeeder::class);
    expect($settings->fresh('calls.token_minutes'))->toBe(5)
        ->and(DB::table('setting_changes')->where('key', 'calls.token_minutes')->count())->toBe(5);
});
