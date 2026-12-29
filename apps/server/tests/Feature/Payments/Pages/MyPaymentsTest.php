<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Actions\Refunds\OpenRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\RefundRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PaymentPagesContract;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * "My payments", one of them, and "please give me my money back" (plan-WP-13 decisions 23 and 26). Whoever paid reads them, nobody else;
 * the sums that go back stand in `refunds` and nowhere are they worked out from the booking.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
    /** @return array<string, mixed> */
    $this->open = function (string $path, string $component, ?User $who = null): array {
        PeopleFixtures::web($who ?? $this->user);
        [$found, $props] = PeopleFixtures::page($path);
        expect($found)->toBe($component)->and(PaymentPagesContract::mismatches($component, $props))->toBe([]);

        return $props;
    };
    $this->list = fn (string $query = ''): array => ($this->open)('/app/payments'.$query, 'patient/payments/index')['payments'];
    $this->one = fn (?string $id = null): array => ($this->open)('/app/payments/'.($id ?? Checkout::query()->sole()->id), 'patient/payments/show');
    $this->mobile = fn (string $method, string $path, array $sent = [], ?User $who = null): TestResponse => PeopleFixtures::api($method, "/api/v1/me/payments{$path}", $sent,
        [...PeopleFixtures::app($who ?? $this->user), 'Idempotency-Key' => (string) Str::uuid7()]);
    $this->cancel = function (string $refundTo): void {
        app()->forgetScopedInstances();
        // A day before the consult the rule gives all of it.
        MyBookingFixtures::cancel($this->user, $this->booking->id, 10000, $refundTo);
        app(SettleBookingDebts::class)->handle($this->booking->id);
        Pay::commitChecks();
    };
});

it('shows a payment with its lines, its sum and the way to the booking', function (): void {
    Pay::wallet($this->user->id, 200);
    $payment = Pay::paid($this->user, $this->booking->id, useWallet: true, shown: 300);
    $page = ($this->one)();

    expect($page['payment'])->toBe(['id' => $payment->checkout_id, 'state' => 'paid', 'totalTaka' => 500, 'backTaka' => 0, 'at' => '2027-01-15T06:00:00Z', 'url' => "/app/payments/{$payment->checkout_id}"])
        ->and($page['lines'])->toBe([['kind' => 'doctor_service', 'taka' => 500], ['kind' => 'wallet', 'taka' => -200]])
        ->and([$page['refunds'], $page['papers'], $page['isRefundAsked'], $page['refundAnswer'], $page['listUrl']])->toBe([[], [], false, null, '/app/payments'])
        ->and($page['bookingUrl'])->toBe("/app/people/{$this->person->id}/bookings/{$this->booking->id}")->and($page['askRefundUrl'])->toBe("/app/payments/{$payment->checkout_id}/refund-request")
        ->and(($this->list)()['data'])->toBe([$page['payment']]);
});

it('names what became of the money', function (Closure $before, string $state, int $total, int $back): void {
    $before->call($this);
    $row = ($this->list)()['data'][0];
    expect([$row['state'], $row['totalTaka'], $row['backTaka']])->toBe([$state, $total, $back])
        ->and(($this->one)()['payment'])->toBe($row);
})->with([
    'at the bank' => [fn () => Pay::start($this->user, $this->booking->id), 'under_way', 500, 0],
    'the bank said no' => [function (): void {
        $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
        Pay::press($id, PracticeButton::Failed);
        Pay::check($id);
    }, 'not_paid', 500, 0],
    'held' => [function (): void {
        $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
        Pay::press($id, PracticeButton::Risky);
        Pay::check($id);
    }, 'held', 500, 0],
    'another sum than ours' => [function (): void {
        $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
        Pay::press($id, PracticeButton::WrongAmount);
        Pay::check($id);
    }, 'unused', 500, 0],
    'paid twice under one number' => [function (): void {
        $first = (string) Pay::start($this->user, $this->booking->id)->paymentId;
        Pay::wallet($this->user->id, 100);
        $second = (string) Pay::start($this->user, $this->booking->id, useWallet: true, shown: 400)->paymentId;
        array_map(Pay::press(...), [$first, $second]);
        array_map(Pay::check(...), [$second, $first]);
    }, 'paid', 1000, 500],
    'paid from the wallet alone' => [function (): void {
        Pay::wallet($this->user->id, 500);
        Pay::start($this->user, $this->booking->id, useWallet: true, shown: 0);
    }, 'paid', 500, 0],
]);

it('says that money which came too late goes back, not that nothing was paid', function (): void {
    $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
    Pay::press($id);
    Pay::runOut($this->clock, $this->booking);
    [$other, $person] = BookingFixtures::signedUp();
    Pay::booked($other, $person->id, $this->booking->slot_id);
    Pay::check($id);
    app(SettleBookingDebts::class)->handle($this->booking->id);

    $page = ($this->one)();
    expect([$page['payment']['state'], $page['payment']['totalTaka'], $page['payment']['backTaka']])->toBe(['unused', 500, 500])
        ->and($page['refunds'][0]['reason'])->toBe('hold_expired_paid')->and($page['askRefundUrl'])->toBeNull();
});

it('follows money that goes back to the card: decided, sent, and only then given back', function (): void {
    Pay::paid($this->user, $this->booking->id);
    ($this->cancel)('original_method');
    $refund = Refund::query()->sole();
    $track = ($this->one)()['refunds'][0];
    expect($track)->toBe(['id' => $refund->id, 'status' => 'approved', 'reason' => 'patient_cancel', 'backTaka' => $refund->amount_taka, 'walletTaka' => 0, 'nettedTaka' => 0,
        'decidedAt' => '2027-01-15T06:00:00Z', 'doneAt' => null, 'leavesAt' => '2027-01-15T06:10:00Z', 'toWalletUrl' => "/app/refunds/{$refund->id}/to-wallet"]);

    $refund->forceFill(['status' => 'initiated', 'gateway_refund_no' => 'R123'])->save();
    expect(($this->one)()['refunds'][0])->toMatchArray(['status' => 'initiated', 'doneAt' => null, 'leavesAt' => null, 'toWalletUrl' => null]);
    $refund->forceFill(['status' => 'succeeded', 'to_send_taka' => 0, 'completed_at' => $this->clock->now()->addDay()])->save();
    expect(($this->one)()['refunds'][0])->toMatchArray(['status' => 'succeeded', 'doneAt' => '2027-01-16T06:00:00Z']);
});

it('reads the sum from the refund, also when it is not what the booking says', function (): void {
    Pay::paid($this->user, $this->booking->id);
    ($this->cancel)('wallet');
    DB::table('bookings')->where('id', $this->booking->id)->update(['refund_bp' => 1]);
    $page = ($this->one)();
    expect($page['refunds'][0]['backTaka'])->toBe(Refund::query()->sole()->amount_taka)->toBe($page['payment']['backTaka'])->toBeGreaterThan(1)
        ->and($page['refunds'][0]['walletTaka'])->toBe($page['refunds'][0]['backTaka']);
});

it('counts a next try once, shows no refund that was refused, and promises nothing that still waits for a second person', function (): void {
    Pay::paid($this->user, $this->booking->id);
    ($this->cancel)('original_method');
    $back = Refund::query()->sole()->amount_taka;
    $followed = DB::transaction(fn (): Refund => app(OpenRefund::class)->follow(Refund::query()->sole(), intoWallet: true));
    $page = ($this->one)();
    expect(array_column($page['refunds'], 'id'))->toBe([$followed->id])->and($page['payment']['backTaka'])->toBe($back)->and($page['refunds'][0]['status'])->toBe('succeeded');

    // On another payment: one refund that was refused, one that waits.
    [$user, $person] = BookingFixtures::signedUp();
    $this->user = $user;
    $payment = Pay::paid($user, Pay::booked($user, $person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'))->id);
    $row = ['checkout_id' => $payment->checkout_id, 'payment_id' => $payment->id, 'amount_taka' => 100, 'cash_taka' => 100, 'reason_code' => 'admin'];
    Refund::factory()->walkedTo('rejected')->create($row);
    $waits = Refund::factory()->create([...$row, 'to_send_taka' => 0]);
    $page = ($this->one)($payment->checkout_id);
    expect(array_column($page['refunds'], 'id'))->toBe([$waits->id])->and($page['refunds'][0]['status'])->toBe('requested')->and($page['payment']['backTaka'])->toBe(0);
});

it('says what was taken off an open due, from the books', function (): void {
    Pay::paid($this->user, $this->booking->id);
    Pay::due($this->booking->refresh(), 40);
    ($this->cancel)('wallet');
    $track = ($this->one)()['refunds'][0];
    expect($track['nettedTaka'])->toBe(40)->and($track['backTaka'])->toBe(Refund::query()->sole()->amount_taka);
});

describe('please give me my money back', function (): void {
    beforeEach(function (): void {
        $this->id = Pay::paid($this->user, $this->booking->id)->checkout_id;
        PeopleFixtures::web($this->user);
        $this->ask = fn (array $sent = ['reason' => 'I could not hear the doctor.'], ?string $id = null): TestResponse => PeopleFixtures::form('post',
            '/app/payments/'.($id ?? $this->id).'/refund-request', $sent, "/app/payments/{$this->id}");
    });

    it('is asked once, and the page says so', function (): void {
        ($this->ask)()->assertSessionHasNoErrors()->assertStatus(303)->assertRedirect("/app/payments/{$this->id}");
        ($this->ask)()->assertStatus(303);
        $page = ($this->one)();
        expect([$page['isRefundAsked'], $page['askRefundUrl'], $page['payment']['state'], $page['payment']['backTaka']])->toBe([true, null, 'paid', 0])->and(RefundRequest::query()->count())->toBe(1);
    });

    it('is asked for a consult that the wallet alone has paid', function (): void {
        Pay::wallet($this->user->id, 500);
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        Pay::start($this->user, $booking->id, useWallet: true, shown: 0);
        $id = Checkout::query()->where('purpose_id', $booking->id)->sole()->id;
        expect(($this->one)($id)['askRefundUrl'])->toBe("/app/payments/{$id}/refund-request");

        ($this->ask)(id: $id)->assertSessionHasNoErrors()->assertStatus(303);
        expect(RefundRequest::query()->sole()->checkout_id)->toBe($id)->and(($this->one)($id)['isRefundAsked'])->toBeTrue();
    });

    it('shows the sentence of the office, and may be asked again', function (): void {
        ($this->ask)();
        RefundRequest::query()->sole()->forceFill(['status' => 'answered', 'answer' => 'The consult took place.'])->save();
        $page = ($this->one)();
        expect([$page['isRefundAsked'], $page['refundAnswer']])->toBe([false, 'The consult took place.'])->and($page['askRefundUrl'])->not->toBeNull();
    });

    it('needs a reason, no longer than the box', function (mixed $reason): void {
        expect(PeopleFixtures::errors(($this->ask)(['reason' => $reason])))->toHaveKey('reason')->and(RefundRequest::query()->count())->toBe(0);
    })->with(['none' => [null], 'blanks' => ['   '], 'too long' => [str_repeat('a', 501)]]);

    it('is asked in the app too', function (): void {
        $answer = ($this->mobile)('post', "/{$this->id}/refund-requests", ['reason' => 'My diabetes got worse.'])->assertCreated();
        OpenApiAnswer::assertMatches('/me/payments/{checkout}/refund-requests', 'post', $answer);
        expect((string) $answer->getContent())->not->toContain('diabetes');
        $again = ($this->mobile)('post', "/{$this->id}/refund-requests", ['reason' => 'Once more'])->assertOk();
        OpenApiAnswer::assertMatches('/me/payments/{checkout}/refund-requests', 'post', $again);
        expect($again->json('data.id'))->toBe($answer->json('data.id'));
    });
});

it('is a 404 like an unknown one for everybody who did not pay it, and what they send changes nothing', function (): void {
    $id = Pay::paid($this->user, $this->booking->id)->checkout_id;
    [$stranger] = BookingFixtures::signedUp();
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
    $unknown = (string) Str::uuid7();
    $seen = [];
    foreach ([[$stranger, $id], [$caregiver, $id], [$this->user, $unknown]] as [$who, $basketId]) {
        PeopleFixtures::web($who);
        PeopleFixtures::visit("/app/payments/{$basketId}")->assertNotFound();
        PeopleFixtures::form('post', "/app/payments/{$basketId}/refund-request", ['reason' => 'Please'])->assertNotFound();
        PeopleFixtures::form('post', "/app/refunds/{$basketId}/to-wallet")->assertNotFound();
        $seen[] = array_diff_key(($this->mobile)('get', "/{$basketId}", who: $who)->assertNotFound()->json(), ['request_id' => 1, 'instance' => 1]);
        $seen[] = array_diff_key(($this->mobile)('post', "/{$basketId}/refund-requests", ['reason' => 'Please'], $who)->assertNotFound()->json(), ['request_id' => 1, 'instance' => 1]);
        expect(($this->open)('/app/payments', 'patient/payments/index', $who)['payments']['data'])->toHaveCount($who->is($this->user) ? 1 : 0);
    }
    expect(array_unique($seen, SORT_REGULAR))->toHaveCount(1)->and(RefundRequest::query()->count())->toBe(0);
});

it('goes by cursor, 20 at a time, newest first, without a question per row and from the index', function (): void {
    foreach (range(1, 23) as $n) {
        Checkout::factory()->paid()->create(['payer_user_id' => $this->user->id, 'person_id' => $this->person->id, 'created_at' => $this->clock->now()->subHours($n)]);
    }
    $page = ($this->list)();
    $next = ($this->list)('?cursor='.$page['meta']['next_cursor']);
    $dates = array_column([...$page['data'], ...$next['data']], 'at');
    $sorted = $dates;
    rsort($sorted);
    expect([count($page['data']), count($next['data']), $next['meta']['has_more'], count(array_unique(array_column([...$page['data'], ...$next['data']], 'id')))])->toBe([20, 3, false, 23])
        ->and($dates)->toBe($sorted);

    DB::enableQueryLog();
    PeopleFixtures::visit('/app/payments')->assertOk();
    $asked = array_filter(DB::getQueryLog(), static fn (array $one): bool => preg_match('/from "(checkouts|payments|refunds)"/', $one['query']) === 1);
    DB::disableQueryLog();
    expect($asked)->toHaveCount(3);
    $list = array_values(array_filter($asked, static fn (array $one): bool => str_contains($one['query'], 'from "checkouts"')))[0];
    expect(IndexPlan::of($list['query'], $list['bindings']))->toContain('checkouts_payer_created_index')->not->toContain('Sort');
});

it('answers the app as openapi.yaml says', function (): void {
    $id = Pay::paid($this->user, $this->booking->id)->checkout_id;
    ($this->cancel)('original_method');
    OpenApiAnswer::assertMatches('/me/payments', 'get', ($this->mobile)('get', '')->assertOk());
    $one = ($this->mobile)('get', "/{$id}")->assertOk();
    OpenApiAnswer::assertMatches('/me/payments/{checkout}', 'get', $one);
    expect($one->json('data.booking_id'))->toBe($this->booking->id)->and($one->json('data.refunds.0.status'))->toBe('approved');
});
