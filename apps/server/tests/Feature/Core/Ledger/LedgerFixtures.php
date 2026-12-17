<?php

declare(strict_types=1);

namespace Tests\Feature\Core\Ledger;

use App\Core\Ledger\ChartOfAccounts;
use App\Core\Ledger\LedgerAccounts;
use Database\Seeders\Core\ChartOfAccountsSeeder;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Shared helpers for the ledger feature tests (not a test file itself).
 */
final class LedgerFixtures
{
    /** Fixed owners so the posting rows read like spec/02. */
    public const array OWNERS = [
        'patient' => ['user', '01a26990-0000-7000-8000-000000000001'],
        'inviter' => ['user', '01a26990-0000-7000-8000-000000000002'],
        'doctorA' => ['doctor', '01a26990-0000-7000-8000-00000000000a'],
        'doctorB' => ['doctor', '01a26990-0000-7000-8000-00000000000b'],
        'doctorC' => ['doctor', '01a26990-0000-7000-8000-00000000000c'],
        'partner' => ['partner', '01a26990-0000-7000-8000-0000000000f1'],
    ];

    public static function seedChart(): void
    {
        (new ChartOfAccountsSeeder)->run();
    }

    /** Account id for a chart code; sub-ledgers need an owner key of OWNERS. */
    public static function account(string $code, ?string $owner = null): string
    {
        $accounts = app(LedgerAccounts::class);
        if (ChartOfAccounts::ownerType($code) === null) {
            return $accounts->shared($code);
        }

        [$type, $id] = self::OWNERS[$owner ?? throw new \LogicException("{$code} needs an owner")];

        return $accounts->forOwner($code, $type, $id);
    }

    public static function balance(string $accountId, ?Connection $db = null): int
    {
        return (int) ($db ?? DB::connection())->table('ledger_balances')->where('account_id', $accountId)->value('balance');
    }

    /**
     * RefreshDatabase never commits, so a DEFERRED trigger would never run in a test. This makes every
     * pending deferred check run now, exactly as it would at COMMIT.
     */
    public static function runCommitChecksNow(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }

    /**
     * Runs only the kit's own commit checks (balanced lines and entries). For tests that post T2000 lines with no
     * token lot behind them: the token book check (plan-WP-05 decision 6, R1) refuses those at COMMIT, and is
     * proven on its own in tests/Feature/Schema/TokenBookTest.php.
     */
    public static function runLedgerChecksNow(): void
    {
        DB::statement('SET CONSTRAINTS journal_lines_balanced, journal_entries_balanced IMMEDIATE');
    }

    /**
     * A second connection to the same test database, outside the test transaction, that really commits.
     * The test must not touch the ledger tables on the default connection while using it, or the two
     * connections of this one process could wait on each other.
     */
    public static function separateConnection(string $name): Connection
    {
        config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
        DB::purge($name);

        return DB::connection($name);
    }
}
