<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Tasks;

use App\Core\Audit\AuditLogger;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Models\User;
use App\Modules\Support\Actions\Chat\CloseThread;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\OwnSide;
use App\Modules\Support\Support\StaffWho;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Support\Facades\DB;

/**
 * What became of a task (plan-WP-15 decision 23): done, or nobody was reached. Both need a word about what happened. "Not reached" is
 * tried again after 30 minutes; after the third time it ends as `unreachable` and the admins are told. The words of every try stay.
 *
 * A call-back takes its conversation with it, so the person can ask for the next one. Conversation before task (lock order 20, 21).
 */
final class FinishTask
{
    public const string UNREACHABLE = 'staff.task_unreachable';

    private const int TRIES = 3;

    private const int NEXT_TRY_MINUTES = 30;

    public function __construct(
        private readonly CloseThread $threads,
        private readonly Notifier $notifier,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
        private readonly OwnSide $sides,
    ) {}

    /** @throws SupportProblem */
    public function handle(User $staff, string $taskId, bool $isReached, string $note): void
    {
        $isAlone = $this->sides->isCalledAlone($staff, $taskId);
        DB::transaction(function () use ($staff, $taskId, $isReached, $note, $isAlone): void {
            $source = SupportTask::query()->findOrFail($taskId, ['id', 'kind', 'source_type', 'source_id']);
            if ($source->kind === TaskKind::DangerMessage->value) {
                throw new SupportProblem('see_the_message');
            }
            $thread = $source->kind === TaskKind::CallBack->value && $source->source_type === 'support_thread'
                ? SupportThread::query()->whereKey($source->source_id)->lockForUpdate()->first() : null;
            $task = SupportTask::query()->whereKey($taskId)->lockForUpdate()->firstOrFail();
            if (! in_array($task->status, ['open', 'in_progress'], true)) {
                throw new SupportProblem('task_ended');
            }

            $now = $this->clock->now();
            $tries = $task->tries + ($isReached ? 0 : 1);
            $ends = $isReached || $tries >= self::TRIES;
            if ($ends && $thread !== null && $thread->status !== 'closed') {
                // It refuses while a danger word waits to be seen; then nothing of the task is written either.
                $this->threads->close($thread);
            }
            $task->update([
                'tries' => $tries,
                'outcome_note_enc' => ltrim($task->outcome_note_enc."\n".DateFormat::dateTime($now).': '.$note),
                ...($ends
                    ? ['status' => $isReached ? 'done' : 'unreachable', 'done_at' => $now, 'done_by' => $staff->id, 'assigned_to' => $task->assigned_to ?? $staff->id]
                    : ['status' => 'open', 'due_at' => $now->addMinutes(self::NEXT_TRY_MINUTES), 'assigned_to' => null]),
            ]);
            $this->audit->audit('support.task_outcome', $task, after: ['status' => $task->status, 'tries' => $tries]);
            if ($isAlone) {
                $this->sides->calledAlone($task);
            }

            if ($ends && ! $isReached) {
                foreach (StaffWho::hold('ADM') as $admin) {
                    $this->notifier->notify($admin, self::UNREACHABLE, [], new NotificationLink('support_task', $task->id), once: self::UNREACHABLE.":{$task->id}:{$now->getTimestamp()}:{$admin->id}");
                }
            }
        }, 3);
    }
}
