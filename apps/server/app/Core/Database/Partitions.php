<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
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

    public function __construct(private readonly Clock $clock) {}

    /**
     * Every table in config core.partitions.tables: this month and the months ahead (the scheduled run).
     *
     * @return list<string> names of the partitions created now
     */
    public function ensureAll(?int $monthsAhead = null): array
    {
        $now = $this->clock->now();
        $until = $now->addMonthsNoOverflow($monthsAhead ?? (int) config('core.partitions.months_ahead'));
        /** @var array<string, string> $tables */
        $tables = config('core.partitions.tables', []);

        $created = [];
        foreach (array_keys($tables) as $table) {
            array_push($created, ...$this->ensure($table, $now, $until));
        }

        return $created;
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
