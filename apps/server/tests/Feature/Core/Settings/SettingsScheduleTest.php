<?php

declare(strict_types=1);

use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\Models\SettingChange;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;
use Tests\Support\SettingsFixtures;

/*
 * plan-WP-09 decisions 5 and 10: a value saved for later is served from its instant with no job (a TestClock walk
 * across the boundary); the editor lists every scheduled change of a key, all scopes, with what each level holds now;
 * brand and spec keys are never scheduled (Checks\NotScheduled: a scheduled colour would change the look with nobody
 * watching, and a later sample-mode switch-off would let a single-person publish slip in, RT-14).
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::boot();
    $this->target = SettingsFixtures::targets();
    $this->settings = app(SettingsService::class);
    $this->key = SettingsFixtures::KEY;
});

it('switches to a scheduled value exactly at its instant, microseconds included, with no job', function (): void {
    $this->settings->set($this->key, 10, SettingScope::global(), 'now');
    $this->settings->set($this->key, 20, SettingScope::global(), 'later', CarbonImmutable::parse('2027-01-20 08:30:00'));

    $walk = [];
    foreach (['2027-01-15 06:00:00', '2027-01-20 08:29:59.999999', '2027-01-20 08:30:00', '2027-01-21 00:00:00'] as $at) {
        $this->clock->set($at);
        $walk[$at] = [$this->settings->int($this->key), $this->settings->fresh($this->key)];
    }

    expect($walk)->toBe([
        '2027-01-15 06:00:00' => [10, 10],
        '2027-01-20 08:29:59.999999' => [10, 10],
        '2027-01-20 08:30:00' => [20, 20],
        '2027-01-21 00:00:00' => [20, 20],
    ]);
});

it('refuses to schedule a brand key and the spec key, and takes them now', function (string $key, mixed $value): void {
    expect(fn () => $this->settings->set($key, $value, SettingScope::global(), 'r', CarbonImmutable::parse('2027-01-16 00:00:00')))
        ->toThrow(InvalidSettingValue::class, "{$key} cannot be scheduled: it takes effect now only")
        ->and(SettingChange::query()->where('key', $key)->count())->toBe(0);

    $this->settings->set($key, $value, SettingScope::global(), 'now');
    expect($this->settings->get($key))->toBe($value);
})->with([
    'class brand' => ['brand.name_en', 'Dorodi Health'],
    'class spec' => ['system.sample_mode', true],
]);

it('refuses to schedule a clear of a brand-class key too', function (): void {
    SettingsFixtures::definition('test.brand_like', ['step_up_class' => 'brand', 'needs_step_up' => true, 'scope_types' => '{global,doctor}']);
    $doctor = SettingScope::doctor($this->target['doctor']);
    $this->settings->set('test.brand_like', 30, $doctor, 'override');

    expect(fn () => $this->settings->clear('test.brand_like', $doctor, 'r', CarbonImmutable::parse('2027-01-16 00:00:00')))
        ->toThrow(InvalidSettingValue::class, 'test.brand_like cannot be scheduled: it takes effect now only');

    $this->clock->advance('1 second');
    $this->settings->clear('test.brand_like', $doctor, 'now');
    expect($this->settings->int('test.brand_like', SettingScope::lookup(doctor: $this->target['doctor'])))->toBe(15);
});

it('lists every scheduled change of a key, all scopes, soonest first, without cancelled ones', function (): void {
    $doctor = SettingScope::doctor($this->target['doctor']);
    $area = SettingScope::area($this->target['area']);
    $this->settings->set($this->key, 40, $doctor, 'doctor now');
    $this->settings->set($this->key, 25, SettingScope::global(), 'global in March', CarbonImmutable::parse('2027-03-01 00:00:00'));
    $this->settings->clear($this->key, $doctor, 'doctor ends in Feb', CarbonImmutable::parse('2027-02-01 00:00:00'));
    $this->settings->set($this->key, 35, $area, 'area in April', CarbonImmutable::parse('2027-04-01 00:00:00'));
    $april = SettingChange::query()->where('scope_type', 'area')->sole();
    $this->clock->advance('1 second');
    $this->settings->cancel($april->id, 'not the area');

    $scheduled = array_map(fn (array $row): array => [
        $row['scope_type'], $row['scope_id'], $row['action'], $row['value'], $row['effective_from']->toIso8601ZuluString(),
    ], $this->settings->scheduled($this->key));

    expect($scheduled)->toBe([
        ['doctor', $this->target['doctor'], 'clear', null, '2027-02-01T00:00:00Z'],
        ['global', null, 'set', 25, '2027-03-01T00:00:00Z'],
    ])
        ->and($this->settings->scheduled($this->key)[0]['changed_by'])->toBe((string) auth()->id());
});

it('shows each level of a key as it stands now: global first, its value, whether it was cleared, its version', function (): void {
    $doctor = SettingScope::doctor($this->target['doctor']);
    $role = SettingScope::role($this->target['role']);
    $area = SettingScope::area($this->target['area']);
    $this->settings->set($this->key, 40, $doctor, 'doctor');
    $this->settings->set($this->key, 30, $role, 'role');
    $this->settings->set($this->key, 35, $area, 'area later', CarbonImmutable::parse('2027-02-01 00:00:00'));
    $this->clock->advance('1 second');
    $this->settings->clear($this->key, $role, 'remove');

    $levels = array_map(fn (array $level): array => [
        $level['scope_type'], $level['scope_id'], $level['value'], $level['is_cleared'], $level['version'], $level['standing'],
    ], $this->settings->levels($this->key));

    expect($levels[0])->toBe(['global', null, 15, false, 0, false])
        ->and(array_slice($levels, 1))->toEqualCanonicalizing([
            ['area', $this->target['area'], null, true, 1, true],
            ['doctor', $this->target['doctor'], 40, false, 1, true],
            ['role', $this->target['role'], null, true, 2, false],
        ]);
});
