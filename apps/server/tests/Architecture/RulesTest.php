<?php

declare(strict_types=1);

use App\Core\Auth\BasePolicy;
use App\Core\Health\HealthCheck;
use Tests\Architecture\Support\SourceScan;

/*
 * Layer and hygiene rules (NFR-11). More rules join as modules arrive (WP-02 onward):
 * a module may use another module only through its public Actions or Events.
 */

arch('no debugging calls are left in the code')
    ->expect(['dd', 'dump', 'ddd', 'ray', 'var_dump', 'print_r', 'die', 'exit'])
    ->not->toBeUsed();

arch('env() is read only inside config files')
    ->expect('env')
    ->not->toBeUsedIn('App');

arch('shared building blocks never depend on feature modules')
    ->expect('App\Core')
    ->not->toUse('App\Modules');

arch('our own code uses strict types')
    ->expect('App')
    ->toUseStrictTypes();

/*
 * Core kit rules (WP-02). Each was proven by a planted violation that failed this file (verify-WP-02.md).
 */

arch('every Core class is final; only BasePolicy is a base for module policies')
    ->expect('App\Core')
    ->classes()
    ->toBeFinal()
    ->ignoring(BasePolicy::class);

arch('only the ledger uses the ledger models')
    ->expect('App\Core\Ledger\Models')
    ->toOnlyBeUsedIn(['App\Core\Ledger', 'Database\Seeders\Core']);

arch('only the audit tool uses the audit models')
    ->expect('App\Core\Audit\Models')
    ->toOnlyBeUsedIn('App\Core\Audit');

test('only the Clock reads the time: no now(), today(), time(), date() or Carbon::now() outside App\Core\Time', function (): void {
    $files = SourceScan::appFiles(skipDirs: ['Core/Time']);
    $timeClasses = ['Carbon', 'CarbonImmutable', 'Date', 'DateTime', 'DateTimeImmutable'];

    expect(SourceScan::globalCalls($files, ['now', 'today', 'time', 'date', 'gmdate', 'mktime', 'microtime', 'strtotime', 'date_create', 'date_create_immutable']))->toBe([])
        ->and(SourceScan::staticCalls($files, $timeClasses, ['now', 'today', 'tomorrow', 'yesterday']))->toBe([])
        // new DateTime(), new Carbon('now'), Carbon::parse('+1 day'): the current time by another door.
        ->and(SourceScan::nowConstructions($files, ['Carbon', 'CarbonImmutable', 'DateTime', 'DateTimeImmutable']))->toBe([])
        ->and(SourceScan::nowParses($files, $timeClasses, ['parse', 'make']))->toBe([]);
});

test('money code never uses floating point or float rounding', function (): void {
    $money = array_values(array_filter(SourceScan::appFiles(), fn (string $path): bool => (bool) preg_match('#/app/Core/(Money|Ledger)/#', str_replace('\\', '/', $path))));

    expect($money)->not->toBe([])
        ->and(SourceScan::floatUse($money))->toBe([])
        ->and(SourceScan::globalCalls($money, ['round', 'floor', 'ceil', 'floatval', 'fdiv', 'number_format', 'pow']))->toBe([])
        // `/` and `**` give a float: money divides with intdiv() only.
        ->and(SourceScan::divisionUse($money))->toBe([]);
});

test('only the ledger names the ledger tables, only the audit tool names audit_logs and audit_seals', function (): void {
    $notLedger = SourceScan::appFiles(skipDirs: ['Core/Ledger']);
    $notAudit = SourceScan::appFiles(skipDirs: ['Core/Audit']);

    expect(SourceScan::tableMentions($notLedger, ['ledger_accounts', 'journal_entries', 'journal_lines', 'ledger_balances']))->toBe([])
        ->and(SourceScan::tableMentions($notAudit, ['audit_logs', 'audit_seals']))->toBe([]);
});

arch('every health check follows the contract and cannot be extended')
    ->expect('App\Core\Health\Checks')
    ->toImplement(HealthCheck::class)
    ->toBeFinal();

arch('controllers stay thin: no direct database queries')
    ->expect('App\Http\Controllers')
    ->not->toUse('Illuminate\Support\Facades\DB');

arch()->preset()->security();
