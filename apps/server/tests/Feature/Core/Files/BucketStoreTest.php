<?php

declare(strict_types=1);

use App\Core\Files\Bucket;
use App\Core\Files\BucketDisks;
use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/* plan-WP-16 decision 27: each bucket names its own store, so the recordings, which fill the disk, can move to another one alone. */

/** Reads a store as it is, without our own code. */
function bucket16_lies(string $disk, Bucket $bucket, string $key): bool
{
    return Storage::build(['bucket' => $bucket->s3Name(), 'throw' => true] + config("filesystems.disks.{$disk}"))->fileExists($key);
}

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    // A second store: the same server, everything under a folder of its own.
    config(['filesystems.disks.second' => ['root' => 'second-'.Str::random(8)] + config('filesystems.disks.s3'), 'core.files.disks.recordings' => 'second']);
    app()->forgetInstance(BucketDisks::class);
    $this->files = app(FileStore::class);
});

it('writes, reads and deletes the recordings in their own store, and every other bucket stays where it was', function (): void {
    $id = fn (): string => (string) Str::uuid7();
    $recording = $this->files->storeGenerated(ObjectPath::recordingTrack($id(), $id(), $id(), 'audio', 'EG_1', 'ogg'), 'a voice', 'audio/ogg');
    $paper = $this->files->storeGenerated(ObjectPath::invoice(), '%PDF-1.7', 'application/pdf');

    expect(bucket16_lies('second', Bucket::Recordings, $recording->object_key))->toBeTrue()->and(bucket16_lies('s3', Bucket::Recordings, $recording->object_key))->toBeFalse()
        ->and(bucket16_lies('s3', Bucket::ClinicalDocs, $paper->object_key))->toBeTrue()
        ->and($this->files->read($recording))->toBe('a voice')->and($this->files->read($paper))->toBe('%PDF-1.7');

    $this->files->delete($recording, 'test');
    $this->files->delete($paper, 'test');
    expect(bucket16_lies('second', Bucket::Recordings, $recording->object_key))->toBeFalse()->and(bucket16_lies('s3', Bucket::ClinicalDocs, $paper->object_key))->toBeFalse();
});

it('names a store for every bucket we have, and today it is the same one', function (): void {
    $all = require base_path('config/core.php');

    expect(array_keys($all['files']['disks']))->toBe(array_keys($all['files']['buckets']))->toBe([...array_column(Bucket::cases(), 'value'), 'intake'])
        ->and(array_unique(array_values($all['files']['disks'])))->toBe(['s3']);
});

it('stops the start of the app with the name of a bucket that has no store', function (): void {
    config(['core.files.disks.vault' => null]);
    expect(fn () => BucketDisks::assertComplete())->toThrow(LogicException::class, 'core.files.disks.vault');
    config(['core.files.disks.vault' => 'nowhere']);

    expect(fn () => BucketDisks::assertComplete())->toThrow(LogicException::class, 'core.files.disks.vault');
});
