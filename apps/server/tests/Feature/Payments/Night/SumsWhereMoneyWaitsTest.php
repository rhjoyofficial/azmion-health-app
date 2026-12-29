<?php

declare(strict_types=1);

use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Actions\Refunds\DecideRefund;
use App\Modules\Payments\Actions\Refunds\RefundByHand;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Gateway\PracticeRefund;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\HandRefund;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;
use Tests\Support\SumsFixtures as Sums;

/*
 * The night finds nothing at any place where money waits for its next step (plan-WP-13 decision 42). The random stories ask the same
 * after every step; here each place is named, so none can be missing by chance.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    [$this->ann, $this->ben] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office')];
    $this->book = function (string $at, int $feeTaka = 500): Booking {
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, $at));
        DB::table('bookings')->where('id', $booking->id)->update(['fee_taka' => $feeTaka]);

        return $booking->refresh();
    };
    $this->right = function (string $place, array $waits = []): void {
        Pay::commitChecks();
        expect(Sums::found())->toBe(Sums::nothing($waits), $place);
    };
});

it('from the bank page to a held payment, through or back', function (bool $through): void {
    Pay::wallet($this->user->id, 120);
    $id = (string) Pay::start($this->user, ($this->book)('2027-01-18 09:00')->id, useWallet: true, shown: 380)->paymentId;
    expect([Checkout::query()->sole()->status, Pay::balances()[2220] ?? 0])->toBe(['awaiting_payment', 120]);
    ($this->right)('the basket is at the bank, a part of the wallet put aside');

    Pay::press($id, PracticeButton::Risky);
    expect(Pay::check($id)->status)->toBe('on_hold')->and(Pay::balances()[2210] ?? 0)->toBe(380);
    ($this->right)('held for its risk');

    app()->forgetScopedInstances();
    app(DecideHeldPayment::class)->{$through ? 'release' : 'refuse'}($this->ann, $id, 'We asked the bank about it.');
    expect(Payment::query()->findOrFail($id)->unused_reason)->toBe($through ? null : 'held_refused');
    ($this->right)('decided');
})->with(['through' => true, 'back' => false]);

it('at each step of a refund that needs a second person', function (): void {
    $booking = ($this->book)('2027-01-18 09:00', 2600);
    Pay::paid($this->user, $booking->id, shown: 2600);
    ($this->right)('paid, the share of the doctor waits');
    $state = static fn (): string => Refund::query()->sole()->status;

    app()->forgetScopedInstances();
    app(RefundByHand::class)->handle($this->ann, new HandRefund(Checkout::query()->sole()->id, 'complaint', 'The line broke down.', 2500, true, 2600));
    expect($state())->toBe('requested');
    ($this->right)('requested');

    app()->forgetScopedInstances();
    app(DecideRefund::class)->handle($this->ben, Refund::query()->sole()->id, true);
    expect($state())->toBe('approved')->and(Pay::balances()[2210])->toBe(2500);
    ($this->right)('approved, not sent');

    Back::play(PracticeRefund::OnItsWay);
    $this->clock->advance('1 hour');
    Back::due();
    expect($state())->toBe('initiated')->and(Pay::balances()[2210])->toBe(2500);
    ($this->right)('on its way');

    Back::play(PracticeRefund::Refunded);
    $this->clock->advance('25 hours');
    Back::due();
    expect($state())->toBe('succeeded')->and(Pay::balances()[2210] ?? 0)->toBe(0);
    ($this->right)('arrived');
});

it('names money that came too late only while it has no refund for more than an hour', function (): void {
    $slot = BookingFixtures::slot($this->doctor, '2027-01-18 09:00');
    $booking = Pay::booked($this->user, $this->person->id, $slot);
    $id = (string) Pay::start($this->user, $booking->id)->paymentId;
    Pay::press($id, PracticeButton::Late);
    Pay::runOut($this->clock, $booking);
    [$other, $person] = BookingFixtures::signedUp();
    Pay::booked($other, $person->id, $slot);
    $this->clock->advance('2 minutes');
    expect(Pay::check($id)->unused_reason)->toBe('too_late')->and(Refund::query()->count())->toBe(0)->and(Pay::balances())->toBe([1100 => 500, 2210 => 500]);
    ($this->right)('unused, no refund row yet');

    $this->clock->advance('61 minutes');
    ($this->right)('unused for too long', [$id]);

    app()->forgetScopedInstances();
    app(SettleBookingDebts::class)->handle($booking->id);
    expect(Refund::query()->count())->toBe(1);
    ($this->right)('its refund is written');
});

it('with an open due, and with one that a refund has eaten', function (): void {
    $booking = ($this->book)('2027-01-18 09:00');
    Pay::paid($this->user, $booking->id);
    Pay::due($booking, 120);
    expect(Pay::balances()[1200])->toBe(120);
    ($this->right)('a due is open');

    app()->forgetScopedInstances();
    app(RefundByHand::class)->handle($this->ann, new HandRefund(Checkout::query()->sole()->id, 'complaint', 'The line broke down.', 300, true, 620));
    expect(Pay::balances()[1200] ?? 0)->toBe(0);
    ($this->right)('the due is closed out of the refund');
});
