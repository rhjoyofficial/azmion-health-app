<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Actions\Review\ChangeDoctorPhone;
use App\Modules\Doctors\Actions\Review\ResetDoctorSecondStep;
use App\Modules\Doctors\Enums\RecoveryStep;
use App\Modules\Doctors\Support\RecoveryPairRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewRaces;

/*
 * Race 31 of plan-WP-11: the number of a doctor and the reset of the PIN at the same instant, from two admins and from one, in
 * both orders, on two connections that commit (ReviewRaces). Never two actions that each look like the only one.
 */

beforeEach(function (): void {
    $marker = (string) Str::uuid7();
    usleep(2_000);
    TestClock::install('2027-01-15 06:00:00');
    $this->races = ReviewRaces::open($marker);
    FactorsFixtures::allowSettings();
    [$this->one, $this->two, $this->doctor] = ReviewRaces::committed(function (): array {
        ReviewFixtures::templates('security.doctor_recovery_paired', 'security.second_step_reset', 'security.phone_changed');

        return [AccessFixtures::staff(['ADM'], 'Admin One'), AccessFixtures::staff(['ADM'], 'Admin Two'),
            ReviewFixtures::doctor(values: ['id' => ReviewRaces::id()])->id];
    });
    // What both pages showed before anybody clicked.
    $this->versions = ReviewRaces::onFirst(fn (): array => [
        RecoveryStep::Phone->value => RecoveryPairRule::version($this->doctor, RecoveryStep::Phone),
        RecoveryStep::SecondStep->value => RecoveryPairRule::version($this->doctor, RecoveryStep::SecondStep),
    ]);
});

afterEach(fn () => $this->races->close());

/** One of the two Actions, as the page of before the race sends it. True: it was the paired case. */
function wp11r3_raceDo(RecoveryStep $step, User $by, string $doctorId, array $versions, string $phone = RecoveryFixtures::NEW): bool
{
    auth()->setUser($by);

    return $step === RecoveryStep::Phone
        ? app(ChangeDoctorPhone::class)->handle($by, $doctorId, $phone, 'race', $versions[$step->value])
        : app(ResetDoctorSecondStep::class)->handle($by, $doctorId, 'race', $versions[$step->value]);
}

/** @return array{string|null, string|null, int, int, int} who changed the number, who reset, both audit rows, the rows that name another one */
function wp11r3_raceState(string $doctorId): array
{
    $row = DB::table('doctors')->where('id', $doctorId)->sole();
    $audits = DB::table('audit_logs')->where('subject_id', $doctorId);

    return [$row->phone_changed_by, $row->second_step_reset_by, (clone $audits)->where('action', 'doctor.phone_changed')->count(),
        (clone $audits)->where('action', 'doctor.second_step_reset')->count(), (clone $audits)->whereRaw("after ->> 'paired_audit_id' IS NOT NULL")->count()];
}

$orders = [
    'the number first' => ['phone_changed', 'second_step_reset'],
    'the PIN first' => ['second_step_reset', 'phone_changed'],
];

it('race 31: two admins: both happen one after the other and the later one is the pair', function (string $level, string $first, string $second): void {
    [$first, $second] = [RecoveryStep::from($first), RecoveryStep::from($second)];
    $answer = ReviewRaces::run($level,
        fn () => wp11r3_raceDo($first, $this->one, $this->doctor, $this->versions),
        fn () => wp11r3_raceDo($second, $this->two, $this->doctor, $this->versions),
        fn (): array => wp11r3_raceState($this->doctor));
    $ends = $first === RecoveryStep::Phone ? [$this->one->id, $this->two->id, 1, 1, 1] : [$this->two->id, $this->one->id, 1, 1, 1];

    expect($answer)->toBe(['waited' => true, 'value' => true, 'error' => null])
        ->and(ReviewRaces::onFirst(fn (): array => wp11r3_raceState($this->doctor)))->toBe($ends)
        ->and(ReviewRaces::onFirst(fn (): int => DB::table('notifications')->whereIn('user_id', [$this->one->id, $this->two->id])
            ->where('template_key', 'security.doctor_recovery_paired')->count()))->toBe(2);
})->with(ReviewRaces::LEVELS)->with($orders);

it('race 31: one admin in two sessions: exactly one of the two happens', function (string $level, string $first, string $second): void {
    [$first, $second] = [RecoveryStep::from($first), RecoveryStep::from($second)];
    $answer = ReviewRaces::run($level,
        fn () => wp11r3_raceDo($first, $this->one, $this->doctor, $this->versions),
        fn () => wp11r3_raceDo($second, $this->one, $this->doctor, $this->versions),
        fn (): array => wp11r3_raceState($this->doctor));

    expect([$answer['waited'], $answer['error']])->toBe([true, 'second_admin_required'])
        ->and(ReviewRaces::onFirst(fn (): array => wp11r3_raceState($this->doctor)))
        ->toBe($first === RecoveryStep::Phone ? [$this->one->id, null, 1, 0, 0] : [null, $this->one->id, 0, 1, 0]);
})->with(ReviewRaces::LEVELS)->with($orders);

it('the same step twice at once, by a double click or by two admins, happens once', function (string $level, string $step, bool $sameAdmin): void {
    $step = RecoveryStep::from($step);
    $answer = ReviewRaces::run($level,
        fn () => wp11r3_raceDo($step, $this->one, $this->doctor, $this->versions),
        fn () => wp11r3_raceDo($step, $sameAdmin ? $this->one : $this->two, $this->doctor, $this->versions, '+8801833333333'),
        fn (): array => wp11r3_raceState($this->doctor));

    expect([$answer['waited'], $answer['error']])->toBe([true, StaleWrite::CODE])
        ->and(ReviewRaces::onFirst(fn (): array => wp11r3_raceState($this->doctor)))
        ->toBe($step === RecoveryStep::Phone ? [$this->one->id, null, 1, 0, 0] : [null, $this->one->id, 0, 1, 0]);
})->with(ReviewRaces::LEVELS)->with(['phone_changed', 'second_step_reset'])->with(['one admin' => [true], 'two admins' => [false]]);

it('one number for two doctors at once goes to one of them', function (string $level): void {
    $other = ReviewRaces::committed(fn (): string => ReviewFixtures::doctor(values: ['id' => ReviewRaces::id()])->id);
    $versions = ReviewRaces::onFirst(fn (): array => [RecoveryStep::Phone->value => RecoveryPairRule::version($other, RecoveryStep::Phone)]);
    $answer = ReviewRaces::run($level,
        fn () => wp11r3_raceDo(RecoveryStep::Phone, $this->one, $this->doctor, $this->versions),
        fn () => wp11r3_raceDo(RecoveryStep::Phone, $this->two, $other, $versions),
        fn (): array => wp11r3_raceState($other));

    expect([$answer['waited'], $answer['error']])->toBe([true, 'phone_in_use'])
        ->and(ReviewRaces::onFirst(fn (): array => wp11r3_raceState($other)))->toBe([null, null, 0, 0, 0]);
})->with(ReviewRaces::LEVELS);
