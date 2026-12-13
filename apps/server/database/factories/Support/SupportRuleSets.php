<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Core\Ids\SystemActor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rule set rows for the Support rule-data factories (helplines, hospitals, danger signs). Written straight to
 * `rule_sets` as sample-mode drafts: the Core RuleSetService owns real versions, and a schema test needs only the row.
 */
final class SupportRuleSets
{
    /** A draft rule set of $kind (sample mode), the next free version number. */
    public static function draft(string $kind): string
    {
        $id = (string) Str::uuid7();
        $version = (int) DB::table('rule_sets')->where('kind', $kind)->max('version_no') + 1;
        DB::table('rule_sets')->insert([
            'id' => $id,
            'kind' => $kind,
            'version_no' => $version,
            'status' => 'draft',
            'title' => 'Sample '.$kind.' v'.$version,
            'change_note' => 'Sample data',
            'created_by' => SystemActor::ID,
            'sample_mode' => true,
        ]);

        return $id;
    }
}
