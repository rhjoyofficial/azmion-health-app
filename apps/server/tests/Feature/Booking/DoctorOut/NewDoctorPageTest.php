<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Foundation\SignIn\Surface;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorOutFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PassMoneyStandIn;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * PA-37 and WB-32 over HTTP, and their twin in the app (plan-WP-19 decisions 16 to 18): the offer of a dearer doctor, another doctor at
 * once, another time. The rules of the answers are in AnswerPassTest.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    Queue::fake();
    $this->money = PassMoneyStandIn::bind();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->login = DoctorOutFixtures::login($this->doctor);
    DoctorOutFixtures::works($this->doctor);
    $this->booking = MyBookingFixtures::paid($this->user, $this->person->id, BookingFixtures::slot($this->doctor, DoctorOutFixtures::AT));
    $this->url = "/app/people/{$this->person->id}/bookings/{$this->booking->id}";
    $this->version = (int) DB::table('consent_documents')->where('key', 'consult_consent')->where('locale', 'en')->where('status', 'published')->value('version');
    $this->yes = ['consent' => true, 'version' => $this->version, 'shown_locale' => 'en'];
    $this->as = fn (User $user) => OfficeFixtures::signIn($user, Surface::PatientWeb);
    $this->page = fn (): array => OfficeFixtures::props("{$this->url}/new-doctor");
    ($this->as)($this->user);
});

/** A dearer doctor is offered: 800 instead of 500 taka. */
function wp19b_offered(): string
{
    return DoctorOutFixtures::pass(test()->login, test()->booking, DoctorOutFixtures::colleague(test()->doctor, 800), 800)->id;
}

it('shows the dearer doctor with number, both prices, the difference and the time left, and never the reason', function (): void {
    $offerId = wp19b_offered();
    ($this->as)($this->user);
    $props = ($this->page)();

    expect(BookingPagesContract::mismatchesFor('patient/booking/new-doctor', $props))->toBe([])
        ->and([$props['kind'], $props['oldTaka'], $props['newTaka'], $props['agreeUrl']])->toBe(['offer', 500, 800, null])
        ->and($props['offer'])->toBe([
            'id' => $offerId, 'until' => '2027-01-15T06:30:00Z', 'serverNow' => '2027-01-15T06:00:00Z', 'differenceTaka' => 300, 'walletTaka' => 0, 'leftTaka' => 300, 'dueAllowed' => true,
            'checkedUntil' => null, 'acceptUrl' => "{$this->url}/new-doctor/accept", 'declineUrl' => "{$this->url}/new-doctor/decline",
        ])
        ->and($props['newDoctor']['bmdcNumber'])->toBeString()->and($props['consent'])->toMatchArray(['version' => $this->version, 'giveUrl' => null])
        ->and((string) json_encode($props))->not->toContain('high fever');

    $booking = OfficeFixtures::props($this->url);
    expect($booking['own']['doctorActed'])->toBe(['kind' => 'offer', 'url' => "{$this->url}/new-doctor"])
        // One question at a time: the consent goes with the answer.
        ->and($booking['own']['consent']['giveUrl'] ?? null)->toBeNull();
    OfficeFixtures::post("{$this->url}/consent", $this->yes, $this->url)->assertSessionHasErrors();
});

it('"yes, later" moves the booking and says so; the page then leads to the booking', function (): void {
    $offerId = wp19b_offered();
    ($this->as)($this->user);
    OfficeFixtures::post("{$this->url}/new-doctor/accept", ['offer_id' => $offerId, 'settle' => 'due', ...$this->yes], "{$this->url}/new-doctor")->assertStatus(303)->assertRedirect($this->url);

    expect($this->booking->refresh()->fee_taka)->toBe(800)->and($this->money->calls)->toBe(["settle {$offerId}"]);
    OfficeFixtures::visit("{$this->url}/new-doctor")->assertRedirect($this->url);
    expect(OfficeFixtures::props($this->url)['own']['doctorActed'])->toBeNull();
});

it('"yes, now" leads to the bank, and nothing moves before the money is there', function (): void {
    $offerId = wp19b_offered();
    ($this->as)($this->user);
    OfficeFixtures::post("{$this->url}/new-doctor/accept", ['offer_id' => $offerId, 'settle' => 'pay_now', 'use_wallet' => false, 'total' => 300, 'instead' => false, ...$this->yes], "{$this->url}/new-doctor")
        ->assertStatus(409)->assertHeader('X-Inertia-Location', 'https://bank.example.test/page');

    expect($this->booking->refresh()->fee_taka)->toBe(500)->and($this->money->calls)->toBe(["pay {$offerId}"]);
});

it('refuses a yes without the consent, without a sum or without knowing how it is paid', function (array $data, string $field): void {
    $offerId = wp19b_offered();
    ($this->as)($this->user);
    OfficeFixtures::post("{$this->url}/new-doctor/accept", ['offer_id' => $offerId, ...$data], "{$this->url}/new-doctor")->assertSessionHasErrors($field);

    expect($this->booking->refresh()->fee_taka)->toBe(500)->and($this->money->calls)->toBe([]);
})->with([
    'no consent' => [['settle' => 'due'], 'form'], 'no way to pay' => [['consent' => true, 'version' => 1, 'shown_locale' => 'en'], 'settle'],
    'no sum' => [['settle' => 'pay_now', 'use_wallet' => false], 'total'],
]);

it('"no" gives the choices of a doctor who cannot come', function (): void {
    $offerId = wp19b_offered();
    ($this->as)($this->user);
    OfficeFixtures::post("{$this->url}/new-doctor/decline", ['offer_id' => $offerId], "{$this->url}/new-doctor")->assertStatus(303)->assertRedirect($this->url);
    $page = OfficeFixtures::props($this->url);

    expect($page['doctorCannotCome'])->toBeTrue()->and($page['own']['doctorActed'])->toBeNull()->and($page['own']['cancel']['shareBp'])->toBe(10000);
});

it('is over at its time, also before the job of the minute has run', function (): void {
    wp19b_offered();
    $this->clock->advance('31 minutes');
    ($this->as)($this->user);

    OfficeFixtures::visit("{$this->url}/new-doctor")->assertRedirect($this->url);
});

it('says to a "yes" that came too late that the offer is over, on the page the person ends on', function (): void {
    $offerId = wp19b_offered();
    DoctorOutFixtures::cancel($this->login, $this->booking->refresh());
    ($this->as)($this->user);

    OfficeFixtures::post("{$this->url}/new-doctor/accept", ['offer_id' => $offerId, 'settle' => 'due', ...$this->yes], "{$this->url}/new-doctor")
        ->assertStatus(303)->assertRedirect("{$this->url}/new-doctor");
    // Nothing asks the session between the two steps: a session opened by the test turns the errors into a bag, and the next request, which
    // reads them as they are stored, would find none. A browser has no such step.
    $words = __('booking_errors.offer_over', [], 'bn');
    OfficeFixtures::visit("{$this->url}/new-doctor")->assertRedirect($this->url);

    expect($words)->not->toBe('booking_errors.offer_over')
        ->and(session('inertia.flash_data.toast'))->toBe(['type' => 'info', 'message' => $words])
        ->and($this->booking->refresh()->status)->toBe('cancelled');
});

it('tells of a doctor who has it already, and asks for the yes to them alone', function (): void {
    DoctorOutFixtures::pass($this->login, $this->booking, DoctorOutFixtures::colleague($this->doctor, 400), 400);
    $this->clock->advance('1 minute');
    ($this->as)($this->user);
    $props = ($this->page)();

    expect(BookingPagesContract::mismatchesFor('patient/booking/new-doctor', $props))->toBe([])
        ->and([$props['kind'], $props['oldTaka'], $props['newTaka'], $props['offer'], $props['consent']['giveUrl']])->toBe(['new_doctor', 500, 400, null, "{$this->url}/consent"])
        ->and($props['cancel']['shareBp'])->toBe(10000);
    OfficeFixtures::post("{$this->url}/consent", $this->yes, "{$this->url}/new-doctor")->assertStatus(303);
    expect(app(ConsentHolds::class)->for($this->booking->refresh()))->toBeTrue()->and(OfficeFixtures::props($this->url)['own']['doctorActed'])->toBeNull();
});

it('asks whether another time fits, once', function (): void {
    DoctorOutFixtures::reschedule($this->login, $this->booking, DoctorOutFixtures::time($this->doctor, '2027-01-19 10:00'));
    ($this->as)($this->user);
    $props = ($this->page)();

    expect(BookingPagesContract::mismatchesFor('patient/booking/new-doctor', $props))->toBe([])
        ->and([$props['kind'], $props['oldStart'], $props['booking']['startsAt'], $props['consent'], $props['agreeUrl']])
        ->toBe(['new_time', '2027-01-18T03:00:00Z', '2027-01-19T04:00:00Z', null, "{$this->url}/new-time/ok"]);
    OfficeFixtures::post((string) $props['agreeUrl'], [], "{$this->url}/new-doctor")->assertStatus(303)->assertRedirect($this->url);
    OfficeFixtures::visit("{$this->url}/new-doctor")->assertRedirect($this->url);
    expect(OfficeFixtures::props($this->url)['earlier'][0]['doctorCouldNotCome'])->toBeTrue();
});

it('lets in the side alone, and a yes needs the scope of paying', function (string $who, int $page, int $accept, int $decline): void {
    $offerId = wp19b_offered();
    $as = match ($who) {
        'a stranger' => BookingFixtures::signedUp()[0],
        'books' => BookingFixtures::caregiver($this->person, ['bookings']),
        'pays' => BookingFixtures::caregiver($this->person, ['payments']),
        default => BookingFixtures::caregiver($this->person, ['bookings', 'payments']),
    };
    ($this->as)($as);

    expect(OfficeFixtures::visit("{$this->url}/new-doctor")->status())->toBe($page)
        ->and(OfficeFixtures::post("{$this->url}/new-doctor/accept", ['offer_id' => $offerId, 'settle' => 'due'])->status())->toBe($accept);
    if ($accept !== 303) {
        expect($this->booking->refresh()->fee_taka)->toBe(500)
            ->and(OfficeFixtures::post("{$this->url}/new-doctor/decline", ['offer_id' => $offerId])->status())->toBe($decline);
    }
})->with([['a stranger', 404, 404, 404], ['books', 200, 404, 303], ['pays', 404, 404, 404], ['books and pays', 200, 303, 303]]);

it('shows no way to say yes to somebody who may not pay', function (): void {
    wp19b_offered();
    ($this->as)(BookingFixtures::caregiver($this->person, ['bookings']));

    expect(($this->page)()['offer'])->toMatchArray(['acceptUrl' => null, 'walletTaka' => 0, 'leftTaka' => 0, 'dueAllowed' => false]);
});

it('asks for no money while a payment for it is being looked at, says until when, and still takes a no', function (): void {
    $offerId = wp19b_offered();
    $this->money->checkedUntil = CarbonImmutable::parse('2027-01-16T06:00:00Z');
    ($this->as)($this->user);
    $props = ($this->page)();

    expect(BookingPagesContract::mismatchesFor('patient/booking/new-doctor', $props))->toBe([])
        ->and($props['offer'])->toMatchArray(['checkedUntil' => '2027-01-16T06:00:00Z', 'acceptUrl' => null, 'declineUrl' => "{$this->url}/new-doctor/decline"]);
    // A page of before asks all the same: nothing is paid, and the booking stands.
    OfficeFixtures::post("{$this->url}/new-doctor/accept", ['offer_id' => $offerId, 'settle' => 'pay_now', 'use_wallet' => false, 'total' => 300, ...$this->yes], "{$this->url}/new-doctor")->assertSessionHasErrors();
    expect($this->booking->refresh()->fee_taka)->toBe(500)->and($this->money->calls)->toBe(["pay {$offerId}"]);
});

it('tells the app the same about a payment that is being looked at, and nothing to whoever may not pay', function (): void {
    $offerId = wp19b_offered();
    $this->money->checkedUntil = CarbonImmutable::parse('2027-01-16T06:00:00Z');
    $address = "/api/v1/bookings/{$this->booking->id}/pass-offer";
    $headers = PeopleFixtures::app($this->user);
    $shown = PeopleFixtures::api('GET', $address, headers: $headers)->assertOk()->assertJsonPath('data.checked_until', '2027-01-16T06:00:00Z')->assertJsonPath('data.may_accept', false);
    OpenApiAnswer::assertMatches('/bookings/{booking}/pass-offer', 'get', $shown);
    PeopleFixtures::api('POST', "{$address}/decision", ['decision' => 'accept', 'offer_id' => $offerId, 'settle' => 'pay_now', 'use_wallet' => false, 'total' => 300, ...$this->yes], [...$headers, 'Idempotency-Key' => (string) Str::uuid7()])
        ->assertStatus(409)->assertJsonPath('code', 'being_checked');

    $books = PeopleFixtures::app(BookingFixtures::caregiver($this->person, ['bookings']));
    PeopleFixtures::api('GET', $address, headers: $books)->assertOk()->assertJsonPath('data.checked_until', null)->assertJsonPath('data.may_accept', false);
});

it('says the same in the app, and takes the answer there', function (): void {
    $offerId = wp19b_offered();
    $headers = PeopleFixtures::app($this->user);
    $address = "/api/v1/bookings/{$this->booking->id}/pass-offer";
    $shown = PeopleFixtures::api('GET', $address, headers: $headers)->assertOk()->assertJsonPath('data.id', $offerId)->assertJsonPath('data.old_fee_taka', 500)
        ->assertJsonPath('data.new_fee_taka', 800)->assertJsonPath('data.difference_taka', 300)->assertJsonPath('data.may_accept', true)
        ->assertJsonPath('data.decision_due_at', '2027-01-15T06:30:00Z');
    OpenApiAnswer::assertMatches('/bookings/{booking}/pass-offer', 'get', $shown);
    $taken = PeopleFixtures::api('POST', "{$address}/decision", ['decision' => 'accept', 'offer_id' => $offerId, 'settle' => 'due', ...$this->yes], [...$headers, 'Idempotency-Key' => (string) Str::uuid7()])
        ->assertOk()->assertExactJson(['data' => ['state' => 'accepted', 'payment' => null]]);
    OpenApiAnswer::assertMatches('/bookings/{booking}/pass-offer/decision', 'post', $taken);
    PeopleFixtures::api('GET', $address, headers: $headers)->assertNotFound();
    expect($this->booking->refresh()->fee_taka)->toBe(800);
});
