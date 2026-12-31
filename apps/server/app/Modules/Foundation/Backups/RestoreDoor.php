<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use App\Core\Database\Casts\PgArray;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Notices that this database came back from a copy: the log outside knows deletions it has never heard of (plan-WP-25 decision 14). Looked at
 * every minute, so the app shuts itself even when the person who restored it forgot.
 */
final readonly class RestoreDoor
{
    public function __construct(private OutsideLog $outside) {}

    /** Two files ahead, or one with a line that is unknown here. One without is a run that broke between its file and its row. */
    public function isShut(): bool
    {
        $next = $this->next();

        return $this->outside->has($next) && ($this->outside->has($next + 1) || $this->unknown($this->outside->read($next)['lines']) !== []);
    }

    /**
     * What was deleted after the moment of the copy.
     *
     * @return list<array<string, mixed>>
     *
     * @throws OutsideLogBroken a file is missing or changed: what else is missing cannot be known
     */
    public function lost(): array
    {
        $lost = [];
        $from = DB::table('deletion_shipments')->max('until');
        foreach ($this->outside->since(is_string($from) ? CarbonImmutable::parse($from) : CarbonImmutable::createFromTimestamp(0)) as $line) {
            $lost[(string) $line['id']] = $line;
        }

        return $this->unknown(array_values($lost));
    }

    private function next(): int
    {
        return 1 + (int) DB::table('deletion_shipments')->max('number');
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function unknown(array $lines): array
    {
        $known = [];
        foreach (array_chunk($lines, 1000) as $some) {
            foreach (DB::select('SELECT id FROM deletion_logs WHERE id = ANY (?::uuid[])', [PgArray::literal(array_map(strval(...), array_column($some, 'id')))]) as $row) {
                $known[(string) data_get($row, 'id')] = true;
            }
        }

        return array_values(array_filter($lines, static fn (array $line): bool => ! isset($known[(string) $line['id']])));
    }
}
