<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Queues\QueueName;
use App\Modules\Education\Actions\Upload\UploadTime;
use App\Modules\Education\Jobs\EndOldUploadsJob;
use App\Modules\Education\Models\HealthVideoUpload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\ContentFixtures;
use Tests\Support\VideoFixtures;

/*
 * The job that ends uploads whose time is over and deletes the pieces nobody needs any more (plan-WP-23 decisions 1, 4 and 26).
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->storage = config('filesystems.disks.s3');
    Queue::fake();
    $this->video = VideoFixtures::withoutFilm(VideoFixtures::doctor());
});

afterEach(function (): void {
    config(['filesystems.disks.s3' => $this->storage]);
    app()->forgetInstance(FileStore::class);
    ContentFixtures::removeObjects();
    File::deleteDirectory(config()->string('core.films.folder'));
});

function endOldRun(?EndOldUploadsJob $job = null): void
{
    app()->call([$job ?? new EndOldUploadsJob, 'handle']);
}

/** A piece really stored, with its row unless it lost its worker before that. */
function endOldPiece(string $uploadId, int $number = 1, bool $withRow = true): StoredFile
{
    $file = app(FileStore::class)->storeGenerated(ObjectPath::healthVideoPiece($uploadId, $number), "piece {$number}", 'application/octet-stream');
    if ($withRow) {
        DB::table('health_video_upload_pieces')->insert(['upload_id' => $uploadId, 'number' => $number, 'file_id' => $file->id,
            'size_bytes' => $file->size_bytes, 'sha256' => '\x'.str_repeat('ab', 32)]);
    }

    return $file;
}

/** Rows of pieces without an object, many at once. */
function endOldRows(string $uploadId, int $count): void
{
    DB::statement("INSERT INTO files (id, bucket, object_key, mime, size_bytes, sha256, encryption)
        SELECT f.id, 'staging', 'film-pieces/' || ? || '/' || f.n || '/' || f.id, 'application/octet-stream', 10, decode(repeat('ab', 32), 'hex'), 'bucket'
          FROM (SELECT uuidv7() AS id, n FROM generate_series(1, ?::int) n) f", [$uploadId, $count]);
}

/** Pieces only: the doctor of these tests has papers in the store too. */
function endOldLeft(): int
{
    return StoredFile::query()->whereNull('deleted_at')->where('object_key', 'like', 'film-pieces/%')->count();
}

function endOldIsGone(StoredFile $file): bool
{
    return $file->refresh()->isDeleted();
}

it('ends an upload at its time and not a second before, and takes its pieces', function (): void {
    $upload = VideoFixtures::upload($this->video);
    $file = endOldPiece($upload->id);

    $this->clock->set($upload->expires_at->subSecond());
    endOldRun();
    expect($upload->refresh()->status)->toBe('open')->and(endOldIsGone($file))->toBeFalse();

    $this->clock->set($upload->expires_at);
    endOldRun();
    expect($upload->refresh()->status)->toBe('ended')->and(endOldIsGone($file))->toBeTrue();
});

it('takes the pieces of an upload that ended or was used, and of nobody else', function (string $status, bool $isGone): void {
    $file = endOldPiece(VideoFixtures::upload($this->video, status: $status)->id);
    endOldRun();
    expect(endOldIsGone($file))->toBe($isGone);
})->with([['ended', true], ['used', true], ['open', false], ['complete', false]]);

it('finds a piece whose worker was killed before it had its row, also when the upload is gone', function (): void {
    $lost = endOldPiece(VideoFixtures::upload($this->video, status: 'ended')->id, withRow: false);
    $orphan = endOldPiece((string) Str::uuid7(), withRow: false);
    $stranger = app(FileStore::class)->storeGenerated(ObjectPath::staging((string) Str::uuid7(), (string) Str::uuid7()), 'something else', 'application/octet-stream');
    endOldRun();

    expect(endOldIsGone($lost))->toBeTrue()->and(endOldIsGone($orphan))->toBeTrue()->and(endOldIsGone($stranger))->toBeFalse();
});

it('does not end an upload that waits for room, and lets it go on when room is back', function (): void {
    $upload = VideoFixtures::upload($this->video, over: ['waiting_since' => now()->addHours(47)]);
    $this->clock->advance('50 hours');

    VideoFixtures::freeRoom(0);
    endOldRun();
    expect($upload->refresh()->status)->toBe('open')->and($upload->waiting_since)->not->toBeNull();

    VideoFixtures::freeRoom(PHP_INT_MAX);
    endOldRun();
    expect($upload->refresh()->status)->toBe('open')
        ->and($upload->waiting_since)->toBeNull()
        ->and($upload->expires_at->toIso8601ZuluString())->toBe('2027-01-17T09:00:00Z');
});

it('lets an upload wait for room up to the hours of an upload, and no moment longer', function (): void {
    $upload = VideoFixtures::upload($this->video, over: ['waiting_since' => now()]);
    $file = endOldPiece($upload->id);
    VideoFixtures::freeRoom(0);

    $this->clock->advance('47 hours 59 minutes 59 seconds');
    endOldRun();
    expect($upload->refresh()->status)->toBe('open')->and(endOldIsGone($file))->toBeFalse();

    // The disk is still full: what waits must not be what keeps it full.
    $this->clock->advance('1 second');
    endOldRun();
    expect([$upload->refresh()->status, $upload->waiting_since])->toBe(['ended', null])->and(endOldIsGone($file))->toBeTrue();
});

it('lets an upload go on that waited a second less than that', function (): void {
    $upload = VideoFixtures::upload($this->video, over: ['waiting_since' => now()]);
    $this->clock->advance('47 hours 59 minutes 59 seconds');
    endOldRun();

    expect([$upload->refresh()->status, $upload->waiting_since])->toBe(['open', null])
        ->and($upload->expires_at->toIso8601ZuluString())->toBe('2027-01-19T05:59:59Z');
});

it('does not bring back an upload that waited too long when room comes back', function (): void {
    $upload = VideoFixtures::upload($this->video, over: ['waiting_since' => now()]);
    $before = $upload->getAttributes();
    $this->clock->advance('48 hours');

    app(UploadTime::class)->goOn();
    app(UploadTime::class)->goOn($upload);
    expect($upload->refresh()->getAttributes())->toBe($before);

    endOldRun();
    expect($upload->refresh()->status)->toBe('ended');
});

it('works in portions of 200 files and sends itself again for the rest', function (): void {
    endOldRows(VideoFixtures::upload($this->video, status: 'ended')->id, 201);
    endOldRun();
    expect(endOldLeft())->toBe(1);

    $next = Queue::pushed(EndOldUploadsJob::class)->sole();
    expect($next->queue)->toBe(QueueName::Media->value);
    endOldRun($next);
    expect(endOldLeft())->toBe(0);
    Queue::assertPushed(EndOldUploadsJob::class, 1);
});

it('stops when the store is away, and the next run does the rest', function (): void {
    Exceptions::fake();
    $upload = VideoFixtures::upload($this->video, status: 'ended');
    $file = endOldPiece($upload->id);
    endOldRows($upload->id, 9);
    config(['filesystems.disks.s3' => ['endpoint' => 'http://127.0.0.1:9', 'retries' => 0] + $this->storage]);
    app()->forgetInstance(FileStore::class);
    endOldRun();

    Exceptions::assertReportedCount(3);
    Queue::assertNothingPushed();
    expect(endOldIsGone($file))->toBeFalse();

    config(['filesystems.disks.s3' => $this->storage]);
    app()->forgetInstance(FileStore::class);
    endOldRun();
    expect(endOldLeft())->toBe(0);
});

it('keeps the upload of a deleted video until its month in Dhaka is over, and never its pieces', function (): void {
    $kept = VideoFixtures::upload(VideoFixtures::withoutFilm(VideoFixtures::doctor()), status: 'used', over: ['created_at' => '2026-12-20T06:00:00Z']);
    $upload = VideoFixtures::upload($this->video, status: 'ended');
    $file = endOldPiece($upload->id);
    $this->video->delete();

    $this->clock->set('2027-01-31T17:59:59Z');
    endOldRun();
    expect(endOldIsGone($file))->toBeTrue()->and($upload->refresh()->video_id)->toBeNull();

    $this->clock->set('2027-01-31T18:00:00Z');
    endOldRun();
    expect(HealthVideoUpload::query()->pluck('id')->all())->toBe([$kept->id]);
});

it('has the end of its life written down', function (): void {
    $job = new EndOldUploadsJob;
    expect([$job->queue, $job->tries, $job->timeout])->toBe([QueueName::Media->value, 1, 600])
        ->and(HealthVideoUpload::query()->count())->toBe(0);
});
