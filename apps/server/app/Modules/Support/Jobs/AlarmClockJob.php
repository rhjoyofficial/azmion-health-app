<?php

declare(strict_types=1);

namespace App\Modules\Support\Jobs;

use App\Core\Notify\MessageAbout;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Support\Actions\Alarm\SeeAlarm;
use App\Modules\Support\Actions\Tasks\OpenSupportTask;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ContactMessage;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\OpenHours;
use App\Modules\Support\Support\StaffAlarm;
use App\Modules\Support\Support\StaffWho;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Every minute, for danger words (plan-WP-15 decision 34): the round that the brake held back, or the second one; a task for what
 * nobody has looked at after 15 minutes, due at once by day and when we open at night; a word to the admins when such a task, a
 * dangerous value or a care call is late. A care call is due at once, so that it stands first in the list, and late after the same 15 minutes.
 */
final class AlarmClockJob implements ShouldQueue
{
    use Queueable;

    public const string LATE = 'staff.task_late';

    private const int AT_ONCE = 200;

    private const int DUE_MINUTES = 15;

    /** Where a lost hour can cost a life. The other tasks stand red on the list. */
    private const array CANNOT_WAIT = [TaskKind::DangerMessage, TaskKind::CriticalAlert, TaskKind::CareCall];

    public int $timeout = 55;

    public function __construct()
    {
        $this->onQueue(QueueName::Critical);
    }

    public function handle(StaffAlarm $alarm, OpenSupportTask $tasks, OpenHours $hours, Notifier $notifier, Clock $clock): void
    {
        rescue(fn (): bool => $alarm->ring());
        $this->unseen($tasks, $hours, $clock);
        $this->late($notifier, $clock);
    }

    private function unseen(OpenSupportTask $tasks, OpenHours $hours, Clock $clock): void
    {
        $now = $clock->now();
        $due = $hours->isOpen($now) ? $now->addMinutes(self::DUE_MINUTES) : $hours->nextStart($now);
        foreach ([SupportThread::class, Complaint::class, ContactMessage::class] as $model) {
            $table = (new $model)->getTable();
            $type = SeeAlarm::type(new $model);
            $ids = $model::query()->whereNotNull('urgent_at')->whereNull('urgent_seen_at')->where('urgent_at', '<=', $now->subMinutes(StaffAlarm::AGAIN_AFTER_MINUTES))
                ->whereNotExists(fn ($task) => $task->selectRaw('1')->from('support_tasks')->whereColumn('source_id', "{$table}.id")
                    ->where('source_type', $type)->where('kind', TaskKind::DangerMessage->value)->whereIn('status', ['open', 'in_progress']))
                ->orderBy('urgent_at')->limit(self::AT_ONCE)->pluck('id');
            foreach ($ids as $id) {
                rescue(fn () => DB::transaction(function () use ($model, $type, $id, $tasks, $due): void {
                    // Case before task; whoever reads it at this moment comes first, and then there is nothing to open.
                    $case = $model::query()->whereKey($id)->whereNotNull('urgent_at')->whereNull('urgent_seen_at')->lockForUpdate()->first();
                    if ($case !== null) {
                        $tasks->for(TaskKind::DangerMessage, new MessageAbout($type, (string) $id), $case->getAttribute('person_id'), $due,
                            userId: $case->getAttribute('user_id') ?? $case->getAttribute('raised_by'), again: true);
                    }
                }, 3));
            }
        }
    }

    private function late(Notifier $notifier, Clock $clock): void
    {
        $now = $clock->now();
        $late = SupportTask::query()->whereIn('status', ['open', 'in_progress'])->where('due_at', '<', $now)->whereNull('late_told_at')
            ->where(fn (Builder $either) => $either->where('kind', '<>', TaskKind::CareCall->value)->orWhere('due_at', '<', $now->subMinutes(self::DUE_MINUTES)))
            ->whereIn('kind', array_map(fn (TaskKind $kind): string => $kind->value, self::CANNOT_WAIT))->orderBy('due_at')->limit(self::AT_ONCE)->pluck('id');
        $admins = $late->isEmpty() ? [] : StaffWho::hold('ADM');
        foreach ($late as $id) {
            rescue(fn () => DB::transaction(function () use ($id, $admins, $notifier, $clock): void {
                $task = SupportTask::query()->whereKey($id)->whereIn('status', ['open', 'in_progress'])->whereNull('late_told_at')->lockForUpdate()->first();
                if ($task === null) {
                    return;
                }
                $task->update(['late_told_at' => $clock->now()]);
                foreach ($admins as $admin) {
                    $notifier->notify($admin, self::LATE, [], new NotificationLink('support_task', $task->id));
                }
            }, 3));
        }
    }
}
