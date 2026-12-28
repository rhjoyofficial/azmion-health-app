<?php

declare(strict_types=1);

use App\Core\Ledger\Models\JournalEntry;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Payments\Actions\Checkout\SettlePayment;
use App\Modules\Payments\Actions\Checkout\StopPayment;
use App\Modules\Payments\Contracts\BankState;
use App\Modules\Payments\Contracts\BankTry;
use App\Modules\Payments\Events\CheckoutPaid;
use App\Modules\Payments\Events\MoneyNeedsYou;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/*
 * The table of plan-WP-13 decision 13, line by line: S1 to S9. Whatever the bank confirmed is in the books afterwards, and the same
 * news told twice changes nothing.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Event::fake([CheckoutPaid::class, MoneyNeedsYou::class]);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->slot = BookingFixtures::slot($this->doctor, '2027-01-17 09:00');
    $this->booking = Pay::booked($this->user, $this->person->id, $this->slot);
});

afterEach(function (): void {
    Pay::commitChecks();
});

/** @return list<mixed> everything a settle may write */
function pay13_picture(): array
{
    return [Payment::query()->orderBy('id')->get(['id', 'status', 'amount_taka', 'unused_reason', 'journal_entry_id', 'unused_entry_id'])->toArray(),
        Checkout::query()->orderBy('id')->get(['id', 'status', 'money_paid_taka', 'refunded_taka'])->toArray(), Pay::refunds(), JournalEntry::query()->count(),
        MoneyDifference::query()->count(), DoctorEarning::query()->count(), DB::table('bookings')->orderBy('id')->get(['status', 'refund_bp', 'refund_reason'])->toArray(), DB::table('audit_logs')->count()];
}

/** The bank is asked, and once more: the second time changes nothing. */
function pay13_settles(string $paymentId): Payment
{
    $payment = Pay::check($paymentId);
    $after = pay13_picture();
    Pay::check($paymentId);
    expect(pay13_picture())->toEqual($after);

    return $payment->refresh();
}

/** @return array{0: string, 1: string|null, 2: bool} */
function pay13_end(Payment $payment): array
{
    return [$payment->status, $payment->unused_reason, $payment->late_after_hold];
}

describe('S7, the consult is given', function (): void {
    it('paid in time: price, share and earning are booked once', function (): void {
        $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
        Pay::press($id);
        $payment = pay13_settles($id);

        expect(pay13_end($payment))->toBe(['paid', null, false])->and($payment->confirmed_paisa)->toBe(50000)->and($payment->next_check_at)->toBeNull()
            ->and(DB::table('payments')->value('page_address_enc'))->toBeNull()
            ->and(BookingFixtures::state($this->booking->id))->toBe(['confirmed', null, 'waiting'])->and($this->booking->refresh()->checkout_id)->toBe($payment->checkout_id)
            ->and(Checkout::query()->sole()->only(['status', 'money_paid_taka']))->toBe(['status' => 'paid', 'money_paid_taka' => 500])
            ->and(Pay::balances())->toBe([1100 => 500, 2100 => 400, 4110 => 100])
            ->and(DoctorEarning::query()->sole()->only(['doctor_id', 'share_taka', 'clawed_back_taka']))->toBe(['doctor_id' => $this->doctor, 'share_taka' => 400, 'clawed_back_taka' => 0]);
        Event::assertDispatchedTimes(CheckoutPaid::class, 1);
    });

    it('with a part from the wallet: what was put aside is used', function (): void {
        Pay::wallet($this->user->id, 120);
        Pay::paid($this->user, $this->booking->id, useWallet: true, shown: 380);

        expect(Pay::balances())->toBe([1000 => 120, 1100 => 380, 2100 => 400, 4110 => 100])->and(Checkout::query()->sole()->money_paid_taka)->toBe(500);
    });

    it('with a due of before, although another due arose after the payment began', function (): void {
        $before = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        $due = Pay::due($before, 100);
        $id = (string) Pay::start($this->user, $this->booking->id, shown: 600)->paymentId;
        $later = Pay::due($before, 30);
        Pay::press($id);

        expect(pay13_end(pay13_settles($id)))->toBe(['paid', null, false])
            ->and($due->refresh()->only(['status', 'in_checkout_id']))->toBe(['status' => 'paid', 'in_checkout_id' => null])->and($later->refresh()->status)->toBe('open')
            ->and(Pay::balances()[1200])->toBe(30)->and(Pay::balances()[1100])->toBe(600);
    });

    it('late, and the time is still free: it is taken again, the wallet part from the wallet', function (): void {
        Pay::wallet($this->user->id, 120);
        $id = (string) Pay::start($this->user, $this->booking->id, useWallet: true, shown: 380)->paymentId;
        Pay::press($id, PracticeButton::Late);
        Pay::runOut($this->clock, $this->booking);
        expect(Pay::balances())->toBe([1000 => 120, 2200 => 120])->and(Payment::query()->findOrFail($id)->status)->toBe('expired');

        $this->clock->advance('2 minutes');
        expect(pay13_end(pay13_settles($id)))->toBe(['paid', null, false])->and(BookingFixtures::state($this->booking->id)[0])->toBe('confirmed')
            ->and(Pay::balances())->toBe([1000 => 120, 1100 => 380, 2100 => 400, 4110 => 100]);
    });

    it('by an attempt that was closed: the new one ends, and its money would go back', function (): void {
        Pay::wallet($this->user->id, 100);
        $old = (string) Pay::start($this->user, $this->booking->id)->paymentId;
        Pay::press($old);
        $new = (string) Pay::start($this->user, $this->booking->id, useWallet: true, shown: 400)->paymentId;

        // The basket asks for another sum now, so the old payment is not what it was for.
        expect(pay13_end(pay13_settles($old)))->toBe(['paid', 'basket_changed', true])->and(Payment::query()->findOrFail($new)->status)->toBe('pending');
        Pay::press($new);
        expect(pay13_end(pay13_settles($new)))->toBe(['paid', null, false])->and(Pay::refunds())->toBe([['basket_changed', 'approved', 500, 0, 500]])
            ->and(Pay::balances())->toBe([1000 => 100, 1100 => 900, 2100 => 400, 2210 => 500, 4110 => 100]);
    });
});

describe('S2, nothing was paid', function (): void {
    beforeEach(function (): void {
        Pay::wallet($this->user->id, 120);
        $this->due = Pay::due(Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00')), 50);
        $this->id = (string) Pay::start($this->user, $this->booking->id, useWallet: true, shown: 430)->paymentId;
        $this->free = function (string $status): void {
            expect(Payment::query()->findOrFail($this->id)->status)->toBe($status)->and(Pay::basket()[0])->toBe('open')->and($this->due->refresh()->in_checkout_id)->toBeNull()
                ->and(Pay::balances()[2200])->toBe(120)->and(Pay::balances())->not->toHaveKeys([2220, 1100]);
        };
        $this->tell = function (BankTry ...$tries): void {
            app()->forgetScopedInstances();
            app(SettlePayment::class)->handle($this->id, array_values($tries));
        };
    });

    it('failed: everything put aside is free, and the patient may try again', function (): void {
        Pay::press($this->id, PracticeButton::Failed);
        pay13_settles($this->id);
        ($this->free)('failed');
        expect(Pay::paid($this->user, $this->booking->id, useWallet: true, shown: 430)->status)->toBe('paid');
    });

    it('cancelled or expired at the bank', function (BankState $state): void {
        ($this->tell)(new BankTry($state));
        ($this->free)($state->value);
    })->with([BankState::Cancelled, BankState::Expired]);

    it('not tried yet: the page stays open until the kept time is over', function (): void {
        ($this->tell)(new BankTry(BankState::Unattempted));
        expect(Payment::query()->findOrFail($this->id)->status)->toBe('pending');
        $this->clock->set($this->booking->pay_by);
        ($this->tell)(new BankTry(BankState::Unattempted));
        ($this->free)('expired');
    });

    it('a number the bank does not know counts as not paid after 15 minutes', function (): void {
        $this->clock->advance('14 minutes 59 seconds');
        ($this->tell)();
        expect(Payment::query()->findOrFail($this->id)->status)->toBe('pending');
        $this->clock->advance('1 second');
        ($this->tell)();
        ($this->free)('expired');
    });

    it('one try failed and one is valid: the valid one counts, in any order', function (): void {
        ($this->tell)(new BankTry(BankState::Valid, 'BANK1', 'V1', 43000), new BankTry(BankState::Failed));
        expect(Payment::query()->findOrFail($this->id)->status)->toBe('paid');
    });

    it('failed, then valid after all', function (): void {
        ($this->tell)(new BankTry(BankState::Failed));
        ($this->tell)(new BankTry(BankState::Valid, 'BANK1', 'V1', 43000));
        expect(Payment::query()->findOrFail($this->id)->status)->toBe('paid')->and(BookingFixtures::state($this->booking->id)[0])->toBe('confirmed')
            ->and(Pay::balances())->not->toHaveKeys([2200, 2220, 1200]);
    });
});

describe('S3, another amount or currency', function (): void {
    it('is held without an entry, stands on the list, and a refusal gives back the whole taka that came', function (): void {
        $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
        Pay::press($id, PracticeButton::WrongAmount);
        $payment = pay13_settles($id);

        expect([$payment->status, $payment->hold_reason, $payment->confirmed_paisa])->toBe(['on_hold', 'amount', 49900])->and(Pay::balances())->toBe([])
            ->and(MoneyDifference::query()->sole()->only(['kind', 'payment_id', 'expected_paisa', 'found_paisa']))->toBe(['kind' => 'amount', 'payment_id' => $id, 'expected_paisa' => 50000, 'found_paisa' => 49900])
            ->and(Pay::basket()[0])->toBe('open')->and(BookingFixtures::state($this->booking->id)[0])->toBe('pending_payment');
        Event::assertDispatchedTimes(MoneyNeedsYou::class, 1);

        app(SettlePayment::class)->release($id); // only a risk is released
        expect($payment->refresh()->status)->toBe('on_hold');
        app(SettlePayment::class)->refuse($id);
        app(SettlePayment::class)->refuse($id);
        expect(pay13_end($payment->refresh()))->toBe(['paid', 'held_refused', true])->and($payment->amount_taka)->toBe(499)
            ->and(Pay::refunds())->toBe([['held_refused', 'approved', 499, 0, 499]])->and(Pay::balances())->toBe([1100 => 499, 2210 => 499]);
    });

    it('is closed when no whole taka is left to give back', function (BankTry $try, string $why): void {
        $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
        app(SettlePayment::class)->handle($id, [$try]);
        app(SettlePayment::class)->refuse($id);

        $payment = Payment::query()->findOrFail($id);
        expect([$payment->status, $payment->hold_reason])->toBe(['closed', $why])->and(Pay::refunds())->toBe([])->and(Pay::balances())->toBe([]);
        // Closed is the end: the same money told again changes nothing.
        app(SettlePayment::class)->handle($id, [$try]);
        expect(Payment::query()->count())->toBe(1);
    })->with([
        'half a taka' => [new BankTry(BankState::Valid, 'BANK1', 'V1', 50), 'amount'],
        'another currency' => [new BankTry(BankState::Valid, 'BANK1', 'V1', 50000, 'USD'), 'currency'],
    ]);
});

describe('S4, the bank calls it risky', function (): void {
    beforeEach(function (): void {
        Pay::wallet($this->user->id, 100);
        $this->due = Pay::due(Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00')), 50);
        $this->id = (string) Pay::start($this->user, $this->booking->id, useWallet: true, shown: 450)->paymentId;
        Pay::press($this->id, PracticeButton::Risky);
        $this->payment = pay13_settles($this->id);
    });

    it('is held, booked as owed, and keeps nothing: no time, no wallet, no due', function (): void {
        expect([$this->payment->status, $this->payment->hold_reason])->toBe(['on_hold', 'risk'])->and(Pay::basket()[0])->toBe('open')
            ->and($this->due->refresh()->in_checkout_id)->toBeNull()->and(Pay::balances()[2200])->toBe(100)->and(Pay::balances())->not->toHaveKey(2220)
            ->and([Pay::balances()[1100], Pay::balances()[2210]])->toBe([450, 450]);
    });

    it('blocks no other booking of the person: the next one takes the due (N11)', function (): void {
        Pay::set('booking.max_unpaid', 3);
        $next = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-19 09:00'));
        expect(Pay::paid($this->user, $next->id, shown: 550)->status)->toBe('paid')->and($this->due->refresh()->status)->toBe('paid');
    });

    it('released in time: the consult is given out of the money that was owed', function (): void {
        app(SettlePayment::class)->release($this->id);
        app(SettlePayment::class)->release($this->id);

        expect(pay13_end($this->payment->refresh()))->toBe(['paid', null, false])->and(BookingFixtures::state($this->booking->id)[0])->toBe('confirmed')
            ->and(Pay::balances())->not->toHaveKeys([2200, 2210, 2220, 1200])->and(Pay::balances()[1100])->toBe(450);
    });

    it('refused: it goes back whole, and the entry is not written twice', function (): void {
        app(SettlePayment::class)->refuse($this->id);

        expect(pay13_end($this->payment->refresh()))->toBe(['paid', 'held_refused', true])->and(Pay::refunds())->toBe([['held_refused', 'approved', 450, 0, 450]])
            ->and(Pay::balances()[2210])->toBe(450)->and(Pay::balances()[1100])->toBe(450)->and(Pay::balances()[2200])->toBe(100);
    });
});

describe('money that bought nothing', function (): void {
    it('S5: twice under one number: the second has a row of its own and goes back', function (): void {
        $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
        Pay::press($id, PracticeButton::Twice);
        pay13_settles($id);

        expect(Payment::query()->orderBy('id')->get()->map(pay13_end(...))->all())->toBe([['paid', null, false], ['paid', 'paid_twice', true]])
            ->and(Pay::refunds())->toBe([['paid_twice', 'approved', 500, 0, 500]])->and(Pay::balances())->toBe([1100 => 1000, 2100 => 400, 2210 => 500, 4110 => 100]);
    });

    it('S5: two attempts of one basket with a due are both paid: one buys, the other says paid twice', function (): void {
        Pay::due(Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00')), 100);
        $old = Pay::start($this->user, $this->booking->id, shown: 600);
        app(StopPayment::class)->handle($this->user, $old->checkoutId);
        $new = (string) Pay::start($this->user, $this->booking->id, shown: 600)->paymentId;
        Pay::press((string) $old->paymentId);
        Pay::press($new);

        expect(pay13_end(pay13_settles((string) $old->paymentId)))->toBe(['paid', null, false])->and(Payment::query()->findOrFail($new)->status)->toBe('cancelled')
            ->and(pay13_end(pay13_settles($new)))->toBe(['paid', 'paid_twice', true])->and(Pay::refunds())->toBe([['paid_twice', 'approved', 600, 0, 600]]);
    });

    it('S6: the due was paid with another booking meanwhile, or lies in its basket: this one buys nothing', function (string $where): void {
        $other = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        $due = Pay::due($other, 100);
        $old = Pay::start($this->user, $this->booking->id, shown: 600);
        app(StopPayment::class)->handle($this->user, $old->checkoutId);
        $where === 'paid' ? Pay::paid($this->user, $other->id, shown: 600) : Pay::start($this->user, $other->id, shown: 600);
        $before = $due->refresh()->only(['status', 'in_checkout_id', 'paid_checkout_id']);
        Pay::press((string) $old->paymentId);

        expect(pay13_end(pay13_settles((string) $old->paymentId)))->toBe(['paid', 'basket_changed', true])->and(BookingFixtures::state($this->booking->id)[0])->toBe('pending_payment')
            ->and(Pay::refunds())->toBe([['basket_changed', 'approved', 600, 0, 600]])->and($due->refresh()->only(['status', 'in_checkout_id', 'paid_checkout_id']))->toBe($before);
    })->with(['paid', 'in the other basket']);

    it('S7: the attempt of somebody else of the family ends, and what it put aside is free', function (): void {
        $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
        Pay::wallet($caregiver->id, 100);
        $old = (string) Pay::start($this->user, $this->booking->id)->paymentId;
        $new = Pay::start($caregiver, $this->booking->id, useWallet: true, shown: 400, instead: true);
        Pay::press($old);

        expect(pay13_end(pay13_settles($old)))->toBe(['paid', null, false])->and(Payment::query()->findOrFail($new->paymentId)->status)->toBe('expired')
            ->and(Pay::basket($new->checkoutId)[0])->toBe('expired')->and(Pay::balances())->toBe([1000 => 100, 1100 => 500, 2100 => 400, 2200 => 100, 4110 => 100]);
    });

    it('S5: a second payment of a wrong amount is held, although a due is open', function (): void {
        $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
        Pay::due($this->booking, 40);
        app(SettlePayment::class)->handle($id, [new BankTry(BankState::Valid, 'BANK1', 'V1', 50000), new BankTry(BankState::Valid, 'BANK2', 'V2', 50000, 'USD')]);

        expect(Payment::query()->orderBy('id')->pluck('status')->all())->toBe(['paid', 'on_hold']);
    });

    it('S6: let go, and the wallet has spent its part elsewhere: the booking is not asked', function (): void {
        Pay::wallet($this->user->id, 120);
        $id = (string) Pay::start($this->user, $this->booking->id, useWallet: true, shown: 380)->paymentId;
        Pay::press($id, PracticeButton::Late);
        Pay::runOut($this->clock, $this->booking);
        $other = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        Pay::start($this->user, $other->id, useWallet: true, shown: 380);
        $this->clock->advance('2 minutes');

        expect(pay13_end(pay13_settles($id)))->toBe(['paid', 'basket_changed', true])->and(BookingFixtures::state($this->booking->id)[0])->toBe('expired')
            ->and(Pay::refunds())->toBe([['basket_changed', 'approved', 380, 0, 380]])->and(Pay::balances())->toBe([1000 => 120, 1100 => 380, 2210 => 380, 2220 => 120]);
    });

    it('S8: too late, the time is taken: the booking owes it, and no refund row stands yet', function (): void {
        $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
        Pay::press($id, PracticeButton::Late);
        Pay::runOut($this->clock, $this->booking);
        [$other, $person] = BookingFixtures::signedUp();
        Pay::booked($other, $person->id, $this->slot);
        $this->clock->advance('2 minutes');

        expect(pay13_end(pay13_settles($id)))->toBe(['paid', 'too_late', true])->and(MyBookingFixtures::debt($this->booking->id))->toBe([10000, 'hold_expired_paid', null])
            ->and(Pay::refunds())->toBe([])->and(Pay::balances())->toBe([1100 => 500, 2210 => 500]);
    });

    it('S8: cancelled before the money came', function (): void {
        $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
        Pay::press($id);
        MyBookingFixtures::cancel($this->user, $this->booking->id, null);

        expect(pay13_end(pay13_settles($id)))->toBe(['paid', 'cancelled_before', true])->and(MyBookingFixtures::debt($this->booking->id)[1])->toBe('hold_expired_paid')
            ->and(Pay::balances())->toBe([1100 => 500, 2210 => 500]);
    });

    it('S9: what the attempt put aside is free again: the wallet part and the due', function (): void {
        Pay::wallet($this->user->id, 120);
        $due = Pay::due(Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00')), 50);
        $id = (string) Pay::start($this->user, $this->booking->id, useWallet: true, shown: 430)->paymentId;
        app(ConfirmBooking::class)->handle($this->booking->id, PaidBy::checkout('another'), $this->user);
        Pay::press($id);

        expect(pay13_end(pay13_settles($id)))->toBe(['paid', 'paid_twice', true])->and($due->refresh()->only(['status', 'in_checkout_id']))->toBe(['status' => 'open', 'in_checkout_id' => null])
            ->and(Pay::balances()[2200])->toBe(120)->and(Pay::balances())->not->toHaveKey(2220);
    });

    it('S9: the booking had its answer before', function (): void {
        $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
        app(ConfirmBooking::class)->handle($this->booking->id, PaidBy::checkout('another'), $this->user);
        Pay::press($id);

        expect(pay13_end(pay13_settles($id)))->toBe(['paid', 'paid_twice', true])->and(Pay::refunds())->toBe([['paid_twice', 'approved', 500, 0, 500]]);
    });
});
