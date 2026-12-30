<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Tasks;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Support\OwnSide;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Support\Facades\DB;

/** "I do this one" on the work list. Of two at the same moment one has it, and the other is told (race N9); the list shows who. */
final class TakeTask
{
    public function __construct(private readonly AuditLogger $audit, private readonly OwnSide $sides) {}

    /** @throws SupportProblem */
    public function handle(User $staff, string $taskId): void
    {
        $isAlone = $this->sides->isCalledAlone($staff, $taskId);
        DB::transaction(function () use ($staff, $taskId, $isAlone): void {
            $task = SupportTask::query()->whereKey($taskId)->lockForUpdate()->firstOrFail();
            if ($task->assigned_to === $staff->id && $task->status === 'in_progress') {
                return;
            }
            if ($task->status !== 'open') {
                throw new SupportProblem($task->status === 'in_progress' ? 'task_taken' : 'task_ended');
            }
            $task->update(['status' => 'in_progress', 'assigned_to' => $staff->id]);
            $this->audit->audit('support.task_taken', $task, after: ['assigned_to' => $staff->id]);
            if ($isAlone) {
                $this->sides->calledAlone($task);
            }
        }, 3);
    }
}
