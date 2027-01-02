<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Tasks;

use App\Core\Audit\AuditLogger;
use App\Core\Notify\MessageAbout;
use App\Core\Time\Clock;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Models\SupportTask;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Puts something on the one work list of the office (plan-WP-15 decision 23):
 *
 *   $tasks->for(TaskKind::CareCall, new MessageAbout('intervention', $id), $personId, $due)
 *
 * The same source told twice is one task, also when two tell it at one moment (UNIQUE of kind and source). A task that has ended is
 * opened again only when the caller says that the thing has come back ($again: a new danger word in an old chat).
 *
 * It is written in the transaction of the caller. Never call it while a row of `message_logs` is locked (lock order 21 before 25).
 */
final class OpenSupportTask
{
    public function __construct(private readonly Clock $clock, private readonly AuditLogger $audit) {}

    /**
     * @param  string|null  $personId  whom it is about; null for a doctor, staff or partner ($userId) and for the contact page
     * @return string the id of the task, the old one when it stood already
     */
    public function for(
        TaskKind $kind,
        MessageAbout $source,
        ?string $personId,
        CarbonImmutable $due,
        ?string $userId = null,
        ?string $bookingId = null,
        ?string $consultId = null,
        bool $again = false,
    ): string {
        if ($personId === null && $userId === null && $source->type !== 'contact_message') {
            throw new InvalidArgumentException('a task names a person, a login or a message of the contact page');
        }

        return DB::transaction(function () use ($kind, $source, $personId, $due, $userId, $bookingId, $consultId, $again): string {
            $now = $this->clock->now();
            $same = ['kind' => $kind->value, 'source_type' => $source->type, 'source_id' => $source->id];
            // Through the model for the exact times; its id is the default of the column.
            $row = new SupportTask($same + [
                'person_id' => $personId, 'user_id' => $userId, 'booking_id' => $bookingId, 'consult_id' => $consultId,
                'status' => 'open', 'due_at' => $due, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $isNew = SupportTask::query()->insertOrIgnore($row->getAttributes()) === 1;
            $task = SupportTask::query()->where($same)->lockForUpdate()->firstOrFail();
            $comesBack = ! $isNew && $again && in_array($task->status, ['done', 'unreachable'], true);
            if ($comesBack) {
                $task->update(['status' => 'open', 'due_at' => $due, 'tries' => 0, 'assigned_to' => null, 'done_at' => null, 'done_by' => null, 'late_told_at' => null]);
            }
            if ($isNew || $comesBack) {
                $this->audit->audit('support.task_opened', $task, after: ['kind' => $kind->value]);
            }

            return $task->id;
        }, 2);
    }
}
