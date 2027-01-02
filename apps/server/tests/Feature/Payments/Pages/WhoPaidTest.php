<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Contracts\PassMoney;
use App\Modules\Payments\Support\WalletBalance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorOutFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PassStandIn;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * The money of a cancelled booking goes back to the login that paid (plan-WP-13 decision 28): their card or their wallet, whoever of the
 * family presses "cancel". So the offer before the button says whose it is, and nobody reads "your wallet" about the wallet of another.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->karim = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    /** Who paid, as this login reads it in the offer to cancel. @return array<string, mixed>|null */
    $this->paidBy = function (User $viewer): ?array {
        app()->forgetScopedInstances();
        PeopleFixtures::web($viewer);
        [$component, $props] = PeopleFixtures::page("/app/people/{$this->person->id}/bookings/{$this->booking->id}");
        expect(BookingPagesContract::mismatchesFor($component, $props))->toBe([]);

        return ($props['own'] ?? $props)['cancel']['paidBy'];
    };
});

it('names nobody before it is paid', function (): void {
    expect([($this->paidBy)($this->user), ($this->paidBy)($this->karim)])->toBe([null, null]);
});

it('says "you" to the one who paid and the name to the other, whoever booked it', function (): void {
    Pay::paid($this->karim, $this->booking->id);

    expect(($this->paidBy)($this->karim))->toBe(['who' => 'viewer', 'name' => null])
        ->and(($this->paidBy)($this->user))->toBe(['who' => 'helper', 'name' => 'Karim Uddin']);
});

it('says the same on the page of what the doctor changed, where the consult can be cancelled as well', function (): void {
    Pay::paid($this->karim, $this->booking->id);
    $doctorId = $this->booking->doctor_id;
    DoctorOutFixtures::works($doctorId);
    DoctorOutFixtures::reschedule(DoctorOutFixtures::login($doctorId), $this->booking->refresh(), DoctorOutFixtures::time($doctorId, '2027-01-19 10:00'));
    $read = function (User $viewer): ?array {
        app()->forgetScopedInstances();
        PeopleFixtures::web($viewer);

        return PeopleFixtures::page("/app/people/{$this->person->id}/bookings/{$this->booking->id}/new-doctor")[1]['cancel']['paidBy'];
    };

    expect($read($this->karim))->toBe(['who' => 'viewer', 'name' => null])
        ->and($read($this->user))->toBe(['who' => 'helper', 'name' => 'Karim Uddin']);
});

it('names the patient to a caregiver when the patient paid', function (): void {
    Pay::paid($this->user, $this->booking->id);

    expect(($this->paidBy)($this->user))->toBe(['who' => 'viewer', 'name' => null])
        ->and(($this->paidBy)($this->karim))->toBe(['who' => 'patient', 'name' => $this->person->display_name]);
});

it('names nobody when two logins paid a part of it', function (): void {
    $other = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-18 09:00'));
    Pay::paid($this->user, $this->booking->id);
    // A dearer doctor: the difference is paid with the next consult, by somebody else.
    Pay::pass($this->booking->refresh(), 540);
    Pay::paid($this->karim, $other->id, shown: 540);

    expect(($this->paidBy)($this->user))->toBe(['who' => 'helper', 'name' => null]);
});

it('names nobody when another login paid the difference of a dearer doctor, and one name when it was the same', function (string $who, ?string $name): void {
    PassStandIn::bind();
    Pay::paid($this->karim, $this->booking->id);
    $passId = PassStandIn::pass($this->booking->refresh(), 700);
    app()->forgetScopedInstances();
    $started = app(PassMoney::class)->pay($passId, $this->{$who}, false, 200);
    Pay::press((string) $started->paymentId);
    expect(Pay::check((string) $started->paymentId)->status)->toBe('paid')
        ->and(($this->paidBy)($this->user))->toBe(['who' => 'helper', 'name' => $name]);
})->with([['karim', 'Karim Uddin'], ['user', null]]);

it('puts the money where it says: into the wallet of the one who paid', function (): void {
    Pay::paid($this->karim, $this->booking->id);
    expect(($this->paidBy)($this->user)['name'])->toBe('Karim Uddin');
    MyBookingFixtures::cancel($this->user, $this->booking->id, 10_000, 'wallet');
    app()->forgetScopedInstances();
    app(SettleBookingDebts::class)->handle($this->booking->id);
    Pay::commitChecks();

    expect([app(WalletBalance::class)->free($this->karim->id), app(WalletBalance::class)->free($this->user->id)])->toBe([500, 0]);
});
