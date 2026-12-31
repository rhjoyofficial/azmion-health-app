<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\AI\Jobs\EndOldAiWordsJob;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftDiff;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\TranscriptSegment;
use App\Modules\Calls\Contracts\RecordingBasis;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\DoctorPortal\Models\ConsultNote;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;

/* The end of old words (plan-WP-20 decision 23): the text of a call and the words of the drafts go after their year, held ones stay. */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->old = function (): AiDraft {
        $draft = AiDraft::factory()->forConsult()->create(['created_at' => $this->clock->now()->subYear()->subDay()]);
        AiDraftItem::factory()->create(['draft_id' => $draft->id]);
        AiDraftDiff::factory()->create(['draft_id' => $draft->id, 'diff_enc' => ['items' => [['before' => 'fever']]]]);
        TranscriptSegment::factory()->create(['created_at' => $draft->created_at, 'call_participant_id' => CallParticipant::factory()->create([
            'call_session_id' => CallSession::factory()->create(['consult_id' => $draft->consult_id])->id,
        ])->id]);

        return $draft;
    };
    $this->end = function (): EndOldAiWordsJob {
        $job = new EndOldAiWordsJob;
        app()->call([$job, 'handle']);

        return $job;
    };
});

/** @return array{string|null, int, int} the words of the draft, its lines, the lines of the talk */
function ended20_left(AiDraft $draft): array
{
    return [$draft->refresh()->content_enc, $draft->items()->count(), TranscriptSegment::query()->where('consult_id', $draft->consult_id)->count()];
}

it('ends the words after their year and not a day earlier; the note that was signed still opens', function (): void {
    $draft = ($this->old)();
    $young = AiDraft::factory()->forConsult()->create(['created_at' => $this->clock->now()->subYear()->addDay()]);
    AiDraftItem::factory()->create(['draft_id' => $young->id]);
    $note = ConsultNote::factory()->create(['consult_id' => $draft->consult_id, 'ai_draft_id' => $draft->id, 'subjective_enc' => 'Their own words']);
    $job = ($this->end)();

    expect(ended20_left($draft))->toBe([null, 0, 0])->and(ended20_left($young)[1])->toBe(1)
        ->and(AiDraftDiff::query()->sole()->diff_enc)->toBeNull()->and($job->drafts)->toBe(1)->and($job->lines)->toBe(1)
        ->and($note->refresh()->only(['ai_draft_id', 'subjective_enc']))->toBe(['ai_draft_id' => $draft->id, 'subjective_enc' => 'Their own words'])
        ->and(DB::table('deletion_logs')->where('rule_key', 'retention.transcripts.years')->pluck('method', 'data_type')->all())->toBe(['transcript_segments' => 'deleted', 'ai_drafts' => 'anonymised']);
    expect(($this->end)()->drafts)->toBe(0);
});

it('leaves what somebody still needs, and goes on with the next', function (string $why): void {
    $kept = ($this->old)();
    $gone = ($this->old)();
    if ($why === 'a legal hold') {
        LegalHold::factory()->onConsult((string) $kept->consult_id)->create();
    } else {
        $cases = Mockery::mock(RecordingBasis::class);
        $cases->shouldReceive('keeps')->andReturnUsing(static fn (string $consultId): bool => $consultId === $kept->consult_id);
        app()->instance(RecordingBasis::class, $cases);
    }
    ($this->end)();

    expect(ended20_left($kept)[0])->not->toBeNull()->and(array_slice(ended20_left($kept), 1))->toBe([1, 1])->and(ended20_left($gone))->toBe([null, 0, 0]);
})->with(['a legal hold', 'an open case']);

it('forgets old tasks nothing points at any more', function (): void {
    $days = app(SettingsService::class)->int('retention.ai_jobs.days');
    $task = fn (int $daysAgo): AiJob => AiJob::factory()->create(['status' => 'failed', 'error' => 'timeout', 'started_at' => null, 'finished_at' => $this->clock->now()->subDays($daysAgo), 'created_at' => $this->clock->now()->subDays($daysAgo)]);
    [$old, $young] = [$task($days + 1), $task($days - 1)];
    $used = AiDraft::factory()->forConsult()->create();
    DB::table('ai_jobs')->where('id', $used->ai_job_id)->update(['created_at' => $this->clock->now()->subDays($days + 5)]);
    ($this->end)();

    expect(AiJob::query()->whereKey([$old->id, $young->id, $used->ai_job_id])->pluck('id')->sort()->values()->all())->toBe(collect([$young->id, $used->ai_job_id])->sort()->values()->all());
});

it('ends a part in each run, and the next part in a job of its own', function (): void {
    $first = ($this->old)();
    $second = ($this->old)();
    Queue::fake();
    $job = new EndOldAiWordsJob;
    $job->consults = 1;
    app()->call([$job, 'handle']);

    expect(array_map(static fn (AiDraft $draft): bool => $draft->refresh()->content_enc === null, [$first, $second]))->toBe([true, false]);
    Queue::assertPushed(EndOldAiWordsJob::class, static fn (EndOldAiWordsJob $next): bool => $next->afterConsultId === $first->consult_id);
    app()->call([new EndOldAiWordsJob($first->consult_id), 'handle']);
    expect($second->refresh()->content_enc)->toBeNull();
    Queue::assertPushedTimes(EndOldAiWordsJob::class, 1);
});
