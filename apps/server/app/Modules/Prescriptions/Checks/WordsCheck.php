<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

use App\Core\Database\Casts\PgArray;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Illuminate\Support\Facades\DB;

/**
 * Two things about free text (plan-WP-17 decision 4). A typed brand may not name something the line does not hold, nor a medicine that
 * stands on the list: that stops. A forbidden name in the advice, the tests or the doctor's own words does not stop, because "stop
 * taking diazepam" is good advice: the doctor ticks "I do not prescribe it here".
 */
final class WordsCheck
{
    /** @return list<Finding> */
    public function findings(PrescriptionVersion $version): array
    {
        return [...$this->typedBrands($version->id), ...$this->forbiddenInText($version)];
    }

    /** @return list<Finding> */
    private function typedBrands(string $versionId): array
    {
        $findings = [];
        foreach (DB::select(<<<'SQL'
            SELECT i.id, i.name_snapshot AS brand, w.word, w.content FROM prescription_items i, rx_other_content_in(i.id) w
                WHERE i.version_id = ? AND i.medicine_id IS NULL ORDER BY i.sort, w.word
            SQL, [$versionId]) as $hit) {
            $findings[$hit->id.$hit->content] ??= Finding::say("brand:{$hit->content}", 'words', Level::Stop, $hit->id, 'other_content', ['name' => $hit->brand, 'word' => $hit->word]);
        }
        foreach (DB::select(<<<'SQL'
            SELECT i.id, i.name_snapshot AS brand FROM prescription_items i WHERE i.version_id = ? AND i.medicine_id IS NULL
                AND EXISTS (SELECT 1 FROM medicines m WHERE m.is_active AND rx_plain(m.brand_name) = rx_plain(i.name_snapshot)) ORDER BY i.sort
            SQL, [$versionId]) as $hit) {
            $findings[$hit->id.'list'] = Finding::say('on_list', 'words', Level::Stop, $hit->id, 'on_list', ['name' => $hit->brand]);
        }

        return array_values($findings);
    }

    /** @return list<Finding> */
    private function forbiddenInText(PrescriptionVersion $version): array
    {
        $texts = [];
        foreach ([$version->advice_bn, $version->advice_en] as $advice) {
            $texts[] = ['', (string) $advice];
        }
        foreach ($version->tests as $test) {
            $texts[] = ['', $test->test_name.' | '.$test->note];
        }
        foreach ($version->items as $item) {
            $texts[] = [$item->id, (string) $item->instructions_bn];
        }
        /** @var list<object{item: string, id: string, name: string}> $rows */
        $rows = DB::select(<<<'SQL'
            SELECT DISTINCT t.item, i.id, i.name FROM unnest(?::text[], ?::text[]) AS t(item, words)
                CROSS JOIN LATERAL rx_phrases(t.words) AS ph(phrase)
                JOIN LATERAL (
                    SELECT a.id FROM ingredients a WHERE rx_plain(a.name) = ph.phrase
                    UNION SELECT n.ingredient_id FROM ingredient_names n WHERE rx_plain(n.name) = ph.phrase) hit ON true
                JOIN ingredients i ON i.id = hit.id AND i.never_remote ORDER BY i.name
            SQL, [PgArray::literal(array_column($texts, 0)), PgArray::literal(array_column($texts, 1))]);

        return array_map(static fn (object $hit): Finding => Finding::say("words:{$hit->id}", 'words', Level::Tick, $hit->item === '' ? null : $hit->item,
            'forbidden_words', ['content' => $hit->name], 'not_prescribed'), $rows);
    }
}
