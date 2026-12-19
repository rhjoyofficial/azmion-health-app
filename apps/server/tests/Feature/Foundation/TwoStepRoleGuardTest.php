<?php

declare(strict_types=1);

use App\Core\Settings\SettingChanged;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Modules\Foundation\Jobs\TwoStepRoleGuardJob;
use App\Modules\Foundation\Models\UserTwoFactor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FactorsFixtures;

/*
 * The admin narrows two_step.roles_may_disable (plan-WP-07 decision 20, R11): SettingsService::set() dispatches
 * SettingChanged after the commit, TwoStepListChanged queues TwoStepRoleGuardJob now and at the effective time, and
 * the job turns two-step back on for everyone now holding a role off the list. Idempotent.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    FactorsFixtures::boot();
});

function roleGuardOn(string $userId): bool
{
    return (bool) UserTwoFactor::query()->where('user_id', $userId)->value('enabled');
}

it('turns two-step back on for doctors once the list drops DOC: audit, event, flag; patients stay off', function (): void {
    $doctor = FactorsFixtures::user(['DOC'], twoStepOn: false);
    $patient = FactorsFixtures::user(['PAT'], twoStepOn: false);
    $this->clock->advance('1 second');

    app(SettingsService::class)->asSystem()->set('two_step.roles_may_disable', ['PAT', 'FAD'], SettingScope::global(), 'Doctors keep two-step');
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    $twoFactor = UserTwoFactor::query()->where('user_id', $doctor->id)->sole();
    expect($twoFactor->enabled)->toBeTrue()
        ->and($doctor->refresh()->two_factor_required)->toBeTrue()
        ->and(FactorsFixtures::events($doctor, 'two_step_on'))->toHaveCount(1)
        ->and(FactorsFixtures::audits($twoFactor->id))->toContain('two_factor.forced_on')
        ->and(roleGuardOn($patient->id))->toBeFalse()
        ->and($patient->refresh()->two_factor_required)->toBeFalse();
});

it('is idempotent: a second run changes nothing and writes no row', function (): void {
    $doctor = FactorsFixtures::user(['DOC'], twoStepOn: false);
    app(SettingsService::class)->asSystem()->set('two_step.roles_may_disable', ['PAT', 'FAD'], SettingScope::global(), 'Doctors keep two-step');
    $audits = DB::table('audit_logs')->count();
    $events = DB::table('auth_events')->count();

    dispatch_sync(new TwoStepRoleGuardJob);
    dispatch_sync(new TwoStepRoleGuardJob);

    expect(DB::table('audit_logs')->count())->toBe($audits)
        ->and(DB::table('auth_events')->count())->toBe($events)
        ->and(roleGuardOn($doctor->id))->toBeTrue();
});

it('keeps users.two_factor_required equal to "holds a role off the list"', function (): void {
    $doctor = FactorsFixtures::user(['DOC']);
    $staff = FactorsFixtures::user(['OPS']);
    DB::table('users')->whereIn('id', [$doctor->id, $staff->id])->update(['two_factor_required' => false]);

    dispatch_sync(new TwoStepRoleGuardJob);
    expect($doctor->refresh()->two_factor_required)->toBeFalse()->and($staff->refresh()->two_factor_required)->toBeTrue();

    app(SettingsService::class)->asSystem()->set('two_step.roles_may_disable', ['PAT'], SettingScope::global(), 'Only patients');
    expect($doctor->refresh()->two_factor_required)->toBeTrue();
});

it('queues the job at once and again at the effective time when the change is scheduled', function (): void {
    Queue::fake();

    app(SettingsService::class)->asSystem()->set('two_step.roles_may_disable', ['PAT', 'FAD'], SettingScope::global(), 'From next week',
        CarbonImmutable::parse('2027-01-22 00:00:00'));

    Queue::assertPushed(TwoStepRoleGuardJob::class, 2);
    Queue::assertPushed(TwoStepRoleGuardJob::class, fn (TwoStepRoleGuardJob $job): bool => $job->delay instanceof DateTimeInterface
        && CarbonImmutable::instance($job->delay)->toIso8601ZuluString() === '2027-01-22T00:00:00Z');
});

it('queues nothing for other settings', function (): void {
    Queue::fake();

    app(SettingsService::class)->asSystem()->set('pin.max_attempts', 6, SettingScope::global(), 'Test');

    Queue::assertNotPushed(TwoStepRoleGuardJob::class);
});

it('dispatches SettingChanged after the commit with the key, the effective time and the scope, never the value', function (): void {
    Event::fake([SettingChanged::class]);

    app(SettingsService::class)->asSystem()->set('pin.max_attempts', 6, SettingScope::global(), 'Test');

    Event::assertDispatched(SettingChanged::class, fn (SettingChanged $event): bool => $event->key === 'pin.max_attempts'
        && $event->effectiveFrom->toIso8601ZuluString() === '2027-01-15T06:00:00Z'
        && $event->scopeType === 'global' && $event->scopeId === null);
    expect(property_exists(SettingChanged::class, 'value'))->toBeFalse();
});

it('dispatches nothing when the change rolls back', function (): void {
    Event::fake([SettingChanged::class]);

    try {
        DB::transaction(function (): void {
            app(SettingsService::class)->asSystem()->set('pin.max_attempts', 6, SettingScope::global(), 'Test');

            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }

    Event::assertNotDispatched(SettingChanged::class);
});
