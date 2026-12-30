<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\ReferralFixtures as R;

uses(RefreshDatabase::class);

/* What the patient's side sees of a referral (plan-WP-12 decision 43, PA-38): who asks, for whom, why, and until when it can be answered. */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->from = CalendarFixtures::doctor();
    $this->to = CalendarFixtures::doctor();
    DB::table('doctors')->where('id', $this->from)->update(['title' => 'Dr.', 'full_name' => 'Farhana Haque']);
    DB::table('doctors')->where('id', $this->to)->update(['title' => 'Dr.', 'full_name' => 'Nasrin Jahan']);
    $this->consult = R::over($this->user, $this->person, $this->from);
    $this->referral = R::waits($this->consult, $this->to);
    $this->base = "/app/people/{$this->person->id}/referrals";
    $this->open = function (string $url, ?User $viewer = null): array {
        PeopleFixtures::web($viewer ?? $this->user);

        return PeopleFixtures::page($url);
    };
});

it('shows one referral with who, whom, why and the text of the yes', function (): void {
    [$component, $props] = ($this->open)("{$this->base}/{$this->referral->id}");

    expect($component)->toBe('patient/referrals/show')
        ->and(BookingPagesContract::mismatchesFor($component, $props))->toBe([])
        ->and($props['referral'])->toBe([
            'kind' => 'referral', 'from' => 'Dr. Farhana Haque', 'toDoctor' => 'Dr. Nasrin Jahan', 'toSpeciality' => null,
            'askedAt' => $this->referral->created_at->toIso8601ZuluString(), 'until' => '2027-02-14T06:00:00Z', 'state' => 'waiting',
        ])
        ->and($props['reason'])->toBe(R::REASON)
        ->and($props['text']['version'])->toBe(1)
        ->and([$props['acceptUrl'], $props['declineUrl'], $props['bookUrl'], $props['bookingUrl']])
        ->toBe(["{$this->base}/{$this->referral->id}/accept", "{$this->base}/{$this->referral->id}/decline", null, null]);
});

it('leads to the times of that doctor after the yes, and to no answer any more once it is over', function (): void {
    R::yes($this->user, $this->person->id, $this->referral);
    $props = ($this->open)("{$this->base}/{$this->referral->id}")[1];
    expect([$props['referral']['state'], $props['acceptUrl'], $props['text'], $props['bookUrl'], $props['toGone']])
        ->toBe(['agreed', null, null, "/app/people/{$this->person->id}/book?doctor={$this->to}", false]);

    $this->clock->advance('30 days');
    $props = ($this->open)("{$this->base}/{$this->referral->id}")[1];
    expect([$props['referral']['state'], $props['acceptUrl'], $props['declineUrl'], $props['bookUrl']])->toBe(['expired', null, null, null]);
});

it('says so when the doctor cannot be booked any more', function (): void {
    R::yes($this->user, $this->person->id, $this->referral);
    DB::table('doctors')->where('id', $this->to)->update(['is_bookable' => false, 'status' => 'suspended']);

    $props = ($this->open)("{$this->base}/{$this->referral->id}")[1];
    expect([$props['toGone'], $props['bookUrl']])->toBe([true, null]);
});

it('lists them newest first, without the reason, and counts on the consults what waits', function (): void {
    $older = R::waits($this->consult, null, ['kind' => 'second_opinion', 'to_speciality_id' => CalendarFixtures::primary($this->to), 'created_at' => now()->subDay()]);
    [$component, $props] = ($this->open)($this->base);

    expect($component)->toBe('patient/referrals/index')
        ->and(BookingPagesContract::mismatchesFor($component, $props))->toBe([])
        ->and(array_column($props['referrals']['data'], 'url'))->toBe(["{$this->base}/{$this->referral->id}", "{$this->base}/{$older->id}"])
        ->and($props['referrals']['data'][1]['referral']['toSpeciality'])->not->toBeNull()
        ->and(json_encode($props))->not->toContain('chest');

    $list = ($this->open)("/app/people/{$this->person->id}/bookings")[1];
    expect($list['referrals'])->toBe(['waiting' => 2, 'url' => $this->base]);
    R::yes($this->user, $this->person->id, $older);
    $this->clock->advance('30 days');
    expect(($this->open)("/app/people/{$this->person->id}/bookings")[1]['referrals'])->toBe(['waiting' => 0, 'url' => $this->base]);
});

it('says nothing of it to a caregiver, and nothing where there is none', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments', 'consult_on_behalf']);
    expect(($this->open)("/app/people/{$this->person->id}/bookings", $caregiver)[1]['referrals'])->toBeNull();
    PeopleFixtures::visit($this->base)->assertNotFound();
    PeopleFixtures::visit("{$this->base}/{$this->referral->id}")->assertNotFound();

    [$other, $person] = BookingFixtures::signedUp();
    expect(($this->open)("/app/people/{$person->id}/bookings", $other)[1]['referrals'])->toBeNull();
    PeopleFixtures::visit("/app/people/{$person->id}/referrals/{$this->referral->id}")->assertNotFound();
});

it('writes down that a parent read the referral of a child, and not that somebody read the own one', function (): void {
    ($this->open)("{$this->base}/{$this->referral->id}");
    expect(DB::table('access_logs')->where('subject_type', 'referrals')->count())->toBe(0);

    $child = BookingFixtures::child($this->person);
    PeopleFixtures::sync($this->person);
    $theirs = R::waits(R::over($this->user, $child, $this->from, '2027-01-14 11:00'), $this->to);
    $props = ($this->open)("/app/people/{$child->id}/referrals/{$theirs->id}")[1];
    expect($props['barName'])->not->toBeNull()
        ->and(DB::table('access_logs')->where('subject_type', 'referrals')->sole()->person_id)->toBe($child->id);
});
