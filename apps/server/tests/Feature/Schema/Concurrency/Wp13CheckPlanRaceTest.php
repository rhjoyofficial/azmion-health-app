<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Payments\Jobs\AskOpenPaymentsJob;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\CheckPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RacePair;
use Tests\Support\SslCommerzFake as Bank;

/*
 * The check plan with two connections that commit (plan-WP-13 decision 12): two runs give out a payment once, and the time of the next
 * question never comes back onto a payment that was settled meanwhile.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    $this->payment = $this->pair->committed(fn (): Payment => Bank::payment(['next_check_at' => $this->clock->now()->subMinute()]));
    $this->ask = static function (): array {
        Queue::fake();
        app()->call([new AskOpenPaymentsJob, 'handle']);

        return Queue::pushed(CheckPaymentJob::class)->map(static fn (CheckPaymentJob $job): string => $job->paymentId)->all();
    };
    $this->now = fn (): Payment => $this->pair->on(fn (): Payment => Payment::query()->findOrFail($this->payment->id));
});

afterEach(fn () => $this->pair->down());

it('gives out a due payment once when two runs meet, and nobody waits', function (string $level): void {
    $answer = $this->pair->race($level, $this->ask, $this->ask);

    expect($answer)->toBe(['waited' => false, 'value' => [], 'error' => null])->and(($this->now)()->next_check_at->greaterThan($this->clock->now()))->toBeTrue();
})->with(RacePair::LEVELS);

it('plans nothing more when the payment was settled between the question and the plan', function (string $level, string $step): void {
    $id = $this->payment->id;
    $settled = static fn () => DB::table('payments')->where('id', $id)->update(['status' => 'on_hold', 'hold_reason' => 'risk', 'confirmed_paisa' => 50000, 'next_check_at' => null]);
    $plan = static fn () => $step === 'begin' ? app(CheckPlan::class)->begin($id) : app(CheckPlan::class)->next($id, true);
    $answer = $this->pair->raceThenAgain($level, $settled, $plan);

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()->and([($this->now)()->next_check_at, ($this->now)()->checks])->toBe([null, 0]);
})->with(RacePair::LEVELS)->with(['begin', 'next']);
