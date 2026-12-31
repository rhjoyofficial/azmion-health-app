<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Actions\Refunds\AnswerRequest;
use App\Modules\Payments\Actions\Refunds\AskBankAboutRefund;
use App\Modules\Payments\Actions\Refunds\DecideRefund;
use App\Modules\Payments\Actions\Refunds\RefundByHand;
use App\Modules\Payments\Actions\Refunds\RetryRefund;
use App\Modules\Payments\Actions\Refunds\SendRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Contracts\BankPage;
use App\Modules\Payments\Contracts\BankRefund;
use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Contracts\PaymentOrder;
use App\Modules\Payments\Contracts\RefundOrder;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Gateway\PracticeGateway;
use App\Modules\Payments\Gateway\PracticeRefund;
use App\Modules\Payments\Jobs\RefuseOldHeldPaymentsJob;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\RefundRequest;
use App\Modules\Payments\Support\HandRefund;
use App\Modules\Payments\Support\MoneyRights;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RacePair;
use Tests\Support\RefundFixtures as Back;

/*
 * The races of refunds and held payments (plan-WP-13, "Lock order", M8 and M9, decisions 15, 24 to 27 and 44): two connections that commit,
 * at READ COMMITTED and at REPEATABLE READ. A refund leaves once, never more goes back than came in, and of two decisions one wins.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    // Rights are not what is raced, and this database holds no roles.
    $all = [...PermissionKeys::all(), ...array_values(MoneyRights::OF_KIND), MoneyRights::HAND_REFUND, ...MoneyRights::OFFICE_CANCEL];
    app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class($all) implements PermissionLookup
    {
        /** @param list<string> $all */
        public function __construct(private readonly array $all) {}

        public function permissionsFor(User $user): array
        {
            return $this->all;
        }
    });
    $this->pair = new RacePair;
    [$this->ann, $this->ben, $this->cem, $this->user, $this->personId, $this->doctor, $this->booking] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        Pay::books();
        [$user, $person] = BookingFixtures::patient();
        $doctor = CalendarFixtures::doctor();
        $booking = Pay::booked($user, $person->id, BookingFixtures::slot($doctor, '2027-01-17 09:00'));

        return [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office'), OfficeFixtures::office(['FIN'], 'Cem Office'), $user, $person->id, $doctor, $booking];
    });
    /** Paid at the practice bank, or held there. */
    $this->pays = fn (?Booking $booking = null, int $feeTaka = 500, PracticeButton $button = PracticeButton::Paid): Payment => $this->pair->on(function () use ($booking, $feeTaka, $button): Payment {
        $booking ??= $this->booking;
        DB::table('bookings')->where('id', $booking->id)->update(['fee_taka' => $feeTaka]);
        $id = (string) Pay::start($this->user, $booking->id, shown: $feeTaka)->paymentId;
        Pay::press($id, $button);

        return Pay::check($id);
    });
    $this->cancels = fn (): mixed => $this->pair->on(fn () => MyBookingFixtures::cancel($this->user, $this->booking->id, 10000, 'original_method'));
    $this->settles = function (): bool {
        app()->forgetScopedInstances();

        return app(SettleBookingDebts::class)->handle($this->booking->id);
    };
    /** The refund of a cancelled booking, decided and due to leave. */
    $this->due = function (): Refund {
        ($this->pays)();
        ($this->cancels)();
        $this->pair->on($this->settles);
        $this->clock->advance('10 minutes');

        return $this->pair->on(fn (): Refund => Refund::query()->sole());
    };
    $this->sends = static fn (Refund $refund): Closure => static function () use ($refund): int {
        Back::send($refund->id);

        return Back::taken();
    };
    $this->gives = fn (Payment $payment, User $by, int $taka, int $left): Closure => static function () use ($payment, $by, $taka, $left): bool {
        app()->forgetScopedInstances();

        return app(RefundByHand::class)->handle($by, new HandRefund($payment->checkout_id, 'complaint', 'The line broke down.', $taka, true, $left));
    };
    $this->end = fn (): array => $this->pair->on(fn (): array => [Pay::refunds(), Pay::balances()]);
});

afterEach(function (): void {
    $this->pair->on(fn () => DB::table('ledger_balances')->delete());
    $this->pair->down();
});

it('M8: two workers send one refund: one call with one number', function (string $level): void {
    $refund = ($this->due)();
    expect($this->pair->raceThenAgain($level, ($this->sends)($refund), ($this->sends)($refund)))->toBe(['waited' => true, 'value' => 1, 'error' => null])
        ->and(($this->end)())->toBe([[['patient_cancel', 'initiated', 500, 0, 500]], [1100 => 500, 2210 => 500]]);
})->with(RacePair::LEVELS);

it('the patient takes the wallet while a worker sends it: one of the two', function (string $level, bool $sendFirst): void {
    $refund = ($this->due)();
    $send = ($this->sends)($refund);
    $wallet = fn (): string => app(RetryRefund::class)->intoWalletByPayer($this->user, $refund->id)->status;
    $answer = $sendFirst ? $this->pair->raceThenAgain($level, $send, $wallet) : $this->pair->raceThenAgain($level, $wallet, $send);
    expect($answer)->toBe($sendFirst ? ['waited' => true, 'value' => null, 'error' => 'refund_sent'] : ['waited' => true, 'value' => 0, 'error' => null])
        ->and(($this->end)()[1])->toBe($sendFirst ? [1100 => 500, 2210 => 500] : [1100 => 500, 2200 => 500]);
})->with(RacePair::LEVELS)->with(['sent first' => true, 'the wallet first' => false]);

it('two workers read the last word of the bank: one entry, or one next try', function (string $level, string $word): void {
    $refund = ($this->due)();
    if ($word === 'refused') {
        // The order got lost on the way: the bank knows no such number.
        $this->pair->on(fn () => Back::play(PracticeRefund::Lost));
        $this->pair->on(($this->sends)($refund));
    } else {
        $this->pair->on(($this->sends)($refund));
    }
    $this->clock->advance('6 hours');
    $asks = static fn (): string => Back::ask($refund->id)->status;
    $answer = $this->pair->raceThenAgain($level, $asks, $asks);
    [$refunds, $balances] = ($this->end)();
    if ($word === 'done') {
        expect($answer)->toBe(['waited' => true, 'value' => 'succeeded', 'error' => null])->and($refunds)->toBe([['patient_cancel', 'succeeded', 500, 0, 0]])->and($balances)->toBe([]);
    } else {
        expect($answer['error'])->toBeNull()->and($answer['waited'])->toBeTrue()->and((int) $this->pair->on(fn () => Refund::query()->whereIn('status', ['approved', 'initiated'])->sum('to_send_taka')))->toBe(500)
            ->and($balances)->toBe([1100 => 500, 2210 => 500]);
    }
})->with(RacePair::LEVELS)->with(['done', 'refused']);

it('M9: two refunds by hand of one payment: together never more than was paid', function (string $level): void {
    $payment = ($this->pays)();
    $answer = $this->pair->raceThenAgain($level, ($this->gives)($payment, $this->ann, 300, 500), ($this->gives)($payment, $this->ben, 300, 500));
    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'left_changed'])->and(($this->end)()[0])->toBe([['complaint', 'approved', 300, 0, 300]]);
})->with(RacePair::LEVELS);

it('M9: 1,900 by hand twice for one payer: the second one waits for a second person', function (string $level): void {
    $other = $this->pair->committed(fn (): Booking => Pay::booked($this->user, $this->personId, BookingFixtures::slot($this->doctor, '2027-01-18 09:00')));
    [$one, $two] = [($this->pays)(feeTaka: 1900), ($this->pays)($other, 1900)];
    $answer = $this->pair->raceThenAgain($level, ($this->gives)($one, $this->ann, 1900, 1900), ($this->gives)($two, $this->ann, 1900, 1900));
    expect($answer)->toBe(['waited' => true, 'value' => false, 'error' => null])->and(array_column(($this->end)()[0], 1))->toBe(['approved', 'requested']);
})->with(RacePair::LEVELS);

it('a refund by hand crosses the refund of the rule: together never more than was paid', function (string $level, bool $handFirst): void {
    $payment = ($this->pays)();
    ($this->cancels)();
    $hand = ($this->gives)($payment, $this->ann, 200, 500);
    $answer = $handFirst ? $this->pair->raceThenAgain($level, $hand, $this->settles) : $this->pair->raceThenAgain($level, $this->settles, $hand);
    expect($answer['waited'])->toBeTrue()->and(array_sum(array_column(($this->end)()[0], 2)))->toBe(500)->and(($this->end)()[1][2210])->toBe(500);
})->with(RacePair::LEVELS)->with(['by hand first' => true, 'the rule first' => false]);

it('two people decide one refund at once: one wins, the other is told', function (string $level, bool $first): void {
    $payment = ($this->pays)(feeTaka: 3000);
    $this->pair->on(($this->gives)($payment, $this->ann, 3000, 3000));
    $id = $this->pair->on(fn (): string => Refund::query()->sole()->id);
    $decides = static fn (User $by, bool $agrees): Closure => static function () use ($by, $agrees, $id): void {
        app()->forgetScopedInstances();
        app(DecideRefund::class)->handle($by, $id, $agrees);
    };
    $answer = $this->pair->raceThenAgain($level, $decides($this->ben, $first), $decides($this->cem, ! $first));
    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'nothing_waits'])->and(($this->end)()[0])->toBe([['complaint', $first ? 'approved' : 'rejected', 3000, 0, $first ? 3000 : 0]]);
})->with(RacePair::LEVELS)->with(['yes first' => true, 'no first' => false]);

it('two people of finance choose two ways for a refund that stands still: one of them', function (string $level, bool $againFirst): void {
    $this->pair->committed(fn () => Pay::set('refunds.retry_count', 1));
    $refund = ($this->due)();
    $this->pair->on(fn () => Back::play(PracticeRefund::Refused));
    $this->pair->on(($this->sends)($refund));
    $id = $this->pair->on(fn (): string => Refund::query()->where('status', 'approved')->sole()->id);
    $again = fn () => app(RetryRefund::class)->again($this->ann, $id);
    $wallet = fn (): string => app(RetryRefund::class)->intoWallet($this->ben, $id, 'The patient said yes on the phone.')->status;
    $answer = $againFirst ? $this->pair->raceThenAgain($level, $again, $wallet) : $this->pair->raceThenAgain($level, $wallet, $again);
    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'refund_not_parked'])->and(($this->end)()[1])->toBe($againFirst ? [1100 => 500, 2210 => 500] : [1100 => 500, 2200 => 500]);
})->with(RacePair::LEVELS)->with(['again first' => true, 'the wallet first' => false]);

it('the bank has paid the first try late, and two people press two ways at once: it arrived once, and nothing goes into the wallet', function (string $level, bool $againFirst): void {
    $this->pair->committed(function (): void {
        Pay::set('refunds.retry_count', 1);
        Pay::set('refunds.on_its_way_days', 1);
    });
    $refund = ($this->due)();
    $this->pair->on(fn () => Back::play(PracticeRefund::OnItsWay));
    $this->pair->on(($this->sends)($refund));
    $this->clock->advance('25 hours');
    $this->pair->on(function () use ($refund): void {
        Back::ask($refund->id);
        $asked = app(TellPanel::class)->ask($this->ann, $refund->id, false, 'Not in the panel today.');
        app(DecideApproval::class)->handle($this->ben, $asked->id, true);
        Back::play(PracticeRefund::Refunded);
    });
    $id = $this->pair->on(fn (): string => Refund::query()->where('status', 'approved')->sole()->id);
    $again = fn () => app(RetryRefund::class)->again($this->ann, $id);
    $wallet = fn (): string => app(RetryRefund::class)->intoWallet($this->ben, $id, 'The patient said yes on the phone.')->status;
    [$first, $second] = $againFirst ? [$again, $wallet] : [$wallet, $again];
    $said = null;
    $answer = $this->pair->raceThenAgain($level, function () use ($first, &$said): void {
        $said = RacePair::outcome($first)['error'];
    }, $second);
    // Whoever does the work once more after a serialization error finds it ended.
    expect($said)->toBe('bank_says_arrived')->and($answer['waited'])->toBeTrue()->and($answer['error'])->toBeIn(['bank_says_arrived', 'refund_not_parked'])
        ->and(array_column(($this->end)()[0], 1))->toBe(['failed', 'succeeded'])->and(($this->end)()[1])->toBe([])
        ->and($this->pair->on(fn (): int => Back::taken()))->toBe(1);
})->with(RacePair::LEVELS)->with(['again first' => true, 'the wallet first' => false]);

it('a held payment is let through while somebody, or the clock, sends it back: one of the two', function (string $level, string $other, bool $releaseFirst): void {
    $payment = ($this->pays)(button: PracticeButton::Risky);
    $this->clock->advance('24 hours');
    $release = fn (): bool => app(DecideHeldPayment::class)->release($this->ann, $payment->id, 'The bank said it is fine.');
    $refuse = $other === 'the clock' ? static function (): string {
        app()->call([new RefuseOldHeldPaymentsJob, 'handle']);

        return 'gone on';
    } : fn (): bool => app(DecideHeldPayment::class)->refuse($this->ben, $payment->id, 'The bank said it is not fine.');
    $answer = $releaseFirst ? $this->pair->raceThenAgain($level, $release, $refuse) : $this->pair->raceThenAgain($level, $refuse, $release);
    $toldByClock = $releaseFirst && $other === 'the clock';
    expect($answer)->toBe(['waited' => true, 'value' => $toldByClock ? 'gone on' : null, 'error' => $toldByClock ? null : 'nothing_waits'])
        ->and($this->pair->on(fn () => Refund::query()->where('reason_code', 'held_refused')->count()))->toBe($releaseFirst ? 0 : 1);
})->with(RacePair::LEVELS)->with(['a colleague', 'the clock'])->with(['let through first' => true, 'sent back first' => false]);

it('a patient gets one answer: the sentence or the refund', function (string $level, bool $refundFirst): void {
    $payment = ($this->pays)();
    $id = $this->pair->committed(fn (): string => RefundRequest::query()->create(['checkout_id' => $payment->checkout_id, 'asked_by' => $this->user->id, 'for_user_id' => $this->user->id,
        'reason' => 'The call was bad.', 'status' => 'open'])->id);
    $says = fn () => app(AnswerRequest::class)->handle($this->ben, $id, 'We called you, all is well now.');
    $gives = ($this->gives)($payment, $this->ann, 500, 500);
    $answer = $refundFirst ? $this->pair->raceThenAgain($level, $gives, $says) : $this->pair->raceThenAgain($level, $says, $gives);
    $row = $this->pair->on(fn (): RefundRequest => RefundRequest::query()->sole());
    expect($answer['error'])->toBe($refundFirst ? 'nothing_waits' : null)->and($row->status)->toBe('answered')->and([$row->answer === null, $row->refund_id === null])->toBe($refundFirst ? [true, false] : [false, true]);
})->with(RacePair::LEVELS)->with(['the refund first' => true, 'the sentence first' => false]);

it('holds no row while the bank is asked', function (string $what): void {
    $refund = ($this->due)();
    if ($what === 'ask') {
        $this->pair->on(($this->sends)($refund));
        $this->clock->advance('6 hours');
    }
    $basketId = $this->pair->on(fn (): string => Checkout::query()->sole()->id);
    $free = null;
    // Not an arrow function: that one would hand over a copy of $free.
    app()->bind(PracticeGateway::class, function () use ($refund, $basketId, &$free): PaymentGateway {
        return new class($refund->id, $basketId, $free) implements PaymentGateway
        {
            public function __construct(private readonly string $refundId, private readonly string $basketId, private mixed &$free) {}

            public function name(): string
            {
                return 'practice';
            }

            public function minimumTaka(): int
            {
                return 10;
            }

            public function clearingAccount(): string
            {
                return GatewayBinding::CLEARING;
            }

            public function open(PaymentOrder $order): BankPage
            {
                throw new LogicException('not asked for');
            }

            public function ask(string $tranId, ?string $valId = null): array
            {
                return [];
            }

            public function refund(RefundOrder $order): BankRefund
            {
                $this->free = $this->isFree();

                return new BankRefund('processing', 'REF-1');
            }

            public function refundState(RefundOrder $order): BankRefund
            {
                $this->free = $this->isFree();

                return new BankRefund('processing', 'REF-1');
            }

            /** Another connection takes both rows at once, and sees what was written before the call. */
            private function isFree(): bool
            {
                $other = DB::connection('race_pair_watch');

                return $other->transaction(fn (): bool => $other->select('SELECT id FROM checkouts WHERE id = ? FOR UPDATE NOWAIT', [$this->basketId]) !== []
                    && ($other->select('SELECT status FROM refunds WHERE id = ? FOR UPDATE NOWAIT', [$this->refundId])[0]->status ?? null) === 'initiated');
            }
        };
    });
    $this->pair->on(fn () => $what === 'ask' ? app(AskBankAboutRefund::class)->handle($refund->id) : app(SendRefund::class)->handle($refund->id));
    expect($free)->toBeTrue();
})->with(['send', 'ask']);
