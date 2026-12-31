<?php

declare(strict_types=1);

use App\Modules\AI\Actions\Helper\EndTalk;
use App\Modules\AI\Actions\Helper\OpenTalk;
use App\Modules\AI\Actions\Helper\SendHelperMessage;
use App\Modules\AI\Actions\RunTask;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Models\AiJob;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\HelperScene;
use Tests\Support\RacePair;

/* What two do at once in a talk (plan-WP-21, "Races and lock order"), with two connections that commit. The talk is always taken first. */

beforeEach(function (): void {
    $this->pair = new RacePair;
    $this->scene = $this->pair->committed(fn (): HelperScene => HelperScene::forARace());
    $this->open = fn (): string => tap(app(OpenTalk::class), fn () => app()->forgetScopedInstances())->handle($this->scene->user, $this->scene->person->id)->id;
    $this->say = function (string $talkId, string $text, ?string $key = null): bool {
        app()->forgetScopedInstances();

        return app(SendHelperMessage::class)->handle($this->scene->user, $talkId, $key ?? (string) Str::uuid7(), $text)->isDanger;
    };
    $this->kinds = fn (): array => $this->pair->on(fn (): array => AiChatMessage::query()->orderBy('sent_at')->get()
        ->map(fn (AiChatMessage $line): string => $line->role === 'user' ? 'question' : ($line->source_type ?? (string) $line->triage_class))->all());
});

afterEach(function (): void {
    $this->pair->down();
    $this->pair->committed(fn () => DB::table('ai_usage_days')->delete());
});

it('keeps one line when a press comes twice at the same moment', function (string $level): void {
    $talkId = $this->pair->committed($this->open);
    $key = (string) Str::uuid7();
    $answer = $this->pair->raceThenAgain($level, fn () => ($this->say)($talkId, HelperScene::ASKED, $key), fn () => ($this->say)($talkId, HelperScene::ASKED, $key));

    expect($answer)->toBe(['waited' => true, 'value' => false, 'error' => null])->and(($this->kinds)())->toBe(['question']);
})->with(RacePair::LEVELS);

it('opens one talk for two windows', function (string $level): void {
    $first = null;
    $answer = $this->pair->raceThenAgain($level, function () use (&$first): void {
        $first = ($this->open)();
    }, $this->open);

    expect([$answer['waited'], $answer['error']])->toBe([true, null])->and($answer['value'])->toBe($first)
        ->and($this->pair->on(fn (): int => AiChatSession::query()->count()))->toBe(1);
})->with(RacePair::LEVELS);

it('throws an ordinary answer away that comes while a danger is written', function (string $level): void {
    $talkId = $this->pair->committed($this->open);
    $this->pair->committed(fn () => ($this->say)($talkId, HelperScene::ASKED));
    $jobId = $this->pair->on(fn (): string => AiJob::query()->sole()->id);
    $this->scene->ai->results['triage'] = ['level' => 'beyond_normal'];
    $answer = $this->pair->raceThenAgain($level, fn () => ($this->say)($talkId, HelperScene::DANGER), fn (): bool => app(RunTask::class)->step($jobId));

    expect($answer['waited'])->toBeTrue()->and(($this->kinds)())->toBe(['question', 'question', 'danger']);
})->with(['READ COMMITTED']);

it('puts the warning below an answer that was a moment faster, and nothing after it', function (string $level): void {
    $talkId = $this->pair->committed($this->open);
    $this->pair->committed(fn () => ($this->say)($talkId, HelperScene::ASKED));
    $jobId = $this->pair->on(fn (): string => AiJob::query()->sole()->id);
    $this->scene->ai->results['triage'] = ['level' => 'beyond_normal'];
    $answer = $this->pair->raceThenAgain($level, fn (): bool => app(RunTask::class)->step($jobId), fn () => ($this->say)($talkId, HelperScene::DANGER));

    expect($answer)->toBe(['waited' => true, 'value' => true, 'error' => null])->and(($this->kinds)())->toBe(['question', 'beyond_normal', 'question', 'danger']);
})->with(RacePair::LEVELS);

it('puts a line that meets the end of the talk into the next one', function (string $level): void {
    $talkId = $this->pair->committed($this->open);
    $answer = $this->pair->raceThenAgain($level, function () use ($talkId): void {
        app()->forgetScopedInstances();
        app(EndTalk::class)->handle($this->scene->user, $talkId);
    }, fn () => ($this->say)($talkId, HelperScene::DANGER));

    expect($answer)->toBe(['waited' => true, 'value' => true, 'error' => null])
        ->and($this->pair->on(fn (): array => [AiChatSession::query()->count(), AiChatMessage::query()->where('session_id', $talkId)->count(), AiChatMessage::query()->count()]))->toBe([2, 0, 2]);
})->with(RacePair::LEVELS);

it('leaves no task behind when the talk ends while a line is written', function (string $level): void {
    $talkId = $this->pair->committed($this->open);
    $answer = $this->pair->raceThenAgain($level, fn () => ($this->say)($talkId, HelperScene::ASKED), function () use ($talkId): void {
        app()->forgetScopedInstances();
        app(EndTalk::class)->handle($this->scene->user, $talkId);
    });

    expect([$answer['waited'], $answer['error']])->toBe([true, null])
        ->and($this->pair->on(fn (): array => [AiChatSession::query()->whereNull('closed_at')->count(), AiJob::query()->whereIn('status', ['queued', 'running'])->count()]))->toBe([0, 0]);
})->with(RacePair::LEVELS);

it('takes the talk before the task when an answer is stored, as whoever writes a danger does, so that the two never wait for each other', function (): void {
    $talkId = $this->pair->committed($this->open);
    $this->pair->committed(fn () => ($this->say)($talkId, HelperScene::ASKED));
    $taken = $this->pair->on(function (): array {
        $taken = [];
        Event::listen(TransactionBeginning::class, function () use (&$taken): void {
            $taken[] = [];
        });
        DB::listen(function (QueryExecuted $query) use (&$taken): void {
            $what = match (true) {
                str_starts_with($query->sql, 'update "ai_chat_sessions"') => 'talk',
                str_contains($query->sql, 'from "ai_jobs"') && str_ends_with($query->sql, 'for update') => 'task',
                default => null,
            };
            if ($what !== null && $taken !== []) {
                $taken[array_key_last($taken)][] = $what;
            }
        });
        app(RunTask::class)->step(AiJob::query()->sole()->id);

        return array_values(array_filter($taken, static fn (array $one): bool => in_array('talk', $one, true) && in_array('task', $one, true)));
    });

    expect($taken)->not->toBe([])->and(array_unique(array_column($taken, 0)))->toBe(['talk']);
});
