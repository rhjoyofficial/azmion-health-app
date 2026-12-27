<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Modules\Education\Actions\StoreVideoCover;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FilmFixtures;
use Tests\Support\VideoFixtures;

/*
 * A phone writes into a film where and when it was made, and with which phone (plan-WP-23 decision 8). Nothing of that reaches a
 * viewer. Needs the real cutter, as FilmCutterTest: `pwsh scripts/check-film-cutter.ps1`.
 */

pest()->group('cutter');

beforeEach(function (): void {
    if (getenv('FILM_CUTTER_FOLDER') === false) {
        $this->markTestSkipped('Needs the film cutter: pwsh scripts/check-film-cutter.ps1');
    }
    $this->clock = VideoFixtures::boot();
    config(['core.films.folder' => getenv('FILM_CUTTER_FOLDER')]);
    Queue::fake();
});

afterEach(fn () => FilmFixtures::removeObjects());

it('leaves no place, phone, time, name or chapter in a version or a cover', function (): void {
    $film = (string) file_get_contents(getenv('FILM_CUTTER_FILMS').'/good.mp4');
    $marks = ['+23.0-090.0', 'SECRET-PHONE', 'SECRET-TITLE', 'SECRET-HANDLER', 'SECRET-CHAPTER', 'creation_time'];
    foreach ($marks as $mark) {
        // The film really holds it, or this test proves nothing.
        expect(str_contains($film, $mark))->toBeTrue($mark);
    }
    // The time stands there twice: as a word, and as a number in the index.
    $made = pack('N', CarbonImmutable::parse('2026-12-01T10:20:30Z')->getTimestamp() + 2_082_844_800);
    expect($film)->toContain($made);

    $video = VideoFixtures::withoutFilm(VideoFixtures::doctor());
    $run = FilmFixtures::whole($video, $film, piece: VideoFixtures::PIECE);
    $end = hrtime(true) + 180 * 1_000_000_000;
    do {
        $this->clock->set(CarbonImmutable::createFromTimestampUTC((int) exec('date +%s')));
        FilmFixtures::minute();
        usleep(500_000);
    } while ($run->refresh()->ended_at === null && hrtime(true) < $end);
    expect($video->refresh()->status)->toBe('ready');

    $ids = [...$video->renditions()->pluck('file_id')->all(), ...StoreVideoCover::fileIds($video->cover_file_id)];
    expect(count($ids))->toBeGreaterThan(3);
    foreach ($ids as $id) {
        $bytes = app(FileStore::class)->read(StoredFile::query()->findOrFail($id));
        foreach ([...$marks, 'SECRET', $made] as $mark) {
            expect(str_contains($bytes, $mark))->toBeFalse();
        }
    }
});
