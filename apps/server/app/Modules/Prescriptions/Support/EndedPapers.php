<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Database\Casts\PgArray;
use App\Core\DataRights\HealthRecord\HealthRecordRule;
use App\Core\DataRights\HealthRecord\HealthRecordYears;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Which signed papers that are gone, or emptied, went with their health record (plan-WP-25 decision 7). All of this must hold:
 * - The list outside in which the paper stands is five years old. This is the one proof that does not come from the database: whoever can
 *   delete a signed row by force can write every line below too, and the next copy of the log would carry it outside.
 * - The deletion log says how it went, gone or emptied, and the row is just that.
 * - The line belongs to a night that took health records, and to the time of that night. After a restore the replay is such a night; the line
 *   of the lost system that it writes back names a run nobody knows here, and does not count.
 */
final readonly class EndedPapers
{
    /**
     * A paper comes into a list some hours after it was signed, or some nights when nights were missed. So a list is let be this much younger
     * than its papers, or the check would cry about a lawful end until the list is old enough itself.
     */
    private const int LIST_IS_LATER_DAYS = 7;

    public function __construct(private Clock $clock) {}

    /**
     * @param  array<string, CarbonImmutable|null>  $papers  id => since when something outside of the row knows it; null when nobody can say
     * @param  array<string, true>  $there  ids of the rows that are still there
     * @return array<string, CarbonImmutable> id => when it ended, of the lawful ones
     */
    public function lawful(array $papers, array $there): array
    {
        $oldEnough = $this->clock->now()->subYearsNoOverflow(HealthRecordYears::LEAST_YEARS)->addDays(self::LIST_IS_LATER_DAYS);
        $papers = array_filter($papers, static fn (?CarbonImmutable $known): bool => $known?->lessThan($oldEnough) === true);
        if ($papers === []) {
            return [];
        }
        $ended = [];
        foreach (DB::select(<<<'SQL'
            SELECT l.record_id, l.method, max(l.deleted_at)::text AS at
            FROM deletion_logs l JOIN retention_runs r ON r.id = l.job_run_id
            WHERE l.data_type = 'prescription_versions' AND l.record_id = ANY (?::uuid[]) AND l.rule_key = ? AND l.trigger = 'retention'
              AND r.rule = ? AND r.status NOT IN ('counted', 'stopped') AND l.deleted_at BETWEEN r.started_at AND coalesce(r.finished_at, 'infinity')
            GROUP BY l.record_id, l.method
            SQL, [PgArray::literal(array_keys($papers)), HealthRecordYears::RULE, HealthRecordRule::KEY]) as $line) {
            $id = (string) $line->record_id;
            if ($line->method === (isset($there[$id]) ? 'anonymised' : 'deleted')) {
                $ended[$id] = CarbonImmutable::parse((string) $line->at)->utc();
            }
        }

        return $ended;
    }
}
