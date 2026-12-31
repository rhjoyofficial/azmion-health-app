<?php

declare(strict_types=1);

namespace App\Modules\AI\Support\Helper;

use App\Core\Time\Clock;
use App\Modules\AI\Jobs\DropAiTaskJob;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Support\UsageDays;
use Illuminate\Database\Eloquent\Builder;

/** The questions of a talk that still wait for the AI. */
final readonly class TalkTasks
{
    /** `ai_jobs.subject_type`: the line of the person. */
    public const string SUBJECT = 'ai_chat_message';

    private const string TALK_IS_OVER = 'talk_is_over';

    public function __construct(private UsageDays $days, private Clock $clock) {}

    /** A danger has come, or the talk is closed: nobody wants the answers any more. The talk is held by the caller. */
    public function stop(AiChatSession $talk): void
    {
        foreach ($this->open($talk)->orderBy('id')->lockForUpdate()->get() as $job) {
            $job->update(['status' => 'switched_off', 'error' => self::TALK_IS_OVER, 'finished_at' => $this->clock->now()]);
            if ($job->runs > 0) {
                $this->days->count($job, null, hasFailed: true);
                DropAiTaskJob::dispatch($job->id)->afterCommit();
            }
        }
    }

    public function areOpen(AiChatSession $talk): bool
    {
        return $this->open($talk)->exists();
    }

    /** @return Builder<AiJob> */
    private function open(AiChatSession $talk): Builder
    {
        return AiJob::query()->where('subject_type', self::SUBJECT)->whereIn('status', ['queued', 'running'])
            ->whereIn('subject_id', AiChatMessage::query()->where('session_id', $talk->id)->where('role', 'user')->select('id'));
    }
}
