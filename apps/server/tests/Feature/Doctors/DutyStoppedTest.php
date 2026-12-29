<?php

declare(strict_types=1);

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoctorsPagesContract;
use Tests\Support\FlowsFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Browser walk L4: a suspended doctor read "You are not on duty. Choose 'On duty' to start.", and choosing it was refused. The
 * switch is locked and says why, as it does for the other reasons. Who is on duty may always go off: that never locks.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = RosterFixtures::boot();
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
});

/** @return array<string, mixed> the switch of this doctor's page, once it fits the contract */
function wp11r6_switch(Doctor $doctor): array
{
    $user = RosterFixtures::login($doctor);
    test()->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Console));
    $response = test()->withHeaders(SettingsFixtures::inertia())->get('/console/shifts?week=2027-01-11')->assertOk();
    test()->flushHeaders();
    $duty = $response->json('props.duty');
    expect(DoctorsPagesContract::typeMismatches('ShiftsPageProps', array_intersect_key($response->json('props'), array_flip([
        'consentDueUrl', 'week', 'duty', 'shifts', 'swapAsks', 'colleagues', 'supervised', 'seatChoices', 'swapDecisions',
    ]))))->toBe([]);

    return $duty;
}

function wp11r6_suspend(Doctor $doctor): void
{
    DB::table('doctors')->where('id', $doctor->id)->update(['status' => 'suspended', 'is_bookable' => false]);
}

it('says to a suspended doctor that the work is suspended, on a running shift and without one', function (): void {
    wp11r6_suspend($this->duty);
    expect(wp11r6_switch($this->duty))->toMatchArray(['isOnShift' => false, 'blockedBy' => 'suspended', 'setUrl' => null]);

    RosterFixtures::live($this->boss, [$this->duty], '2027-01-15 11:00', '2027-01-15 18:00');
    expect(wp11r6_switch($this->duty))->toMatchArray(['isOnShift' => true, 'availability' => 'off', 'blockedBy' => 'suspended', 'setUrl' => null]);
});

it('says to a doctor whose registration has ended that this is the reason', function (): void {
    RosterFixtures::live($this->boss, [$this->duty], '2027-01-15 11:00', '2027-01-15 18:00');
    DB::table('doctor_credentials')->where('doctor_id', $this->duty->id)->update(['expires_on' => '2027-01-14']);
    expect(DB::table('doctors')->where('id', $this->duty->id)->value('credentials_valid_until'))->toBe('2027-01-14');

    expect(wp11r6_switch($this->duty))->toMatchArray(['isOnShift' => true, 'blockedBy' => 'registration_ended', 'setUrl' => null]);
});

it('leaves the way off open to who is on duty, and locks nothing for a doctor who may work', function (): void {
    $shift = RosterFixtures::live($this->boss, [$this->duty], '2027-01-15 11:00', '2027-01-15 18:00');
    expect(wp11r6_switch($this->duty))->toMatchArray(['availability' => 'off', 'blockedBy' => null]);

    $this->post('/console/duty/status', ['status' => 'available'])->assertStatus(303)->assertSessionHasNoErrors();
    wp11r6_suspend($this->duty);
    expect(RosterFixtures::seat($shift, $this->duty)?->availability)->toBe('available')
        ->and(wp11r6_switch($this->duty))->toMatchArray(['availability' => 'available', 'blockedBy' => null]);
});

it('has words for both reasons in both languages', function (string $reason): void {
    foreach (['en', 'bn'] as $locale) {
        expect(__("roster.duty.blocked.{$reason}", [], $locale))->not->toBe("roster.duty.blocked.{$reason}");
    }
})->with(['suspended', 'registration_ended']);
