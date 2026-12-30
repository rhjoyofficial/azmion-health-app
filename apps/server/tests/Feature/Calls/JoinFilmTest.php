<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Modules\Calls\Actions\Recording\SealPiece;
use App\Modules\Calls\Actions\Watching\ComposeFilm;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingReplay;
use App\Modules\Calls\Models\RecordingReplayFile;
use App\Modules\Calls\Models\RecordingTrack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ClearTracks;
use Tests\Support\ContentFixtures;

/*
 * The real joiner (plan-WP-16 decisions 23 and 30 to 32): real pieces that overlap, sealed, opened, put together by the container of
 * infra/local/film-joiner, and sealed again. Needs that container and its pieces, so it runs only through
 * `pwsh scripts/check-film-joiner.ps1`, which sets FILM_JOINER_FOLDER and FILM_JOINER_PIECES (made by test-pieces.sh).
 */

uses(RefreshDatabase::class);
pest()->group('joiner');

beforeEach(function (): void {
    if (getenv('FILM_JOINER_FOLDER') === false) {
        $this->markTestSkipped('Needs the film joiner: pwsh scripts/check-film-joiner.ps1');
    }
    config(['core.recordings.folder' => getenv('FILM_JOINER_FOLDER')]);
    $this->recording = Recording::factory()->create(['started_at' => now()->subMinutes(5)]);
    $this->session = CallSession::factory()->create(['consult_id' => $this->recording->consult_id]);
});

afterEach(fn () => ContentFixtures::removeObjects());

/** One person with three sealed pieces of each kind; $broken: a piece that is no film. */
function join16_person(string $role, string $pictures, ?string $broken = null): CallParticipant
{
    $person = CallParticipant::factory()->create(['call_session_id' => test()->session->id, 'role' => $role]);
    foreach (['video' => "{$pictures}-v", 'audio' => 'a'] as $kind => $name) {
        foreach ([0, 20, 40] as $i => $second) {
            $piece = RecordingTrack::factory()->create([
                'recording_id' => test()->recording->id, 'call_participant_id' => $person->id, 'kind' => $kind, 'piece_no' => $i + 1, 'track_sid' => "TR_{$role}_{$kind}",
                'status' => 'sealing', 'started_at' => test()->recording->started_at->addSeconds($second + 2), 'ended_at' => test()->recording->started_at->addSeconds($second + 27),
            ]);
            $bytes = $broken === $name.($i + 1) ? ClearTracks::picture() : (string) file_get_contents(getenv('FILM_JOINER_PIECES')."/{$name}".($i + 1));
            ClearTracks::arrive($piece, $bytes);
            expect(app(SealPiece::class)->handle($piece->id))->toBeTrue();
        }
    }

    return $person;
}

/** Runs the job by hand until the copy has an end. */
function join16_copy(string $kind = 'full'): RecordingReplay
{
    $copy = RecordingReplay::factory()->create(['recording_id' => test()->recording->id, 'kind' => $kind]);
    $end = hrtime(true) + 240 * 1_000_000_000;
    while (in_array($copy->refresh()->status, ['queued', 'composing'], true)) {
        hrtime(true) < $end || throw new RuntimeException("The copy is still {$copy->status} after 4 minutes.");
        app(ComposeFilm::class)->handle($copy->id);
        usleep(200_000);
    }

    return $copy;
}

/**
 * What the head of the film says. Not with FilmBoxes: that one asks for the pictures of our own encoder, and here the pictures of a phone
 * are taken over as they came (decision 31).
 *
 * @return array{ms: int, shortSide: int, hasSound: bool}
 */
function join16_film(RecordingReplayFile $film): array
{
    $bytes = app(FileStore::class)->read(StoredFile::query()->findOrFail($film->file_id));
    $head = substr($bytes, (int) strpos($bytes, 'moov'));
    $number = static fn (int $at): int => (int) unpack('N', substr($head, $at, 4))[1];
    $film = (int) strpos($head, 'mvhd') + 4;
    // Version 0: four bytes of version, two times of four bytes, then the units of a second and the length.
    expect(ord($head[$film]))->toBe(0);
    $sizes = [];
    for ($at = strpos($head, 'tkhd'); $at !== false; $at = strpos($head, 'tkhd', $at + 4)) {
        $sizes[] = min($number($at + 80) >> 16, $number($at + 84) >> 16);
    }

    return ['ms' => intdiv($number($film + 16) * 1000, $number($film + 12)), 'shortSide' => max($sizes), 'hasSound' => str_contains($head, 'soun')];
}

it('puts three pieces of each person together to one minute, with nothing twice and nothing missing', function (): void {
    $doctor = join16_person('doctor', 'doctor');
    $patient = join16_person('patient', 'patient');
    $copy = join16_copy();
    expect($copy->status)->toBe('ready')->and(RecordingReplayFile::query()->count())->toBe(2);

    // The pictures of the doctor are taken over as they came. Those of the patient (VP8, 640 x 360) are made anew in one box of 960, so that a
    // phone that sends smaller ones for a while does not change the size in the middle of the film.
    foreach ([[$doctor, 540], [$patient, 540]] as [$person, $lines]) {
        $row = RecordingReplayFile::query()->where('call_participant_id', $person->id)->sole();
        $film = join16_film($row);
        expect($row->offset_ms)->toBe(2000)->and(abs($row->duration_ms - 60_000))->toBeLessThan(200)
            ->and(abs($film['ms'] - 60_000))->toBeLessThan(200)->and($film['hasSound'])->toBeTrue()->and($film['shortSide'])->toBe($lines);
    }
    expect(glob(getenv('FILM_JOINER_FOLDER').'/{in,out}/*', GLOB_BRACE))->toBe([]);
});

it('gives the copy with the sound alone no picture', function (): void {
    join16_person('patient', 'patient');
    $row = RecordingReplayFile::query()->where('replay_id', join16_copy('sound')->id)->sole();
    $film = app(FileStore::class)->read(StoredFile::query()->findOrFail($row->file_id));

    expect(abs($row->duration_ms - 60_000))->toBeLessThan(200)->and($film)->toContain('soun')->not->toContain('vide')->not->toContain('avc1');
});

it('gives up after the second try when a piece is no film, and leaves nothing in clear', function (): void {
    join16_person('doctor', 'doctor', 'doctor-v2');
    $copy = join16_copy();

    expect($copy->status)->toBe('failed')->and($copy->tries)->toBe(2)->and(RecordingReplayFile::query()->count())->toBe(0)
        ->and(glob(getenv('FILM_JOINER_FOLDER').'/{in,out}/*', GLOB_BRACE))->toBe([]);
});
