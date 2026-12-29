<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Chat;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\SupportProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** The end of a conversation: by one of ours, or by itself when nobody goes on after our answer. A danger word nobody has seen keeps it open. */
final class CloseThread
{
    public function __construct(private readonly Clock $clock, private readonly AuditLogger $audit) {}

    /** @throws SupportProblem */
    public function handle(string $threadId): void
    {
        DB::transaction(function () use ($threadId): void {
            $thread = SupportThread::query()->whereKey($threadId)->lockForUpdate()->firstOrFail();
            if ($thread->status === 'closed') {
                return;
            }
            if ($thread->urgent_at !== null && $thread->urgent_seen_at === null) {
                throw new SupportProblem('see_first');
            }
            if ($thread->kind === 'call_back') {
                throw new SupportProblem('call_first');
            }
            $this->close($thread);
        }, 3);
    }

    /** @return bool false: somebody wrote meanwhile */
    public function quiet(string $threadId, CarbonImmutable $before): bool
    {
        return DB::transaction(function () use ($threadId, $before): bool {
            $thread = SupportThread::query()->whereKey($threadId)->where('status', 'waiting_user')->where('last_message_at', '<=', $before)
                ->where('kind', 'chat')->lockForUpdate()->first();
            if ($thread === null) {
                return false;
            }
            $this->close($thread);

            return true;
        }, 3);
    }

    /** Inside the transaction, with the row locked. */
    public function close(SupportThread $thread): void
    {
        $thread->update(['status' => 'closed', 'closed_at' => $this->clock->now()]);
        $this->audit->audit('support.thread_closed', $thread);
    }
}
