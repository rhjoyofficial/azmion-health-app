<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use Illuminate\Support\Facades\DB;

/**
 * The medicines that must not ring yet (plan-WP-17 decisions 17 and 37): a serious note about the line, or about one that it continues, has
 * not been read by anybody who may read it. Asked by the clock and by the page of whoever may see the note.
 */
final class WaitingLines
{
    /** The inside of an EXISTS for a line `i`: walks back along "then" and looks for an unread serious note. */
    public const string SQL = <<<'SQL'
        WITH RECURSIVE chain (id, continues_item_id) AS (
            SELECT i.id, i.continues_item_id
            UNION
            SELECT b.id, b.continues_item_id FROM prescription_items b JOIN chain c ON b.id = c.continues_item_id
        )
        SELECT 1 FROM chain c JOIN prescription_private_conflicts note ON note.item_id = c.id WHERE note.serious AND note.read_at IS NULL
        SQL;

    /** @return list<string> ids of `prescription_items` */
    public static function of(string $versionId): array
    {
        return array_column(DB::select('SELECT i.id FROM prescription_items i WHERE i.version_id = ? AND EXISTS ('.self::SQL.')', [$versionId]), 'id');
    }
}
