<?php

declare(strict_types=1);

use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Checkout\StopPayment;
use App\Modules\Payments\Actions\Earnings\LeftShare;
use App\Modules\Payments\Actions\Refunds\RefundByHand;
use App\Modules\Payments\Actions\Refunds\RetryRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Gateway\PracticeRefund;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\HandRefund;
use App\Modules\Perks\Models\TokenLot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PassStandIn;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PerkFixtures as Perks;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * Where every taka of a consult with discounts stands (plan-WP-14 decisions 2 to 5). The fee is 500, our part of it 100; the step pays 50,
 * the code 50, tokens 20, the wallet 30 and the card 350. The consult begins on 17 January at 9:00.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
    $this->coupon = Perks::coupon();
    Perks::loyalty($this->user->id);
    $this->lot = Perks::tokens($this->user->id, 60000);
    Pay::wallet($this->user->id, 30);
    $this->pay = fn (): Payment => Perks::paid($this->user, $this->booking->id, 350, 'WELCOME50', 20, useWallet: true);
    $this->back = function (int $bp): void {
        if ($bp < 10000) {
            $this->clock->set('2027-01-16 17:00:00');
        }
        MyBookingFixtures::cancel($this->user, $this->booking->id, $bp, 'original_method');
        app()->forgetScopedInstances();
        app(SettleBookingDebts::class)->handle($this->booking->id);
    };
    $this->byHand = function (int $taka, int $left): bool {
        $ann = $this->ann ??= OfficeFixtures::office(['FIN'], 'Ann Finance');
        DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'completed']);
        app()->forgetScopedInstances();

        return app(RefundByHand::class)->handle($ann, new HandRefund(Checkout::query()->sole()->id, 'complaint', 'The line broke down.', $taka, false, $left));
    };
});

afterEach(function (): void {
    Pay::commitChecks();
});

it('puts the code and the tokens aside while the bank page is open, and books none of it', function (): void {
    Perks::start($this->user, $this->booking->id, 350, 'WELCOME50', 20, useWallet: true);

    expect(Perks::parts())->toBe(['shop' => 0, 'loyalty' => 50, 'coupon' => 50, 'tokens' => 20, 'wallet' => 30, 'card' => 350])
        ->and(Perks::uses())->toBe(['open' => 1])->and(Perks::holds())->toBe(['open' => 2400])
        ->and(Pay::balances())->toBe([1000 => 30, 2220 => 30])->and(Perks::tokenBook())->toBe(['T1000' => 60000, 'T2000' => 60000])
        ->and(DB::table('checkout_lines')->orderByDesc('amount_taka')->orderBy('kind')->pluck('amount_taka', 'kind')->all())
        ->toBe(['doctor_service' => 500, 'token_discount' => -20, 'wallet' => -30, 'coupon_discount' => -50, 'loyalty_discount' => -50])
        ->and(Checkout::query()->sole()->subtotal_taka)->toBe(500);
});

it('is paid: the doctor has the whole share, and what we gave is our cost', function (): void {
    ($this->pay)();

    expect(Pay::balances())->toBe([1000 => 30, 1100 => 350, 2100 => 400, 4110 => 100, 5100 => 50, 5105 => 50, 5130 => 20])
        ->and(Perks::tokenBook())->toBe(['T1000' => 60000, 'T2000' => 57600, 'T3000' => 2400])->and(Perks::holds())->toBe(['spent' => 2400])->and(Perks::uses())->toBe(['open' => 1])
        ->and(DoctorEarning::query()->sole()->share_taka)->toBe(400)->and(Checkout::query()->sole()->only(['status', 'money_paid_taka']))->toBe(['status' => 'paid', 'money_paid_taka' => 380]);
});

it('gives code and tokens free when the attempt ends', function (): void {
    $started = Perks::start($this->user, $this->booking->id, 350, 'WELCOME50', 20, useWallet: true);
    Pay::press((string) $started->paymentId, PracticeButton::Failed);
    Pay::check((string) $started->paymentId);

    expect(Perks::uses())->toBe(['let_go' => 1])->and(Perks::holds())->toBe(['let_go' => 2400])->and(Pay::balances())->toBe([1000 => 30, 2200 => 30]);
    ($this->pay)();
    expect(Checkout::query()->sole()->status)->toBe('paid')->and(Perks::uses())->toBe(['let_go' => 1, 'open' => 1]);
});

it('opens the same page for a second tap with the same wish, and a new one for another wish', function (): void {
    $first = Perks::start($this->user, $this->booking->id, 380, 'WELCOME50', 20);
    expect(Perks::start($this->user, $this->booking->id, 380, 'welcome50', 20)->paymentId)->toBe($first->paymentId);

    $second = Perks::start($this->user, $this->booking->id, 390, 'WELCOME50', 10);
    expect($second->paymentId)->not->toBe($first->paymentId)->and(Perks::holds())->toBe(['let_go' => 2400, 'open' => 1200])->and(Perks::uses())->toBe(['let_go' => 1, 'open' => 1]);
});

it('asks again when the discount is another one than the page showed', function (): void {
    $problem = Pay::problem(fn () => Perks::start($this->user, $this->booking->id, 500, 'WELCOME50', 20));

    expect($problem->problem)->toBe('price_changed')->and($problem->facts['quote']['to_pay_taka'])->toBe(380)->and(Perks::uses())->toBe([])->and(Perks::holds())->toBe([]);
});

it('buys a consult without any money, and gives all of it back the same way', function (): void {
    DB::table('loyalty_status')->update(['tier_id' => null]);
    Perks::coupon(['code' => 'BIG300', 'value_taka' => 300, 'max_uses' => 3]);
    Pay::set('tokens.max_redeem_bp', 10000);
    $started = Perks::start($this->user, $this->booking->id, 0, 'BIG300', 200);

    expect($started->paymentId)->toBeNull()->and(Checkout::query()->sole()->status)->toBe('free')->and(BookingFixtures::state($this->booking->id)[0])->toBe('confirmed')
        ->and(Pay::balances())->toBe([1000 => 30, 2100 => 400, 2200 => 30, 4110 => 100, 5105 => 300, 5130 => 200]);

    ($this->back)(10000);
    expect(Refund::query()->count())->toBe(0)->and(Pay::balances())->toBe([1000 => 30, 2200 => 30])->and(Perks::uses())->toBe(['returned' => 1])
        ->and(Perks::returned())->toBe([['rule', 0, 300, 200]])->and(Perks::tokenBook()['T2000'])->toBe(60000);
});

describe('money goes back', function (): void {
    it('half of it: half of each discount too, and the code stays used', function (): void {
        ($this->pay)();
        ($this->back)(5000);

        expect(Pay::refunds())->toBe([['patient_cancel', 'approved', 190, 0, 190]])
            ->and(Pay::balances())->toBe([1000 => 30, 1100 => 350, 2100 => 200, 2210 => 190, 4110 => 50, 5100 => 25, 5105 => 25, 5130 => 10])
            ->and(Perks::returned())->toBe([['rule', 25, 25, 10]])->and(Perks::uses())->toBe(['open' => 1])->and(Perks::tokenBook()['T2000'])->toBe(58800);
        $lot = TokenLot::query()->where('source', 'refund_reissue')->sole();
        expect($lot->remaining)->toBe(1200)->and($lot->expires_at->equalTo($this->lot->expires_at))->toBeTrue();
    });

    it('all of it: nothing is left of it, and the code can be used again', function (): void {
        ($this->pay)();
        ($this->back)(10000);

        expect(Pay::refunds())->toBe([['patient_cancel', 'approved', 380, 30, 350]])->and(Pay::balances())->toBe([1000 => 30, 1100 => 350, 2200 => 30, 2210 => 350])
            ->and(Perks::returned())->toBe([['rule', 50, 50, 20]])->and(Perks::uses())->toBe(['returned' => 1])->and(Perks::tokenBook())->toBe(['T1000' => 62400, 'T2000' => 60000, 'T3000' => 2400]);
        $next = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        expect(Perks::quote($this->user->id, $this->person->id, $this->doctor, code: 'WELCOME50')->couponTaka)->toBe(50)->and($next->fee_taka)->toBe(500);
    });

    it('gives the code and the tokens back once, whatever becomes of the money at the bank', function (string $end, array $balances, array $states): void {
        Pay::set('refunds.retry_count', 1);
        Pay::set('refunds.on_its_way_days', 1);
        [$ann, $ben] = [OfficeFixtures::office(['FIN'], 'Ann Finance'), OfficeFixtures::office(['FIN'], 'Ben Finance')];
        $panel = function (Refund $refund) use ($ann, $ben): void {
            app()->forgetScopedInstances();
            app(DecideApproval::class)->handle($ben, app(TellPanel::class)->ask($ann, $refund->id, false, 'Not in the panel today.')->id, true);
        };
        $days = function (int $hours): void {
            $this->clock->advance("{$hours} hours");
            Back::due();
        };
        ($this->pay)();
        ($this->back)(10000);
        // The bank is silent about the first try, and two people read "not arrived".
        Back::play(PracticeRefund::NoAnswer);
        $days(1);
        $days(30);
        $panel(Refund::query()->sole());
        $parked = Refund::query()->where('status', 'approved')->sole();
        $retry = app(RetryRefund::class);

        if ($end === 'it arrived late') {
            Back::play(PracticeRefund::Refunded);
            expect(Pay::problem(fn () => $retry->again($ann, $parked->id))->problem)->toBe('bank_says_arrived');
        } elseif ($end === 'let go by hand') {
            expect(Pay::problem(fn () => $retry->again($ann, $parked->id))->problem)->toBe('bank_gives_no_answer');
            $days(24);
            $panel($parked);
            $retry->again($ann, $parked->id);
            // The bank holds the money for the first number, so it refuses the second one; then it pays the first.
            $last = Refund::query()->where('status', 'approved')->sole();
            Back::play(PracticeRefund::Refunded);
            expect($last->id)->not->toBe($parked->id)->and(Pay::problem(fn () => $retry->again($ann, $last->id))->problem)->toBe('bank_says_arrived');
        } else {
            Back::play(PracticeRefund::Cancelled);
            $retry->intoWallet($ann, $parked->id, 'The patient said yes on the phone.');
        }

        expect(Pay::balances())->toBe($balances)->and(array_column(Pay::refunds(), 1))->toBe($states)
            ->and(Perks::returned())->toBe([['rule', 50, 50, 20]])->and(Perks::uses())->toBe(['returned' => 1])->and(Perks::tokenBook())->toBe(['T1000' => 62400, 'T2000' => 60000, 'T3000' => 2400])
            ->and(TokenLot::query()->where('source', 'refund_reissue')->sole()->amount)->toBe(2400);
    })->with([
        ['it arrived late', [1000 => 30, 2200 => 30], ['failed', 'succeeded']],
        ['let go by hand', [1000 => 30, 2200 => 30], ['failed', 'failed', 'succeeded']],
        ['into the wallet', [1000 => 30, 1100 => 350, 2200 => 380], ['failed', 'rejected', 'succeeded']],
    ]);

    it('by hand: the same part of each, and the last taka takes all that is left', function (): void {
        ($this->pay)();
        expect(($this->byHand)(95, 380))->toBeTrue()
            ->and(Pay::balances())->toBe([1000 => 30, 1100 => 350, 2100 => 300, 2210 => 95, 4110 => 74, 5100 => 37, 5105 => 37, 5130 => 15]);

        expect(($this->byHand)(285, 285))->toBeTrue()
            ->and(Pay::balances())->toBe([1000 => 30, 1100 => 350, 2200 => 30, 2210 => 350])->and(Perks::returned())->toBe([['hand', 13, 13, 5], ['hand', 37, 37, 15]])
            ->and(Perks::uses())->toBe(['returned' => 1])->and(TokenLot::query()->where('source', 'refund_reissue')->sum('amount'))->toEqual(2400);
    });

    it('not because of the patient: the tokens that come back last a month at least', function (): void {
        ($this->pay)();
        // They would have ended in two weeks. The database spends no token of a lot that is over by its own clock, so its end is written after the payment.
        Perks::past('token_lots', $this->lot->id, ['expires_at' => '2027-02-01 00:00:00+00']);
        ($this->byHand)(380, 380);

        expect(TokenLot::query()->where('source', 'refund_reissue')->sole()->expires_at->toDateString())->toBe('2027-02-14');
    });

    it('the doctor did not come, and half was left: two people give the patient the part that is theirs', function (): void {
        Pay::set('refunds.destination', 'wallet');
        ($this->pay)();
        DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'no_show_doctor', 'refund_bp' => 5000, 'refund_reason' => 'doctor_no_show', 'refund_decided_at' => '2027-01-17 04:00:00+00', 'refund_to' => 'wallet']);
        $this->clock->set('2027-01-17 05:00:00');
        app()->forgetScopedInstances();
        app(SettleBookingDebts::class)->handle($this->booking->id);
        [$ann, $ben] = [OfficeFixtures::office(['FIN'], 'Ann Finance'), OfficeFixtures::office(['FIN'], 'Ben Finance')];
        $share = app(LeftShare::class);
        $asked = $share->ask($ann, DoctorEarning::query()->sole()->id, LeftShare::TO_PATIENT, 'We spoke to both of them');
        expect($asked->amount_taka)->toBe(152);
        $share->decide($ben, $asked, true);

        expect(Pay::balances())->toBe([1000 => 30, 1100 => 350, 2200 => 342, 4110 => 50, 5100 => 5, 5105 => 5, 5130 => 2])
            ->and(Perks::returned())->toBe([['rule', 25, 25, 10], ['hand', 20, 20, 8]]);
    });
});

describe('money for an attempt that the patient had stopped, while the time is still kept', function (): void {
    beforeEach(function (): void {
        $this->started = Perks::start($this->user, $this->booking->id, 350, 'WELCOME50', 20, useWallet: true);
        Pay::press((string) $this->started->paymentId);
        app()->forgetScopedInstances();
        app(StopPayment::class)->handle($this->user, $this->started->checkoutId);
        expect(Perks::holds())->toBe(['let_go' => 2400])->and(Perks::uses())->toBe(['let_go' => 1]);
    });

    it('takes the code and the tokens again when they are still there', function (): void {
        Pay::check((string) $this->started->paymentId);

        expect(Checkout::query()->sole()->status)->toBe('paid')->and(Perks::uses())->toBe(['let_go' => 1, 'open' => 1])->and(Perks::holds())->toBe(['let_go' => 2400, 'spent' => 2400])
            ->and(Pay::balances())->toBe([1000 => 30, 1100 => 350, 2100 => 400, 4110 => 100, 5100 => 50, 5105 => 50, 5130 => 20]);
    });

    it('goes back whole when one of them is gone', function (Closure $gone): void {
        $gone($this);
        Pay::check((string) $this->started->paymentId);

        expect(Checkout::query()->sole()->status)->not->toBe('paid')->and(Payment::query()->sole()->unused_reason)->toBe('basket_changed')
            ->and(array_column(Pay::refunds(), 2))->toBe([350])->and(Pay::balances())->toBe([1000 => 30, 1100 => 350, 2200 => 30, 2210 => 350])->and(Perks::uses())->toBe(['let_go' => 1]);
    })->with([
        'the code is off' => [fn (object $test) => DB::table('coupons')->update(['is_active' => false])],
        'tokens cannot be used any more' => [fn () => Pay::set('tokens.max_redeem_bp', 0)],
    ]);
});

it('goes to a cheaper doctor: the money first, then as much less discount as the new price cannot carry', function (int $fee, array $discounts, int $wallet): void {
    $passes = PassStandIn::bind();
    ($this->pay)();
    $passes->handOver(PassStandIn::pass($this->booking->refresh(), $fee));

    $balances = Pay::balances();
    expect([$balances[5100] ?? 0, $balances[5105] ?? 0, $balances[5130] ?? 0])->toBe($discounts)->and($balances[2200] ?? 0)->toBe($wallet);
})->with([
    'a little cheaper' => [400, [50, 50, 20], 100], 'as cheap as the discounts' => [120, [50, 50, 20], 380], 'cheaper than the discounts' => [90, [50, 40, 0], 380], 'for nothing' => [0, [0, 0, 0], 380],
]);
