<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Database\Casts\PgArray;
use App\Core\People\Contracts\HeldPeople;
use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Accounts\Support\LegalHolds;
use App\Modules\Payments\Actions\Payouts\LeftAccount;
use App\Modules\Payments\Models\MoneyApproval;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Daily (plan-WP-13 decision 48): the account that wallet money or the money of a doctor went to is wiped `retention.payout_accounts.days`
 * after the payout ended, whatever its end was. The last four digits stay with the money, for a question of the payer, the doctor or the
 * bank. A person under a legal hold keeps everything (plan-WP-08 decision 34).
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

    public function handle(SettingsService $settings, Clock $clock, HeldPeople $held): void
    {
        $days = $settings->int('retention.payout_accounts.days');
        $before = $clock->now()->subDays($days)->format('Y-m-d H:i:s.uP');
        $run = strtolower((string) Str::uuid7());
        // A question about the account of a doctor who has left that nobody answered in time (LeftAccount): it never counted, so nothing is logged.
        MoneyApproval::query()->where('kind', LeftAccount::KIND)->where('status', 'pending')->where('expires_at', '<=', $clock->now())->update(['status' => 'expired', 'account_enc' => null]);
        foreach (['wallet_payouts', 'payout_items'] as $table) {
            do {
                $wiped = DB::transaction(function () use ($table, $before, $days, $run, $clock, $held): int {
                    $ids = $table === 'wallet_payouts' ? $this->wallets($before) : $this->doctors($before, $held);
                    $this->log($table, $ids, $days, $run, $clock->now()->format('Y-m-d H:i:s.uP'));

                    return count($ids);
                }, 3);
            } while ($wiped === self::AT_ONCE);
        }
    }

    /**
     * One batch of payouts from wallets.
     *
     * @return list<string>
     */
    private function wallets(string $before): array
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

        return $this->ids($gone);
    }

    /**
     * One batch of the payouts of doctors. An item that is not marked yet still needs its account. The login of a doctor is never a person's, but the patient with its number may be the same human.
     *
     * @return list<string>
     */
    private function doctors(string $before, HeldPeople $held): array
    {
        return $this->ids(DB::select(<<<'SQL'
            UPDATE payout_items SET account_enc = NULL
            WHERE id IN (SELECT i.id FROM payout_items i JOIN doctors d ON d.id = i.doctor_id WHERE i.account_enc IS NOT NULL AND i.marked_at IS NOT NULL AND i.marked_at <= ? AND NOT
            SQL.$held->sql('NULL::uuid', 'd.user_id').<<<'SQL'
                ORDER BY i.marked_at LIMIT ? FOR UPDATE OF i SKIP LOCKED)
            RETURNING id
            SQL, [$before, self::AT_ONCE]));
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return list<string>
     */
    private function ids(array $rows): array
    {
        return array_values(array_map(static fn (mixed $row): string => (string) data_get($row, 'id'), $rows));
    }

    /** @param list<string> $ids */
    private function log(string $table, array $ids, int $days, string $run, string $now): void
    {
        if ($ids === []) {
            return;
        }
        // The money of a doctor belongs to no person.
        [$person, $from] = $table === 'wallet_payouts' ? ['p.id', 'wallet_payouts m LEFT JOIN persons p ON p.user_id = m.user_id'] : ['NULL::uuid', 'payout_items m'];
        DB::insert(<<<SQL
            INSERT INTO deletion_logs (data_type, record_id, person_id, method, trigger, rule_key, rule_value, files_deleted, job_run_id, deleted_at)
            SELECT ?, m.id, {$person}, 'anonymised', 'retention', ?, ?, 0, ?, ? FROM {$from} WHERE m.id = ANY (?::uuid[])
            SQL, [$table, self::RULE, (string) $days, $run, $now, PgArray::literal($ids)]);
    }
}
