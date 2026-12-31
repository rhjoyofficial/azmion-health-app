<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRendition;
use App\Modules\Education\Models\HealthVideoTopic;
use Database\Factories\Education\HealthVideoFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * Helpers of the public health videos (plan-WP-10 decisions 24 to 24b, group V): videos as rows, with or without real
 * objects in storage. What stands in SiteFixtures is used, not repeated.
 */
final class SiteFixturesVideos
{
    public const string CLIP_STANDARD = 'tests/Fixtures/videos/test-clip-standard.mp4';

    public const string CLIP_LOW_DATA = 'tests/Fixtures/videos/test-clip-low_data.mp4';

    /** SiteFixtures::boot() with the two video pages in the front-end build. */
    public static function boot(string $at = '2027-01-15 06:00:00'): TestClock
    {
        $clock = SiteFixtures::boot($at);
        $path = public_path('build/manifest.json');
        $manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        foreach (['videos', 'video'] as $name) {
            $file = "resources/js/pages/website/{$name}.tsx";
            $manifest[$file] = ['file' => "assets/{$name}-a.js", 'src' => $file, 'isEntry' => true];
        }
        file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));

        return $clock;
    }

    public static function topic(string $key, bool $active = true, int $sort = 1): HealthVideoTopic
    {
        return HealthVideoTopic::factory()->create([
            'key' => $key, 'name_bn' => "বিষয় {$key}", 'name_en' => "Topic {$key}", 'sort' => $sort, 'is_active' => $active,
        ]);
    }

    /**
     * A company video that is public now, with both renditions and no object in storage; $over changes its columns.
     *
     * @param  array<string, mixed>  $over
     */
    public static function public(array $over = []): HealthVideo
    {
        $video = self::published($over);
        DB::table('health_videos')->where('id', $video->id)->update(['is_public' => true]);

        return $video->refresh();
    }

    /**
     * The same, published and still private.
     *
     * @param  array<string, mixed>  $over
     */
    public static function published(array $over = []): HealthVideo
    {
        $publishedAt = $over['published_at'] ?? '2027-01-10 05:00:00+00';
        unset($over['published_at']);
        $video = self::draft($over);
        foreach (['standard' => 56_000_000, 'low_data' => 7_000_000] as $kind => $bytes) {
            self::rendition($video, $kind, self::file($bytes));
        }
        self::publish($video, $publishedAt);

        return $video->refresh();
    }

    /**
     * Without speech, or it could not be public without subtitles (health_videos_switch_captions_check).
     *
     * @param  array<string, mixed>  $over
     */
    public static function draft(array $over = []): HealthVideo
    {
        $staff = User::query()->where('account_kind', 'staff')->first() ?? User::factory()->kind('staff')->create();

        return HealthVideo::factory()->company()->create(['uploaded_by' => $staff->id, 'has_speech' => false, ...$over]);
    }

    public static function publish(HealthVideo $video, string $at = '2027-01-10 05:00:00+00'): void
    {
        DB::table('health_videos')->where('id', $video->id)->update(['status' => 'processing']);
        DB::table('health_videos')->where('id', $video->id)->update(['status' => 'published', 'published_at' => $at]);
    }

    /** Published to taken off, the flag cleared in the same statement (the CHECK asks for it). */
    public static function takeOff(HealthVideo $video): void
    {
        DB::table('health_videos')->where('id', $video->id)->update([
            'is_public' => false, 'status' => 'unpublished', 'unpublished_at' => '2027-01-14 05:00:00+00',
            'unpublished_by' => $video->uploaded_by, 'unpublish_reason' => 'Test: taken off',
        ]);
    }

    public static function makePrivate(HealthVideo $video): void
    {
        DB::table('health_videos')->where('id', $video->id)->update(['is_public' => false]);
    }

    public static function rendition(HealthVideo $video, string $kind, string $fileId): void
    {
        $factory = HealthVideoRendition::factory()->ready();
        ($kind === 'low_data' ? $factory->lowData() : $factory)->create(['video_id' => $video->id, 'file_id' => $fileId]);
    }

    /** A files row of a rendition (no object): this many bytes, this type. */
    public static function file(int $bytes = 4096, string $mime = 'video/mp4'): string
    {
        $id = HealthVideoFactory::sampleFileId($mime);
        DB::table('files')->where('id', $id)->update(['size_bytes' => $bytes]);

        return $id;
    }

    public static function fileIdOf(HealthVideo $video, string $kind = 'standard'): string
    {
        return (string) DB::table('health_video_renditions')->where('video_id', $video->id)->where('kind', $kind)->value('file_id');
    }

    /**
     * A cover with copies of these widths as rows only (no object); width => bytes.
     *
     * @param  array<int, int>  $copies
     */
    public static function cover(HealthVideo $video, array $copies = [480 => 20_000, 960 => 60_000]): string
    {
        $id = (string) DB::scalar('SELECT uuidv4()');
        $insert = fn (string $row, string $key, string $mime, int $bytes): bool => DB::insert(
            "INSERT INTO files (id, bucket, object_key, mime, size_bytes, sha256, encryption) VALUES (?, 'public-media', ?, ?, ?, sha256('x'), 'none')",
            [$row, $key, $mime, $bytes],
        );
        $insert($id, "video-covers/{$video->id}/{$id}", 'image/png', 900_000);
        foreach ($copies as $width => $bytes) {
            $insert((string) DB::scalar('SELECT uuidv4()'), "video-cover-variants/{$id}/w{$width}", 'image/webp', $bytes);
        }
        // The database changes no cover of a published video; here it had one from the beginning.
        $write = fn (): int => DB::table('health_videos')->where('id', $video->id)->update(['cover_file_id' => $id]);
        DB::table('health_videos')->where('id', $video->id)->value('status') === 'published' ? VideoVisits::unguarded('health_videos', $write) : $write();

        return $id;
    }

    /**
     * A public video whose two renditions are real objects in storage. removeObjects() takes them away.
     *
     * @param  array<string, mixed>  $over
     */
    public static function stored(string $standard, string $lowData, array $over = []): HealthVideo
    {
        $video = self::draft($over);
        foreach (['standard' => $standard, 'low_data' => $lowData] as $kind => $bytes) {
            $file = app(FileStore::class)->storeGenerated(ObjectPath::healthVideoRendition($video->id, $kind), $bytes, 'video/mp4');
            self::rendition($video, $kind, $file->id);
        }
        self::publish($video);
        DB::table('health_videos')->where('id', $video->id)->update(['is_public' => true]);

        return $video->refresh();
    }

    /** $length bytes in which every place looks different, so a wrong piece is never equal to the right one. */
    public static function bytes(int $length): string
    {
        $text = '';
        for ($block = 0; strlen($text) < $length; $block++) {
            $text .= hash('sha256', (string) $block, true);
        }

        return substr($text, 0, $length);
    }

    /** Every object the rows of this test point at. Call it in afterEach. */
    public static function removeObjects(): void
    {
        foreach (StoredFile::query()->whereNull('deleted_at')->get() as $file) {
            Storage::build(['bucket' => $file->bucket->s3Name(), 'throw' => false] + config('filesystems.disks.s3'))->delete($file->object_key);
        }
    }

    /**
     * The props of one page.
     *
     * @return array<string, mixed>
     */
    public static function props(string $address, bool $lowData = false): array
    {
        $answer = test()->call('GET', $address, cookies: $lowData ? ['dorodi_low_data' => '1'] : []);

        return SiteFixtures::page($answer->assertOk())['props'];
    }

    /** What the player asks on a press: the same page again, the prop `play` only. */
    public static function press(string $address): TestResponse
    {
        return test()->get($address, [
            ...SiteFixtures::visit(), 'X-Inertia-Partial-Component' => 'website/video', 'X-Inertia-Partial-Data' => 'play',
        ]);
    }
}
