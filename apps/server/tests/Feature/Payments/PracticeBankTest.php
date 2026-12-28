<?php

declare(strict_types=1);

use App\Core\Queues\QueueName;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Payments\Actions\Checkout\StopPayment;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PaymentPagesContract;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * The bank page of our own (plan-WP-13 decision 2), for a developer's computer: on a website it is a 404, with every request asked again.
 */

beforeEach(function (): void {
    // The page is new: a build made before it does not have it. Here its props are what counts.
    $this->withoutVite();
    Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $this->payment = Payment::query()->findOrFail(Pay::start($this->user, $this->booking->id)->paymentId);
    $this->bank = "/practice-bank/{$this->payment->id}";
    PeopleFixtures::web($this->user);
});

it('shows the sum and a button for everything that a bank can do', function (): void {
    PeopleFixtures::visit($this->bank)->assertOk()->assertInertia(fn (Assert $page) => $page->component('dev/practice-bank')
        ->where('totalTaka', 500)->where('payBy', $this->booking->pay_by->utc()->toIso8601ZuluString())
        ->where('buttons', array_column(PracticeButton::cases(), 'value'))->where('pressUrl', $this->bank)->where('backUrl', "/app/payments/{$this->payment->id}/wait"));
});

it('has the props of the contract', function (): void {
    [$component, $props] = PeopleFixtures::page($this->bank);
    expect(PaymentPagesContract::mismatches($component, $props))->toBe([]);
});

it('hands the question to the queue of payments, and settles nothing itself', function (): void {
    Queue::fake([CheckPaymentJob::class]);
    PeopleFixtures::form('post', $this->bank, ['button' => 'paid'], $this->bank)->assertStatus(303)->assertRedirect("/app/payments/{$this->payment->id}/wait");
    Queue::assertPushedOn(QueueName::Payments->value, CheckPaymentJob::class, fn (CheckPaymentJob $job): bool => $job->paymentId === $this->payment->id);
    expect($this->payment->refresh()->status)->toBe('pending');
});

it('is a payment to the end: only a good answer of the bank confirms the booking', function (string $button, string $payment, string $booking): void {
    PeopleFixtures::form('post', $this->bank, ['button' => $button], $this->bank)->assertStatus(303);
    expect($this->payment->refresh()->status)->toBe($payment)->and($this->booking->refresh()->status)->toBe($booking);
})->with([
    'paid' => ['paid', 'paid', BookingStatus::Confirmed->value],
    'failed' => ['failed', 'failed', BookingStatus::PendingPayment->value],
    'risky' => ['risky', 'on_hold', BookingStatus::PendingPayment->value],
    'no answer' => ['says_nothing', 'pending', BookingStatus::PendingPayment->value],
    'an answer after the kept time' => ['late', 'pending', BookingStatus::PendingPayment->value],
]);

it('knows no other button', function (mixed $button): void {
    expect(PeopleFixtures::errors(PeopleFixtures::form('post', $this->bank, ['button' => $button], $this->bank)))->toHaveKey('button')
        ->and($this->payment->refresh()->status)->toBe('pending');
})->with(['none' => [null], 'a made up one' => ['gift'], 'a list' => [['paid']]]);

it('is a 404 for everybody but the payer', function (string $who): void {
    PeopleFixtures::web($who === 'a stranger' ? BookingFixtures::signedUp()[0] : BookingFixtures::caregiver($this->person, ['bookings', 'payments']));
    PeopleFixtures::visit($this->bank)->assertNotFound();
    PeopleFixtures::form('post', $this->bank, ['button' => 'paid'])->assertNotFound();
    expect($this->payment->refresh()->status)->toBe('pending');
})->with(['a stranger', 'a caregiver']);

it('is a 404 on a website and without sample mode', function (string $case): void {
    $case === 'sample mode off' ? Pay::sampleModeOff() : app()->detectEnvironment(fn (): string => $case);
    PeopleFixtures::visit($this->bank)->assertNotFound();
    // Outside of `testing` the form token is asked for as on a website.
    PeopleFixtures::form('post', $this->bank, ['button' => 'paid', '_token' => session()->token()])->assertNotFound();
    expect($this->payment->refresh()->status)->toBe('pending');
})->with(['staging', 'production', 'sample mode off']);

it('is a 404 for a payment of the real company', function (): void {
    app(StopPayment::class)->handle($this->user, $this->payment->checkout_id);
    $real = Payment::factory()->create(['checkout_id' => $this->payment->checkout_id, 'gateway' => 'sslcommerz', 'amount_taka' => 500]);
    PeopleFixtures::visit("/practice-bank/{$real->id}")->assertNotFound();
    PeopleFixtures::form('post', "/practice-bank/{$real->id}", ['button' => 'paid'])->assertNotFound();
    expect($real->refresh()->status)->toBe('initiated');
});
