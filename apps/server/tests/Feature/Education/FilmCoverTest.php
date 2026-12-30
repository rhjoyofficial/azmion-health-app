<?php

declare(strict_types=1);

use App\Core\Audit\SystemActor;
use App\Core\Files\Models\StoredFile;
use App\Modules\Education\Actions\StoreVideoCover;
use App\Modules\Education\Jobs\RemoveShownFilmsJob;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\FilmLeftovers;
use App\Modules\Education\Support\ShownPerson;
use App\Modules\Education\Support\VideoDeletion;
use App\Modules\Education\Support\VideoFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ContentFixtures;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * A video can have an own cover and, beside it, the picture out of its film (`film_cover_file_id`, migration 023120). Both can show a
 * person, so both go wherever the film goes, with every small copy. Real Garage S3, test buckets only.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor();
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

/** Gives the video an own cover and another picture out of the film. @return list<string> both pictures with all their copies */
function filmCoverBoth(HealthVideo $video): array
{
    $picture = fn (int $width, int $height): string => app(StoreVideoCover::class)->handle($video->id, ContentFixtures::png($width, $height), SystemActor::ID)->id;
    [$own, $film] = [$picture(1280, 720), $picture(1600, 900)];
    VideoVisits::unguarded('health_videos', fn () => DB::table('health_videos')->where('id', $video->id)->update(['cover_file_id' => $own, 'film_cover_file_id' => $film]));
    $video->refresh();
    $all = [...StoreVideoCover::fileIds($own), ...StoreVideoCover::fileIds($film)];
    expect(count($all))->toBeGreaterThanOrEqual(4);

    return $all;
}

/** @param list<string> $ids @return array{live: int, objects: int} what is left of them in the table and in the store */
function filmCoverLeft(array $ids): array
{
    $files = StoredFile::query()->whereIn('id', $ids)->get();

    return [
        'live' => $files->whereNull('deleted_at')->count(),
        'objects' => $files->filter(fn (StoredFile $file): bool => Storage::build(['bucket' => $file->bucket->s3Name()] + config('filesystems.disks.s3'))->exists($file->object_key))->count(),
    ];
}

it('takes both pictures and every copy when the film shows a person', function (): void {
    $video = VideoFixtures::video($this->doctor, 'rejected');
    $pictures = filmCoverBoth($video);
    expect(filmCoverLeft($pictures))->toBe(['live' => count($pictures), 'objects' => count($pictures)]);
    Queue::fake();
    DB::transaction(fn () => app(ShownPerson::class)->mark($video));

    app()->call([new RemoveShownFilmsJob, 'handle']);

    $video->refresh();
    expect(filmCoverLeft($pictures))->toBe(['live' => 0, 'objects' => 0])
        ->and([$video->cover_file_id, $video->film_cover_file_id])->toBe([null, null])
        ->and($video->files_removed_at)->not->toBeNull();
});

it('takes both pictures and every copy when another film is chosen', function (): void {
    $video = VideoFixtures::video($this->doctor, 'ready');
    $pictures = filmCoverBoth($video);
    VideoFixtures::onConsole($this->doctor);

    VideoFixtures::send('POST', "/console/videos/{$video->id}/another-film", ['version' => VideoFixtures::version($video)])->assertStatus(303);

    $video->refresh();
    expect(filmCoverLeft($pictures))->toBe(['live' => 0, 'objects' => 0])
        ->and([$video->status, $video->cover_file_id, $video->film_cover_file_id])->toBe(['draft', null, null]);
});

it('counts both pictures among the files of the film, each once', function (): void {
    $video = VideoFixtures::video($this->doctor, 'ready');
    $pictures = filmCoverBoth($video);
    expect(array_diff($pictures, app(VideoFiles::class)->ofFilm($video)))->toBe([]);

    // The usual case: the picture out of the film is the cover.
    $video->update(['cover_file_id' => $video->film_cover_file_id]);
    $files = app(VideoFiles::class)->ofFilm($video->refresh());
    expect($files)->toBe(array_values(array_unique($files)));
});

it('is no leftover, and a picture that no row names is', function (): void {
    $video = VideoFixtures::video($this->doctor, 'ready');
    $pictures = filmCoverBoth($video);
    $lost = app(StoreVideoCover::class)->handle($video->id, ContentFixtures::png(1280, 720), SystemActor::ID)->id;
    $lostAll = StoreVideoCover::fileIds($lost);
    $this->clock->advance('11 minutes');

    app(FilmLeftovers::class)->remove($video->id);

    expect(filmCoverLeft($pictures))->toBe(['live' => count($pictures), 'objects' => count($pictures)])
        ->and(filmCoverLeft($lostAll))->toBe(['live' => 0, 'objects' => 0]);
});

it('stays when the doctor puts an own cover in its place, and an own cover goes with the next one', function (): void {
    $video = VideoFixtures::video($this->doctor, 'ready');
    $pictures = filmCoverBoth($video);
    [$own, $film] = [$video->cover_file_id, $video->film_cover_file_id];
    $video->update(['cover_file_id' => $film]);
    $filmFiles = StoreVideoCover::fileIds($film);
    VideoFixtures::onConsole($this->doctor);

    VideoVisits::file("/console/videos/{$video->id}/cover", 'cover', ContentFixtures::png(1280, 720), VideoFixtures::version($video))->assertStatus(303);
    $first = (string) $video->refresh()->cover_file_id;
    expect($first)->not->toBe($film)->and($first)->not->toBe($own)
        ->and($video->film_cover_file_id)->toBe($film)
        ->and(filmCoverLeft($filmFiles)['live'])->toBe(count($filmFiles));

    VideoVisits::file("/console/videos/{$video->id}/cover", 'cover', ContentFixtures::png(1280, 720), VideoFixtures::version($video))->assertStatus(303);
    expect(filmCoverLeft([$first]))->toBe(['live' => 0, 'objects' => 0])
        ->and(filmCoverLeft($filmFiles)['live'])->toBe(count($filmFiles))
        ->and($pictures)->toContain($film);
});

it('goes with a video that is deleted before it was ever sent', function (): void {
    $video = VideoFixtures::video($this->doctor, 'ready');
    $pictures = filmCoverBoth($video);
    VideoFixtures::onConsole($this->doctor);

    VideoFixtures::send('DELETE', "/console/videos/{$video->id}", ['version' => VideoFixtures::version($video)])->assertStatus(303);

    expect(VideoDeletion::wasSent($video))->toBeFalse()
        ->and(HealthVideo::query()->find($video->id))->toBeNull()
        ->and(filmCoverLeft($pictures))->toBe(['live' => 0, 'objects' => 0]);
});
