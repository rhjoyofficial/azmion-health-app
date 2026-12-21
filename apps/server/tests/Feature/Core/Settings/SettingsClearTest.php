<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\Models\Setting;
use App\Core\Settings\Models\SettingChange;
use App\Core\Settings\SettingChanged;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Settings\StepUpRequired;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\FactorsFixtures;
use Tests\Support\SettingsFixtures;

/*
 * plan-WP-09 decision 3: an override can be removed. clear() writes a `clear` change (new_value JSON null) under the
 * same lock, permission, step-up, audit and SettingChanged as set(); a level whose newest change in force is a clear
 * holds no value, so the reader falls back to the parent level. valuesFrom() follows the same rule. A clear is never
 * on global, and is refused when the level holds no standing set (in force or scheduled).
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::boot();
    $this->target = SettingsFixtures::targets();
    $this->settings = app(SettingsService::class);
    $this->key = SettingsFixtures::KEY;
});

it('removes a doctor override, so the doctor gets the parent value again', function (): void {
    $doctor = SettingScope::doctor($this->target['doctor']);
    $lookup = SettingScope::lookup(doctor: $this->target['doctor'], speciality: $this->target['speciality']);
    $this->settings->set($this->key, 20, SettingScope::global(), 'base');
    $this->settings->set($this->key, 30, SettingScope::speciality($this->target['speciality']), 'speciality');
    $this->settings->set($this->key, 40, $doctor, 'doctor');
    expect($this->settings->int($this->key, $lookup))->toBe(40);

    $this->clock->advance('1 second');
    $this->settings->clear($this->key, $doctor, 'Wrong override');

    expect($this->settings->int($this->key, $lookup))->toBe(30)
        ->and($this->settings->fresh($this->key, $lookup))->toBe(30)
        ->and($this->settings->int($this->key, SettingScope::lookup(doctor: $this->target['doctor'])))->toBe(20);

    $change = SettingChange::query()->where('scope_type', 'doctor')->orderByDesc('version')->firstOrFail();
    $row = Setting::query()->where('scope_type', 'doctor')->sole();
    expect($change->getAttribute('action'))->toBe('clear')
        ->and(DB::table('setting_changes')->where('id', $change->id)->value('new_value'))->toBe('null')
        ->and($change->old_value)->toBe(40)
        ->and($change->version)->toBe(2)
        ->and($change->reason)->toBe('Wrong override')
        ->and($row->getAttribute('is_cleared'))->toBeTrue()
        // The mirror keeps the last value it held (the column is NOT NULL; readers never use it).
        ->and($row->value)->toBe(40)
        ->and($row->version)->toBe(2);

    $audit = DB::table('audit_logs')->where('action', 'setting.cleared')->sole();
    expect($audit->subject_id)->toBe($row->id)
        ->and($audit->reason)->toBe('Wrong override')
        ->and(json_decode((string) $audit->before, true))->toBe(['value' => 40]);
});

it('clears a bp and a money_taka override, which the WP-02 money check refused', function (): void {
    $speciality = SettingScope::speciality($this->target['speciality']);
    $this->settings->set('payments.platform_fee_bp', 2500, $speciality, 'Higher fee for this speciality');
    $this->settings->set('doctor_chat.fee_taka', 300, $speciality, 'Dearer chat here');
    $this->clock->advance('1 second');

    $this->settings->clear('payments.platform_fee_bp', $speciality, 'Back to the global fee');
    $this->settings->clear('doctor_chat.fee_taka', $speciality, 'Back to the global chat fee');

    $read = SettingScope::lookup(speciality: $this->target['speciality']);
    expect($this->settings->int('payments.platform_fee_bp', $read))->toBe($this->settings->int('payments.platform_fee_bp'))
        ->and($this->settings->int('doctor_chat.fee_taka', $read))->toBe($this->settings->int('doctor_chat.fee_taka'))
        ->and(SettingChange::query()->where('action', 'clear')->count())->toBe(2);
});

it('never clears global: back to the default on global is a set of the default value', function (): void {
    $this->settings->set($this->key, 20, SettingScope::global(), 'base');

    expect(fn () => $this->settings->clear($this->key, SettingScope::global(), 'r'))
        ->toThrow(InvalidSettingValue::class, 'test.minutes cannot be cleared on global: set the default value instead')
        ->and(SettingChange::query()->where('action', 'clear')->count())->toBe(0);
});

it('refuses to clear a level that holds no standing value, and writes nothing', function (): void {
    $doctor = SettingScope::doctor($this->target['doctor']);

    expect(fn () => $this->settings->clear($this->key, $doctor, 'r'))
        ->toThrow(InvalidSettingValue::class, 'test.minutes has no override here to remove');

    $this->settings->set($this->key, 40, $doctor, 'doctor');
    $this->clock->advance('1 second');
    $this->settings->clear($this->key, $doctor, 'remove');
    $this->clock->advance('1 second');

    expect(fn () => $this->settings->clear($this->key, $doctor, 'again'))
        ->toThrow(InvalidSettingValue::class, 'test.minutes has no override here to remove')
        ->and(SettingChange::query()->where('action', 'clear')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'setting.cleared')->count())->toBe(1);
});

it('accepts a clear on a level whose only value is scheduled, and orders the two by their effective times', function (): void {
    $doctor = SettingScope::doctor($this->target['doctor']);
    $lookup = SettingScope::lookup(doctor: $this->target['doctor']);
    $this->settings->set($this->key, 40, $doctor, 'from next week', CarbonImmutable::parse('2027-01-22 00:00:00'));

    // A clear dated after the scheduled value ends it; a clear dated before it does not stop it (a cancel does).
    $this->settings->clear($this->key, $doctor, 'only for a week', CarbonImmutable::parse('2027-01-29 00:00:00'));
    $this->settings->clear($this->key, $doctor, 'a clear now');

    $walk = [];
    foreach (['2027-01-21 00:00:00', '2027-01-23 00:00:00', '2027-01-30 00:00:00'] as $at) {
        $walk[] = $this->settings->fresh($this->key, $lookup, CarbonImmutable::parse($at));
    }
    expect($walk)->toBe([15, 40, 15]);
});

it('serves the override until a clear scheduled for later, then the parent value', function (): void {
    $doctor = SettingScope::doctor($this->target['doctor']);
    $lookup = SettingScope::lookup(doctor: $this->target['doctor']);
    $this->settings->set($this->key, 20, SettingScope::global(), 'base');
    $this->settings->set($this->key, 40, $doctor, 'doctor');

    $this->settings->clear($this->key, $doctor, 'ends on the 1st', CarbonImmutable::parse('2027-02-01 00:00:00'));

    expect($this->settings->int($this->key, $lookup))->toBe(40);
    $this->clock->set('2027-01-31 23:59:59');
    expect($this->settings->int($this->key, $lookup))->toBe(40);
    $this->clock->set('2027-02-01 00:00:00');
    expect($this->settings->int($this->key, $lookup))->toBe(20);
});

it('records old_value null on the next set of a cleared level, and the level holds a value again', function (): void {
    $doctor = SettingScope::doctor($this->target['doctor']);
    $this->settings->set($this->key, 40, $doctor, 'doctor');
    $this->clock->advance('1 second');
    $this->settings->clear($this->key, $doctor, 'remove');
    $this->clock->advance('1 second');

    $this->settings->set($this->key, 45, $doctor, 'back');

    $last = SettingChange::query()->where('scope_type', 'doctor')->orderByDesc('version')->firstOrFail();
    expect($last->old_value)->toBeNull()
        ->and($last->version)->toBe(3)
        ->and(Setting::query()->where('scope_type', 'doctor')->sole()->getAttribute('is_cleared'))->toBeFalse()
        ->and($this->settings->int($this->key, SettingScope::lookup(doctor: $this->target['doctor'])))->toBe(45);
});

it('lets valuesFrom() see a removed override as the parent value (the cross checks read it)', function (): void {
    $doctor = SettingScope::doctor($this->target['doctor']);
    $this->settings->set($this->key, 20, SettingScope::global(), 'base');
    $this->settings->set($this->key, 40, $doctor, 'doctor');
    $this->clock->advance('1 second');
    $this->settings->clear($this->key, $doctor, 'remove');

    $scopes = array_column($this->settings->valuesFrom($this->key, $this->clock->now()), 'value', 'scope');

    expect($scopes)->toBe(['global' => 20]);
});

it('lets valuesFrom() list a clear scheduled for later as the end of the override, adding no value', function (): void {
    $doctor = SettingScope::doctor($this->target['doctor']);
    $this->settings->set($this->key, 40, $doctor, 'doctor');
    $this->settings->clear($this->key, $doctor, 'ends on the 1st', CarbonImmutable::parse('2027-02-01 00:00:00'));

    $now = array_column($this->settings->valuesFrom($this->key, $this->clock->now()), 'value', 'scope');
    $later = array_column($this->settings->valuesFrom($this->key, CarbonImmutable::parse('2027-02-02 00:00:00')), 'value', 'scope');

    expect($now)->toEqual(['doctor '.$this->target['doctor'] => 40, 'global' => 15])
        ->and($later)->toEqual(['global' => 15]);
});

it('refuses a clear at a scope the definition does not allow, and one dated in the past', function (): void {
    expect(fn () => $this->settings->clear('files.url_minutes', SettingScope::doctor($this->target['doctor']), 'r'))
        ->toThrow(InvalidSettingValue::class, 'files.url_minutes cannot be set per doctor');

    $doctor = SettingScope::doctor($this->target['doctor']);
    $this->settings->set($this->key, 40, $doctor, 'doctor');

    expect(fn () => $this->settings->clear($this->key, $doctor, 'r', CarbonImmutable::parse('2027-01-15 05:59:59')))
        ->toThrow(InvalidSettingValue::class, 'cannot take effect in the past')
        ->and(fn () => $this->settings->clear($this->key, $doctor, '   '))
        ->toThrow(InvalidSettingValue::class, 'needs a reason for the change');
});

it('asks for the edit permission, then a fresh step-up, like set()', function (): void {
    $role = SettingScope::role($this->target['role']);
    // sessions.staff_idle_minutes: class role, needs a step-up, may live per role.
    $this->settings->set('sessions.staff_idle_minutes', 20, $role, 'shorter for this role');
    $this->clock->advance('1 second');

    FactorsFixtures::permissions(['settings.edit_content']);
    expect(fn () => $this->settings->clear('sessions.staff_idle_minutes', $role, 'r'))
        ->toThrow(AuthorizationException::class, 'needs the permission settings.edit');

    FactorsFixtures::permissions(['settings.edit']);
    app()->instance(StepUpGate::class, new class implements StepUpGate
    {
        public function isFresh(): bool
        {
            return false;
        }
    });
    expect(fn () => $this->settings->clear('sessions.staff_idle_minutes', $role, 'r'))
        ->toThrow(StepUpRequired::class, 'sessions.staff_idle_minutes')
        ->and(SettingChange::query()->where('action', 'clear')->count())->toBe(0);
});

it('dispatches SettingChanged after the commit and serves the cleared value to a new service at once', function (): void {
    $doctor = SettingScope::doctor($this->target['doctor']);
    $this->settings->set($this->key, 40, $doctor, 'doctor');
    $this->clock->advance('1 second');
    Event::fake([SettingChanged::class]);

    $this->settings->clear($this->key, $doctor, 'remove');

    Event::assertDispatched(SettingChanged::class, fn (SettingChanged $event): bool => $event->key === $this->key
        && $event->scopeType === 'doctor' && $event->scopeId === $this->target['doctor']);
    expect(app()->build(SettingsService::class)->int($this->key, SettingScope::lookup(doctor: $this->target['doctor'])))->toBe(15);
});
