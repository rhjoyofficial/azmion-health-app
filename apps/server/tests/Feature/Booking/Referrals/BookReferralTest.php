<?php

declare(strict_types=1);

use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Actions\Referrals\AnswerReferral;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\ReferralFixtures as R;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/*
 * After the yes the patient books as usual (plan-WP-12 decisions 19 and 43): the server knows the referral, the browser never names a
 * kind. The price is the one of a normal consult. The second doctor reads the reason only when the booking is confirmed.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->from = CalendarFixtures::doctor();
    $this->to = RosterFixtures::doctor(['DUT'], 'Nasrin Jahan');
    $this->slot = BookingFixtures::slot($this->to->id, '2027-01-17 09:00');
    $this->consult = R::over($this->user, $this->person, $this->from);
    $this->referral = R::waits($this->consult, $this->to->id);
    $this->people = "/app/people/{$this->person->id}";
    $this->times = function (?string $doctorId = null): array {
        PeopleFixtures::web($this->user);
        BookingFixtures::clearCheck($this->user, $this->person->id);

        return PeopleFixtures::page("{$this->people}/book/doctors/".($doctorId ?? $this->to->id))[1];
    };
});

/** What the page of the times sends, to the address the page named. */
function w12c_books(string $slotId, ?string $url = null): TestResponse
{
    $test = test();
    PeopleFixtures::web($test->user);

    return PeopleFixtures::form('post', $url ?? "{$test->people}/referrals/{$test->referral->id}/bookings", ['slot_id' => $slotId, 'mode' => 'video', 'fee_shown_taka' => BookingFixtures::FEE,
        'danger_check_id' => BookingFixtures::clearCheck($test->user, $test->person->id)], "{$test->people}/book/doctors/{$test->to->id}");
}

/** The page of this booking for the second doctor. */
function w12c_console(Booking $booking): TestResponse
{
    OfficeFixtures::signIn(RosterFixtures::login(test()->to), Surface::Console);

    return OfficeFixtures::visit("/console/bookings/{$booking->id}");
}

it('knows the referral on the page of the times, and only after the yes', function (): void {
    $props = ($this->times)();
    expect($props['referral'])->toBeNull()->and($props['bookUrl'])->toBe("{$this->people}/bookings");

    R::yes($this->user, $this->person->id, $this->referral);
    $props = ($this->times)();
    expect(BookingPagesContract::mismatchesFor('patient/booking/times', $props))->toBe([])
        ->and($props['referral'])->toBe(['kind' => 'referral', 'from' => 'Dr. Calendar'])
        ->and($props['bookUrl'])->toBe("{$this->people}/referrals/{$this->referral->id}/bookings")
        ->and(($this->times)($this->from)['referral'])->toBeNull();
});

it('books the kind `referral` at the normal price, and is booked when it is paid', function (): void {
    R::yes($this->user, $this->person->id, $this->referral);
    w12c_books($this->slot)->assertSessionHasNoErrors()->assertStatus(303);

    $booking = Booking::query()->where('kind', 'referral')->sole();
    expect([$booking->parent_consult_id, $booking->doctor_id, $booking->fee_taka, $booking->status])->toBe([$this->consult, $this->to->id, BookingFixtures::FEE, 'pending_payment'])
        ->and(R::state($this->referral))->toBe(['patient_consented', true, true, $booking->id]);
    w12c_console($booking)->assertNotFound();

    app(ConfirmBooking::class)->handle($booking->id, PaidBy::free(), $this->user);
    expect(R::state($this->referral)[0])->toBe('booked');
    $page = json_decode((string) json_encode(w12c_console($booking)->assertOk()->viewData('page')), true)['props'];
    expect($page['referral'])->toBe(['kind' => 'referral', 'from' => 'Dr. Calendar', 'reason' => R::REASON, 'askedAt' => $this->referral->created_at->toIso8601ZuluString()]);
});

it('shows the reason to nobody whose booking is not the one of the referral', function (): void {
    $plain = MyBookingFixtures::paid($this->user, $this->person->id, $this->slot);

    $page = json_decode((string) json_encode(w12c_console($plain)->assertOk()->viewData('page')), true)['props'];
    expect($page['referral'])->toBeNull();
});

it('sells it to nobody without the yes, with another doctor, or twice', function (): void {
    expect(PeopleFixtures::errors(w12c_books($this->slot)))->toBe(['form' => __('booking_errors.referral_closed')]);
    R::yes($this->user, $this->person->id, $this->referral);

    $other = BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 10:00');
    expect(PeopleFixtures::errors(w12c_books($other)))->toBe(['slot' => __('booking_errors.referral_other_doctor')])
        ->and(CalendarFixtures::state($other)[0])->toBe('open');

    w12c_books($this->slot)->assertSessionHasNoErrors();
    expect(PeopleFixtures::errors(w12c_books(BookingFixtures::slot($this->to->id, '2027-01-18 09:00'))))->toBe(['form' => __('booking_errors.referral_closed')])
        ->and(Booking::query()->where('kind', 'referral')->count())->toBe(1)
        ->and(($this->times)()['referral'])->toBeNull();
});

it('takes any doctor of the field, but never the one who asked', function (): void {
    DB::table('doctor_specialities')->where('doctor_id', $this->from)->update(['speciality_id' => $field = CalendarFixtures::primary($this->to->id)]);
    $referral = $this->referral = R::waits($this->consult, null, ['kind' => 'second_opinion', 'to_speciality_id' => $field]);
    R::yes($this->user, $this->person->id, $referral);

    expect(($this->times)($this->from)['referral'])->toBeNull()
        ->and(PeopleFixtures::errors(w12c_books(BookingFixtures::slot($this->from, '2027-01-17 11:00'))))->toBe(['slot' => __('booking_errors.referral_other_doctor')])
        ->and(($this->times)()['referral'])->toBe(['kind' => 'second_opinion', 'from' => 'Dr. Calendar']);
    w12c_books($this->slot)->assertSessionHasNoErrors();
    expect(R::state($referral)[3])->not->toBeNull();
});

it('leads to the doctors of the field it is for, and says who sent the patient', function (): void {
    DB::table('doctor_specialities')->where('doctor_id', $this->from)->update(['speciality_id' => $other = CalendarFixtures::speciality()]);
    $field = DB::table('specialities')->where('id', CalendarFixtures::primary($this->to->id))->first(['id', 'slug']);
    $this->referral->delete();
    $referral = R::waits($this->consult, null, ['to_speciality_id' => $field->id]);
    PeopleFixtures::web($this->user);
    $list = "{$this->people}/book/doctors";

    // Before the yes the address says nothing and changes nothing.
    $before = PeopleFixtures::page("{$list}?referral={$referral->id}")[1];
    expect($before['referral'])->toBeNull()->and($before['doctors']['data'])->toHaveCount(2);

    R::yes($this->user, $this->person->id, $referral);
    PeopleFixtures::web($this->user);
    $way = PeopleFixtures::page("{$this->people}/referrals/{$referral->id}")[1]['bookUrl'];
    expect($way)->toBe("{$list}?referral={$referral->id}");
    $page = PeopleFixtures::page($way)[1];
    expect(BookingPagesContract::mismatchesFor('patient/booking/doctors', $page))->toBe([])
        ->and($page['referral'])->toBe(['kind' => 'referral', 'from' => 'Dr. Calendar', 'speciality' => $field->slug])
        ->and(array_map(fn (array $row): string => $row['doctor']['id'], $page['doctors']['data']))->toBe([$this->to->id])
        // The address of the next page names no field: the page sends it in its header.
        ->and((string) json_encode($page['doctors']['links']))->not->toContain($field->slug);
    // An id of somebody else, or none at all, is the plain list.
    foreach (['0194b3a0-0000-7000-8000-0000000000aa', 'x', ''] as $unknown) {
        expect(PeopleFixtures::page("{$list}?referral={$unknown}")[1]['referral'])->toBeNull();
    }
});

it('can be booked again when the booking ended without a consult, and not be refused while one stands', function (): void {
    R::yes($this->user, $this->person->id, $this->referral);
    w12c_books($this->slot)->assertSessionHasNoErrors();
    $booking = Booking::query()->where('kind', 'referral')->sole();
    app()->forgetScopedInstances();
    expect(fn () => app(AnswerReferral::class)->no($this->user, $this->person->id, $this->referral->id))->toThrow(BookingProblem::class, 'referral_booked');

    app(ConfirmBooking::class)->handle($booking->id, PaidBy::free(), $this->user);
    MyBookingFixtures::cancel($this->user, $booking->id, 10_000);
    w12c_books(BookingFixtures::slot($this->to->id, '2027-01-18 09:00'))->assertSessionHasNoErrors();
    expect(Booking::query()->where('kind', 'referral')->count())->toBe(2)
        ->and(R::state($this->referral)[3])->not->toBe($booking->id);
});

it('leaves a caregiver with a normal booking and says nothing of the referral', function (): void {
    R::yes($this->user, $this->person->id, $this->referral);
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
    PeopleFixtures::web($caregiver);
    BookingFixtures::clearCheck($caregiver, $this->person->id);

    $props = PeopleFixtures::page("{$this->people}/book/doctors/{$this->to->id}")[1];
    expect($props['referral'])->toBeNull()->and($props['bookUrl'])->toBe("{$this->people}/bookings");
});
