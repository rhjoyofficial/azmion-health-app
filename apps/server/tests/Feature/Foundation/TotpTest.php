<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Foundation\Actions\ConfirmTotp;
use App\Modules\Foundation\Actions\StartTotpEnrolment;
use App\Modules\Foundation\Actions\SwitchToPin;
use App\Modules\Foundation\Actions\VerifySecondStep;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\RecoveryCodes;
use App\Modules\Foundation\Support\TotpService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\FactorsFixtures;

/*
 * Authenticator apps (plan-WP-07 decisions 3, 13, 15; R6, R7, R18): enrol, confirm with one code, the second step by
 * the enrolled method, the replay guard on totp_last_step, the two_factor lock (5 in 5 minutes), back to the PIN.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:10');
    FactorsFixtures::boot();
});

it('starts an enrolment for a staff account: a pending secret (encrypted), a QR as an SVG data URI, no method change', function (): void {
    $user = FactorsFixtures::user(['OPS']);

    $enrolment = app(StartTotpEnrolment::class)->handle($user);

    $twoFactor = UserTwoFactor::query()->where('user_id', $user->id)->sole();
    $raw = DB::table('user_two_factor')->where('id', $twoFactor->id)->value('pending_secret_enc');
    expect($enrolment['secret'])->toMatch('/^[A-Z2-7]{32}$/')
        ->and($twoFactor->pending_secret_enc)->toBe($enrolment['secret'])
        ->and($raw)->not->toContain($enrolment['secret'])
        ->and($twoFactor->method)->toBe('pin')
        ->and($enrolment['qr'])->toStartWith('data:image/svg+xml;base64,')
        ->and(base64_decode(substr($enrolment['qr'], 26)))->toContain('<svg')
        ->and(FactorsFixtures::audits($twoFactor->id))->toContain('two_factor.totp_enrolment_started');
});

it('labels the authenticator entry with the brand and the masked phone, never the full number', function (): void {
    $user = FactorsFixtures::user(['OPS']);

    $url = app(TotpService::class)->otpauthUrl($user, FactorsFixtures::TOTP_SECRET);

    expect($url)->toStartWith('otpauth://totp/Dorodi:')
        ->and(rawurldecode($url))->toContain('*******'.substr((string) $user->phone_enc, -3))
        ->and($url)->not->toContain(substr((string) $user->phone_enc, 4))
        ->and($url)->toContain('issuer=Dorodi');
});

it('refuses an enrolment for a patient account (authenticators are for staff and doctors, O1)', function (): void {
    expect(fn () => app(StartTotpEnrolment::class)->handle(FactorsFixtures::user(['PAT'])))->toThrow(AuthorizationException::class);
});

it('confirms with one right code: method totp, the secret moved, the window used, 8 recovery codes shown once', function (): void {
    $admin = FactorsFixtures::user(['ADM']);
    $user = FactorsFixtures::user(['DOC']);
    $secret = app(StartTotpEnrolment::class)->handle($user)['secret'];
    UserTwoFactor::query()->where('user_id', $user->id)->update(['enrol_until' => '2027-01-16 06:00:00+00', 'enrol_opened_by' => $admin->id]);

    $codes = app(ConfirmTotp::class)->handle($user, FactorsFixtures::totpCode(secret: $secret));

    $twoFactor = UserTwoFactor::query()->where('user_id', $user->id)->sole();
    expect($codes)->toHaveCount(8)
        ->and($twoFactor->method)->toBe('totp')
        ->and($twoFactor->secret_enc)->toBe($secret)
        ->and($twoFactor->pending_secret_enc)->toBeNull()
        ->and($twoFactor->confirmed_at?->toIso8601ZuluString())->toBe('2027-01-15T06:00:10Z')
        ->and($twoFactor->enrol_until)->toBeNull()
        ->and($twoFactor->totp_last_step)->toBe(app(TotpService::class)->currentStep())
        ->and(RecoveryCodes::remaining($twoFactor->recovery_codes_enc))->toBe(8)
        ->and((string) $twoFactor->recovery_codes_enc)->not->toContain(str_replace('-', '', $codes[0]))
        ->and(FactorsFixtures::audits($twoFactor->id))->toContain('two_factor.totp_confirmed');
});

it('refuses a wrong confirm code with totp_invalid, counted and committed (R5), and keeps the method', function (): void {
    $user = FactorsFixtures::user(['DOC']);
    app(StartTotpEnrolment::class)->handle($user);

    $problem = FactorsFixtures::problem(fn () => app(ConfirmTotp::class)->handle($user, '000000'));

    expect($problem?->problem)->toBe('totp_invalid')
        ->and(FactorsFixtures::events($user))->toBe(['totp_failed'])
        ->and(UserTwoFactor::query()->where('user_id', $user->id)->value('method'))->toBe('pin');
});

it('refuses a confirm with no enrolment open', function (): void {
    $user = FactorsFixtures::user(['DOC']);

    expect(FactorsFixtures::problem(fn () => app(ConfirmTotp::class)->handle($user, FactorsFixtures::totpCode()))?->problem)->toBe('totp_invalid');
});

it('takes the authenticator code as the second step of a TOTP user, once per code (replay guard)', function (): void {
    $user = FactorsFixtures::user(['OPS'], method: 'totp');
    $code = FactorsFixtures::totpCode();

    $result = app(VerifySecondStep::class)->handle($user, code: $code);
    $again = FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($user, code: $code));

    expect($result->factor)->toBe('totp')
        ->and($again?->problem)->toBe('totp_invalid')
        ->and(FactorsFixtures::events($user))->toBe(['second_step_ok', 'totp_failed']);
});

it('accepts the code of the step before and after (window 1), not two steps away', function (): void {
    $user = FactorsFixtures::user(['OPS'], method: 'totp');

    $previous = FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($user, code: FactorsFixtures::totpCode(-1)));
    $this->clock->advance('2 seconds');
    $twoAway = FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($user, code: FactorsFixtures::totpCode(2)));
    $this->clock->advance('2 seconds');
    $next = FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($user, code: FactorsFixtures::totpCode(1)));

    expect($previous)->toBeNull()->and($twoAway?->problem)->toBe('totp_invalid')->and($next)->toBeNull();
});

it('refuses an older code once a newer step was used', function (): void {
    $user = FactorsFixtures::user(['OPS'], method: 'totp');
    app(VerifySecondStep::class)->handle($user, code: FactorsFixtures::totpCode());
    $this->clock->advance('1 second');

    expect(FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($user, code: FactorsFixtures::totpCode(-1)))?->problem)->toBe('totp_invalid');
});

it('refuses the PIN of a TOTP user with 422 use_authenticator, without counting it (R6)', function (): void {
    $user = FactorsFixtures::user(['OPS'], method: 'totp');

    $problem = FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($user, pin: FactorsFixtures::PIN));

    expect($problem?->problem)->toBe('use_authenticator')->and($problem?->status)->toBe(422)
        ->and(FactorsFixtures::events($user))->toBe([]);
});

it('refuses an authenticator code from a PIN user (use_pin) and takes the PIN', function (): void {
    $user = FactorsFixtures::user(['OPS']);

    expect(FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($user, code: '123456'))?->problem)->toBe('use_pin')
        ->and(app(VerifySecondStep::class)->handle($user, pin: FactorsFixtures::PIN)->factor)->toBe('pin');
});

it('locks after 5 wrong authenticator codes in 5 minutes (two_factor limit, R18), not the PIN limit', function (): void {
    $user = FactorsFixtures::user(['OPS'], method: 'totp');
    $answers = [];
    for ($i = 1; $i <= 6; $i++) {
        $this->clock->advance('1 second');
        $answers[] = FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($user, code: '000000'))?->problem;
    }

    expect($answers)->toBe(['totp_invalid', 'totp_invalid', 'totp_invalid', 'totp_invalid', 'totp_invalid', 'pin_locked'])
        ->and(FactorsFixtures::events($user, 'pin_locked'))->toHaveCount(1);
});

it('forgets wrong authenticator codes older than the 5-minute window', function (): void {
    $user = FactorsFixtures::user(['OPS'], method: 'totp');
    for ($i = 1; $i <= 4; $i++) {
        $this->clock->advance('1 second');
        FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($user, code: '000000'));
    }
    $this->clock->advance('6 minutes');

    expect(FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($user, code: '000000'))?->problem)->toBe('totp_invalid')
        ->and(FactorsFixtures::problem(fn () => app(VerifySecondStep::class)->handle($user, code: FactorsFixtures::totpCode()))?->problem)->toBeNull();
});

it('switches back to the PIN with a fresh step-up and the current authenticator code; drops the secret and codes', function (): void {
    $user = FactorsFixtures::user(['OPS'], method: 'totp');
    FactorsFixtures::actWithStepUp($user);

    app(SwitchToPin::class)->handle($user, code: FactorsFixtures::totpCode());

    $twoFactor = UserTwoFactor::query()->where('user_id', $user->id)->sole();
    expect($twoFactor->method)->toBe('pin')->and($twoFactor->secret_enc)->toBeNull()->and($twoFactor->recovery_codes_enc)->toBeNull()
        ->and(FactorsFixtures::audits($twoFactor->id))->toContain('two_factor.switched_to_pin');
});

it('refuses the switch back without a fresh step-up', function (): void {
    $user = FactorsFixtures::user(['OPS'], method: 'totp');
    $this->actingAs($user);
    FactorsFixtures::device($user, CarbonImmutable::now()->subMinutes(11));

    expect(FactorsFixtures::problem(fn () => app(SwitchToPin::class)->handle($user, code: FactorsFixtures::totpCode()))?->problem)->toBe('step_up_required')
        ->and(UserTwoFactor::query()->where('user_id', $user->id)->value('method'))->toBe('totp');
});
