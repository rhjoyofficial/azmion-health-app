<?php

declare(strict_types=1);

use App\Modules\Payments\Actions\Refunds\RetryRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Gateway\SslCommerzGateway;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\MoneyNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;
use Tests\Support\SslCommerzFake as Bank;

uses(RefreshDatabase::class);

/*
 * The refund of a payment at SSLCommerz, through the class that asks it, with the answers its page describes (plan-WP-13 decisions 24 and
 * 25). SendRefundTest tells the same with the practice bank; here the words of the real one must lead to the same end. No call leaves the
 * house: the answers are written here.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Queue::fake([CheckPaymentJob::class]);
    $this->bank = Bank::boot();
    $this->finance = OfficeFixtures::office(['FIN'], 'Ann Office');
    [$this->user, $person] = BookingFixtures::signedUp();
    $booking = Pay::booked($this->user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $id = (string) Pay::start($this->user, $booking->id)->paymentId;
    $payment = Payment::query()->findOrFail($id);
    $this->bank->tries[$payment->tran_id] = [Bank::paid($payment->tran_id)];
    app()->forgetScopedInstances();
    app()->call([new CheckPaymentJob($id), 'handle']);
    Pay::commitChecks();
    $payment->refresh();
    expect([$payment->gateway, $payment->status, app(GatewayBinding::class)->for($payment->gateway)::class])->toBe(['sslcommerz', 'paid', SslCommerzGateway::class]);

    MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'original_method');
    app(SettleBookingDebts::class)->handle($booking->id);
    $this->refund = Refund::query()->sole();
    $about = ['APIConnect' => 'DONE', 'bank_tran_id' => $payment->gateway_bank_tran_id, 'refund_ref_id' => '59bd63fea5455'];
    $this->bank->refund = [...$about, 'trans_id' => $payment->tran_id, 'status' => 'success', 'errorReason' => ''];
    $this->bank->refundState = [...$about, 'tran_id' => $payment->tran_id, 'initiated_on' => '2027-01-15 12:00:00', 'refunded_on' => '2027-01-17 12:00:00', 'status' => 'refunded'];
    /** Our own numbers of the refunds the bank was asked to make. @return list<string> */
    $this->asked = fn (): array => array_values(array_map(fn (array $call): string => $call['fields']['refund_trans_id'], array_filter($this->bank->calls, fn (array $call): bool => $call['kind'] === 'refund')));
    /** Days go by, and the scheduler with them. */
    $this->days = function (int $days): void {
        foreach (range(1, $days * 4) as $ignored) {
            $this->clock->advance('6 hours');
            Back::due();
        }
    };
    $this->send = function (): void {
        $this->clock->advance('10 minutes');
        Back::due();
    };
});

afterEach(function (): void {
    Pay::commitChecks();
});

it('that the bank calls cancelled is looked at by a person, and never sent again', function (): void {
    $this->bank->refundState['status'] = 'cancelled';
    ($this->send)();
    expect($this->refund->refresh()->status)->toBe('initiated')->and($this->refund->gateway_refund_ref)->toBe('59bd63fea5455')->and(Back::differences())->toBe([]);

    ($this->days)(1);
    // At the first question, not after ten days.
    expect(Back::differences())->toBe([['refund_unknown', 'open']])->and(Back::told($this->finance))->toBe([MoneyNotices::FOR_FINANCE_REFUND_STUCK]);

    ($this->days)(30);
    expect(($this->asked)())->toBe([$this->refund->gateway_refund_no])
        ->and(Refund::query()->count())->toBe(1)->and($this->refund->refresh()->status)->toBe('initiated')
        ->and(Back::told($this->user))->not->toContain(MoneyNotices::REFUND_ARRIVED)
        ->and(Pay::balances())->toBe([1100 => 500, 2210 => 500]);

    // And no button of finance sends it either: the panel word of two people comes first.
    $word = Pay::problem(fn () => app(RetryRefund::class)->again($this->finance, $this->refund->id))->problem;
    expect($word)->toBe('refund_not_parked')->and(($this->asked)())->toHaveCount(1);
});

it('has arrived when the later question says refunded, not when the bank took it', function (): void {
    ($this->send)();
    expect($this->refund->refresh()->status)->toBe('initiated');
    ($this->days)(1);
    expect($this->refund->refresh()->status)->toBe('succeeded')->and(($this->asked)())->toHaveCount(1)->and(Pay::balances())->toBe([]);
});

it('that got no answer is never sent again: without the number of the bank nobody can ask, so finance looks', function (): void {
    $this->bank->silent = ['refund'];
    ($this->send)();
    $this->bank->silent = [];
    ($this->days)(12);
    expect(($this->asked)())->toHaveCount(1)->and($this->refund->refresh()->status)->toBe('initiated')
        ->and(Back::differences())->toBe([['refund_unknown', 'open']])->and(Back::told($this->finance))->toBe([MoneyNotices::FOR_FINANCE_REFUND_STUCK]);
});

it('that the bank did not take is tried again under a new number', function (): void {
    $taken = $this->bank->refund;
    $this->bank->refund = [...$taken, 'status' => 'failed', 'refund_ref_id' => null, 'errorReason' => 'Insufficient balance'];
    ($this->send)();
    expect(array_column(Pay::refunds(), 1))->toBe(['failed', 'approved']);
    $this->bank->refund = $taken;
    ($this->days)(3);
    expect(array_column(Pay::refunds(), 1))->toBe(['failed', 'succeeded'])->and(($this->asked)())->toHaveCount(2)
        ->and(array_unique(($this->asked)()))->toHaveCount(2)->and(Pay::balances())->toBe([]);
});
