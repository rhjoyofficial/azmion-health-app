<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Actions\Fees\SetFee;
use App\Modules\Payments\Actions\Fees\WithdrawFutureFee;
use App\Modules\Payments\Contracts\FeeLookup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CalendarFixtures;
use Tests\Support\FeeFixtures;
use Tests\Support\RacePair;

/*
 * The races of consultation fees (plan-WP-11, Proof, numbers 14, 15 and 39): two connections that commit, at READ COMMITTED
 * and at REPEATABLE READ, ordered by what the database says and never by a pause (RacePair). Whatever happens, the rows of one
 * key are one chain: no gap, no overlap, one open row.
 */

const FEEC_RACE_DAY = '2027-02-01';

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    // Who may, and with which step-up, is the business of FeeTest; the children have no session.
    app()->instance(StepUpGate::class, new class implements StepUpGate
    {
        public function isFresh(): bool
        {
            return true;
        }
    });
    $this->pair = new RacePair;
    [$this->admin, $this->doctor, $this->speciality] = $this->pair->committed(function (): array {
        $admin = (string) DB::table('users')->insertGetId(['account_kind' => 'staff', 'email' => 'fee-race-'.bin2hex(random_bytes(6)).'@example.test']);
        $doctor = CalendarFixtures::doctor(priced: false);

        return [User::query()->findOrFail($admin), $doctor, CalendarFixtures::primary($doctor)];
    });
});

afterEach(function (): void {
    $this->pair->down();
});

function feec_race_set(object $test, int $taka, ?string $doctorId = null, ?string $startsOn = null): string
{
    return app(SetFee::class)->handle($test->admin, $test->speciality, 'scheduled', 'video', $doctorId, $taka, $startsOn, 'Race')->id;
}

function feec_race_chain(object $test, ?string $doctorId = null): array
{
    return $test->pair->on(fn (): array => FeeFixtures::chain($test->speciality, $doctorId));
}

it('race 14: of two prices for one key at one instant one is live and the other is refused', function (string $level, bool $own, bool $before): void {
    $doctorId = $own ? $this->doctor : null;
    if ($before) {
        $this->pair->committed(fn () => FeeFixtures::price($this->speciality, 500, $doctorId));
    }
    $answer = $this->pair->raceThenAgain($level,
        fn (): string => feec_race_set($this, 700, $doctorId),
        fn (): string => feec_race_set($this, 800, $doctorId),
    );
    $chain = feec_race_chain($this, $doctorId);

    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBe('fee_just_changed')
        ->and(array_column($chain, 0))->toBe($before ? [500, 700] : [700])
        ->and(FeeFixtures::isUnbroken($chain))->toBeTrue();

    // The typo fix, a moment later.
    $this->clock->advance('1 minute');
    $this->pair->committed(fn (): string => feec_race_set($this, 800, $doctorId));
    $chain = feec_race_chain($this, $doctorId);
    expect(array_column($chain, 0))->toBe($before ? [500, 700, 800] : [700, 800])
        ->and(FeeFixtures::isUnbroken($chain))->toBeTrue();
})->with(RacePair::LEVELS)->with(['the speciality' => [false], 'one doctor' => [true]])->with(['first price' => [false], 'a price before it' => [true]]);

it('race 15: a booking made while the price changes keeps the price it was shown', function (string $level): void {
    $old = $this->pair->committed(fn (): string => FeeFixtures::price($this->speciality, 500)->id);
    $quote = fn (): ?int => app(FeeLookup::class)->for($this->doctor, $this->speciality, 'scheduled', 'video', $this->clock->now())?->feeTaka;
    $answer = $this->pair->race($level,
        fn (): string => feec_race_set($this, 700),
        // WP-12's booking: it reads the quote and writes the number down.
        fn (): string => (string) Booking::factory()->instant()->create(['fee_taka' => $quote()])->id,
    );
    $row = $this->pair->on(fn (): object => DB::table('fee_schedules')->where('id', $old)->first());

    expect($answer['waited'])->toBeFalse()
        ->and($answer['error'])->toBeNull()
        ->and((int) $this->pair->on(fn (): mixed => DB::table('bookings')->where('id', $answer['value'])->value('fee_taka')))->toBe(500)
        ->and([(int) $row->fee_taka, $row->valid_to !== null])->toBe([500, true])
        ->and($this->pair->on($quote))->toBe(700);
})->with(RacePair::LEVELS);

it('race 39: a price is set while the waiting one is being withdrawn: one chain, and the new price stands', function (string $level, bool $own, bool $before): void {
    $doctorId = $own ? $this->doctor : null;
    $future = $this->pair->committed(function () use ($doctorId, $before): string {
        if ($before) {
            FeeFixtures::price($this->speciality, 500, $doctorId);
        }

        return feec_race_set($this, 700, $doctorId, FEEC_RACE_DAY);
    });
    $answer = $this->pair->raceThenAgain($level,
        fn () => app(WithdrawFutureFee::class)->handle($this->admin, $future, 'Race'),
        fn (): string => feec_race_set($this, 800, $doctorId),
    );
    $chain = feec_race_chain($this, $doctorId);

    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBeNull()
        ->and(array_column($chain, 0))->toBe($before ? [500, 800] : [800])
        ->and(FeeFixtures::isUnbroken($chain))->toBeTrue();
})->with(RacePair::LEVELS)->with(['the speciality' => [false], 'one doctor' => [true]])->with(['nothing before it' => [false], 'a price before it' => [true]]);

it('race 39: the other way round the new price is refused and the withdrawal goes through', function (string $level): void {
    $future = $this->pair->committed(function (): string {
        FeeFixtures::price($this->speciality, 500, $this->doctor);

        return feec_race_set($this, 700, $this->doctor, FEEC_RACE_DAY);
    });
    $refused = null;
    $answer = $this->pair->raceThenAgain($level,
        function () use (&$refused): void {
            $refused = RacePair::outcome(fn (): mixed => DB::transaction(fn (): string => feec_race_set($this, 800, $this->doctor)))['error'];
        },
        fn () => app(WithdrawFutureFee::class)->handle($this->admin, $future, 'Race'),
    );

    expect($refused)->toBe('future_fee_exists')
        ->and($answer['error'])->toBeNull()
        ->and(feec_race_chain($this, $this->doctor))->toBe([[500, '2026-01-01 00:00:00.000000', null]]);
})->with(RacePair::LEVELS);

it('race 39: of two withdrawals of one price one happens and the other says so', function (string $level, bool $own): void {
    $doctorId = $own ? $this->doctor : null;
    $future = $this->pair->committed(function () use ($doctorId): string {
        FeeFixtures::price($this->speciality, 500, $doctorId);

        return feec_race_set($this, 700, $doctorId, FEEC_RACE_DAY);
    });
    $withdraw = fn () => app(WithdrawFutureFee::class)->handle($this->admin, $future, 'Race');
    $answer = $this->pair->race($level, $withdraw, $withdraw);

    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBe($level === 'READ COMMITTED' ? 'fee_just_changed' : RacePair::SERIALIZATION)
        ->and(feec_race_chain($this, $doctorId))->toBe([[500, '2026-01-01 00:00:00.000000', null]])
        ->and($this->pair->on(fn (): int => DB::table('audit_logs')->where('action', 'fee_schedule.future_withdrawn')->where('subject_id', $future)->count()))->toBe(1);
})->with(RacePair::LEVELS)->with(['the speciality' => [false], 'one doctor' => [true]]);
