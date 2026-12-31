<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\BucketDisks;
use App\Core\Files\Intake;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\PieceName;
use Aws\S3\S3Client;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Files as the recorder leaves them in `intake`: the right first and last bytes, and between them something to look for afterwards. */
final class ClearTracks
{
    private const string OWN = 'intake-';

    /** From here on this test has a folder of its own for what lies in clear: the tests that run beside it look through theirs, and tidy it up. */
    public static function alone(): void
    {
        $mine = self::OWN.Str::uuid7();
        config(['core.files.disks.intake' => $mine, "filesystems.disks.{$mine}" => ['root' => $mine] + config()->array('filesystems.disks.s3')]);
        app()->forgetInstance(BucketDisks::class);
    }

    public static function sound(int $ms = 300_000, string $words = 'a voice says something'): string
    {
        $page = static fn (int $samples, string $body): string => "OggS\0\0".pack('P', $samples).str_repeat("\0", 12).chr(1).chr(min(255, strlen($body))).$body;

        return $page(0, 'OpusHead'.str_repeat("\0", 11)).str_repeat($words.' ', 200).$page($ms * 48, 'the end');
    }

    public static function picture(string $what = 'a face'): string
    {
        return "\0\0\0\x20ftypisom\0\0\2\0isomiso2avc1mp41".str_repeat($what.' ', 100_000);
    }

    /** The recorder has sent the file of this piece. */
    public static function arrive(RecordingTrack $piece, ?string $bytes = null): string
    {
        $key = PieceName::of($piece->id).($piece->kind === 'audio' ? '.ogg' : '.mp4');
        self::put($key, $bytes ?? ($piece->kind === 'audio' ? self::sound() : self::picture()));

        return $key;
    }

    /**
     * Never into the folder that all tests share: BringBackupInJob deletes there what its own database does not know, and the clock of these
     * tests is ahead of the store, so to a test that runs beside this one every file of ours is old.
     */
    public static function put(string $key, string $bytes): void
    {
        if (! str_starts_with(config()->string('core.files.disks.intake'), self::OWN)) {
            self::alone();
        }
        $base = config('filesystems.disks.'.config('core.files.disks.intake'));
        Storage::build(['bucket' => config('core.files.buckets.'.Intake::BUCKET), 'throw' => true] + (is_array($base) ? $base : []))->put($key, $bytes);
    }

    /** What the store holds under this key, as a thief would read it. */
    public static function raw(string $bucket, string $key): string
    {
        $base = config('filesystems.disks.s3');
        $client = new S3Client(['version' => 'latest', 'region' => $base['region'], 'endpoint' => $base['endpoint'], 'use_path_style_endpoint' => true, 'credentials' => ['key' => $base['key'], 'secret' => $base['secret']]]);

        return (string) $client->getObject(['Bucket' => config("core.files.buckets.{$bucket}"), 'Key' => $key])['Body'];
    }
}
