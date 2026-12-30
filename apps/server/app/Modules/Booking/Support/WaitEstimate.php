<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Settings\SettingsService;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Models\QueueEntry;
use Illuminate\Support\Facades\DB;

/**
 * "About N minutes" (plan-WP-12 decision 35): the people before me and I, times the typical minutes of a consult, shared by the doctors
 * who are there. Typical is the middle one of the last 50 consults of this queue; the setting speaks until there are 50.
 */
final class WaitEstimate
{
    private const int LAST = 50;

    public function __construct(private readonly SettingsService $settings) {}

    /** @param  int  $doctors  at least one: without a doctor there is no wait to tell */
    public function minutes(int $ahead, int $doctors): int
    {
        return (int) ceil(($ahead + 1) * $this->typicalMinutes() / max(1, $doctors));
    }

    /** How many stand before somebody who joins now with this priority. */
    public function aheadOfNew(int $priority): int
    {
        return QueueEntry::query()->whereIn('status', QueueStatus::IN_LINE)->where('priority', '>=', $priority)->count();
    }

    /** How many stand before this patient of the line. */
    public function aheadOf(QueueEntry $entry): int
    {
        $at = PatientLine::text($entry->entered_at);

        return QueueEntry::query()->whereIn('status', QueueStatus::IN_LINE)
            ->whereRaw('(priority > ? OR (priority = ? AND (entered_at, id) < (?::timestamptz, ?::uuid)))', [$entry->priority, $entry->priority, $at, $entry->id])->count();
    }

    private function typicalMinutes(): float
    {
        $row = DB::selectOne(<<<'SQL'
            SELECT count(*) AS n, percentile_cont(0.5) WITHIN GROUP (ORDER BY seconds) AS middle
              FROM (SELECT extract(epoch FROM ended_at - assigned_at)::float8 AS seconds FROM queue_entries
                     WHERE status = 'done' ORDER BY ended_at DESC LIMIT ?::int) last
            SQL, [self::LAST]);

        // A line of practice consults that ended at once would promise no wait at all.
        return $row !== null && (int) $row->n >= self::LAST ? max(1.0, (float) $row->middle / 60) : (float) $this->settings->int('queue.instant.typical_minutes');
    }
}
