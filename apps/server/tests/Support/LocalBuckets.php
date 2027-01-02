<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\Bucket;
use App\Core\Files\BucketDisks;
use App\Core\Files\FileStore;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/** Every bucket in a folder of its own that a test throws away, for tests that lose and spoil files. */
final class LocalBuckets
{
    public static function use(): void
    {
        foreach (Bucket::cases() as $bucket) {
            $root = Storage::fake("bucket-{$bucket->value}")->path('');
            config(["filesystems.disks.bucket-{$bucket->value}" => ['driver' => 'local', 'root' => $root], "core.files.disks.{$bucket->value}" => "bucket-{$bucket->value}"]);
        }
        app()->forgetInstance(BucketDisks::class);
        app()->forgetInstance(FileStore::class);
    }

    public static function disk(Bucket $bucket): Filesystem
    {
        return Storage::disk("bucket-{$bucket->value}");
    }
}
