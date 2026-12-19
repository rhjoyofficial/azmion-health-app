<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Time\TestClock;
use App\Modules\Foundation\Actions\StepUp;
use App\Modules\Foundation\Http\Middleware\RequireFreshStepUp;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\StepUpGateImpl;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\FactorsFixtures;

/*
 * Step-up (plan-WP-07 decision 25, R6, R10): the second step again sets device_sessions.step_up_at on the person's own
 * live device session; StepUpGateImpl says fresh for sessions.step_up_minutes; the `step_up` middleware answers 403
 * problem step_up_required on the API and a 303 back with the `auth_problem` flash on Inertia pages.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    FactorsFixtures::boot();
    $this->user = FactorsFixtures::user(['PAT']);
});

/** The gate keeps no state: it reads the user, the device session and the clock at each call. */
function stepUpGate(): StepUpGate
{
    return app(StepUpGate::class);
}

it('binds the real gate over the fail-closed default', function (): void {
    expect(app(StepUpGate::class))->toBeInstanceOf(StepUpGateImpl::class);
});

it('steps up with the PIN: step_up_at on the device session, fresh for sessions.step_up_minutes, then not', function (): void {
    $this->actingAs($this->user);
    $device = FactorsFixtures::device($this->user);
    expect(stepUpGate()->isFresh())->toBeFalse();

    app(StepUp::class)->handle($this->user, $device->id, pin: FactorsFixtures::PIN);

    expect($device->refresh()->step_up_at?->toIso8601ZuluString())->toBe('2027-01-15T06:00:00Z')
        ->and(stepUpGate()->isFresh())->toBeTrue();
    $this->clock->advance('9 minutes 59 seconds');
    expect(stepUpGate()->isFresh())->toBeTrue();
    $this->clock->advance('1 second');
    expect(stepUpGate()->isFresh())->toBeFalse();
});

it('regenerates the web session id on a step-up (R10)', function (): void {
    $this->actingAs($this->user);
    $device = FactorsFixtures::device($this->user);
    $session = app('session.store');
    $session->start();
    $before = $session->getId();

    app(StepUp::class)->handle($this->user, $device->id, pin: FactorsFixtures::PIN, session: $session);

    expect($session->getId())->not->toBe($before);
});

it('writes nothing to the device session on a wrong PIN', function (): void {
    $device = FactorsFixtures::device($this->user);

    expect(FactorsFixtures::problem(fn () => app(StepUp::class)->handle($this->user, $device->id, pin: '000999'))?->problem)->toBe('pin_invalid')
        ->and($device->refresh()->step_up_at)->toBeNull();
});

it('asks a TOTP user for the authenticator code, never the PIN (R6)', function (): void {
    $staff = FactorsFixtures::user(['OPS'], method: 'totp');
    $device = FactorsFixtures::device($staff);

    expect(FactorsFixtures::problem(fn () => app(StepUp::class)->handle($staff, $device->id, pin: FactorsFixtures::PIN))?->problem)->toBe('use_authenticator');
    app(StepUp::class)->handle($staff, $device->id, code: FactorsFixtures::totpCode());
    expect($device->refresh()->step_up_at)->not->toBeNull();
});

it('refuses a device session of another user, a revoked one and an ended one with 401 token_revoked', function (string $case): void {
    $other = FactorsFixtures::user(['PAT']);
    $device = FactorsFixtures::device($case === 'another user' ? $other : $this->user);
    if ($case !== 'another user') {
        DB::table('device_sessions')->where('id', $device->id)->update([$case === 'revoked' ? 'revoked_at' : 'ended_at' => '2027-01-15 05:00:00+00']);
    }

    $problem = FactorsFixtures::problem(fn () => app(StepUp::class)->handle($this->user, $device->id, pin: FactorsFixtures::PIN));

    expect($problem?->problem)->toBe('token_revoked')->and($problem?->status)->toBe(401)
        ->and(FactorsFixtures::events($this->user))->toBe([]);
})->with(['another user', 'revoked', 'ended']);

it('says no without a signed-in user, without a current device session, for another user\'s session, and once revoked', function (): void {
    $device = FactorsFixtures::device($this->user, CarbonImmutable::now());
    expect(stepUpGate()->isFresh())->toBeFalse();

    $this->actingAs($this->user);
    app(AuditContext::class)->setDeviceSessionId(null);
    expect(stepUpGate()->isFresh())->toBeFalse();

    $other = FactorsFixtures::user(['PAT']);
    FactorsFixtures::device($other, CarbonImmutable::now());
    expect(stepUpGate()->isFresh())->toBeFalse();

    app(AuditContext::class)->setDeviceSessionId($device->id);
    expect(stepUpGate()->isFresh())->toBeTrue();
    DB::table('device_sessions')->where('id', $device->id)->update(['revoked_at' => '2027-01-15 06:00:00+00']);
    expect(stepUpGate()->isFresh())->toBeFalse();
});

it('reads the device session of an app token from the token itself', function (): void {
    $device = FactorsFixtures::device($this->user, CarbonImmutable::now(), current: false);
    $token = $this->user->createToken('patient-app', ['app:patient']);
    DB::table('personal_access_tokens')->where('id', $token->accessToken->getKey())->update(['device_session_id' => $device->id]);
    $this->user->withAccessToken($token->accessToken->fresh());
    $this->actingAs($this->user);

    expect(stepUpGate()->isFresh())->toBeTrue();
});

it('guards a route: 403 problem step_up_required on the API, 303 back with the flash on Inertia, through when fresh', function (): void {
    Route::middleware(['web', 'step_up'])->post('/_test/step-up-guarded', fn () => response('done'));
    $this->actingAs($this->user);
    $device = FactorsFixtures::device($this->user, CarbonImmutable::now()->subMinutes(11));
    $this->withoutMiddleware(ValidateCsrfToken::class);

    $this->postJson('/_test/step-up-guarded')
        ->assertStatus(403)->assertHeader('Content-Type', 'application/problem+json')->assertJson(['code' => 'step_up_required']);
    $this->from('/app/settings/security')->post('/_test/step-up-guarded', [], ['X-Inertia' => 'true'])
        ->assertStatus(303)->assertRedirect('/app/settings/security')->assertSessionHas(AuthProblem::FLASH, ['code' => 'step_up_required', 'minutes' => null]);

    DB::table('device_sessions')->where('id', $device->id)->update(['step_up_at' => '2027-01-15 06:00:00+00']);
    app()->forgetScopedInstances();
    app(AuditContext::class)->setDeviceSessionId($device->id);
    $this->post('/_test/step-up-guarded')->assertOk()->assertSee('done');
});

it('is the middleware alias step_up', function (): void {
    expect(app('router')->getMiddleware()['step_up'] ?? null)->toBe(RequireFreshStepUp::class);
});
