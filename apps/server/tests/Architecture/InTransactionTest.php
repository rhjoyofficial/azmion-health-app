<?php

declare(strict_types=1);

use Tests\Architecture\Support\SourceScan;

/*
 * Who asks DB::transactionLevel() gets the transaction that RefreshDatabase puts around every test as an answer: 1 where a request has 0.
 * So a guard `transactionLevel() === 0` can never fail in a test, and what it guards against is met first by a user (finding 42 of the walk,
 * 2 January 2027: no laboratory could send a report). App\Core\Database\InTransaction is the one place that asks.
 */

/**
 * Who needs the plain number, each with its reason.
 *
 * @return array<string, string> path under app/ => why
 */
function inTransactionPlainLevels(): array
{
    return [
        'Core/Database/InTransaction.php' => 'the one place',
        'Core/Settings/TransactionSettings.php' => 'remembers at which level it was told something, and only compares levels with each other',
        'Core/Settings/VersionedCache.php' => 'nothing may be stored for others from a view that is not committed, and that of a test never is; proven by the tests that commit',
        'Modules/Admin/Reports/OneMoment.php' => 'PostgreSQL takes SET TRANSACTION in the outermost transaction only, and the one of a test is that',
        'Modules/Foundation/Backups/QuietMoment.php' => 'sends its own BEGIN, which no open transaction bears, also not that of a test',
    ];
}

/** @param list<string> $files @return list<string> the files that ask for the level */
function inTransactionAskers(array $files): array
{
    return array_values(array_filter($files, static function (string $file): bool {
        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (is_array($token) && $token[0] === T_STRING && strtolower($token[1]) === 'transactionlevel') {
                return true;
            }
        }

        return false;
    }));
}

test('only InTransaction asks whether a transaction is open', function (): void {
    $app = str_replace('\\', '/', dirname(__DIR__, 2)).'/app/';
    $found = array_map(static fn (string $file): string => substr(str_replace('\\', '/', $file), strlen($app)), inTransactionAskers(SourceScan::appFiles()));
    sort($found);

    expect($found)->toBe(array_keys(inTransactionPlainLevels()));
});

test('only the base of the tests says on which level a test stands', function (): void {
    $calls = array_values(array_filter(SourceScan::appFiles(), static fn (string $file): bool => str_contains((string) file_get_contents($file), 'testStandsOn')
        && ! str_ends_with(str_replace('\\', '/', $file), 'Core/Database/InTransaction.php')));

    expect($calls)->toBe([]);
});
