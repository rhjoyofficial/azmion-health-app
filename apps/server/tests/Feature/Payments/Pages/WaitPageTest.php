<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\Payment;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PaymentPagesContract;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * "We are asking the bank" (plan-WP-13 decisions 10, 14 and 15). Coming back from the bank proves nothing: the page says "paid" only when
 * the server has booked it, and a look at it settles nothing.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Queue::fake();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $this->id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
    /** @return array<string, mixed> */
    $this->page = function (?string $id = null): array {
        PeopleFixtures::web($this->user);
        [$component, $props] = PeopleFixtures::page('/app/payments/'.($id ?? $this->id).'/wait');
        expect($component)->toBe('patient/payments/wait')->and(PaymentPagesContract::mismatches($component, $props))->toBe([]);

        return $props;
    };
    $this->state = function (?User $who = null, ?string $id = null): TestResponse {
        PeopleFixtures::web($who ?? $this->user);

        return PeopleFixtures::visit('/app/payments/'.($id ?? $this->id).'/state');
    };
    $this->mobile = fn (?User $who = null, ?string $id = null): TestResponse => PeopleFixtures::api('get', '/api/v1/payments/'.($id ?? $this->id), [], PeopleFixtures::app($who ?? $this->user));
});

it('says that we ask while the bank is silent, also when the patient has paid there', function (): void {
    Pay::press($this->id, PracticeButton::SaysNothing);
    $page = ($this->page)();

    expect($page['state'])->toBe(['status' => 'pending', 'ends' => 'asking'])->and($page['stateUrl'])->toBe("/app/payments/{$this->id}/state")
        ->and($page['bookingUrl'])->toBe("/app/people/{$this->person->id}/bookings/{$this->booking->id}")->and($page['payAgainUrl'])->toBeNull()
        ->and($page['paymentUrl'])->toBe('/app/payments/'.Payment::query()->sole()->checkout_id)
        ->and(($this->state)()->assertOk()->json())->toBe(['status' => 'pending', 'ends' => 'asking'])
        ->and($this->booking->refresh()->status)->toBe('pending_payment');
});

it('says what the server has booked, word by word', function (PracticeButton $button, string $status, string $ends, bool $again): void {
    Pay::press($this->id, $button);
    Pay::check($this->id);
    $page = ($this->page)();

    expect($page['state'])->toBe(['status' => $status, 'ends' => $ends])->and($page['payAgainUrl'] !== null)->toBe($again)
        ->and(($this->state)()->json())->toBe($page['state'])->and(($this->mobile)()->assertOk()->json('data'))->toBe([...$page['state'], 'checkout_id' => Payment::query()->sole()->checkout_id]);
})->with([
    'paid' => [PracticeButton::Paid, 'paid', 'paid', false],
    'the bank said no' => [PracticeButton::Failed, 'failed', 'failed', true],
    'the bank wants to look at it' => [PracticeButton::Risky, 'on_hold', 'held', false],
    'another sum' => [PracticeButton::WrongAmount, 'on_hold', 'wrong_sum', true],
]);

it('does not offer to pay again after another sum when a second payment is being looked at', function (): void {
    Pay::press($this->id, PracticeButton::WrongAmount);
    Pay::check($this->id);
    $second = (string) Pay::start($this->user, $this->booking->id)->paymentId;
    Pay::press($second, PracticeButton::Risky);
    Pay::check($second);
    expect(($this->page)())->toMatchArray(['state' => ['status' => 'on_hold', 'ends' => 'wrong_sum'], 'payAgainUrl' => null]);
});

it('does not offer to pay again after another sum in the last minutes', function (): void {
    Pay::press($this->id, PracticeButton::WrongAmount);
    Pay::check($this->id);
    $this->clock->set($this->booking->pay_by->subMinute());
    expect(($this->page)())->toMatchArray(['state' => ['status' => 'on_hold', 'ends' => 'wrong_sum'], 'payAgainUrl' => null]);
});

it('says that the money goes back when it came too late, and never "paid"', function (): void {
    BookingFixtures::slot($this->booking->doctor_id, '2027-01-20 09:00');
    Pay::press($this->id);
    Pay::runOut($this->clock, $this->booking);
    expect(($this->page)()['state'])->toBe(['status' => 'expired', 'ends' => 'over'])->and(($this->page)()['payAgainUrl'])->toBeNull();

    [$other, $person] = BookingFixtures::signedUp();
    Pay::booked($other, $person->id, $this->booking->slot_id);
    Pay::check($this->id);
    expect(($this->page)()['state']['ends'])->toBe('unused');
});

it('offers to pay again after a payment that was stopped, but not in the last minutes', function (): void {
    PeopleFixtures::web($this->user);
    PeopleFixtures::form('post', '/app/payments/'.Payment::query()->sole()->checkout_id.'/stop')->assertStatus(303);
    $page = ($this->page)();
    expect($page['state']['ends'])->toBe('over')->and($page['payAgainUrl'])->toBe("/app/people/{$this->person->id}/bookings/{$this->booking->id}/pay");

    $this->clock->set($this->booking->pay_by->subMinute());
    expect(($this->page)()['payAgainUrl'])->toBeNull();
});

it('asks the bank at most once in ten seconds, however many windows look, and not at all when the money is there', function (): void {
    $delay = fn (int $seconds): Closure => fn (CheckPaymentJob $job): bool => $job->paymentId === $this->id && (int) $job->delay === $seconds;
    foreach (range(1, 4) as $ignored) {
        ($this->state)()->assertOk();
    }
    ($this->mobile)()->assertOk();
    ($this->page)();
    // One is out, and no other one waits behind it.
    Queue::assertPushedTimes(CheckPaymentJob::class, 1);
    Queue::assertPushed(CheckPaymentJob::class, $delay(0));

    // A worker took that one, and a window looks within the ten seconds: the next question waits for them to pass, and is the only one.
    $taken = function (): void {
        (new UniqueLock(Cache::store()))->release(new CheckPaymentJob($this->id));
        Queue::fake();
    };
    $taken();
    foreach (range(1, 3) as $ignored) {
        ($this->state)()->assertOk();
    }
    Queue::assertPushedTimes(CheckPaymentJob::class, 1);
    Queue::assertPushed(CheckPaymentJob::class, $delay(10));

    $taken();
    $this->travel(11)->seconds();
    ($this->state)()->assertOk();
    Queue::assertPushedTimes(CheckPaymentJob::class, 1);
    Queue::assertPushed(CheckPaymentJob::class, $delay(0));

    Pay::press($this->id);
    Pay::check($this->id);
    $taken();
    $this->travel(11)->seconds();
    ($this->state)()->assertOk();
    Queue::assertNotPushed(CheckPaymentJob::class);
});

it('still asks for a payment that ended here: the bank may have taken the money', function (): void {
    Pay::runOut($this->clock, $this->booking);
    Queue::fake();
    ($this->state)()->assertOk();
    Queue::assertPushedTimes(CheckPaymentJob::class, 1);
});

it('is for the login that pays: for everybody else the 404 of an unknown payment, and the bank is not asked', function (): void {
    [$stranger] = BookingFixtures::signedUp();
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
    $unknown = (string) Str::uuid7();
    Queue::fake();

    foreach ([[$stranger, $this->id], [$caregiver, $this->id], [$this->user, $unknown]] as [$who, $id]) {
        ($this->state)($who, $id)->assertNotFound();
        PeopleFixtures::visit("/app/payments/{$id}/wait")->assertNotFound();
        ($this->mobile)($who, $id)->assertNotFound();
    }
    Queue::assertNotPushed(CheckPaymentJob::class);
});

it('keeps the address of the booking from a payer whose access has ended', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
    PeopleFixtures::web($caregiver);
    $id = (string) Pay::start($caregiver, $this->booking->id, instead: true)->paymentId;
    DB::table('caregiver_links')->where('caregiver_user_id', $caregiver->id)->update(['status' => 'revoked', 'revoked_at' => $this->clock->now()]);
    DB::table('access_grants')->where('grantee_id', $caregiver->id)->update(['revoked_at' => $this->clock->now()]);
    PeopleFixtures::web($caregiver);
    [, $page] = PeopleFixtures::page("/app/payments/{$id}/wait");

    expect($page['bookingUrl'])->toBeNull()->and($page['payAgainUrl'])->toBeNull()->and((string) json_encode($page))->not->toContain($this->booking->id)->not->toContain($this->person->id);
});

it('answers the app as openapi.yaml says', function (): void {
    OpenApiAnswer::assertMatches('/payments/{payment}', 'get', ($this->mobile)()->assertOk());
});
