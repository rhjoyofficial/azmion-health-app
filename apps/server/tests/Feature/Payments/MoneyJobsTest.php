<?php

declare(strict_types=1);

use App\Modules\Booking\Jobs\ReleaseUnpaidBookingsJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Jobs\SettleBookingDebtsJob;
use App\Modules\Payments\Jobs\SweepMoneyJob;
use App\Modules\Payments\Models\Checkout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/* The two jobs that end what nobody else ends (plan-WP-13 decisions 14 and 21). */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->book = fn (string $at): Booking => Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, $at));
    $this->run = function (object $job): void {
        app()->forgetScopedInstances();
        app()->call([$job, 'handle']);
    };
});

it('lets go of a basket whose time is over, and of no other', function (): void {
    Pay::wallet($this->user->id, 100);
    $booking = ($this->book)('2027-01-17 09:00');
    Pay::start($this->user, $booking->id, useWallet: true, shown: 400);
    ($this->run)(new SweepMoneyJob);
    expect(Pay::basket()[0])->toBe('awaiting_payment');

    $this->clock->set($booking->pay_by);
    ($this->run)(new ReleaseUnpaidBookingsJob);
    ($this->run)(new SweepMoneyJob);
    expect(Pay::basket()[0])->toBe('expired')->and(Pay::balances())->toBe([1000 => 100, 2200 => 100]);
    ($this->run)(new SweepMoneyJob);
    expect(Pay::balances())->toBe([1000 => 100, 2200 => 100]);
});

it('settles the debt of a cancelled booking right after it, and of all others every five minutes', function (): void {
    [$first, $second] = [($this->book)('2027-01-17 09:00'), ($this->book)('2027-01-18 09:00')];
    foreach ([$first, $second] as $booking) {
        Pay::paid($this->user, $booking->id);
        MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'original_method');
    }
    Queue::assertPushed(SettleBookingDebtsJob::class, fn (SettleBookingDebtsJob $job): bool => $job->bookingId === $first->id);
    ($this->run)(new SettleBookingDebtsJob($first->id));
    expect(Pay::refunds())->toHaveCount(1);
    ($this->run)(new SettleBookingDebtsJob);
    expect(Pay::refunds())->toHaveCount(2)->and(Booking::query()->whereNull('refund_settled_at')->count())->toBe(0);
});

it('goes on with the next debt when one cannot be settled', function (): void {
    Exceptions::fake();
    [$first, $second] = [($this->book)('2027-01-17 09:00'), ($this->book)('2027-01-18 09:00')];
    foreach ([$first, $second] as $booking) {
        Pay::paid($this->user, $booking->id);
        MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'original_method');
    }
    // The first booking lost its money row: nobody can say where its money came from.
    DB::table('bookings')->where('id', $first->id)->update(['refund_reason' => 'hold_expired_paid']);
    ($this->run)(new SettleBookingDebtsJob);

    Exceptions::assertReported(LogicException::class);
    expect(Pay::refunds())->toHaveCount(1)->and(Checkout::query()->where('purpose_id', $second->id)->sole()->status)->toBe('refunded')
        ->and($first->refresh()->refund_settled_at)->toBeNull();
});
