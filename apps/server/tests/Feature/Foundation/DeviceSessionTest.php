<?php

declare(strict_types=1);

use App\Core\Database\Casts\Bytea;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Actions\ResetPin;
use App\Modules\Foundation\Actions\ResetSecondStep;
use App\Modules\Foundation\Actions\RevokeDeviceSession;
use App\Modules\Foundation\Actions\SignOutOtherDevices;
use App\Modules\Foundation\Actions\StartDeviceSession;
use App\Modules\Foundation\Actions\TrustDevice;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

// plan-WP-07 decisions 21 and 22, R2, R4: device sessions, the trust cookie, revoking a device.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

it('a web sign-in starts a trusted device session and sets the encrypted trust cookie of the account kind (decision 21)', function (): void {
    $user = FlowsFixtures::patient();

    $answer = FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');

    $row = DeviceSession::query()->where('user_id', $user->id)->sole();
    expect($row->getAttribute('app'))->toBe('web')
        ->and($row->getAttribute('trusted_at'))->not->toBeNull()
        ->and($row->getAttribute('second_step_at'))->not->toBeNull()
        ->and($row->getAttribute('device_name'))->toBeString();
    $cookie = collect($answer->headers->getCookies())->first(fn ($c) => $c->getName() === 'dorodi_device_patient');
    expect($cookie)->not->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and(strtolower((string) $cookie->getSameSite()))->toBe('lax')
        ->and($cookie->getExpiresTime() - $this->clock->now()->getTimestamp())->toBeGreaterThan(399 * 86400)
        // EncryptCookies: the browser never holds the token in clear.
        ->and(hash('sha256', (string) $cookie->getValue(), true))->not->toBe($row->getAttribute('trust_token_hash'));
    $this->assertAuthenticatedAs($user);
});

it('a known device of the same user is resumed, not duplicated, and its trust token is rotated (R4)', function (): void {
    $user = FlowsFixtures::patient();
    $token = FlowsFixtures::trustedDevice($user);
    $row = DeviceSession::query()->where('user_id', $user->id)->sole();
    $request = Request::create('/app/sign-in/verify', 'POST', [], ['dorodi_device_patient' => $token]);

    [$session, $new] = app(StartDeviceSession::class)->handle($user, DeviceInfo::fromRequest($request, Surface::PatientWeb), true);
    $rotated = app(TrustDevice::class)->handle($session);

    expect($new)->toBeFalse()
        ->and($session->getKey())->toBe($row->getKey())
        ->and($session->refresh()->getAttribute('ended_at'))->toBeNull()
        ->and($rotated)->not->toBe($token)
        ->and($session->getAttribute('trust_token_hash'))->toBe(hash('sha256', $rotated, true))
        ->and(DeviceSession::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('another user\'s trust token, a revoked row or another app never counts as a known device (decision 21)', function (): void {
    $user = FlowsFixtures::patient();
    $other = FlowsFixtures::patient();
    $foreign = FlowsFixtures::trustedDevice($other);
    $appToken = FlowsFixtures::trustedDevice($user, 'patient_app');
    $revoked = FlowsFixtures::trustedDevice($user);
    DB::table('device_sessions')->where('trust_token_hash', Bytea::literal(hash('sha256', $revoked, true)))->update(['revoked_at' => now()]);
    $starter = app(StartDeviceSession::class);

    foreach ([$foreign, $appToken, $revoked, 'not-a-token'] as $token) {
        $request = Request::create('/', 'POST', [], ['dorodi_device_patient' => $token]);
        expect($starter->knownRow($user, DeviceInfo::fromRequest($request, Surface::PatientWeb)))->toBeNull();
    }
});

it('a new device of an account with other live devices sends security.new_sign_in and writes new_device', function (): void {
    $user = FlowsFixtures::patient();
    FactorsFixtures::device($user, current: false);

    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');

    expect(FactorsFixtures::events($user, 'new_device'))->toHaveCount(1)
        ->and(DB::table('notifications')->where('user_id', $user->id)->where('template_key', 'security.new_sign_in')->count())->toBe(1);
});

it('revoking one own device deletes its tokens, clears push and voip tokens and the trust (R2)', function (): void {
    $user = FlowsFixtures::patient();
    [, $deviceId] = FlowsFixtures::appToken($user);
    DB::table('device_sessions')->where('id', $deviceId)->update(['push_token_enc' => encrypt('push'), 'voip_token_enc' => encrypt('voip')]);

    app(RevokeDeviceSession::class)->handle($user, $deviceId);

    $row = DB::table('device_sessions')->where('id', $deviceId)->first();
    expect(FlowsFixtures::tokens($deviceId))->toBe(0)
        ->and($row->revoked_at)->not->toBeNull()
        ->and($row->push_token_enc)->toBeNull()
        ->and($row->voip_token_enc)->toBeNull()
        ->and($row->trust_token_hash)->toBeNull()
        ->and(FactorsFixtures::events($user, 'device_revoked'))->toHaveCount(1)
        ->and(FactorsFixtures::audits($deviceId))->toContain('device_session.revoked');
});

it('another user\'s device id is 404 and changes nothing', function (): void {
    $user = FlowsFixtures::patient();
    $other = FlowsFixtures::patient();
    [, $deviceId] = FlowsFixtures::appToken($other);

    expect(fn () => app(RevokeDeviceSession::class)->handle($user, $deviceId))->toThrow(ModelNotFoundException::class)
        ->and(FlowsFixtures::tokens($deviceId))->toBe(1);
});

it('every revoke path kills a live app token (R2)', function (string $path): void {
    $doctorSide = $path === 'second step reset';
    $user = $doctorSide ? FlowsFixtures::login(['DOC']) : FlowsFixtures::patient();
    $surface = $doctorSide ? Surface::DoctorApp : Surface::PatientApp;
    [$token, $deviceId] = FlowsFixtures::appToken($user, $surface);
    [, $keepId] = FlowsFixtures::appToken($user, $surface);
    $this->getJson('/api/v1/me/two-factor', ['Authorization' => "Bearer {$token}"])->assertOk();
    app('auth')->forgetGuards();

    match ($path) {
        'sign out one' => app(RevokeDeviceSession::class)->handle($user, $deviceId),
        'sign out others' => app(SignOutOtherDevices::class)->handle($user, $keepId),
        'pin reset' => app(ResetPin::class)->handle($user, '927361', '927361', $keepId),
        'lock' => app(LockAccount::class)
            ->handle(FactorsFixtures::user(['ADM']), $user->id, 'Reported as stolen'),
        'second step reset' => app(ResetSecondStep::class)->handle(FactorsFixtures::user(['ADM']), $user, 'Lost phone'),
    };

    expect(FlowsFixtures::tokens($deviceId))->toBe(0);
    $this->getJson('/api/v1/me/two-factor', ['Authorization' => "Bearer {$token}"])
        ->assertStatus(401)->assertJsonPath('code', 'token_revoked');
})->with(['sign out one', 'sign out others', 'pin reset', 'lock', 'second step reset']);

it('sign-out ends the device session but keeps the trust (R4), and clears the Inertia history (R20)', function (): void {
    $user = FlowsFixtures::patient();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    $row = DeviceSession::query()->where('user_id', $user->id)->sole();

    $this->post('/sign-out')->assertRedirect('/app/sign-in');

    $row->refresh();
    expect($row->getAttribute('ended_at'))->not->toBeNull()
        ->and($row->getAttribute('revoked_at'))->toBeNull()
        ->and($row->getAttribute('trust_token_hash'))->not->toBeNull()
        ->and(session('inertia.clear_history'))->toBeTrue();
    $this->assertGuest();
});

it('a signed-in browser whose device session was revoked elsewhere is signed out on its next page', function (): void {
    $user = FlowsFixtures::patient();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    $row = DeviceSession::query()->where('user_id', $user->id)->sole();
    app(RevokeDeviceSession::class)->handle($user, (string) $row->getKey());

    $this->get('/app/settings/security')->assertRedirect('/app/sign-in');
    $this->assertGuest();
});

it('the device list shows own non-revoked rows only, never a token or a full IP; DELETE another user\'s id is 404', function (): void {
    $user = FlowsFixtures::patient();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    $other = FlowsFixtures::patient();
    [, $foreignId] = FlowsFixtures::appToken($other);

    $page = $this->get('/app/settings/devices')->assertOk();
    $devices = $page->viewData('page')['props']['devices'];
    expect($devices)->toHaveCount(1)
        ->and($devices[0]['isThisDevice'])->toBeTrue()
        ->and($devices[0]['ipMasked'])->toEndWith('.x')
        ->and(json_encode($page->viewData('page')))->not->toContain('trust_token');

    $this->delete("/app/settings/devices/{$foreignId}")->assertNotFound();
    expect(FlowsFixtures::tokens($foreignId))->toBe(1);
});

it('sign out others keeps this browser and revokes the rest (R2)', function (): void {
    $user = FlowsFixtures::patient();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    [, $appDevice] = FlowsFixtures::appToken($user);

    $this->post('/app/settings/devices/sign-out-others')->assertRedirect();

    expect(FlowsFixtures::tokens($appDevice))->toBe(0)
        ->and(DeviceSession::query()->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(1);
    $this->get('/app/settings/security')->assertOk();
});

it('the API device list pages and refuses another user\'s device (404)', function (): void {
    $user = FlowsFixtures::patient();
    [$token] = FlowsFixtures::appToken($user);
    FlowsFixtures::appToken($user);
    FlowsFixtures::appToken($user);
    [, $foreignId] = FlowsFixtures::appToken(FlowsFixtures::patient());
    $auth = ['Authorization' => "Bearer {$token}"];

    $this->getJson('/api/v1/me/devices?per_page=2', $auth)->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('meta.has_more', true);
    app('auth')->forgetGuards(); // a new HTTP request: the token is authenticated (and its last use read) again
    $this->deleteJson("/api/v1/me/devices/{$foreignId}", [], $auth)->assertNotFound();
});
