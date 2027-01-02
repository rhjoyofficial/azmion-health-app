<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Keeps the monthly partitions of the partitioned tables ready (spec/02 "PARTITIONED monthly", F7).
 * One partition per calendar month in UTC, named <table>_YYYY_MM, bounds [first of month, first of next month).
 * Idempotent: an existing partition is left alone. There is deliberately no DEFAULT partition (see the audit migration).
 * Row triggers and indexes of the parent are cloned onto each partition by PostgreSQL; statement triggers are not,
 * so every partition made here gets its own BEFORE TRUNCATE refusal (TRUNCATE audit_logs_2027_01 would otherwise
 * empty a month of an append-only log). Old months leave only by DETACH + DROP.
 */
final class Partitions
{
    private const NAME = '/^[a-z_][a-z0-9_]{0,50}$/';

    private const string LOCK_NOT_AVAILABLE = '55P03';

    public function __construct(private readonly Clock $clock) {}

    /**
     * Every table in config core.partitions.tables: this month and the months ahead (the scheduled run).
     *
     * Only the owner of a table can make its months. On a server the app is not: there it makes none, and firstMissing() says what is short.
     *
     * @return list<string> names of the partitions created now
     */
    public function ensureAll(?int $monthsAhead = null): array
    {
        $now = $this->clock->now();
        $until = $now->addMonthsNoOverflow($monthsAhead ?? config()->integer('core.partitions.months_ahead'));

        $created = [];
        foreach ($this->tables() as $table) {
            $this->assertPartitioned($table);
            if ($this->ownsTable($table)) {
                array_push($created, ...$this->ensure($table, $now, $until));
            }
        }

        return $created;
    }

    /**
     * Of every table in config core.partitions.tables that is short: the first month that is not there, from this month on.
     *
     * @return list<string> names of partitions, at most one for each table
     */
    public function firstMissing(int $monthsAhead): array
    {
        $there = DB::table('pg_inherits as i')
            ->join('pg_class as part', 'part.oid', '=', 'i.inhrelid')
            ->join('pg_class as whole', 'whole.oid', '=', 'i.inhparent')
            ->whereIn('whole.relname', $this->tables())
            ->pluck('part.relname')->all();
        $month = $this->clock->now()->utc()->startOfMonth();

        $missing = [];
        foreach ($this->tables() as $table) {
            for ($ahead = 0; $ahead <= $monthsAhead; $ahead++) {
                $name = self::nameFor($table, $month->addMonthsNoOverflow($ahead));
                if (! in_array($name, $there, true)) {
                    $missing[] = $name;
                    break;
                }
            }
        }

        return $missing;
    }

    /**
     * From core.partitions.first_month (no row can be older than the product) through the months ahead.
     * Used by the migration that creates the table, so a test clock set anywhere in that range finds its month.
     *
     * @return list<string>
     */
    public function ensureFromFirstMonth(string $table): array
    {
        $now = $this->clock->now();
        $first = CarbonImmutable::parse((string) config('core.partitions.first_month').'-01', 'UTC');

        return $this->ensure($table, $first->min($now), $now->addMonthsNoOverflow((int) config('core.partitions.months_ahead')));
    }

    /**
     * Every month from the month of $from through the month of $to.
     *
     * @return list<string> names of the partitions created now
     */
    public function ensure(string $table, CarbonInterface $from, CarbonInterface $to): array
    {
        $this->assertPartitioned($table);

        $month = CarbonImmutable::instance($from)->utc()->startOfMonth();
        $last = CarbonImmutable::instance($to)->utc()->startOfMonth();
        if ($month->greaterThan($last)) {
            throw new InvalidArgumentException('partition range ends before it starts');
        }

        $created = [];
        for (; $month->lessThanOrEqualTo($last); $month = $month->addMonthNoOverflow()) {
            $name = self::nameFor($table, $month);

            if (DB::selectOne('SELECT to_regclass(?) AS found', [$name])->found !== null) {
                continue;
            }

            // One transaction: a partition never exists without its trigger (a later run skips existing partitions).
            DB::transaction(function () use ($name, $table, $month): void {
                DB::statement(sprintf(
                    'CREATE TABLE "%s" PARTITION OF "%s" FOR VALUES FROM (\'%s\') TO (\'%s\')',
                    $name,
                    $table,
                    $month->format('Y-m-d 00:00:00+00'),
                    $month->addMonthNoOverflow()->format('Y-m-d 00:00:00+00'),
                ));
                DB::statement(sprintf(
                    'CREATE TRIGGER no_truncate BEFORE TRUNCATE ON "%s" FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change()',
                    $name,
                ));
            });
            $created[] = $name;
        }

        return $created;
    }

    /**
     * Every month of the table that was wholly over at $before and holds no row leaves by DETACH + DROP. Deleting the rows is the work
     * of whoever owns the table; a month with one row that stays, stays.
     *
     * Both steps need the table for themselves for a moment. A run that does not get it within two seconds leaves the month for the
     * next night, so that nobody who writes meanwhile waits longer than that behind it.
     *
     * Only the owner of a table can do it. On a server the app is not (infra/server/postgres/runtime-account.sql): there an empty month stays,
     * which costs nothing.
     *
     * @return list<string> names of the partitions dropped now
     */
    public function dropEmptyBefore(string $table, CarbonInterface $before): array
    {
        $this->assertPartitioned($table);
        if (! $this->ownsTable($table)) {
            return [];
        }

        $dropped = [];
        foreach (DB::select('SELECT c.relname AS name FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid WHERE i.inhparent = ?::regclass ORDER BY c.relname', [$table]) as $partition) {
            // Only what ensure() named; anything else was made by hand and is not ours to drop.
            if (preg_match('/^'.$table.'_(\d{4})_(\d{2})$/', $partition->name, $month) !== 1) {
                continue;
            }
            $isOver = CarbonImmutable::create((int) $month[1], (int) $month[2], 1, 0, 0, 0, 'UTC')->addMonthNoOverflow()->lessThanOrEqualTo($before);
            if ($isOver && ! $this->hasRows($partition->name) && $this->drop($table, $partition->name)) {
                $dropped[] = $partition->name;
            }
        }

        return $dropped;
    }

    /** @return list<string> */
    private function tables(): array
    {
        return array_map(strval(...), array_keys(config()->array('core.partitions.tables')));
    }

    private function ownsTable(string $table): bool
    {
        return (bool) DB::scalar("SELECT pg_has_role(current_user, relowner, 'USAGE') FROM pg_class WHERE oid = ?::regclass", [$table]);
    }

    private function hasRows(string $partition): bool
    {
        return (bool) DB::scalar(sprintf('SELECT EXISTS (SELECT 1 FROM "%s")', $partition));
    }

    private function drop(string $table, string $partition): bool
    {
        try {
            return DB::transaction(function () use ($table, $partition): bool {
                DB::statement("SET LOCAL lock_timeout = '2s'");
                // The table first, as every INSERT takes them; then nobody can write into the month while it is looked at once more.
                DB::statement(sprintf('LOCK TABLE ONLY "%s" IN ACCESS EXCLUSIVE MODE', $table));
                DB::statement(sprintf('LOCK TABLE "%s" IN ACCESS EXCLUSIVE MODE', $partition));
                $isEmpty = ! $this->hasRows($partition);
                if ($isEmpty) {
                    DB::statement(sprintf('ALTER TABLE "%s" DETACH PARTITION "%s"', $table, $partition));
                    DB::statement(sprintf('DROP TABLE "%s"', $partition));
                }
                DB::statement('SET LOCAL lock_timeout TO DEFAULT');

                return $isEmpty;
            });
        } catch (QueryException $fault) {
            if ($fault->getCode() !== self::LOCK_NOT_AVAILABLE) {
                throw $fault;
            }

            return false;
        }
    }

    public static function nameFor(string $table, CarbonInterface $month): string
    {
        return $table.'_'.CarbonImmutable::instance($month)->utc()->format('Y_m');
    }

    private function assertPartitioned(string $table): void
    {
        if (preg_match(self::NAME, $table) !== 1) {
            throw new InvalidArgumentException("not a valid table name: {$table}");
        }

        $isPartitioned = DB::selectOne(
            "SELECT 1 AS yes FROM pg_partitioned_table p JOIN pg_class c ON c.oid = p.partrelid
             WHERE c.relname = ? AND c.relnamespace = 'public'::regnamespace",
            [$table],
        );

        if ($isPartitioned === null) {
            throw new InvalidArgumentException("{$table} is not a partitioned table");
        }
    }
}
