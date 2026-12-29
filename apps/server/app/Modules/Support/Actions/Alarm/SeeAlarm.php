<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Alarm;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ContactMessage;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Models\SupportThread;
use Illuminate\Support\Facades\DB;

/**
 * "I have read the danger word" (plan-WP-15 decisions 22 and 34): the alarm stops for this hit, and the task that the clock opened for
 * it ends. A new hit begins again. The caller has asked whether this person of ours may read the case.
 */
final class SeeAlarm
{
    public function __construct(private readonly Clock $clock, private readonly AuditLogger $audit) {}

    public function handle(User $staff, SupportThread|Complaint|ContactMessage $case): void
    {
        DB::transaction(function () use ($staff, $case): void {
            $row = $case->newQuery()->whereKey($case->getKey())->lockForUpdate()->firstOrFail();
            $this->mark($staff, $row);
        }, 3);
    }

    /** Inside the transaction of the caller, with the case locked. */
    public function mark(User $staff, SupportThread|Complaint|ContactMessage $case): void
    {
        if ($case->urgent_at === null || $case->urgent_seen_at !== null) {
            return;
        }
        $now = $this->clock->now();
        $case->update(['urgent_seen_at' => $now, 'urgent_seen_by' => $staff->id]);
        $this->audit->audit('support.alarm_seen', $case);
        $tasks = SupportTask::query()->where('kind', TaskKind::DangerMessage->value)->where('source_type', self::type($case))->where('source_id', $case->getKey())
            ->whereIn('status', ['open', 'in_progress'])->lockForUpdate()->get();
        foreach ($tasks as $task) {
            $task->update(['status' => 'done', 'done_at' => $now, 'done_by' => $staff->id, 'outcome_note_enc' => Words::get('support_office.seen_in_case')]);
        }
    }

    /** The word a task and a notice use for it. */
    public static function type(SupportThread|Complaint|ContactMessage $case): string
    {
        return match (true) {
            $case instanceof SupportThread => 'support_thread',
            $case instanceof Complaint => 'complaint',
            $case instanceof ContactMessage => 'contact_message',
        };
    }
}
