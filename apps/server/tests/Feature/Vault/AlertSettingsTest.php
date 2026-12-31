<?php

declare(strict_types=1);

use App\Core\Notify\Sms\NoSmsGateway;
use App\Core\Notify\Sms\SmsGateway;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Vault\Settings\ValuesOpenNeedsSms;
use Carbon\CarbonImmutable;
use Tests\Support\FactorsFixtures;
use Tests\Support\VaultFixtures;

/* plan-WP-18 decision 48: the settings of the alerts that come with 18b, and the two rules between settings. */

beforeEach(function (): void {
    VaultFixtures::boot();
    $this->actingAs(User::factory()->create());
    FactorsFixtures::allowSettings();
    $this->settings = app(SettingsService::class);
    $this->save = fn (string $key, mixed $value) => $this->settings->set($key, $value, SettingScope::global(), 'test');
});

it('starts with the sample numbers of the plan and refuses one outside its range', function (string $key, int $default, int $min, int $max): void {
    expect($this->settings->int($key))->toBe($default)
        ->and(fn () => ($this->save)($key, $min - 1))->toThrow(InvalidSettingValue::class)
        ->and(fn () => ($this->save)($key, $max + 1))->toThrow(InvalidSettingValue::class);
})->with([
    'taken, and no outcome' => ['alerts.critical_outcome_minutes', 30, 5, 240],
    'values that join one alert' => ['alerts.critical_fold_minutes', 15, 1, 60],
    'after a false alarm' => ['alerts.false_alarm_cooling_minutes', 0, 0, 1440],
    'the age of an adult limit' => ['alerts.adult_limits_min_age_years', 12, 0, 18],
    'how old a value may be' => ['alerts.value_max_age_days', 7, 0, 3650],
]);

it('starts shut for typing, and with alerts for what people measure at home', function (): void {
    expect($this->settings->bool('vault.values_open'))->toBeFalse()
        ->and($this->settings->bool('alerts.wellness_values_alert'))->toBeTrue();
});

it('never lets a value join an alert for longer than a doctor has to take it', function (): void {
    expect(fn () => ($this->save)('alerts.critical_fold_minutes', 16))->toThrow(InvalidSettingValue::class, 'longer than the 15 minutes')
        ->and(fn () => ($this->save)('alerts.critical_ack_minutes', 14))->toThrow(InvalidSettingValue::class, 'join an alert for 15 minutes');

    ($this->save)('alerts.critical_fold_minutes', 10);
    ($this->save)('alerts.critical_ack_minutes', 10);
    expect($this->settings->int('alerts.critical_ack_minutes'))->toBe(10);
});

it('does not open the typing to real people while no SMS can be sent, and opens it in practice', function (): void {
    app()->instance(SmsGateway::class, new NoSmsGateway);
    $ask = fn (string $key, mixed $value): ?string => app(ValuesOpenNeedsSms::class)->problem($key, $value, SettingScope::global(), CarbonImmutable::now(), $this->settings);

    // Sample mode is on: practice.
    expect($ask('vault.values_open', true))->toBeNull();

    ($this->save)('vault.values_open', true);
    expect($ask('system.sample_mode', false))->toContain('no SMS can be sent');

    ($this->save)('vault.values_open', false);
    expect($ask('system.sample_mode', false))->toBeNull();
    app(SettingsService::class)->asSystem()->set('system.sample_mode', false, SettingScope::global(), 'test');
    expect($ask('vault.values_open', true))->toContain('no SMS can be sent')
        ->and($ask('vault.values_open', false))->toBeNull();
});
