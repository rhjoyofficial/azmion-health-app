<?php

declare(strict_types=1);

use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Jobs\ReleaseUnpaidBookingsJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Payments\Actions\Checkout\LetGoOfBasket;
use App\Modules\Payments\Actions\Checkout\SettlePayment;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Actions\Checkout\StopPayment;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Actions\Wallet\AskBankAboutWalletPayout;
use App\Modules\Payments\Actions\Wallet\AskWalletPayout;
use App\Modules\Payments\Actions\Wallet\StopWalletPayout;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Gateway\PracticeRefund;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\PayoutAccount;
use App\Modules\Payments\Support\WalletOut;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PassStandIn;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PerkFixtures as Perks;
use Tests\Support\RefundFixtures as Back;
use Tests\Support\SumsFixtures as Sums;

uses(RefreshDatabase::class);

/*
 * Random stories of paying and paying back (plan-WP-13 "Proof"): one patient, several bookings, and in any order taps, answers of the
 * bank, cancels, times that run out, a dearer doctor, debts. After every step the money must be right, and at the end every taka is
 * somewhere. A story that breaks says its seed and its steps: MONEY_STORY_SEED=<seed> plays it again, and with MONEY_STORIES so many from there.
 *
 * A normal run plays 50, a release 10,000 in parts (MONEY_STORIES). Not played here: two connections (Wp13MoneyRaceTest), a second person,
 * refunds that are sent to the bank or by hand, and a pass that is paid at the bank (PassMoneyTest).
 */

const PAY13_STORY_STEPS = 14;

/** One story. */
final class Pay13Story
{
    /** @var list<string> */
    public array $said = [];

    private readonly Randomizer $dice;

    /** @var list<string> */
    private array $slots = [];

    private bool $passThrough;

    /** The tokens that end while the story runs, until they have ended. */
    private ?string $short = null;

    public function __construct(public readonly int $seed)
    {
        $this->dice = new Randomizer(new Mt19937($seed));
    }

    public function play(object $test): void
    {
        $test->passes = PassStandIn::bind();
        [$test->user, $test->person] = BookingFixtures::signedUp();
        $test->office = OfficeFixtures::office();
        $doctors = [CalendarFixtures::doctor(), CalendarFixtures::doctor()];
        foreach (range(0, 5) as $day) {
            $this->slots[] = BookingFixtures::slot($doctors[$day % 2], sprintf('2027-01-%d 09:00', 16 + $day));
        }
        $this->passThrough = $this->chance(25);
        Pay::set('payments.money_model', $this->passThrough ? 'pass_through' : 'platform_collects');
        Pay::set('refunds.destination', $this->one(['patient_choice', 'patient_choice', 'wallet', 'original_method']));
        if ($this->chance(60)) {
            Pay::wallet($test->user->id, $this->number(1, 900));
        }
        // plan-WP-14: a code that can be used twice, a step, and tokens of which some end while the story runs.
        Perks::coupon(['value_taka' => $this->one([50, 333, 1000]), 'max_uses' => 2, 'max_uses_per_user' => 2]);
        if ($this->chance(50)) {
            Perks::loyalty($test->user->id, $this->one([300, 1000, 3333]));
        }
        if ($this->chance(70)) {
            $this->short = Perks::tokens($test->user->id, 120 * $this->number(1, 60), '2039-01-01 00:00:00+00')->id;
            Perks::tokens($test->user->id, 120 * $this->number(1, 300) + 7);
        }
        $this->book($test);
        for ($step = 0; $step < PAY13_STORY_STEPS; $step++) {
            $what = $this->one(['book', 'tap', 'tap', 'tap', 'press', 'press', 'press', 'ask', 'ask', 'ask', 'cancel', 'office', 'time', 'long', 'debts', 'pass', 'pass', 'due', 'out', 'out', 'stop', 'held']);
            $this->said[] = $what;
            $this->{$what}($test);
            $this->isRight($test);
        }
        $this->ends($test);
    }

    private function book(object $test): void
    {
        $slot = array_shift($this->slots);
        if ($slot === null) {
            return;
        }
        $this->may(function () use ($test, $slot): void {
            $booking = Pay::booked($test->user, $test->person->id, $slot);
            DB::table('bookings')->where('id', $booking->id)->update(['fee_taka' => $this->one([500, 333, 1250, 60, 10]), 'platform_fee_bp' => $this->one([2000, 1000, 3333, 0])]);
        });
    }

    private function tap(object $test): void
    {
        $booking = $this->one(Booking::query()->orderBy('id')->get()->all());
        $useWallet = $this->chance(50);
        $code = $this->one([null, 'WELCOME50', 'WELCOME50']);
        $tokenTaka = $this->chance(50) ? $this->number(1, 120) : 0;
        $start = fn (int $shown) => Perks::start($test->user, $booking->id, $shown, $code, $tokenTaka, $useWallet);
        $problem = $this->may(fn () => $start(1));
        if ($problem instanceof PaymentProblem && $problem->field === 'coupon') {
            $code = null;
            $problem = $this->may(fn () => $start(1));
        }
        if ($problem instanceof PaymentProblem && $problem->problem === 'price_changed') {
            $this->said[] = "pays {$problem->facts['quote']['to_pay_taka']}".($useWallet ? ' with the wallet' : '').($code === null ? '' : ' with the code')." and {$tokenTaka} in tokens";
            $this->may(fn () => $start($problem->facts['quote']['to_pay_taka']));
        }
    }

    private function press(): void
    {
        $payment = $this->onePayment();
        if ($payment !== null) {
            $button = $this->chance(55) ? PracticeButton::Paid : $this->one(PracticeButton::cases());
            $this->said[] = $button->value;
            $this->may(fn () => Pay::press($payment->id, $button));
        }
    }

    private function ask(): void
    {
        $payment = $this->onePayment();
        if ($payment !== null) {
            $this->may(fn () => Pay::check($payment->id));
        }
    }

    private function cancel(object $test): void
    {
        $booking = $this->one(Booking::query()->orderBy('id')->get()->all());
        foreach ([null, 10000, 5000] as $share) {
            if ($this->may(fn () => MyBookingFixtures::cancel($test->user, $booking->id, $share, $share === null ? null : $this->one(['wallet', 'original_method']))) === null) {
                break;
            }
        }
    }

    private function office(object $test): void
    {
        $booking = $this->one(Booking::query()->orderBy('id')->get()->all());
        foreach ([[true, null], [false, 10000], [false, 5000], [false, null]] as [$all, $share]) {
            app()->forgetScopedInstances();
            $by = CancelBy::office($test->office, $all, $share, 'The patient called us.', MyBookingFixtures::version($booking->id));
            if ($this->may(fn () => app(CancelBooking::class)->handle($booking->id, $by)) === null) {
                break;
            }
        }
    }

    /** Minutes go by: a kept time may run out. */
    /** Some tokens end at 12:00 of the story. The database asks the real clock, so from that moment their end lies before both clocks. */
    private function later(object $test, string $by): void
    {
        $test->clock->advance($by);
        if ($this->short !== null && $test->clock->now()->greaterThanOrEqualTo('2027-01-15 12:00:00')) {
            Perks::past('token_lots', $this->short, ['expires_at' => '2026-12-01 00:00:00+00']);
            $this->short = null;
        }
    }

    private function time(object $test): void
    {
        $this->later($test, $this->number(1, 25).' minutes');
        $this->sweep();
    }

    private function long(object $test): void
    {
        $this->later($test, $this->number(1, 9).' hours');
        $this->sweep();
    }

    private function sweep(): void
    {
        app()->forgetScopedInstances();
        app()->call([new ReleaseUnpaidBookingsJob, 'handle']);
        foreach (Checkout::query()->orderBy('id')->pluck('id') as $id) {
            app()->forgetScopedInstances();
            app(LetGoOfBasket::class)->handle($id);
        }
    }

    private function debts(): void
    {
        foreach (Booking::query()->orderBy('id')->pluck('id') as $id) {
            app()->forgetScopedInstances();
            app(SettleBookingDebts::class)->handle($id);
        }
    }

    /** Another doctor: a dearer one with the difference as a due, a cheaper one with the difference back. `pass_through` is in PassMoneyTest. */
    private function pass(object $test): void
    {
        $booking = Booking::query()->where('status', 'confirmed')->whereNull('refund_bp')->where('fee_taka', '>', 0)
            ->whereNotExists(fn ($query) => $query->from('booking_interventions')->whereColumn('booking_id', 'bookings.id'))->orderBy('id')->first();
        if ($booking === null || $this->passThrough) {
            return;
        }
        $isDearer = $this->chance(60);
        $passId = PassStandIn::pass($booking, $isDearer ? $booking->fee_taka + $this->number(1, 400) : $this->number(0, $booking->fee_taka));
        $this->said[] = $isDearer ? 'dearer' : 'not dearer';
        app()->forgetScopedInstances();
        $this->may(fn () => $isDearer ? $test->passes->yesAndOwe($passId, $test->user) : $test->passes->handOver($passId));
    }

    /** An open due is paid alone, at the bank or from the wallet. */
    private function due(object $test): void
    {
        $due = PatientDue::query()->where('status', 'open')->orderBy('id')->first();
        if ($due === null) {
            return;
        }
        $useWallet = $this->chance(50);
        $pay = function (int $shown) use ($test, $due, $useWallet): void {
            app()->forgetScopedInstances();
            app(StartPayment::class)->handle($test->user, 'fee_difference', $due->id, $useWallet, $shown);
        };
        $problem = $this->may(fn () => $pay(1));
        if ($problem instanceof PaymentProblem && $problem->problem === 'price_changed') {
            $this->may(fn () => $pay($problem->facts['quote']['to_pay_taka']));
        }
    }

    /** Money out of the wallet: what is on its way hears from the bank, a request that waits is stopped, and there is a new one. */
    private function out(object $test): void
    {
        foreach (WalletPayout::query()->whereIn('status', WalletOut::RUNNING)->orderBy('id')->get() as $row) {
            app()->forgetScopedInstances();
            if ($row->status === 'requested') {
                $this->may(fn () => app(StopWalletPayout::class)->handle($test->user, $row->id));

                continue;
            }
            app(AskBankAboutWalletPayout::class)->handle($row->id);
        }
        app()->forgetScopedInstances();
        $most = app(WalletOut::class)->mostTaka($test->user->id);
        foreach (array_keys(app(WalletOut::class)->toCards($test->user->id)) as $paymentId) {
            Back::play($this->one([PracticeRefund::Refunded, PracticeRefund::Refunded, PracticeRefund::Refused, PracticeRefund::Lost]), Payment::query()->findOrFail($paymentId));
        }
        $taka = $this->number(1, $most + 1);
        $this->said[] = "asks {$taka} of {$most}";
        $this->may(fn () => app(AskWalletPayout::class)->handle($test->user, $taka, new PayoutAccount('Rahima Khatun', 'Sample Bank', 'Mirpur', '1234567890123')));
    }

    private function stop(object $test): void
    {
        $basket = Checkout::query()->where('status', 'awaiting_payment')->orderBy('id')->first();
        if ($basket !== null) {
            app()->forgetScopedInstances();
            app(StopPayment::class)->handle($test->user, $basket->id);
        }
    }

    /** Finance decides about a held payment. */
    private function held(): void
    {
        foreach (Payment::query()->where('status', 'on_hold')->orderBy('id')->get() as $payment) {
            app()->forgetScopedInstances();
            $payment->hold_reason === 'risk' && $this->chance(50) ? app(SettlePayment::class)->release($payment->id) : app(SettlePayment::class)->refuse($payment->id);
        }
    }

    /** Everybody goes home: the bank has said its last word, no time is kept any more, finance has decided, debts are settled. */
    private function ends(object $test): void
    {
        $this->said[] = 'the end';
        $this->later($test, '3 hours');
        $this->sweep();
        foreach (Payment::query()->orderBy('id')->pluck('id') as $id) {
            $this->may(fn () => Pay::check($id));
        }
        $this->held();
        $this->sweep();
        $this->debts();
        $this->isRight($test);

        $balances = Pay::balances();
        $costs = (int) Booking::query()->whereNotNull('checkout_id')->get()->sum(function (Booking $booking): int {
            $isPassed = DB::table('booking_interventions')->where('booking_id', $booking->id)->exists();
            $price = $isPassed ? $booking->fee_taka : (int) Checkout::query()->findOrFail($booking->checkout_id)->subtotal_taka;

            return $booking->refund_bp === null || $booking->refund_reason === 'hold_expired_paid' ? $price : $price - intdiv(2 * $price * $booking->refund_bp + 10000, 20000);
        });
        $this->same('no debt is open', 0, Booking::query()->whereNotNull('refund_bp')->whereNull('refund_settled_at')->count());
        $this->same('nothing is put aside any more', 0, $balances[2220] ?? 0);
        $this->same('no due lies in a basket', 0, DB::table('patient_dues')->whereNotNull('in_checkout_id')->count());
        $this->same('the doctors and we have what the consults cost', $costs, ($balances[2100] ?? 0) + ($balances[4110] ?? 0) + ($balances[4100] ?? 0));
        $this->same('nothing was given away', 0, $balances[5150] ?? 0);
        $this->same('no money waits for its refund', Sums::nothing(), Sums::found());
    }

    private function isRight(object $test): void
    {
        Pay::commitChecks();
        $balances = Pay::balances();
        $debit = array_sum(array_intersect_key($balances, array_flip([1000, 1100, 1200, 5100, 5105, 5110, 5120, 5130, 5140, 5150])));
        $this->same('both sides of the books', $debit, array_sum($balances) - $debit);
        $this->same('nothing below zero', [], array_filter($balances, fn (int $taka): bool => $taka < 0));
        $this->same('the bank gave what stands as paid or held for its risk', (int) Payment::query()->where(fn ($query) => $query->where('status', 'paid')
            ->orWhere(fn ($query) => $query->where('status', 'on_hold')->where('hold_reason', 'risk')))->sum('amount_taka')
            - (int) WalletPayout::query()->whereNotNull('payment_id')->where('status', 'paid')->sum('amount_taka'), $balances[1100] ?? 0);
        $this->same('what we owe back is on a list', (int) DB::table('refunds')->sum('to_send_taka') + (int) Payment::query()->where('status', 'on_hold')->where('hold_reason', 'risk')->sum('amount_taka')
            + $this->lateMoneyOnABooking() + (int) WalletPayout::query()->whereIn('status', ['approved', 'initiated'])->sum('amount_taka'), $balances[2210] ?? 0);
        $this->same('the open dues', (int) DB::table('patient_dues')->where('status', 'open')->sum(DB::raw('amount_taka - netted_taka')), $balances[1200] ?? 0);
        $this->same('the wallet put aside is in living baskets', (int) Checkout::query()->where('status', 'awaiting_payment')->sum('wallet_used_taka'), $balances[2220] ?? 0);
        $this->same('the doctors wait for their shares', (int) DB::table('doctor_earnings')->sum(DB::raw('share_taka - clawed_back_taka')), $balances[2100] ?? 0);
        $gone = (int) DB::table('token_holds')->where('closed_as', 'spent')->sum('tokens') - (int) DB::table('perk_returns')->sum('tokens');
        $this->same('the taka of the tokens are the tokens that are gone', $gone, 120 * ($balances[5130] ?? 0));
        $this->same('what is put aside of the tokens is in living baskets', (int) Checkout::query()->where('status', 'awaiting_payment')->sum('tokens_spent'),
            (int) DB::table('token_holds')->whereNull('closed_at')->sum('tokens'));
        $this->same('never more back of a discount than it gave', [], DB::select('SELECT c.id FROM checkouts c JOIN perk_returns r ON r.checkout_id = c.id GROUP BY c.id
            HAVING sum(r.tier_taka) > c.perk_discount_taka + c.loyalty_discount_taka OR sum(r.coupon_taka) > c.coupon_discount_taka OR sum(r.token_taka) > c.token_discount_taka'));
        $this->same('a code is never used more often than it may be', true, DB::table('coupon_redemptions')->whereNull('reversed_at')->count() <= 2);
        $live = "r.status IN ('requested','approved','initiated','succeeded')";
        $this->same('never more to the card than the payment brought', [], DB::select("SELECT p.id FROM payments p JOIN refunds r ON r.payment_id = p.id
            WHERE {$live} GROUP BY p.id HAVING sum(r.cash_taka) > p.amount_taka"));
        $this->same('never more out of a basket than was paid for it', [], DB::select("SELECT c.id FROM checkouts c JOIN refunds r ON r.checkout_id = c.id
            LEFT JOIN payments p ON p.id = r.payment_id WHERE {$live} AND p.unused_reason IS NULL
            GROUP BY c.id HAVING sum(r.amount_taka) > c.money_paid_taka"));
        $this->same('all back means nothing for the doctor', 0, DB::table('doctor_earnings')->join('bookings', 'bookings.id', '=', 'doctor_earnings.booking_id')
            ->where('bookings.refund_bp', 10000)->whereNotNull('bookings.refund_settled_at')->whereRaw('share_taka > clawed_back_taka')->count());
        $this->same('nobody waits for a consult without having paid', 0, Booking::query()->where('status', 'confirmed')->whereNull('checkout_id')->count());
        $this->same('the night finds nothing in our sums', Sums::nothing($this->lateMoney()->where('payments.paid_at', '<=', $test->clock->now()->subHour())->pluck('payments.id')->all()), Sums::found());
    }

    /** S8: the money is owed back, and the booking carries the debt until its refund is written. */
    private function lateMoneyOnABooking(): int
    {
        return (int) $this->lateMoney()->sum('payments.amount_taka');
    }

    /** @return Builder<Payment> */
    private function lateMoney(): Builder
    {
        return Payment::query()->join('checkouts', 'checkouts.id', '=', 'payments.checkout_id')->join('bookings', 'bookings.id', '=', 'checkouts.purpose_id')
            ->where('payments.status', 'paid')->whereNotNull('payments.unused_reason')->whereNull('bookings.refund_settled_at')
            ->whereNotExists(fn ($query) => $query->from('refunds')->whereColumn('refunds.payment_id', 'payments.id'));
    }

    private function same(string $what, mixed $want, mixed $is): void
    {
        expect($is)->toBe($want, "story {$this->seed}: {$what}. ".implode(', ', $this->said).'. '.json_encode(Pay::balances()));
    }

    /** What the app refuses to do changes nothing; everything else that is thrown is a fault. */
    private function may(Closure $do): ?Throwable
    {
        try {
            $do();
        } catch (BookingProblem|PaymentProblem|GatewayFailed|ValidationException $e) {
            return $e;
        }

        return null;
    }

    private function onePayment(): ?Payment
    {
        $all = Payment::query()->orderBy('id')->get()->all();

        return $all === [] ? null : $this->one($all);
    }

    private function chance(int $percent): bool
    {
        return $this->number(1, 100) <= $percent;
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

it('keeps every taka in a random story', function (int $seed): void {
    $this->clock = Pay::boot();
    $story = new Pay13Story($seed);
    try {
        $story->play($this);
    } catch (Throwable $e) {
        throw new RuntimeException("story {$seed} [".implode(', ', $story->said).']: '.$e->getMessage(), previous: $e);
    }
})->with(function (): array {
    $from = getenv('MONEY_STORY_SEED');
    $first = $from !== false ? (int) $from : 20261224;

    return range($first, $first + max(1, (int) (getenv('MONEY_STORIES') ?: ($from !== false ? 1 : 50))) - 1);
});
