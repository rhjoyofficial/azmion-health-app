<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Jobs;

use App\Core\Database\Casts\PgArray;
use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Takes away the times nobody needs any more (plan-WP-11 decision 37, 02:30 in Dhaka): free and blocked slots that ended
 * more than `slots.keep_past_days` ago, withdrawn ones as soon as they are over, and then the closed blocks of the weekly
 * plan of the same age that no slot points at. A slot a booking row points at stays, whatever the state of that booking.
 *
 * In batches, each a transaction of its own, walking on by (end, id): a batch the foreign key of a booking refuses is
 * rolled back, logged and left behind, and is never tried again in the same night. Safe to run twice.
 */
final class PruneSlotsJob implements ShouldQueue
{
    use Queueable;

    public const int BATCH = 5000;

    public int $tries = 1;

    public function __construct(public readonly int $batch = self::BATCH)
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(Clock $clock, SettingsService $settings): void
    {
        $now = $clock->now();
        $old = $now->subDays($settings->int('slots.keep_past_days'));

        $counts = [
            'free' => $this->slots("status IN ('open','blocked')", $old->format('Y-m-d H:i:s.uP')),
            'withdrawn' => $this->slots("status = 'void'", $now->format('Y-m-d H:i:s.uP')),
            'blocks' => $this->blocks(DhakaTime::date($old)),
        ];

        Log::info('doctors.prune_slots', $counts);
    }

    /** @param  literal-string  $which */
    private function slots(string $which, string $endedBefore): int
    {
        $free = "{$which} AND ends_at < ?::timestamptz AND NOT EXISTS (SELECT 1 FROM bookings b WHERE b.slot_id = slots.id)";
        $total = 0;
        $after = ['-infinity', '00000000-0000-0000-0000-000000000000'];
        do {
            $rows = DB::select("SELECT id, ends_at::text AS ends_at FROM slots WHERE {$free} AND (ends_at, id) > (?::timestamptz, ?::uuid)
                ORDER BY ends_at, id LIMIT ?", [$endedBefore, ...$after, $this->batch]);
            if ($rows === []) {
                break;
            }
            $last = $rows[count($rows) - 1];
            $after = [$last->ends_at, $last->id];
            try {
                // Asked again in the DELETE: a time may have been taken or given a booking since it was read.
                $total += DB::transaction(fn (): int => DB::delete("DELETE FROM slots WHERE id = ANY (?::uuid[]) AND {$free}",
                    [PgArray::literal(array_column($rows, 'id')), $endedBefore]));
            } catch (QueryException $refused) {
                if ($refused->getCode() !== '23503') {
                    throw $refused;
                }
                Log::warning('doctors.prune_slots.batch_skipped', ['slots' => count($rows)]);
            }
        } while (count($rows) === $this->batch);

        return $total;
    }

    /** Closed blocks: a block that ended has no coming slot, so nothing can start to point at it. */
    private function blocks(string $endedBefore): int
    {
        $total = 0;
        do {
            $deleted = DB::delete('DELETE FROM schedule_templates WHERE id IN (
                SELECT t.id FROM schedule_templates t WHERE t.valid_to < ?::date
                   AND NOT EXISTS (SELECT 1 FROM slots s WHERE s.generated_from_template_id = t.id) LIMIT ?)', [$endedBefore, $this->batch]);
            $total += $deleted;
        } while ($deleted === $this->batch);

        return $total;
    }
}
