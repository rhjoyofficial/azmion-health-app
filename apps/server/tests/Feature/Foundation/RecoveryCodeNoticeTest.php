<?php

declare(strict_types=1);

use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\RecoveryCodes;
use Illuminate\Testing\TestResponse;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

// plan-WP-07 decision 14 (verifier round 1, LOW 4): after a recovery-code sign-in the first signed-in page carries
// the shared prop `notices.recoveryCodeUsed` (the codes left) once, so it shows "Set up your authenticator again".
// Not Inertia's page flash: R2 keeps that name for it, and a gate page in between would spend it.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    $this->user = FlowsFixtures::login(['OPS'], method: 'totp');
    $codes = RecoveryCodes::generate($this->user->id);
    UserTwoFactor::query()->where('user_id', $this->user->id)->sole()->forceFill(['recovery_codes_enc' => $codes['stored']])->save();
    $this->codes = $codes['plain'];
});

/** The web sign-in at /admin up to the second step, which is answered with $answer. */
function recoveryNoticeSignIn(object $test, array $answer): TestResponse
{
    FlowsFixtures::webSignIn($test->user, 'admin', pin: null)->assertRedirect('/admin/sign-in/second-step');

    return $test->post('/admin/sign-in/second-step', $answer);
}

/** @return array<string, mixed> */
function recoveryNoticeProp(TestResponse $response): mixed
{
    return $response->assertOk()->viewData('page')['props']['notices'];
}

it('shares notices.recoveryCodeUsed with the codes left on the first page after a recovery-code sign-in, once', function (): void {
    recoveryNoticeSignIn($this, ['recovery_code' => $this->codes[2]])->assertRedirect('/admin');

    expect(recoveryNoticeProp($this->get('/admin')))->toBe(['recoveryCodeUsed' => 7])
        ->and(recoveryNoticeProp($this->get('/admin')))->toBe(['recoveryCodeUsed' => null]);
});

it('shares nothing after an authenticator sign-in', function (): void {
    recoveryNoticeSignIn($this, ['code' => FactorsFixtures::totpCode()])->assertRedirect('/admin');

    expect(recoveryNoticeProp($this->get('/admin')))->toBe(['recoveryCodeUsed' => null]);
});

it('keeps the notice across a redirect in between and shows it on the first signed-in page', function (): void {
    recoveryNoticeSignIn($this, ['recovery_code' => $this->codes[0]])->assertRedirect('/admin');

    // The sign-in page answers a signed-in user with a redirect home: no page was shown, the notice stays.
    $this->get('/admin/sign-in');

    expect(recoveryNoticeProp($this->get('/admin')))->toBe(['recoveryCodeUsed' => 7]);
});
