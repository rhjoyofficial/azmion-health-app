<?php

declare(strict_types=1);

namespace App\Core\Health\Checks;

use App\Core\Health\HealthCheck;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Writes, reads back and deletes one small object on the file store (S3-compatible).
 */
final class StorageCheck implements HealthCheck
{
    public function name(): string
    {
        return 'storage';
    }

    public function run(): void
    {
        // Same disk settings, but with the health time limit and no retries,
        // so a dead file store fails in about 2 s instead of hanging (S3 client default: 3 retries).
        $seconds = config()->integer('health.timeout_seconds');
        $disk = Storage::build([
            ...config()->array('filesystems.disks.'.config()->string('health.storage_disk')),
            'http' => ['connect_timeout' => $seconds, 'timeout' => $seconds],
            'retries' => 0,
        ]);
        $path = 'health/'.Str::uuid()->toString().'.txt';
        $content = Str::random(32);

        if (! $disk->put($path, $content)) {
            throw new RuntimeException('File store refused the write');
        }

        $readBack = $disk->get($path);
        $disk->delete($path);

        if ($readBack !== $content) {
            throw new RuntimeException('File store did not return the file just written');
        }
    }
}
