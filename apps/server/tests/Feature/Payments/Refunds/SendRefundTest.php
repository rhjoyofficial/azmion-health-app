<?php

declare(strict_types=1);

use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Contracts\BankPage;
use App\Modules\Payments\Contracts\BankRefund;
use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Contracts\PaymentOrder;
use App\Modules\Payments\Contracts\RefundOrder;
use App\Modules\Payments\Events\RefundDone;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Gateway\PracticeGateway;
use App\Modules\Payments\Gateway\PracticeRefund;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\MoneyNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * A refund on its way to the bank (plan-WP-13 decisions 24 and 25, as main changed them on 28 Dec 2026). The bank says "taken" at once and
 * "done" only when it is asked later. Whatever happens in between, the patient gets the money once: 120 of the 500 taka came from the wallet
 * and went back there at once, 380 wait for the bank.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    $this->finance = OfficeFixtures::office(['FIN'], 'Ann Office');
    [$this->user, $person] = BookingFixtures::signedUp();
    Pay::wallet($this->user->id, 120);
    $booking = Pay::booked($this->user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $this->payment = Pay::paid($this->user, $booking->id, useWallet: true, shown: 380);
    MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'original_method');
    app(SettleBookingDebts::class)->handle($booking->id);
    $this->refund = Refund::query()->sole();
    $this->owed = [1000 => 120, 1100 => 380, 2200 => 120, 2210 => 380];
    $this->sent = function (PracticeRefund $how = PracticeRefund::Refunded): Refund {
        Back::play($how);
        $this->clock->advance('10 minutes');

        return Back::send($this->refund->id);
    };
    /** Days go by, and the scheduler with them. */
    $this->days = function (int $days): void {
        foreach (range(1, $days * 4) as $ignored) {
            $this->clock->advance('6 hours');
            Back::due();
        }
    };
});

afterEach(function (): void {
    Pay::commitChecks();
});

it('waits ten minutes, so that the patient can still choose the wallet, and then it is sent', function (): void {
    Back::due();
    $this->clock->advance('9 minutes');
    Back::due();
    expect($this->refund->refresh()->status)->toBe('approved')->and(Back::taken())->toBe(0);

    $this->clock->advance('1 minute');
    Back::due();
    expect($this->refund->refresh()->status)->toBe('initiated')->and(Back::taken())->toBe(1)
        ->and($this->refund->gateway_refund_no)->toMatch('/^R[A-Z0-9]{29}$/')->and($this->refund->gateway_refund_ref)->toBe('PRACTICE-'.$this->refund->gateway_refund_no);
});

it('is on its way when the bank has taken it, and done only when the bank says so later', function (): void {
    Event::fake([RefundDone::class]);
    $row = ($this->sent)();
    expect([$row->status, $row->to_send_taka, $row->completed_at])->toBe(['initiated', 380, null])->and(Pay::balances())->toBe($this->owed)
        ->and($this->payment->refresh()->status)->toBe('paid');
    Event::assertNotDispatched(RefundDone::class);

    $this->clock->advance('5 hours 59 minutes');
    Back::due();
    expect($row->refresh()->status)->toBe('initiated');
    $this->clock->advance('1 minute');
    Back::due();
    expect([$row->refresh()->status, $row->to_send_taka, $row->next_check_at])->toBe(['succeeded', 0, null])
        ->and($row->completed_at?->equalTo($this->clock->now()))->toBeTrue()->and($row->journal_entry_id)->not->toBeNull()
        ->and(Pay::balances())->toBe([1000 => 120, 2200 => 120])->and($this->payment->refresh()->status)->toBe('refunded');
    Event::assertDispatchedTimes(RefundDone::class, 1);
    ($this->days)(3);
    expect(Back::taken())->toBe(1)->and(Refund::query()->count())->toBe(1);
    Event::assertDispatchedTimes(RefundDone::class, 1);
});

it('stores the number and lets go of every row before the bank is called', function (): void {
    $seen = [];
    app()->bind(PracticeGateway::class, function () use (&$seen): PaymentGateway {
        return new class($seen) implements PaymentGateway
        {
            /** @param list<mixed> $seen */
            public function __construct(private array &$seen) {}

            public function name(): string
            {
                return GatewayBinding::PRACTICE;
            }

            public function minimumTaka(): int
            {
                return GatewayBinding::MINIMUM_TAKA;
            }

            public function clearingAccount(): string
            {
                return GatewayBinding::CLEARING;
            }

            public function open(PaymentOrder $order): BankPage
            {
                throw new LogicException('not here');
            }

            public function ask(string $tranId, ?string $valId = null): array
            {
                throw new LogicException('not here');
            }

            public function refund(RefundOrder $order): BankRefund
            {
                $row = Refund::query()->sole();
                // One level is the transaction of the test itself.
                $this->seen[] = [DB::transactionLevel(), $row->status, $row->gateway_refund_no === $order->refundNo, $order->amountTaka, $order->bankRef];

                return new BankRefund('processing', 'REF-1');
            }

            public function refundState(RefundOrder $order): BankRefund
            {
                $this->seen[] = [DB::transactionLevel(), Refund::query()->sole()->status, true, $order->amountTaka, $order->bankRef];

                return new BankRefund('done', 'REF-1');
            }
        };
    });
    $this->clock->advance('10 minutes');
    Back::send($this->refund->id);
    $this->clock->advance('6 hours');
    Back::ask($this->refund->id);

    expect($seen)->toBe([[1, 'initiated', true, 380, null], [1, 'initiated', true, 380, 'REF-1']])->and($this->refund->refresh()->status)->toBe('succeeded');
});

it('is sent once, however often somebody tries', function (): void {
    ($this->sent)();
    Back::send($this->refund->id);
    Back::due();
    Back::due();
    expect(Back::taken())->toBe(1);
});

it('is not sent again when the bank gives no answer: it asks, for as long as it takes', function (): void {
    ($this->sent)(PracticeRefund::NoAnswer);
    expect($this->refund->refresh()->status)->toBe('initiated')->and($this->refund->next_check_at?->equalTo($this->clock->now()->addHours(6)))->toBeTrue();
    ($this->days)(5);
    expect($this->refund->refresh()->status)->toBe('initiated')->and(Back::taken())->toBe(1)->and($this->refund->checks)->toBeGreaterThan(3)->and(Pay::balances())->toBe($this->owed);

    Back::play(PracticeRefund::Refunded);
    ($this->days)(2);
    expect($this->refund->refresh()->status)->toBe('succeeded')->and(Back::taken())->toBe(1)->and(Pay::balances())->toBe([1000 => 120, 2200 => 120]);
});

it('comes to its end when the worker dies', function (string $when, int $taken): void {
    // The worker dies between the commit and the call, or right after the call: either way nobody writes down an answer.
    ($this->sent)($when === 'before the call' ? PracticeRefund::Lost : PracticeRefund::NoAnswer);
    Back::play(PracticeRefund::Refunded);
    ($this->days)(4);

    expect(Back::taken())->toBe($taken)->and(Refund::query()->where('status', 'succeeded')->count())->toBe(1)->and(Pay::balances())->toBe([1000 => 120, 2200 => 120]);
})->with([['before the call', 1], ['after the call', 1]]);

it('that the bank refuses is tried again a day later, three times in all, and then finance sees it', function (): void {
    ($this->sent)(PracticeRefund::Refused);
    expect(array_column(Pay::refunds(), 1))->toBe(['failed', 'approved'])->and(Pay::balances())->toBe($this->owed)
        ->and(Back::told($this->user))->toContain(MoneyNotices::REFUND_DELAYED)->and(Back::told($this->finance))->toBe([]);
    $this->clock->advance('23 hours 59 minutes');
    Back::due();
    expect(Refund::query()->count())->toBe(2);
    $this->clock->advance('1 minute');
    Back::due();
    expect(array_column(Pay::refunds(), 1))->toBe(['failed', 'failed', 'approved']);

    ($this->days)(30);
    expect(array_column(Pay::refunds(), 1))->toBe(['failed', 'failed', 'failed', 'approved'])->and(Pay::balances())->toBe($this->owed)
        ->and(Back::told($this->finance))->toBe([MoneyNotices::FOR_FINANCE_REFUND_STUCK])
        ->and(array_count_values(Back::told($this->user))[MoneyNotices::REFUND_DELAYED])->toBe(1);
});

it('asks as often as the setting says', function (): void {
    Pay::set('refunds.retry_count', 1);
    ($this->sent)(PracticeRefund::Refused);
    ($this->days)(3);
    expect(array_column(Pay::refunds(), 1))->toBe(['failed', 'approved'])->and(Back::told($this->finance))->toBe([MoneyNotices::FOR_FINANCE_REFUND_STUCK]);
});

it('that the bank cancelled is never sent a second time by itself: nobody knows who has the money', function (): void {
    ($this->sent)(PracticeRefund::Cancelled);
    $this->clock->advance('6 hours');
    Back::due();
    // Finance sees it at once, not after ten days.
    expect($this->refund->refresh()->status)->toBe('initiated')->and(Back::differences())->toBe([['refund_unknown', 'open']])
        ->and(Back::told($this->finance))->toBe([MoneyNotices::FOR_FINANCE_REFUND_STUCK]);
    ($this->days)(30);
    expect(Back::taken())->toBe(1)->and(Refund::query()->count())->toBe(1)->and($this->refund->refresh()->status)->toBe('initiated')
        ->and(Back::told($this->finance))->toBe([MoneyNotices::FOR_FINANCE_REFUND_STUCK])->and(Pay::balances())->toBe($this->owed)
        ->and(Back::told($this->user))->not->toContain(MoneyNotices::REFUND_ARRIVED);
});

it('that stays on its way is shown to finance after ten days, once, and goes on being asked', function (string $how): void {
    ($this->sent)(PracticeRefund::from($how));
    $this->clock->advance('6 hours');
    Back::due();
    ($this->days)(9);
    expect(Back::differences())->toBe([])->and(Back::told($this->finance))->toBe([]);
    ($this->days)(2);
    expect(Back::differences())->toBe([['refund_unknown', 'open']])->and(Back::told($this->finance))->toBe([MoneyNotices::FOR_FINANCE_REFUND_STUCK]);
    ($this->days)(5);
    expect(Back::told($this->finance))->toHaveCount(1)->and(Back::taken())->toBe(1);

    Back::play(PracticeRefund::Refunded);
    ($this->days)(1);
    // The bank has answered: nobody has to look any more.
    expect($this->refund->refresh()->status)->toBe('succeeded')->and(Back::differences())->toBe([['refund_unknown', 'gone']]);
})->with(['on_its_way', 'no_answer']);

it('waits where it is while no payment company can be reached', function (): void {
    Pay::sampleModeOff();
    $this->clock->advance('1 hour');
    Back::send($this->refund->id);
    expect($this->refund->refresh()->status)->toBe('approved')->and($this->refund->gateway_refund_no)->toBeNull();
});

it('leaves a line in the log for every step, without a name', function (): void {
    ($this->sent)();
    $this->clock->advance('6 hours');
    Back::ask($this->refund->id);
    expect(DB::table('audit_logs')->where('subject_id', $this->refund->id)->orderBy('id')->pluck('action')->all())->toBe(['refund.approved', 'refund.initiated', 'refund.succeeded']);
});

it('goes on with the next one when one cannot be sent', function (): void {
    Exceptions::fake();
    [$other, $person] = BookingFixtures::signedUp();
    $booking = Pay::booked($other, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $payment = Pay::paid($other, $booking->id);
    MyBookingFixtures::cancel($other, $booking->id, 10000, 'original_method');
    app(SettleBookingDebts::class)->handle($booking->id);
    // Nobody knows the number of the bank for the first one any more.
    DB::table('payments')->where('id', $this->payment->id)->update(['gateway_bank_tran_id' => null]);
    $this->clock->advance('10 minutes');
    Back::due();

    expect($this->refund->refresh()->status)->toBe('approved')->and(Back::taken($payment))->toBe(1);
    Exceptions::assertReported(LogicException::class);
});
