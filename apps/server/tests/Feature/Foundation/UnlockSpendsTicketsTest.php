<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Actions\UnlockAccount;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\PinHasher;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Support\Facades\DB;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

/*
 * WP-07 round 5 follow-up 2: a lock spends every open ticket that acts on the account (LockAccount::lockNow), and
 * the reset refuses an account that is not active. One ticket was left: one the code step stores in the instant after
 * a lock committed (it read the account as active just before). The lock does not spend it, and after an unlock it
 * still acted: the forgot-PIN ticket reset the PIN, the sign-in ticket signed in. So the unlock spends them too, under
 * the account lock: every kind but the freeze link, which is bound to the replaced number. A spent ticket answers 409
 * ticket_used.
 *
 * The race is stood in for by storing the ticket through the ticket issuer while the account is locked, as the code
 * step does right after the lock commits.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** Lock the account, store a ticket of this kind for it as the code step would just after the lock, then unlock. */
function r5UnlockRaced(User $user, TicketKind $kind, array $state = []): string
{
    $admin = FactorsFixtures::user(['ADM']);
    app(LockAccount::class)->handle($admin, $user->id, 'Reported stolen phone');
    $issued = app(IssueTicket::class)->handle($kind, Surface::PatientApp, (string) $user->refresh()->phone_hash, 'patient', $user->id, state: $state);
    app(UnlockAccount::class)->handle($admin, $user->id, 'Owner verified at the desk');
    expect($user->refresh()->status)->toBe('active');

    return $issued->ticket;
}

it('a forgot-PIN ticket stored just after a lock does not reset the PIN after the unlock', function (): void {
    $user = FlowsFixtures::patient();
    $ticket = r5UnlockRaced($user, TicketKind::PinReset);

    $this->postJson('/api/v1/auth/pin/reset', ['ticket' => $ticket, 'pin' => '739164', 'pin_confirmation' => '739164'])
        ->assertStatus(409)->assertJsonPath('code', 'ticket_used');

    $user->refresh();
    expect(app(PinHasher::class)->check($user->id, FlowsFixtures::PIN, $user->pin_hash))->toBeTrue()
        ->and(app(PinHasher::class)->check($user->id, '739164', $user->pin_hash))->toBeFalse()
        ->and($user->pin_reset_at)->toBeNull()
        ->and(FactorsFixtures::events($user, 'pin_reset'))->toBe([]);
});

it('a sign-in ticket stored just after a lock does not sign in after the unlock', function (): void {
    $user = FlowsFixtures::patient();
    $ticket = r5UnlockRaced($user, TicketKind::SecondStep, ['stage' => 'second_step']);

    $this->postJson('/api/v1/auth/pin/verify', ['ticket' => $ticket, 'pin' => FlowsFixtures::PIN])
        ->assertStatus(409)->assertJsonPath('code', 'ticket_used');

    expect(DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count())->toBe(0)
        ->and(FactorsFixtures::events($user, 'pin_ok'))->toBe([]);
});
