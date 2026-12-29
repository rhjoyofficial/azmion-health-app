<?php

declare(strict_types=1);

namespace App\Core\Settings;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use WeakMap;

/**
 * What SettingsService::readAhead() read, for the transaction that is open now and for nothing else. The rows are kept and not the
 * values: which one is in force is decided at each reading, by the clock and for the scope that asks.
 *
 * One object for the whole process (a singleton): the service has more than one instance (asSystem(), a job), and what one of them
 * writes all must forget. The memory belongs to a connection and to the level of the transaction that named it. It is gone
 * - when that level ends, by commit or rollback: a reading looks at the level first, because after a deadlock in an inner
 *   transaction Laravel lowers the level and sends no event;
 * - when a transaction begins at that level again, so an attempt that runs again starts empty;
 * - at any rollback, also to a savepoint; at every write of a setting (forget()).
 *
 * @phpstan-type Row array{type: string, id: string|null, from_us: int, action: string, value: mixed}
 * @phpstan-type Rows array{type: string, default: mixed, rows: list<Row>}
 */
final class TransactionSettings
{
    /** @var WeakMap<Connection, array{level: int, keys: array<string, array{levels: list<string>, rows: Rows}>}> */
    private WeakMap $named;

    /** @var WeakMap<Connection, true> the connections that tell us when a transaction begins */
    private WeakMap $watched;

    public function __construct(Dispatcher $events)
    {
        $this->named = new WeakMap;
        $this->watched = new WeakMap;
        $events->listen(TransactionRolledBack::class, function (TransactionRolledBack $event): void {
            unset($this->named[$event->connection]);
        });
    }

    /**
     * @param  array<string, Rows>  $rows  by key
     * @param  list<string>  $levels  the levels that were asked for, as TransactionSettings::level() writes them
     */
    public function remember(array $rows, array $levels): void
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() === 0) {
            return;
        }
        $this->watch($connection);
        $keys = $this->current($connection)['keys'] ?? [];
        foreach ($rows as $key => $found) {
            $keys[$key] = ['levels' => $levels, 'rows' => $found];
        }
        // All of it ends with the innermost level that named something: earlier than it must, never later.
        $this->named[$connection] = ['level' => $connection->transactionLevel(), 'keys' => $keys];
    }

    /**
     * The rows of a key when it was named with every one of these levels, else null: then the service asks for itself.
     *
     * @param  list<string>  $levels
     * @return Rows|null
     */
    public function rows(string $key, array $levels): ?array
    {
        $named = $this->current(DB::connection())['keys'][$key] ?? null;

        return $named !== null && array_diff($levels, $named['levels']) === [] ? $named['rows'] : null;
    }

    /** A setting was written, by whichever instance of the service. */
    public function forget(): void
    {
        $this->named = new WeakMap;
    }

    /** One level of a scope as text; ids are uuids, so the case of the letters says nothing. */
    public static function level(string $type, ?string $id): string
    {
        return $type.':'.strtolower((string) $id);
    }

    /** @return array{level: int, keys: array<string, array{levels: list<string>, rows: Rows}>}|null */
    private function current(Connection $connection): ?array
    {
        $named = $this->named[$connection] ?? null;
        if ($named !== null && $connection->transactionLevel() < $named['level']) {
            unset($this->named[$connection]);

            return null;
        }

        return $named;
    }

    private function watch(Connection $connection): void
    {
        if (isset($this->watched[$connection])) {
            return;
        }
        $this->watched[$connection] = true;
        // Called before the level goes up. A hook of the connection and no event: a test may fake the events.
        $connection->beforeStartingTransaction(function (Connection $starting): void {
            if ($starting->transactionLevel() < ($this->named[$starting]['level'] ?? 0)) {
                unset($this->named[$starting]);
            }
        });
    }
}
