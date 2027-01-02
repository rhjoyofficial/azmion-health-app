<?php

declare(strict_types=1);

use App\Core\DataRights\PersonDataMap;
use Tests\Architecture\Support\SourceScan;
use Tests\TestCase;

pest()->extend(TestCase::class);

/*
 * Six rows of the personal data map have no eraser yet: packages, plans, claims, uses of a benefit and the link to the shop (plan-WP-26
 * part 9). As long as nobody writes there, nobody is harmed. So code that begins to write there fails here until the row is built, and
 * RealPatientsNeedEveryEraser refuses real patients while one of these tables holds a row.
 */

/** They only look: looked at by hand, 2 January 2027. */
const OPEN_ROWS_ONLY_READ = ['bionic_links' => ['Modules/Perks/Support/Steps.php']];

/** @return list<string> files of app/, without the models themselves, that could write into this table */
function openRowsWriters(string $table, ?array $files = null): array
{
    $sources = [];
    foreach ($files ?? SourceScan::appFiles() as $file) {
        $sources[str_replace('\\', '/', $file)] = (string) file_get_contents($file);
    }
    $model = null;
    foreach ($sources as $file => $code) {
        if (str_contains($code, "protected \$table = '{$table}';")) {
            $model = basename($file, '.php');
        }
    }
    $writes = "/table\\(\\s*'{$table}\\b|INSERT INTO\\s+{$table}\\b|UPDATE\\s+{$table}\\b/i";

    return array_values(array_map(fn (string $file): string => substr($file, (int) strpos($file, '/app/') + 5), array_keys(array_filter($sources,
        fn (string $code, string $file): bool => ! str_contains($file, '/Models/')
            && (preg_match($writes, $code) === 1 || ($model !== null && preg_match("/\\\\Models\\\\{$model};|\\b{$model}::/", $code) === 1)),
        ARRAY_FILTER_USE_BOTH))));
}

test('nothing writes into a table of a person that has no eraser yet', function (): void {
    $open = app(PersonDataMap::class)->openTables();
    $writers = array_filter(array_combine($open, array_map(fn (string $table): array => array_values(array_diff(openRowsWriters($table), OPEN_ROWS_ONLY_READ[$table] ?? [])), $open)));

    expect($open)->toBe(['bionic_links', 'entitlement_usages', 'insurance_claims', 'package_purchases', 'plan_members', 'plan_subscriptions'])
        ->and($writers)->toBe([]);
});

test('the look finds a class that writes, by its model and by its table', function (): void {
    expect(openRowsWriters('bookings'))->not->toBe([])->and(openRowsWriters('legal_holds'))->not->toBe([]);
});
