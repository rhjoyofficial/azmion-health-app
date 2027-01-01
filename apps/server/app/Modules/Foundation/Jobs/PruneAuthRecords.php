<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Jobs;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\RetentionRows;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\People\Contracts\HeldPeople;
use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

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

    private const string SETTING = 'retention.auth_events.days';

    /** A try or a ticket without a login still has the number. One patient has it at most. */
    private const string BY_NUMBER = '(SELECT owner.id FROM users same JOIN persons owner ON owner.user_id = same.id WHERE same.phone_hash = old.phone_hash LIMIT 1)';

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(Clock $clock, SettingsService $settings, HeldPeople $held): void
    {
        $now = $clock->now();
        $term = new RetentionTerm(self::SETTING, $settings->int(self::SETTING), $now);

        $counts = [
            // A code is a secret of minutes. That it was asked for and tried stands in auth_events.
            'otp_codes' => $this->prune('otp_codes', 'expires_at', $now->subHours(self::CODE_GRACE_HOURS)->format('Y-m-d H:i:s.uP')),
            'auth_tickets' => $this->unlessHeld(new RetentionRows($held, 'auth_tickets', 'old.expires_at', person: self::BY_NUMBER, login: 'old.user_id', isListed: false), $term),
            'auth_events' => $this->unlessHeld(new RetentionRows($held, 'auth_events', 'old.occurred_at', person: self::BY_NUMBER, login: 'old.user_id', isListed: false), $term),
        ];

        Log::info('foundation.prune_auth_records', $counts);
    }

    private function unlessHeld(RetentionRows $rows, RetentionTerm $term): int
    {
        $run = new ErasureRun('retention', self::SETTING, (string) $term->value, strtolower((string) Str::uuid7()));
        [$total, $after] = [0, null];
        do {
            $swept = $rows->sweep($term, $run, $after, self::BATCH);
            [$total, $after] = [$total + $swept->rows, $swept->last];
        } while ($after !== null);

        return $total;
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
