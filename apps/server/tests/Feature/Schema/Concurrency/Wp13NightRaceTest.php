<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\NightRun;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\Differences;
use App\Modules\Payments\Support\NightRuns;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RacePair;
use Tests\Support\SslCommerzFake as Bank;

/*
 * The night with two connections that commit (plan-WP-13 decisions 41 and 42): one batch at a time, a batch that was taken for dead writes
 * nothing any more, and one open row for one thing.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 19:30:00');
    Queue::fake();
    $this->pair = new RacePair;
    $this->pair->committed(fn () => app(NightRuns::class)->begin('2027-01-16'));
    $this->now = fn (): NightRun => $this->pair->on(fn (): NightRun => NightRun::query()->where('part', 'paid')->sole());
});

afterEach(fn () => $this->pair->down());

it('gives the night to one of two batches', function (string $level): void {
    $take = static fn (): ?string => app(NightRuns::class)->take()?->part;
    $answer = $this->pair->raceThenAgain($level, $take, $take);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => null])->and(($this->now)()->busy_until?->greaterThan($this->clock->now()))->toBeTrue();
})->with(RacePair::LEVELS);

it('lets a batch that was taken for dead write nothing', function (string $level): void {
    $dead = $this->pair->committed(static fn (): ?NightRun => app(NightRuns::class)->take());
    $this->clock->advance('71 seconds');
    $paymentId = $this->pair->committed(static fn (): string => Bank::payment()->id);
    $answer = $this->pair->raceThenAgain($level, static fn () => app(NightRuns::class)->take(), static fn (): bool => app(NightRuns::class)->write($dead, ['last_id' => $paymentId, 'asked' => 1]));

    $row = ($this->now)();
    expect($answer)->toBe(['waited' => true, 'value' => false, 'error' => null])->and([$row->last_id, $row->asked])->toBe([null, 0])->and($row->busy_until?->equalTo($this->clock->now()->addSeconds(70)))->toBeTrue();
})->with(RacePair::LEVELS);

it('opens one row for one thing when two find it at once', function (string $level): void {
    $payment = $this->pair->committed(static fn (): Payment => Bank::payment());
    $see = static fn () => app(Differences::class)->see(DifferenceKind::OursOnly, ['payment_id' => $payment->id], 50000, 0);
    $answer = $this->pair->raceThenAgain($level, $see, $see);

    expect([$answer['waited'], $answer['error']])->toBe([true, null])
        ->and($this->pair->on(static fn (): int => MoneyDifference::query()->where('payment_id', $payment->id)->count()))->toBe(1);
})->with(RacePair::LEVELS);
