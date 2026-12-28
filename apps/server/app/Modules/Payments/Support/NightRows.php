<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Payments\Enums\NightPart;
use App\Modules\Payments\Models\NightRun;
use Illuminate\Support\Facades\DB;

/**
 * Whom a night asks the bank about, in the order of their ids, which is the order of time (plan-WP-13 decision 42, Q16). Money that has no
 * page of its own is left out: it is the second payment under the number of another one, and the bank does not know the number we gave it.
 */
final class NightRows
{
    private const int DAYS = 7;

    private const string NIL = '00000000-0000-0000-0000-000000000000';

    /** An open difference with the bank, of any age. */
    private const string DIFFERS = "WITH differs AS MATERIALIZED (SELECT d.payment_id FROM money_differences d
        WHERE d.status = 'open' AND d.kind IN ('bank_only','ours_only','amount','twice') ORDER BY d.found_at)";

    public function __construct(private readonly Clock $clock) {}

    /** @return list<string> the next so many behind the place of the run */
    public function next(NightRun $run, int $most): array
    {
        [$sql, $bindings] = $this->all($run, $most);

        return array_column(DB::select("SELECT id FROM ({$sql}) AS rows ORDER BY id LIMIT {$most}", $bindings), 'id');
    }

    /** How many stand behind the place of the run. */
    public function count(NightRun $run): int
    {
        [$sql, $bindings] = $this->all($run);

        return (int) DB::scalar("SELECT count(*) FROM ({$sql}) AS rows", $bindings);
    }

    /**
     * Refunds on their way. One that left less than six hours ago has its first question still to come (24).
     *
     * @return list<string> the next so many behind the place of the run
     */
    public function refunds(NightRun $run, int $most): array
    {
        return array_column(DB::select("SELECT id FROM refunds WHERE status = 'initiated' AND id > ? AND (checks > 0 OR next_check_at <= ?) ORDER BY id LIMIT {$most}",
            [$run->last_id ?? self::NIL, $this->clock->now()->utc()->format('Y-m-d H:i:s.uP')]), 'id');
    }

    /** @return array{0: string, 1: list<string>} */
    private function all(NightRun $run, ?int $most = null): array
    {
        $limit = $most === null ? '' : "ORDER BY p.id LIMIT {$most}";
        $after = $run->last_id ?? self::NIL;
        if ($run->part === NightPart::Paid->value) {
            return [self::DIFFERS.<<<SQL

                (SELECT p.id FROM payments p WHERE p.compared_at IS NULL AND p.session_key IS NOT NULL AND p.status IN ('paid','partially_refunded','refunded') AND p.id > ? {$limit})
                UNION
                SELECT p.id FROM payments p WHERE p.id IN (SELECT payment_id FROM differs) AND p.id > ?
                    AND (p.session_key IS NOT NULL OR p.status NOT IN ('on_hold','closed','paid','partially_refunded','refunded'))
                SQL, [$after, $after]];
        }

        // Up to the start of the run: a payment that begins while the night walks has the check plan.
        $until = $run->started_at->min(DhakaTime::dayEnd($run->night->toDateString()));
        $from = IdTime::first(DhakaTime::dayStart($run->night->toDateString())->subDays(self::DAYS));

        return [self::DIFFERS.<<<SQL

            (SELECT p.id FROM payments p WHERE p.id > ? AND p.id < ? AND p.status NOT IN ('closed','paid','partially_refunded','refunded')
                AND (p.session_key IS NOT NULL OR p.status <> 'on_hold') AND NOT EXISTS (SELECT 1 FROM differs WHERE differs.payment_id = p.id) {$limit})
            SQL, [max($after, $from), IdTime::first($until)]];
    }
}
