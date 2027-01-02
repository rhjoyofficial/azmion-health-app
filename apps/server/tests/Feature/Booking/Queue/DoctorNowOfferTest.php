<?php

declare(strict_types=1);

use App\Modules\Booking\Contracts\PaymentDoor;
use App\Modules\Booking\Contracts\PaymentStep;
use App\Modules\Booking\Models\Booking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;
use Tests\Support\SiteFixturesCms;

uses(RefreshDatabase::class);

/*
 * "A doctor now" is offered only while it can be sold: a price of the speciality counts now, and consults can be paid. Without that no
 * page has a button for it, and its address leads to the usual booking. A shift is not asked: the page itself says when the next begins.
 */

beforeEach(function (): void {
    $this->clock = Q::boot();
    Queue::fake();
    BookingFixtures::shop();
    Q::shift(RosterFixtures::doctor());
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->start = "/app/people/{$this->person->id}/instant";
    $this->book = "/app/people/{$this->person->id}/book";
    PeopleFixtures::web($this->user);
});

/** What the website and the menu of a signed-in patient show. @return array{0: string|null, 1: mixed} */
function w12b_shownOffer(): array
{
    app()->forgetScopedInstances();

    return [SiteFixturesCms::props('/bn')['actions']['seeDoctorNow'], PeopleFixtures::visit('/app/account')->assertOk()->viewData('page')['props']['doctorNow'] ?? null];
}

/** Consults cannot be paid. */
function w12b_shut(): void
{
    app()->bind(PaymentDoor::class, fn (): PaymentDoor => new class implements PaymentDoor
    {
        public function isOpen(): bool
        {
            return false;
        }

        public function next(string $bookingId): PaymentStep
        {
            throw new LogicException('nothing is sold here');
        }
    });
}

it('is offered on the website and in the menu while it has a price', function (string $mode): void {
    Q::price(mode: $mode);

    expect(w12b_shownOffer())->toBe(['/app/instant', true]);
    PeopleFixtures::visit('/app/instant')->assertRedirect($this->start);
    PeopleFixtures::visit($this->start)->assertOk();
})->with(['video', 'audio']);

it('is offered nowhere without a price or without a way to pay, and its address leads to the usual booking', function (Closure $make): void {
    $make();

    expect(w12b_shownOffer())->toBe([null, null]);
    PeopleFixtures::visit('/app/instant')->assertRedirect($this->book);
    PeopleFixtures::visit($this->start)->assertRedirect($this->book);
})->with([
    'no price' => [fn () => null],
    'a price that begins tomorrow' => [fn () => Q::price(values: ['valid_from' => now()->addDay()])],
    'a price that has ended' => [function (): void {
        Q::price();
        Q::newPrice(null);
    }],
    'the price of one doctor only' => [fn () => Q::price(values: ['doctor_id' => RosterFixtures::doctor()->id])],
    'no speciality for it' => [function (): void {
        Q::price();
        DB::table('specialities')->update(['is_gp' => false]);
    }],
    'no way to pay' => [function (): void {
        Q::price();
        w12b_shut();
    }],
]);

it('stands in the menu of every page of the patient, also of those that staff and doctors have too', function (string $address): void {
    Q::price();

    expect(PeopleFixtures::visit($address)->assertOk()->viewData('page')['props']['doctorNow'] ?? null)->toBeTrue();
})->with(['/app/account', '/app/notices', '/app/support', '/app/complaints']);

it('is still offered while no shift runs: the page says when the next begins', function (): void {
    Q::price();
    DB::table('duty_shifts')->update(['ends_at' => now()]);

    expect(w12b_shownOffer())->toBe(['/app/instant', true]);
    PeopleFixtures::visit($this->start)->assertOk();
});

it('keeps the page of somebody who stands in the line when the price ends, for that way back only', function (): void {
    Q::price();
    $booking = Q::paid(Q::unpaid($this->user, $this->person));
    Q::newPrice(null);

    expect(w12b_shownOffer())->toBe([null, null])
        ->and(PeopleFixtures::page($this->start)[1])->toMatchArray(['joinUrl' => null, 'runningUrl' => "/app/people/{$this->person->id}/bookings/{$booking->id}/queue"])
        ->and(Booking::query()->count())->toBe(1);
});

it('offers nothing on the emergency page without a price, also to whoever ticked a sign', function (): void {
    Q::ticked($this->user, $this->person->id);
    $offered = fn (): mixed => PeopleFixtures::page("/app/people/{$this->person->id}/emergency")[1]['doctorNowUrl'];

    expect($offered())->toBeNull();
    Q::price();
    expect($offered())->toBe($this->start);
});

it('tells whoever has no right nothing about it: the same 404 with and without a price', function (): void {
    PeopleFixtures::web(BookingFixtures::signedUp()[0]);

    PeopleFixtures::visit($this->start)->assertNotFound();
    Q::price();
    PeopleFixtures::visit($this->start)->assertNotFound();
});
