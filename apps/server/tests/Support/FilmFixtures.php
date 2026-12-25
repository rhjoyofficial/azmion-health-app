<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\Casts\Bytea;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Time\Clock;
use App\Modules\Education\Jobs\CollectFilmJob;
use App\Modules\Education\Jobs\FetchFilmJob;
use App\Modules\Education\Jobs\StartFilmRunsJob;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Models\HealthVideoUpload;
use App\Modules\Education\Support\FilmOrder;
use App\Modules\Education\Support\VideoPromises;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

/**
 * The way of a film without the cutter (plan-WP-23 decisions 6 and 7): an upload that is whole, the steps of the jobs one by one, and
 * a stand-in that writes the signs and results the cutter would write. Real Garage S3, test buckets only.
 *
 * Queue::fake() first, then minute() is what the scheduler and the worker do in one minute.
 */
final class FilmFixtures
{
    /** Both versions and the cover as the real cutter made them of one film of six seconds (infra/local/film-cutter). */
    public const int SECONDS = 6;

    /** The film a doctor sends. What is in it does not matter to PHP, so it is short text. */
    public const string FILM = 'the bytes of a film as they came from the phone';

    public static function made(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__).'/Fixtures/films/'.$name);
    }

    /** A video whose upload is whole and waits for the cutter, in pieces of 10 bytes. @param array<string, mixed> $upload */
    public static function whole(HealthVideo $video, string $film = self::FILM, array $upload = [], int $piece = 10): HealthVideoRun
    {
        $promise = $video->publisher_type === 'company' ? ['wording_version' => VideoPromises::VERSION, 'promised_at' => now()->subHour()] : [];
        $row = VideoFixtures::upload($video, strlen($film), 'complete', ['piece_bytes' => $piece, ...$promise, ...$upload]);
        foreach (str_split($film, $piece) as $i => $bytes) {
            $file = app(FileStore::class)->storeGenerated(ObjectPath::healthVideoPiece($row->id, $i + 1), $bytes, 'application/octet-stream');
            DB::table('health_video_upload_pieces')->insert(['upload_id' => $row->id, 'number' => $i + 1, 'file_id' => $file->id,
                'size_bytes' => strlen($bytes), 'sha256' => Bytea::literal(hash('sha256', $bytes, true))]);
        }
        $video->update(['status' => 'processing', 'fail_code' => null]);

        return HealthVideoRun::query()->create(['video_id' => $video->id, 'status' => 'waiting'])->refresh();
    }

    public static function uploadOf(HealthVideo $video): HealthVideoUpload
    {
        return HealthVideoUpload::query()->where('video_id', $video->id)->orderByDesc('id')->firstOrFail();
    }

    /** The cutter has nothing to do, as it says every five seconds. */
    public static function idle(): void
    {
        file_put_contents(VideoFixtures::folder('signs').'/idle', "1\n");
        touch(VideoFixtures::folder('signs').'/idle', app(Clock::class)->now()->getTimestamp());
    }

    /** A sign of the cutter about this run. */
    public static function says(HealthVideoRun $run, string $sign, string $word = ''): void
    {
        if ($sign === 'started') {
            @unlink(VideoFixtures::folder('signs').'/idle');
        }
        file_put_contents(VideoFixtures::folder('signs')."/{$sign}", rtrim(FilmOrder::mark($run->refresh())." {$word}")."\n");
    }

    /** The results lie there and the cutter says so. @param array<string, string> $other name in `out` => other bytes */
    public static function cut(HealthVideoRun $run, array $other = []): void
    {
        self::says($run, 'started');
        self::says($run, 'length', (string) self::SECONDS);
        $results = [...['standard.mp4' => self::made('standard.mp4'), 'low.mp4' => self::made('low.mp4'), 'cover.jpg' => self::made('cover.jpg')], ...$other];
        foreach ($results as $name => $bytes) {
            file_put_contents(VideoFixtures::folder('out')."/{$name}", $bytes);
        }
        self::says($run, 'done');
    }

    /** One look of StartFilmRunsJob. @return FetchFilmJob|CollectFilmJob|null the job it sends */
    public static function look(): FetchFilmJob|CollectFilmJob|null
    {
        $before = array_map(spl_object_id(...), self::sent());
        self::run(new StartFilmRunsJob);

        return array_values(array_filter(self::sent(), fn (object $job): bool => ! in_array(spl_object_id($job), $before, true)))[0] ?? null;
    }

    /** One minute with a worker: the look, and the job it sends. */
    public static function minute(): void
    {
        $job = self::look();
        if ($job !== null) {
            self::run($job);
        }
    }

    public static function run(object $job): void
    {
        app()->call([$job, 'handle']);
    }

    /** From a whole upload to the moment the cutter works. */
    public static function untilCutting(HealthVideoRun $run): void
    {
        self::idle();
        self::minute();
        if ($run->refresh()->status !== 'cutting') {
            throw new RuntimeException("The run is {$run->status} and not cutting.");
        }
    }

    /** The whole way of a good film. */
    public static function wholeWay(HealthVideoRun $run): void
    {
        self::untilCutting($run);
        self::cut($run);
        self::minute();
    }

    /** Everything that lies in `in`, `out` and `signs`, without `idle`. @return list<string> */
    public static function inFolder(): array
    {
        $names = [];
        foreach (['in', 'out', 'signs'] as $folder) {
            foreach (array_diff(scandir(VideoFixtures::folder($folder)) ?: [], ['.', '..', 'idle']) as $name) {
                $names[] = "{$folder}/{$name}";
            }
        }

        return $names;
    }

    /** The live files of this video in the store, by what they are; each one is read from the store. @return array<string, int> */
    public static function filesOf(HealthVideo $video): array
    {
        $found = [];
        $files = StoredFile::query()->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('object_key', 'like', "videos/{$video->id}/%")->orWhere('object_key', 'like', "video-covers/{$video->id}/%"))->get();
        foreach ($files as $file) {
            app(FileStore::class)->read($file);
            $kind = explode('/', $file->object_key)[$file->bucket->value === 'health-videos' ? 2 : 0];
            $found[$kind] = ($found[$kind] ?? 0) + 1;
        }
        ksort($found);

        return $found;
    }

    /** The store does not answer while $work runs. */
    public static function withoutStore(Closure $work): void
    {
        $disk = config('filesystems.disks.s3');
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);
        self::useStore(['endpoint' => "http://{$name}", 'retries' => 0] + $disk);
        try {
            $work();
        } finally {
            self::useStore($disk);
        }
    }

    /** Takes every object of the test out of the store. */
    public static function removeObjects(): void
    {
        SiteFixturesVideos::removeObjects();
    }

    /** @param array<string, mixed> $disk */
    private static function useStore(array $disk): void
    {
        config(['filesystems.disks.s3' => $disk]);
        app()->forgetInstance(FileStore::class);
    }

    /** @return list<FetchFilmJob|CollectFilmJob> */
    private static function sent(): array
    {
        $jobs = [];
        foreach ([FetchFilmJob::class, CollectFilmJob::class] as $class) {
            foreach (Queue::pushed($class) as $job) {
                $jobs[] = $job;
            }
        }

        return $jobs;
    }
}
