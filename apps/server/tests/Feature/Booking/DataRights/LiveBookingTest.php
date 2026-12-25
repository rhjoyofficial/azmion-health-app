<?php

declare(strict_types=1);

use App\Core\DataRights\PersonDataRegistry;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\AcceptDeletion;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\DeletionRefused;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\UpcomingBookings;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * What keeps an account open and a child in the family: a booking that is still to come (plan-WP-12 decision 48). A confirmed
 * consult that nobody closed counts only until 24 hours after its start (plan-WP-12, risk 5): before the calls of WP-16 every
 * consult ends so, and it would keep the account for ever.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->registry = app(PersonDataRegistry::class);
});

/** A booking of this person in this state, on a time that starts at this moment (Dhaka). @param array<string, mixed> $values */
function wp12a_e_booking(string $personId, string $status, string $start = '2027-01-17 09:00', array $values = []): Booking
{
    return Booking::factory()->create(['person_id' => $personId, 'slot_id' => BookingFixtures::slot(CalendarFixtures::doctor(), $start), 'status' => $status, ...$values]);
}

/** What the two doors answer for this person: [blockers of a deletion, live items of a removal]. @return array{0: list<string>, 1: list<string>} */
function wp12a_e_doors(string $personId): array
{
    return [test()->registry->blockersFor($personId), test()->registry->liveItemsFor($personId)];
}

it('says "live booking" while a doctor waits or a time is held, and nothing when it is over', function (string $status, bool $isLive): void {
    [, $person] = BookingFixtures::patient();
    [, $other] = BookingFixtures::patient();
    wp12a_e_booking($person->id, $status);

    expect(wp12a_e_doors($person->id))->toBe($isLive ? [['live_booking'], ['live_booking']] : [[], []])
        ->and(wp12a_e_doors($other->id))->toBe([[], []]);
})->with([
    'unpaid' => ['pending_payment', true], 'confirmed' => ['confirmed', true], 'in line' => ['in_queue', true], 'assigned' => ['assigned', true],
    'in the call' => ['in_call', true], 'done' => ['completed', false], 'cancelled' => ['cancelled', false], 'run out' => ['expired', false],
    'the patient did not come' => ['no_show_patient', false], 'the doctor did not come' => ['no_show_doctor', false],
]);

it('counts a confirmed consult that nobody closed only until 24 hours after its start', function (string $now, bool $isLive): void {
    [, $person] = BookingFixtures::patient();
    wp12a_e_booking($person->id, 'confirmed', '2027-01-15 15:00');
    $this->clock->set($now);

    expect(app(UpcomingBookings::class)->hasAny($person->id))->toBe($isLive);
})->with([
    // The consult starts at 15:00 in Dhaka, 09:00 UTC.
    'an hour after the start' => ['2027-01-15 10:00:00', true], 'one second before' => ['2027-01-16 08:59:59', true],
    'after 24 hours' => ['2027-01-16 09:00:00', false], 'a month later' => ['2027-02-15 09:00:00', false],
]);

it('lets an old consult that nobody closed hide no new one', function (): void {
    [, $person] = BookingFixtures::patient();
    wp12a_e_booking($person->id, 'confirmed', '2027-01-15 15:00');
    wp12a_e_booking($person->id, 'confirmed', '2027-01-20 15:00');
    $this->clock->set('2027-01-18 09:00:00');

    expect(app(UpcomingBookings::class)->hasAny($person->id))->toBeTrue();
});

it('counts a call that runs or a place in line whatever the hour: only the confirmed ones end by themselves', function (string $status): void {
    [, $person] = BookingFixtures::patient();
    wp12a_e_booking($person->id, $status, '2027-01-15 15:00');
    $this->clock->set('2027-01-18 09:00:00');

    expect(app(UpcomingBookings::class)->hasAny($person->id))->toBeTrue();
})->with(['in_queue', 'assigned', 'in_call']);

it('refuses to accept a deletion while a doctor waits, and takes it when the consult is over', function (): void {
    DeletionFixtures::everythingIsBuilt();
    DeletionFixtures::steppedUp();
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    [$user, $person] = PeopleFixtures::patient();
    $booking = wp12a_e_booking($person->id, 'confirmed');
    $request = DeletionFixtures::asked($person, $user);
    $accept = function () use ($admin, $request, $user): string {
        app()->forgetScopedInstances();
        DeletionFixtures::steppedUp();
        try {
            return app(AcceptDeletion::class)->handle($admin, $request->id, substr((string) $user->phone_enc, -3))->status;
        } catch (DeletionRefused $refused) {
            return $refused->problem;
        }
    };

    expect($accept())->toBe('erasure_blocked')
        ->and($request->refresh()->status)->toBe('in_progress')
        ->and(User::query()->findOrFail($user->id)->status)->toBe('active');

    Booking::withoutEvents(fn () => $booking->forceFill(['status' => 'cancelled'])->save());
    expect($accept())->toBe('switched_off');
});

it('keeps a child in the family while a doctor waits for it', function (): void {
    [$user, , $group, $child] = RightsFixtures::family();
    $booking = wp12a_e_booking($child->id, 'confirmed');
    PeopleFixtures::web($user, stepUp: true);
    $remove = fn () => PeopleFixtures::form('delete', "/app/family/{$group->id}/dependants/{$child->id}");

    expect(PeopleFixtures::errors($remove()))->toBe(['form' => __('accounts_errors.dependant_has_live_items')])
        ->and(Person::query()->findOrFail($child->id)->deleted_at)->toBeNull();

    Booking::withoutEvents(fn () => $booking->forceFill(['status' => 'completed'])->save());
    $remove()->assertStatus(303)->assertSessionHasNoErrors();
    expect(Person::query()->findOrFail($child->id)->deleted_at)->not->toBeNull();
});
