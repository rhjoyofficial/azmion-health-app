<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Actions\Checkout\LetGoOfBasket;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Actions\Papers\IssuePaper;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Contracts\PassMoney;
use App\Modules\Payments\Events\RefundDecided;
use App\Modules\Payments\Events\RefundDone;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\StartedPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PassStandIn;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/*
 * The money of a pass to another doctor (plan-WP-13 decisions 32 and 20; P9, P9b, P10 of decision 17). A consult of 500 taka is paid: 400
 * for the first doctor, 100 for us. The new doctor of 700 gets 560 and we 140, the one of 300 gets 240 and we 60.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Event::fake([RefundDecided::class, RefundDone::class]);
    $this->passes = PassStandIn::bind();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->first = CalendarFixtures::doctor();
    $this->next = CalendarFixtures::doctor();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->first, '2027-01-17 09:00'));
    $this->sold = Pay::paid($this->user, $this->booking->id);
    $this->pass = fn (int $newTaka): string => PassStandIn::pass($this->booking, $newTaka, $this->next);
    /** A tap on "pay now" on the page of the offer. */
    $this->payNow = function (string $passId, int $shown, bool $useWallet = false, ?User $by = null): StartedPayment {
        app()->forgetScopedInstances();

        return tap(app(PassMoney::class)->pay($passId, $by ?? $this->user, $useWallet, $shown), static fn () => Pay::commitChecks());
    };
    $this->yesAndOwe = fn (string $passId): ?string => tap($this->passes->yesAndOwe($passId, $this->user), static fn () => Pay::commitChecks());
    $this->handOver = fn (string $passId): ?string => tap($this->passes->handOver($passId), static fn () => Pay::commitChecks());
    /** Of the pass: how it was settled, and with what. */
    $this->row = fn (string $passId): array => array_values((array) DB::table('booking_interventions')->where('id', $passId)
        ->first(['patient_decision', 'settlement', 'fee_difference_checkout_id', 'patient_due_id', 'refund_id']));
    /** [doctor is the new one, share, taken back, ended] of each share, oldest first. */
    $this->shares = fn (): array => DoctorEarning::query()->where('booking_id', $this->booking->id)->orderBy('id')->get()
        ->map(fn (DoctorEarning $one): array => [$one->doctor_id === $this->next, $one->share_taka, $one->clawed_back_taka, $one->ended_at !== null])->all();
    $this->fee = fn (): int => (int) DB::table('bookings')->where('id', $this->booking->id)->value('fee_taka');
});

afterEach(function (): void {
    Pay::commitChecks();
});

const PASS13_BEFORE = [1100 => 500, 2100 => 400, 4110 => 100];
const PASS13_ONE_SHARE = [[false, 400, 0, false]];
const PASS13_DEARER = [[false, 400, 400, true], [true, 560, 0, false]];
const PASS13_CHEAPER = [[false, 400, 400, true], [true, 240, 0, false]];

describe('what the page of the offer says', function (): void {
    it('says what the wallet would pay and what would stay as a due', function (): void {
        $passId = ($this->pass)(700);
        Pay::wallet($this->user->id, 120);
        $offer = fn (): array => app(PassMoney::class)->offer($passId, $this->user);
        expect($offer())->toBe(['old_taka' => 500, 'new_taka' => 700, 'difference_taka' => 200, 'wallet_taka' => 120, 'due_taka' => 80, 'due_allowed' => true, 'why_not' => null, 'checked_until' => null]);

        Pay::set('dues.max_open_taka', 79);
        expect($offer()['due_allowed'])->toBeFalse();
        Pay::set('dues.max_open_taka', 80);
        expect($offer()['due_allowed'])->toBeTrue();
        Pay::set('dues.allowed', false);
        expect($offer()['due_allowed'])->toBeFalse();
        // Nothing would stay, so nothing is asked.
        Pay::wallet($this->user->id, 80);
        expect($offer())->toMatchArray(['wallet_taka' => 200, 'due_taka' => 0, 'due_allowed' => true]);
    });

    it('says until when a payment for it is still being looked at, so nobody is asked to pay twice', function (): void {
        $passId = ($this->pass)(700);
        $until = fn (): ?string => app(PassMoney::class)->offer($passId, $this->user)['checked_until']?->toIso8601ZuluString();
        $started = ($this->payNow)($passId, 200);
        expect($until())->toBeNull();
        Pay::press((string) $started->paymentId, PracticeButton::Risky);
        $payment = Pay::check((string) $started->paymentId);

        // 24 hours after 12:00 in Dhaka (`payments.held_hours`). The money of the booking itself is not meant: it is paid.
        expect($payment->status)->toBe('on_hold')->and($until())->toBe('2027-01-16T06:00:00Z')
            ->and(Pay::problem(fn () => ($this->payNow)($passId, 200))->problem)->toBe('being_checked');

        app()->forgetScopedInstances();
        app(DecideHeldPayment::class)->refuse(OfficeFixtures::office(['FIN']), $payment->id, 'The bank said it is not fine.');
        Pay::commitChecks();
        expect($until())->toBeNull();
    });
});

describe('yes, and the difference later (P9)', function (): void {
    it('keeps the difference as a due, and the new doctor has their share', function (): void {
        expect(($this->yesAndOwe)($passId = ($this->pass)(700)))->toBe('due');

        $due = PatientDue::query()->sole();
        expect([$due->person_id, $due->payer_user_id, $due->booking_id, $due->booking_intervention_id, $due->amount_taka, $due->owed_taka, $due->status])
            ->toBe([$this->person->id, $this->user->id, $this->booking->id, $passId, 200, 200, 'open'])
            ->and(($this->row)($passId))->toBe(['accepted', 'due', null, $due->id, null])
            ->and(Pay::balances())->toBe([1100 => 500, 1200 => 200, 2100 => 560, 4110 => 140])
            ->and(($this->shares)())->toBe(PASS13_DEARER)->and(($this->fee)())->toBe(700)
            ->and(Checkout::query()->count())->toBe(1)
            ->and(AccessFixtures::audits('due.raised'))->toHaveCount(1);
    });

    it('takes it from the wallet when that has enough, with a basket of its own for the receipt', function (): void {
        Pay::wallet($this->user->id, 300);
        expect(($this->yesAndOwe)($passId = ($this->pass)(700)))->toBe('wallet');

        $basket = Checkout::query()->where('purpose_type', 'fee_difference')->sole();
        expect(Pay::basket($basket->id))->toBe(['paid', 200, 0, 200, 0])->and([$basket->purpose_id, $basket->payer_user_id, $basket->money_paid_taka])->toBe([$passId, $this->user->id, 200])
            ->and(DB::table('checkout_lines')->where('checkout_id', $basket->id)->orderBy('id')->pluck('amount_taka', 'kind')->all())->toBe(['fee_difference' => 200, 'wallet' => -200])
            ->and(($this->row)($passId))->toBe(['accepted', 'wallet', $basket->id, null, null])
            ->and(Pay::balances())->toBe([1000 => 300, 1100 => 500, 2100 => 560, 2200 => 100, 4110 => 140])
            ->and(PatientDue::query()->count())->toBe(0)->and(($this->shares)())->toBe(PASS13_DEARER);
    });

    it('takes what the wallet has, and only the rest is a due', function (): void {
        Pay::wallet($this->user->id, 120);
        expect(($this->yesAndOwe)($passId = ($this->pass)(700)))->toBe('wallet_and_due');

        $due = PatientDue::query()->sole();
        $basket = Checkout::query()->where('purpose_type', 'fee_difference')->sole();
        expect($due->owed_taka)->toBe(80)->and(Pay::basket($basket->id))->toBe(['paid', 120, 0, 120, 0])
            ->and(($this->row)($passId))->toBe(['accepted', 'wallet_and_due', $basket->id, $due->id, null])
            ->and(Pay::balances())->toBe([1000 => 120, 1100 => 500, 1200 => 80, 2100 => 560, 4110 => 140]);
    });

    it('refuses above the highest sum a person may owe, and then nothing has moved', function (Closure $rule): void {
        $rule($this);
        $passId = ($this->pass)(700);
        $before = Pay::balances();

        expect(Pay::problem(fn () => ($this->yesAndOwe)($passId))->problem)->toBe('due_not_allowed')
            ->and(($this->row)($passId))->toBe(['pending', null, null, null, null])->and(($this->fee)())->toBe(500)
            ->and(Pay::balances())->toBe($before)->and(($this->shares)())->toBe(PASS13_ONE_SHARE);
    })->with([
        'no dues at all' => [static fn () => Pay::set('dues.allowed', false)],
        'more than the limit' => [static fn () => Pay::set('dues.max_open_taka', 199)],
        'more than the limit with what they owe already' => [static function (object $test): void {
            Pay::set('dues.max_open_taka', 299);
            Pay::due($test->booking, 100);
        }],
    ]);

    it('lets the wallet pay it all where no due is allowed', function (): void {
        Pay::set('dues.allowed', false);
        Pay::wallet($this->user->id, 200);
        expect(($this->yesAndOwe)(($this->pass)(700)))->toBe('wallet');
    });

    it('answers a second yes with a no: it is settled once', function (): void {
        ($this->yesAndOwe)($passId = ($this->pass)(700));
        $before = Pay::balances();
        expect(Pay::problem(fn () => ($this->yesAndOwe)($passId))->problem)->toBe('offer_over')->and(Pay::balances())->toBe($before);
    });

    it('ends the attempt at the bank when they decide for the due after all; money that still comes goes back alone', function (): void {
        Pay::wallet($this->user->id, 50);
        $started = ($this->payNow)($passId = ($this->pass)(700), 150, useWallet: true);
        // What the attempt had put aside is free again for the same difference.
        expect(($this->yesAndOwe)($passId))->toBe('wallet_and_due')->and(PatientDue::query()->sole()->owed_taka)->toBe(150)
            ->and(Pay::balances())->toBe([1000 => 50, 1100 => 500, 1200 => 150, 2100 => 560, 4110 => 140]);

        Pay::press((string) $started->paymentId);
        Pay::check((string) $started->paymentId);
        expect(Pay::refunds())->toBe([['basket_changed', 'approved', 150, 0, 150]])
            ->and(Pay::balances())->toBe([1000 => 50, 1100 => 650, 1200 => 150, 2100 => 560, 2210 => 150, 4110 => 140]);
    });
});

describe('yes, and paid now (P9b)', function (): void {
    it('moves the booking when the money is there, and not before', function (): void {
        $started = ($this->payNow)($passId = ($this->pass)(700), 200);
        expect(Pay::basket($started->checkoutId))->toBe(['awaiting_payment', 200, 0, 0, 200])->and(($this->fee)())->toBe(500)
            ->and(($this->row)($passId))->toBe(['pending', null, null, null, null])->and(Pay::balances())->toBe(PASS13_BEFORE);

        Pay::press((string) $started->paymentId);
        $payment = Pay::check((string) $started->paymentId);

        expect([$payment->status, $payment->late_after_hold])->toBe(['paid', false])->and(Pay::basket($started->checkoutId)[0])->toBe('paid')
            ->and(($this->fee)())->toBe(700)->and(($this->row)($passId))->toBe(['accepted', 'paid_now', $started->checkoutId, null, null])
            ->and(Pay::balances())->toBe([1100 => 700, 2100 => 560, 4110 => 140])->and(($this->shares)())->toBe(PASS13_DEARER);
        // The bank says it twice.
        Pay::check((string) $started->paymentId);
        expect(Pay::balances())->toBe([1100 => 700, 2100 => 560, 4110 => 140])->and(($this->shares)())->toBe(PASS13_DEARER);
    });

    it('lets the wallet pay a part, and all of it without the bank', function (int $inWallet, int $shown, string $how, array $books): void {
        Pay::wallet($this->user->id, $inWallet);
        $started = ($this->payNow)($passId = ($this->pass)(700), $shown, useWallet: true);
        if ($shown > 0) {
            Pay::press((string) $started->paymentId);
            Pay::check((string) $started->paymentId);
        }
        expect($started->paymentId === null)->toBe($shown === 0)->and(($this->row)($passId))->toBe(['accepted', $how, $started->checkoutId, null, null])
            ->and(Pay::balances())->toBe($books);
    })->with([
        'a part' => [120, 80, 'wallet_and_paid', [1000 => 120, 1100 => 580, 2100 => 560, 4110 => 140]],
        'all of it' => [300, 0, 'wallet', [1000 => 300, 1100 => 500, 2100 => 560, 2200 => 100, 4110 => 140]],
    ]);

    it('costs the difference alone: no charge on top, and no other due of the person comes along', function (): void {
        Pay::due($this->booking, 90);
        Pay::set('payments.money_model', 'pass_through');
        expect(Pay::basket(($this->payNow)(($this->pass)(700), 200)->checkoutId))->toBe(['awaiting_payment', 200, 0, 0, 200]);
    });

    it('sends the difference back alone when the offer ended while they were at the bank; the old booking stands', function (Closure $ends): void {
        $started = ($this->payNow)($passId = ($this->pass)(700), 200);
        Pay::press((string) $started->paymentId);
        $this->clock->advance('31 minutes');
        $ends($this, $passId, $started->checkoutId);

        $payment = Pay::check((string) $started->paymentId);

        expect([$payment->status, $payment->unused_reason])->toBe(['paid', 'too_late'])->and(Pay::refunds())->toBe([['hold_expired_paid', 'approved', 200, 0, 200]])
            ->and(($this->row)($passId)[1])->toBeNull()->and(($this->fee)())->toBe(500)->and(($this->shares)())->toBe(PASS13_ONE_SHARE)
            ->and(DB::table('bookings')->where('id', $this->booking->id)->value('status'))->toBe('confirmed')
            ->and(Pay::balances())->toBe([1100 => 700, 2100 => 400, 2210 => 200, 4110 => 100]);
    })->with([
        'nobody has ended it yet' => [static fn () => null],
        'WP-19 ended it' => [static fn (object $test, string $passId) => $test->passes->lapse($passId)],
        'the sweep of the baskets was there first' => [static fn (object $test, string $passId, string $basketId) => app(LetGoOfBasket::class)->handle($basketId)],
    ]);

    it('gives the wallet part back at once when the offer ends', function (): void {
        Pay::wallet($this->user->id, 120);
        ($this->payNow)($passId = ($this->pass)(700), 80, useWallet: true);
        expect(Pay::balances()[2220])->toBe(120);
        $this->passes->lapse($passId);
        Pay::commitChecks();
        expect(Pay::balances())->toBe([1000 => 120, 1100 => 500, 2100 => 400, 2200 => 120, 4110 => 100])
            ->and(Checkout::query()->where('purpose_type', 'fee_difference')->sole()->status)->toBe('expired');
    });

    it('starts nothing for an offer that is over, was answered, or costs no more', function (Closure $pass): void {
        $passId = $pass($this);
        expect(Pay::problem(fn () => ($this->payNow)($passId, 200))->problem)->toBe('nothing_to_pay')->and(Payment::query()->count())->toBe(1);
    })->with([
        'over' => [static fn (object $test): string => tap(($test->pass)(700), static fn () => $test->clock->advance('31 minutes'))],
        'answered' => [static fn (object $test): string => tap(($test->pass)(700), static fn (string $id) => ($test->yesAndOwe)($id))],
        'cheaper' => [static fn (object $test): string => ($test->pass)(300)],
    ]);

    it('is a page nobody has for a stranger, and for a caregiver without the payments', function (): void {
        $passId = ($this->pass)(700);
        [$stranger] = BookingFixtures::signedUp();
        $caregiver = BookingFixtures::caregiver(Person::query()->findOrFail($this->person->id), ['bookings']);
        expect(fn () => ($this->payNow)($passId, 200, by: $stranger))->toThrow(NotFoundHttpException::class)
            ->and(fn () => ($this->payNow)($passId, 200, by: $caregiver))->toThrow(NotFoundHttpException::class)
            ->and(($this->payNow)($passId, 200, by: BookingFixtures::caregiver(Person::query()->findOrFail($this->person->id), ['bookings', 'payments']))->paymentId)->not->toBeNull();
    });
});

describe('a cheaper doctor, or one of the same price (P10)', function (): void {
    it('gives the difference back into the wallet that paid', function (): void {
        expect(($this->handOver)($passId = ($this->pass)(300)))->toBe('wallet_credit');

        $refund = DB::table('refunds')->first();
        expect(Pay::refunds())->toBe([['fee_difference', 'succeeded', 200, 200, 0]])
            ->and([$refund->cause_ref, $refund->booking_id, (int) $refund->base_taka])->toBe([$passId, $this->booking->id, 0])
            ->and(($this->row)($passId))->toBe(['not_needed', 'wallet_credit', null, null, $refund->id])
            ->and(Pay::balances())->toBe([1100 => 500, 2100 => 240, 2200 => 200, 4110 => 60])->and(($this->shares)())->toBe(PASS13_CHEAPER)
            ->and(Pay::basket($this->sold->checkout_id)[0])->toBe('partially_refunded');
    });

    it('only moves the share when the price is the same', function (): void {
        expect(($this->handOver)(($this->pass)(500)))->toBeNull()->and(Pay::refunds())->toBe([])
            ->and(Pay::balances())->toBe(PASS13_BEFORE)->and(($this->shares)())->toBe([[false, 400, 400, true], [true, 400, 0, false]]);
    });

    it('closes the open due of this booking first, and only the rest is money', function (int $newTaka, ?string $how, array $refunds, string $status, int $owed, array $books): void {
        ($this->yesAndOwe)(PassStandIn::pass($this->booking, 700, CalendarFixtures::doctor()));
        expect(($this->handOver)(($this->pass)($newTaka)))->toBe($how);

        $due = PatientDue::query()->sole();
        expect(Pay::refunds())->toBe($refunds)->and([$due->status, $due->owed_taka])->toBe([$status, $owed])->and(Pay::balances())->toBe($books);
    })->with([
        'more than the due' => [400, 'wallet_credit', [['fee_difference', 'succeeded', 100, 100, 0]], 'netted', 0, [1100 => 500, 2100 => 320, 2200 => 100, 4110 => 80]],
        'a part of the due' => [600, null, [], 'open', 100, [1100 => 500, 1200 => 100, 2100 => 480, 4110 => 120]],
    ]);

    it('waits while a due of this booking is being paid: nothing moves', function (): void {
        ($this->yesAndOwe)(PassStandIn::pass($this->booking, 700, CalendarFixtures::doctor()));
        $other = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->first, '2027-01-18 09:00'));
        $started = Pay::start($this->user, $other->id, shown: 700);
        $passId = ($this->pass)(400);
        [$before, $shares] = [Pay::balances(), ($this->shares)()];

        expect(Pay::problem(fn () => ($this->handOver)($passId))->problem)->toBe('due_in_basket')
            ->and([Pay::balances(), ($this->shares)(), ($this->fee)()])->toBe([$before, $shares, 700]);
        // The bank has answered: now it goes, and all 300 are money.
        Pay::press((string) $started->paymentId, PracticeButton::Paid);
        Pay::check((string) $started->paymentId);
        expect(($this->handOver)($passId))->toBe('wallet_credit')->and(array_sum(array_column(Pay::refunds(), 3)))->toBe(300);
    });
});

it('refuses a pass after the share of the doctor was released, both ways', function (): void {
    $passes = [($this->pass)(700)];
    app()->forgetScopedInstances();
    DB::table('doctor_earnings')->where('booking_id', $this->booking->id)->update(['released_at' => $this->clock->now(),
        'released_entry_id' => app(Postings::class)->earningsReleased(DoctorEarning::query()->sole()->id, $this->first, 400)]);
    $before = Pay::balances();

    expect(app(PassMoney::class)->offer($passes[0], $this->user)['why_not'])->toBe('share_released')
        ->and(Pay::problem(fn () => ($this->yesAndOwe)($passes[0]))->problem)->toBe('share_released')
        ->and(Pay::problem(fn () => ($this->payNow)($passes[0], 200))->problem)->toBe('nothing_to_pay')
        ->and(Pay::problem(fn () => ($this->handOver)(($this->pass)(300)))->problem)->toBe('share_released')
        ->and(Pay::balances())->toBe($before)->and(($this->fee)())->toBe(500);
});

it('sends the difference back when the share was released while they were at the bank', function (): void {
    $started = ($this->payNow)(($this->pass)(700), 200);
    Pay::press((string) $started->paymentId);
    DB::table('doctor_earnings')->where('booking_id', $this->booking->id)->update(['released_at' => $this->clock->now(),
        'released_entry_id' => app(Postings::class)->earningsReleased(DoctorEarning::query()->sole()->id, $this->first, 400)]);

    expect(Pay::check((string) $started->paymentId)->unused_reason)->toBe('too_late')->and(Pay::refunds())->toBe([['hold_expired_paid', 'approved', 200, 0, 200]]);
});

describe('a consult that cost nothing goes to a doctor who has a price', function (): void {
    beforeEach(function (): void {
        $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->first, '2027-01-18 09:00'));
        DB::table('bookings')->where('id', $this->booking->id)->update(['fee_taka' => 0]);
        Pay::start($this->user, $this->booking->id, shown: 0);
    });

    it('is paid at the bank: the new doctor has their share, the first one had none', function (): void {
        $started = ($this->payNow)($passId = ($this->pass)(700), 700);
        Pay::press((string) $started->paymentId);

        expect(Pay::check((string) $started->paymentId)->status)->toBe('paid')->and(($this->fee)())->toBe(700)
            ->and(($this->row)($passId))->toBe(['accepted', 'paid_now', $started->checkoutId, null, null])->and(($this->shares)())->toBe([[true, 560, 0, false]])
            ->and(Pay::balances())->toBe([1100 => 1200, 2100 => 960, 4110 => 240])->and(Pay::refunds())->toBe([]);
    });

    it('is owed, and a cheaper doctor after that takes from the due', function (): void {
        Pay::set('dues.max_open_taka', 1000);
        expect(($this->yesAndOwe)(($this->pass)(700)))->toBe('due')->and(($this->shares)())->toBe([[true, 560, 0, false]])
            ->and(Pay::balances())->toBe([1100 => 500, 1200 => 700, 2100 => 960, 4110 => 240]);

        $this->next = CalendarFixtures::doctor();
        ($this->handOver)(($this->pass)(300));
        expect(PatientDue::query()->sole()->owed_taka)->toBe(300)->and(Pay::balances())->toBe([1100 => 500, 1200 => 300, 2100 => 640, 4110 => 160]);
    });

    it('goes to another doctor without a price, and nothing is booked', function (): void {
        expect(($this->handOver)(($this->pass)(0)))->toBeNull()->and(($this->shares)())->toBe([[true, 0, 0, false]])->and(Pay::balances())->toBe(PASS13_BEFORE);
    });
});

it('takes no money for a consult with a price of which no doctor has a share', function (): void {
    // A doctor on duty is paid by the hour (decision 19): there is no share that could go to somebody else.
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->first, '2027-01-18 09:00'));
    DB::table('bookings')->where('id', $this->booking->id)->update(['kind' => 'instant']);
    Pay::paid($this->user, $this->booking->id);
    $before = Pay::balances();

    $dearer = ($this->pass)(700);
    expect(($this->shares)())->toBe([])->and(app(PassMoney::class)->offer($dearer, $this->user)['why_not'])->toBe('by_the_hour')
        ->and(Pay::problem(fn () => ($this->payNow)($dearer, 200))->problem)->toBe('nothing_to_pay');
    foreach ([fn () => ($this->yesAndOwe)($dearer), fn () => ($this->handOver)(($this->pass)(300)), fn () => ($this->handOver)(($this->pass)(500))] as $gives) {
        expect(Pay::problem($gives))->problem->toBe('by_the_hour')->status->toBe(409)->and(($this->fee)())->toBe(500);
    }
    expect(Pay::balances())->toBe($before)->and(($this->shares)())->toBe([]);
});

it('keeps the service charge of a booking that was sold with one', function (int $newTaka, array $books): void {
    Pay::set('payments.money_model', 'pass_through');
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->first, '2027-01-18 09:00'));
    $was = Pay::balances();
    Pay::paid($this->user, $this->booking->id, shown: 600);
    $newTaka > 500 ? ($this->yesAndOwe)(($this->pass)($newTaka)) : ($this->handOver)(($this->pass)($newTaka));

    $moved = [];
    foreach (Pay::balances() as $account => $taka) {
        $moved[$account] = $taka - ($was[$account] ?? 0);
    }
    expect(array_filter($moved))->toBe($books);
})->with([
    'dearer: the whole difference is the doctor\'s' => [700, [1100 => 600, 1200 => 200, 2100 => 700, 4100 => 100]],
    'cheaper: the whole difference goes back' => [300, [1100 => 600, 2100 => 300, 2200 => 200, 4100 => 100]],
]);

it('gives everything back on a cancel in time after a difference that was paid', function (): void {
    Pay::wallet($this->user->id, 120);
    $started = ($this->payNow)(($this->pass)(700), 80, useWallet: true);
    Pay::press((string) $started->paymentId);
    Pay::check((string) $started->paymentId);
    MyBookingFixtures::cancel($this->user, $this->booking->id, 10000);
    app()->forgetScopedInstances();
    app(SettleBookingDebts::class)->handle($this->booking->id);

    // 700 in all: 500 and 80 to the two payments, 120 into the wallet it came from.
    expect(array_sum(array_column(Pay::refunds(), 2)))->toBe(700)->and(array_sum(array_column(Pay::refunds(), 3)))->toBe(120)->and(array_sum(array_column(Pay::refunds(), 4)))->toBe(580)
        ->and(Pay::balances())->toBe([1000 => 120, 1100 => 580, 2200 => 120, 2210 => 580]);
});

it('writes a receipt for the difference, and a credit note for what goes back', function (): void {
    Pay::wallet($this->user->id, 200);
    ($this->yesAndOwe)(($this->pass)(700));
    $basket = Checkout::query()->where('purpose_type', 'fee_difference')->sole();
    $papers = app(IssuePaper::class)->ofBasket($basket->id);
    expect($papers)->toHaveCount(1)->and($papers[0]->total_taka)->toBe(200)
        ->and(DB::table('invoice_lines')->where('invoice_id', $papers[0]->id)->pluck('amount_taka', 'description')->all())->toBe(['fee_difference' => 200]);
});

describe('an open due paid alone (decision 31)', function (): void {
    it('is a basket with nothing but this due', function (): void {
        $due = Pay::due($this->booking, 200);
        $left = Pay::due($this->booking, 50);
        app()->forgetScopedInstances();
        $started = app(StartPayment::class)->handle($this->user, 'fee_difference', $due->id, false, 200);
        Pay::commitChecks();
        expect(Pay::basket($started->checkoutId))->toBe(['awaiting_payment', 0, 200, 0, 200])->and([$due->refresh()->in_checkout_id, $left->refresh()->in_checkout_id])->toBe([$started->checkoutId, null]);

        Pay::press((string) $started->paymentId);
        expect(Pay::check((string) $started->paymentId)->late_after_hold)->toBeFalse()
            ->and([$due->refresh()->status, $due->paid_checkout_id, $left->refresh()->status])->toBe(['paid', $started->checkoutId, 'open'])
            ->and(Pay::balances())->toBe([1100 => 700, 1200 => 50, 2100 => 400, 4110 => 350]);
        // Paid is paid.
        app()->forgetScopedInstances();
        expect(Pay::problem(fn () => app(StartPayment::class)->handle($this->user, 'fee_difference', $due->id, false, 200))->problem)->toBe('nothing_to_pay');
    });

    it('goes back alone when the due was paid with another basket meanwhile', function (): void {
        $due = Pay::due($this->booking, 200);
        $alone = app(StartPayment::class)->handle($this->user, 'fee_difference', $due->id, false, 200);
        Pay::press((string) $alone->paymentId, PracticeButton::Failed);
        Pay::check((string) $alone->paymentId);
        $other = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->first, '2027-01-18 09:00'));
        Pay::paid($this->user, $other->id, shown: 700);

        Pay::press((string) $alone->paymentId);
        expect(Pay::check((string) $alone->paymentId)->unused_reason)->toBe('basket_changed')->and(Pay::refunds())->toBe([['basket_changed', 'approved', 200, 0, 200]]);
    });
});

it('has words for each no', function (string $problem): void {
    foreach (['en', 'bn'] as $locale) {
        app()->setLocale($locale);
        expect((new PaymentProblem($problem))->words())->not->toContain('payment_errors');
    }
})->with(['due_not_allowed', 'share_released', 'by_the_hour', 'due_in_basket']);
