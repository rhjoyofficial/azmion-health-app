<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The `export_jobs` rows of "my data" exports (plan-WP-08 decision 30). The table is Foundation's (spec/02), so Accounts
 * never uses its model (module rule): this class is the one place of Accounts that reads and writes it, by plain SQL.
 * Times are written with their microseconds (the query builder would drop them from a Carbon value).
 */
final class ExportJobs
{
    public const string KIND = 'my_data';

    private const string TIME = 'Y-m-d H:i:s.uP';

    public function __construct(private readonly Clock $clock) {}

    /** A queued export of one person, asked by $userId. @return string the job id */
    public function queue(string $personId, string $userId): string
    {
        $now = $this->clock->now();
        $id = (string) Str::uuid7($now);
        DB::table('export_jobs')->insert([
            'id' => $id, 'kind' => self::KIND, 'requested_by' => $userId, 'person_id' => $personId,
            'params' => json_encode(['sections' => 'all'], JSON_THROW_ON_ERROR), 'status' => 'queued',
            'created_at' => $now->format(self::TIME), 'updated_at' => $now->format(self::TIME),
        ]);

        return $id;
    }

    /** @return object{id: string, status: string, person_id: string, requested_by: string, file_id: ?string, expires_at: ?string, download_count: int}|null */
    public function find(?string $id): ?object
    {
        return $id === null ? null : ($this->many([$id])[$id] ?? null);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, object{id: string, status: string, person_id: string, requested_by: string, file_id: ?string, expires_at: ?string, download_count: int}>
     */
    public function many(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $found = [];
        $rows = DB::table('export_jobs')->where('kind', self::KIND)->whereIn('id', $ids)
            ->get(['id', 'status', 'person_id', 'requested_by', 'file_id', 'expires_at', 'download_count']);
        foreach ($rows as $row) {
            /** @var object{id: string, status: string, person_id: string, requested_by: string, file_id: ?string, expires_at: ?string, download_count: int} $row */
            $found[$row->id] = $row;
        }

        return $found;
    }

    /** The job takes a waiting export: queued (or running, a retry) becomes running. False when it is no longer wanted. */
    public function start(string $id): bool
    {
        return $this->move($id, ['queued', 'running'], ['status' => 'running']);
    }

    /** A waiting export ends without a file: `expired` (no longer wanted) or `failed` (the job gave up). False when it was not waiting. */
    public function stop(string $id, string $status): bool
    {
        return $this->move($id, ['queued', 'running'], ['status' => $status]);
    }

    /**
     * The file is stored: the running export becomes ready until $expiresAt.
     *
     * @param  array{valid: bool, checked: int, errors: list<string>}  $shapeCheck
     */
    public function ready(string $id, string $fileId, int $rows, array $shapeCheck, CarbonImmutable $expiresAt): bool
    {
        return $this->move($id, ['running'], [
            'status' => 'ready', 'file_id' => $fileId, 'row_count' => $rows, 'download_count' => 0,
            'fhir_validation' => json_encode($shapeCheck, JSON_THROW_ON_ERROR), 'expires_at' => $expiresAt->format(self::TIME),
        ]);
    }

    /**
     * @param  list<string>  $from
     * @param  array<string, mixed>  $to
     */
    private function move(string $id, array $from, array $to): bool
    {
        return DB::table('export_jobs')->where('kind', self::KIND)->where('id', $id)->whereIn('status', $from)
            ->update([...$to, 'updated_at' => $this->clock->now()->format(self::TIME)]) === 1;
    }

    /**
     * What a page or the app shows of an export: a file past its hour reads as expired before the hourly job has said so.
     *
     * @param  object{status: string, expires_at: ?string, download_count: int}  $job
     * @return array{status: string, expiresAt: ?CarbonImmutable, downloadsLeft: int}
     */
    public function view(object $job, int $maxDownloads): array
    {
        $expiresAt = $job->expires_at === null ? null : CarbonImmutable::parse($job->expires_at)->utc();
        $status = $job->status === 'ready' && $expiresAt !== null && ! $expiresAt->greaterThan($this->clock->now()) ? 'expired' : $job->status;

        return ['status' => $status, 'expiresAt' => $expiresAt, 'downloadsLeft' => max(0, $maxDownloads - $job->download_count)];
    }
}
