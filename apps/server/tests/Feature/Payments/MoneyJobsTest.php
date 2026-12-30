<?php

declare(strict_types=1);

use App\Modules\Booking\Events\UnpaidBookingEnded;
use App\Modules\Booking\Jobs\ReleaseUnpaidBookingsJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Jobs\SettleBookingDebtsJob;
use App\Modules\Payments\Jobs\SweepMoneyJob;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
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
    $written = 0;
    DB::listen(function (QueryExecuted $query) use (&$written): void {
        $written += (int) str_starts_with($query->sql, 'update "checkouts"');
    });
    ($this->run)(new SweepMoneyJob);
    // Not even written without a change: that would hold back somebody who is paying, every five minutes.
    expect(Pay::basket()[0])->toBe('awaiting_payment')->and($written)->toBe(0);

    $this->clock->set($booking->pay_by);
    ($this->run)(new ReleaseUnpaidBookingsJob);
    ($this->run)(new SweepMoneyJob);
    expect(Pay::basket()[0])->toBe('expired')->and($written)->toBeGreaterThan(0)->and(Pay::balances())->toBe([1000 => 100, 2200 => 100]);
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

it('makes the refund of a held payment that was let go too late with the next run, five minutes later at most', function (): void {
    $id = (string) Pay::start($this->user, ($this->book)('2027-01-17 09:00')->id)->paymentId;
    Pay::press($id, PracticeButton::Risky);
    Pay::check($id);
    $this->clock->advance('3 days');
    app()->forgetScopedInstances();
    app(DecideHeldPayment::class)->release(OfficeFixtures::office(['FIN'], 'Ann Office'), $id, 'The bank said it is fine.');

    // The consult is over: the money is owed in the books and on the booking, and nobody has pressed anything for a refund.
    expect(Payment::query()->sole())->status->toBe('paid')->unused_reason->toBe('too_late')
        ->and(Booking::query()->sole())->refund_decided_at->not->toBeNull()->refund_settled_at->toBeNull()
        ->and([Pay::balances()[2210], Pay::refunds()])->toBe([500, []]);

    ($this->run)(new SettleBookingDebtsJob);
    Pay::commitChecks();
    expect(Pay::refunds())->toBe([['hold_expired_paid', 'approved', 500, 0, 500]])->and(Pay::balances()[2210])->toBe(500)
        ->and(Booking::query()->sole()->refund_settled_at)->not->toBeNull();
    ($this->run)(new SettleBookingDebtsJob);
    expect(Pay::refunds())->toHaveCount(1);

    $runs = collect(app(Schedule::class)->events())->filter(fn ($event): bool => $event->description === SettleBookingDebtsJob::class);
    expect($runs)->toHaveCount(1)->and($runs->first()->expression)->toBe('*/5 * * * *');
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

it('lets go at once when the patient gives up the time, and when the kept time runs out', function (string $how): void {
    Pay::wallet($this->user->id, 100);
    $booking = ($this->book)('2027-01-17 09:00');
    $id = (string) Pay::start($this->user, $booking->id, useWallet: true, shown: 400)->paymentId;
    if ($how === 'given up') {
        MyBookingFixtures::cancel($this->user, $booking->id, null);
    } else {
        $this->clock->set($booking->pay_by);
        ($this->run)(new ReleaseUnpaidBookingsJob);
    }
    // No sweep has run.
    expect(Pay::basket()[0])->toBe('expired')->and(Pay::balances())->toBe([1000 => 100, 2200 => 100])->and(Payment::query()->sole()->status)->toBe('expired');

    // The bank took the money of its open page all the same.
    Pay::press($id);
    expect(Pay::check($id)->unused_reason)->toBe($how === 'given up' ? 'cancelled_before' : null);
})->with(['given up', 'ran out']);

it('goes on behind 200 baskets that cannot be let go', function (): void {
    Exceptions::fake();
    $booking = ($this->book)('2027-01-17 09:00');
    Event::fake([UnpaidBookingEnded::class]);
    $broken = array_map(fn (int $n): array => ['id' => sprintf('00000000-0000-7000-8000-%012d', $n), 'person_id' => $this->person->id, 'payer_user_id' => $this->user->id,
        'purpose_type' => 'booking', 'purpose_id' => (string) Str::uuid7(), 'status' => 'open', 'subtotal_taka' => 500, 'total_taka' => 500, 'money_model' => 'platform_collects',
        'discount_borne_by' => 'platform', 'expires_at' => '2027-01-15 05:00:00+00', 'created_at' => '2027-01-15 05:00:00+00', 'updated_at' => '2027-01-15 05:00:00+00'], range(1, 200));
    DB::table('checkouts')->insert($broken);
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION pg_temp.stuck() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'stuck'; END $$;
        CREATE TRIGGER aa_stuck BEFORE UPDATE ON checkouts FOR EACH ROW WHEN (OLD.id < '00000000-0000-7000-8000-999999999999') EXECUTE FUNCTION pg_temp.stuck();
        SQL);
    Pay::start($this->user, $booking->id);
    $this->clock->set($booking->pay_by);
    ($this->run)(new ReleaseUnpaidBookingsJob);
    ($this->run)(new SweepMoneyJob);

    expect(Checkout::query()->where('purpose_id', $booking->id)->sole()->status)->toBe('expired')->and(Checkout::query()->where('status', 'open')->count())->toBe(200);
    Exceptions::assertReportedCount(200);
});
