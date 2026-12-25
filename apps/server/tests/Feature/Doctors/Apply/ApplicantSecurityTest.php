<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Support\ApplyFixtures;
use Tests\Support\FactorsFixtures;

/*
 * The security page of an applicant (browser walk N13): each new sign-in sends them a notice "sign that device out", so the
 * page has to open. Own devices and own PIN, and nothing else of the page.
 */

beforeEach(function (): void {
    ApplyFixtures::boot();
    $this->user = ApplyFixtures::signIn(ApplyFixtures::applicant('applied'));
    $this->here = DeviceSession::query()->where('user_id', $this->user->id)->sole();
});

/** Another browser on which the same login is signed in. */
function wp11r6_other_device(User $user): DeviceSession
{
    return DeviceSession::factory()->create(['user_id' => $user->id, 'app' => 'web', 'platform' => 'web', 'device_name' => 'Firefox']);
}

it('shows an applicant the own devices and the way to a new PIN', function (string $url): void {
    $other = wp11r6_other_device($this->user);
    $foreign = wp11r6_other_device(ApplyFixtures::applicant()->user);

    $page = ApplyFixtures::page($url)->assertOk();

    expect($page->json('component'))->toBe('console/settings/security')
        ->and(array_column($page->json('props.devices'), 'id'))->toEqualCanonicalizing([$this->here->id, $other->id])->not->toContain($foreign->id)
        ->and($page->json('props.actions.changePin'))->toBe('/console/settings/pin')
        ->and($page->json("props.actions.revokeDevice.{$other->id}"))->toBe("/console/settings/devices/{$other->id}")
        ->and($page->json('props.actions.signOutOthers'))->toBe('/console/settings/devices/sign-out-others');
})->with(['/console/settings/security', '/console/settings/devices']);

it('offers an applicant nothing that the routes refuse', function (): void {
    $actions = ApplyFixtures::page('/console/settings/security')->assertOk()->json('props.actions');

    foreach (['disableTwoStep', 'enableTwoStep', 'enableTwoStepCode', 'startPhoneChange', 'totpStart', 'totpConfirm', 'recoveryCodes', 'switchToPin'] as $action) {
        expect($actions[$action])->toBeNull($action);
    }
});

it('lets an applicant sign one other device out, and all of them', function (): void {
    $first = wp11r6_other_device($this->user);
    $second = wp11r6_other_device($this->user);
    $foreign = wp11r6_other_device(ApplyFixtures::applicant()->user);

    ApplyFixtures::send('DELETE', "/console/settings/devices/{$foreign->id}")->assertNotFound();
    ApplyFixtures::send('DELETE', "/console/settings/devices/{$first->id}")->assertStatus(303);
    expect($first->refresh()->revoked_at)->not->toBeNull()->and($second->refresh()->revoked_at)->toBeNull();

    ApplyFixtures::send('POST', '/console/settings/devices/sign-out-others')->assertStatus(303);
    expect($second->refresh()->revoked_at)->not->toBeNull()
        ->and($this->here->refresh()->revoked_at)->toBeNull()
        ->and($foreign->refresh()->revoked_at)->toBeNull();
});

it('changes the PIN of an applicant only with the old one', function (): void {
    $before = $this->user->refresh()->pin_hash;
    $send = fn (string $old) => ApplyFixtures::send('PUT', '/console/settings/pin',
        ['current_pin' => $old, 'pin' => '739164', 'pin_confirmation' => '739164'], from: '/console/settings/security');

    $send(FactorsFixtures::OTHER_PIN);
    expect($this->user->refresh()->pin_hash)->toBe($before);
    $send(FactorsFixtures::PIN)->assertStatus(303);
    expect($this->user->refresh()->pin_hash)->not->toBe($before);
});

it('keeps the rest of the security settings closed to an applicant', function (string $method, string $url): void {
    Cache::flush();

    ApplyFixtures::send($method, $url)->assertForbidden();
})->with([
    ['POST', '/console/settings/two-step/disable'], ['POST', '/console/settings/two-step/enable'], ['POST', '/console/settings/two-step/code'],
    ['POST', '/console/settings/totp'], ['POST', '/console/settings/totp/confirm'], ['POST', '/console/settings/recovery-codes'],
    ['POST', '/console/settings/second-step-method'], ['POST', '/console/settings/phone'], ['POST', '/step-up'],
    ['PUT', '/console/account/preferences'],
]);

it('opens the page to no other login without a key', function (string $kind, Surface $surface, string $prefix): void {
    ApplyFixtures::signIn(FactorsFixtures::user([], kind: $kind), $surface);

    foreach (['GET' => 'devices', 'PUT' => 'pin', 'DELETE' => 'devices/'.Str::uuid7(), 'POST' => 'devices/sign-out-others'] as $method => $page) {
        ApplyFixtures::send($method, "/{$prefix}/settings/{$page}")->assertForbidden();
    }
})->with([
    'a patient login without a role' => ['patient', Surface::PatientWeb, 'app'],
    'a staff login without a role' => ['staff', Surface::Admin, 'admin'],
]);

it('leaves a doctor with a role the whole page', function (): void {
    ApplyFixtures::signIn(ApplyFixtures::doctor());

    $actions = ApplyFixtures::page('/console/settings/security')->assertOk()->json('props.actions');

    expect($actions)->each->not->toBeNull();
});
