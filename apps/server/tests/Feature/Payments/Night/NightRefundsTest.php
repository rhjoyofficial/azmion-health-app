<?php

declare(strict_types=1);

use App\Modules\Payments\Jobs\AskRefundJob;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Jobs\DueRefundsJob;
use App\Modules\Payments\Jobs\NightlyCompareJob;
use App\Modules\Payments\Models\NightRun;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\NightRows;
use App\Modules\Payments\Support\NightRuns;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\SslCommerzFake as Bank;

/*
 * The third part of the night: the refunds on their way (plan-WP-13 decision 42), after both halves of the payments. The words of the bank
 * and what follows from them are StuckRefundTest and RealBankRefundTest.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Str::createUuidsUsing(fn () => Uuid::uuid7($this->clock->now()));
    $this->bank = Bank::boot();
    Queue::fake();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $payment = Payment::query()->findOrFail(Pay::start($this->user, Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'))->id)->paymentId);
    $this->bank->tries[$payment->tran_id] = [Bank::paid($payment->tran_id)];
    app()->forgetScopedInstances();
    app()->call([new CheckPaymentJob($payment->id), 'handle']);
    $this->payment = $payment->refresh();
    /** So many refunds of one taka, on their way since noon. */
    $this->sent = fn (int $count, string $status = 'initiated'): array => array_map(function () use ($status): string {
        $refund = Refund::factory()->walkedTo($status)->create(['checkout_id' => $this->payment->checkout_id, 'payment_id' => $this->payment->id, 'amount_taka' => 1, 'cash_taka' => 1, 'to_send_taka' => $status === 'failed' ? 0 : 1,
            'rule_snapshot' => ['sent_at' => $this->clock->now()->toIso8601String()]]);
        $status === 'initiated' && DB::table('refunds')->where('id', $refund->id)->update(['gateway_refund_ref' => "REF{$refund->id}", 'next_check_at' => $this->clock->now()->addHours(6)]);

        return $refund->id;
    }, range(1, $count));
    $this->bank->refundState = ['APIConnect' => 'DONE', 'status' => 'processing', 'refund_ref_id' => 'of another refund'];
    /** The night, batch after batch. For each batch: how many refunds it asked about. */
    $this->night = function (string $date = '2027-01-16'): array {
        $this->clock->set(CarbonImmutable::parse("{$date} 01:30", 'Asia/Dhaka'));
        Queue::fake();
        NightlyCompareJob::dispatch();
        $batches = [];
        while (($next = Queue::pushed(NightlyCompareJob::class)->first()) !== null && count($batches) < 50) {
            Queue::fake();
            $before = ($this->asked)();
            app()->forgetScopedInstances();
            app()->call([$next, 'handle']);
            $batches[] = ($this->asked)() - $before;
        }

        return $batches;
    };
    $this->asked = fn (): int => count(array_filter($this->bank->kinds(), static fn (string $kind): bool => $kind === 'refund_state'));
    $this->row = static fn (string $night = '2027-01-16'): NightRun => NightRun::query()->where('part', 'refunds')->where('night', $night)->sole();
});

afterEach(fn () => Str::createUuidsNormally());

it('asks about each refund on its way, after the payments, once a night, and nobody asks again by day', function (): void {
    $ids = ($this->sent)(3);
    expect(($this->night)())->toBe([0, 0, 3])->and(NightRun::query()->whereNull('finished_at')->count())->toBe(0)
        ->and([($this->row)()->asked, ($this->row)()->last_id])->toBe([3, $ids[2]])->and(DB::table('refunds')->whereIn('id', $ids)->pluck('checks')->all())->toBe([1, 1, 1]);
    $kinds = $this->bank->kinds();
    expect(array_slice($kinds, -3))->toBe(['refund_state', 'refund_state', 'refund_state']);

    // The net of every five minutes, late in the evening of the same day.
    $this->clock->set(CarbonImmutable::parse('2027-01-17 01:25', 'Asia/Dhaka'));
    Queue::fake();
    app()->call([new DueRefundsJob, 'handle']);
    Queue::assertNotPushed(AskRefundJob::class);
    expect(($this->night)('2027-01-17'))->toBe([0, 0, 3]);
});

it('leaves alone what has not left, what is over, and what left less than six hours ago', function (): void {
    ($this->sent)(1, 'approved');
    $over = ($this->sent)(1, 'failed');
    DB::table('refunds')->where('id', $over[0])->update(['checks' => 2]);
    $this->clock->set(CarbonImmutable::parse('2027-01-15 23:00', 'Asia/Dhaka'));
    $young = ($this->sent)(1);
    expect(($this->night)())->toBe([0, 0, 0])->and(Refund::query()->findOrFail($young[0])->checks)->toBe(0)->and(($this->row)()->asked)->toBe(0);
});

it('asks no more than a job has time for, and goes on behind the last one', function (): void {
    ($this->sent)(205);
    expect(($this->night)())->toBe([0, 0, 100, 100, 5])->and(($this->row)()->asked)->toBe(205);
});

it('starts no question after 40 seconds, and a silent bank keeps the night from nothing', function (): void {
    ($this->sent)(7);
    $this->bank->silent = ['refund_state'];
    $this->bank->meanwhile = fn () => $this->clock->advance('15 seconds');
    expect(($this->night)())->toBe([0, 0, 3, 3, 1])->and(($this->row)()->finished_at)->not->toBeNull()
        ->and(DB::table('refunds')->where('status', 'initiated')->pluck('checks')->unique()->values()->all())->toBe([1]);
});

it('goes on behind one that fails', function (): void {
    Exceptions::fake();
    $ids = ($this->sent)(3);
    DB::table('refunds')->where('id', $ids[1])->update(['rule_snapshot' => '{}']);
    ($this->night)();
    Exceptions::assertReportedCount(1);
    expect(DB::table('refunds')->whereIn('id', $ids)->orderBy('id')->pluck('checks')->all())->toBe([1, 0, 1])->and(($this->row)()->finished_at)->not->toBeNull();
});

it('is no part of the limit of the payments', function (): void {
    ($this->sent)(3);
    Pay::set('payments.nightly_check_limit', 100);
    ($this->night)();
    DB::table('night_runs')->where('part', 'refunds')->update(['asked' => 5000]);
    expect(app(NightRuns::class)->used(NightRun::query()->where('part', 'payments')->sole()))->toBeLessThan(100);
});

it('finds the refunds by their index', function (): void {
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });
    app(NightRows::class)->refunds(new NightRun(['part' => 'refunds', 'night' => '2027-01-16', 'started_at' => $this->clock->now()]), 100);
    // The open ones, or by the id: two unique indexes begin with it.
    expect($queries)->toHaveCount(1)->and(IndexPlan::of(...$queries[0]))->toMatch('/refunds_queue_index|refunds_pkey|refunds_id_cause_ref_unique/')->not->toContain('Seq Scan');
});
