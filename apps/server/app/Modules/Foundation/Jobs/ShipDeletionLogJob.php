<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Jobs;

use App\Modules\Foundation\Backups\OutsideLog;
use App\Modules\Foundation\Backups\OutsideLogBroken;
use App\Modules\Foundation\Backups\RestoreDoor;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Every hour: what was deleted since the last file goes out of the database (plan-WP-25 decision 13), also when it was nothing. The time
 * is that of the database, because it writes `created_at`. A file that lies there already and follows our last one is taken into
 * the list: a run wrote it and broke afterwards. Not when it tells of deletions this database does not know: then it came back from a copy,
 * and `restore:replay` has to come first.
 */
final class ShipDeletionLogJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 600];

    public function handle(OutsideLog $outside, RestoreDoor $door): void
    {
        // Also stops when a file is missing, or when the folder is empty although we wrote there: nothing is begun anew on a disk that is not in its place.
        if ($door->cameBack()) {
            throw new OutsideLogBroken('this database came back from a copy: restore:replay comes first');
        }
        DB::transaction(function () use ($outside): void {
            // One at a time; UNIQUE (number) is the second guard.
            DB::select("SELECT pg_advisory_xact_lock(hashtext('deletion_shipments'))");
            /** @var object{number: int, until: string, sha256: string}|null $last */
            $last = DB::table('deletion_shipments')->orderByDesc('number')->first(['number', 'until', 'sha256']);
            $number = $last === null ? 1 : $last->number + 1;
            $previous = $last?->sha256;
            $from = $last?->until;
            while ($outside->has($number)) {
                $there = $outside->read($number);
                if ($there['previous'] !== $previous) {
                    throw OutsideLogBroken::because($number, 'the file follows another one than ours');
                }
                $from = $there['until']->format('Y-m-d H:i:s.uP');
                $this->note($number, $from, count($there['lines']), $there['sha256'], $previous);
                [$number, $previous] = [$number + 1, $there['sha256']];
            }

            $until = (string) DB::scalar('SELECT clock_timestamp()');
            $lines = $this->lines($from, $until);
            $this->note($number, $until, count($lines), $outside->write($number, CarbonImmutable::parse($until), $previous, $lines), $previous);
        });
    }

    /** @return list<array<string, mixed>> */
    private function lines(?string $from, string $until): array
    {
        $rows = DB::table('deletion_logs')->where('created_at', '<=', $until)
            ->when($from !== null, fn ($query) => $query->where('created_at', '>', CarbonImmutable::parse((string) $from)->subMinutes(OutsideLog::LOOK_BACK_MINUTES)->format('Y-m-d H:i:s.uP')))
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'data_type', 'record_id', 'person_id', 'method', 'trigger', 'rule_key', 'rule_value', 'files_deleted', 'job_run_id', 'deleted_at']);

        return array_values($rows->map(static fn (stdClass $row): array => [
            'id' => $row->id, 'type' => $row->data_type, 'record' => $row->record_id, 'person' => $row->person_id,
            'method' => $row->method, 'trigger' => $row->trigger, 'rule' => $row->rule_key, 'value' => $row->rule_value, 'files' => $row->files_deleted, 'run' => $row->job_run_id,
            'at' => CarbonImmutable::parse($row->deleted_at)->utc()->format('Y-m-d\TH:i:s.u\Z'),
        ])->all());
    }

    private function note(int $number, string $until, int $rows, string $hash, ?string $previous): void
    {
        DB::table('deletion_shipments')->insert(['number' => $number, 'until' => $until, 'rows' => $rows, 'sha256' => $hash, 'previous_sha256' => $previous]);
    }
}
