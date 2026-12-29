<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\PaymentProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PaymentPagesContract;
use Tests\Support\PeopleFixtures;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * "Into my wallet instead", from the page and from the app (plan-WP-13 decision 23): whoever paid may say it until the money is sent. It
 * cannot be taken back, so what a second press or a late one does stands here. RetryRefund has its own tests (StuckRefundTest).
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $this->basketId = Pay::paid($this->user, $booking->id)->checkout_id;
    MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'original_method');
    app(SettleBookingDebts::class)->handle($booking->id);
    Pay::commitChecks();
    $this->refund = Refund::query()->sole();
    $this->from = "/app/payments/{$this->basketId}";
    $this->address = "/app/refunds/{$this->refund->id}/to-wallet";
    /** @return list<array<string, mixed>> the refunds as the page shows them */
    $this->tracks = function (): array {
        PeopleFixtures::web($this->user);
        [$component, $props] = PeopleFixtures::page($this->from);
        expect(PaymentPagesContract::mismatches($component, $props))->toBe([]);

        return $props['refunds'];
    };
    $this->press = function (?User $who = null, ?string $address = null): TestResponse {
        PeopleFixtures::web($who ?? $this->user);
        $answer = PeopleFixtures::form('post', $address ?? $this->address, from: $this->from);
        Pay::commitChecks();

        return $answer;
    };
    $this->mobile = function (?User $who = null, ?string $refundId = null): TestResponse {
        $answer = PeopleFixtures::api('post', '/api/v1/me/refunds/'.($refundId ?? $this->refund->id).'/to-wallet', [],
            [...PeopleFixtures::app($who ?? $this->user), 'Idempotency-Key' => (string) Str::uuid7()]);
        Pay::commitChecks();

        return $answer;
    };
    $this->seen = fn (): array => PeopleFixtures::api('get', "/api/v1/me/payments/{$this->basketId}", [], PeopleFixtures::app($this->user))->assertOk()->json('data.refunds');
    $this->inWallet = [1100 => 500, 2200 => 500];
    $this->owed = [1100 => 500, 2210 => 500];
    /** The money left for the bank while the page was open. */
    $this->sent = function (): void {
        $this->clock->advance('10 minutes');
        Back::send($this->refund->id);
    };
});

afterEach(fn () => Pay::commitChecks());

it('gives the page the address while the wallet can be taken, and none after', function (): void {
    expect(($this->tracks)()[0])->toMatchArray(['status' => 'approved', 'leavesAt' => '2027-01-15T06:10:00Z', 'toWalletUrl' => $this->address]);
    // Its time has come and no worker has taken it: it can still be had, and no moment is named that is over.
    $this->clock->advance('10 minutes');
    expect(($this->tracks)()[0])->toMatchArray(['status' => 'approved', 'leavesAt' => null, 'toWalletUrl' => $this->address]);
    Back::send($this->refund->id);
    expect(($this->tracks)()[0])->toMatchArray(['status' => 'initiated', 'leavesAt' => null, 'toWalletUrl' => null]);
});

it('puts the money into the wallet at once, and a second press changes nothing and says nothing wrong', function (): void {
    foreach ([1, 2] as $_) {
        ($this->press)()->assertStatus(303)->assertRedirect($this->from)->assertSessionHasNoErrors()->assertSessionMissing('inertia.flash_data');
        expect(Pay::balances())->toBe($this->inWallet)->and(Pay::refunds())->toBe([['patient_cancel', 'rejected', 500, 0, 0], ['patient_cancel', 'succeeded', 500, 500, 0]]);
    }
    $tracks = ($this->tracks)();
    expect($tracks)->toHaveCount(1)->and($tracks[0])->toMatchArray(['status' => 'succeeded', 'backTaka' => 500, 'walletTaka' => 500, 'toWalletUrl' => null]);

    // Nor does the bank hear of it later.
    $this->clock->advance('1 day');
    Back::due();
    expect(Back::taken())->toBe(0);
});

it('says that it is on its way when it left meanwhile, and moves nothing', function (): void {
    ($this->sent)();
    $words = (new PaymentProblem('refund_sent'))->words();
    expect(PeopleFixtures::errors(($this->press)()->assertStatus(303)->assertRedirect($this->from)))->toBe(['form' => $words])
        ->and(($this->mobile)()->assertStatus(409)->json('code'))->toBe('refund_sent')->and(Pay::balances())->toBe($this->owed);
});

it('is the same in the app, which is told whether it may be offered', function (): void {
    expect(($this->seen)()[0])->toMatchArray(['may_take_wallet' => true, 'leaves_at' => '2027-01-15T06:10:00Z']);
    foreach ([1, 2] as $_) {
        $answer = ($this->mobile)()->assertOk();
        OpenApiAnswer::assertMatches('/me/refunds/{refund}/to-wallet', 'post', $answer);
        expect($answer->json('data.id'))->toBe($this->basketId)->and($answer->json('data.refunds'))->toHaveCount(1)
            ->and($answer->json('data.refunds.0'))->toMatchArray(['status' => 'succeeded', 'wallet_taka' => 500, 'may_take_wallet' => false])
            ->and(Pay::balances())->toBe($this->inWallet)->and(Refund::query()->count())->toBe(2);
    }
});

it('is one and the same 404 for whoever did not pay it and for a refund that is none', function (): void {
    [$stranger] = BookingFixtures::signedUp();
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
    $answers = [];
    foreach ([[$stranger, $this->refund->id], [$caregiver, $this->refund->id], [$this->user, (string) Str::uuid7()], [$this->user, $this->basketId]] as [$who, $refundId]) {
        ($this->press)($who, "/app/refunds/{$refundId}/to-wallet")->assertNotFound();
        $answers[] = array_diff_key(($this->mobile)($who, $refundId)->assertNotFound()->json(), ['request_id' => 1, 'instance' => 1]);
    }
    expect(array_unique($answers, SORT_REGULAR))->toHaveCount(1)->and(Pay::balances())->toBe($this->owed)->and(Refund::query()->sole()->status)->toBe('approved');
});

it('is neither offered nor done where the wallet is no choice', function (Closure $changes): void {
    $changes->call($this);
    expect(($this->tracks)()[0]['toWalletUrl'])->toBeNull()->and(($this->seen)()[0])->toMatchArray(['may_take_wallet' => false, 'leaves_at' => null]);
    ($this->press)()->assertNotFound();
    ($this->mobile)()->assertNotFound();
    expect(Pay::balances())->toBe($this->owed);
})->with([
    'the website gives everything back to the card' => [fn () => Pay::set('refunds.destination', 'original_method')],
    'a person who is removed' => [fn () => DB::table('persons')->where('id', $this->person->id)->update(['deleted_at' => $this->clock->now()])],
]);
