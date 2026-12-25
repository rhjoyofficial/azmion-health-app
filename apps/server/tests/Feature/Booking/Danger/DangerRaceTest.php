<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Actions\Danger\CheckDangerSigns;
use App\Modules\Booking\Actions\Danger\LeaveEmergency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\RacePair;
use Tests\Support\RuleSetFixtures;

/*
 * The races of the danger check (plan-WP-12, "Races"): two connections that commit, at READ COMMITTED and at REPEATABLE READ.
 * A sign that was ticked before the booking is written stops it, whoever ticked it, and a list that was replaced in the same
 * instant never makes a clear check.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    [$this->user, $this->personId, $this->order, $this->version, $this->sign] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        $version = RuleSetFixtures::activeSet(RuleSetKind::DangerSigns);
        [$user, $person] = BookingFixtures::patient();
        $order = BookingFixtures::order($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));

        return [$user, $person->id, $order, $version, RuleSetFixtures::activeEntryId(RuleSetKind::DangerSigns)];
    });
    $this->clock->advance('1 minute');
});

afterEach(function (): void {
    $this->pair->down();
});

/** @param  list<string>  $signs */
function wp12a_a_judged(User $user, string $personId, string $version, array $signs): string
{
    $verdict = app(CheckDangerSigns::class)->handle($user, $personId, $version, $signs);

    return $verdict->isEmergency ? 'emergency' : 'clear';
}

/** @return list<string> the outcomes of all checks of this person, oldest first */
function wp12a_a_outcomes(): array
{
    return test()->pair->on(fn (): array => DB::table('danger_sign_checks')->where('person_id', test()->personId)->orderBy('created_at')->orderBy('id')->pluck('outcome')->all());
}

it('refuses the booking when a sign was ticked a moment before', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level,
        fn (): string => wp12a_a_judged($this->user, $this->personId, $this->version, [$this->sign]),
        fn (): string => app(BookConsult::class)->handle($this->user, $this->personId, $this->order)->id);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'danger_check_due'])
        ->and($this->pair->on(fn (): int => DB::table('bookings')->where('person_id', $this->personId)->count()))->toBe(0);
})->with(RacePair::LEVELS);

it('keeps the sign that was ticked while the booking was written: the next booking is refused', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level,
        fn (): string => app(BookConsult::class)->handle($this->user, $this->personId, $this->order)->id,
        fn (): string => wp12a_a_judged($this->user, $this->personId, $this->version, [$this->sign]));

    expect($answer)->toBe(['waited' => true, 'value' => 'emergency', 'error' => null])
        ->and(wp12a_a_outcomes())->toBe(['clear', 'emergency_shown']);
})->with(RacePair::LEVELS);

it('makes one row of two presses at the same moment', function (string $level): void {
    $tick = fn (): string => wp12a_a_judged($this->user, $this->personId, $this->version, [$this->sign]);
    $answer = $this->pair->raceThenAgain($level, $tick, $tick);

    expect($answer)->toBe(['waited' => true, 'value' => 'emergency', 'error' => null])
        ->and(wp12a_a_outcomes())->toBe(['clear', 'emergency_shown']);
})->with(RacePair::LEVELS);

it('makes no clear check on a list that was replaced a moment before', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level,
        fn (): string => RuleSetFixtures::activeSet(RuleSetKind::DangerSigns),
        fn (): string => wp12a_a_judged($this->user, $this->personId, $this->version, []));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'danger_list_changed'])
        ->and(wp12a_a_outcomes())->toBe(['clear']);
})->with(RacePair::LEVELS);

it('takes a ticked sign for an emergency also when its list is replaced in the same instant', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level,
        fn (): string => RuleSetFixtures::activeSet(RuleSetKind::DangerSigns),
        fn (): string => wp12a_a_judged($this->user, $this->personId, $this->version, [$this->sign]));

    expect($answer['value'])->toBe('emergency')->and($answer['error'])->toBeNull()
        ->and(wp12a_a_outcomes())->toBe(['clear', 'emergency_shown']);
})->with(RacePair::LEVELS);

it('writes "left" once when the button is pressed twice', function (string $level): void {
    $checkId = $this->pair->committed(fn (): string => (string) app(CheckDangerSigns::class)->handle($this->user, $this->personId, $this->version, [$this->sign])->checkId);
    $leave = function () use ($checkId): string {
        app(LeaveEmergency::class)->handle($this->user, $this->personId, $checkId);

        return 'home';
    };
    $answer = $this->pair->raceThenAgain($level, $leave, $leave);

    expect($answer)->toBe(['waited' => true, 'value' => 'home', 'error' => null])
        ->and($this->pair->on(fn (): int => DB::table('audit_logs')->where('action', 'danger_check.left')->where('subject_id', $checkId)->count()))->toBe(1);
})->with(RacePair::LEVELS);
