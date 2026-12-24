<?php

declare(strict_types=1);

use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\SettingsFixtures;
use Tests\Support\SwapFixtures;

/*
 * The roster names doctors, their hours and why somebody gives a shift away: no browser and no proxy keeps such an answer,
 * as with the other pages of the doctors (plan-WP-11, review R9; the review R4 of the duty part, L9).
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = SwapFixtures::boot();
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
    $this->shift = RosterFixtures::live($this->boss, [$this->duty]);
    $this->request = SwapFixtures::ask($this->shift, $this->duty, note: 'Ill');
});

it('answers the roster and its swap requests with no-store', function (string $query): void {
    AccessFixtures::signIn(AccessFixtures::staff(['OPS']));
    $answer = $this->withHeaders(SettingsFixtures::inertia())->get("/admin/roster?week=2027-01-11{$query}")->assertOk();

    expect($answer->headers->get('Cache-Control'))->toContain('no-store');
})->with(['the week' => '', 'the swap requests' => '&tab=swap_requests']);

it('answers the own shifts of DC-18 with no-store', function (): void {
    $user = RosterFixtures::login($this->boss);
    $this->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Console));
    $answer = $this->withHeaders(SettingsFixtures::inertia())->get('/console/shifts?week=2027-01-11')->assertOk();

    expect($answer->headers->get('Cache-Control'))->toContain('no-store');
});

it('answers a decision that is refused with no-store too', function (): void {
    AccessFixtures::signIn(AccessFixtures::staff(['OPS']));
    $answer = $this->postJson("/admin/roster/swap-requests/{$this->request->id}/decision", ['decision' => 'approve', 'reason' => 'Fits', 'version' => SwapFixtures::version($this->request)])->assertUnprocessable();

    expect($answer->headers->get('Cache-Control'))->toContain('no-store');
});

it('answers the shifts and the switch of the app with no-store', function (string $method, string $path, array $body): void {
    $token = FlowsFixtures::bareToken(RosterFixtures::login($this->duty), ['app:doctor']);
    $this->clock->set('2027-01-17 03:00:00');
    $answer = $this->withToken($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid7()])->json($method, "/api/v1/{$path}", $body)->assertOk();

    expect($answer->headers->get('Cache-Control'))->toContain('no-store');
})->with(['the shifts' => ['GET', 'doctor/me/shifts', []], 'the switch' => ['POST', 'duty/status', ['status' => 'available']]]);
