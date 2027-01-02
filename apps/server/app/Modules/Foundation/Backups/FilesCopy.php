<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use App\Core\Files\Bucket;
use App\Core\Files\BucketDisks;
use App\Core\Files\Models\StoredFile;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Filesystem\Factory as Disks;
use Illuminate\Contracts\Filesystem\Filesystem;
use Throwable;

/**
 * Copies files as they lie in their store, still sealed, to the second place (plan-WP-25 decision 3). A file is never written over, so a
 * copy that only adds is as good as versions. A file that was deleted here goes from the second place when no copy of the database can
 * name it any more. What is made again or lives for days only is not copied.
 */
final readonly class FilesCopy
{
    /** @var list<Bucket> */
    public const array BUCKETS = [Bucket::Vault, Bucket::ClinicalDocs, Bucket::Recordings, Bucket::PublicMedia, Bucket::HealthVideos];

    /** The longest `retention.backups.days` may be, and a day: so far back a look for deleted files goes, also after the days were shortened. */
    private const int LONGEST_DAYS = 36;

    /** A row may be committed a while after the time that stands in it. */
    private const int LOOK_BACK_HOURS = 24;

    public function __construct(private BucketDisks $buckets, private Disks $disks) {}

    public static function path(StoredFile $file): string
    {
        return "files/{$file->bucket->value}/{$file->object_key}";
    }

    /**
     * @param  CarbonImmutable|null  $since  when the last run began that copied all
     * @param  (Closure(): void)|null  $moves  called before every file: the run is not dead
     * @return array{copied: int, missing: int}
     */
    public function add(?CarbonImmutable $since, ?Closure $moves = null): array
    {
        $done = ['copied' => 0, 'missing' => 0];
        $files = StoredFile::query()->whereIn('bucket', self::BUCKETS)->whereNull('deleted_at')
            ->when($since !== null, fn ($query) => $query->where('created_at', '>', $since?->subHours(self::LOOK_BACK_HOURS)));
        foreach ($files->lazyById(500) as $file) {
            $moves?->__invoke();
            if (! $this->place()->exists(self::path($file))) {
                $done[$this->copy($file) ? 'copied' : 'missing']++;
            }
        }

        return $done;
    }

    /**
     * @param  (Closure(): void)|null  $moves  called before every file
     * @return int how many went
     */
    public function removeDeleted(?CarbonImmutable $since, CarbonImmutable $now, int $keepDays, ?Closure $moves = null): int
    {
        $removed = 0;
        $files = StoredFile::query()->whereIn('bucket', self::BUCKETS)->where('deleted_at', '<', $now->subDays($keepDays))
            ->when($since !== null, fn ($query) => $query->where('deleted_at', '>', $since?->subDays(self::LONGEST_DAYS)));
        foreach ($files->lazyById(500) as $file) {
            $moves?->__invoke();
            if ($this->place()->exists(self::path($file)) && $this->place()->delete(self::path($file))) {
                $removed++;
            }
        }

        return $removed;
    }

    /** Under another name first: a copy that broke off must not look like a whole one. */
    private function copy(StoredFile $file): bool
    {
        $half = 'half/'.$file->id;
        try {
            $from = $this->buckets->of($file->bucket->value);
            $stream = $from->readStream($file->object_key);
            if (! is_resource($stream)) {
                return false;
            }
            $this->place()->writeStream($half, $stream);
            if ($this->place()->size($half) !== $from->size($file->object_key)) {
                return false;
            }

            return $this->place()->move($half, self::path($file));
        } catch (Throwable $away) {
            report($away);

            return false;
        } finally {
            if (isset($stream) && is_resource($stream)) {
                fclose($stream);
            }
            rescue(fn () => $this->place()->delete($half), report: false);
        }
    }

    private function place(): Filesystem
    {
        return $this->disks->disk((string) config('core.backup.outside_disk'));
    }
}
