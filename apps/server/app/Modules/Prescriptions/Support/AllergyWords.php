<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Database\Casts\PgArray;
use Illuminate\Support\Facades\DB;

/**
 * What the words of a patient name on our list (plan-WP-17 decision 16): a content, one of its other names, or a group of contents. Words
 * that name nothing come back as null, and the page says that the app cannot check them.
 */
final class AllergyWords
{
    /**
     * @param  list<string>  $words
     * @return array<string, list<string>|null> the words => ids of contents
     */
    public function contentsOf(array $words): array
    {
        $known = array_fill_keys($words, null);
        if ($words === []) {
            return $known;
        }
        $rows = DB::select(<<<'SQL'
            WITH phrase AS MATERIALIZED (
                SELECT w.said, p.phrase FROM unnest(?::text[]) AS w(said) CROSS JOIN LATERAL rx_phrases(w.said) AS p(phrase)
            )
            SELECT p.said, i.id FROM phrase p JOIN ingredients i ON rx_plain(i.name) = p.phrase
            UNION
            SELECT p.said, n.ingredient_id FROM phrase p JOIN ingredient_names n ON rx_plain(n.name) = p.phrase
            UNION
            SELECT p.said, g.ingredient_id FROM phrase p JOIN ingredient_groups g ON rx_plain(g.group_name) = p.phrase WHERE g.end_decision_id IS NULL
            SQL, [PgArray::literal($words)]);
        foreach ($rows as $row) {
            $known[$row->said][] = $row->id;
        }

        return $known;
    }
}
