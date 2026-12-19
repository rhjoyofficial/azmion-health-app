<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Modules\Foundation\Actions\VerifyPin;
use Illuminate\Support\Facades\DB;
use Tests\Support\FactorsFixtures;

/*
 * The durable PIN lock (plan-WP-07 decision 12 as amended by R5 and R26): pin.max_attempts wrong PINs in
 * pin.lock_minutes lock the account for pin.lock_minutes (423 pin_locked with the minutes left); the count starts
 * after the last pin_ok and after the end of the last lock; pin.daily_lock_attempts in 24 hours sets
 * pin_reset_required (patient: pin_reset_required, staff: ask_admin). Nothing in the cache: the rows decide.
 * The parallel case (8 wrong PINs at once) is in Schema/Concurrency/FactorsRaceTest.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    FactorsFixtures::boot();
    $this->user = FactorsFixtures::user(['PAT']);
});

/** One PIN try, a second later than the last one (times compared in SQL must differ, CLAUDE.md). */
function pinLockTry(object $test, string $pin): ?string
{
    $test->clock->advance('1 second');

    return FactorsFixtures::problem(fn () => app(VerifyPin::class)->handle($test->user, $pin))?->problem;
}

it('answers pin_invalid to the 5th wrong PIN and locks: the 6th gets 423 pin_locked with the minutes left', function (): void {
    $answers = [];
    for ($i = 1; $i <= 6; $i++) {
        $answers[] = pinLockTry($this, '000999');
    }

    $problem = FactorsFixtures::problem(fn () => app(VerifyPin::class)->handle($this->user, '000999'));
    expect($answers)->toBe(['pin_invalid', 'pin_invalid', 'pin_invalid', 'pin_invalid', 'pin_invalid', 'pin_locked'])
        ->and($problem?->status)->toBe(423)
        ->and($problem?->minutes)->toBe(30)
        ->and(FactorsFixtures::events($this->user, 'pin_failed'))->toHaveCount(5)
        ->and(FactorsFixtures::events($this->user, 'pin_locked'))->toHaveCount(1)
        ->and($this->user->refresh()->pin_locked_until?->toIso8601ZuluString())->toBe('2027-01-15T06:30:05Z');
});

it('refuses even the right PIN while locked, without hashing it or writing anything', function (): void {
    for ($i = 1; $i <= 5; $i++) {
        pinLockTry($this, '000999');
    }
    $before = FactorsFixtures::events($this->user);

    expect(pinLockTry($this, FactorsFixtures::PIN))->toBe('pin_locked')
        ->and(FactorsFixtures::events($this->user))->toBe($before);
});

it('counts the minutes left down, and after the lock the first try starts a fresh count (R26)', function (): void {
    for ($i = 1; $i <= 5; $i++) {
        pinLockTry($this, '000999');
    }
    $this->clock->advance('20 minutes');
    expect(FactorsFixtures::problem(fn () => app(VerifyPin::class)->handle($this->user, '000999'))?->minutes)->toBe(10);

    $this->clock->advance('10 minutes');
    expect(pinLockTry($this, '000999'))->toBe('pin_invalid')
        ->and(pinLockTry($this, FactorsFixtures::PIN))->toBeNull();
});

it('starts the count again after a right PIN', function (): void {
    for ($i = 1; $i <= 4; $i++) {
        pinLockTry($this, '000999');
    }
    expect(pinLockTry($this, FactorsFixtures::PIN))->toBeNull();
    for ($i = 1; $i <= 4; $i++) {
        expect(pinLockTry($this, '000999'))->toBe('pin_invalid');
    }

    expect(pinLockTry($this, FactorsFixtures::PIN))->toBeNull();
});

it('forgets wrong PINs older than pin.lock_minutes', function (): void {
    for ($i = 1; $i <= 4; $i++) {
        pinLockTry($this, '000999');
    }
    $this->clock->advance('31 minutes');

    expect(pinLockTry($this, '000999'))->toBe('pin_invalid')
        ->and(pinLockTry($this, FactorsFixtures::PIN))->toBeNull();
});

it('reads the numbers from the settings (pin.max_attempts 3, pin.lock_minutes 10)', function (): void {
    app(SettingsService::class)->asSystem()->set('pin.max_attempts', 3, SettingScope::global(), 'Test');
    app(SettingsService::class)->asSystem()->set('pin.lock_minutes', 10, SettingScope::global(), 'Test');

    $answers = [pinLockTry($this, '000999'), pinLockTry($this, '000999'), pinLockTry($this, '000999'), pinLockTry($this, '000999')];

    expect($answers)->toBe(['pin_invalid', 'pin_invalid', 'pin_invalid', 'pin_locked'])
        ->and(FactorsFixtures::problem(fn () => app(VerifyPin::class)->handle($this->user, '000999'))?->minutes)->toBe(10);
});

it('sets pin_reset_required at 10 wrong PINs in 24 hours, across locks; a patient is sent to the PIN reset', function (): void {
    for ($round = 1; $round <= 2; $round++) {
        for ($i = 1; $i <= 5; $i++) {
            pinLockTry($this, '000999');
        }
        $this->clock->advance('31 minutes');
    }

    expect($this->user->refresh()->pin_reset_required)->toBeTrue()
        ->and(pinLockTry($this, FactorsFixtures::PIN))->toBe('pin_reset_required');
    $problem = FactorsFixtures::problem(fn () => app(VerifyPin::class)->handle($this->user, FactorsFixtures::PIN));
    expect($problem?->status)->toBe(423);
});

it('tells a staff account with pin_reset_required to ask an admin (R1)', function (): void {
    $staff = FactorsFixtures::user(['OPS']);
    DB::table('users')->where('id', $staff->id)->update(['pin_reset_required' => true]);

    expect(FactorsFixtures::problem(fn () => app(VerifyPin::class)->handle($staff, FactorsFixtures::PIN))?->problem)->toBe('ask_admin');
});

it('does not count wrong PINs of yesterday towards the daily reset', function (): void {
    for ($i = 1; $i <= 5; $i++) {
        pinLockTry($this, '000999');
    }
    $this->clock->advance('25 hours');
    for ($i = 1; $i <= 5; $i++) {
        pinLockTry($this, '000999');
    }

    expect($this->user->refresh()->pin_reset_required)->toBeFalse();
});

it('keeps the lock in the database: a new service instance (a restarted server) still refuses', function (): void {
    for ($i = 1; $i <= 5; $i++) {
        pinLockTry($this, '000999');
    }
    app()->forgetScopedInstances();
    cache()->flush();

    expect(pinLockTry($this, FactorsFixtures::PIN))->toBe('pin_locked');
});
