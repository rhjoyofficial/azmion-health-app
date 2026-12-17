<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
 * Columns that point at a table a later work package builds (plan-WP-03 and plan-WP-04 decision 1; app/Core/README.md
 * "FKs added later"). While the target table is missing the column is a plain indexed uuid. The moment the target
 * exists, the FK must exist too: this test then fails until the WP that built the target adds it.
 * Remove a line only together with the migration that adds its FK.
 */
const PENDING_FOREIGN_KEYS = [
    // column => target table (WP that builds the target). Empty after WP-05: the WP-04 targets were joined in
    // 2026_12_13_001100, the four area columns in 2026_12_14_001200 and the other ten WP-05 targets in
    // 2026_12_14_001900 (plan-WP-05 decisions 2 and 3). A later WP that leaves a column waiting adds it here.
];

function pendingFkExists(string $table, string $column, string $target): bool
{
    return DB::selectOne(
        "SELECT 1 FROM pg_constraint c
         JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = c.conkey[1]
         WHERE c.contype = 'f' AND c.conrelid = ?::regclass AND a.attname = ? AND c.confrelid = ?::regclass",
        [$table, $column, $target],
    ) !== null;
}

it('keeps every pending column a plain indexed uuid until its target table exists, then requires the FK', function (): void {
    $problems = [];

    foreach (PENDING_FOREIGN_KEYS as $qualified => $target) {
        [$table, $column] = explode('.', $qualified);
        $type = DB::selectOne(
            "SELECT udt_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ? AND column_name = ?",
            [$table, $column],
        );
        if ($type === null || $type->udt_name !== 'uuid') {
            $problems[] = "{$qualified}: missing or not uuid";

            continue;
        }

        $indexed = DB::selectOne(
            'SELECT 1 FROM pg_index i JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = i.indkey[0]
             WHERE i.indrelid = ?::regclass AND a.attname = ?',
            [$table, $column],
        ) !== null;
        if (! $indexed) {
            $problems[] = "{$qualified}: no index";
        }

        $targetExists = DB::selectOne('SELECT to_regclass(?) AS t', ["public.{$target}"])->t !== null;
        if ($targetExists && ! pendingFkExists($table, $column, $target)) {
            $problems[] = "{$qualified}: {$target} exists now, add the FK and remove this line";
        }
    }

    expect($problems)->toBe([]);
});
