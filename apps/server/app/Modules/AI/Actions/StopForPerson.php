<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions;

use App\Core\Time\Clock;
use App\Modules\Accounts\Actions\Consent\AiListeningStatus;
use App\Modules\AI\Jobs\DropAiTaskJob;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\TranscriptSegment;
use App\Modules\AI\Support\Drafts;
use App\Modules\AI\Support\MayListen;
use App\Modules\AI\Support\UsageDays;
use App\Modules\Calls\Actions\HoldConsultById;
use App\Modules\Calls\Support\ConsultFacts;
use Illuminate\Support\Facades\DB;

/**
 * "The AI may not listen to me" (plan-WP-20 decision 9, CR-07): in every consult of this person that is not closed, open tasks end, what
 * nobody has taken yet and the text of the talk are deleted at once, and the service is told to forget. Whoever comes second, this or an
 * answer that is just being stored, sees the other: both hold the consult first (R1, R2). Closed consults keep theirs.
 */
final class StopForPerson
{
    public function __construct(
        private readonly ConsultFacts $consults,
        private readonly AiListeningStatus $listening,
        private readonly HoldConsultById $hold,
        private readonly Drafts $drafts,
        private readonly UsageDays $days,
        private readonly Clock $clock,
    ) {}

    public function handle(string $personId): void
    {
        // They may have said yes again before this ran.
        if ($this->listening->allowed($personId)) {
            return;
        }
        foreach ($this->consults->openOf($personId) as $consultId) {
            DB::transaction(fn () => $this->consult($consultId), 3);
        }
    }

    private function consult(string $consultId): void
    {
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
        TranscriptSegment::query()->where('consult_id', $consultId)->delete();
    }
}
