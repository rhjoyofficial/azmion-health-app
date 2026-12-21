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
 * plan-WP-09 decision 5a: a scheduled change can be cancelled, and the cancel is a fact of its own (a `cancel` row
 * naming the change), never a restoring set at the scheduled instant. A cancelled change never serves and never takes
 * part in a cross check again; the settings mirror of the level goes back to the newest change that still stands.
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::boot('2026-12-15 06:00:00');
    $this->target = SettingsFixtures::targets();
    $this->settings = app(SettingsService::class);
    $this->key = SettingsFixtures::KEY;
});

function cancelTestNewest(string $key): SettingChange
{
    return SettingChange::query()->where('key', $key)->orderByDesc('changed_at')->orderByDesc('version')->firstOrFail();
}

it('cancels a scheduled value as a fact: the value never starts and the row names what it cancels', function (): void {
    $this->settings->set($this->key, 20, SettingScope::global(), 'base');
    $this->clock->advance('1 second');
    $this->settings->set($this->key, 25, SettingScope::global(), 'from the new year', CarbonImmutable::parse('2027-01-01 00:00:00'));
    $scheduled = cancelTestNewest($this->key);
    $this->clock->advance('1 hour');

    $this->settings->cancel($scheduled->id, 'Not this year');

    $cancel = cancelTestNewest($this->key);
    expect($cancel->getAttribute('action'))->toBe('cancel')
        ->and($cancel->getAttribute('cancels_change_id'))->toBe($scheduled->id)
        ->and(DB::table('setting_changes')->where('id', $cancel->id)->value('new_value'))->toBe('null')
        ->and($cancel->old_value)->toBe(25)
        ->and($cancel->version)->toBe(3)
        ->and($cancel->effective_from->equalTo($cancel->changed_at))->toBeTrue()
        ->and($cancel->changed_at->toIso8601String())->toBe('2026-12-15T07:00:01+00:00')
        ->and($cancel->reason)->toBe('Not this year');

    $this->clock->set('2027-01-02 00:00:00');
    expect($this->settings->int($this->key))->toBe(20)
        ->and($this->settings->fresh($this->key))->toBe(20);

    // The mirror goes back to the newest change that still stands, and takes the next version.
    $row = Setting::query()->where('key', $this->key)->sole();
    expect($row->value)->toBe(20)
        ->and($row->getAttribute('is_cleared'))->toBeFalse()
        ->and($row->version)->toBe(3)
        ->and(DB::table('audit_logs')->where('action', 'setting.cancelled')->where('subject_id', $row->id)->count())->toBe(1);
});

it('never brings a cancelled value back: schedule, cancel, set now, read after the instant (review R3)', function (): void {
    $this->settings->set('payments.platform_fee_bp', 2000, SettingScope::global(), 'Fee 20 %');
    $this->clock->advance('1 second');
    $this->settings->set('payments.platform_fee_bp', 2500, SettingScope::global(), '25 % from 1 Jan', CarbonImmutable::parse('2027-01-01 00:00:00'));
    $scheduled = cancelTestNewest('payments.platform_fee_bp');

    $this->clock->set('2026-12-15 12:00:00');
    $this->settings->cancel($scheduled->id, 'Board said no');
    $this->clock->set('2026-12-20 12:00:00');
    $this->settings->set('payments.platform_fee_bp', 2200, SettingScope::global(), 'Fee 22 %');

    $this->clock->set('2027-01-02 00:00:00');
    expect($this->settings->int('payments.platform_fee_bp'))->toBe(2200);
});

it('cancels a scheduled clear, so the override stays', function (): void {
    $doctor = SettingScope::doctor($this->target['doctor']);
    $this->settings->set($this->key, 40, $doctor, 'doctor');
    $this->clock->advance('1 second');
    $this->settings->clear($this->key, $doctor, 'ends on the 1st', CarbonImmutable::parse('2027-01-01 00:00:00'));
    $clear = cancelTestNewest($this->key);
    $this->clock->advance('1 second');

    $this->settings->cancel($clear->id, 'keep it');

    $this->clock->set('2027-01-02 00:00:00');
    expect($this->settings->int($this->key, SettingScope::lookup(doctor: $this->target['doctor'])))->toBe(40)
        ->and(cancelTestNewest($this->key)->old_value)->toBeNull()
        ->and(Setting::query()->where('scope_type', 'doctor')->sole()->getAttribute('is_cleared'))->toBeFalse();
});

it('leaves a level that held only the cancelled value with nothing: cleared, the old value kept in the mirror', function (): void {
    $doctor = SettingScope::doctor($this->target['doctor']);
    $this->settings->set($this->key, 40, $doctor, 'from the new year', CarbonImmutable::parse('2027-01-01 00:00:00'));
    $scheduled = cancelTestNewest($this->key);
    $this->clock->advance('1 second');

    $this->settings->cancel($scheduled->id, 'no');

    $row = Setting::query()->where('scope_type', 'doctor')->sole();
    expect($row->getAttribute('is_cleared'))->toBeTrue()
        ->and($row->value)->toBe(40)
        ->and($row->version)->toBe(2);

    $this->clock->set('2027-01-02 00:00:00');
    expect($this->settings->int($this->key, SettingScope::lookup(doctor: $this->target['doctor'])))->toBe(15);
});

it('refuses to cancel a change that has started, a cancel, and a change cancelled before; writes nothing', function (): void {
    $this->settings->set($this->key, 20, SettingScope::global(), 'base');
    $started = cancelTestNewest($this->key);
    $this->clock->advance('1 second');
    $this->settings->set($this->key, 25, SettingScope::global(), 'later', CarbonImmutable::parse('2027-01-01 00:00:00'));
    $scheduled = cancelTestNewest($this->key);
    $this->clock->advance('1 second');
    $this->settings->cancel($scheduled->id, 'no');
    $cancel = cancelTestNewest($this->key);
    $this->clock->advance('1 second');

    expect(fn () => $this->settings->cancel($started->id, 'r'))
        ->toThrow(InvalidSettingValue::class, 'test.minutes this change has started: save a new value instead')
        ->and(fn () => $this->settings->cancel($cancel->id, 'r'))
        ->toThrow(InvalidSettingValue::class, 'test.minutes a cancel is never cancelled')
        ->and(fn () => $this->settings->cancel($scheduled->id, 'r'))
        ->toThrow(InvalidSettingValue::class, 'test.minutes this change was cancelled before')
        ->and(fn () => $this->settings->cancel($scheduled->id, ' '))
        ->toThrow(InvalidSettingValue::class, 'needs a reason for the change')
        ->and(SettingChange::query()->where('action', 'cancel')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'setting.cancelled')->count())->toBe(1);
});

it('refuses a change that becomes due while it waits: the instant has come by the time it is cancelled', function (): void {
    $this->settings->set($this->key, 25, SettingScope::global(), 'in one hour', CarbonImmutable::parse('2026-12-15 07:00:00'));
    $scheduled = cancelTestNewest($this->key);
    $this->clock->set('2026-12-15 07:00:00');

    expect(fn () => $this->settings->cancel($scheduled->id, 'too late'))
        ->toThrow(InvalidSettingValue::class, 'this change has started');
});

it('drops a cancelled value from valuesFrom(), so a cross check no longer refuses a save against it', function (): void {
    $this->settings->set('uploads.max_original_mb', 2, SettingScope::global(), 'smaller from Feb', CarbonImmutable::parse('2027-02-01 00:00:00'));
    $scheduled = cancelTestNewest('uploads.max_original_mb');
    $this->clock->advance('1 second');

    expect(fn () => $this->settings->set('uploads.target_kb', 3000, SettingScope::global(), 'today'))
        ->toThrow(InvalidSettingValue::class, 'not below the largest original (2 MB');

    $this->settings->cancel($scheduled->id, 'keep 50 MB');
    $this->clock->advance('1 second');
    $this->settings->set('uploads.target_kb', 3000, SettingScope::global(), 'today');

    expect($this->settings->int('uploads.target_kb'))->toBe(3000)
        ->and(array_column($this->settings->valuesFrom('uploads.max_original_mb', $this->clock->now()), 'value'))->toBe([50]);
});

it('asks for the edit permission, then a fresh step-up, like set()', function (): void {
    $this->settings->set('pin.max_attempts', 4, SettingScope::global(), 'later', CarbonImmutable::parse('2027-01-01 00:00:00'));
    $scheduled = cancelTestNewest('pin.max_attempts');
    $this->clock->advance('1 second');

    FactorsFixtures::permissions(['settings.edit_clinical']);
    expect(fn () => $this->settings->cancel($scheduled->id, 'r'))->toThrow(AuthorizationException::class, 'needs the permission settings.edit');

    FactorsFixtures::permissions(['settings.edit']);
    app()->instance(StepUpGate::class, new class implements StepUpGate
    {
        public function isFresh(): bool
        {
            return false;
        }
    });
    expect(fn () => $this->settings->cancel($scheduled->id, 'r'))->toThrow(StepUpRequired::class, 'pin.max_attempts')
        ->and(SettingChange::query()->where('action', 'cancel')->count())->toBe(0);
});

it('dispatches SettingChanged after the commit, effective now', function (): void {
    $this->settings->set($this->key, 25, SettingScope::global(), 'later', CarbonImmutable::parse('2027-01-01 00:00:00'));
    $scheduled = cancelTestNewest($this->key);
    $this->clock->advance('1 second');
    Event::fake([SettingChanged::class]);

    $this->settings->cancel($scheduled->id, 'no');

    Event::assertDispatched(SettingChanged::class, fn (SettingChanged $event): bool => $event->key === $this->key
        && $event->scopeType === 'global' && $event->effectiveFrom->equalTo($this->clock->now()));
});
