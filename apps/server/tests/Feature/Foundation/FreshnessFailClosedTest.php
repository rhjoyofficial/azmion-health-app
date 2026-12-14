<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Settings\SettingsService;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\FlowsFixtures;

// Security review finding 5 (departure B-L2): every freshness window fails closed when its time is missing (null).
// The token idle limit is measured from `last_used_at ?? created_at`; neither readable, or no `expires_at`, refuses.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** One API call with the bearer token, on a fresh guard (as a new HTTP request would be). */
function freshCall(string $token): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson('/api/v1/me/two-factor', ['Authorization' => "Bearer {$token}"]);
}

function freshIdleDays(): int
{
    return (int) app(SettingsService::class)->json('sessions.mobile_idle_days')['patient'];
}

it('refuses and deletes a token issued longer ago than the idle window and never used (finding 5)', function (): void {
    [$token, $deviceId] = FlowsFixtures::appToken(FlowsFixtures::patient());
    expect(DB::table('personal_access_tokens')->where('device_session_id', $deviceId)->value('last_used_at'))->toBeNull();

    $this->clock->advance('P'.(freshIdleDays() + 1).'D');

    freshCall($token)->assertUnauthorized()->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'token_expired');
    expect(FlowsFixtures::tokens($deviceId))->toBe(0);
});

it('lets a never-used token through just inside the idle window', function (): void {
    [$token] = FlowsFixtures::appToken(FlowsFixtures::patient());

    $this->clock->advance('P'.(freshIdleDays() - 1).'D')->advance('PT23H');

    freshCall($token)->assertOk();
});

it('refuses and deletes a token whose last use and creation time are both unreadable (fails closed)', function (): void {
    [$token, $deviceId] = FlowsFixtures::appToken(FlowsFixtures::patient());
    DB::table('personal_access_tokens')->where('device_session_id', $deviceId)->update(['last_used_at' => null, 'created_at' => null]);

    freshCall($token)->assertUnauthorized()->assertJsonPath('code', 'token_expired');
    expect(FlowsFixtures::tokens($deviceId))->toBe(0);
});

it('refuses and deletes a token without an expires_at (no endless token; sanctum.expiration is null)', function (): void {
    [$token, $deviceId] = FlowsFixtures::appToken(FlowsFixtures::patient());
    DB::table('personal_access_tokens')->where('device_session_id', $deviceId)->update(['expires_at' => null]);

    freshCall($token)->assertUnauthorized()->assertJsonPath('code', 'token_expired');
    expect(FlowsFixtures::tokens($deviceId))->toBe(0);
});

it('the step-up window is shut when step_up_at is null on a live device session', function (): void {
    $user = FlowsFixtures::patient();
    $session = FlowsFixtures::webSession($user, Surface::PatientWeb);
    $deviceId = (string) $session[SignInFlow::SESSION_DEVICE];
    DB::table('device_sessions')->where('id', $deviceId)->update(['step_up_at' => null]);
    $this->actingAs($user)->withSession($session);
    session()->put($session);

    expect(app(StepUpGate::class)->isFresh())->toBeFalse();
});

it('the web idle limit signs out a session that has no last-activity time', function (): void {
    $user = FlowsFixtures::patient();
    $session = FlowsFixtures::webSession($user, Surface::PatientWeb);
    unset($session[SignInFlow::SESSION_LAST_ACTIVITY]);

    $this->actingAs($user)->withSession($session)->get('/app')->assertRedirect('/app/sign-in');

    $this->assertGuest();
    expect(DeviceSession::query()->whereKey($session[SignInFlow::SESSION_DEVICE])->value('ended_at'))->not->toBeNull();
});

it('the set-PIN window is shut when enrol_until is null (staff without a PIN asks an admin)', function (): void {
    $doctor = FlowsFixtures::login(['DOC']);
    $doctor->forceFill(['pin_hash' => null])->save();
    UserTwoFactor::query()->where('user_id', $doctor->id)->update(['enrol_until' => null, 'enrol_opened_by' => null]);

    FlowsFixtures::apiSignIn($doctor, 'doctor', pin: null)->assertJsonPath('code', 'ask_admin');
});
