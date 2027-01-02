<?php

declare(strict_types=1);

namespace App\Core\Files;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;
use LogicException;

/**
 * Which store a bucket lies in: one line for each in `core.files.disks` (plan-WP-16 decision 27). So the recordings, which fill the disk,
 * can move to another store alone, and nothing else notices.
 */
final class BucketDisks
{
    /** @var array<string, Filesystem> bucket => its disk; "public " before it: the disk with the limits of public reads */
    private array $disks = [];

    public function __construct(private readonly FilesystemManager $storage) {}

    /** @param  bool  $public  with the limits of core.files.public_read and no silent second try */
    public function of(string $bucket, bool $public = false): Filesystem
    {
        // The S3 client waits for ever and tries three times more unless it is told otherwise.
        $limits = $public ? ['retries' => 0, 'http' => [
            'connect_timeout' => config()->integer('core.files.public_read.connect_seconds'),
            'timeout' => config()->integer('core.files.public_read.total_seconds'),
        ]] : [];

        return $this->disks[($public ? 'public ' : '').$bucket] ??= $this->storage->build(
            ['bucket' => self::name($bucket), 'throw' => true, 'report' => false] + $limits + self::base($bucket),
        );
    }

    /** The name of the bucket in its store. */
    public static function name(string $bucket): string
    {
        $name = config("core.files.buckets.{$bucket}");

        return is_string($name) && $name !== '' ? $name : throw new LogicException("core.files.buckets.{$bucket} is not configured");
    }

    /** Asked at the start of the app: a bucket without a store must not show up with the first file of a patient. */
    public static function assertComplete(): void
    {
        foreach (array_keys(config()->array('core.files.buckets')) as $bucket) {
            self::base((string) $bucket);
        }
    }

    /** @return array<string, mixed> */
    private static function base(string $bucket): array
    {
        $disk = config("core.files.disks.{$bucket}");
        $base = is_string($disk) ? config("filesystems.disks.{$disk}") : null;

        return is_array($base) ? $base : throw new LogicException("core.files.disks.{$bucket} does not name a configured disk");
    }
}
