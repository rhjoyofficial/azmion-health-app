<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use Illuminate\Database\Connection;

/** Every table of the app with its number of rows; a table kept by month counts as one. What the log does not carry is left out. */
final class TableCounts
{
    /** @return array<string, int> */
    public static function now(Connection $db): array
    {
        $counts = [];
        $tables = $db->select("SELECT c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p') AND NOT c.relispartition AND c.relpersistence = 'p' ORDER BY c.relname");
        foreach ($tables as $table) {
            $name = (string) data_get($table, 'name');
            $counts[$name] = (int) $db->scalar('SELECT count(*) FROM '.$db->getQueryGrammar()->wrapTable($name));
        }

        return $counts;
    }
}
