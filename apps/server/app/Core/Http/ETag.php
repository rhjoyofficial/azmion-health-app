<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Database\InTransaction;
use App\Core\Time\Clock;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * The version of a record, for "two people saved the same thing" (spec/05 1.7 ETAG; plan-WP-08 decision 8,
 * plan-WP-09 decision 53). The page gets the version with the record and sends it back with the save; a save whose
 * version is no longer the record's is refused with `StaleWrite` (the one `stale_write` answer).
 *
 * A row's version is a weak validator over the table name, the row key and `updated_at` in MICROSECONDS:
 * `W/"<first 32 hex of sha256("<table>:<key>:<microseconds since 1970>")>"`. It is made AND compared in SQL: a
 * time that went through Carbon and the query builder has lost its microseconds (CLAUDE.md), so it would either
 * never match or let two saves of one second both pass.
 *
 * The save, in every Action, inside ONE transaction with two attempts (`DB::transaction($work, 2)`):
 *   1. `ETag::check($table, $id, $sent)`: locks the row and refuses a stale version;
 *   2. the writes;
 *   3. `ETag::touch($table, $id)`: gives the row its new version (and returns it for the answer).
 * check() locks with a no-op UPDATE and never with SELECT ... FOR UPDATE: at REPEATABLE READ a lock-only read of
 * a row another transaction just changed fails too, but only the UPDATE is what every isolation level agrees on,
 * and its serialization failure (40001) is what the second attempt is for: it runs again, sees the new version and
 * is refused as stale. Comparing BEFORE the lock lets both saves through (StaleWriteRaceTest holds that proof).
 */
final class ETag
{
    /** A table or column name this class will put into SQL: lower-case letters, digits and underscores only. */
    private const string NAME = '/\A[a-z][a-z0-9_]*\z/';

    /** A version as a client may send it back: `W/"<32 hex>"`, `"<32 hex>"` or the bare 32 hex. Never `*`, never a list. */
    private const string SENT = '/\A(?|(?:W\/)?"([0-9a-f]{32})"|([0-9a-f]{32}))\z/';

    /**
     * The version of the row now, or null when there is no such row (or the id is not an id). For showing a
     * record; a save uses check().
     *
     * @param  string  $key  the key column, when it is not `id` (`staff_profiles.user_id`)
     */
    public static function of(string $table, string $id, ?string $connection = null, string $key = 'id'): ?string
    {
        [$from, $column] = self::names($table, $key);
        if (! Str::isUuid($id)) {
            return null;
        }

        $version = DB::connection($connection)->scalar(
            'SELECT '.self::versionSql($table, $column)." FROM {$from} WHERE {$column} = ?::uuid",
            [strtolower($id)],
        );

        return is_string($version) ? $version : null;
    }

    /**
     * The versions of many rows with one question, for a list.
     *
     * @param  list<string>  $ids
     * @return array<string, string> by id; an id without a row is missing
     */
    public static function ofMany(string $table, array $ids): array
    {
        [$from, $column] = self::names($table, 'id');
        if ($ids === []) {
            return [];
        }
        $rows = DB::select("SELECT {$column}::text AS id, ".self::versionSql($table, $column)." AS version FROM {$from} WHERE {$column} = ANY (?::uuid[])", ['{'.implode(',', array_filter($ids, Str::isUuid(...))).'}']);

        return array_map(strval(...), array_column($rows, 'version', 'id'));
    }

    /** The version of a saved model's row, read from the database (never from the model's own `updated_at`). */
    public static function forModel(Model $model): string
    {
        if (! $model->exists) {
            throw new LogicException('ETag::forModel() needs a saved model: an unsaved one has no row and no version.');
        }

        $key = $model->getKey();
        $version = is_string($key) ? self::of($model->getTable(), $key, $model->getConnectionName(), $model->getKeyName()) : null;

        // The row went away after the model was read: the record is not there any more.
        return $version ?? throw (new ModelNotFoundException)->setModel($model::class);
    }

    /**
     * Locks the row for this transaction and refuses the save when the version sent is not the row's: no version,
     * an old one, `*`, anything that is not a version, or a row that is gone. Returns the row's version.
     * Must run inside the transaction that then writes; outside one the lock would be gone at once.
     *
     * @throws StaleWrite
     * @throws LogicException when no transaction is open
     */
    public static function check(string $table, string $id, ?string $sent, ?string $connection = null, string $key = 'id'): string
    {
        [$from, $column] = self::names($table, $key);
        $db = self::insideTransaction($connection, 'check');
        $bare = self::bare($sent);

        if ($bare === null || ! Str::isUuid($id)) {
            throw new StaleWrite;
        }

        $version = self::versionSql($table, $column);
        // One statement: the no-op UPDATE takes the row lock (and waits for a save in flight), RETURNING reads the
        // row as locked, and the comparison happens right there.
        $rows = $db->select(
            "UPDATE {$from} SET updated_at = updated_at WHERE {$column} = ?::uuid RETURNING {$version} AS version, {$version} = ? AS fresh",
            [strtolower($id), 'W/"'.$bare.'"'],
        );

        if ($rows === [] || $rows[0]->fresh !== true) {
            throw new StaleWrite;
        }

        return (string) $rows[0]->version;
    }

    /**
     * Gives the row its new version after the writes of a save, and returns it. `updated_at` becomes the Clock's
     * time with its microseconds, and always at least one microsecond later than it was: two saves inside one
     * microsecond, a frozen clock or a clock set back still move the version.
     *
     * @throws StaleWrite when the row is gone
     * @throws LogicException when no transaction is open
     */
    public static function touch(string $table, string $id, ?string $connection = null, string $key = 'id'): string
    {
        [$from, $column] = self::names($table, $key);
        $db = self::insideTransaction($connection, 'touch');

        if (! Str::isUuid($id)) {
            throw new StaleWrite;
        }

        $rows = $db->select(
            "UPDATE {$from} SET updated_at = greatest(?::timestamptz, updated_at + interval '1 microsecond') WHERE {$column} = ?::uuid RETURNING "
                .self::versionSql($table, $column).' AS version',
            [app(Clock::class)->now()->format('Y-m-d H:i:s.uP'), strtolower($id)],
        );

        return $rows === [] ? throw new StaleWrite : (string) $rows[0]->version;
    }

    /**
     * The version of a set that is not one row (the live sharing grants of a person, the roles of a staff user):
     * one value for the same ids in any order, another as soon as an id comes or goes. The name says which set,
     * so the same ids under another name are another version. Compute it AFTER locking the row the set hangs on
     * (a no-op UPDATE of the person, of the user), then compare with matches().
     *
     * @param  array<array-key, string>  $ids
     */
    public static function ofSet(string $name, array $ids): string
    {
        $ids = array_values($ids);
        sort($ids, SORT_STRING);

        return 'W/"'.substr(hash('sha256', $name."\n".json_encode($ids, JSON_THROW_ON_ERROR)), 0, 32).'"';
    }

    /**
     * Is the version a client sent this version? The client may send it as it got it (`W/"..."`), as a strong tag
     * (`"..."`) or bare. Nothing else matches: not an empty value, not `*`, not a list, not another case.
     */
    public static function matches(?string $sent, string $current): bool
    {
        $bare = self::bare($sent);

        return $bare !== null && $bare === self::bare($current);
    }

    /**
     * The version this request sent: the `If-Match` header (API clients), else the `version` field (forms).
     * Null when there is none: an API route that requires the header answers 428 itself; check() refuses null.
     */
    public static function sent(Request $request): ?string
    {
        $header = $request->headers->get('If-Match');
        if (is_string($header) && $header !== '') {
            return $header;
        }

        $field = $request->input('version');

        return is_string($field) ? $field : null;
    }

    /** The 32 hex of a sent version, or null when it is not one. */
    private static function bare(?string $sent): ?string
    {
        // Blanks around it are let go (a header may carry them). trim() without a list would also take off NUL
        // and vertical tab, and a value with those is not a version.
        if ($sent === null || preg_match(self::SENT, trim($sent, " \t\r\n"), $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    /**
     * The quoted table and key column. Names come from code, never from a request, and are still held to plain
     * lower-case words so nothing else can ever reach the SQL.
     *
     * @return array{string, string}
     */
    private static function names(string $table, string $key): array
    {
        if (preg_match(self::NAME, $table) !== 1 || preg_match(self::NAME, $key) !== 1) {
            throw new InvalidArgumentException('ETag takes a plain table name and a plain key column name (lower-case letters, digits, underscores).');
        }

        return ['"'.$table.'"', '"'.$key.'"'];
    }

    /** The version of a row as SQL: the hash is made in the database, over updated_at in whole microseconds. */
    private static function versionSql(string $table, string $column): string
    {
        return "('W/\"' || substr(encode(sha256(convert_to('{$table}:' || {$column}::text || ':' || "
            ."((extract(epoch FROM updated_at) * 1000000)::bigint)::text, 'UTF8')), 'hex'), 1, 32) || '\"')";
    }

    private static function insideTransaction(?string $connection, string $method): ConnectionInterface
    {
        if (! InTransaction::isOpen($connection)) {
            throw new LogicException("ETag::{$method}() must run inside the transaction that saves the record.");
        }

        return DB::connection($connection);
    }
}
