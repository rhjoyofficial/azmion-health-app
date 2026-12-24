<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\SettingsFixtures;
use Tests\Support\SwapFixtures;

/*
 * Nobody decides about themselves (plan-WP-11 decisions 21 and 45), on either side of a swap: not the doctor who gives the
 * seat away, and not the one who gets it. One person may hold a staff login that plans and a doctor login that works.
 */

beforeEach(function (): void {
    $this->withoutVite();
    SwapFixtures::boot();
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
    $this->other = RosterFixtures::doctor(['DUT'], 'Other');
    $this->third = RosterFixtures::doctor(['DUT'], 'Third');
    $this->shift = RosterFixtures::live($this->boss, [$this->duty]);
    $this->row = function (User $staff): array {
        AccessFixtures::signIn($staff);
        $row = $this->withHeaders(SettingsFixtures::inertia())->get('/admin/roster?week=2027-01-11&tab=swap_requests')->assertOk()->json('props.swapRequests.0');
        $this->flushHeaders();

        return $row;
    };
});

/** A staff login that plans, of the same person as this doctor. */
function wp11r4_planner(Doctor $doctor, string $sameBy): User
{
    if ($sameBy === 'bmdc') {
        return AccessFixtures::staff(['OPS'], bmdc: $doctor->bmdc_number);
    }
    $staff = AccessFixtures::staff(['OPS']);
    DB::update("UPDATE users SET phone_hash = sha256('one person'), phone_enc = ? WHERE id IN (?, ?)", [Crypt::encryptString('+8801300000077'), $staff->id, $doctor->user_id]);

    return $staff->refresh();
}

it('refuses the planner who would get the seat, named by the one who asks', function (string $sameBy, string $decision): void {
    $request = SwapFixtures::accepted($this->shift, $this->duty, $this->other);
    AccessFixtures::signIn(wp11r4_planner($this->other, $sameBy));

    $this->postJson("/admin/roster/swap-requests/{$request->id}/decision", ['decision' => $decision, 'reason' => 'Fits me', 'version' => SwapFixtures::version($request)])
        ->assertForbidden()->assertJsonPath('code', 'own_record');
    expect($request->refresh()->status)->toBe('open')
        ->and(RosterFixtures::seat($this->shift, $this->duty))->not->toBeNull()
        ->and(RosterFixtures::seat($this->shift, $this->other))->toBeNull();
})->with(['the same registration number' => 'bmdc', 'the same phone' => 'phone'])->with(['approve', 'decline']);

it('refuses the planner who puts themselves into an open request, and lets them name somebody else', function (): void {
    $request = SwapFixtures::ask($this->shift, $this->duty);
    AccessFixtures::signIn(wp11r4_planner($this->other, 'bmdc'));
    $send = fn (Doctor $to) => $this->postJson("/admin/roster/swap-requests/{$request->id}/decision",
        ['decision' => 'approve', 'doctor_id' => $to->id, 'reason' => 'Fits', 'version' => SwapFixtures::version($request)]);

    $send($this->other)->assertForbidden()->assertJsonPath('code', 'own_record');
    expect($request->refresh()->status)->toBe('open');
    $send($this->third)->assertStatus(303);
    expect(RosterFixtures::seat($this->shift, $this->third))->not->toBeNull();
});

it('still refuses the one who gives the seat away', function (): void {
    $request = SwapFixtures::accepted($this->shift, $this->duty, $this->other);

    expect(fn () => SwapFixtures::approve(wp11r4_planner($this->duty, 'phone'), $request))->toThrow(AuthorizationException::class);
});

it('has no button for the planner on either side, and one for everybody else', function (): void {
    SwapFixtures::accepted($this->shift, $this->duty, $this->other);

    expect(($this->row)(wp11r4_planner($this->other, 'bmdc'))['decideUrl'])->toBeNull()
        ->and(($this->row)(wp11r4_planner($this->duty, 'bmdc'))['decideUrl'])->toBeNull()
        ->and(($this->row)(AccessFixtures::staff(['OPS']))['decideUrl'])->not->toBeNull();
});
