<?php

declare(strict_types=1);

namespace App\Core\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * The database moves a row's version, so no writer can forget to (shared base of WP-08 and WP-09, piece 6;
 * independent verification, finding C-1).
 *
 * The version behind App\Core\Http\ETag is the row's `updated_at`. ETag::touch() moves it, but nothing made a
 * writer call touch(): a query-builder write that left `updated_at` alone, or set it from Carbon (whole seconds),
 * kept the old version, and a save from an older page then wrote over that change without a word.
 *
 * A migration calls `RowVersion::guard('<table>')` for every table whose rows carry a version. That puts the
 * trigger `zz_row_version` on the table: BEFORE UPDATE, for each row that the statement really changes. When the
 * statement did not move `updated_at` forward itself (it left it alone, wrote the same time again, or set it
 * back), the trigger sets it to the database clock, and always at least one microsecond past the old value. So a
 * row never has a version again that it had before, whoever writes it and however.
 *
 * What does NOT move the version, on purpose: an UPDATE that changes nothing. ETag::check() locks the row with
 * one (`SET updated_at = updated_at`), and so does every place that locks a row before it computes a set version
 * (the person row for sharing, the user row for staff roles).
 *
 * The trigger is named to fire after every other BEFORE UPDATE trigger of the table (PostgreSQL fires them in the
 * order of their names), so it sees the row as it will be stored. `tests/Feature/Schema/RowVersionTest.php` fails
 * the gate when a table named in an ETag::check(), ETag::touch() or ETag::of() call has no such trigger, when the
 * trigger is switched off, or when another BEFORE UPDATE trigger sorts after it.
 */
final class RowVersion
{
    /** The trigger's name on every guarded table. It sorts after the house names (`<table>_..._guard`, `a_...`). */
    public const string TRIGGER = 'zz_row_version';

    /** The one trigger function all guarded tables share. */
    public const string FUNCTION = 'core_row_version';

    /** The function, written new by every guard(): migrate:fresh drops the tables and keeps the functions (CLAUDE.md). */
    private const string FUNCTION_SQL = <<<'SQL'
        CREATE OR REPLACE FUNCTION core_row_version() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            -- The statement changed the row and did not move updated_at forward itself.
            IF NEW.updated_at IS NULL OR NEW.updated_at <= OLD.updated_at THEN
                NEW.updated_at := greatest(clock_timestamp(), OLD.updated_at + interval '1 microsecond');
            END IF;
            RETURN NEW;
        END;
        $$;
        SQL;

    /** A table or column name this class will put into SQL: lower-case letters, digits and underscores only. */
    private const string NAME = '/\A[a-z][a-z0-9_]*\z/';

    /**
     * Guards the table: from now on every UPDATE that changes a row gives the row a new version.
     *
     * $columns narrows that to the named columns, for a table that is also written often for other reasons (a
     * sign-in that stamps a time on `users`): the trigger then fires only when one of these columns changes, so
     * the frequent write does not make an open form stale. It narrows only what the TRIGGER adds: a write that
     * sets `updated_at` itself (every Eloquent save does) still moves the version, so the frequent writer must
     * also leave `updated_at` alone (the query builder, or `Model::withoutTimestamps()`).
     *
     * Calling it again replaces the trigger (the newer call wins). A table with a generated column cannot be
     * guarded as a whole row (PostgreSQL refuses the trigger): name the columns.
     *
     * @param  list<string>  $columns  empty: any column
     *
     * @throws InvalidArgumentException for a name that is not a plain word, a table without `updated_at`, a column the table does not have
     */
    public static function guard(string $table, array $columns = []): void
    {
        self::plain($table);
        if (! Schema::hasColumn($table, 'updated_at')) {
            throw new InvalidArgumentException("RowVersion: there is no table {$table} with an updated_at column.");
        }
        foreach ($columns as $column) {
            self::plain($column);
            if (! Schema::hasColumn($table, $column)) {
                throw new InvalidArgumentException("RowVersion: {$table} has no column {$column}.");
            }
        }

        // The whole row is compared as stored (`*<>`), so a column type without an equality operator (json) is
        // fine. Named columns are compared as text for the same reason.
        $side = fn (string $row): string => implode(', ', array_map(fn (string $column): string => "{$row}.\"{$column}\"::text", $columns));
        $changed = $columns === [] ? 'OLD *<> NEW' : "({$side('OLD')}) IS DISTINCT FROM ({$side('NEW')})";

        DB::unprepared(self::FUNCTION_SQL);
        self::unguard($table);
        DB::statement(sprintf(
            'CREATE TRIGGER %s BEFORE UPDATE ON "%s" FOR EACH ROW WHEN (%s) EXECUTE FUNCTION %s()',
            self::TRIGGER, $table, $changed, self::FUNCTION,
        ));
    }

    /** Takes the guard off (the `down()` of the migration that put it on). The shared function stays. */
    public static function unguard(string $table): void
    {
        self::plain($table);
        DB::statement(sprintf('DROP TRIGGER IF EXISTS %s ON "%s"', self::TRIGGER, $table));
    }

    /** Is the table guarded now: does it carry the trigger, switched on? */
    public static function guards(string $table): bool
    {
        self::plain($table);

        // tgtype 19 = for each row (1), before (2), on update (16).
        return (int) DB::scalar(
            <<<'SQL'
                SELECT count(*) FROM pg_trigger t JOIN pg_proc p ON p.oid = t.tgfoid
                 WHERE t.tgrelid = to_regclass('public.' || quote_ident(?::text)) AND p.proname = ?
                   AND NOT t.tgisinternal AND t.tgenabled IN ('O', 'A') AND (t.tgtype & 19) = 19
                SQL,
            [$table, self::FUNCTION],
        ) > 0;
    }

    private static function plain(string $name): void
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new InvalidArgumentException('RowVersion takes plain table and column names (lower-case letters, digits, underscores).');
        }
    }
}
