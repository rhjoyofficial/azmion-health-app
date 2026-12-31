<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Q: what came in one time, for the numbers of a day and the reports (plan-WP-24 "Real queries"). Consults by their end have their index
 * since 2026_12_30 (consults_ended_index). A table with rows gets its index beside the work that goes on: CONCURRENTLY, which PostgreSQL
 * refuses inside a transaction. An index that such a build left half made is taken away first, so the migration can simply run again.
 */
return new class extends Migration
{
    private const array INDEXES = [
        'complaints_created_at_index' => ['complaints', '(created_at)'],
        'bookings_cancelled_at_index' => ['bookings', '(cancelled_at) WHERE cancelled_at IS NOT NULL'],
        'refunds_created_at_index' => ['refunds', '(created_at)'],
    ];

    public $withinTransaction = false;

    public function up(): void
    {
        foreach (self::INDEXES as $name => [$table, $on]) {
            $beside = DB::transactionLevel() === 0 && DB::table($table)->exists() ? 'CONCURRENTLY ' : '';
            DB::statement("DROP INDEX {$beside}IF EXISTS {$name}");
            DB::statement("CREATE INDEX {$beside}{$name} ON {$table} {$on}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("DROP INDEX IF EXISTS {$name}");
        }
    }
};
