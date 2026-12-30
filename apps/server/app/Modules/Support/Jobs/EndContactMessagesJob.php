<?php

declare(strict_types=1);

namespace App\Modules\Support\Jobs;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Every night: what came through the contact page ends `retention.contact_messages.days` after somebody ended it (plan-WP-15 decision 40).
 * A complaint, one that was handed over and one behind a real complaint stay for the years of the complaints (SupportRetentionDoor). A
 * legal hold on whoever has the number of the sender keeps it; the database says the same again (015025).
 */
final class EndContactMessagesJob implements ShouldQueue
{
    use Queueable;

    private const int BATCH = 1000;

    public int $timeout = 55;

    public function handle(SettingsService $settings, Clock $clock): void
    {
        $before = $clock->now()->subDays($settings->int('retention.contact_messages.days'))->format('Y-m-d H:i:s.uP');
        $ended = 0;
        do {
            $gone = DB::delete(<<<'SQL'
                DELETE FROM contact_messages WHERE id IN (
                    SELECT m.id FROM contact_messages m
                     WHERE m.done_at < ? AND m.topic <> 'complaint' AND m.handed_over_at IS NULL
                       AND NOT EXISTS (SELECT 1 FROM complaints c WHERE c.contact_message_id = m.id)
                       AND NOT support_on_hold(NULL, NULL, NULL, m.phone_hash)
                     ORDER BY m.done_at LIMIT ? FOR UPDATE SKIP LOCKED)
                SQL, [$before, self::BATCH]);
            $ended += $gone;
        } while ($gone === self::BATCH);

        Log::info('contact messages ended', ['rows' => $ended]);
    }
}
