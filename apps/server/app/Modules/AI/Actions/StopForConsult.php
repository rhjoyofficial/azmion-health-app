<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions;

use App\Core\Time\Clock;
use App\Modules\AI\Jobs\DropAiTaskJob;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Support\Drafts;
use App\Modules\AI\Support\MayListen;
use App\Modules\AI\Support\TalkText;
use App\Modules\AI\Support\UsageDays;
use App\Modules\Calls\Actions\HoldConsultById;
use Illuminate\Support\Facades\DB;

/**
 * Nobody may listen to this consult any more: open tasks end, what nobody has taken yet and the text of the talk are deleted at once, and
 * the service is told to forget. Whoever comes second, this or an answer that is just being stored, sees the other: both hold the consult
 * first (R1, R2).
 */
final class StopForConsult
{
    public function __construct(
        private readonly HoldConsultById $hold,
        private readonly Drafts $drafts,
        private readonly TalkText $text,
        private readonly UsageDays $days,
        private readonly Clock $clock,
    ) {}

    public function handle(string $consultId): void
    {
        DB::transaction(function () use ($consultId): void {
            $this->hold->handle($consultId);
            $now = $this->clock->now();
            foreach (AiJob::query()->where('consult_id', $consultId)->whereIn('status', ['queued', 'running'])->orderBy('id')->lockForUpdate()->get() as $job) {
                $job->update(['status' => 'switched_off', 'error' => MayListen::PERSON_SAID_NO, 'finished_at' => $now]);
                if ($job->runs > 0) {
                    $this->days->count($job, null, hasFailed: true);
                    DropAiTaskJob::dispatch($job->id)->afterCommit();
                }
            }
            $this->drafts->throwAway($consultId);
            $this->text->forget($consultId);
        }, 3);
    }
}
