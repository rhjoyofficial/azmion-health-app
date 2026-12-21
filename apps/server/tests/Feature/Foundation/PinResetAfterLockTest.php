<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Actions\UnlockAccount;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\PinHasher;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

/*
 * WP-07 round 5 follow-up (found with R5-L2): a forgot-PIN ticket won BEFORE the account was locked by staff or frozen
 * by the owner's "this was not me" link still reset the PIN after it. The lock voided only phone move tickets, and the
 * reset never looked at the account's status. A stolen-SIM holder could set a PIN of their own on a frozen account and
 * wait there until an admin unlocks it.
 *
 * Now: a lock (staff or freeze link) spends every open ticket that acts on the account (pin_reset, second_step,
 * phone_change), never the freeze link itself, which is bound to the replaced number. A spent ticket answers 409
 * ticket_used (ConsumeTicket::find, the same answer as a phone move ticket spent by the freeze link), also after an
 * unlock. And the reset reads the account under its lock: an account that is not active is refused with 423
 * account_locked (the answer of every sign-in step for such an account) before anything is written. A lock by too
 * many wrong PINs is not one of these: the account stays active and the forgot-PIN reset is the way out of it
 * (PinResetTest).
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** A pin_reset ticket won on the app with a code to this number. */
function r5LockPinResetTicket(string $phone): string
{
    test()->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'app' => 'patient', 'purpose' => 'pin_reset'])->assertStatus(202);

    return (string) test()->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => (string) FlowsFixtures::code($phone), 'purpose' => 'pin_reset'])
        ->assertOk()->assertJsonPath('next_step', 'pin_reset')->json('ticket');
}

/** The new PIN through the real route. */
function r5LockReset(string $ticket): TestResponse
{
    return test()->postJson('/api/v1/auth/pin/reset', ['ticket' => $ticket, 'pin' => '739164', 'pin_confirmation' => '739164']);
}

/** Nothing of a reset was written: the old PIN still verifies, the new one does not, no pin_reset event or audit row. */
function r5LockNoReset(User $user): void
{
    $user->refresh();
    expect(app(PinHasher::class)->check($user->id, FlowsFixtures::PIN, $user->pin_hash))->toBeTrue()
        ->and(app(PinHasher::class)->check($user->id, '739164', $user->pin_hash))->toBeFalse()
        ->and($user->pin_reset_at)->toBeNull()
        ->and(FactorsFixtures::events($user, 'pin_reset'))->toBe([])
        ->and(FactorsFixtures::audits($user->id))->not->toContain('pin.reset');
}

it('a forgot-PIN ticket won before a staff lock is spent by the lock: refused, and still refused after the unlock', function (): void {
    $admin = FactorsFixtures::user(['ADM']);
    $user = FlowsFixtures::patient();
    $ticket = r5LockPinResetTicket((string) $user->phone_enc);

    app(LockAccount::class)->handle($admin, $user->id, 'Reported stolen phone');
    r5LockReset($ticket)->assertStatus(409)->assertJsonPath('code', 'ticket_used');
    r5LockNoReset($user);

    app(UnlockAccount::class)->handle($admin, $user->id, 'Owner verified at the desk');
    r5LockReset($ticket)->assertStatus(409)->assertJsonPath('code', 'ticket_used');
    r5LockNoReset($user);
});

it('a forgot-PIN ticket won on the new number before the owner\'s freeze link is spent by the freeze', function (): void {
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    $started = app(StartPhoneChange::class)->handle($user, Surface::PatientApp, $new, 'bn');
    app(ConfirmPhoneChange::class)->handle($user, Surface::PatientApp, $started['ticket'], $started['requestId'],
        AccountsFlowsFixtures::codeFor($old), AccountsFlowsFixtures::codeFor($new), null);
    $freeze = (string) AccountsFlowsFixtures::freezeToken($old);

    $ticket = r5LockPinResetTicket($new);
    $this->post("/freeze/{$freeze}")->assertOk()->assertInertia(fn ($page) => $page->where('state', 'done'));
    expect($user->refresh()->status)->toBe('locked');

    r5LockReset($ticket)->assertStatus(409)->assertJsonPath('code', 'ticket_used');
    r5LockNoReset($user);
    expect($user->status)->toBe('locked');
});

it('a lock spends every open ticket that acts on the account, and leaves the freeze link alone', function (): void {
    $admin = FactorsFixtures::user(['ADM']);
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    $started = app(StartPhoneChange::class)->handle($user, Surface::PatientApp, $new, 'bn');
    app(ConfirmPhoneChange::class)->handle($user, Surface::PatientApp, $started['ticket'], $started['requestId'],
        AccountsFlowsFixtures::codeFor($old), AccountsFlowsFixtures::codeFor($new), null);
    $user->refresh();

    r5LockPinResetTicket($new);
    $this->postJson('/api/v1/auth/otp/request', ['phone' => $new])->assertStatus(202);
    $this->postJson('/api/v1/auth/otp/verify', ['phone' => $new, 'code' => (string) FlowsFixtures::code($new)])->assertJsonPath('next_step', 'second_step');
    app(StartPhoneChange::class)->handle($user, Surface::PatientApp, FlowsFixtures::phone(), 'bn');

    $open = fn (): array => DB::table('auth_tickets')->where('user_id', $user->id)->whereNull('consumed_at')
        ->orderBy('kind')->pluck('kind')->all();
    expect($open())->toBe(['freeze', 'phone_change', 'pin_reset', 'second_step']);

    app(LockAccount::class)->handle($admin, $user->id, 'Reported stolen phone');

    expect($open())->toBe(['freeze']);
});

it('the reset reads the account under its lock: an account locked after its ticket was won is refused, nothing written', function (): void {
    $user = FlowsFixtures::patient();
    [, $deviceId] = FlowsFixtures::appToken($user);
    $ticket = r5LockPinResetTicket((string) $user->phone_enc);
    // A staff lock that commits between the code check and the ticket being stored: the ticket is not spent by it.
    DB::table('users')->where('id', $user->id)->update(['status' => 'locked']);

    r5LockReset($ticket)->assertStatus(423)->assertJsonPath('code', 'account_locked');

    r5LockNoReset($user);
    expect(DB::table('device_sessions')->where('id', $deviceId)->value('revoked_at'))->toBeNull()
        ->and(DB::table('auth_tickets')->where('user_id', $user->id)->where('kind', 'pin_reset')->whereNull('consumed_at')->count())->toBe(1);
});
