<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\SignIn\Surface;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\RecoveryFixtures as Recovery;

/*
 * A doctor may switch two-step off (`two_step.roles_may_disable`), and then a known device signs in with the code alone. A
 * number somebody talked an admin into still opens nothing (plan-WP-11 decision 50): the change forgets every device, so the
 * code on the new number is followed by the PIN.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    $this->doctor = Recovery::doctor();
    UserTwoFactor::query()->where('user_id', $this->doctor->user_id)->sole()
        ->forceFill(['enabled' => false, 'disabled_at' => '2027-01-10 06:00:00+00', 'disabled_reason' => 'user'])->save();
    $this->token = FlowsFixtures::trustedDevice($this->doctor->user);
});

/** The code step of the console on the known device, as the browser of the doctor sends it. */
function wp11r4_codeStep(string $token, User $user): void
{
    auth()->logout();
    test()->flushSession();
    test()->withCookie(Surface::trustCookie('doctor'), $token);
    test()->last = FlowsFixtures::webSignIn($user->refresh(), 'console', pin: null);
}

it('lets the known device in by the code alone while the number is the old one', function (): void {
    wp11r4_codeStep($this->token, $this->doctor->user);

    $this->last->assertRedirect('/console');
    expect(auth()->id())->toBe($this->doctor->user_id);
});

it('asks the PIN after the number was moved, on that device and on any other', function (bool $isKnown): void {
    Recovery::change($this->admin, $this->doctor);
    wp11r4_codeStep($isKnown ? $this->token : 'none', $this->doctor->user);

    $this->last->assertRedirect('/console/sign-in/second-step');
    expect(auth()->check())->toBeFalse();
    $this->post('/console/sign-in/second-step', ['pin' => FactorsFixtures::OTHER_PIN]);
    expect(auth()->check())->toBeFalse();
    $this->post('/console/sign-in/second-step', ['pin' => FactorsFixtures::PIN])->assertRedirect('/console');
    expect(auth()->id())->toBe($this->doctor->user_id);
})->with(['the device it knew' => [true], 'another one' => [false]]);
