<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Modules\Foundation\SignIn\Surface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\FlowsFixtures;

// plan-WP-07 decision 28, R2, R8: app tokens (expiry, idle, abilities, locked accounts, logout).

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** One API call with the bearer token, on a fresh guard (as a new HTTP request would be). */
function tokenCall(string $method, string $uri, string $token, array $body = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->json($method, $uri, $body, ['Authorization' => "Bearer {$token}"]);
}

it('a finished app sign-in mints a token of that app only, bound to its device session, expiring after sessions.mobile_max_days', function (string $app, Surface $surface, array $roles): void {
    $user = $roles === ['PAT'] ? FlowsFixtures::patient() : FlowsFixtures::login($roles);
    $days = app(SettingsService::class)->json('sessions.mobile_max_days')[$app];

    $answer = FlowsFixtures::apiSignIn($user, $app)->assertOk()->assertJsonPath('next_step', 'signed_in');

    [$id] = explode('|', (string) $answer->json('token'), 2);
    $row = DB::table('personal_access_tokens')->where('id', $id)->first();
    expect(json_decode((string) $row->abilities, true))->toBe([$surface->ability()])
        ->and($row->device_session_id)->not->toBeNull()
        ->and(CarbonImmutable::parse($row->expires_at)->equalTo($this->clock->now()->addDays($days)))->toBeTrue()
        ->and($answer->json('token_expires_at'))->toBe($this->clock->now()->addDays($days)->utc()->toIso8601ZuluString())
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store');
})->with([
    'patient app' => ['patient', Surface::PatientApp, ['PAT']],
    'doctor app' => ['doctor', Surface::DoctorApp, ['DOC']],
]);

it('an expired token answers 401 token_expired (decision 28)', function (): void {
    $user = FlowsFixtures::patient();
    [$token] = FlowsFixtures::appToken($user);
    $days = app(SettingsService::class)->json('sessions.mobile_max_days')['patient'];
    $idle = app(SettingsService::class)->json('sessions.mobile_idle_days')['patient'];

    // Used inside the idle limit all along, so only the hard expiry can end it.
    for ($used = 0; $used + $idle - 1 < $days; $used += $idle - 1) {
        $this->clock->advance('P'.($idle - 1).'D');
        tokenCall('GET', '/api/v1/me/two-factor', $token)->assertOk();
    }
    $this->clock->advance('P'.$idle.'D');

    tokenCall('GET', '/api/v1/me/two-factor', $token)->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('code', 'token_expired');
});

it('a token unused for sessions.mobile_idle_days is deleted and answers 401 token_expired (decision 28)', function (): void {
    $user = FlowsFixtures::patient();
    [$token, $deviceId] = FlowsFixtures::appToken($user);
    $idle = app(SettingsService::class)->json('sessions.mobile_idle_days')['patient'];
    tokenCall('GET', '/api/v1/me/two-factor', $token)->assertOk();

    $this->clock->advance('P'.($idle - 1).'D');
    tokenCall('GET', '/api/v1/me/two-factor', $token)->assertOk();
    $this->clock->advance('P'.$idle.'D')->advance('PT1S');

    tokenCall('GET', '/api/v1/me/two-factor', $token)->assertUnauthorized()->assertJsonPath('code', 'token_expired');
    expect(FlowsFixtures::tokens($deviceId))->toBe(0);
});

it('a patient token never opens a doctor-only endpoint, and a doctor token never a patient-only one (R8)', function (): void {
    [$patientToken] = FlowsFixtures::appToken(FlowsFixtures::patient());
    [$doctorToken] = FlowsFixtures::appToken(FlowsFixtures::login(['DOC']), Surface::DoctorApp);

    tokenCall('POST', '/api/v1/me/two-factor/recovery-codes', $patientToken)->assertForbidden();
    tokenCall('POST', '/api/v1/me/two-factor/confirm', $patientToken)->assertForbidden();
    tokenCall('POST', '/api/v1/me/phone-change', $doctorToken, ['phone' => '01712345678'])->assertForbidden();
});

it('a locked account\'s token answers 423 account_locked (decision 28)', function (): void {
    $user = FlowsFixtures::patient();
    [$token] = FlowsFixtures::appToken($user);
    $user->forceFill(['status' => 'locked'])->save();

    tokenCall('GET', '/api/v1/me/two-factor', $token)->assertStatus(423)->assertJsonPath('code', 'account_locked');
});

it('a token whose device session was revoked or ended answers 401 token_revoked (R2)', function (string $how): void {
    $user = FlowsFixtures::patient();
    [$token, $deviceId] = FlowsFixtures::appToken($user);
    DB::table('device_sessions')->where('id', $deviceId)->update([$how => CarbonImmutable::now()]);

    tokenCall('GET', '/api/v1/me/two-factor', $token)->assertUnauthorized()->assertJsonPath('code', 'token_revoked');
})->with(['revoked_at', 'ended_at']);

it('no token, a wrong token or a deleted token answers 401 token_revoked as problem+json', function (?string $token): void {
    $answer = $token === null ? $this->getJson('/api/v1/me/two-factor') : tokenCall('GET', '/api/v1/me/two-factor', $token);

    $answer->assertUnauthorized()->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('code', 'token_revoked');
})->with([null, 'garbage', '99999|'.str_repeat('a', 40)]);

it('logout deletes the token and ends the device session, keeping the device trusted (R4)', function (): void {
    $user = FlowsFixtures::patient();
    [$token, $deviceId] = FlowsFixtures::appToken($user);

    tokenCall('POST', '/api/v1/auth/logout', $token)->assertNoContent();

    $row = DB::table('device_sessions')->where('id', $deviceId)->first();
    expect(FlowsFixtures::tokens($deviceId))->toBe(0)
        ->and($row->ended_at)->not->toBeNull()
        ->and($row->revoked_at)->toBeNull()
        ->and($row->trust_token_hash)->not->toBeNull();
    tokenCall('GET', '/api/v1/me/two-factor', $token)->assertUnauthorized();
});

it('the trust token of an app sign-in lets the next sign-in skip the second step only while two-step is off (decision 21)', function (): void {
    $user = FlowsFixtures::patient(twoStepOn: false);
    $first = FlowsFixtures::apiSignIn($user)->assertJsonPath('next_step', 'signed_in');
    $this->clock->advance('PT1M');
    app('auth')->forgetGuards();

    FlowsFixtures::apiSignIn($user, pin: null, trustToken: (string) $first->json('trust_token'))->assertJsonPath('next_step', 'signed_in');
    $this->clock->advance('PT1M');
    FlowsFixtures::apiSignIn($user, pin: null)->assertJsonPath('next_step', 'second_step');
});
