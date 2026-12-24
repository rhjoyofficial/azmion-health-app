<?php

declare(strict_types=1);

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\SignIn\Surface;
use Tests\Support\FlowsFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Browser walk L9: the list of colleagues for a swap offered a doctor whose registration ends before the shift, and the
 * request was then refused with words that say no more. Who cannot take any shift of the list is not offered.
 */

beforeEach(function (): void {
    $this->withoutVite();
    RosterFixtures::boot();
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
});

/** @return list<string> the names this doctor may ask in the week of Monday 11 January 2027 */
function wp11r6_colleagues(Doctor $doctor): array
{
    $user = RosterFixtures::login($doctor);
    test()->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Console));
    $page = test()->withHeaders(SettingsFixtures::inertia())->get('/console/shifts?week=2027-01-11')->assertOk();
    test()->flushHeaders();

    return array_column($page->json('props.colleagues'), 'name');
}

it('offers a colleague whose registration lasts to the day of the shift, and none whose ends before', function (): void {
    RosterFixtures::live($this->boss, [$this->duty], '2027-01-17 08:00', '2027-01-17 12:00');
    RosterFixtures::doctor(['DUT'], 'Ends Before', '2027-01-16');
    RosterFixtures::doctor(['DUT'], 'Ends That Day', '2027-01-17');
    RosterFixtures::doctor(['DUT'], 'Lasts', '2027-12-31');

    expect(wp11r6_colleagues($this->duty))->toBe(['Dr. Ends That Day', 'Dr. Lasts']);
});

it('counts the last day of a shift through the night, and not the midnight it ends at', function (string $to, array $names): void {
    RosterFixtures::live($this->boss, [$this->duty], '2027-01-16 20:00', $to);
    RosterFixtures::doctor(['DUT'], 'Ends', '2027-01-16');

    expect(wp11r6_colleagues($this->duty))->toBe($names);
})->with([
    'to the next morning' => ['2027-01-17 02:00', []],
    'to midnight' => ['2027-01-17 00:00', ['Dr. Ends']],
]);
