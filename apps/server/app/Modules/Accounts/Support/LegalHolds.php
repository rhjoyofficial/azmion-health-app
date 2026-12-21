<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Illuminate\Support\Facades\DB;

/**
 * The one reader of legal holds (plan-WP-08 decision 34, spec/03 9.1): a live hold on a person, or on any consult of
 * that person, stops every destruction of that person's data. Its four callers (EraseAccount and EraseDependant, the
 * own-account merge, PurgePhoneMoveEvidenceJob, PruneExportsJob) keep the data while it is true; it never blocks the
 * person's own export or consent rights.
 */
final class LegalHolds
{
    public function blocks(string $personId): bool
    {
        $row = DB::selectOne(<<<'SQL'
            SELECT EXISTS (SELECT 1 FROM legal_holds h WHERE h.person_id = :person1 AND h.released_at IS NULL)
                OR EXISTS (
                    SELECT 1 FROM legal_holds h JOIN consults c ON c.id = h.consult_id
                    WHERE c.person_id = :person2 AND h.released_at IS NULL
                ) AS blocked
            SQL, ['person1' => $personId, 'person2' => $personId]);

        return (bool) ($row->blocked ?? false);
    }
}
