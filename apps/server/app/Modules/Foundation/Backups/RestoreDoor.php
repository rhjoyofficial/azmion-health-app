<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use App\Core\Database\Casts\PgArray;
use App\Modules\Foundation\Models\BackupRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Notices that this database came back from a copy: the log outside knows deletions it has never heard of (plan-WP-25 decision 14). Looked at
 * every minute, so the app shuts itself even when the person who restored it forgot.
 */
final readonly class RestoreDoor
{
    public function __construct(private OutsideLog $outside) {}

    public function look(): DoorState
    {
        try {
            return $this->cameBack() ? DoorState::CameBack : DoorState::Open;
        } catch (OutsideLogBroken) {
            return DoorState::Broken;
        } catch (OutsideLogAway) {
            return DoorState::Away;
        }
    }

    /**
     * All is well with files without a gap up to our last one, that one as we wrote it, on the line of the running log we still write on; and beyond
     * it nothing but one file whose lines all stand here (a run that broke between its file and its row). Or a replay has settled what is beyond.
     *
     * @throws OutsideLogBroken
     * @throws OutsideLogAway
     */
    public function cameBack(): bool
    {
        $highest = $this->highestOfAWhole();
        $last = $this->last();
        $settled = $this->settled();
        if ($last !== null && $last->timeline !== self::timeline() && $settled === null) {
            return true;
        }
        $ours = max((int) $last?->number, (int) $settled);

        return $highest > $ours + 1 || ($highest === $ours + 1 && $this->unknown($this->outside->read($highest)['lines']) !== []);
    }

    /** The line of the running log this database writes on. Every database that comes back from a copy begins a new one. */
    public static function timeline(): string
    {
        return (string) DB::scalar('SELECT left(pg_walfile_name(pg_current_wal_lsn()), 8)');
    }

    /**
     * @return int the number of the last file outside; 0 when nothing was ever sent
     *
     * @throws OutsideLogBroken one is missing, or our last one is not as we wrote it
     * @throws OutsideLogAway
     */
    public function highestOfAWhole(): int
    {
        $numbers = $this->outside->numbers();
        $last = $this->last();
        if ($last !== null && $numbers === []) {
            throw new OutsideLogAway;
        }
        $missing = array_diff(range(1, max((int) end($numbers), (int) $last?->number, 1)), $numbers);
        if ($missing !== [] && ($last !== null || $numbers !== [])) {
            throw OutsideLogBroken::because((int) min($missing), 'the file is missing');
        }
        if ($last !== null && $this->outside->read($last->number)['sha256'] !== $last->sha256) {
            throw OutsideLogBroken::because($last->number, 'the file is not the one that was written');
        }

        return (int) end($numbers);
    }

    /**
     * What was deleted after the moment of the copy.
     *
     * @return list<array<string, mixed>>
     *
     * @throws OutsideLogBroken a file is missing or changed: what else is missing cannot be known
     * @throws OutsideLogAway
     */
    public function lost(): array
    {
        $this->highestOfAWhole();
        $lost = [];
        $from = DB::table('deletion_shipments')->max('until');
        foreach ($this->outside->since(is_string($from) ? CarbonImmutable::parse($from) : CarbonImmutable::createFromTimestamp(0)) as $line) {
            $lost[(string) $line['id']] = $line;
        }

        return $this->unknown(array_values($lost));
    }

    /** @return object{number: int, sha256: string, timeline: string}|null */
    private function last(): ?object
    {
        /** @var object{number: int, sha256: string, timeline: string}|null */
        return DB::table('deletion_shipments')->orderByDesc('number')->first(['number', 'sha256', 'timeline']);
    }

    /** Up to which file a replay on this line has settled everything; the next hour takes those files over. */
    private function settled(): ?int
    {
        $proof = BackupRun::query()->where('kind', BackupBook::REPLAY)->where('status', 'ok')->orderByDesc('started_at')->orderByDesc('id')->first()?->proof;

        return ($proof['timeline'] ?? null) === self::timeline() ? (int) ($proof['outside'] ?? 0) : null;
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
