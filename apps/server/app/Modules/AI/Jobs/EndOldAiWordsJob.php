<?php

declare(strict_types=1);

namespace App\Modules\AI\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Accounts\Support\LegalHolds;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\TranscriptSegment;
use App\Modules\AI\Support\Drafts;
use App\Modules\Calls\Contracts\RecordingBasis;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every night (plan-WP-20 decision 23): the text of the calls and the words of the drafts after `retention.transcripts.years`, what doctors
 * changed of them with them, and the tasks after `retention.ai_jobs.days` that nothing points at. The rows of the drafts stay empty: notes
 * and prescriptions name them. A legal hold and an open case about the consult keep everything.
 *
 * Each consult goes in a small transaction of its own, asked again under the row of its person, which a new hold takes too. One run
 * takes one part and sends the next part as a job of its own: the queue gives a job that runs longer to a second worker. A run that
 * stops in the middle is finished by the next night.
 */
final class EndOldAiWordsJob implements ShouldQueue
{
    use Queueable;

    private const string RULE = 'retention.transcripts.years';

    /** Of old tasks in one night: this many times AT_ONCE; what is left goes the next night. */
    private const int PARTS_OF_TASKS = 10;

    private const int AT_ONCE = 5_000;

    public int $timeout = 80;

    /** How many consults one run takes. */
    public int $consults = 200;

    /** What the last handle() of this object did. */
    public int $lines = 0;

    public int $drafts = 0;

    public int $tasks = 0;

    /** @param  string|null  $afterConsultId  the last consult of the part before; null: the first part of this night */
    public function __construct(public readonly ?string $afterConsultId = null)
    {
        $this->onQueue(QueueName::Maintenance->value);
    }

    public function handle(SettingsService $settings, Clock $clock, LegalHolds $holds, RecordingBasis $cases, Drafts $drafts): void
    {
        $now = $clock->now();
        $years = $settings->int(self::RULE);
        $before = $now->subYears($years);
        $runId = strtolower((string) Str::uuid7($now));
        $due = $this->due($before);
        foreach ($due as $consultId => $personId) {
            try {
                DB::transaction(function () use ($consultId, $personId, $before, $holds, $cases, $drafts, $years, $runId, $now): void {
                    $this->end($consultId, $personId, $before, $holds, $cases, $drafts, ['rule_value' => (string) $years, 'job_run_id' => $runId, 'deleted_at' => $now->format('Y-m-d H:i:s.uP')]);
                }, 2);
            } catch (Throwable $failed) {
                // One that cannot be ended today does not hold up the others.
                report($failed);
            }
        }
        if (count($due) === $this->consults) {
            self::dispatch((string) array_key_last($due));
        } else {
            $this->endTasks($now->subDays($settings->int('retention.ai_jobs.days')));
        }

        Log::info('old words of the ai ended', ['run' => $runId, 'lines' => $this->lines, 'drafts' => $this->drafts, 'tasks' => $this->tasks]);
    }

    /** @return array<string, string> consult id => person id */
    private function due(CarbonImmutable $before): array
    {
        $words = DB::table('ai_drafts')->select('consult_id')->whereNotNull('content_enc')->where('created_at', '<', $before)
            ->union(DB::table('transcript_segments')->select('consult_id')->where('created_at', '<', $before));

        return DB::table('consults as c')->joinSub($words, 'w', 'w.consult_id', '=', 'c.id')->whereRaw('NOT '.LegalHolds::sql('c.person_id'))
            ->when($this->afterConsultId !== null, fn ($query) => $query->where('c.id', '>', $this->afterConsultId))->orderBy('c.id')->limit($this->consults)->pluck('c.person_id', 'c.id')->all();
    }

    /** @param  array<string, string>  $log */
    private function end(string $consultId, string $personId, CarbonImmutable $before, LegalHolds $holds, RecordingBasis $cases, Drafts $drafts, array $log): void
    {
        DB::table('persons')->where('id', $personId)->lockForUpdate()->first(['id']);
        $recordingId = DB::table('recordings')->where('consult_id', $consultId)->value('id');
        if ($holds->blocks($personId) || $cases->keeps($consultId, is_string($recordingId) ? $recordingId : $consultId)) {
            return;
        }
        $gone = 0;
        do {
            $some = TranscriptSegment::query()->whereIn('id', TranscriptSegment::query()->select('id')->where('consult_id', $consultId)->where('created_at', '<', $before)->limit(self::AT_ONCE))->delete();
            $gone += $some;
        } while ($some === self::AT_ONCE);
        $old = AiDraft::query()->where('consult_id', $consultId)->whereNotNull('content_enc')->where('created_at', '<', $before)->orderBy('id')->pluck('id')->all();
        $drafts->deleteWords($old);
        $row = ['person_id' => $personId, 'trigger' => 'retention', 'rule_key' => self::RULE, 'files_deleted' => 0, ...$log];
        // The lines of a talk are told as one: the consult they were said in.
        DB::table('deletion_logs')->insert([
            ...($gone === 0 ? [] : [['data_type' => 'transcript_segments', 'record_id' => $consultId, 'method' => 'deleted', ...$row]]),
            ...array_map(static fn (string $id): array => ['data_type' => 'ai_drafts', 'record_id' => $id, 'method' => 'anonymised', ...$row], $old),
        ]);
        $this->lines += $gone;
        $this->drafts += count($old);
    }

    /** Tasks hold no words. A draft names the task that wrote it, so those stay as long as the draft. */
    private function endTasks(CarbonImmutable $before): void
    {
        $part = 0;
        do {
            $some = DB::table('ai_jobs')->whereIn('id', DB::table('ai_jobs as j')->select('j.id')->where('j.created_at', '<', $before)->whereNotIn('j.status', ['queued', 'running'])
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('ai_drafts')->whereColumn('ai_drafts.ai_job_id', 'j.id'))
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('ai_live_prompts')->whereColumn('ai_live_prompts.ai_job_id', 'j.id'))
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('ai_chat_messages')->whereColumn('ai_chat_messages.ai_job_id', 'j.id'))
                ->limit(self::AT_ONCE))->delete();
            $this->tasks += $some;
        } while ($some === self::AT_ONCE && ++$part < self::PARTS_OF_TASKS);
    }
}
