<?php

declare(strict_types=1);

use App\Core\DataRights\PersonDataMap;
use Tests\Architecture\Support\SourceScan;
use Tests\TestCase;

pest()->extend(TestCase::class);

/*
 * Six rows of the personal data map have no eraser yet: packages, plans, claims, uses of a benefit and the link to the shop (plan-WP-26
 * part 9). They are parts of later releases, and the map says so (`later`). That holds only as long as nobody writes there: code that
 * begins to write fails here until the row is built, and RealPatientsNeedEveryEraser refuses real patients while one of these tables
 * holds a row. scripts/trace-web.py takes a `later` row only when its table is named in this file.
 */

/** They only look: looked at by hand, 2 January 2027. */
const OPEN_ROWS_ONLY_READ = ['bionic_links' => ['app/Modules/Perks/Support/Steps.php']];

/** What makes, changes or takes away a row when it is called on a relation: $plan->subscriptions()->create(). */
const OPEN_ROWS_WRITE = '(?:force)?(?:create|save|insert|update|upsert|delete|attach|detach|sync|increment|decrement|touch|push|first_?or|find_?or)\w*';

/**
 * Files of the app, the seeders, the sample data and the routes that could write into this table: by its name, by its model, or through a
 * relation of another model. Factories are for tests and stay out.
 *
 * @return list<string> relative to apps/server
 */
function openRowsWriters(string $table): array
{
    $sources = [];
    foreach (SourceScan::serverFiles(['app', 'database/seeders', 'database/sample', 'routes']) as $file) {
        $sources[str_replace('\\', '/', substr($file, strlen(base_path()) + 1))] = (string) file_get_contents($file);
    }
    $model = null;
    foreach ($sources as $file => $code) {
        if (str_contains($code, "protected \$table = '{$table}';")) {
            $model = basename($file, '.php');
        }
    }
    $writes = ["/table\\(\\s*'{$table}\\b|INSERT INTO\\s+{$table}\\b|UPDATE\\s+{$table}\\b|DELETE FROM\\s+{$table}\\b/i"];
    foreach ($model === null ? [] : $sources as $file => $code) {
        // The relations of any model that lead to this one.
        preg_match_all("/function (\\w+)\\(\\): (?:Has|Belongs|Morph)\\w+\\s*\\{[^}]*\\b{$model}::class/", $code, $found);
        foreach ($found[1] as $relation) {
            $writes[] = "/->{$relation}\\(\\)(?:\\s*->\\s*(?:where|lock)\\w*\\([^;]*?\\))*\\s*->\\s*".OPEN_ROWS_WRITE.'\s*\(/i';
        }
    }
    $found = [];
    foreach ($sources as $file => $code) {
        // A model names another one in its relations; anything else it does with it counts like in every other file.
        $named = $model === null ? null : (str_contains($file, '/Models/') ? "/\\b{$model}::(?!class\\b)/" : "/\\\\Models\\\\{$model};|\\b{$model}::/");
        if (array_filter([...$writes, $named], fn (?string $one): bool => $one !== null && preg_match($one, $code) === 1) !== []) {
            $found[] = $file;
        }
    }

    return $found;
}

test('nothing writes into a table of a person that has no eraser yet', function (): void {
    $open = app(PersonDataMap::class)->openTables();
    $writers = array_filter(array_combine($open, array_map(fn (string $table): array => array_values(array_diff(openRowsWriters($table), OPEN_ROWS_ONLY_READ[$table] ?? [])), $open)));

    expect($open)->toBe(['bionic_links', 'entitlement_usages', 'insurance_claims', 'package_purchases', 'plan_members', 'plan_subscriptions'])
        ->and($writers)->toBe([]);
});

test('the map says of each of them, and of no other, that it comes later', function (): void {
    $rows = app(PersonDataMap::class)->rows();
    $later = array_keys(array_filter($rows, fn (array $row): bool => array_key_exists('later', $row)));
    $open = array_keys(array_filter($rows, fn (array $row): bool => ! $row['implemented']));

    expect($later)->toBe($open)->toHaveCount(6);
    foreach ($later as $column) {
        expect($rows[$column]['later'])->toStartWith('nothing writes here: ');
    }
});

test('the look finds a class that writes, by its model, by its table and through a relation', function (): void {
    // AnswerThread never names the model of a message: it writes through the thread.
    expect(openRowsWriters('bookings'))->not->toBe([])->and(openRowsWriters('legal_holds'))->not->toBe([])
        ->and(openRowsWriters('support_messages'))->toContain('app/Modules/Support/Actions/Chat/AnswerThread.php');
});
