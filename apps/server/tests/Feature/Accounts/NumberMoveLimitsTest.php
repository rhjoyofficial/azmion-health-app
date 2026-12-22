<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;

// The four counters of the guest code of a number move (plan-WP-08 decision 37), one per case: a setting can be changed
// only before the first request of a test, which the two joint cases of NumberMoveCodeTest get wrong.

beforeEach(function (): void {
    AccessFixtures::boot();
});

/** 429 with a time to wait. */
function numberMoveLimited(TestResponse $answer): void
{
    $answer->assertStatus(429)->assertJsonPath('code', 'too_many_attempts');
    expect((int) $answer->headers->get('Retry-After'))->toBeGreaterThan(0);
}

it('limits the send per phone', function (string $side): void {
    MoveFixtures::setting('rate_limits.otp_send', ['per_device' => [50, 60], 'per_ip' => [60, 60], 'per_phone' => [2, 60]]);
    $phone = FlowsFixtures::phone();
    MoveFixtures::sendCode($side, $phone)->assertSuccessful();
    MoveFixtures::sendCode($side, $phone)->assertSuccessful();

    numberMoveLimited(MoveFixtures::sendCode($side, $phone));

    expect(DB::table('otp_codes')->count())->toBe(2);
    MoveFixtures::sendCode($side, FlowsFixtures::phone())->assertSuccessful();
})->with(['web', 'api']);

it('limits the send per address, whatever the phone', function (string $side): void {
    MoveFixtures::setting('rate_limits.otp_send', ['per_device' => [50, 60], 'per_ip' => [2, 60], 'per_phone' => [50, 60]]);
    MoveFixtures::sendCode($side, FlowsFixtures::phone())->assertSuccessful();
    MoveFixtures::sendCode($side, FlowsFixtures::phone())->assertSuccessful();

    numberMoveLimited(MoveFixtures::sendCode($side, FlowsFixtures::phone()));

    expect(DB::table('otp_codes')->count())->toBe(2);
})->with(['web', 'api']);

it('limits the check per phone: even the right code waits', function (string $side): void {
    MoveFixtures::setting('rate_limits.otp_verify', ['per_phone' => [2, 30], 'per_ip' => [60, 60]]);
    $phone = FlowsFixtures::phone();
    MoveFixtures::sendCode($side, $phone);
    $code = (string) FlowsFixtures::code($phone);
    MoveFixtures::verifyCode($side, $phone, MoveFixtures::wrong($code))->assertStatus(422);
    MoveFixtures::verifyCode($side, $phone, MoveFixtures::wrong($code))->assertStatus(422);

    numberMoveLimited(MoveFixtures::verifyCode($side, $phone, $code));

    expect(DB::table('auth_tickets')->count())->toBe(0);
})->with(['web', 'api']);

it('limits the check per address, whatever the phone', function (string $side): void {
    MoveFixtures::setting('rate_limits.otp_verify', ['per_phone' => [50, 30], 'per_ip' => [2, 60]]);
    foreach ([1, 2] as $try) {
        $phone = FlowsFixtures::phone();
        MoveFixtures::sendCode($side, $phone);
        MoveFixtures::verifyCode($side, $phone, MoveFixtures::wrong((string) FlowsFixtures::code($phone)))->assertStatus(422);
    }
    $other = FlowsFixtures::phone();
    MoveFixtures::sendCode($side, $other);

    numberMoveLimited(MoveFixtures::verifyCode($side, $other, (string) FlowsFixtures::code($other)));

    expect(DB::table('auth_tickets')->count())->toBe(0);
})->with(['web', 'api']);

// The web answers a send with a redirect to the page: the web halves of the two send cases above ask for 2xx and are wrong.
it('web: limits the send per phone', function (): void {
    MoveFixtures::setting('rate_limits.otp_send', ['per_device' => [50, 60], 'per_ip' => [60, 60], 'per_phone' => [2, 60]]);
    $phone = FlowsFixtures::phone();
    MoveFixtures::sendCode('web', $phone)->assertStatus(303);
    MoveFixtures::sendCode('web', $phone)->assertStatus(303);

    numberMoveLimited(MoveFixtures::sendCode('web', $phone));

    expect(DB::table('otp_codes')->count())->toBe(2);
    MoveFixtures::sendCode('web', FlowsFixtures::phone())->assertStatus(303);
});

it('web: limits the send per address, whatever the phone', function (): void {
    MoveFixtures::setting('rate_limits.otp_send', ['per_device' => [50, 60], 'per_ip' => [2, 60], 'per_phone' => [50, 60]]);
    MoveFixtures::sendCode('web', FlowsFixtures::phone())->assertStatus(303);
    MoveFixtures::sendCode('web', FlowsFixtures::phone())->assertStatus(303);

    numberMoveLimited(MoveFixtures::sendCode('web', FlowsFixtures::phone()));

    expect(DB::table('otp_codes')->count())->toBe(2);
});
