<?php

declare(strict_types=1);

use App\Core\Queues\QueueName;
use App\Modules\AI\Actions\AskAi;
use App\Modules\AI\Actions\RunTask;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Jobs\AiWatchman;
use App\Modules\AI\Jobs\RunAiJob;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\AiVendor;
use App\Modules\AI\Support\Breaker;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AiServiceFake;
use Tests\Support\SettingsFixtures;

uses(RefreshDatabase::class);

/*
 * One task from the asking to its end (plan-WP-20 decisions 3, 8 and 10), with the task that is about nobody: the try of the office.
 * What is asked of people stands in ConsentGateTest, what two do at once in AiRacesTest.
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::boot();
    $this->ai = AiServiceFake::boot();
    Queue::fake();
    $this->depth = DB::transactionLevel();
});

function aiRunAsk(string $capability = 'doctor.brief'): AiJob
{
    $vendor = AiVendor::query()->where('key', 'fake')->sole();

    return app(AskAi::class)->handle(AiKind::Evaluation, $capability, $vendor->id) ?? throw new LogicException('nothing was asked');
}

/** One step, as the worker does it. */
function aiRunStep(AiJob $job): bool
{
    return app(RunTask::class)->step($job->id);
}

/** @return array{0: string, 1: string|null, 2: int} state, code, how often it was sent */
function aiRunState(AiJob $job): array
{
    $job->refresh();

    return [$job->status, $job->error, $job->runs];
}

/** @return list<int> [jobs, failed, cost] of today */
function aiRunDay(string $capability = 'doctor.brief'): array
{
    $day = DB::table('ai_usage_days')->where('capability', $capability)->first();

    return $day === null ? [] : [$day->jobs, $day->failed, $day->cost_usd_micros];
}

it('writes the task, hands it to its own queue and sends nothing itself', function (): void {
    $job = aiRunAsk();

    expect(aiRunState($job))->toBe(['queued', null, 0])->and($job->wasRecentlyCreated)->toBeTrue()->and($this->ai->calls)->toBe([]);
    Queue::assertPushedOn(QueueName::Ai->value, RunAiJob::class, fn (RunAiJob $run): bool => $run->aiJobId === $job->id);
});

it('STORES THE ANSWER BEFORE THE DELETE GOES OUT: no row is held then, and the task is done in the database', function (): void {
    $job = aiRunAsk();

    expect(aiRunStep($job))->toBeFalse()
        ->and($this->ai->said())->toBe(['POST /v1/jobs', 'DELETE /v1/jobs'])
        ->and(array_column($this->ai->calls, 'row'))->toBe(['running', 'succeeded'])
        ->and(array_unique(array_column($this->ai->calls, 'depth')))->toBe([$this->depth])
        ->and(aiRunState($job))->toBe(['succeeded', null, 1])
        ->and([$job->model, $job->input_tokens, $job->output_tokens, $job->cost_usd_micros, $job->latency_ms])->toBe(['practice-1', 120, 30, 1500, 40])
        ->and(aiRunDay())->toBe([1, 0, 1500])->and($this->ai->tasks)->toBe([]);
});

it('A FAILED DELETE IS NO FAULT OF THE TASK: it stays done, counts once, and nothing is tried again', function (Closure $delete): void {
    $job = aiRunAsk();
    $this->ai->instead = [null, $delete];

    expect(aiRunStep($job))->toBeFalse()->and(aiRunState($job))->toBe(['succeeded', null, 1])->and(aiRunDay())->toBe([1, 0, 1500]);

    expect(aiRunStep($job))->toBeFalse()->and(count($this->ai->calls))->toBe(2)->and(app(Breaker::class)->isClosedFor('doctor.brief'))->toBeFalse();
})->with([
    'nobody there' => [fn () => throw new ConnectionException('gone')],
    'broken' => [fn (): PromiseInterface => Http::response('', 500)],
    'started anew in the meantime' => [fn (): PromiseInterface => Http::response(['error' => 'bad_signature'], 401)],
    'not signed' => [fn (): PromiseInterface => Http::response('', 204)],
]);

it('A 401 AFTER A RESTART IS A REASON TO SIGN ANEW, NEVER AN END: the task is sent again and done', function (): void {
    $job = aiRunAsk();
    $this->ai->running = 1;
    expect(aiRunStep($job))->toBeTrue();

    $this->ai->restart();
    foreach ([2, 2] as $seconds) {
        $this->clock->advance("{$seconds} seconds");
        expect(aiRunStep($job))->toBeTrue()->and(aiRunState($job))->toBe(['running', null, 1]);
    }
    $this->clock->advance('4 seconds');

    expect(aiRunStep($job))->toBeFalse()->and(aiRunState($job))->toBe(['succeeded', null, 2])
        ->and($this->ai->said())->toBe(['POST /v1/jobs', 'GET /v1/jobs', 'GET /v1/jobs', 'GET /v1/jobs', 'POST /v1/jobs', 'DELETE /v1/jobs']);
    $signatures = array_column($this->ai->calls, 'signature');
    expect(array_unique($signatures))->toBe($signatures)
        ->and($this->ai->calls[4]['body'])->toBe($this->ai->calls[0]['body'])
        ->and(aiRunDay())->toBe([1, 0, 1500]);
});

it('is as patient when the very first call meets the restart', function (): void {
    $this->ai->restart();
    $job = aiRunAsk();
    expect(aiRunStep($job))->toBeTrue()->and(aiRunState($job))->toBe(['running', null, 1]);
    $this->clock->advance('6 seconds');

    expect(aiRunStep($job))->toBeFalse()->and(aiRunState($job))->toBe(['succeeded', null, 2]);
});

it('goes back into the queue while the service works, longer each time, and no worker waits', function (): void {
    $job = aiRunAsk();
    $this->ai->running = 9;
    $pauses = [];
    foreach ([1, 2, 3, 4, 9] as $attempt) {
        $run = (new RunAiJob($job->id))->withFakeQueueInteractions();
        $run->job->attempts = $attempt;
        app()->call([$run, 'handle']);
        $pauses[] = $run->job->releaseDelay;
    }

    expect($pauses)->toBe([2, 4, 8, 15, 15])->and(aiRunState($job))->toBe(['running', null, 1]);
});

it('sends a task again when the service does not know it, three times at most', function (): void {
    $job = aiRunAsk();
    $this->ai->running = 99;
    aiRunStep($job);
    for ($i = 0; $i < 2; $i++) {
        $this->ai->tasks = [];
        expect(aiRunStep($job))->toBeTrue();
    }
    expect(aiRunState($job))->toBe(['running', null, 3]);
    $this->ai->tasks = [];

    expect(aiRunStep($job))->toBeFalse()->and(aiRunState($job))->toBe(['failed', 'sent_too_often', 3])->and(aiRunDay())->toBe([1, 1, 0]);
});

it('ends "unavailable" when the time of the answer is over, and lets the service forget it', function (): void {
    $job = aiRunAsk();
    $this->ai->silent = ['POST', 'GET'];
    expect(aiRunStep($job))->toBeTrue();
    $this->clock->advance('60 seconds');
    expect(aiRunStep($job))->toBeTrue();
    $this->clock->advance('1 second');

    expect(aiRunStep($job))->toBeFalse()->and(aiRunState($job))->toBe(['unavailable', 'no_answer', 1])->and($this->ai->deleted)->toBe([$job->id]);
});

it('keeps the code of a failure and what it cost', function (string $code, bool $isFault): void {
    AiServiceFake::setting('ai.breaker_failures', 1);
    $job = aiRunAsk();
    $this->ai->error = $code;

    expect(aiRunStep($job))->toBeFalse()->and(aiRunState($job))->toBe(['failed', $code, 1])
        ->and(aiRunDay())->toBe([1, 1, 1500])->and($this->ai->deleted)->toBe([$job->id])
        ->and(app(Breaker::class)->isClosedFor('doctor.brief'))->toBe($isFault);
})->with([['bad_sound', false], ['bad_answer', true], ['adapter_failed', true], ['timeout', true], ['not_offered', true]]);

it('keeps nothing of an answer that has another form', function (): void {
    $job = aiRunAsk();
    $this->ai->results['evaluation'] = ['text' => 'ok', 'advice' => 'take two'];

    expect(aiRunStep($job))->toBeFalse()->and(aiRunState($job))->toBe(['failed', 'bad_answer', 1])->and(aiRunDay())->toBe([1, 1, 1500]);
});

it('believes no answer that is not signed: it goes on asking', function (): void {
    $job = aiRunAsk();
    $this->ai->instead[] = fn (): PromiseInterface => Http::response(['id' => $job->id, 'status' => 'failed', 'error' => 'timeout', 'result' => null, 'usage' => null]);

    expect(aiRunStep($job))->toBeTrue()->and(aiRunState($job))->toBe(['running', null, 1])
        ->and(aiRunStep($job))->toBeFalse()->and(aiRunState($job))->toBe(['succeeded', null, 2]);
});

it('ends at a refusal and at a task that was deleted there', function (int $status, string $error, string $code): void {
    $job = aiRunAsk();
    $this->ai->instead[] = fn (Request $r): PromiseInterface => AiServiceFake::signed($r, $job->id, $status, ['error' => $error]);

    expect(aiRunStep($job))->toBeFalse()->and(aiRunState($job))->toBe(['failed', $code, 1]);
})->with([[422, 'bad_request', 'refused'], [413, 'too_big', 'refused'], [410, 'forgotten', 'forgotten']]);

it('asks anew when what it was made from has changed', function (): void {
    $job = aiRunAsk();
    $this->ai->running = 1;
    aiRunStep($job);
    // Another limit is another body.
    AiServiceFake::setting('ai.answer_seconds', ['write' => 90, 'hear' => 300]);

    expect(aiRunStep($job))->toBeFalse()->and(aiRunState($job))->toBe(['failed', 'input_changed', 1])->and($this->ai->deleted)->toBe([$job->id]);
    $new = AiJob::query()->where('status', 'queued')->sole();
    expect(aiRunStep($new))->toBeFalse()->and(aiRunState($new))->toBe(['succeeded', null, 1]);
});

it('does nothing to a task that has ended or does not exist', function (): void {
    $job = aiRunAsk();
    aiRunStep($job);
    $calls = count($this->ai->calls);

    expect(aiRunStep($job))->toBeFalse()->and(app(RunTask::class)->step('0198c0de-0000-7000-8000-000000000009'))->toBeFalse()->and(count($this->ai->calls))->toBe($calls);
});

it('gives the open task to whoever asks for the same thing', function (): void {
    $first = aiRunAsk();
    $second = aiRunAsk();

    expect($second->id)->toBe($first->id)->and($second->wasRecentlyCreated)->toBeFalse()->and(AiJob::query()->count())->toBe(1);
    Queue::assertPushedTimes(RunAiJob::class, 1);
});

it('marks a task whose job broke by itself, so something new can be asked', function (): void {
    $job = aiRunAsk();
    (new RunAiJob($job->id))->failed(new RuntimeException('a value of a patient'));

    expect(aiRunState($job))->toBe(['failed', 'broken', 0])->and(aiRunDay())->toBe([])->and(aiRunAsk()->id)->not->toBe($job->id);
});

it('stops after too many faults in one minute, lets one try after the pause, and goes on after an answer', function (): void {
    AiServiceFake::setting('ai.breaker_failures', 2);
    $this->ai->error = 'adapter_failed';
    foreach ([1, 2] as $i) {
        aiRunStep(aiRunAsk());
    }
    $calls = count($this->ai->calls);
    expect(aiRunState(aiRunAsk()))->toBe(['unavailable', 'stopped_after_faults', 0])->and(count($this->ai->calls))->toBe($calls)
        // Another capability goes on.
        ->and(aiRunState(aiRunAsk('doctor.drafts')))->toBe(['queued', null, 0]);
    AiJob::query()->where('status', 'queued')->update(['status' => 'failed', 'finished_at' => now()]);

    $this->clock->advance('61 seconds');
    $try = aiRunAsk();
    expect(aiRunState($try))->toBe(['queued', null, 0])->and(app(Breaker::class)->isClosedFor('doctor.brief'))->toBeTrue();
    aiRunStep($try);
    expect(aiRunState(aiRunAsk()))->toBe(['unavailable', 'stopped_after_faults', 0]);

    $this->clock->advance('61 seconds');
    $this->ai->error = null;
    aiRunStep(aiRunAsk());
    expect(app(Breaker::class)->isClosedFor('doctor.brief'))->toBeFalse()->and(aiRunState(aiRunAsk()))->toBe(['queued', null, 0]);
});

it('starts nothing when the money of the Dhaka day is spent, for each capability alone', function (): void {
    AiServiceFake::setting('ai.daily_budget_usd_micros', ['default' => 1500]);
    // 23:59 in Dhaka.
    $this->clock->set('2027-01-15 17:59:00');
    aiRunStep(aiRunAsk());

    $no = aiRunAsk();
    expect(aiRunState($no))->toBe(['unavailable', 'budget_reached', 0])
        // The same no is written down once, however often somebody asks.
        ->and(aiRunAsk()->id)->toBe($no->id);
    aiRunStep(aiRunAsk('doctor.drafts'));
    expect(aiRunDay('doctor.drafts'))->toBe([1, 0, 1500]);
    $this->clock->advance('1 minute');
    expect(aiRunState(aiRunAsk()))->toBe(['queued', null, 0]);
});

it('takes up tasks nobody touched for two minutes, and none while the queue is only slow', function (): void {
    $lost = aiRunAsk();
    $this->ai->running = 1;
    aiRunStep($lost);
    $this->clock->advance('119 seconds');
    app()->call([new AiWatchman, 'handle']);
    Queue::assertPushedTimes(RunAiJob::class, 1);

    $this->clock->advance('2 seconds');
    // Its job still waits in the queue.
    expect(Queue::size(QueueName::Ai->value))->toBe(1);
    app()->call([new AiWatchman, 'handle']);
    expect(AiJob::query()->sole()->updated_at->equalTo($this->clock->now()))->toBeFalse();

    Queue::fake();
    app()->call([new AiWatchman, 'handle']);
    app()->call([new AiWatchman, 'handle']);
    Queue::assertPushedTimes(RunAiJob::class, 1);
});
