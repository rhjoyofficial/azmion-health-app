<?php

declare(strict_types=1);

use App\Modules\Foundation\SignIn\Surface;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\SwapFixtures;

/*
 * The decision about an own request from a page that still had the button (browser walk N2): refused as before, now with the
 * same words as an own seat and not as a bare 403 page. And the row names the doctor who gives the shift up, so that the
 * form does not offer them for it (N16).
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->withUnencryptedCookie('locale', 'en');
    SwapFixtures::boot();
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
    $this->other = RosterFixtures::doctor(['DUT'], 'Other');
    $this->shift = RosterFixtures::live($this->boss, [$this->duty]);
    $this->request = SwapFixtures::ask($this->shift, $this->duty);
});

it('says on the page why the own request stays undecided', function (string $decision): void {
    AccessFixtures::signIn(AccessFixtures::staff(['OPS'], bmdc: $this->duty->bmdc_number));
    $url = "/admin/roster/swap-requests/{$this->request->id}/decision";
    $data = ['decision' => $decision, 'doctor_id' => $this->other->id, 'reason' => 'Mine', 'version' => SwapFixtures::version($this->request)];

    ApplyFixtures::send('POST', $url, $data, from: '/admin/roster?week=2027-01-11&tab=swap_requests')
        ->assertStatus(303)->assertRedirect('/admin/roster?week=2027-01-11&tab=swap_requests');
    expect(ApplyFixtures::errors())->toBe(['form' => 'This is your own record, so another person must decide.']);

    $this->postJson($url, $data)->assertForbidden()->assertJsonPath('code', 'own_record');
    expect($this->request->refresh()->status)->toBe('open')
        ->and(RosterFixtures::seat($this->shift, $this->other))->toBeNull();
})->with(['approve', 'decline']);

it('still hides a request from a doctor who has no part in it', function (): void {
    ApplyFixtures::signIn($this->other);

    $this->postJson("/console/shifts/{$this->shift->id}/swap-requests/{$this->request->id}/decision", ['decision' => 'decline', 'reason' => 'No'])->assertNotFound();
});

it('names the doctor who gives the shift up', function (): void {
    ApplyFixtures::signIn(AccessFixtures::staff(['OPS']), Surface::Admin);

    $row = ApplyFixtures::page('/admin/roster?week=2027-01-11&tab=swap_requests')->assertOk()->json('props.swapRequests.0');

    expect($row['requesterDoctorId'] ?? null)->toBe($this->duty->id);
});
