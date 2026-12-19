<?php

declare(strict_types=1);

use App\Core\Http\RateLimits;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Modules\Foundation\Actions\VerifySecondStep;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\FactorsFixtures;

/*
 * The authenticator and recovery-code lock reads `rate_limits.two_factor` through the same typed accessor as the
 * limiters (security review finding 4): an admin change to the count or the window applies, and a value of an
 * unexpected shape fails closed (one wrong code locks), never open.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:10');
    FactorsFixtures::boot();
});

function secondStepLimitSetting(mixed $value): void
{
    DB::table('setting_definitions')->where('key', 'rate_limits.two_factor')->update(['default_value' => json_encode($value)]);
    app(SettingsService::class)->forget(['rate_limits.two_factor']);
}

/** @return list<string|null> the problem code of each wrong authenticator code, one second apart */
function secondStepLimitWrongCodes(int $tries, string $method = 'totp'): array
{
    $user = FactorsFixtures::user(['OPS'], method: $method);
    $answers = [];
    for ($i = 1; $i <= $tries; $i++) {
        test()->clock->advance('1 second');
        $answers[] = FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($user, code: '000000'))?->problem;
    }

    return $answers;
}

it('locks at the count the admin set for the authenticator (per_account), not a built-in 5', function (): void {
    secondStepLimitSetting(['per_account' => [3, 5], 'per_ip' => [60, 60]]);

    expect(secondStepLimitWrongCodes(4))->toBe(['totp_invalid', 'totp_invalid', 'totp_invalid', 'pin_locked']);
});

it('counts wrong codes inside the window the admin set and forgets older ones', function (): void {
    secondStepLimitSetting(['per_account' => [3, 2], 'per_ip' => [60, 60]]);
    $user = FactorsFixtures::user(['OPS'], method: 'totp');
    for ($i = 1; $i <= 2; $i++) {
        $this->clock->advance('1 second');
        FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($user, code: '000000'));
    }
    $this->clock->advance('3 minutes');

    expect(FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($user, code: '000000'))?->problem)->toBe('totp_invalid')
        ->and(FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($user, code: '000000'))?->problem)->toBe('totp_invalid');
});

it('fails closed on a value of an unexpected shape: the first wrong code locks', function (mixed $malformed): void {
    secondStepLimitSetting($malformed);

    expect(secondStepLimitWrongCodes(2))->toBe(['totp_invalid', 'pin_locked']);
})->with([
    'a string' => ['five'],
    'a pair of strings' => [['5', '5']],
    'an object without per_account' => [['per_ip' => [60, 60]]],
    'a wrong-length list' => [[5]],
]);

it('turns a malformed or missing limiter value into one try per minute, never into no limit', function (string $limiter, mixed $malformed): void {
    DB::table('setting_definitions')->where('key', "rate_limits.{$limiter}")->update(['default_value' => json_encode($malformed)]);
    app(SettingsService::class)->forget(["rate_limits.{$limiter}"]);
    $request = Request::create('/x', 'POST', server: ['REMOTE_ADDR' => '203.0.113.9']);

    $limits = RateLimits::limitsFor($limiter, $request);

    expect($limits)->not->toBeEmpty()
        ->and(array_map(fn (Limit $limit): int => $limit->maxAttempts, $limits))->each->toBe(1);
})->with([
    'api as a string' => ['api', 'many'],
    'public as a pair of strings' => ['public', ['5', '1']],
    'hw_lookup without per_user' => ['hw_lookup', ['per_phone' => [5, 60]]],
    'ai_helper with a string count' => ['ai_helper', ['hour' => 'thirty', 'day' => 'lots']],
    'otp_send as a list' => ['otp_send', [10, 60]],
]);
