<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Daily clean-up of sign-in records (plan-WP-07 decision 5, R26; ExpireOtpCodesJob of spec/01 section 7):
 * - phone codes 24 hours after their expiry (used or not; a used code keeps its expiry);
 * - auth tickets `retention.auth_events.days` after their expiry;
 * - auth events older than `retention.auth_events.days` (the only DELETE the append-only table allows).
 * Deletes in batches so no long lock is held; idempotent (a second run finds nothing). Logs counts only.
 */
final class PruneAuthRecords implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    private const int BATCH = 5000;

    private const int CODE_GRACE_HOURS = 24;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(Clock $clock, SettingsService $settings): void
    {
        $now = $clock->now();
        $retained = $now->subDays($settings->int('retention.auth_events.days'));

        $counts = [
            'otp_codes' => $this->prune('otp_codes', 'expires_at', $now->subHours(self::CODE_GRACE_HOURS)->format('Y-m-d H:i:s.uP')),
            'auth_tickets' => $this->prune('auth_tickets', 'expires_at', $retained->format('Y-m-d H:i:s.uP')),
            'auth_events' => $this->prune('auth_events', 'occurred_at', $retained->format('Y-m-d H:i:s.uP')),
        ];

        Log::info('foundation.prune_auth_records', $counts);
    }

    private function prune(string $table, string $column, string $before): int
    {
        $total = 0;
        do {
            $deleted = DB::delete("DELETE FROM {$table} WHERE id IN (SELECT id FROM {$table} WHERE {$column} < ? LIMIT ".self::BATCH.')', [$before]);
            $total += $deleted;
        } while ($deleted === self::BATCH);

        return $total;
    }
}
