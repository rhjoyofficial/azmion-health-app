<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Chat;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\OwnSide;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Support\Facades\DB;

/** "I do this one", also when a colleague had it: who is on the way home gives nothing back by hand. */
final class TakeThread
{
    public function __construct(private readonly AuditLogger $audit, private readonly OwnSide $sides) {}

    /** @throws SupportProblem */
    public function handle(User $staff, string $threadId): void
    {
        $this->sides->refuseThread($staff, $threadId);
        DB::transaction(function () use ($staff, $threadId): void {
            $thread = SupportThread::query()->whereKey($threadId)->lockForUpdate()->firstOrFail();
            if ($thread->status === 'closed') {
                throw new SupportProblem('thread_closed');
            }
            if ($thread->assigned_to !== $staff->id) {
                $before = $thread->assigned_to;
                $thread->update(['assigned_to' => $staff->id]);
                $this->audit->audit('support.thread_taken', $thread, ['assigned_to' => $before], ['assigned_to' => $staff->id]);
            }
        }, 3);
    }
}
