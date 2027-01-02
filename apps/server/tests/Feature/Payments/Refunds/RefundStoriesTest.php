<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Actions\Refunds\DecideRefund;
use App\Modules\Payments\Actions\Refunds\RefundByHand;
use App\Modules\Payments\Actions\Refunds\RetryRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\RefundOrder;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Gateway\PracticeGateway;
use App\Modules\Payments\Gateway\PracticeRefund;
use App\Modules\Payments\Jobs\RefuseOldHeldPaymentsJob;
use App\Modules\Payments\Jobs\SettleBookingDebtsJob;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\HandRefund;
use App\Modules\Payments\Support\PaymentProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;
use Tests\Support\SumsFixtures as Sums;

uses(RefreshDatabase::class);

/*
 * Random stories of giving money back (plan-WP-13 "Proof"), after the model of MoneyStoriesTest: three paid consults of one patient, three
 * people of finance, and in any order cancels, refunds by hand, a yes or a no, a bank that takes, refuses, cancels or says nothing, the
 * wallet, the panel and held payments. After every step the books must say what the lists say, and the bank never got one order twice.
 *
 * REFUND_STORY_SEED=<seed> plays one again, and with REFUND_STORIES so many from there. A normal run plays 40 (three minutes), a release 10,000 in parts.
 */

final class Pay13RefundStory
{
    /** @var list<string> */
    public array $said = [];

    private readonly Randomizer $dice;

    public function __construct(private readonly object $test, public readonly int $seed)
    {
        $this->dice = new Randomizer(new Mt19937($seed));
    }

    public function play(): void
    {
        [$this->test->user, $person] = BookingFixtures::signedUp();
        $this->test->staff = array_map(static fn (string $name): User => OfficeFixtures::office(['FIN'], $name), ['Ann Office', 'Ben Office', 'Cem Office']);
        $doctor = CalendarFixtures::doctor();
        Pay::set('refunds.retry_count', $this->number(1, 3));
        // Two of them may be held by the bank, and the third is booked all the same.
        Pay::set('booking.max_unpaid', 3);
        foreach ([17, 18, 19] as $day) {
            $booking = Pay::booked($this->test->user, $person->id, BookingFixtures::slot($doctor, "2027-01-{$day} 09:00"));
            $fee = $this->one([500, 333, 1900, 2600]);
            DB::table('bookings')->where('id', $booking->id)->update(['fee_taka' => $fee]);
            $id = (string) Pay::start($this->test->user, $booking->id, shown: $fee)->paymentId;
            Pay::press($id, $this->one([PracticeButton::Paid, PracticeButton::Paid, PracticeButton::Risky]));
            Pay::check($id);
        }
        for ($step = 0; $step < 16; $step++) {
            $what = $this->one(['hand', 'hand', 'decide', 'decide', 'cancel', 'over', 'bank', 'bank', 'time', 'time', 'time', 'long', 'wallet', 'stuck', 'panel', 'approve', 'held']);
            $this->said[] = $what;
            app()->forgetScopedInstances();
            $this->{$what}();
            $this->isRight();
        }
        $this->ends();
    }

    private function hand(): void
    {
        $payment = $this->one(Payment::query()->orderBy('id')->get()->all());
        $ask = fn (int $left) => app(RefundByHand::class)->handle($this->staff(), new HandRefund($payment->checkout_id, 'complaint', 'The line broke down.',
            $this->number(0, 2) === 0 ? null : $this->number(1, 900), $this->number(0, 1) === 0, $left));
        $problem = $this->may(fn () => $ask(1));
        if ($problem instanceof PaymentProblem && $problem->problem === 'left_changed') {
            app()->forgetScopedInstances();
            $this->may(fn () => $ask($problem->facts['left_taka']));
        }
    }

    private function decide(): void
    {
        $refund = Refund::query()->where('status', 'requested')->orderBy('id')->first();
        if ($refund !== null) {
            $this->may(fn () => app(DecideRefund::class)->handle($this->staff(), $refund->id, $this->number(1, 3) > 1));
        }
    }

    private function cancel(): void
    {
        $booking = $this->one(Booking::query()->orderBy('id')->get()->all());
        $this->may(fn () => MyBookingFixtures::cancel($this->test->user, $booking->id, 10000, $this->one(['wallet', 'original_method'])));
        app()->forgetScopedInstances();
        app(SettleBookingDebts::class)->handle($booking->id);
    }

    /** One consult is over: now the doctor can bear their part. */
    private function over(): void
    {
        DB::table('bookings')->where('status', 'confirmed')->orderBy('id')->limit(1)->update(['status' => 'completed']);
    }

    private function bank(): void
    {
        $payment = $this->one(Payment::query()->orderBy('id')->get()->all());
        $how = $this->one(PracticeRefund::cases());
        $this->said[] = $how->value;
        Back::play($how, $payment);
    }

    private function time(): void
    {
        $this->test->clock->advance($this->one(['10 minutes', '6 hours', '25 hours']));
        Back::due();
    }

    private function long(): void
    {
        $this->test->clock->advance('11 days');
        Back::due();
        app()->call([new RefuseOldHeldPaymentsJob, 'handle']);
    }

    private function wallet(): void
    {
        $refund = Refund::query()->where('status', 'approved')->orderBy('id')->first();
        if ($refund !== null) {
            $this->may(fn () => app(RetryRefund::class)->intoWalletByPayer($this->test->user, $refund->id));
        }
    }

    private function stuck(): void
    {
        $refund = Refund::query()->where('status', 'approved')->orderByDesc('id')->first();
        if ($refund !== null) {
            $this->may(fn () => $this->number(0, 1) === 0 ? app(RetryRefund::class)->again($this->staff(), $refund->id) : app(RetryRefund::class)->intoWallet($this->staff(), $refund->id, 'The patient said yes on the phone.'));
        }
    }

    private function panel(): void
    {
        $refund = Refund::query()->where('status', 'initiated')->orderBy('id')->first();
        if ($refund !== null) {
            $this->look($refund, $this->staff());
        }
    }

    /**
     * What finance says of the panel is what the bank did, and the bank stays with an end that somebody has seen. "Not arrived" for money
     * that the bank gives back later is a mistake of two people: then it refuses the second order for ever, and that is right.
     */
    private function look(Refund $refund, User $by): void
    {
        $payment = Payment::query()->findOrFail($refund->payment_id);
        try {
            $seen = app(PracticeGateway::class)->refundState(new RefundOrder((string) $refund->gateway_refund_no, (string) $payment->gateway_bank_tran_id, $refund->to_send_taka))->state;
        } catch (GatewayFailed $e) {
            $seen = $e->why;
        }
        if (in_array($seen, ['done', 'refused', 'refund_cancelled'], true)) {
            $this->may(fn () => app(TellPanel::class)->ask($by, $refund->id, $seen === 'done', 'Seen in the panel today.'));
        }
    }

    private function approve(): void
    {
        $row = MoneyApproval::query()->where('status', 'pending')->orderBy('id')->first();
        if ($row !== null) {
            $this->may(fn () => app(DecideApproval::class)->handle($this->staff(), $row->id, $this->number(1, 3) > 1));
            $this->debts();
        }
    }

    private function held(): void
    {
        $payment = Payment::query()->where('status', 'on_hold')->orderBy('id')->first();
        if ($payment !== null) {
            $this->may(fn () => app(DecideHeldPayment::class)->{$this->one(['release', 'refuse'])}($this->staff(), $payment->id, 'We asked the bank about it.'));
            $this->debts();
        }
    }

    /** What the scheduler does every five minutes: a payment that was let go too late is a debt of its booking, and becomes a refund here. */
    private function debts(): void
    {
        app()->forgetScopedInstances();
        app()->call([new SettleBookingDebtsJob, 'handle']);
    }

    /** Everybody does their work: the bank gives a clear word, finance answers, and nothing stays open. */
    private function ends(): void
    {
        $this->said[] = 'the end';
        app()->call([new RefuseOldHeldPaymentsJob, 'handle']);
        foreach (Payment::query()->whereNotNull('gateway_bank_tran_id')->get() as $payment) {
            Back::play(PracticeRefund::Refunded, $payment);
        }
        for ($round = 0; $round < 6; $round++) {
            $this->test->clock->advance('25 hours');
            app()->call([new RefuseOldHeldPaymentsJob, 'handle']);
            foreach (Refund::query()->where('status', 'requested')->orderBy('id')->get() as $refund) {
                foreach ($this->test->staff as $staff) {
                    app()->forgetScopedInstances();
                    $this->may(fn () => app(DecideRefund::class)->handle($staff, $refund->id, true));
                }
            }
            foreach (Refund::query()->where('status', 'approved')->whereNotNull('retry_of_id')->whereNull('next_check_at')->pluck('id') as $id) {
                // It may have arrived under an earlier number: then it ends here.
                $this->may(fn () => app(RetryRefund::class)->again($this->test->staff[0], $id));
            }
            // Cancelled at the bank, or lost: the panel says that it did not arrive.
            foreach (Refund::query()->where('status', 'initiated')->orderBy('id')->get() as $refund) {
                $this->look($refund, $this->test->staff[0]);
            }
            foreach (MoneyApproval::query()->where('status', 'pending')->pluck('id') as $id) {
                foreach ($this->test->staff as $staff) {
                    app()->forgetScopedInstances();
                    $this->may(fn () => app(DecideApproval::class)->handle($staff, $id, true));
                }
            }
            $this->debts();
            Back::due();
            $this->isRight();
        }
        $this->same('nothing is owed any more', [0, 0], [Pay::balances()[2210] ?? 0, Refund::query()->whereIn('status', ['requested', 'approved', 'initiated'])->count()]);
    }

    private function isRight(): void
    {
        Pay::commitChecks();
        $balances = Pay::balances();
        $debit = array_sum(array_intersect_key($balances, array_flip([1000, 1100, 1200, 5110, 5120, 5140, 5150])));
        $this->same('both sides of the books', $debit, array_sum($balances) - $debit);
        $this->same('nothing below zero', [], array_filter($balances, static fn (int $taka): bool => $taka < 0));
        $came = (int) Payment::query()->whereNotNull('journal_entry_id')->sum('amount_taka');
        $went = (int) Refund::query()->where('status', 'succeeded')->sum('cash_taka');
        $this->same('at the bank is what came less what has arrived', $came - $went, $balances[1100] ?? 0);
        $risk = (int) Payment::query()->where('status', 'on_hold')->where('hold_reason', 'risk')->sum('amount_taka');
        $this->same('what we owe is on the list of refunds', (int) Refund::query()->whereIn('status', ['approved', 'initiated'])->sum('to_send_taka') + $risk, $balances[2210] ?? 0);
        // The file of the bank is compared with cash_taka, also after the arrival, when to_send_taka is 0 (MatchBankRows).
        $this->same('all of the part for the card is sent, never less', 0, Refund::query()->whereIn('status', ['approved', 'initiated'])->whereColumn('to_send_taka', '<>', 'cash_taka')->count());
        $this->same('never more to the card than the payment brought', [], DB::select("SELECT p.id FROM payments p JOIN refunds r ON r.payment_id = p.id
            WHERE r.status IN ('requested','approved','initiated','succeeded') GROUP BY p.id HAVING sum(r.cash_taka) > p.amount_taka"));
        $this->same('never more than the basket cost, wallet and card together', [], DB::select("SELECT c.id FROM checkouts c JOIN refunds r ON r.checkout_id = c.id
            WHERE r.status IN ('requested','approved','initiated','succeeded') GROUP BY c.id HAVING sum(r.amount_taka) > c.subtotal_taka + c.dues_added_taka"));
        $this->same('nobody asked and agreed at once', 0, Refund::query()->whereNotNull('requested_by')->whereColumn('requested_by', 'approved_by')->where('amount_taka', '>', 2000)->count());
        $this->same('the night finds nothing in our sums', Sums::nothing(), Sums::found());
        foreach (Payment::query()->whereNotNull('gateway_bank_tran_id')->get() as $payment) {
            $sent = Refund::query()->where('payment_id', $payment->id)->whereNotNull('gateway_refund_no')->distinct()->count('gateway_refund_no');
            $taken = app(PracticeGateway::class)->refundsTaken((string) $payment->gateway_bank_tran_id);
            $this->same('the bank got no order that we did not write down', true, $taken <= $sent);
        }
    }

    private function same(string $what, mixed $want, mixed $is): void
    {
        expect($is)->toBe($want, "story {$this->seed}: {$what}. ".implode(', ', $this->said).'. '.json_encode([Pay::balances(), Pay::refunds()]));
    }

    /** What the app refuses to do changes nothing; everything else that is thrown is a fault. */
    private function may(Closure $do): ?Throwable
    {
        try {
            $do();
        } catch (BookingProblem|PaymentProblem|NotFoundHttpException $e) {
            return $e;
        }

        return null;
    }

    private function staff(): User
    {
        return $this->one($this->test->staff);
    }

    private function number(int $from, int $to): int
    {
        return $this->dice->getInt($from, $to);
    }

    /**
     * @template T
     *
     * @param  non-empty-list<T>  $of
     * @return T
     */
    private function one(array $of): mixed
    {
        return $of[$this->number(0, count($of) - 1)];
    }
}

it('gives back every taka once in a random story', function (int $seed): void {
    $this->clock = Pay::boot();
    $story = new Pay13RefundStory($this, $seed);
    try {
        $story->play();
    } catch (Throwable $e) {
        throw new RuntimeException("story {$seed} [".implode(', ', $story->said).']: '.$e->getMessage(), previous: $e);
    }
})->with(function (): array {
    $from = getenv('REFUND_STORY_SEED');
    $first = $from !== false ? (int) $from : 20261228;

    return range($first, $first + max(1, (int) (getenv('REFUND_STORIES') ?: ($from !== false ? 1 : 40))) - 1);
});
