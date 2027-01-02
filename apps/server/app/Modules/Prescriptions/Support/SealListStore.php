<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Factory as Disks;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemManager;
use RuntimeException;

/**
 * The place where the nightly lists of seals lie (RX_SEAL_LIST_DISK). On a server it is a store with object lock: what is written there with a day
 * can neither be changed nor deleted before that day, by nobody, also not with our own key. On a PC it is a folder.
 *
 * What the settings say is no proof. So every list is put to the test when it is written, and the health page asks the store itself.
 */
final readonly class SealListStore
{
    private const string MODE = 'COMPLIANCE';

    public function __construct(private Disks $disks) {}

    public function disk(): Filesystem
    {
        return $this->disks->disk($this->name());
    }

    /**
     * Writes a new file, reads it back, and where the disk has a lock tries to take it away again: that must be refused, and the store must say
     * that the lock is the reason.
     *
     * @throws RuntimeException it does not lie there as it should
     */
    public function write(string $path, string $text, CarbonImmutable $until): void
    {
        $disk = $this->disk();
        $version = null;
        if ($this->hasLock()) {
            [$client, $bucket] = $this->client($disk);
            // The adapter of the disk hands no lock on, so the store is asked directly.
            $version = $client->putObject(['Bucket' => $bucket, 'Key' => $path, 'Body' => $text, 'ContentType' => 'text/plain', 'ObjectLockMode' => self::MODE,
                'ObjectLockRetainUntilDate' => $until->utc()->format('Y-m-d\TH:i:s\Z')])->get('VersionId');
        } elseif ($disk->put($path, $text) !== true) {
            throw new RuntimeException('the disk did not take the list');
        }
        if ($disk->get($path) !== $text) {
            throw new RuntimeException('the disk did not give the list back');
        }
        if (isset($client, $bucket)) {
            $this->mustStay($client, $bucket, $path, $version, $until);
        }
    }

    /**
     * What is wrong with the place, or null. Two questions to the store: does the bucket lock, and does the last list have a lock that still runs?
     *
     * @param  ?string  $last  the path of the last list, null when none was written yet
     */
    public function problem(?string $last, CarbonImmutable $now, bool $mustLock): ?string
    {
        if (! $this->hasLock()) {
            return $mustLock ? 'the lists lie where they can be changed' : null;
        }
        // The same disk with the patience of the health page.
        $seconds = config()->integer('health.timeout_seconds');
        $disk = $this->disks instanceof FilesystemManager ? $this->disks->build([...config()->array('filesystems.disks.'.$this->name()),
            'http' => ['connect_timeout' => $seconds, 'timeout' => $seconds], 'retries' => 0]) : $this->disk();
        [$client, $bucket] = $this->client($disk);
        try {
            $words = 'the store does not lock';
            if ($client->getObjectLockConfiguration(['Bucket' => $bucket])->search('ObjectLockConfiguration.ObjectLockEnabled') !== 'Enabled') {
                return $words;
            }
            if ($last === null) {
                return null;
            }
            $words = 'the last list is not locked';

            return $this->lockedUntil($client, ['Bucket' => $bucket, 'Key' => $last])?->greaterThan($now) === true ? null : $words;
        } catch (S3Exception $no) {
            return match ($no->getStatusCode()) {
                null => 'the store does not answer',
                403 => 'our key may not ask the store about its lock',
                default => $words,
            };
        }
    }

    /** Only the deletion of this very version is a test: without its number a store with a lock hides the file and keeps it. */
    private function mustStay(S3Client $client, string $bucket, string $path, mixed $version, CarbonImmutable $until): void
    {
        if (! is_string($version) || $version === '') {
            throw new ListNotLocked('the store keeps no versions, so it cannot lock');
        }
        $list = ['Bucket' => $bucket, 'Key' => $path, 'VersionId' => $version];
        try {
            $client->deleteObject($list);
            throw new ListNotLocked('the store let the list go');
        } catch (S3Exception $no) {
            if ($no->getStatusCode() !== 403) {
                throw $no;
            }
        }
        // A key that may delete nothing at all gets the same refusal.
        try {
            $locked = $this->lockedUntil($client, $list);
        } catch (S3Exception $no) {
            throw new ListNotLocked('the store does not say that the list is locked', previous: $no);
        }
        if ($locked === null || $locked->lessThan($until->startOfSecond())) {
            throw new ListNotLocked('the store did not keep the day of the lock');
        }
    }

    /**
     * The day until which nobody can take this away, or null when somebody could.
     *
     * @param  array{Bucket: string, Key: string, VersionId?: string}  $list
     */
    private function lockedUntil(S3Client $client, array $list): ?CarbonImmutable
    {
        $lock = $client->getObjectRetention($list)->get('Retention');

        return ($lock['Mode'] ?? null) === self::MODE && isset($lock['RetainUntilDate']) ? CarbonImmutable::parse((string) $lock['RetainUntilDate']) : null;
    }

    /** @return array{0: S3Client, 1: string} */
    private function client(Filesystem $disk): array
    {
        if (! $disk instanceof AwsS3V3Adapter) {
            throw new RuntimeException('a disk with object_lock has to be an S3 store');
        }

        return [$disk->getClient(), (string) $disk->getConfig()['bucket']];
    }

    private function hasLock(): bool
    {
        return config('filesystems.disks.'.$this->name().'.object_lock') === true;
    }

    private function name(): string
    {
        return (string) config('core.rx_seal.list_disk');
    }
}
