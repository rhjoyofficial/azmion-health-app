<?php

declare(strict_types=1);

use App\Core\Database\Casts\Bytea;
use App\Core\Files\Models\StoredFile;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Vault\Jobs\SweepVaultFilesJob;
use App\Modules\Vault\Support\FilesPointedAt;
use Illuminate\Support\Facades\DB;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;
use Tests\Support\VaultPapers;
use Tests\Support\VideoFixtures;

/*
 * The films (WP-23) lie in the same file store as the papers of the vault (WP-18), whose sweep deletes files that no row names. It does
 * not look at the stores of the films, and it knows every column of a video that names a file: so not even a file under the key of
 * the vault goes while a video points at it.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    [, $this->person] = PeopleFixtures::patient();
});

afterEach(fn () => RightsFixtures::cleanFiles());

it('leaves a file alone that only a video names, and takes the lost page beside it', function (Closure $name): void {
    [$file, $lost] = [VaultPapers::file($this->person->id, 'named'), VaultPapers::file($this->person->id, 'lost')];
    $name($file->id);
    $this->clock->advance('48 hours');

    expect(app(FilesPointedAt::class)->among([$file->id, $lost->id]))->toBe([$file->id]);
    SweepVaultFilesJob::dispatch(null, true);

    expect(VaultPapers::live([$file->id, $lost->id]))->toBe([$file->id])
        ->and(VaultPapers::hasObject($file))->toBeTrue();
})->with([
    'the film of a video' => [fn (string $file): HealthVideo => VideoFixtures::video(VideoFixtures::doctor(), over: ['source_file_id' => $file])],
    'its subtitles' => [fn (string $file): HealthVideo => VideoFixtures::video(VideoFixtures::doctor(), over: ['caption_file_id' => $file])],
    'a piece that arrived' => [function (string $file): void {
        $upload = VideoFixtures::upload(VideoFixtures::withoutFilm(VideoFixtures::doctor()));
        DB::table('health_video_upload_pieces')->insert(['upload_id' => $upload->id, 'number' => 1, 'file_id' => $file, 'size_bytes' => 5,
            'sha256' => Bytea::literal(random_bytes(32))]);
    }],
    'the promise about a film that was replaced' => [function (string $file): void {
        $video = VideoFixtures::video(VideoFixtures::doctor());
        $video->source_file_id = $file;
        VideoFixtures::promise($video);
    }],
    'the decision about a film that was replaced' => [function (string $file): void {
        $video = VideoFixtures::video(VideoFixtures::doctor());
        $video->source_file_id = $file;
        VideoFixtures::review($video);
    }],
]);

it('does not look at the stores of the films, not even when no row names a file there', function (): void {
    $upload = VideoFixtures::upload(VideoFixtures::withoutFilm(VideoFixtures::doctor()));
    $pieces = array_values(VideoFixtures::pieces($upload, 1, 2));
    $films = [VideoFixtures::file(), VideoFixtures::file('text/vtt'), VideoFixtures::file('image/webp')];
    DB::table('health_video_upload_pieces')->delete();
    $this->clock->advance('48 hours');

    SweepVaultFilesJob::dispatch(null, true);

    expect(StoredFile::query()->whereKey([...$pieces, ...$films])->whereNull('deleted_at')->count())->toBe(5);
});
