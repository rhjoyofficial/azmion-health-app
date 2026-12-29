<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Database\Casts\PgArray;
use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Accounts\Support\LegalHolds;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Daily (plan-WP-13 decision 48): the account that wallet money went to is wiped `retention.payout_accounts.days` after the payout ended,
 * whatever its end was. The last four digits stay with the money, for a question of the payer or of the bank. A person under a legal hold
 * keeps everything (plan-WP-08 decision 34).
 */
final class WipePayoutAccountsJob implements ShouldQueue
{
    use Queueable;

    public const string RULE = 'retention.payout_accounts.days';

    private const int AT_ONCE = 500;

    /** Below the time after which the queue hands the job out again. What is left then goes the next day: each batch stands by itself. */
    public int $timeout = 55;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(SettingsService $settings, Clock $clock): void
    {
        $days = $settings->int('retention.payout_accounts.days');
        $before = $clock->now()->subDays($days)->format('Y-m-d H:i:s.uP');
        $run = strtolower((string) Str::uuid7());
        do {
            $wiped = DB::transaction(fn (): int => $this->wipe($before, $days, $run, $clock->now()->format('Y-m-d H:i:s.uP')), 3);
        } while ($wiped === self::AT_ONCE);
    }

    /** One batch with its log lines. @return int how many accounts went */
    private function wipe(string $before, int $days, string $run, string $now): int
    {
        // SKIP LOCKED: whoever writes that row now is the erasure of the same account.
        $gone = DB::select(<<<'SQL'
            UPDATE wallet_payouts SET account_name = NULL, account_enc = NULL
            WHERE id IN (SELECT w.id FROM wallet_payouts w LEFT JOIN persons p ON p.user_id = w.user_id
                WHERE w.account_enc IS NOT NULL AND w.ended_at IS NOT NULL AND w.ended_at <= ? AND (p.id IS NULL OR NOT
            SQL.LegalHolds::sql('p.id').<<<'SQL'
            ) ORDER BY w.ended_at LIMIT ? FOR UPDATE OF w SKIP LOCKED)
            RETURNING id
            SQL, [$before, self::AT_ONCE]);
        $ids = array_values(array_map(static fn (object $row): string => (string) data_get($row, 'id'), $gone));
        if ($ids !== []) {
            DB::insert(<<<'SQL'
                INSERT INTO deletion_logs (data_type, record_id, person_id, method, trigger, rule_key, rule_value, files_deleted, job_run_id, deleted_at)
                SELECT 'wallet_payouts', w.id, p.id, 'anonymised', 'retention', ?, ?, 0, ?, ? FROM wallet_payouts w LEFT JOIN persons p ON p.user_id = w.user_id WHERE w.id = ANY (?::uuid[])
                SQL, [self::RULE, (string) $days, $run, $now, PgArray::literal($ids)]);
        }

        return count($ids);
    }
}
