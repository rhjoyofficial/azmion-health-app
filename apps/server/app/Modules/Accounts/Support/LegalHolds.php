<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Illuminate\Support\Facades\DB;

/**
 * The one reader of legal holds (plan-WP-08 decision 34, spec/03 9.1): a live hold on a person, or on any consult of
 * that person, stops the destructions that ask here, its callers: AcceptDeletion and RunDeletion (both through
 * DeletionChecks; RunDeletion before EraseAccount and EraseDependant, which refuse a held person themselves too), the
 * own-account merge, PurgePhoneMoveEvidenceJob, PruneExportsJob and PurgeIntakeAfterYearsJob. The Vault asks through its own
 * MayDestroy. They keep the data while it is true. What a person or manager takes off the profile by hand (RemoveAllergy,
 * RemoveCondition) does not ask, and a hold never blocks the person's own export or consent rights.
 */
final class LegalHolds
{
    public function blocks(string $personId): bool
    {
        return (bool) DB::scalar('SELECT '.self::sql('asked.person_id').' FROM (SELECT ?::uuid AS person_id) asked', [$personId]);
    }

    /**
     * blocks() as an SQL condition for a list (plan-WP-08 Interfaces 21, plan-WP-18 decision 53).
     *
     * @param  literal-string  $person  the column with the person id and its table, written in the code, never input
     * @return literal-string
     */
    public static function sql(string $person): string
    {
        return "(EXISTS (SELECT 1 FROM legal_holds hold WHERE hold.person_id = {$person} AND hold.released_at IS NULL)"
            ." OR EXISTS (SELECT 1 FROM legal_holds hold JOIN consults held ON held.id = hold.consult_id WHERE held.person_id = {$person} AND hold.released_at IS NULL))";
    }

    /**
     * How many live holds stand on each of these people, on them or on a consult of theirs: a list and a release say when
     * another one remains (review RW8D1, L5).
     *
     * @param  list<string>  $personIds
     * @return array<string, int> person id => count; a person without one is left out
     */
    public function countLive(array $personIds): array
    {
        return DB::table('legal_holds as h')->leftJoin('consults as c', 'c.id', '=', 'h.consult_id')->whereNull('h.released_at')
            ->whereIn(DB::raw('coalesce(h.person_id, c.person_id)'), $personIds)
            ->groupByRaw('coalesce(h.person_id, c.person_id)')->selectRaw('coalesce(h.person_id, c.person_id) AS person, count(*) AS holds')
            ->pluck('holds', 'person')->map(fn (mixed $holds): int => (int) $holds)->all();
    }
}
