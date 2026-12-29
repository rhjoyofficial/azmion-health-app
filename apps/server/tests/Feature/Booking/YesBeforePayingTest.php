<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Actions\Booking\PayByPractice;
use App\Modules\Booking\Enums\ConfirmAnswer;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\PaidBy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * Whoever may say yes to the consult has said it before a payment starts (plan-WP-12 decision 25, corrected 26 Dec 2026). The money
 * that has come in is another matter: ConfirmBooking never refuses a booking for it.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->slot = BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00');
});

/** Pays with the practice buttons in a request of its own: the answer, or the word of the refusal. */
function wp12a_yes_pay(User $payer, Booking $booking, bool $paid = true): string
{
    app()->forgetScopedInstances();
    try {
        return app(PayByPractice::class)->handle($payer, $booking->person_id, $booking->id, $paid)->value;
    } catch (BookingProblem $no) {
        expect([$no->status, $no->field])->toBe([409, 'form']);

        return $no->problem;
    }
}

function wp12a_yes_give(User $giver, Booking $booking): void
{
    PeopleFixtures::web($giver);
    PeopleFixtures::form('post', "/app/people/{$booking->person_id}/bookings/{$booking->id}/consent", ['consent' => true, 'version' => 1, 'shown_locale' => 'bn'])
        ->assertSessionHasNoErrors()->assertStatus(303);
}

it('starts no payment before the yes of whoever may give it, and starts it after', function (string $who): void {
    $personId = $who === 'a parent for a child' ? BookingFixtures::child($this->person)->id : $this->person->id;
    PeopleFixtures::sync($this->person);
    app()->forgetScopedInstances();
    $booking = BookingFixtures::held($this->user, $personId, $this->slot);
    $payer = $who === 'a caregiver who may say yes' ? BookingFixtures::caregiver($this->person, ['bookings', 'payments', 'consult_on_behalf']) : $this->user;

    expect(wp12a_yes_pay($payer, $booking))->toBe('consult_consent_due')
        ->and(wp12a_yes_pay($payer, $booking, paid: false))->toBe('consult_consent_due')
        ->and(BookingFixtures::state($booking->id))->toBe(['pending_payment', null, 'pending_payment']);

    wp12a_yes_give($payer, $booking);
    expect(wp12a_yes_pay($payer, $booking, paid: false))->toBe('practice_failed')
        ->and(wp12a_yes_pay($payer, $booking))->toBe('confirmed');
})->with(['the person', 'a parent for a child', 'a caregiver who may say yes']);

it('lets a caregiver who may not say yes pay as before: the patient is asked at the start of the call', function (): void {
    $booking = BookingFixtures::held($this->user, $this->person->id, $this->slot);

    expect(wp12a_yes_pay(BookingFixtures::caregiver($this->person, ['bookings', 'payments']), $booking))->toBe('confirmed')
        ->and(DB::table('consults')->where('booking_id', $booking->id)->value('consent_record_id'))->toBeNull();
});

it('never refuses a booking whose money has come in, and says "already" to the next press', function (): void {
    $booking = BookingFixtures::held($this->user, $this->person->id, $this->slot);

    expect(app(ConfirmBooking::class)->handle($booking->id, PaidBy::practice(), $this->user))->toBe(ConfirmAnswer::Confirmed)
        ->and(wp12a_yes_pay($this->user, $booking))->toBe('already');
});

it('does not start a payment without the yes for a time that has run out either', function (): void {
    $booking = BookingFixtures::held($this->user, $this->person->id, $this->slot);
    $this->clock->advance('11 minutes');

    expect(wp12a_yes_pay($this->user, $booking))->toBe('consult_consent_due')
        ->and($booking->refresh()->status)->toBe('pending_payment');
});

it('goes back to the page with the words, and the page shows the tick', function (): void {
    $booking = BookingFixtures::held($this->user, $this->person->id, $this->slot);
    $here = "/app/people/{$this->person->id}/bookings/{$booking->id}";
    PeopleFixtures::web($this->user);
    $answer = PeopleFixtures::form('post', "{$here}/pay", ['practice' => 'paid'], $here)->assertStatus(303)->assertRedirect($here);

    expect(PeopleFixtures::errors($answer)['form'] ?? null)->toBe(__('booking_errors.consult_consent_due'));
    [$component, $props] = PeopleFixtures::page($here);
    expect($component)->toBe('patient/booking/steps')->and($props['consent']['state'])->toBe('due')->and($props['consent']['giveUrl'])->toBe("{$here}/consent");
});

it('tells the app the same', function (): void {
    $booking = BookingFixtures::held($this->user, $this->person->id, $this->slot);
    $answer = PeopleFixtures::api('post', "/api/v1/bookings/{$booking->id}/pay", ['practice' => 'paid'], [...PeopleFixtures::app($this->user), 'Idempotency-Key' => (string) Str::uuid7()])->assertStatus(409);

    OpenApiAnswer::assertMatches('/bookings/{booking}/pay', 'post', $answer);
    expect($answer->json('code'))->toBe('consult_consent_due')->and($booking->refresh()->status)->toBe('pending_payment');
});

it('has the words in both languages', function (string $locale, string $words): void {
    App::setLocale($locale);

    expect((new BookingProblem('consult_consent_due'))->words())->toBe($words);
})->with([
    ['en', 'Give your consent to the consult first, then pay.'],
    ['bn', 'আগে পরামর্শের জন্য সম্মতি দিন, তারপর টাকা দিন।'],
]);
