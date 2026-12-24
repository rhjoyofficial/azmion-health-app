<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\SignIn\Surface;
use Tests\Support\FlowsFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\SettingsFixtures;
use Tests\Support\SwapFixtures;

/*
 * Browser walk L9: the list of colleagues for a hand-over holds a doctor whose registration ends before the shift. It stays so:
 * a list that followed the shifts of a week would tell, by turning the weeks, when the registration of a colleague ends. Who
 * cannot take the shift is refused when they are asked, with words that name the way on and never the reason.
 */

beforeEach(function (): void {
    $this->withoutVite();
    RosterFixtures::boot();
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
});

/** @return list<string> the names this doctor may ask, on the page of the week of this Monday */
function wp11r6_colleagues(Doctor $doctor, string $monday): array
{
    $user = RosterFixtures::login($doctor);
    test()->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Console));
    $page = test()->withHeaders(SettingsFixtures::inertia())->get("/console/shifts?week={$monday}")->assertOk();
    test()->flushHeaders();

    return array_column($page->json('props.colleagues'), 'name');
}

it('shows the same names in every week, so the weeks do not tell when a registration ends', function (): void {
    RosterFixtures::live($this->boss, [$this->duty], '2027-01-17 08:00', '2027-01-17 12:00');
    RosterFixtures::live($this->boss, [$this->duty], '2027-01-26 08:00', '2027-01-26 12:00');
    RosterFixtures::doctor(['DUT'], 'Ends Between', '2027-01-20');
    RosterFixtures::doctor(['DUT'], 'Ended', '2027-01-14');
    RosterFixtures::doctor(['DUT'], 'Lasts', '2027-12-31');

    expect(wp11r6_colleagues($this->duty, '2027-01-11'))->toBe(['Dr. Ends Between', 'Dr. Lasts'])
        ->and(wp11r6_colleagues($this->duty, '2027-01-25'))->toBe(['Dr. Ends Between', 'Dr. Lasts']);
});

it('refuses the colleague whose registration ends before the shift, and says nothing of the reason', function (): void {
    $shift = RosterFixtures::live($this->boss, [$this->duty], '2027-01-26 08:00', '2027-01-26 12:00');
    $ends = RosterFixtures::doctor(['DUT'], 'Ends Between', '2027-01-20');

    expect(RosterFixtures::refused(fn () => SwapFixtures::ask($shift, $this->duty, $ends)))->toBe(['colleague_not_available', 422, []]);
});

it('names the way on and not the reason', function (string $key, string $locale, string $another): void {
    app()->setLocale($locale);

    expect(Words::get($key))->toContain($another)
        ->not->toMatch('/registration|BMDC|approved|suspend|রেজিস্ট্রেশন|বিএমডিসি|মেয়াদ|অনুমোদ|স্থগিত/iu');
})->with(['roster.problem.doctor_not_available', 'roster_swaps.problem.colleague_not_available'])->with([
    'en' => ['en', 'Choose another'],
    'bn' => ['bn', 'বেছে নিন'],
]);
