<?php

declare(strict_types=1);

use App\Core\Ledger\Models\JournalEntry;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Events\RefundDecided;
use App\Modules\Payments\Events\RefundDone;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\Refund;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/*
 * What a booking owes back becomes refunds (plan-WP-13 decisions 21 to 24, 27 and 44; P6 and P8 of decision 17). The consult begins
 * on 17 January at 9:00; at noon of the 15th all comes back, ten hours before it half.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Event::fake([RefundDecided::class, RefundDone::class]);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->slot = BookingFixtures::slot($this->doctor, '2027-01-17 09:00');
    $this->booking = Pay::booked($this->user, $this->person->id, $this->slot);
});

afterEach(function (): void {
    Pay::commitChecks();
});

function pay13_tenHoursBefore(): void
{
    test()->clock->set('2027-01-16 17:00:00');
}

/** The debt is settled, and once more: nothing is owed twice. */
function pay13_settlesDebt(string $bookingId): void
{
    app()->forgetScopedInstances();
    $settle = app(SettleBookingDebts::class);
    expect($settle->handle($bookingId))->toBeTrue();
    $after = [Pay::refunds(), JournalEntry::query()->count(), Pay::balances()];
    expect($settle->handle($bookingId))->toBeFalse()->and([Pay::refunds(), JournalEntry::query()->count(), Pay::balances()])->toBe($after)
        ->and(Booking::query()->findOrFail($bookingId)->refund_settled_at)->not->toBeNull();
}

describe('the patient cancels', function (): void {
    it('late: half goes back to the card, the doctor and we give half of our parts', function (): void {
        Pay::paid($this->user, $this->booking->id);
        pay13_tenHoursBefore();
        MyBookingFixtures::cancel($this->user, $this->booking->id, 5000, 'original_method');
        pay13_settlesDebt($this->booking->id);

        $refund = Refund::query()->sole();
        expect($refund->only(['reason_code', 'status', 'destination', 'amount_taka', 'cash_taka', 'wallet_taka', 'to_send_taka', 'fraction_bp', 'base_taka', 'doctor_clawback_taka', 'platform_part_taka', 'clawback_account']))
            ->toBe(['reason_code' => 'patient_cancel', 'status' => 'approved', 'destination' => 'original_method', 'amount_taka' => 250, 'cash_taka' => 250, 'wallet_taka' => 0, 'to_send_taka' => 250,
                'fraction_bp' => 5000, 'base_taka' => 250, 'doctor_clawback_taka' => 200, 'platform_part_taka' => 50, 'clawback_account' => 'pending'])
            ->and(Pay::balances())->toBe([1100 => 500, 2100 => 200, 2210 => 250, 4110 => 50])
            ->and(DoctorEarning::query()->sole()->only(['clawed_back_taka', 'base_taka']))->toBe(['clawed_back_taka' => 200, 'base_taka' => 250])
            ->and(Checkout::query()->sole()->only(['status', 'refunded_taka']))->toBe(['status' => 'partially_refunded', 'refunded_taka' => 250]);
        Event::assertDispatchedTimes(RefundDecided::class, 1);
        Event::assertNotDispatched(RefundDone::class);
    });

    it('into the wallet: it is done at once', function (): void {
        Pay::paid($this->user, $this->booking->id);
        pay13_tenHoursBefore();
        MyBookingFixtures::cancel($this->user, $this->booking->id, 5000, 'wallet');
        pay13_settlesDebt($this->booking->id);

        expect(Pay::refunds())->toBe([['patient_cancel', 'succeeded', 250, 250, 0]])->and(Pay::balances())->toBe([1100 => 500, 2100 => 200, 2200 => 250, 4110 => 50]);
        Event::assertDispatchedTimes(RefundDone::class, 1);
    });

    it('in good time: everything goes back, the card part first and the wallet part into the wallet', function (): void {
        Pay::wallet($this->user->id, 120);
        Pay::paid($this->user, $this->booking->id, useWallet: true, shown: 380);
        MyBookingFixtures::cancel($this->user, $this->booking->id, 10000, 'original_method');
        pay13_settlesDebt($this->booking->id);

        expect(Pay::refunds())->toBe([['patient_cancel', 'approved', 500, 120, 380]])->and(Pay::balances())->toBe([1000 => 120, 1100 => 380, 2200 => 120, 2210 => 380])
            ->and(Checkout::query()->sole()->status)->toBe('refunded');
    });

    it('paid by the wallet alone: there is no card to send it to', function (): void {
        Pay::wallet($this->user->id, 500);
        Pay::start($this->user, $this->booking->id, useWallet: true, shown: 0);
        pay13_tenHoursBefore();
        MyBookingFixtures::cancel($this->user, $this->booking->id, 5000, 'original_method');
        pay13_settlesDebt($this->booking->id);

        expect(Pay::refunds())->toBe([['patient_cancel', 'succeeded', 250, 250, 0]])->and(Refund::query()->sole()->payment_id)->toBeNull()
            ->and(Pay::balances())->toBe([1000 => 500, 2100 => 200, 2200 => 250, 4110 => 50]);
    });

    it('with pass_through: the charge goes back in the same part', function (): void {
        Pay::set('payments.money_model', 'pass_through');
        Pay::paid($this->user, $this->booking->id, shown: 600);
        pay13_tenHoursBefore();
        MyBookingFixtures::cancel($this->user, $this->booking->id, 5000, 'original_method');
        pay13_settlesDebt($this->booking->id);

        expect(Pay::balances())->toBe([1100 => 600, 2100 => 250, 2210 => 300, 4100 => 50]);
    });

    it('the setting says where money goes, before the wish of the patient; a removed person has no use for a wallet', function (string $setting, bool $removed, string $destination): void {
        Pay::set('refunds.destination', $setting);
        Pay::paid($this->user, $this->booking->id);
        $wish = $setting === 'patient_choice' ? 'wallet' : null;
        MyBookingFixtures::cancel($this->user, $this->booking->id, 10000, $wish);
        if ($removed) {
            DB::table('persons')->where('id', $this->person->id)->update(['deleted_at' => '2027-01-15 06:01+00']);
        }
        pay13_settlesDebt($this->booking->id);

        expect(Refund::query()->sole()->destination)->toBe($destination);
    })->with([['patient_choice', false, 'wallet'], ['patient_choice', true, 'original_method'], ['wallet', false, 'wallet'], ['original_method', false, 'original_method']]);
});

describe('a due of the same booking', function (): void {
    it('is closed first; only the rest is money (P6c)', function (): void {
        Pay::paid($this->user, $this->booking->id);
        $due = Pay::pass($this->booking, feeTaka: 600);
        expect($due->owed_taka)->toBe(100)->and(Pay::balances())->toBe([1100 => 500, 1200 => 100, 2100 => 480, 4110 => 120]);
        pay13_tenHoursBefore();
        MyBookingFixtures::cancel($this->user, $this->booking->id, 5000, 'original_method');
        pay13_settlesDebt($this->booking->id);

        expect($due->refresh()->only(['status', 'netted_taka']))->toBe(['status' => 'netted', 'netted_taka' => 100])->and(Pay::refunds())->toBe([['patient_cancel', 'approved', 200, 0, 200]])
            ->and(Pay::balances())->toBe([1100 => 500, 2100 => 240, 2210 => 200, 4110 => 60]);
    });

    it('paid in the basket of another booking: money goes back to both baskets, never more to one than was paid there', function (): void {
        Pay::paid($this->user, $this->booking->id);
        $due = Pay::pass($this->booking, feeTaka: 600);
        $other = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        Pay::paid($this->user, $other->id, shown: 600);
        expect($due->refresh()->status)->toBe('paid');
        MyBookingFixtures::cancel($this->user, $this->booking->id, 10000, 'original_method');
        pay13_settlesDebt($this->booking->id);

        expect(Refund::query()->orderBy('amount_taka')->pluck('amount_taka')->all())->toBe([100, 500])->and(Refund::query()->distinct()->count('checkout_id'))->toBe(2)
            ->and(Pay::balances())->toBe([1100 => 1100, 2100 => 400, 2210 => 600, 4110 => 100]);
    });

    it('that is being paid right now: the debt waits, and is settled when that payment has ended', function (): void {
        Pay::paid($this->user, $this->booking->id);
        $due = Pay::pass($this->booking, feeTaka: 600);
        $other = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        $id = (string) Pay::start($this->user, $other->id, shown: 600)->paymentId;
        MyBookingFixtures::cancel($this->user, $this->booking->id, 10000, 'original_method');
        app()->forgetScopedInstances();
        expect(app(SettleBookingDebts::class)->handle($this->booking->id))->toBeFalse()->and(Pay::refunds())->toBe([]);

        Pay::press($id, PracticeButton::Failed);
        Pay::check($id);
        pay13_settlesDebt($this->booking->id);
        expect($due->refresh()->status)->toBe('netted')->and(Pay::refunds())->toBe([['patient_cancel', 'approved', 500, 0, 500]]);
    });
});

it('S8: money that came too late goes back whole, once', function (): void {
    $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
    Pay::press($id);
    MyBookingFixtures::cancel($this->user, $this->booking->id, null);
    Pay::check($id);
    pay13_settlesDebt($this->booking->id);

    expect(Pay::refunds())->toBe([['hold_expired_paid', 'approved', 500, 0, 500]])->and(Refund::query()->sole()->booking_id)->toBe($this->booking->id)
        ->and(Pay::balances())->toBe([1100 => 500, 2210 => 500]);
});

describe('the office gives more than the rule', function (): void {
    beforeEach(function (): void {
        // The rule gives half; the office gives everything: 5,000 taka, more than one person may give alone.
        DB::table('bookings')->where('id', $this->booking->id)->update(['fee_taka' => 5000]);
        Pay::paid($this->user, $this->booking->id, shown: 5000);
        pay13_tenHoursBefore();
        $this->ann = OfficeFixtures::office();
        $this->ben = OfficeFixtures::office();
        $this->cancel = function (bool $all): void {
            app()->forgetScopedInstances();
            app(CancelBooking::class)->handle($this->booking->id, CancelBy::office($this->ann, $all, $all ? null : 5000, 'The patient called.', MyBookingFixtures::version($this->booking->id)));
            app()->forgetScopedInstances();
        };
        $this->settle = app(SettleBookingDebts::class);
    });

    it('as much as the rule: nobody else is asked', function (): void {
        ($this->cancel)(false);
        pay13_settlesDebt($this->booking->id);
        expect(Pay::refunds())->toBe([['office_cancel', 'approved', 2500, 0, 2500]]);
    });

    it('more, and above the sum of one person: it waits, with nothing booked, until the second one agrees', function (): void {
        ($this->cancel)(true);
        $before = Pay::balances();
        expect($this->settle->handle($this->booking->id))->toBeFalse()->and($this->settle->handle($this->booking->id))->toBeFalse()
            ->and(Pay::refunds())->toBe([['office_cancel', 'requested', 5000, 0, 0]])->and(Pay::balances())->toBe($before);

        expect(Pay::problem(fn () => $this->settle->decide($this->booking->id, $this->ann, true, Pay::waitingRow($this->booking->id)))->problem)->toBe('second_person_same')
            ->and(Pay::problem(fn () => $this->settle->decide($this->booking->id, $this->user, true, Pay::waitingRow($this->booking->id)))->problem)->toBe('own_money');

        $this->settle->decide($this->booking->id, $this->ben, true, Pay::waitingRow($this->booking->id));
        expect(Pay::refunds())->toBe([['office_cancel', 'approved', 5000, 0, 5000]])->and(Pay::balances())->toBe([1100 => 5000, 2210 => 5000])
            ->and(Refund::query()->sole()->only(['requested_by', 'approved_by']))->toBe(['requested_by' => $this->ann->id, 'approved_by' => $this->ben->id])
            ->and(Pay::problem(fn () => $this->settle->decide($this->booking->id, $this->ben, true, Pay::waitingRow($this->booking->id)))->problem)->toBe('nothing_waits');
    });

    it('more, by somebody of the office who was locked since: nobody can agree to it, the no still counts', function (): void {
        ($this->cancel)(true);
        $this->settle->handle($this->booking->id);
        DB::table('users')->where('id', $this->ann->id)->update(['status' => 'locked']);
        expect(Pay::problem(fn () => $this->settle->decide($this->booking->id, $this->ben, true, Pay::waitingRow($this->booking->id)))->problem)->toBe('asker_may_not')
            ->and(Pay::refunds())->toBe([['office_cancel', 'requested', 5000, 0, 0]]);

        $this->settle->decide($this->booking->id, $this->ben, false, Pay::waitingRow($this->booking->id));
        expect(Pay::refunds())->toBe([['office_cancel', 'rejected', 5000, 0, 0], ['office_cancel', 'approved', 2500, 0, 2500]]);
    });

    it('the second person says no: the patient still gets what the rule gives', function (): void {
        ($this->cancel)(true);
        $this->settle->handle($this->booking->id);
        $this->settle->decide($this->booking->id, $this->ben, false, Pay::waitingRow($this->booking->id));

        expect(Pay::refunds())->toBe([['office_cancel', 'rejected', 5000, 0, 0], ['office_cancel', 'approved', 2500, 0, 2500]])
            ->and(Pay::balances())->toBe([1100 => 5000, 2100 => 2000, 2210 => 2500, 4110 => 500]);
    });
});
