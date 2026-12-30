<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\FileAttributes;
use RuntimeException;

/**
 * The bucket into which another program of ours writes files in clear, the recorder first (plan-WP-16 decision 27). Its key can only
 * write; only this class reads and deletes. Nothing stays here: whoever owns a file seals it into its own bucket and deletes it.
 *
 * These files have no row in `files`: they are no file of ours yet.
 */
final class Intake
{
    public const string BUCKET = 'intake';

    public function __construct(private readonly BucketDisks $disks, private readonly Clock $clock) {}

    public function has(string $key): bool
    {
        return $this->disk()->fileExists($key);
    }

    public function size(string $key): int
    {
        return $this->disk()->size($key);
    }

    /**
     * The bytes as a stream that can go back to its beginning; big ones lie in a temporary file.
     *
     * @return resource
     */
    public function open(string $key)
    {
        $from = $this->disk()->readStream($key) ?? throw new RuntimeException('a file that lay in intake cannot be read');
        $to = fopen('php://temp/maxmemory:8388608', 'w+b');
        if ($to === false) {
            throw new RuntimeException('no room for a temporary file');
        }
        try {
            if (stream_copy_to_stream($from, $to) !== $this->disk()->size($key)) {
                throw new RuntimeException('a file in intake was cut while it was read');
            }
        } finally {
            fclose($from);
        }
        rewind($to);

        return $to;
    }

    /** Gone afterwards, and looked at: "deleted" is not said before no name leads to it. One that was gone already is fine. */
    public function delete(string $key): void
    {
        $this->disk()->delete($key);
        if ($this->has($key)) {
            throw new RuntimeException('a file in intake is still there after it was deleted');
        }
    }

    /** @return array<string, CarbonImmutable> key => when it was written, all that lie under this folder */
    public function keys(string $folder): array
    {
        $keys = [];
        foreach ($this->disk()->getDriver()->listContents($folder, true) as $one) {
            if ($one instanceof FileAttributes) {
                $keys[$one->path()] = CarbonImmutable::createFromTimestampUTC($one->lastModified() ?? $this->clock->now()->getTimestamp());
            }
        }

        return $keys;
    }

    private function disk(): FilesystemAdapter
    {
        $disk = $this->disks->of(self::BUCKET);

        return $disk instanceof FilesystemAdapter ? $disk : throw new RuntimeException('intake needs a disk of files');
    }
}
