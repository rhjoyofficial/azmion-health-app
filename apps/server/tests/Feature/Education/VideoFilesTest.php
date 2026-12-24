<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Ids\SystemActor;
use App\Modules\Education\Actions\StoreVideoCover;
use App\Modules\Education\Support\VideoFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\ContentFixtures;
use Tests\Support\VideoFixtures;

/*
 * Which files belong to the film a video has now, and their end (plan-WP-23 decisions 10 and 26): deleted after the commit, never
 * by a change that was rolled back. Real Garage S3, test buckets only.
 */

beforeEach(function (): void {
    VideoFixtures::boot();
    $this->files = app(VideoFiles::class);
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

function videoFilesLive(array $ids): int
{
    return StoredFile::query()->whereIn('id', $ids)->whereNull('deleted_at')->count();
}

it('names the original, both versions, the subtitles and the cover with its copies', function (): void {
    $cover = app(StoreVideoCover::class)->handle('0194b3a0-0000-7000-8000-0000000000aa', ContentFixtures::png(1280, 720), SystemActor::ID);
    $captions = VideoFixtures::file('text/vtt');
    $video = VideoFixtures::video(VideoFixtures::doctor(), 'ready', ['cover_file_id' => $cover->id, 'caption_file_id' => $captions]);
    $copies = DB::table('files')->where('object_key', 'like', "video-cover-variants/{$cover->id}/%")->pluck('id')->all();

    expect($copies)->toHaveCount(2)
        ->and(StoreVideoCover::fileIds($cover->id))->toEqualCanonicalizing([$cover->id, ...$copies])
        ->and($this->files->ofFilm($video))->toEqualCanonicalizing([
            $video->source_file_id, $captions, $cover->id, ...$copies, ...$video->renditions()->pluck('file_id')->all(),
        ]);

    $this->files->deleteAfterCommit(StoreVideoCover::fileIds($cover->id), 'cover_replaced');
    expect(videoFilesLive([$cover->id, ...$copies]))->toBe(0);
});

it('names nothing for a video without a film', function (): void {
    expect($this->files->ofFilm(VideoFixtures::withoutFilm(VideoFixtures::doctor())))->toBe([]);
});

it('deletes when the change is written, and not when it was rolled back; twice does no harm', function (): void {
    $file = app(FileStore::class)->storeGenerated(ObjectPath::healthVideoCaptions('0194b3a0-0000-7000-8000-0000000000aa'), "WEBVTT\n", 'text/vtt');

    DB::beginTransaction();
    $this->files->deleteAfterCommit([$file->id], 'film_replaced');
    expect(videoFilesLive([$file->id]))->toBe(1);
    DB::rollBack();
    expect(videoFilesLive([$file->id]))->toBe(1);

    DB::transaction(fn () => $this->files->deleteAfterCommit([$file->id, null, $file->id], 'film_replaced'));
    $this->files->deleteAfterCommit([$file->id], 'film_replaced');
    expect(videoFilesLive([$file->id]))->toBe(0);
});
