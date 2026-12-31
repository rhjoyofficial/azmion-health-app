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
 * No table is skipped: the framework tables (users, failed_jobs, personal_access_tokens) follow the convention too.
 * Add a table here only with its reason.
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

/*
 * More spec/02 section 1 conventions, added in WP-03 and run over EVERY table, so WP-04 and WP-05 inherit them.
 * Laravel and queue framework tables are named where a rule cannot apply to them, each with its reason.
 */
const SCHEMA_FRAMEWORK_TABLES = [
    // Laravel's own tables: their keys are set by the framework (string session ids, bigint job ids, cache keys).
    // password_reset_tokens and passkeys left with the starter sign-in (plan-WP-07, migration 2026_12_15_002000).
    'migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions', 'personal_access_tokens',
];

/** @return list<string> */
function schemaAppTables(): array
{
    return array_map(
        fn (object $row): string => $row->tablename,
        DB::select(
            "SELECT c.relname AS tablename FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p') AND NOT c.relispartition
               AND c.relname <> ALL (?::text[])
             ORDER BY 1",
            ['{'.implode(',', SCHEMA_FRAMEWORK_TABLES).'}'],
        ),
    );
}

it('keys every app table by a uuid id made by uuidv7(), or by a composite key named in the spec', function (): void {
    // Tables whose spec key is not an id: a composite key (spec/02) or a natural key built by the WP-02 kit.
    $compositeKeys = [
        'role_permissions', // PK (role_id, permission_id)
        'doctor_specialities', // PK (doctor_id, speciality_id)
        'ledger_balances', // one row per ledger account, keyed by account_id (WP-02)
        'setting_definitions', // keyed by the setting key (WP-02)
        'invoice_number_counters', // PK (kind, year): one counter row per number series (plan-WP-04 decision 9)
        'doctor_daily_stats', // PK (doctor_id, day) (spec/02 M10, plan-WP-05 decision 16)
        'daily_metrics', // PK (day, metric, dimension) (spec/02 M11, plan-WP-05 decision 16)
        'staff_profiles', // PK user_id: one profile per staff or partner account (plan-WP-09 decision 35)
        'cms_entry_topics', // PK (entry_id, topic_id): the topics of a post (plan-WP-10 decision 22a)
        'doctor_calendars', // PK doctor_id: one meeting point per doctor (plan-WP-11 decision 31)
        'health_video_upload_pieces', // PK (upload_id, number): the same piece sent twice is one piece (plan-WP-23, 023010)
        'notice_keys', // PK key: a notice that may go out once has one key (plan-WP-15, 015005)
        'sms_day_pots', // PK (day, pot): the SMS parts of a day (plan-WP-15, 015005)
        'doctor_ratings', // PK doctor_id: one public number per doctor (plan-WP-15, 015030)
        'ingredient_names', // PK name: another name belongs to one content (plan-WP-17, 017000)
        'medicine_ingredients', // PK (medicine_id, ingredient_id): what a medicine holds (plan-WP-17, 017000)
        'medicine_batch_members', // PK (batch_id, medicine_id): which medicines a list has (plan-WP-17, 017000)
        'prescription_item_ingredients', // PK (item_id, ingredient_id): what a line holds (plan-WP-17, 017010)
        'alarm_phones', // PK phone_hash: a phone of the alarm stands there once (plan-WP-15, 015020)
        'ai_usage_days', // PK (day, capability, vendor_id): what the AI did and cost on a day (plan-WP-20, 020000)
        'prescription_private_warnings', // PK warning_id: the part of one warning that only this doctor sees (plan-WP-17, 017020)
        'call_look_state', // PK node: one row per call server (plan-WP-16, 016000)
    ];
    $problems = [];

    foreach (schemaAppTables() as $table) {
        $id = DB::selectOne(
            "SELECT udt_name, column_default FROM information_schema.columns
             WHERE table_schema = 'public' AND table_name = ? AND column_name = 'id'",
            [$table],
        );

        if ($id === null) {
            if (! in_array($table, $compositeKeys, true)) {
                $problems[] = "{$table}: no id column";
            }
        } elseif ($id->udt_name !== 'uuid' || ! str_contains((string) $id->column_default, 'uuidv7()')) {
            $problems[] = "{$table}.id: {$id->udt_name} default ".($id->column_default ?? 'none');
        }
    }

    expect($problems)->toBe([]);
});

it('indexes every foreign key column (as the first column of some index)', function (): void {
    $missing = DB::select(
        "SELECT c.conrelid::regclass::text AS table_name, a.attname AS column_name
         FROM pg_constraint c
         JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = c.conkey[1]
         JOIN pg_class t ON t.oid = c.conrelid
         WHERE c.contype = 'f' AND NOT t.relispartition AND t.relnamespace = 'public'::regnamespace
           AND NOT EXISTS (
               SELECT 1 FROM pg_index i WHERE i.indrelid = c.conrelid AND i.indkey[0] = c.conkey[1]
           )
         ORDER BY 1, 2",
    );

    expect(array_map(fn (object $r): string => "{$r->table_name}.{$r->column_name}", $missing))->toBe([]);
});

/*
 * numeric columns spec/02 asks for that are NOT money (plan-WP-04 decision 11): dose marks (0.5 tablet), lab values
 * and their ranges, map coordinates. Money stays bigint whole taka everywhere.
 */
const SCHEMA_NUMERIC_NOT_MONEY = [
    'prescription_items.dose_morning', 'prescription_items.dose_noon', 'prescription_items.dose_night',
    'prescription_items.dose_amount', 'prescription_items.max_per_day',
    'observations.value_num', 'observations.ref_low', 'observations.ref_high',
    'critical_value_rules.low_critical', 'critical_value_rules.high_critical', 'observation_types.plausible_min', 'observation_types.plausible_max',
    'hospitals.lat', 'hospitals.lng',
];

/*
 * Signed taka columns: a line that is a charge (positive) or a discount (negative), a gateway settlement row that
 * may carry a refund or chargeback as a negative amount, and the fee difference of an emergency pass (new minus old
 * list fee: negative when the new doctor is cheaper; spec/02 M10, plan-WP-05 decision 11).
 * Every other *_taka column has a >= 0 (or > 0) CHECK.
 */
const SCHEMA_SIGNED_TAKA = [
    'checkout_lines.amount_taka', 'invoice_lines.amount_taka', 'settlement_rows.amount_taka',
    'booking_interventions.fee_difference_taka',
];

/*
 * Columns whose name ends in _taka but that hold no money: a rate of tokens per whole taka paid (spec/02 M14
 * token_earn_rules, integer as the spec says; its own CHECK keeps it >= 0).
 */
const SCHEMA_TAKA_NAMED_NOT_MONEY = ['token_earn_rules.tokens_per_taka'];

it('stores money as bigint whole taka with a >= 0 CHECK, and has no float, real or numeric column', function (): void {
    $problems = [];

    $columns = DB::select(
        "SELECT table_name, column_name, udt_name FROM information_schema.columns
         WHERE table_schema = 'public' AND (column_name LIKE '%\\_taka' OR udt_name IN ('float4', 'float8', 'numeric', 'money'))",
    );

    foreach ($columns as $column) {
        $name = "{$column->table_name}.{$column->column_name}";
        if (in_array($name, SCHEMA_TAKA_NAMED_NOT_MONEY, true) && $column->udt_name === 'int4') {
            continue;
        }
        $numericAllowed = $column->udt_name === 'numeric' && in_array($name, SCHEMA_NUMERIC_NOT_MONEY, true)
            && ! str_ends_with($column->column_name, '_taka');
        if ($numericAllowed) {
            continue;
        }
        if (in_array($column->udt_name, ['float4', 'float8', 'numeric', 'money'], true)) {
            $problems[] = "{$name}: {$column->udt_name} is not allowed";

            continue;
        }
        if ($column->udt_name !== 'int8') {
            $problems[] = "{$column->table_name}.{$column->column_name}: money must be bigint";

            continue;
        }
        if (in_array($name, SCHEMA_SIGNED_TAKA, true)) {
            continue;
        }
        $check = DB::selectOne(
            "SELECT 1 FROM pg_constraint WHERE conrelid = ?::regclass AND contype = 'c'
               AND pg_get_constraintdef(oid) ~ ?",
            [$column->table_name, '\m'.$column->column_name.' >=? 0'],
        );
        if ($check === null) {
            $problems[] = "{$column->table_name}.{$column->column_name}: no CHECK (>= 0)";
        }
    }

    expect($problems)->toBe([]);
});

it('limits every status, kind and type column with a CHECK list', function (): void {
    // The list is a table the admin edits, held by a foreign key on its code (plan-WP-11 decision 15).
    $byForeignKey = ['doctor_credentials.type' => 'doctor_credentials_type_foreign'];
    $problems = [];

    $columns = DB::select(
        "SELECT table_name, column_name FROM information_schema.columns
         WHERE table_schema = 'public' AND column_name IN ('status', 'kind', 'type') AND udt_name = 'text'
           AND table_name <> ALL (?::text[])",
        ['{'.implode(',', SCHEMA_FRAMEWORK_TABLES).'}'],
    );

    foreach ($columns as $column) {
        $key = $byForeignKey["{$column->table_name}.{$column->column_name}"] ?? null;
        if ($key !== null && DB::selectOne("SELECT 1 FROM pg_constraint WHERE conrelid = ?::regclass AND contype = 'f' AND conname = ?", [$column->table_name, $key]) !== null) {
            continue;
        }
        $check = DB::selectOne(
            "SELECT 1 FROM pg_constraint WHERE conrelid = ?::regclass AND contype = 'c'
               AND pg_get_constraintdef(oid) ~ ?",
            [$column->table_name, '\m'.$column->column_name.'\M.*(= ANY|IN \()'],
        );
        if ($check === null) {
            $problems[] = "{$column->table_name}.{$column->column_name}";
        }
    }

    expect($problems)->toBe([]);
});

it('keeps encrypted values in text *_enc columns and blind indexes in bytea *_hash columns', function (): void {
    // Hashes of a secret the user types (PIN, one-time code, invite code) are password hashes (argon2 / bcrypt text),
    // not blind indexes: spec/02 types them text.
    $passwordHashes = ['users.pin_hash', 'otp_codes.code_hash', 'caregiver_links.invite_code_hash'];
    $problems = [];

    $columns = DB::select(
        "SELECT table_name, column_name, udt_name FROM information_schema.columns
         WHERE table_schema = 'public' AND (column_name LIKE '%\\_enc' OR column_name LIKE '%\\_hash')",
    );

    foreach ($columns as $column) {
        $name = "{$column->table_name}.{$column->column_name}";
        $want = str_ends_with($column->column_name, '_enc') || in_array($name, $passwordHashes, true) ? 'text' : 'bytea';
        if ($column->udt_name !== $want) {
            $problems[] = "{$name}: {$column->udt_name}, want {$want}";
        }
    }

    expect($problems)->toBe([]);
});
