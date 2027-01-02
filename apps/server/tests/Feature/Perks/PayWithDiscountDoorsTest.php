<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\PerkFixtures as Perks;

uses(RefreshDatabase::class);

/*
 * The price step and the payment with a code and tokens, over the website and the app (plan-WP-14 decision 7, T16): the price writes
 * nothing, the payment takes the sum that was shown, and everybody spends their own tokens.
 */

beforeEach(function (): void {
    Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $this->here = "/app/people/{$this->person->id}/bookings/{$this->booking->id}/pay";
    Perks::coupon();
    Perks::tokens($this->user->id, 6000);
    $this->ask = fn (array $sent, ?string $to = null): TestResponse => $this->postJson(($to ?? $this->here).'/quote', $sent);
    $this->pay = fn (array $sent): TestResponse => PeopleFixtures::form('post', $this->here, ['use_wallet' => false, ...$sent], $this->here);
    $this->app14 = function (User $user, string $path, array $sent): TestResponse {
        $headers = PeopleFixtures::app($user);
        app('auth')->forgetGuards();

        return PeopleFixtures::api('post', "/api/v1/bookings/{$this->booking->id}/{$path}", $sent, [...$headers, 'Idempotency-Key' => (string) Str::uuid7()]);
    };
    $this->nothing = static fn (): array => [Checkout::query()->count(), Perks::uses(), Perks::holds()];
});

it('says the price on the website, writes nothing, and then takes exactly that sum', function (): void {
    PeopleFixtures::web($this->user);
    $answer = ($this->ask)(['coupon' => 'welcome50', 'use_tokens' => true])->assertOk()->json();

    expect($answer['discount'])->toMatchArray(['code' => 'WELCOME50', 'codeTaka' => 50, 'usesTokens' => true])
        ->and(array_sum(array_column($answer['withoutWallet']['lines'], 'taka')))->toBe($answer['withoutWallet']['to_pay_taka'])
        ->and(($this->nothing)())->toBe([0, [], []]);

    ($this->pay)(['coupon' => 'welcome50', 'use_tokens' => true, 'total' => $answer['withoutWallet']['to_pay_taka']])->assertStatus(409)->assertHeader('X-Inertia-Location');
    expect(Payment::query()->sole()->amount_taka)->toBe($answer['withoutWallet']['to_pay_taka'])->and(Perks::uses())->toBe(['open' => 1]);
});

it('says the same price in the app, and takes it', function (): void {
    $answer = ($this->app14)($this->user, 'pay/quote', ['coupon' => 'WELCOME50', 'use_tokens' => true])->assertOk()->json('data');
    expect($answer)->toMatchArray(['coupon' => 'WELCOME50', 'coupon_taka' => 50, 'uses_tokens' => true])->and(($this->nothing)())->toBe([0, [], []]);

    ($this->app14)($this->user, 'pay', ['use_wallet' => false, 'total' => $answer['without_wallet']['to_pay_taka'], 'coupon' => 'WELCOME50', 'use_tokens' => true])->assertSuccessful();
    expect(Payment::query()->sole()->amount_taka)->toBe($answer['without_wallet']['to_pay_taka']);
});

it('puts a refused code on its own field, and keeps the payment without it', function (): void {
    PeopleFixtures::web($this->user);
    ($this->ask)(['coupon' => 'NOTTHERE'])->assertStatus(422);
    expect(PeopleFixtures::errors(($this->pay)(['coupon' => 'NOTTHERE', 'total' => 500])))->toHaveKey('coupon')->and(Payment::query()->count())->toBe(0);
    ($this->pay)(['total' => 500])->assertStatus(409);
    expect(Payment::query()->sole()->amount_taka)->toBe(500);
});

it('is a 404 for a stranger, under another name, and for a caregiver without the payments', function (): void {
    [$stranger, $other] = BookingFixtures::signedUp();
    PeopleFixtures::web($stranger);
    ($this->ask)(['coupon' => 'WELCOME50'])->assertNotFound();
    ($this->ask)(['coupon' => 'WELCOME50'], "/app/people/{$other->id}/bookings/{$this->booking->id}/pay")->assertNotFound();
    ($this->app14)($stranger, 'pay/quote', ['coupon' => 'WELCOME50'])->assertNotFound();
    PeopleFixtures::web(BookingFixtures::caregiver($this->person, ['bookings']));
    ($this->ask)(['coupon' => 'WELCOME50'])->assertNotFound();
});

it('spends the tokens of whoever pays, never those of the patient', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
    PeopleFixtures::web($caregiver);
    expect(($this->ask)(['use_tokens' => true])->assertOk()->json('discount'))->toMatchArray(['usesTokens' => false, 'mostTokens' => 0]);

    $own = Perks::tokens($caregiver->id, 1200);
    $toPay = ($this->ask)(['use_tokens' => true])->assertOk()->json('withoutWallet.to_pay_taka');
    ($this->pay)(['use_tokens' => true, 'total' => $toPay])->assertStatus(409);
    expect($toPay)->toBe(490)->and(DB::table('token_holds')->pluck('lot_id')->all())->toBe([$own->id]);
});

it('says how many tokens there are and when the first end, without those of another payment', function (): void {
    Perks::tokens($this->user->id, 300, '2027-02-28 18:00:00+00'); // Midnight in Dhaka: good until the end of 28 February.
    Perks::tokens($this->user->id, 100, '2027-02-28 06:00:00+00');
    Perks::tokens($this->user->id, 1000, '2027-05-01 06:00:00+00');
    PeopleFixtures::web($this->user);
    expect(($this->ask)([])->assertOk()->json('discount'))->toMatchArray(['freeTokens' => 7400, 'firstEnd' => ['at' => '2027-02-28T17:59:59Z', 'tokens' => 400]]);
});

it('takes nothing but a short text and yes or no', function (array $sent, string $field): void {
    PeopleFixtures::web($this->user);
    ($this->ask)($sent)->assertStatus(422)->assertJsonPath("errors.{$field}", static fn (mixed $words): bool => $words !== null);
})->with([
    'a list' => [['coupon' => ['WELCOME50']], 'coupon'],
    'a book' => [['coupon' => str_repeat('A', 65)], 'coupon'],
    'how many tokens' => [['use_tokens' => 5000], 'use_tokens'],
]);
