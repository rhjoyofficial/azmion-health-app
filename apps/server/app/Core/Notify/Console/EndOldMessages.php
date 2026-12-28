<?php

declare(strict_types=1);

namespace App\Core\Notify\Console;

use App\Core\Database\Partitions;
use App\Core\Notify\LateRows;
use App\Core\People\Contracts\HeldPeople;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Every night the old rows of the messages end (plan-WP-15 decision 40), a thousand at a time, each batch its own commit: a run that is
 * stopped has done what it did, and the next one goes on. What still waits to be sent or told is never old, and neither is what a
 * legal hold keeps. A month that is wholly over and empty leaves as a table. First goes what still names an erased login or
 * child (LateRows), however young it is.
 */
#[Signature('messages:end-old')]
#[Description('Delete the messages, notices and planned reminders whose days are over')]
final class EndOldMessages extends Command
{
    private const int BATCH = 1000;

    private const int PLANNED_DAYS = 30;

    private const int POT_DAYS = 400;

    private const string MOMENT = 'Y-m-d H:i:s.uP';

    public function handle(Clock $clock, SettingsService $settings, Partitions $partitions, LateRows $lateRows): int
    {
        $now = $clock->now();
        // Before the question about the holds: this must also run when nobody can answer it. What is held LateRows leaves in its row.
        $late = $lateRows->end();
        Log::info('messages:end-old late', $late);
        foreach ($late as $table => $rows) {
            $this->line("late {$table}: {$rows}");
        }
        // Numbers and keyed hashes: they lead to nobody.
        $ended = ['notice_keys' => $this->endKeys($now), 'sms_day_pots' => DB::table('sms_day_pots')->where('day', '<', DhakaTime::date($now->subDays(self::POT_DAYS)))->delete()];

        if (! $this->laravel->bound(HeldPeople::class)) {
            report(new LogicException('messages:end-old: nobody says who is under a legal hold, so nothing that leads to a person was deleted'));
            $this->error('Nobody is bound as HeldPeople: messages, notices and planned reminders stay.');

            return self::FAILURE;
        }
        $isHeld = $this->laravel->make(HeldPeople::class)->sql('old.person_id', 'old.user_id');
        $messagesBefore = $now->subDays($settings->int('retention.message_logs.days'));
        $noticesBefore = $now->subDays($settings->int('retention.notifications.days'));

        // An answer that is still asked for (`unknown` with a time) waits as well.
        $ended['message_logs'] = $this->endRows('message_logs', 'created_at', $messagesBefore,
            "old.status NOT IN ('queued', 'waiting', 'sending') AND NOT (old.status = 'unknown' AND old.due_at IS NOT NULL) AND NOT {$isHeld}");
        $ended['notifications'] = $this->endRows('notifications', 'created_at', $noticesBefore, "NOT {$isHeld}");
        $ended['scheduled_notifications'] = $this->endRows('scheduled_notifications', 'fire_at', $now->subDays(self::PLANNED_DAYS), "old.status <> 'pending' AND NOT {$isHeld}");
        $months = [...$partitions->dropEmptyBefore('message_logs', $messagesBefore), ...$partitions->dropEmptyBefore('notifications', $noticesBefore)];

        Log::info('messages:end-old', [...$ended, 'months' => $months]);
        foreach ($ended as $table => $rows) {
            $this->line("{$table}: {$rows}");
        }
        foreach ($months as $month) {
            $this->line("Dropped {$month}");
        }

        return self::SUCCESS;
    }

    /**
     * In the order of the ids, so that a row that stays is read once and not again by every batch. A row somebody holds at this
     * moment is left for tomorrow.
     *
     * @param  literal-string  $table
     * @param  literal-string  $moment  its column that says how old the row is
     * @param  literal-string  $which
     */
    private function endRows(string $table, string $moment, CarbonImmutable $before, string $which): int
    {
        $after = '00000000-0000-0000-0000-000000000000';
        $ended = 0;
        do {
            $gone = array_column(DB::select(<<<SQL
                DELETE FROM {$table} WHERE {$moment} < :before AND (id, {$moment}) IN (
                    SELECT old.id, old.{$moment} FROM {$table} old
                     WHERE old.id > :after AND old.{$moment} < :old_before AND {$which}
                     ORDER BY old.id LIMIT :batch FOR UPDATE OF old SKIP LOCKED)
                RETURNING id
                SQL, ['before' => $before->format(self::MOMENT), 'old_before' => $before->format(self::MOMENT), 'after' => $after, 'batch' => self::BATCH]), 'id');
            $ended += count($gone);
            $after = $gone === [] ? $after : max($gone);
        } while (count($gone) === self::BATCH);

        return $ended;
    }

    private function endKeys(CarbonImmutable $now): int
    {
        $ended = 0;
        do {
            $gone = DB::delete('DELETE FROM notice_keys WHERE key IN (SELECT key FROM notice_keys WHERE keep_until <= ? ORDER BY keep_until LIMIT ? FOR UPDATE SKIP LOCKED)',
                [$now->format(self::MOMENT), self::BATCH]);
            $ended += $gone;
        } while ($gone === self::BATCH);

        return $ended;
    }
}
