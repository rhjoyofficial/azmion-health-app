<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
 * spec/02 conventions, checked on the migrated schema so a new migration cannot drift:
 * every time column is timestamptz (stored UTC) with PostgreSQL's full microsecond precision.
 * Laravel's timestampTz() / timestampsTz() default to precision 0 (whole seconds): always pass 6.
 * Precision 0 broke idempotency (a lock token rounded to the second never matched) and made a setting
 * changed "now" start up to half a second late (verifier, 12 Dec 2026).
 *
 * No table is skipped: the framework tables (users, password_reset_tokens, failed_jobs, passkeys,
 * personal_access_tokens) follow the convention too. Add a table here only with its reason.
 */
const SCHEMA_TIME_RULE_SKIPPED_TABLES = [];

/** @return list<object{table_name: string, column_name: string, data_type: string, datetime_precision: int|null}> */
function schemaTimeColumns(): array
{
    $skipped = SCHEMA_TIME_RULE_SKIPPED_TABLES === [] ? ['-'] : SCHEMA_TIME_RULE_SKIPPED_TABLES;

    return DB::select(
        "SELECT table_name, column_name, data_type, datetime_precision
         FROM information_schema.columns
         WHERE table_schema = 'public'
           AND data_type IN ('timestamp without time zone', 'timestamp with time zone')
           AND table_name <> ALL (?::text[])
         ORDER BY table_name, column_name",
        ['{'.implode(',', $skipped).'}'],
    );
}

it('stores every time column as timestamptz, never timestamp without time zone', function (): void {
    $naive = collect(schemaTimeColumns())
        ->where('data_type', 'timestamp without time zone')
        ->map(fn (object $c): string => "{$c->table_name}.{$c->column_name}")
        ->values()
        ->all();

    expect($naive)->toBe([]);
});

it('keeps microseconds in every timestamptz column (precision 6)', function (): void {
    $columns = collect(schemaTimeColumns())->where('data_type', 'timestamp with time zone');
    $rounded = $columns
        ->reject(fn (object $c): bool => (int) $c->datetime_precision === 6)
        ->map(fn (object $c): string => "{$c->table_name}.{$c->column_name} ({$c->datetime_precision})")
        ->values()
        ->all();

    expect($columns->count())->toBeGreaterThan(30)
        ->and($rounded)->toBe([]);
});
