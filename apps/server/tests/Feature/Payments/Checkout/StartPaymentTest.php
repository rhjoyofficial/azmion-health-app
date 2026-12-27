<?php

declare(strict_types=1);

use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Jobs\ReleaseUnpaidBookingsJob;
use App\Modules\Payments\Actions\Checkout\StopPayment;
use App\Modules\Payments\Contracts\BankPage;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\PaymentOrder;
use App\Modules\Payments\Events\CheckoutPaid;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/*
 * A tap on "pay" (plan-WP-13 decisions 2 to 9 and 31): what is asked of the bank, what is put aside, and what starts nothing.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Event::fake([CheckoutPaid::class]);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
});

afterEach(function (): void {
    Pay::commitChecks();
});

it('asks the bank for the fee and moves no money', function (): void {
    $started = Pay::start($this->user, $this->booking->id);

    $payment = Payment::query()->sole();
    expect($started->paymentId)->toBe($payment->id)->and($started->address)->toBe("/practice-bank/{$payment->id}")
        ->and([$payment->status, $payment->amount_taka, $payment->gateway, $payment->next_check_at->toIso8601ZuluString()])->toBe(['pending', 500, 'practice', '2027-01-15T06:02:00Z'])
        ->and($payment->tran_id)->toMatch('/\AP[0-9A-Z]{10,29}\z/')
        ->and(DB::table('payments')->value('page_address_enc'))->not->toContain('practice')
        ->and(Pay::basket())->toBe(['awaiting_payment', 500, 0, 0, 500])
        ->and(Checkout::query()->sole()->expires_at->equalTo($this->booking->pay_by))->toBeTrue()
        ->and(DB::table('checkout_lines')->get(['kind', 'amount_taka', 'payee_id'])->map(fn (object $line): array => array_values((array) $line))->all())->toBe([['doctor_service', 500, $this->doctor]])
        ->and(Pay::balances())->toBe([])
        ->and(DB::table('audit_logs')->where('action', 'payment.started')->count())->toBe(1);
});

it('puts the wallet part aside while the bank is asked for the rest', function (): void {
    Pay::wallet($this->user->id, 120);
    Pay::start($this->user, $this->booking->id, useWallet: true, shown: 380);

    expect(Pay::basket())->toBe(['awaiting_payment', 500, 0, 120, 380])->and(Pay::balances())->toBe([1000 => 120, 2220 => 120]);
});

it('takes so much less from the wallet that ten taka stay for the bank', function (): void {
    Pay::wallet($this->user->id, 495);
    Pay::start($this->user, $this->booking->id, useWallet: true, shown: 10);

    expect(Pay::basket())->toBe(['awaiting_payment', 500, 0, 490, 10])->and(Pay::balances())->toBe([1000 => 495, 2200 => 5, 2220 => 490]);
});

it('needs no bank when the wallet pays all', function (): void {
    Pay::wallet($this->user->id, 700);
    $started = Pay::start($this->user, $this->booking->id, useWallet: true, shown: 0);

    expect($started->paymentId)->toBeNull()->and(Payment::query()->count())->toBe(0)
        ->and(Pay::basket())->toBe(['paid', 500, 0, 500, 0])
        ->and(BookingFixtures::state($this->booking->id))->toBe(['confirmed', null, 'waiting'])
        ->and($this->booking->refresh()->checkout_id)->toBe($started->checkoutId)
        ->and(Pay::balances())->toBe([1000 => 700, 2100 => 400, 2200 => 200, 4110 => 100])
        ->and((array) DB::table('doctor_earnings')->first(['doctor_id', 'booking_id', 'share_taka', 'released_at']))
        ->toBe(['doctor_id' => $this->doctor, 'booking_id' => $this->booking->id, 'share_taka' => 400, 'released_at' => null]);
    Event::assertDispatchedTimes(CheckoutPaid::class, 1);
});

it('gives a consult that costs nothing, and books nothing', function (): void {
    DB::table('bookings')->where('id', $this->booking->id)->update(['fee_taka' => 0]);
    Pay::start($this->user, $this->booking->id, shown: 0);

    expect(Pay::basket())->toBe(['free', 0, 0, 0, 0])->and(BookingFixtures::state($this->booking->id)[0])->toBe('confirmed')->and(Pay::balances())->toBe([]);
});

it('adds our charge on top with pass_through, from the share the booking was sold with', function (): void {
    Pay::set('payments.money_model', 'pass_through');
    Pay::set('payments.platform_fee_bp', 3000);
    Pay::start($this->user, $this->booking->id, shown: 600);

    expect(Pay::basket())->toBe(['awaiting_payment', 600, 0, 0, 600])->and(Checkout::query()->sole()->money_model)->toBe('pass_through')
        ->and(DB::table('checkout_lines')->orderByDesc('amount_taka')->pluck('amount_taka', 'kind')->all())->toBe(['doctor_service' => 500, 'platform_fee' => 100]);
});

describe('a second tap', function (): void {
    it('gives the same page while nothing has changed', function (): void {
        $first = Pay::start($this->user, $this->booking->id);
        $second = Pay::start($this->user, $this->booking->id);

        expect($second)->toEqual($first)->and(Payment::query()->count())->toBe(1);
    });

    it('gives the same page with a part from the wallet too: what is put aside is still theirs', function (): void {
        Pay::wallet($this->user->id, 100);
        $first = Pay::start($this->user, $this->booking->id, useWallet: true, shown: 400);

        expect(Pay::start($this->user, $this->booking->id, useWallet: true, shown: 400))->toEqual($first)->and(Pay::balances())->toBe([1000 => 100, 2220 => 100]);
    });

    it('closes the old attempt when the wallet is wanted now, and gives its part back when it is not wanted any more', function (): void {
        Pay::wallet($this->user->id, 100);
        $first = Pay::start($this->user, $this->booking->id);
        $second = Pay::start($this->user, $this->booking->id, useWallet: true, shown: 400);
        expect(Payment::query()->orderBy('id')->pluck('status', 'id')->all())->toBe([$first->paymentId => 'cancelled', $second->paymentId => 'pending'])
            ->and(Pay::balances())->toBe([1000 => 100, 2220 => 100]);

        Pay::start($this->user, $this->booking->id);
        expect(Pay::balances())->toBe([1000 => 100, 2200 => 100])->and(Pay::basket())->toBe(['awaiting_payment', 500, 0, 0, 500])
            // The bank may still have money for the old ones, so they stay on the list of those we ask about.
            ->and(Payment::query()->where('status', 'cancelled')->whereNull('next_check_at')->count())->toBe(0);
    });

    it('of another login waits while the first is at the bank page, and says no name', function (): void {
        Pay::wallet($this->user->id, 100);
        $first = Pay::start($this->user, $this->booking->id, useWallet: true, shown: 400);
        $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);

        $problem = Pay::problem(fn () => Pay::start($caregiver, $this->booking->id));
        expect([$problem->problem, $problem->status, $problem->facts])->toBe(['being_paid_by_another', 409, []])
            ->and(Pay::basket())->toBe(['awaiting_payment', 500, 0, 100, 400])->and(Payment::query()->sole()->id)->toBe($first->paymentId);

        // "Pay instead": the first attempt ends on our side, its wallet part is free again. Paid all the same, it goes back.
        $second = Pay::start($caregiver, $this->booking->id, instead: true);
        expect(Pay::basket($first->checkoutId)[0])->toBe('expired')->and(Pay::basket($second->checkoutId))->toBe(['awaiting_payment', 500, 0, 0, 500])
            ->and(Pay::balances())->toBe([1000 => 100, 2200 => 100]);
        Pay::press((string) $second->paymentId);
        Pay::check((string) $second->paymentId);
        Pay::press((string) $first->paymentId);
        expect(Pay::check((string) $first->paymentId)->unused_reason)->toBe('paid_twice');
    });

    it('of another login ends the idle basket of the first quietly', function (): void {
        $first = Pay::start($this->user, $this->booking->id);
        app(StopPayment::class)->handle($this->user, $first->checkoutId);
        $second = Pay::start(BookingFixtures::caregiver($this->person, ['bookings', 'payments']), $this->booking->id);

        expect(Pay::basket($first->checkoutId)[0])->toBe('expired')->and(Pay::basket($second->checkoutId)[0])->toBe('awaiting_payment');
    });
});

describe('a due of before', function (): void {
    beforeEach(function (): void {
        $before = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        $this->before = $before;
        $this->due = Pay::due($before, 100);
    });

    it('is paid with the next booking, and every line that asks for a due names it', function (): void {
        $started = Pay::start($this->user, $this->booking->id, shown: 600);

        expect(Pay::basket($started->checkoutId))->toBe(['awaiting_payment', 500, 100, 0, 600])->and($this->due->refresh()->in_checkout_id)->toBe($started->checkoutId)
            ->and(DB::table('checkout_lines')->where('kind', 'due')->get(['patient_due_id', 'amount_taka'])->map(fn (object $line): array => (array) $line)->all())
            ->toBe([['patient_due_id' => $this->due->id, 'amount_taka' => 100]]);
    });

    it('is not left behind by paying another booking while the first payment has it (N11)', function (): void {
        $first = Pay::start($this->user, $this->booking->id, shown: 600);
        $problem = Pay::problem(fn () => Pay::start($this->user, $this->before->id));
        expect([$problem->problem, $problem->status])->toBe(['due_in_other_payment', 409])
            ->and($problem->facts)->toBe(['checkout_id' => $first->checkoutId, 'purpose_type' => 'booking', 'purpose_id' => $this->booking->id])
            ->and(Checkout::query()->count())->toBe(1)->and($this->due->refresh()->in_checkout_id)->toBe($first->checkoutId);

        // Stopped by the patient: the due goes with the booking that is paid now, and that ends it.
        expect(app(StopPayment::class)->handle($this->user, $first->checkoutId))->toBeTrue()->and(Pay::basket($first->checkoutId)[0])->toBe('open');
        Pay::paid($this->user, $this->before->id, shown: 600);
        expect($this->due->refresh()->status)->toBe('paid');

        // The bank took the money of the stopped payment all the same: it asked for a due that is settled, so it goes back.
        Pay::press((string) $first->paymentId);
        expect(Pay::check((string) $first->paymentId)->unused_reason)->toBe('basket_changed');
    });

    it('is asked for again when the first payment was abandoned, although the sweep is late (N11)', function (): void {
        $first = Pay::start($this->user, $this->booking->id, shown: 600);
        $this->clock->set($this->booking->pay_by->addSecond());
        $next = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-19 09:00'));
        expect(Pay::basket($first->checkoutId)[0])->toBe('awaiting_payment');

        $second = Pay::start($this->user, $next->id, shown: 600);
        expect(Pay::basket($first->checkoutId)[0])->toBe('expired')->and($this->due->refresh()->in_checkout_id)->toBe($second->checkoutId);
    });

    it('is refused without a word about the other payment to a login that may not see it', function (): void {
        Pay::start($this->user, $this->booking->id, shown: 600);
        $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
        MyBookingFixtures::hide($this->booking, $caregiver);

        $problem = Pay::problem(fn () => Pay::start($caregiver, $this->before->id));
        expect([$problem->problem, $problem->facts])->toBe(['due_in_other_payment', []])
            ->and(fn () => app(StopPayment::class)->handle($caregiver, Checkout::query()->sole()->id))->toThrow(NotFoundHttpException::class);
    });

    it('is asked for by what is left of it', function (): void {
        PatientDue::query()->whereKey($this->due->id)->update(['netted_taka' => 30]);
        Pay::start($this->user, $this->booking->id, shown: 570);

        expect(Pay::basket())->toBe(['awaiting_payment', 500, 70, 0, 570]);
    });

    it('is paid by the wallet with the consult, without a bank', function (): void {
        Pay::wallet($this->user->id, 600);
        $started = Pay::start($this->user, $this->booking->id, useWallet: true, shown: 0);

        expect($this->due->refresh()->only(['status', 'paid_checkout_id', 'in_checkout_id']))->toBe(['status' => 'paid', 'paid_checkout_id' => $started->checkoutId, 'in_checkout_id' => null])
            ->and(Pay::balances())->not->toHaveKeys([1200, 2200, 2220]);
    });
});

describe('it starts nothing', function (): void {
    afterEach(function (): void {
        expect(Payment::query()->whereIn('status', ['initiated', 'pending'])->count())->toBe(0)->and(Checkout::query()->where('status', 'awaiting_payment')->count())->toBe(0);
    });

    it('when the page showed another sum: it says the lines of now', function (): void {
        $problem = Pay::problem(fn () => Pay::start($this->user, $this->booking->id, shown: 450));

        expect([$problem->problem, $problem->status])->toBe(['price_changed', 409])
            ->and($problem->facts)->toBe(['quote' => ['lines' => [['kind' => 'doctor_service', 'taka' => 500]], 'to_pay_taka' => 500]]);
    });

    it('when the office has paused paying, and at once again when it goes on', function (): void {
        Pay::set('payments.enabled', false);
        expect(Pay::problem(fn () => Pay::start($this->user, $this->booking->id))->problem)->toBe('payments_not_open');
        Pay::set('payments.enabled', true);
        expect(Pay::start($this->user, $this->booking->id)->paymentId)->not->toBeNull();
        DB::table('payments')->delete();
        Checkout::query()->update(['status' => 'open']);
    });

    it('with a bank that is switched off or unknown', function (string $gateway): void {
        config(['payments.gateway' => $gateway]);
        expect(Pay::problem(fn () => Pay::start($this->user, $this->booking->id))->problem)->toBe('payments_not_open');
    })->with(['off', 'sslcommerz', 'nonsense', '']);

    it('when sample mode is off: the practice bank is no bank', function (): void {
        Pay::sampleModeOff();
        expect(Pay::problem(fn () => Pay::start($this->user, $this->booking->id))->problem)->toBe('payments_not_open');
    });

    it('in the last two minutes of the kept time', function (): void {
        $this->clock->set($this->booking->pay_by->subSeconds(119));
        expect(Pay::problem(fn () => Pay::start($this->user, $this->booking->id))->problem)->toBe('too_little_time');
    });

    it('for a time that ran out, a booking that was cancelled and one that is paid', function (string $how): void {
        match ($how) {
            'ran out' => [$this->clock->set($this->booking->pay_by->addSecond()), app()->call([new ReleaseUnpaidBookingsJob, 'handle'])],
            'cancelled' => $this->booking->forceFill(['cancelled_at' => now()])->transitionTo(BookingStatus::Cancelled, 'patient_cancel', $this->user),
            default => Pay::paid($this->user, $this->booking->id),
        };
        expect(Pay::problem(fn () => Pay::start($this->user, $this->booking->id))->problem)->toBe('nothing_to_pay');
    })->with(['ran out', 'cancelled', 'paid']);

    it('for somebody who may not: the 404 of a booking that does not exist', function (): void {
        [$stranger] = BookingFixtures::signedUp();
        $reader = BookingFixtures::caregiver($this->person, ['bookings']);

        expect(fn () => Pay::start($stranger, $this->booking->id))->toThrow(NotFoundHttpException::class)
            ->and(fn () => Pay::start($reader, $this->booking->id))->toThrow(NotFoundHttpException::class);
    });

    it('for a sum the bank does not take', function (): void {
        DB::table('bookings')->where('id', $this->booking->id)->update(['fee_taka' => 6]);
        $problem = Pay::problem(fn () => Pay::start($this->user, $this->booking->id, shown: 6));

        expect([$problem->problem, $problem->status, $problem->facts])->toBe(['below_minimum', 422, ['minimum' => 10]]);
    });
});

describe('the bank', function (): void {
    it('is asked while no row is locked', function (): void {
        $before = DB::transactionLevel();
        $seen = null;
        Pay::bank(function (PaymentOrder $order) use (&$seen): BankPage {
            $seen = [DB::transactionLevel(), $order->amountTaka, $order->payerName];

            return new BankPage('session', 'https://bank.test/page');
        });
        Pay::start($this->user, $this->booking->id);

        expect($seen)->toBe([$before, 500, $this->person->display_name]);
    });

    it('gives no page: everything put aside is free again, and the number is still asked about', function (): void {
        Pay::wallet($this->user->id, 100);
        $before = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        $due = Pay::due($before, 50);
        Pay::bank(function (): never {
            Pay::commitChecks(); // the first transaction is over when the bank is asked
            throw new GatewayFailed('no answer');
        });
        $problem = Pay::problem(fn () => Pay::start($this->user, $this->booking->id, useWallet: true, shown: 450));

        expect([$problem->problem, $problem->status])->toBe(['no_bank_page', 503])
            ->and(Payment::query()->sole()->only(['status', 'session_key']))->toBe(['status' => 'failed', 'session_key' => null])
            ->and(Payment::query()->sole()->next_check_at)->not->toBeNull()
            ->and($due->refresh()->in_checkout_id)->toBeNull()->and(Pay::basket()[0])->toBe('open')
            ->and(Pay::balances()[2200])->toBe(100)->and(Pay::balances())->not->toHaveKey(2220);
    });

    it('answers after a second tap closed this attempt: that one has the page', function (): void {
        $again = null;
        Pay::bank(function () use (&$again): BankPage {
            if ($again === null) {
                $again = 'now';
                Pay::wallet($this->user->id, 100);
                $again = Pay::start($this->user, $this->booking->id, useWallet: true, shown: 400);
            }

            return new BankPage('session', 'https://bank.test/page');
        });
        $problem = Pay::problem(fn () => Pay::start($this->user, $this->booking->id));

        expect($problem->problem)->toBe('attempt_replaced')
            ->and(Payment::query()->orderBy('id')->pluck('status')->all())->toBe(['cancelled', 'pending'])
            ->and(Payment::query()->where('status', 'pending')->sole()->id)->toBe($again->paymentId);
    });
});
