<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\AI\Actions\Drafts\StartDrafts;
use App\Modules\AI\Actions\RunTask;
use App\Modules\AI\Actions\StopForConsult;
use App\Modules\AI\Actions\Transcript\HearPiece;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\TranscriptSegment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\RacePair;
use Tests\Support\RosterFixtures;
use Tests\Support\TalkFixtures;
use Tests\Support\VisitAiFixtures;

/* Two at the same moment, on two connections (plan-WP-20, "Races"). Everybody who writes or deletes the text of a call holds the consult first. */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    [$this->talk, $this->jobs] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        $this->ai = VisitAiFixtures::service();
        $this->ai->results['transcribe_track'] = fn (array $task): array => ['segments' => $task['inputs']['piece'] === 0
            ? [TalkFixtures::heard('Twice said', 296_000, 299_000)] : [TalkFixtures::heard('Twice said', 1000, 4000), TalkFixtures::heard('Only here', 6000)]];
        [$user, $person] = BookingFixtures::patient();
        $talk = TalkFixtures::on(VisitAiFixtures::visit($user, $person->id, RosterFixtures::doctor([])->id));
        $jobs = array_map(fn (int $no): ?string => app(HearPiece::class)->handle($talk->sealed('patient', $no)->id)?->id, [1, 2]);

        return [$talk, $jobs];
    });
    app()->forgetScopedInstances();
    $this->step = fn (int $no): Closure => fn (): bool => app(RunTask::class)->step($this->jobs[$no - 1]);
    // The service has both and answers at the next question.
    foreach ([1, 2] as $no) {
        $this->ai->running = 1;
        $this->pair->on(($this->step)($no));
    }
});

afterEach(function (): void {
    $this->pair->on(fn () => ApplyFixtures::forgetObjects());
    $this->pair->down();
    $this->pair->committed(fn () => DB::table('ai_usage_days')->delete());
});

it('two pieces that share a sentence are stored at once: it stands there once', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level, ($this->step)(1), ($this->step)(2));

    expect($answer)->toBe(['waited' => true, 'value' => false, 'error' => null])
        ->and($this->pair->on(fn (): array => $this->talk->lines()))->toBe(['patient 296000 Twice said', 'patient 301000 Only here']);
})->with(RacePair::LEVELS);

it('the consent is taken back while a piece is stored: they wait, and take the words away', function (string $level): void {
    $back = function (): string {
        DB::table('call_sessions')->where('id', $this->talk->session->id)->update(['ended_at' => now(), 'end_reason' => 'consent_withdrawn']);
        app(StopForConsult::class)->handle($this->talk->consultId);

        return 'back';
    };
    $answer = $this->pair->raceThenAgain($level, ($this->step)(1), $back);

    expect($answer)->toBe(['waited' => true, 'value' => 'back', 'error' => null])
        ->and($this->pair->on(fn (): int => TranscriptSegment::query()->where('consult_id', $this->talk->consultId)->count()))->toBe(0)
        ->and($this->pair->on(fn (): string => AiJob::query()->findOrFail($this->jobs[1])->status))->toBe('switched_off');
})->with(RacePair::LEVELS);

it('R5: the last two pieces are stored and both look whether all are heard: the drafts are asked for once', function (string $level): void {
    foreach ([1, 2] as $no) {
        $this->pair->on(($this->step)($no));
    }
    $this->pair->committed(fn () => $this->talk->over());
    $start = function (): string {
        app()->forgetScopedInstances();
        app(StartDrafts::class)->handle($this->talk->consultId);

        return 'looked';
    };
    $answer = $this->pair->raceThenAgain($level, $start, $start);

    expect($answer)->toBe(['waited' => true, 'value' => 'looked', 'error' => null])
        ->and($this->pair->on(fn (): array => AiJob::query()->where('consult_id', $this->talk->consultId)->where('kind', '<>', 'transcribe_track')->orderBy('kind')->pluck('kind')->all()))
        ->toBe(['care_plan_draft', 'rx_draft', 'soap_draft']);
})->with(RacePair::LEVELS);
