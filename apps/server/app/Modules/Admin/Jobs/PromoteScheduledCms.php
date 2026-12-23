<?php

declare(strict_types=1);

namespace App\Modules\Admin\Jobs;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Admin\Models\CmsEntry;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Folds a due schedule into the published pointer (plan-WP-09 decision 41), run every minute by the scheduler. The
 * reader already serves a due schedule from its minute, so this job is bookkeeping only and may be late or run twice:
 * each entry is folded by ONE conditional statement that changes nothing when the schedule was replaced, cleared
 * (publish now, unpublish) or folded since the job read it, so a newer human action always wins (review R21).
 * The audit row is written only for a fold that changed the row.
 */
final class PromoteScheduledCms implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> seconds between the tries (spec/01 section 7) */
    public array $backoff = [60, 300, 900];

    public function handle(Clock $clock, AuditLogger $audit): void
    {
        $now = $clock->now();
        $due = DB::table('cms_entries')
            ->whereNotNull('scheduled_version_id')
            ->where('scheduled_for', '<=', $now->format('Y-m-d H:i:s.uP'))
            ->orderBy('scheduled_for')
            ->orderBy('id')
            ->get(['id', 'scheduled_version_id']);

        foreach ($due as $row) {
            DB::transaction(function () use ($row, $now, $audit): void {
                if ($this->fold((string) $row->id, (string) $row->scheduled_version_id, $now) === 1) {
                    $entry = CmsEntry::query()->findOrFail((string) $row->id);
                    $audit->audit('cms.schedule_folded', $entry, ['scheduled_version_id' => (string) $row->scheduled_version_id], [
                        'published_version_id' => $entry->published_version_id, 'status' => $entry->status,
                    ]);
                }
            });
        }
    }

    /** The one conditional statement of the fold: 1 when it changed the row, 0 when the schedule was not the one seen. */
    public function fold(string $entryId, string $seenVersionId, CarbonInterface $now): int
    {
        return DB::update(
            <<<'SQL'
                UPDATE cms_entries
                   SET published_version_id = scheduled_version_id, published_at = scheduled_for, status = 'published',
                       scheduled_version_id = NULL, scheduled_for = NULL
                 WHERE id = ?::uuid AND scheduled_for <= ?::timestamptz AND scheduled_version_id = ?::uuid
                SQL,
            [$entryId, $now->format('Y-m-d H:i:s.uP'), $seenVersionId],
        );
    }
}
