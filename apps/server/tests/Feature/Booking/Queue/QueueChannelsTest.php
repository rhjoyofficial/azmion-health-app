<?php

declare(strict_types=1);

use App\Modules\Booking\Events\OfferChanged;
use App\Modules\Booking\Events\QueueMoved;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

/* Who may listen to the two lines of "a doctor now", and what they say (plan-WP-12 decision 44). */

beforeEach(function (): void {
    Queue::fake();
    Q::boot();
});

it('lets the patient and a caregiver with the right hear a booking, and nobody else', function (): void {
    [$user, $person] = BookingFixtures::signedUp();
    $booking = Q::unpaid($user, $person);
    $rule = Broadcast::driver()->getChannels()['bookings.{id}'];
    $hears = function ($who) use ($rule, $booking): bool {
        app()->forgetScopedInstances();

        return $rule($who, $booking->id);
    };
    $doctor = RosterFixtures::doctor();

    expect($hears($user))->toBeTrue()
        ->and($hears(BookingFixtures::caregiver($person, ['bookings'])))->toBeTrue()
        ->and($hears(BookingFixtures::caregiver($person, ['prescriptions'])))->toBeFalse()
        ->and($hears(BookingFixtures::signedUp()[0]))->toBeFalse()
        ->and($hears(Q::login($doctor)))->toBeFalse()
        ->and($rule($user, 'x'))->toBeFalse();
});

it('lets a doctor hear the own line only, while approved', function (): void {
    [$one, $two] = [RosterFixtures::doctor(), RosterFixtures::doctor()];
    $rule = Broadcast::driver()->getChannels()['doctors.{id}'];
    expect($rule(Q::login($one), $one->id))->toBeTrue()->and($rule(Q::login($two), $one->id))->toBeFalse()
        ->and($rule(BookingFixtures::signedUp()[0], $one->id))->toBeFalse();
    DB::table('doctors')->where('id', $one->id)->update(['status' => 'suspended', 'is_bookable' => false]);
    expect($rule(Q::login($one), $one->id))->toBeFalse();
});

it('says ids and nothing of a person', function (): void {
    $id = '01900000-0000-7000-8000-000000000001';
    $other = '01900000-0000-7000-8000-000000000002';
    expect((new QueueMoved($id))->broadcastWith())->toBe(['id' => $id])->and((new QueueMoved($id))->broadcastOn()->name)->toBe("private-bookings.{$id}")
        ->and((new OfferChanged($id, $other, true))->broadcastWith())->toBe(['id' => $other, 'open' => true])
        ->and((new OfferChanged($id, $other, true))->broadcastOn()->name)->toBe("private-doctors.{$id}");
});
