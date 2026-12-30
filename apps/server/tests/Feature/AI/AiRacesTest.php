<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Accounts\Actions\Consent\SetAiListening;
use App\Modules\Accounts\Events\AiListeningChanged;
use App\Modules\AI\Actions\AskAi;
use App\Modules\AI\Actions\Brief\ThrowAwayOld;
use App\Modules\AI\Actions\RunTask;
use App\Modules\AI\Actions\StopForPerson;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Support\UsageDays;
use App\Modules\AI\Work\BriefWork;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\RacePair;
use Tests\Support\RosterFixtures;
use Tests\Support\VisitAiFixtures;

/*
 * What two do at once (plan-WP-20, "Races": R1, R2, R3, R4 and R7; R9 has no lock and stands in ConsentGateTest), with two connections
 * that commit, at READ COMMITTED and at REPEATABLE READ. The loser of a serialization error does its work once more.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    Event::fake([AiListeningChanged::class]);
    $this->pair = new RacePair;
    [$this->user, $this->personId, $this->bookingId, $this->consultId, $this->jobId, $this->otherDoctorId] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        $this->ai = VisitAiFixtures::service();
        [$user, $person] = BookingFixtures::patient();
        $booking = VisitAiFixtures::visit($user, $person->id, RosterFixtures::doctor([])->id);
        VisitAiFixtures::writes($booking);
        $consultId = VisitAiFixtures::consult($booking);
        $job = app(AskAi::class)->handle(AiKind::PreVisitBrief, BriefWork::SWITCH, $consultId);

        return [$user, $person->id, $booking->id, $consultId, $job?->id, RosterFixtures::doctor([], 'Kamrul Islam')->id];
    });
    app()->forgetScopedInstances();
    $this->step = fn (): bool => app(RunTask::class)->step($this->jobId);
    /** The service has the task and will answer at the next question. */
    $this->sent = function (): void {
        $this->ai->running = 1;
        $this->pair->on($this->step);
    };
    /** "The AI may not listen to me", as one deed: the event is faked. */
    $this->no = function (): string {
        app()->forgetScopedInstances();
        app(SetAiListening::class)->handle($this->user, $this->personId, false);
        app(StopForPerson::class)->handle($this->personId);

        return 'said';
    };
    $this->left = fn (): array => $this->pair->on(fn (): array => [
        'job' => AiJob::query()->findOrFail($this->jobId)->status,
        'words' => AiDraft::query()->where('consult_id', $this->consultId)->whereNotNull('content_enc')->count(),
        'lines' => DB::table('ai_draft_items')->whereIn('draft_id', AiDraft::query()->where('consult_id', $this->consultId)->select('id'))->count(),
    ]);
});

afterEach(function (): void {
    // First: a race that broke has left its transaction open.
    $this->pair->down();
    // It has no id the marker could find.
    $this->pair->committed(fn () => DB::table('ai_usage_days')->delete());
});

it('R1: an answer is stored and the patient says no: they wait, and take the words away', function (string $level): void {
    ($this->sent)();
    $answer = $this->pair->raceThenAgain($level, $this->step, $this->no);

    expect($answer)->toBe(['waited' => true, 'value' => 'said', 'error' => null])->and(($this->left)())->toBe(['job' => 'succeeded', 'words' => 0, 'lines' => 0]);
})->with(RacePair::LEVELS);

it('R2: the patient says no while the answer is on its way: the answer waits, and is not stored', function (string $level): void {
    ($this->sent)();
    $answer = $this->pair->raceThenAgain($level, $this->no, $this->step);

    expect($answer)->toBe(['waited' => true, 'value' => false, 'error' => null])->and(($this->left)())->toBe(['job' => 'switched_off', 'words' => 0, 'lines' => 0]);
})->with(RacePair::LEVELS);

it('the patient empties the form while the brief of it is stored: they wait, and take the words away', function (string $level): void {
    ($this->sent)();
    $empty = function (): string {
        app()->forgetScopedInstances();
        DB::table('intake_forms')->where('booking_id', $this->bookingId)->update(['answers_enc' => encrypt('[]', false)]);
        app(ThrowAwayOld::class)->handle($this->bookingId);

        return 'emptied';
    };
    $answer = $this->pair->raceThenAgain($level, $this->step, $empty);

    expect($answer)->toBe(['waited' => true, 'value' => 'emptied', 'error' => null])->and(($this->left)())->toBe(['job' => 'succeeded', 'words' => 0, 'lines' => 0]);
})->with(RacePair::LEVELS);

it('R3: two workers begin the same task: one sends it', function (string $level): void {
    $this->ai->running = 99;
    $answer = $this->pair->raceThenAgain($level, $this->step, $this->step);

    expect($answer)->toBe(['waited' => true, 'value' => true, 'error' => null])
        ->and($this->pair->on(fn (): array => AiJob::query()->findOrFail($this->jobId)->only(['status', 'runs'])))->toBe(['status' => 'running', 'runs' => 1]);
})->with(RacePair::LEVELS);

it('makes one task of two askings at the same moment', function (string $level): void {
    $this->pair->on(fn () => app(RunTask::class)->giveUp($this->jobId));
    $ask = fn (): ?string => app(AskAi::class)->handle(AiKind::PreVisitBrief, BriefWork::SWITCH, $this->consultId)?->id;
    $answer = $this->pair->raceThenAgain($level, $ask, $ask);
    $open = $this->pair->on(fn (): array => AiJob::query()->where('subject_id', $this->consultId)->where('status', 'queued')->pluck('id')->all());

    expect($answer['waited'])->toBeTrue()->and($open)->toHaveCount(1)->and($answer['error'] ?? $answer['value'])->toBe($open[0]);
})->with(RacePair::LEVELS);

it('R4: counts every answer of a day', function (string $level): void {
    $count = function (): int {
        $job = AiJob::query()->findOrFail($this->jobId);
        for ($i = 0; $i < 20; $i++) {
            app(UsageDays::class)->count($job, null, hasFailed: false);
        }

        return 20;
    };
    $answer = $this->pair->raceThenAgain($level, $count, $count);

    expect($answer)->toBe(['waited' => true, 'value' => 20, 'error' => null])->and($this->pair->on(fn (): int => (int) DB::table('ai_usage_days')->sum('jobs')))->toBe(40);
})->with(RacePair::LEVELS);

it('R7: the booking goes to another doctor while the brief is stored: nothing is kept for the first one', function (string $level, string $status, ?string $code, int $forTheSecond): void {
    ($this->sent)();
    $answer = $this->pair->raceThenAgain($level, fn () => VisitAiFixtures::goesTo($this->bookingId, $this->otherDoctorId), $this->step);
    $job = $this->pair->on(fn (): AiJob => AiJob::query()->findOrFail($this->jobId));

    expect($answer)->toBe(['waited' => true, 'value' => false, 'error' => null])->and([$job->status, $job->error])->toBe([$status, $code])
        ->and($this->pair->on(fn (): array => AiDraft::query()->where('consult_id', $this->consultId)->pluck('for_doctor_id')->all()))
        ->toBe(array_fill(0, $forTheSecond, $this->otherDoctorId));
})->with([
    // It sees the other doctor when it has waited, and asks anew.
    'READ COMMITTED' => ['READ COMMITTED', 'failed', 'input_changed', 0],
    // It begins again from the start, asks the other doctor's yes, and stores for them: in the words is nothing of a doctor.
    'REPEATABLE READ' => ['REPEATABLE READ', 'succeeded', null, 1],
]);
