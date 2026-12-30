<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Chat;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Actions\Alarm\SeeAlarm;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\OwnSide;
use App\Modules\Support\Support\SupportProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** The end of a conversation: by one of ours, or by itself when nobody goes on after our answer. A danger word nobody has seen keeps it open. */
final class CloseThread
{
    public function __construct(private readonly Clock $clock, private readonly AuditLogger $audit, private readonly OwnSide $sides) {}

    /** @throws SupportProblem */
    public function handle(User $staff, string $threadId): void
    {
        $this->sides->refuseThread($staff, $threadId);
        DB::transaction(function () use ($threadId): void {
            $thread = SupportThread::query()->whereKey($threadId)->lockForUpdate()->firstOrFail();
            if ($thread->status === 'closed') {
                return;
            }
            if ($thread->kind === 'call_back') {
                throw new SupportProblem('call_first');
            }
            $this->close($thread);
        }, 3);
    }

    /** @return bool false: somebody wrote meanwhile, or a danger word waits to be seen */
    public function quiet(string $threadId, CarbonImmutable $before): bool
    {
        return DB::transaction(function () use ($threadId, $before): bool {
            $thread = SupportThread::query()->whereKey($threadId)->where('status', 'waiting_user')->where('last_message_at', '<=', $before)
                ->where('kind', 'chat')->lockForUpdate()->first();
            if ($thread === null || SeeAlarm::stateOf($thread) !== null) {
                return false;
            }
            $this->close($thread);

            return true;
        }, 3);
    }

    /**
     * Inside the transaction, with the row locked. Every way to the end goes through here, so here it is asked.
     *
     * @throws SupportProblem see_first
     */
    public function close(SupportThread $thread): void
    {
        if (SeeAlarm::stateOf($thread) !== null) {
            throw new SupportProblem('see_first');
        }
        $thread->update(['status' => 'closed', 'closed_at' => $this->clock->now()]);
        $this->audit->audit('support.thread_closed', $thread);
    }
}
