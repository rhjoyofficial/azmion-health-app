<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\PinHasher;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

/*
 * WP-07 verifier round 5, R5-L2: a ticket is won with a code to one number. After a phone move the account no longer
 * holds that number, and a ticket won on it must not act on the account any more: it is refused with 422
 * ticket_invalid before anything is written, so the ticket is not spent. Round 4 made the finish of a sign-in check
 * this (SignInFlow::nextOrDone); the forgot-PIN ticket (5 minutes) still reset the PIN after the move, and the steps of
 * a sign-in before its finish (the PIN step, a gate) still wrote to the account (a counted wrong PIN, the consent
 * ticks) before the finish refused.
 *
 * Driven through the real routes, as the verifier did (sections j and o of a10): the code to the OLD number first, then
 * the move from the first phone (start and confirm on the API), then the step with the old ticket.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/**
 * The phone move of the account from its first phone through the API (start and confirm), finished.
 *
 * @return array{old: string, new: string, device: string} the device: the first phone's device session (stays signed in)
 */
function r5BindMove(User $user): array
{
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    [$token, $deviceId] = FlowsFixtures::appToken($user);
    $auth = ['Authorization' => "Bearer {$token}"];
    DB::table('device_sessions')->where('id', $deviceId)->update(['step_up_at' => test()->clock->now()]);
    app('auth')->forgetGuards();
    $started = test()->postJson('/api/v1/me/phone-change', ['phone' => $new], $auth)->assertCreated();
    app('auth')->forgetGuards();
    test()->postJson('/api/v1/me/phone-change/'.$started->json('request_id').'/confirm', [
        'ticket' => $started->json('phone_change_ticket'),
        'old_code' => AccountsFlowsFixtures::codeFor($old), 'new_code' => AccountsFlowsFixtures::codeFor($new),
    ], $auth)->assertNoContent();
    app('auth')->forgetGuards();
    expect($user->refresh()->phone_enc)->toBe($new);

    return ['old' => $old, 'new' => $new, 'device' => $deviceId];
}

/** A pin_reset ticket won on the app with a code to this number. */
function r5BindPinResetTicket(string $phone): string
{
    test()->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'app' => 'patient', 'purpose' => 'pin_reset'])->assertStatus(202);

    return (string) test()->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => (string) FlowsFixtures::code($phone), 'purpose' => 'pin_reset'])
        ->assertOk()->assertJsonPath('next_step', 'pin_reset')->json('ticket');
}

/** Nothing of a reset was written: the old PIN still verifies, no pin_reset event, the first phone still signed in, the ticket not spent. */
function r5BindNoReset(User $user, string $device): void
{
    $user->refresh();
    expect(app(PinHasher::class)->check($user->id, FlowsFixtures::PIN, $user->pin_hash))->toBeTrue()
        ->and(app(PinHasher::class)->check($user->id, '739164', $user->pin_hash))->toBeFalse()
        ->and($user->pin_reset_at)->toBeNull()
        ->and(FactorsFixtures::events($user, 'pin_reset'))->toBe([])
        ->and(DB::table('device_sessions')->where('id', $device)->value('revoked_at'))->toBeNull()
        ->and(DB::table('auth_tickets')->where('user_id', $user->id)->where('kind', 'pin_reset')->whereNull('consumed_at')->count())->toBe(1);
}

it('app: a pin_reset ticket won with a code to the old number no longer resets the PIN after a phone move (R5-L2)', function (): void {
    $user = FlowsFixtures::patient();
    $ticket = r5BindPinResetTicket((string) $user->phone_enc);
    $move = r5BindMove($user);

    $this->postJson('/api/v1/auth/pin/reset', ['ticket' => $ticket, 'pin' => '739164', 'pin_confirmation' => '739164'])
        ->assertStatus(422)->assertJsonPath('code', 'ticket_invalid');

    r5BindNoReset($user, $move['device']);
});

it('web: a pin_reset ticket won on the forgot-PIN page with a code to the old number no longer resets the PIN after a phone move (R5-L2)', function (): void {
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    $this->post('/app/pin/forgot/code', ['phone' => $old])->assertRedirect('/app/pin/forgot');
    $this->post('/app/pin/forgot/verify', ['code' => (string) FlowsFixtures::code($old)])->assertRedirect('/app/pin/forgot');
    $move = r5BindMove($user);

    // Posted as the page posts it (an Inertia visit): a refusal comes back as a redirect with the problem for the Alert.
    $this->post('/app/pin/forgot/pin', ['pin' => '739164', 'pin_confirmation' => '739164'], ['X-Inertia' => 'true'])->assertStatus(303);
    $props = $this->get('/app/pin/forgot')->assertOk()->viewData('page')['props'];

    expect($props['problem']['code'] ?? null)->toBe('ticket_invalid')
        ->and($props['step'])->not->toBe('done');
    r5BindNoReset($user, $move['device']);
});

it('app: the PIN step of a sign-in begun with a code to the old number counts no try after a phone move (R5-L2)', function (): void {
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    $this->postJson('/api/v1/auth/otp/request', ['phone' => $old, 'app' => 'patient'])->assertStatus(202);
    $ticket = (string) $this->postJson('/api/v1/auth/otp/verify', ['phone' => $old, 'code' => (string) FlowsFixtures::code($old)])
        ->assertOk()->assertJsonPath('next_step', 'second_step')->json('ticket');
    r5BindMove($user);

    $this->postJson('/api/v1/auth/pin/verify', ['ticket' => $ticket, 'pin' => '000999'])
        ->assertStatus(422)->assertJsonPath('code', 'ticket_invalid');

    expect(FactorsFixtures::events($user, 'pin_failed'))->toBe([])
        ->and(DB::table('auth_tickets')->where('user_id', $user->id)->where('kind', 'second_step')->whereNull('consumed_at')->count())->toBe(1);
});

it('app: a gate of a sign-in begun with a code to the old number writes nothing after a phone move (R5-L2)', function (): void {
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    // The sign-in on the second phone passes its PIN and stops at the consent gate (a new required text).
    AccountsFlowsFixtures::publishNewVersion();
    $ticket = (string) FlowsFixtures::apiSignIn($user)->assertJsonPath('gate', 'consent')->json('ticket');
    // Meanwhile the move from the first phone finishes. Its routes sit behind the consent gate (B-N3), so the move is
    // run by the Actions the API controllers call.
    $new = FlowsFixtures::phone();
    $started = app(StartPhoneChange::class)->handle($user->refresh(), Surface::PatientApp, $new, 'en');
    app(ConfirmPhoneChange::class)->handle($user->refresh(), Surface::PatientApp, $started['ticket'], $started['requestId'],
        AccountsFlowsFixtures::codeFor($old), AccountsFlowsFixtures::codeFor($new), null);
    expect($user->refresh()->phone_enc)->toBe($new);

    $this->postJson('/api/v1/auth/gates/consent', [
        'ticket' => $ticket, 'ticks' => ['signup_required' => true, 'signup_optional' => false], 'versions' => AccountsFlowsFixtures::versions(), 'shownLocale' => 'bn',
    ])->assertStatus(422)->assertJsonPath('code', 'ticket_invalid');

    expect(app(ConsentStatus::class)->isCurrent($user->refresh()))->toBeFalse()
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count())->toBe(0);
});
