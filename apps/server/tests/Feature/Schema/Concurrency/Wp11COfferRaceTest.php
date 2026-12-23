<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Payments\Actions\Fees\AnswerFeeOffer;
use App\Modules\Payments\Actions\Fees\ProposeFee;
use App\Modules\Payments\Actions\Fees\SetFee;
use App\Modules\Payments\Actions\Fees\WithdrawFeeOffer;
use App\Modules\Payments\Actions\Fees\WithdrawFutureFee;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CalendarFixtures;
use Tests\Support\FeeFixtures;
use Tests\Support\RacePair;

/*
 * The races of the fee offers (plan-WP-11, Proof, numbers 19 and 38, and 39 for a price that came from an offer): two
 * connections that commit, at READ COMMITTED and at REPEATABLE READ, ordered by what the database says (RacePair).
 */

const FEEC_OFFER_RACE_DAY = '2027-02-01';

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    app()->instance(StepUpGate::class, new class implements StepUpGate
    {
        public function isFresh(): bool
        {
            return true;
        }
    });
    $this->pair = new RacePair;
    [$this->admin, $this->second, $this->doctor, $this->login, $this->speciality] = $this->pair->committed(function (): array {
        $staff = fn (): User => User::query()->findOrFail(DB::table('users')->insertGetId(['account_kind' => 'staff', 'email' => 'offer-race-'.bin2hex(random_bytes(6)).'@example.test']));
        $doctor = CalendarFixtures::doctor(priced: false);

        return [$staff(), $staff(), $doctor, User::query()->findOrFail(DB::table('doctors')->where('id', $doctor)->value('user_id')), CalendarFixtures::primary($doctor)];
    });
});

afterEach(function (): void {
    $this->pair->down();
});

/** One answer to the doctor's open offer, by name. */
function feec_race_answer(object $test, string $how, string $offerId, int $setTaka = 900): void
{
    match ($how) {
        'accept' => app(AnswerFeeOffer::class)->byAdmin($test->admin, $offerId, 'accept', 'Race'),
        'accept by another admin' => app(AnswerFeeOffer::class)->byAdmin($test->second, $offerId, 'accept', 'Race'),
        'counter' => app(AnswerFeeOffer::class)->byAdmin($test->second, $offerId, 'counter', 'Race', 700, FEEC_OFFER_RACE_DAY),
        'decline' => app(AnswerFeeOffer::class)->byAdmin($test->second, $offerId, 'decline', 'Race'),
        'withdraw' => app(WithdrawFeeOffer::class)->byDoctor($test->login, $offerId),
        'set a price' => app(SetFee::class)->handle($test->admin, $test->speciality, 'scheduled', 'video', $test->doctor, $setTaka, null, 'Race'),
    };
}

function feec_race_offer(object $test): string
{
    return $test->pair->committed(fn (): string => app(ProposeFee::class)->byDoctor($test->login, 'video', 800, null)->id);
}

function feec_race_audits(object $test, string $action): int
{
    return $test->pair->on(fn (): int => DB::table('audit_logs')->where('action', $action)
        ->whereRaw("(subject_id = ?::uuid OR after::jsonb->>'doctor_id' = ?)", [$test->offer, $test->doctor])->count());
}

function feec_race_state(object $test, string $offerId): object
{
    return $test->pair->on(fn (): object => DB::table('doctor_fee_offers')->where('id', $offerId)->first());
}

it('race 19: of two answers to one offer exactly one stands', function (string $level, string $first, string $second): void {
    $this->offer = feec_race_offer($this);
    $answer = $this->pair->raceThenAgain($level,
        fn () => feec_race_answer($this, $first, $this->offer),
        fn () => feec_race_answer($this, $second, $this->offer),
    );
    $prices = $this->pair->on(fn (): array => FeeFixtures::chain($this->speciality, $this->doctor));

    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBe('offer_already_answered')
        ->and(feec_race_state($this, $this->offer)->status)->toBe(['accept' => 'accepted', 'counter' => 'countered', 'withdraw' => 'withdrawn', 'decline' => 'declined'][$first])
        ->and(count($prices))->toBe($first === 'accept' ? 1 : 0)
        ->and(feec_race_audits($this, 'fee_offer.accepted'))->toBe($first === 'accept' ? 1 : 0)
        ->and($this->pair->on(fn (): int => DB::table('doctor_fee_offers')->where('doctor_id', $this->doctor)->count()))->toBe($first === 'counter' ? 2 : 1);
})->with(RacePair::LEVELS)->with([
    'accept, then counter' => ['accept', 'counter'],
    'counter, then accept' => ['counter', 'accept'],
    'accept, then withdraw' => ['accept', 'withdraw'],
    'withdraw, then accept' => ['withdraw', 'accept'],
    'accept twice' => ['accept', 'accept by another admin'],
    'decline, then accept' => ['decline', 'accept'],
]);

it('race 38: a price set by hand against the yes to the doctor\'s offer, at one instant: one stands, the other leaves nothing', function (string $level, string $first, string $second): void {
    $this->pair->committed(fn () => FeeFixtures::price($this->speciality, 500, $this->doctor));
    $this->offer = feec_race_offer($this);
    $answer = $this->pair->raceThenAgain($level,
        fn () => feec_race_answer($this, $first, $this->offer),
        fn () => feec_race_answer($this, $second, $this->offer),
    );
    $chain = $this->pair->on(fn (): array => FeeFixtures::chain($this->speciality, $this->doctor));

    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBe('fee_just_changed')
        ->and(array_column($chain, 0))->toBe([500, $first === 'accept' ? 800 : 900])
        ->and(FeeFixtures::isUnbroken($chain))->toBeTrue()
        ->and(feec_race_state($this, $this->offer)->status)->toBe($first === 'accept' ? 'accepted' : 'open')
        ->and(feec_race_audits($this, 'fee_offer.accepted'))->toBe($first === 'accept' ? 1 : 0)
        ->and(feec_race_audits($this, 'fee_schedule.set'))->toBe(1);
})->with(RacePair::LEVELS)->with(['the price first' => ['set a price', 'accept'], 'the yes first' => ['accept', 'set a price']]);

it('race 38, a moment apart: both stand, one after the other, without a gap', function (string $level, string $first, string $second): void {
    $this->pair->committed(fn () => FeeFixtures::price($this->speciality, 500, $this->doctor));
    $this->offer = feec_race_offer($this);
    $answer = $this->pair->raceThenAgain($level,
        fn () => feec_race_answer($this, $first, $this->offer),
        function () use ($second): void {
            $this->clock->set('2027-01-15 06:00:01');
            feec_race_answer($this, $second, $this->offer);
        },
    );
    $chain = $this->pair->on(fn (): array => FeeFixtures::chain($this->speciality, $this->doctor));

    expect([$answer['waited'], $answer['error']])->toBe([true, null])
        ->and(array_column($chain, 0))->toBe($first === 'accept' ? [500, 800, 900] : [500, 900, 800])
        ->and(FeeFixtures::isUnbroken($chain))->toBeTrue()
        ->and(feec_race_state($this, $this->offer)->status)->toBe('accepted');
})->with(RacePair::LEVELS)->with(['the price first' => ['set a price', 'accept'], 'the yes first' => ['accept', 'set a price']]);

it('race 39: the agreed price is withdrawn while another one is set: the offer says withdrawn exactly when its price is gone', function (string $level, bool $withdrawFirst): void {
    $this->pair->committed(fn () => FeeFixtures::price($this->speciality, 500, $this->doctor));
    $this->offer = $this->pair->committed(fn (): string => app(ProposeFee::class)->byAdmin($this->admin, $this->doctor, 'video', 800, FEEC_OFFER_RACE_DAY, null, 'Race')->id);
    $this->pair->committed(fn () => app(AnswerFeeOffer::class)->byDoctor($this->login, $this->offer, 'accept'));
    $feeId = (string) feec_race_state($this, $this->offer)->fee_schedule_id;
    $withdraw = fn () => app(WithdrawFutureFee::class)->handle($this->second, $feeId, 'Race');
    $set = fn () => feec_race_answer($this, 'set a price', $this->offer);

    $refused = null;
    $answer = $withdrawFirst
        ? $this->pair->raceThenAgain($level, $withdraw, $set)
        : $this->pair->raceThenAgain($level, function () use ($set, &$refused): void {
            $refused = RacePair::outcome(fn (): mixed => DB::transaction($set))['error'];
        }, $withdraw);
    $chain = $this->pair->on(fn (): array => FeeFixtures::chain($this->speciality, $this->doctor));
    $state = feec_race_state($this, $this->offer);

    expect($answer['error'])->toBeNull()
        ->and($refused)->toBe($withdrawFirst ? null : 'future_fee_exists')
        ->and(array_column($chain, 0))->toBe($withdrawFirst ? [500, 900] : [500])
        ->and(FeeFixtures::isUnbroken($chain))->toBeTrue()
        ->and([$state->status, $state->fee_schedule_id, $state->fee_withdrawn_at !== null])->toBe(['accepted', null, true])
        ->and($this->pair->on(fn (): bool => DB::table('fee_schedules')->where('id', $feeId)->exists()))->toBeFalse();
})->with(RacePair::LEVELS)->with(['the withdrawal first' => [true], 'the price first' => [false]]);
