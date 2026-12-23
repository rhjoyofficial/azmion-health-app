<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Files\Bucket;
use App\Core\Files\Models\StoredFile;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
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

    /** How long one try may last (ExportDataJob::$timeout): a running export older than this has lost its worker. */
    public const int TRY_SECONDS = 300;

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

    /**
     * A try takes the export: a queued one, or a running one nobody has touched for longer than a try may last (its worker
     * died). One conditional UPDATE, so two deliveries of one job never both build it. False while another try runs.
     */
    public function start(string $id): bool
    {
        $now = $this->clock->now();

        return DB::table('export_jobs')->where('id', $id)->where('kind', self::KIND)
            ->where(fn (QueryBuilder $row) => $row->where('status', 'queued')->orWhere(fn (QueryBuilder $row) => $row->where('status', 'running')
                ->where('updated_at', '<', $now->subSeconds(self::TRY_SECONDS)->format(self::TIME))))
            ->update(['status' => 'running', 'updated_at' => $now->format(self::TIME)]) === 1;
    }

    /** A try ended with an error: the export waits again, so that the next try may take it at once. */
    public function waitAgain(string $id): void
    {
        $this->move($id, ['running'], ['status' => 'queued']);
    }

    /** A waiting export ends without a file: `expired` (no longer wanted) or `failed` (the job gave up). False when it was not waiting. */
    public function stop(string $id, string $status): bool
    {
        return $this->move($id, ['queued', 'running'], ['status' => $status]);
    }

    /** Its request was closed because the asker may ask no more: whatever it waited for, it ends without a file. */
    public function drop(string $id): void
    {
        $this->move($id, ['queued', 'running', 'failed'], ['status' => 'expired']);
    }

    /**
     * An export operations may start again while its request is open: a failed one, and one that ended without a file
     * because the login of the asker was locked.
     *
     * @param  object{status: string, file_id: ?string}|null  $job
     */
    public static function restartable(?object $job): bool
    {
        return $job !== null && $job->file_id === null && in_array($job->status, ['failed', 'expired'], true);
    }

    /** Operations ask for such an export again (AD-23). False when it is none. */
    public function requeue(string $id): bool
    {
        return self::restartable($this->find($id)) && $this->move($id, ['failed', 'expired'], ['status' => 'queued']);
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
     * Takes one download: ready, not past its hour, below $max. One conditional UPDATE, so two downloads racing for the
     * last one never both pass. @return int|null the new count, or null when there was none left to take
     */
    public function takeDownload(string $id, int $max): ?int
    {
        $now = $this->clock->now()->format(self::TIME);
        $row = DB::selectOne("UPDATE export_jobs SET download_count = download_count + 1, updated_at = ?
            WHERE id = ? AND kind = ? AND status = 'ready' AND download_count < ? AND expires_at > ? RETURNING download_count", [$now, $id, self::KIND, $max, $now], false);

        return $row === null ? null : (int) $row->download_count;
    }

    /** Every ready export past its hour becomes expired. @return int how many */
    public function expireReady(CarbonImmutable $now): int
    {
        return DB::table('export_jobs')->where('kind', self::KIND)->where('status', 'ready')->where('expires_at', '<=', $now->format(self::TIME))
            ->update(['status' => 'expired', 'updated_at' => $now->format(self::TIME)]);
    }

    /**
     * Exports made at or before $before whose file is still there, by id from $after on.
     *
     * @return list<object{id: string, person_id: ?string, file_id: ?string}>
     */
    public function withFileOlderThan(CarbonImmutable $before, int $limit, ?string $after): array
    {
        /** @var list<object{id: string, person_id: ?string, file_id: ?string}> $rows */
        $rows = DB::table('export_jobs as j')->join('files as f', 'f.id', '=', 'j.file_id')->where('j.kind', self::KIND)->whereNull('f.deleted_at')
            ->where('j.created_at', '<=', $before->format(self::TIME))->when($after !== null, fn ($query) => $query->where('j.id', '>', $after))
            ->orderBy('j.id')->limit($limit)->get(['j.id', 'j.person_id', 'j.file_id'])->all();

        return $rows;
    }

    /**
     * Live files of this export that it does not name: what a worker left that was stopped between storing the file and
     * naming it (the object key holds the id of the export). A further try deletes them first.
     *
     * @return list<StoredFile>
     */
    public function leftovers(string $id): array
    {
        return array_values($this->unnamedFiles()->where('object_key', 'like', "exports/{$id}/%")->orderBy('id')->get()->all());
    }

    /**
     * Live files in the exports bucket, stored at or before $before, that no export of any kind names: nobody can take
     * them and no other rule would find them again.
     *
     * @return list<StoredFile>
     */
    public function unnamedOlderThan(CarbonImmutable $before, int $limit, ?string $after): array
    {
        return array_values($this->unnamedFiles()->where('created_at', '<=', $before->format(self::TIME))->when($after !== null, fn (Builder $files) => $files->where('id', '>', $after))
            ->orderBy('id')->limit($limit)->get()->all());
    }

    /** @return Builder<StoredFile> */
    private function unnamedFiles(): Builder
    {
        return StoredFile::query()->where('bucket', Bucket::Exports)->whereNull('deleted_at')
            ->whereNotExists(fn (QueryBuilder $named) => $named->selectRaw('1')->from('export_jobs')->whereColumn('export_jobs.file_id', 'files.id'));
    }

    /** The person is erased (decision 33, R20): every export of them that waits, runs or can be fetched ends. @return int how many rows there are */
    public function endAllOf(string $personId): int
    {
        DB::table('export_jobs')->where('person_id', $personId)->whereIn('status', ['queued', 'running', 'ready'])
            ->update(['status' => 'expired', 'updated_at' => $this->clock->now()->format(self::TIME)]);

        return DB::table('export_jobs')->where('person_id', $personId)->count();
    }

    /**
     * Every export file of this person that is still there, also one no export names.
     *
     * @return list<string>
     */
    public function liveFilesOf(string $personId): array
    {
        return array_values(StoredFile::query()->whereNull('deleted_at')->where(fn (Builder $files) => $files
            ->whereIn('id', DB::table('export_jobs')->select('file_id')->where('person_id', $personId)->whereNotNull('file_id'))
            ->orWhere(fn (Builder $own) => $own->where('bucket', Bucket::Exports)->where('owner_person_id', $personId)))
            ->orderBy('id')->pluck('id')->map(strval(...))->all());
    }

    /** The file is about to be deleted by the retention rule: whatever the export said, it is expired now. */
    public function closeForRetention(string $id): void
    {
        $this->move($id, ['ready', 'expired'], ['status' => 'expired']);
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
