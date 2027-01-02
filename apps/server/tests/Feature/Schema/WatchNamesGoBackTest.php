<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
 * Each new line of the health page brings its name into the two tables of the watch by a migration that writes the whole list again. Going
 * back must leave exactly the list of the migration before, and coming again the list of today.
 */

/** @return list<string> */
function watchNames(string $table): array
{
    $definition = (string) DB::scalar('SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = ?', ["{$table}_service_check"]);
    preg_match_all("/'([a-z_]+)'/", $definition, $names);

    return $names[1];
}

it('goes back one name at a time and comes again with the same list', function (string $table): void {
    $migration = static fn (string $name) => require database_path("migrations/2026_12_31_{$name}.php");
    $months = $migration('026042_watch_the_months_ahead_of_the_large_tables');
    $scanner = $migration('026041_watch_the_scanner_of_files');
    $today = watchNames($table);
    expect(array_slice($today, -3))->toBe(['seal_lists', 'scanner', 'table_parts']);

    $months->down();
    expect(watchNames($table))->toBe(array_slice($today, 0, -1));
    $scanner->down();
    expect(watchNames($table))->toBe(array_slice($today, 0, -2));

    $scanner->up();
    $months->up();
    expect(watchNames($table))->toBe($today);
})->with(['service_alarms', 'service_checks']);
