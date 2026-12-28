<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingNotices;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PeopleFixtures;

/*
 * A consult that is hidden from somebody, asked for many at once (the reminders of one minute, plan-WP-15): the answer of
 * isHiddenFrom() for each pair. And the choice of the one login that gets the SMS (plan-WP-15 decision 8), as a function of its own.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->booking = MyBookingFixtures::paid($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
    $this->second = MyBookingFixtures::paid($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 11:00'));
});

it('answers for every pair as it answers for one', function (): void {
    $side = BookingFixtures::caregiver($this->person, ['bookings']);
    $another = BookingFixtures::caregiver($this->person, ['bookings']);
    [$adult, $adultPerson] = PeopleFixtures::patient('Karim Uddin');
    PeopleFixtures::adult(PeopleFixtures::group($this->person), $adultPerson);
    [$stranger] = PeopleFixtures::patient('Stranger');
    MyBookingFixtures::hide($this->booking, $side);
    $consult = fn ($booking): string => (string) DB::table('consults')->where('booking_id', $booking->id)->value('id');
    PrivacyRule::factory()->create(['person_id' => $this->person->id, 'item_type' => 'consult', 'item_id' => $consult($this->second), 'hidden_from_user_id' => null]);
    // The same id in a rule of another kind says nothing about the consult.
    PrivacyRule::factory()->create(['person_id' => $this->person->id, 'item_type' => 'prescription', 'item_id' => $consult($this->booking), 'hidden_from_user_id' => $another->id]);

    $pairs = [];
    foreach ([$this->user, $side, $another, $adult, $stranger] as $viewer) {
        foreach ([$this->booking, $this->second] as $booking) {
            $pairs[] = [$viewer, $booking];
        }
    }
    app()->forgetScopedInstances();
    $many = app(BookingAccess::class)->areHiddenFrom($pairs);
    app()->forgetScopedInstances();
    $one = array_map(fn (array $pair): bool => app(BookingAccess::class)->isHiddenFrom(...$pair), $pairs);

    expect($many)->toBe($one)->toBe([
        false, false, // the person
        true, true,   // hidden from this caregiver, and from everybody
        false, true,  // the other caregiver
        true, true,   // an adult who only stands in the family has no basis, so it is hidden
        true, true,   // a stranger
    ])->and(app(BookingAccess::class)->areHiddenFrom([]))->toBe([]);
});

it('asks as many statements for twenty pairs as for one', function (): void {
    $pairs = [[$this->user, $this->booking], [$this->user, $this->second]];
    for ($i = 0; $i < 9; $i++) {
        $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
        array_push($pairs, [$caregiver, $this->booking], [$caregiver, $this->second]);
    }
    $count = function (array $pairs): int {
        app()->forgetScopedInstances();
        $access = app(BookingAccess::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $access->areHiddenFrom($pairs);
        $asked = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $asked;
    };

    expect($count($pairs))->toBe($count([$pairs[2]]))->toBeLessThanOrEqual(3);
});

it('chooses the own login for the SMS, else who booked, else the first of the side, else nobody', function (?string $own, string $bookedBy, array $side, ?string $chosen): void {
    expect(BookingNotices::whoIsTexted($own, $bookedBy, $side))->toBe($chosen);
})->with([
    'the person' => ['own', 'mother', ['mother', 'own'], 'own'],
    'who booked, when the person has no login' => [null, 'father', ['mother', 'father'], 'father'],
    'who booked, when the own login is not on the side' => ['own', 'father', ['mother', 'father'], 'father'],
    'not a caregiver whose access has ended' => [null, 'caregiver', ['mother', 'father'], 'mother'],
    'nobody, when nobody is left' => ['own', 'mother', [], null],
]);

it('keeps "nobody is chosen" apart from "everybody": an ordinary notice is one SMS, one that must arrive goes to all', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    $told = function (string $key): array {
        DB::table('notice_keys')->delete();
        DB::table('message_logs')->delete();
        app()->forgetScopedInstances();
        app(BookingNotices::class)->patient($this->second, $key);

        return DB::table('message_logs')->where('channel', 'sms')->where('template_key', $key)->pluck('user_id')->sort()->values()->all();
    };
    $both = collect([$this->user->id, $caregiver->id])->sort()->values()->all();
    expect($told(BookingNotices::CONFIRMED))->toBe([$this->user->id])
        ->and($told(BookingNotices::MOVED))->toBe($both);

    // Switched off: nobody is on the side any more, so there is no SMS to anybody, whatever the key.
    DeletionFixtures::off($this->person, $this->user);
    expect($told(BookingNotices::CONFIRMED))->toBe([])->and($told(BookingNotices::MOVED))->toBe([]);
});
