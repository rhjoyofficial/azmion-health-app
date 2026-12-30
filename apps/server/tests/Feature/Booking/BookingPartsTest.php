<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Booking\Http\Support\BookingParts;
use App\Modules\Booking\Models\Booking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-12, step 1: the parts of a page that more than one group shows. Each is held to its type in
 * `types/booking-pages.d.ts`; the numbers are those of decisions 28 to 30.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $slotId = BookingFixtures::slot($this->doctor, '2027-01-18 09:00');
    $this->booking = BookingFixtures::held($this->user, $this->person->id, $slotId)->refresh();
    $this->start = $this->booking->scheduled_start;
    $this->parts = fn (): BookingParts => app(BookingParts::class);
});

/** The booking as paid, past the Action: only the parts are looked at here. */
function wp12a_paid(Booking $booking): Booking
{
    DB::table('slots')->where('id', $booking->slot_id)->update(['status' => 'booked', 'booking_id' => $booking->id, 'hold_expires_at' => null]);
    DB::table('bookings')->where('id', $booking->id)->update(['status' => 'confirmed']);

    return $booking->refresh();
}

it('shows the facts of a booking, also when the doctor is not on the list any more', function (): void {
    DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'suspended', 'is_bookable' => false]);
    $facts = ($this->parts)()->facts($this->booking);

    expect(BookingPagesContract::typeMismatches('BookingFacts', $facts))->toBe([])
        ->and($facts['number'])->toBe($this->booking->number)
        ->and($facts['doctor']['name'])->toBe('Dr. Calendar')
        ->and($facts['doctor']['bmdcNumber'])->toStartWith('SAMPLE-')
        ->and($facts['startsAt'])->toBe($this->booking->scheduled_start->toIso8601ZuluString())
        ->and($facts['endsAt'])->not->toBeNull()
        ->and($facts['feeTaka'])->toBe(BookingFixtures::FEE);
});

it('asks for a list once: twenty bookings cost as many queries as one', function (): void {
    $count = function (int $rows): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        ($this->parts)()->factsOf(array_fill(0, $rows, $this->booking));

        return count(DB::getQueryLog());
    };

    expect($count(20))->toBe($count(1))->toBe(3);
});

it('says what a cancel gives back before the button: nothing for an unpaid one, all, half, nothing', function (): void {
    $parts = ($this->parts)();
    expect($parts->cancelOffer($this->user, $this->booking))->toMatchArray(['shareBp' => null, 'shareTaka' => null, 'asksRefundTo' => false]);

    $paid = wp12a_paid($this->booking);
    MyBookingFixtures::basket($paid);
    $at = function (int $hoursBefore) use ($paid): ?array {
        $this->clock->set($this->start->subHours($hoursBefore));

        return ($this->parts)()->cancelOffer($this->user, $paid);
    };

    expect($at(24))->toMatchArray(['shareBp' => 10000, 'shareTaka' => 500, 'asksRefundTo' => true])
        ->and(BookingPagesContract::typeMismatches('CancelOffer', $at(24)))->toBe([])
        ->and($at(23))->toMatchArray(['shareBp' => 5000, 'shareTaka' => 250, 'asksRefundTo' => true])
        ->and($at(5))->toMatchArray(['shareBp' => 0, 'shareTaka' => 0, 'asksRefundTo' => false])
        ->and($at(0))->toBeNull();
});

it('gives everything back while the doctor cannot come, whatever the hour', function (): void {
    $paid = wp12a_paid($this->booking);
    MyBookingFixtures::basket($paid);
    DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'suspended', 'is_bookable' => false]);
    $this->clock->set($this->start->subHour());

    expect(($this->parts)()->doctorCannotCome($paid))->toBeTrue()
        ->and(($this->parts)()->cancelOffer($this->user, $paid))->toMatchArray(['shareBp' => 10000, 'shareTaka' => 500]);
});

it('says that something is owed back and why, and no sum before the money itself is worked out', function (): void {
    DB::table('bookings')->where('id', $this->booking->id)->update([
        'refund_bp' => 5000, 'refund_reason' => 'patient_cancel', 'refund_decided_at' => now(), 'refund_to' => 'wallet',
    ]);
    $refund = ($this->parts)()->refund($this->booking->refresh());

    expect($refund)->toMatchArray(['state' => 'not_yet', 'taka' => null, 'walletTaka' => 0, 'nettedTaka' => 0, 'reason' => 'patient_cancel'])
        ->and(BookingPagesContract::typeMismatches('RefundLine', $refund))->toBe([]);
});

it('says who booked, moved and cancelled, and never a phone in place of a name', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    $parts = ($this->parts)();
    expect($parts->bookedBy($this->user, $this->booking))->toBe(['who' => 'viewer', 'name' => null])
        ->and($parts->bookedBy($caregiver, $this->booking))->toBe(['who' => 'patient', 'name' => 'Rahima Begum'])
        ->and($parts->movedBy($this->user, $this->booking))->toBeNull()
        ->and($parts->cancelledBy($this->user, $this->booking))->toBeNull()
        ->and(BookingPagesContract::typeMismatches('ActedBy', $parts->bookedBy($caregiver, $this->booking)))->toBe([]);

    $by = fn (?string $userId): ?array => $parts->cancelledBy($this->user, (clone $this->booking)->forceFill(['status' => 'cancelled', 'cancelled_by' => $userId]));
    $staff = AccessFixtures::staff();
    expect($by($caregiver->id))->toBe(['who' => 'helper', 'name' => 'Karim Uddin'])
        ->and($by($staff->id))->toBe(['who' => 'office', 'name' => null])
        ->and($by(null))->toBe(['who' => 'system', 'name' => null]);
    // A login without a person has no name to show.
    expect($by(User::factory()->create()->id)['name'] ?? null)->toBeNull();
});

it('tells the person who else reads the form, and a caregiver nothing about the others', function (): void {
    expect(($this->parts)()->readers($this->user, $this->booking))->toBeNull();
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    BookingFixtures::caregiver($this->person, ['payments']);
    app()->forgetScopedInstances();
    $readers = ($this->parts)()->readers($this->user, $this->booking);

    expect($readers)->toBe(['names' => ['Karim Uddin'], 'personName' => 'Rahima Begum'])
        ->and(BookingPagesContract::typeMismatches('OtherReaders', $readers))->toBe([])
        ->and(($this->parts)()->readers($caregiver, $this->booking))->toBeNull();
});

it('shows the tick and the payment to the person, and neither to a caregiver without the two scopes', function (): void {
    $parts = ($this->parts)();
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    [$consent, $pay] = [$parts->consent($this->user, $this->booking), $parts->pay($this->user, $this->booking)];

    expect(BookingPagesContract::typeMismatches('ConsentStep', $consent))->toBe([])
        ->and($consent['state'])->toBe('due')
        ->and($consent['giveUrl'])->toEndWith("/bookings/{$this->booking->id}/consent")
        ->and($pay)->toBe(['kind' => 'redirect', 'url' => "/app/people/{$this->person->id}/bookings/{$this->booking->id}/pay"])
        ->and($parts->consent($caregiver, $this->booking))->toBe(['state' => 'later', 'text' => null, 'giveUrl' => null])
        ->and($parts->pay($caregiver, $this->booking))->toBe(['kind' => 'redirect', 'url' => null]);
});

it('says who booked each row of a list in as many queries for twenty as for one', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    $child = BookingFixtures::child($this->person);
    $rows = [
        $this->booking,
        ...array_map(fn (array $values): Booking => Booking::factory()->create($values), [
            ['person_id' => $child->id, 'booked_by_user_id' => $this->user->id],
            ['person_id' => $this->person->id, 'booked_by_user_id' => $caregiver->id],
        ]),
    ];
    $staff = FlowsFixtures::login(['OPS']);
    app()->forgetScopedInstances();
    $of = ($this->parts)()->bookedByOf($staff, $rows);

    expect($of)->toBe([
        $rows[0]->id => ['who' => 'patient', 'name' => 'Rahima Begum'],
        $rows[1]->id => ['who' => 'helper', 'name' => 'Rahima Begum'],
        $rows[2]->id => ['who' => 'helper', 'name' => 'Karim Uddin'],
    ]);
    foreach ($rows as $row) {
        expect(($this->parts)()->bookedBy($staff, $row))->toBe($of[$row->id]);
    }
    expect(($this->parts)()->bookedByOf($this->user, $rows)[$rows[1]->id])->toBe(['who' => 'viewer', 'name' => null])
        ->and(($this->parts)()->bookedByOf($staff, []))->toBe([]);

    $count = function (int $many) use ($staff, $rows): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        ($this->parts)()->bookedByOf($staff, array_slice([...$rows, ...$rows], 0, $many));

        return count(DB::getQueryLog());
    };
    expect($count(6))->toBe($count(1));
});

it('names the person of the address for the bar, and nobody for the own person or a reader', function (): void {
    $name = fn (PersonBasis $basis): ?string => ($this->parts)()->nameInBar($basis, $this->person->id);

    expect($name(PersonBasis::FamilyManager))->toBe('Rahima Begum')
        ->and($name(PersonBasis::Caregiver))->toBe('Rahima Begum')
        ->and($name(PersonBasis::Own))->toBeNull()
        ->and($name(PersonBasis::Shared))->toBeNull();
});
