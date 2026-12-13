<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Foundation\Actions\RegenerateRecoveryCodes;
use App\Modules\Foundation\Actions\VerifySecondStep;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\RecoveryCodes;
use Carbon\CarbonImmutable;
use Tests\Support\FactorsFixtures;

/*
 * Recovery codes as the second step of an authenticator user (plan-WP-07 decision 14; R5, R6, R18): each works once,
 * a wrong or used one counts under the two_factor lock, regeneration only with a fresh step-up. The code format and
 * normalising: Unit/Foundation/RecoveryCodesTest.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    FactorsFixtures::boot();
    $this->user = FactorsFixtures::user(['OPS'], method: 'totp');
    $codes = RecoveryCodes::generate($this->user->id);
    UserTwoFactor::query()->where('user_id', $this->user->id)->sole()->forceFill(['recovery_codes_enc' => $codes['stored']])->save();
    $this->codes = $codes['plain'];
});

it('takes a recovery code once: the second step passes, 7 left, audited, then the same code is refused', function (): void {
    $result = app(VerifySecondStep::class)->handle($this->user, recoveryCode: $this->codes[3]);
    $this->clock->advance('1 second');
    $again = FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($this->user, recoveryCode: $this->codes[3]));

    $twoFactor = UserTwoFactor::query()->where('user_id', $this->user->id)->sole();
    expect($result->usedRecoveryCode())->toBeTrue()
        ->and($result->recoveryCodesLeft)->toBe(7)
        ->and($again?->problem)->toBe('recovery_invalid')
        ->and(RecoveryCodes::remaining($twoFactor->recovery_codes_enc))->toBe(7)
        ->and(FactorsFixtures::events($this->user))->toBe(['second_step_ok', 'recovery_failed'])
        ->and(FactorsFixtures::audits($twoFactor->id))->toContain('two_factor.recovery_code_used');
});

it('reads a code typed in lower case, without the dash or with spaces', function (): void {
    $typed = strtolower(str_replace('-', ' ', $this->codes[0]));

    expect(app(VerifySecondStep::class)->handle($this->user, recoveryCode: $typed)->recoveryCodesLeft)->toBe(7);
});

it('refuses a wrong recovery code with recovery_invalid, committed before the error, and keeps all 8', function (): void {
    $problem = FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($this->user, recoveryCode: 'ZZZZZ-ZZZZZ'));

    expect($problem?->problem)->toBe('recovery_invalid')->and($problem?->status)->toBe(422)
        ->and(FactorsFixtures::events($this->user))->toBe(['recovery_failed'])
        ->and(RecoveryCodes::remaining(UserTwoFactor::query()->where('user_id', $this->user->id)->sole()->recovery_codes_enc))->toBe(8);
});

it('counts wrong recovery codes with wrong authenticator codes under the two_factor lock', function (): void {
    for ($i = 1; $i <= 3; $i++) {
        $this->clock->advance('1 second');
        FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($this->user, code: '000000'));
    }
    for ($i = 1; $i <= 2; $i++) {
        $this->clock->advance('1 second');
        FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($this->user, recoveryCode: 'ZZZZZ-ZZZZZ'));
    }
    $this->clock->advance('1 second');

    expect(FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($this->user, recoveryCode: $this->codes[0]))?->problem)->toBe('pin_locked');
});

it('regenerates 8 new codes with a fresh step-up; the old ones stop working', function (): void {
    FactorsFixtures::actWithStepUp($this->user);

    $new = app(RegenerateRecoveryCodes::class)->handle($this->user);

    expect($new)->toHaveCount(8)->and(array_intersect($new, $this->codes))->toBe([])
        ->and(FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($this->user, recoveryCode: $this->codes[0]))?->problem)->toBe('recovery_invalid');
    $this->clock->advance('1 second');
    expect(app(VerifySecondStep::class)->handle($this->user, recoveryCode: $new[0])->recoveryCodesLeft)->toBe(7);
});

it('refuses to regenerate without a fresh step-up (403 step_up_required)', function (): void {
    $this->actingAs($this->user);
    FactorsFixtures::device($this->user, CarbonImmutable::now()->subMinutes(10));

    $problem = FactorsFixtures::problem(fn () => app(RegenerateRecoveryCodes::class)->handle($this->user));

    expect($problem?->problem)->toBe('step_up_required')->and($problem?->status)->toBe(403);
});
