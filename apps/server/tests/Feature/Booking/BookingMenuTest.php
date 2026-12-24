<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\Person;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * The two entries of the patient menu. A menu names no person, so these addresses send on to the person who was picked on the home
 * page. The page behind them asks for the access itself (plan-WP-12, decision 2).
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->leadsTo = function (string $personId): void {
        PeopleFixtures::visit('/app/bookings')->assertRedirect("/app/people/{$personId}/bookings");
        PeopleFixtures::visit('/app/book')->assertRedirect("/app/people/{$personId}/book");
    };
});

it('leads to the own bookings while nobody is picked', function (): void {
    PeopleFixtures::web($this->user);

    ($this->leadsTo)($this->person->id);
});

it('leads to the child or the cared-for person who is picked', function (): void {
    $child = BookingFixtures::child($this->person);
    PeopleFixtures::sync($this->person);
    PeopleFixtures::web($this->user);
    PeopleFixtures::form('post', "/app/people/{$child->id}/pick")->assertStatus(303)->assertSessionHasNoErrors();

    ($this->leadsTo)($child->id);
});

it('leads to the own bookings when the picked person has not given the booking to this caregiver, or has ended the link', function (): void {
    $payer = BookingFixtures::caregiver($this->person, ['profile', 'payments']);
    $own = Person::query()->where('user_id', $payer->id)->value('id');
    PeopleFixtures::web($payer);
    PeopleFixtures::form('post', "/app/people/{$this->person->id}/pick")->assertStatus(303)->assertSessionHasNoErrors();
    ($this->leadsTo)($own);

    $booker = BookingFixtures::caregiver($this->person, ['profile', 'bookings']);
    $theirs = Person::query()->where('user_id', $booker->id)->value('id');
    PeopleFixtures::web($booker);
    PeopleFixtures::form('post', "/app/people/{$this->person->id}/pick")->assertStatus(303)->assertSessionHasNoErrors();
    ($this->leadsTo)($this->person->id);
    CaregiverLink::query()->where('caregiver_user_id', $booker->id)->update(['valid_until' => $this->clock->now()->addMinute()]);
    $this->clock->advance('2 minutes');
    ($this->leadsTo)($theirs);
});

it('asks a guest to sign in', function (): void {
    $this->get('/app/bookings')->assertRedirect('/app/sign-in');
});
