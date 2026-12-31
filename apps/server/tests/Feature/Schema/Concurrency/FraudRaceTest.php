<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\Fraud\DecideFraudSignal;
use App\Modules\Foundation\Actions\RaiseFraudSignal;
use App\Modules\Foundation\Models\FraudSignal;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\RacePair;

/*
 * The list of misuse with two at the same instant (plan-WP-25, "Locks and what happens at once"): one open line for one subject, and one
 * decision.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->pair = new RacePair;
    $this->user = $this->pair->committed(fn (): User => User::factory()->create());
});

afterEach(function (): void {
    $this->pair->down();
});

function w25dx_raise(int $amount = 5): ?string
{
    return app(RaiseFraudSignal::class)->handle('repeated_refunds', 'user', test()->user->id, 50, [], $amount)?->status;
}

/** @return list<array{0: string, 1: int}> */
function w25dx_lines(): array
{
    return test()->pair->on(fn (): array => FraudSignal::query()->where('subject_id', test()->user->id)->orderBy('id')->get()->map(fn (FraudSignal $one): array => [$one->status, $one->times])->all());
}

it('writes one line when two find the same thing together', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level, fn (): ?string => w25dx_raise(), fn (): ?string => w25dx_raise());

    expect($answer)->toBe(['waited' => true, 'value' => 'open', 'error' => null])->and(w25dx_lines())->toBe([['open', 2]]);
})->with(RacePair::LEVELS);

it('takes one decision when two decide together, and the other is told', function (string $level): void {
    [$ann, $ben, $line] = $this->pair->committed(function (): array {
        AccessFixtures::boot();

        return [AccessFixtures::staff(['OPS'], 'Ann'), AccessFixtures::staff(['ADM'], 'Ben'), FraudSignal::factory()->create(['signal' => 'repeated_refunds', 'subject_type' => 'user', 'subject_id' => $this->user->id])];
    });
    $decide = fn (User $who, string $as): string => app(DecideFraudSignal::class)->handle($who, $line->id, $as, 'I looked at each of them')->status;
    $answer = $this->pair->raceThenAgain($level, fn (): string => $decide($ann, 'dismissed'), fn (): string => $decide($ben, 'confirmed'));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'fraud_decided'])->and(w25dx_lines())->toBe([['dismissed', 1]])
        ->and($this->pair->on(fn (): int => DB::table('audit_logs')->where('action', 'fraud_signal.decided')->where('subject_id', $line->id)->count()))->toBe(1);
})->with(RacePair::LEVELS);

it('writes no new line when the night finds again what somebody decides in the same instant', function (string $level): void {
    [$ann, $line] = $this->pair->committed(function (): array {
        AccessFixtures::boot();

        return [AccessFixtures::staff(['OPS'], 'Ann'), FraudSignal::factory()->create(['signal' => 'repeated_refunds', 'subject_type' => 'user', 'subject_id' => $this->user->id, 'amount' => 5])];
    });
    $answer = $this->pair->raceThenAgain($level, fn (): string => app(DecideFraudSignal::class)->handle($ann, $line->id, 'dismissed', 'I looked at each of them')->status, fn (): ?string => w25dx_raise());

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => null])->and(w25dx_lines())->toBe([['dismissed', 1]]);
})->with(RacePair::LEVELS);
