<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Payments\Events\CheckoutPaid;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * "Pay" and "stop" over the website and the app: who gets in, what is typed, and where the answer leads. What a payment is made of stands
 * in StartPaymentTest.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Event::fake([CheckoutPaid::class]);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
    $this->here = "/app/people/{$this->person->id}/bookings/{$this->booking->id}";
    $this->pay = fn (array $sent = [], ?string $to = null): TestResponse => PeopleFixtures::form('post', $to ?? "{$this->here}/pay", ['use_wallet' => false, 'total' => 500, ...$sent], "{$this->here}/pay");
    $this->mobile = function (User $user, string $method, string $path, array $sent = []): TestResponse {
        $headers = PeopleFixtures::app($user);
        app('auth')->forgetGuards();

        return PeopleFixtures::api($method, "/api/v1{$path}", $sent, [...$headers, 'Idempotency-Key' => (string) Str::uuid7()]);
    };
    /** What the page is told beside the words: the code and the facts. */
    $this->flashed = static fn (): mixed => session('inertia.flash_data')['payment_problem'] ?? null;
});

describe('on the website', function (): void {
    beforeEach(fn () => PeopleFixtures::web($this->user));

    it('leads to the page of the bank', function (): void {
        ($this->pay)()->assertStatus(409)->assertHeader('X-Inertia-Location', '/practice-bank/'.Payment::query()->sole()->id);
        expect(Pay::basket())->toBe(['awaiting_payment', 500, 0, 0, 500]);
    });

    it('leads to the booking when the wallet paid it all', function (): void {
        Pay::wallet($this->user->id, 500);
        ($this->pay)(['use_wallet' => true, 'total' => 0])->assertSessionHasNoErrors()->assertStatus(303)->assertRedirect($this->here);
        expect($this->booking->refresh()->status)->toBe(BookingStatus::Confirmed->value)->and(Payment::query()->count())->toBe(0);
    });

    it('goes back with the words on the sum, and with the new lines, when the sum has changed', function (): void {
        $answer = ($this->pay)(['total' => 480])->assertStatus(303)->assertRedirect("{$this->here}/pay");
        expect(PeopleFixtures::errors($answer))->toHaveKey('total')->and(Payment::query()->count())->toBe(0)
            ->and(($this->flashed)()['code'])->toBe('price_changed')->and(($this->flashed)()['facts']['quote'])->toBeArray();
    });

    it('tells the page that somebody of the family pays right now, and starts only after "pay instead"', function (): void {
        Pay::start($this->user, $this->booking->id);
        PeopleFixtures::web(BookingFixtures::caregiver($this->person, ['bookings', 'payments']));

        expect(PeopleFixtures::errors(($this->pay)()))->toHaveKey('form')
            ->and(($this->flashed)())->toBe(['code' => 'being_paid_by_another', 'facts' => []])->and(Payment::query()->count())->toBe(1);
        ($this->pay)(['instead' => true])->assertStatus(409)->assertHeader('X-Inertia-Location');
        expect(Payment::query()->count())->toBe(2);
    });

    it('takes nothing but a sum in whole taka and yes or no', function (array $sent, string $field): void {
        // Refused as typed wrong, not as a price that has changed: that one stands on the same field.
        expect(PeopleFixtures::errors(($this->pay)($sent)))->toHaveKey($field)->and(($this->flashed)())->toBeNull()->and(Checkout::query()->count())->toBe(0);
    })->with([
        'no sum' => [['total' => null], 'total'],
        'a sum below nothing' => [['total' => -1], 'total'],
        // Cut to whole taka this is the right sum, and a payment would start.
        'a sum with paisa' => [['total' => '500.50'], 'total'],
        'a sum like no other' => [['total' => 100_000_000], 'total'],
        'words for the wallet' => [['use_wallet' => 'all of it'], 'use_wallet'],
        'nothing for the wallet' => [['use_wallet' => null], 'use_wallet'],
        'words for instead' => [['instead' => 'please'], 'instead'],
    ]);

    it('is a 404 for a stranger, under the name of another person, and for a caregiver without payments', function (): void {
        $child = BookingFixtures::child($this->person);
        PeopleFixtures::sync($this->person);
        PeopleFixtures::web($this->user);
        ($this->pay)(to: "/app/people/{$child->id}/bookings/{$this->booking->id}/pay")->assertNotFound();

        PeopleFixtures::web(BookingFixtures::caregiver($this->person, ['bookings']));
        ($this->pay)()->assertNotFound();
        [$stranger, $other] = BookingFixtures::signedUp();
        PeopleFixtures::web($stranger);
        ($this->pay)()->assertNotFound();
        ($this->pay)(to: "/app/people/{$other->id}/bookings/{$this->booking->id}/pay")->assertNotFound();
        expect(Checkout::query()->count())->toBe(0);
    });

    it('asks for the yes to the consult first', function (): void {
        app()->forgetScopedInstances();
        $other = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        $answer = ($this->pay)(to: "/app/people/{$this->person->id}/bookings/{$other->id}/pay")->assertStatus(303);
        expect(PeopleFixtures::errors($answer))->toHaveKey('form')->and(Checkout::query()->count())->toBe(0);
    });

    it('stops what is under way, once, and only for whoever may pay it', function (): void {
        $started = Pay::start($this->user, $this->booking->id);
        $stop = fn (): TestResponse => PeopleFixtures::form('post', "/app/payments/{$started->checkoutId}/stop", from: "{$this->here}/pay");
        [$stranger] = BookingFixtures::signedUp();
        PeopleFixtures::web($stranger);
        $stop()->assertNotFound();
        expect(Pay::basket()[0])->toBe('awaiting_payment');

        PeopleFixtures::web($this->user);
        $stop()->assertStatus(303)->assertRedirect("{$this->here}/pay");
        expect(Pay::basket()[0])->toBe('open')->and(Payment::query()->sole()->status)->toBe('cancelled');
        $stop()->assertStatus(303);
        expect(DB::table('audit_logs')->where('action', 'payment.cancelled')->count())->toBe(1);
        PeopleFixtures::form('post', '/app/payments/'.Str::uuid7().'/stop')->assertNotFound();
    });
});

describe('in the app', function (): void {
    it('gives the address of the page of the bank', function (): void {
        $answer = ($this->mobile)($this->user, 'post', "/bookings/{$this->booking->id}/pay", ['use_wallet' => false, 'total' => 500])->assertCreated();
        $payment = Payment::query()->sole();
        OpenApiAnswer::assertMatches('/bookings/{booking}/pay', 'post', $answer);
        expect($answer->json('data'))->toBe(['checkout_id' => $payment->checkout_id, 'payment_id' => $payment->id, 'is_paid' => false, 'address' => "/practice-bank/{$payment->id}"]);
    });

    it('says that nothing is left to pay when the wallet paid it all', function (): void {
        Pay::wallet($this->user->id, 500);
        $answer = ($this->mobile)($this->user, 'post', "/bookings/{$this->booking->id}/pay", ['use_wallet' => true, 'total' => 0])->assertCreated();
        OpenApiAnswer::assertMatches('/bookings/{booking}/pay', 'post', $answer);
        expect($answer->json('data.is_paid'))->toBeTrue()->and($answer->json('data.address'))->toBeNull();
    });

    it('names what is wrong, with the new lines', function (): void {
        $answer = ($this->mobile)($this->user, 'post', "/bookings/{$this->booking->id}/pay", ['use_wallet' => false, 'total' => 400])->assertStatus(409);
        expect($answer->json('code'))->toBe('price_changed')->and($answer->json('quote'))->toBeArray();
    });

    it('is the same 404 for the booking of somebody else and for one that does not exist', function (): void {
        [$stranger] = BookingFixtures::signedUp();
        $sent = ['use_wallet' => false, 'total' => 500];
        $theirs = ($this->mobile)($stranger, 'post', "/bookings/{$this->booking->id}/pay", $sent)->assertNotFound();
        $none = ($this->mobile)($stranger, 'post', '/bookings/'.Str::uuid7().'/pay', $sent)->assertNotFound();
        $of = static fn (TestResponse $one): array => array_diff_key($one->json(), array_flip(['instance', 'request_id']));
        expect($of($theirs))->toBe($of($none));
    });

    it('stops what is under way', function (): void {
        $started = Pay::start($this->user, $this->booking->id);
        $path = "/me/payments/{$started->checkoutId}/stop";
        [$stranger] = BookingFixtures::signedUp();
        ($this->mobile)($stranger, 'post', $path)->assertNotFound();

        $answer = ($this->mobile)($this->user, 'post', $path)->assertOk();
        OpenApiAnswer::assertMatches('/me/payments/{checkout}/stop', 'post', $answer);
        expect($answer->json('data.stopped'))->toBeTrue()->and(($this->mobile)($this->user, 'post', $path)->json('data.stopped'))->toBeFalse();
    });
});
