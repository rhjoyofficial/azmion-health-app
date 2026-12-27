<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Http\PublicUrl;
use App\Modules\Education\Actions\Upload\EndUpload;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Models\HealthVideoUpload;
use App\Modules\Education\Support\VideoPromises;
use App\Modules\Foundation\SignIn\SignInFlow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContentFixtures;
use Tests\Support\SignUpFixtures;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoPagesContract;
use Tests\Support\VideoVisits;

/*
 * A film comes in pieces, with going on after a break (plan-WP-23 decisions 1 to 4). Two requests at the same moment stand in
 * Schema/Concurrency/Wp23UploadRaceTest; the end of old uploads in EndOldUploadsTest.
 */

/** The film of these tests: 2,500 bytes in pieces of 1,000, so three pieces, the last one of 500. */
const UPLOAD_SIZE = 2500;
const UPLOAD_PIECE = 1000;

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->storage = config('filesystems.disks.s3');
    $this->doctor = VideoFixtures::doctor();
    $this->login = VideoFixtures::onConsole($this->doctor);
    $this->video = VideoFixtures::withoutFilm($this->doctor);
});

afterEach(function (): void {
    filmUploadStore($this->storage);
    ContentFixtures::removeObjects();
    File::deleteDirectory(config()->string('core.films.folder'));
});

/** The store is reached like this from now on. */
function filmUploadStore(array $disk): void
{
    config(['filesystems.disks.s3' => $disk]);
    app()->forgetInstance(FileStore::class);
}

function filmUploadBytes(string $major = 'isom'): string
{
    $head = pack('N', 24).'ftyp'.$major.pack('N', 512).$major.'mp41';

    return $head.substr(str_repeat('0123456789abcdef', 200), 0, UPLOAD_SIZE - strlen($head));
}

function filmUploadPart(string $film, int $number): string
{
    return substr($film, ($number - 1) * UPLOAD_PIECE, UPLOAD_PIECE);
}

function filmUploadUrl(HealthVideo $video, string $step = ''): string
{
    return ($video->publisher_type === 'company' ? '/admin' : '/console')."/videos/{$video->id}/upload{$step}";
}

/** @param array<string, mixed> $more */
function filmUploadOpen(HealthVideo $video, int $size = UPLOAD_SIZE, string $extension = 'mp4', array $more = []): TestResponse
{
    return VideoFixtures::send('POST', filmUploadUrl($video), ['size_bytes' => $size, 'extension' => $extension, ...$more]);
}

/** @param array<string, string> $more */
function filmUploadPut(HealthVideo $video, int $number, string $bytes, ?string $sha256 = null, array $more = []): TestResponse
{
    return test()->call('PUT', filmUploadUrl($video, "/{$number}"), [], [], [], [
        'HTTP_ACCEPT' => 'application/json', 'HTTP_ACCEPT_LANGUAGE' => 'en', 'CONTENT_TYPE' => 'application/octet-stream',
        'HTTP_CONTENT_SHA256' => $sha256 ?? hash('sha256', $bytes), ...$more,
    ], $bytes);
}

function filmUploadComplete(HealthVideo $video): TestResponse
{
    return VideoFixtures::send('POST', filmUploadUrl($video, '/complete'));
}

/** "Cancel", with what the page believes has arrived. */
function filmUploadStop(HealthVideo $video, int $known): TestResponse
{
    return VideoFixtures::send('DELETE', filmUploadUrl($video), ['arrived_bytes' => $known]);
}

/** An open upload of the film of these tests, with these pieces really stored. */
function filmUploadWith(HealthVideo $video, int ...$numbers): HealthVideoUpload
{
    $upload = VideoFixtures::upload($video, UPLOAD_SIZE, over: ['piece_bytes' => UPLOAD_PIECE]);
    foreach ($numbers as $number) {
        filmUploadPut($video, $number, filmUploadPart(filmUploadBytes(), $number))->assertNoContent();
    }

    return $upload;
}

function filmUploadLiveFiles(): int
{
    return StoredFile::query()->whereNull('deleted_at')->where('object_key', 'like', 'film-pieces/%')->count();
}

/** The answer is this problem with words, and nothing is told that a log or a proxy should not know. */
function filmUploadExpect(TestResponse $answer, int $status, string $code): void
{
    expect([$answer->getStatusCode(), $answer->json('code')])->toBe([$status, $code])
        ->and((string) $answer->json('detail'))->not->toBe('')->not->toContain('videos_common');
}

// ---- opening

it('opens an upload and says how the film is cut', function (): void {
    $answer = filmUploadOpen($this->video, 20_000_000)->assertCreated();

    expect(VideoPagesContract::typeMismatches('FilmUploadState', $answer->json()))->toBe([])
        ->and($answer->json())->toBe([
            'sizeBytes' => 20_000_000, 'pieceBytes' => 8 * 1024 * 1024, 'pieces' => 3, 'expiresAt' => '2027-01-17T06:00:00Z', 'arrived' => [],
        ])
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store');

    $upload = HealthVideoUpload::query()->sole();
    expect($upload->status)->toBe('open')
        ->and($upload->user_id)->toBe($this->login->id)
        ->and($upload->wording_version)->toBeNull()
        ->and($this->video->refresh()->status)->toBe('draft');
});

it('gives the open upload again for a film of the same size, and refuses another size', function (): void {
    filmUploadOpen($this->video)->assertCreated();
    filmUploadOpen($this->video)->assertOk()->assertJsonPath('sizeBytes', UPLOAD_SIZE);
    filmUploadExpect(filmUploadOpen($this->video, UPLOAD_SIZE + 1), 409, 'upload_running');

    expect(HealthVideoUpload::query()->count())->toBe(1);
});

it('gives the open upload again also when a limit was reached meanwhile', function (): void {
    filmUploadWith($this->video, 1);
    SignUpFixtures::setting('videos.uploads_per_month', 1);
    SignUpFixtures::setting('videos.max_upload_mb', 50);
    VideoFixtures::freeRoom(0);

    filmUploadOpen($this->video)->assertOk()->assertJsonPath('arrived.0.number', 1);
});

it('refuses a film that is too large, one byte over', function (): void {
    SignUpFixtures::setting('videos.max_upload_mb', 100);
    $tooLarge = filmUploadOpen($this->video, 100 * 1024 ** 2 + 1);
    filmUploadExpect($tooLarge, 413, 'video_too_large');
    // The number of the setting, not one that stands in the words.
    expect($tooLarge->json('detail'))->toContain('100 MB');
    filmUploadOpen($this->video, 100 * 1024 ** 2)->assertCreated();
});

it('refuses a file by its ending before the first byte', function (string $extension, string $code): void {
    filmUploadExpect(filmUploadOpen($this->video, extension: $extension), 422, $code);
    expect(HealthVideoUpload::query()->count())->toBe(0);
})->with([['3gp', 'kind_not_taken'], ['3G2', 'kind_not_taken'], ['webm', 'not_a_film'], ['m3u8', 'not_a_film'], ['pdf', 'not_a_film']]);

it('takes MOV, also in capitals', fn () => filmUploadOpen($this->video, extension: 'MOV')->assertCreated());

it('refuses a size that is none', function (mixed $size): void {
    VideoFixtures::send('POST', filmUploadUrl($this->video), ['size_bytes' => $size, 'extension' => 'mp4'])->assertStatus(422)->assertJsonValidationErrors('size_bytes');
})->with([0, -5, 'many', null, 1.5]);

it('refuses a film for a video that does not take one now', function (string $state, string $code): void {
    $video = VideoFixtures::video($this->doctor, $state);
    filmUploadExpect(filmUploadOpen($video), 409, $code);
})->with([
    ['processing', 'video_state_changed'], ['ready', 'video_state_changed'], ['in_review', 'video_in_review'],
    ['rejected', 'video_state_changed'], ['published', 'video_is_live'], ['unpublished', 'video_state_changed'],
    // It has its original: "try again" or "another film", else the cutter would take the old one.
    ['failed', 'video_state_changed'],
]);

it('takes a film after a failure that left no original', function (): void {
    $this->video->update(['status' => 'processing']);
    $this->video->update(['status' => 'failed', 'fail_code' => 'damaged']);
    $old = VideoFixtures::upload($this->video, status: 'complete');

    filmUploadOpen($this->video)->assertCreated();
    expect($old->refresh()->status)->toBe('ended');
});

it('lets one person send one film at a time', function (): void {
    $other = VideoFixtures::withoutFilm($this->doctor);
    $upload = VideoFixtures::upload($other);
    filmUploadExpect(filmUploadOpen($this->video), 409, 'upload_running');

    // Its time is over, though the job that ends it has not come by yet.
    $this->clock->set($upload->expires_at);
    VideoFixtures::onConsole($this->doctor);
    filmUploadOpen($this->video)->assertCreated();
});

it('counts the videos that are not sent yet', function (): void {
    SignUpFixtures::setting('videos.unfinished_per_person', 3);
    foreach (['ready', 'failed', 'published', 'rejected'] as $state) {
        VideoFixtures::video($this->doctor, $state);
    }
    filmUploadOpen($this->video)->assertCreated();
    DB::table('health_video_uploads')->delete();

    VideoFixtures::video($this->doctor);
    filmUploadExpect(filmUploadOpen($this->video), 409, 'too_many_unfinished');
});

it('counts the uploads of a doctor in this month of Dhaka, also those that came to nothing', function (): void {
    SignUpFixtures::setting('videos.uploads_per_month', 2);
    $done = VideoFixtures::video($this->doctor, 'published');
    // 31 December, 23:59 in Dhaka, and 1 January, 00:00.
    VideoFixtures::upload($done, status: 'used', over: ['created_at' => '2026-12-31T17:59:59Z']);
    VideoFixtures::upload($done, status: 'ended', over: ['created_at' => '2026-12-31T18:00:00Z']);
    filmUploadOpen($this->video)->assertCreated();
    app(EndUpload::class)->ofVideo($this->video->id);

    filmUploadExpect(filmUploadOpen($this->video), 409, 'monthly_limit');
});

it('still counts an upload of this month when its video is deleted', function (): void {
    SignUpFixtures::setting('videos.uploads_per_month', 2);
    $done = VideoFixtures::video($this->doctor, 'ready');
    VideoFixtures::upload($done, status: 'used');
    filmUploadOpen($this->video)->assertCreated();
    foreach ([$done, $this->video] as $video) {
        VideoFixtures::send('DELETE', "/console/videos/{$video->id}", ['version' => VideoFixtures::version($video)])->assertStatus(303);
    }
    $next = VideoFixtures::withoutFilm($this->doctor);

    filmUploadExpect(filmUploadOpen($next), 409, 'monthly_limit');
    expect(HealthVideoUpload::query()->whereNull('video_id')->orderBy('status')->pluck('status')->all())->toBe(['ended', 'used']);

    // 1 February, 00:00 in Dhaka: a new month begins at nothing.
    $this->clock->set('2027-01-31T18:00:00Z');
    VideoFixtures::onConsole($this->doctor);
    filmUploadOpen($next)->assertCreated();
});

it('takes no film when there is no room for it, or when nobody knows', function (?int $free): void {
    VideoFixtures::freeRoom($free);
    filmUploadExpect(filmUploadOpen($this->video), 503, 'storage_low');
    expect(HealthVideoUpload::query()->count())->toBe(0);
})->with([null, 0, 50 * 1024 ** 3 + 3 * UPLOAD_SIZE - 1]);

it('answers a suspended doctor with the reason, at every step', function (): void {
    filmUploadWith($this->video);
    DB::table('doctors')->where('id', $this->doctor->id)->update(['status' => 'suspended', 'is_bookable' => false]);

    filmUploadExpect(filmUploadOpen($this->video), 403, 'doctor_suspended');
    filmUploadExpect(filmUploadPut($this->video, 1, filmUploadPart(filmUploadBytes(), 1)), 403, 'doctor_suspended');
    filmUploadExpect(filmUploadComplete($this->video), 403, 'doctor_suspended');
});

// ---- a company film

it('keeps the promises of a company film with the upload', function (): void {
    $staff = VideoFixtures::onAdmin('CE');
    $video = VideoFixtures::company(over: ['source_file_id' => null, 'duration_seconds' => null, 'uploaded_by' => $staff->id]);
    $given = array_fill_keys(VideoPromises::KEYS, true);

    filmUploadExpect(filmUploadOpen($video), 422, 'promises_missing');
    filmUploadExpect(filmUploadOpen($video, more: ['promises' => [...$given, 'people' => false], 'wording_version' => VideoPromises::VERSION]), 422, 'promises_missing');
    filmUploadExpect(filmUploadOpen($video, more: ['promises' => $given, 'wording_version' => '2020-01-1']), 409, 'wording_changed');
    filmUploadOpen($video, more: ['promises' => $given, 'wording_version' => VideoPromises::VERSION])->assertCreated();

    $upload = HealthVideoUpload::query()->sole();
    expect($upload->wording_version)->toBe(VideoPromises::VERSION)
        ->and($upload->promised_at?->toIso8601ZuluString())->toBe('2027-01-15T06:00:00Z')
        ->and($upload->user_id)->toBe($staff->id);

    // After a break nobody promises again: the pieces that are there prove that it is the same film.
    filmUploadPut($video, 1, filmUploadBytes())->assertNoContent();
    filmUploadOpen($video)->assertOk();
});

/** A company film on its way since 20 minutes, promised with these words by the person who is signed in. */
function filmUploadCompany(string $wording = VideoPromises::VERSION, int ...$numbers): HealthVideoUpload
{
    $staff = VideoFixtures::onAdmin('CE');
    $video = VideoFixtures::company(over: ['source_file_id' => null, 'duration_seconds' => null, 'uploaded_by' => $staff->id]);
    $upload = VideoFixtures::upload($video, UPLOAD_SIZE, over: ['piece_bytes' => UPLOAD_PIECE, 'wording_version' => $wording, 'promised_at' => now()]);
    foreach ($numbers as $number) {
        filmUploadPut($video, $number, filmUploadPart(filmUploadBytes(), $number))->assertNoContent();
    }
    test()->clock->advance('20 minutes');

    return $upload;
}

it('asks for the promises again before a company film goes on with other words, another person or no piece', function (string $why): void {
    $upload = filmUploadCompany($why === 'other words' ? '2020-01-1' : VideoPromises::VERSION, ...($why === 'no piece' ? [] : [1]));
    if ($why === 'another person') {
        VideoFixtures::onAdmin('CE');
    }
    $person = (string) auth()->id();
    $video = HealthVideo::query()->findOrFail($upload->video_id);
    $given = array_fill_keys(VideoPromises::KEYS, true);
    $before = $upload->refresh()->getAttributes();

    filmUploadExpect(filmUploadOpen($video), 422, 'promises_missing');
    filmUploadExpect(filmUploadOpen($video, more: ['promises' => [...$given, 'rights' => false], 'wording_version' => VideoPromises::VERSION]), 422, 'promises_missing');
    filmUploadExpect(filmUploadOpen($video, more: ['promises' => $given, 'wording_version' => '2020-01-1']), 409, 'wording_changed');
    expect($upload->refresh()->getAttributes())->toBe($before);

    filmUploadOpen($video, more: ['promises' => $given, 'wording_version' => VideoPromises::VERSION])
        ->assertOk()->assertJsonCount($why === 'no piece' ? 0 : 1, 'arrived');
    expect(HealthVideoUpload::query()->sole()->id)->toBe($upload->id)
        ->and($upload->refresh()->wording_version)->toBe(VideoPromises::VERSION)
        ->and($upload->promised_at?->toIso8601ZuluString())->toBe('2027-01-15T06:20:00Z')
        ->and($upload->user_id)->toBe($person)
        ->and($upload->expires_at->toIso8601ZuluString())->toBe('2027-01-17T06:00:00Z');
})->with(['other words', 'another person', 'no piece']);

it('counts a company film that another person goes on with as a film of that person', function (string $code): void {
    $upload = filmUploadCompany(VideoPromises::VERSION, 1);
    $video = HealthVideo::query()->findOrFail($upload->video_id);
    $own = VideoFixtures::company(over: ['source_file_id' => null, 'duration_seconds' => null, 'uploaded_by' => VideoFixtures::onAdmin('CE')->id]);
    if ($code === 'upload_running') {
        VideoFixtures::upload($own);
    } else {
        SignUpFixtures::setting('videos.unfinished_per_person', 1);
    }

    filmUploadExpect(filmUploadOpen($video, more: ['promises' => array_fill_keys(VideoPromises::KEYS, true), 'wording_version' => VideoPromises::VERSION]), 409, $code);
    expect($upload->refresh()->user_id)->toBe($video->uploaded_by)->and($upload->status)->toBe('open');
})->with(['upload_running', 'too_many_unfinished']);

it('takes the pieces and the end of a company film only from the person who promised', function (): void {
    $upload = filmUploadCompany(VideoPromises::VERSION, 1, 2);
    $video = HealthVideo::query()->findOrFail($upload->video_id);
    $film = filmUploadBytes();
    $other = VideoFixtures::onAdmin('CE');
    $before = $upload->refresh()->getAttributes();

    filmUploadExpect(filmUploadPut($video, 3, filmUploadPart($film, 3)), 409, 'upload_of_somebody_else');
    // Not even whether a piece is there.
    filmUploadExpect(filmUploadPut($video, 1, filmUploadPart($film, 1)), 409, 'upload_of_somebody_else');
    filmUploadExpect(filmUploadComplete($video), 409, 'upload_of_somebody_else');
    expect($upload->refresh()->getAttributes())->toBe($before)->and(filmUploadLiveFiles())->toBe(2);

    // With the own promises it goes on from what is there.
    filmUploadOpen($video, more: ['promises' => array_fill_keys(VideoPromises::KEYS, true), 'wording_version' => VideoPromises::VERSION])->assertOk();
    filmUploadPut($video, 3, filmUploadPart($film, 3))->assertNoContent();
    filmUploadComplete($video)->assertNoContent();
    expect([$upload->refresh()->status, $upload->user_id])->toBe(['complete', $other->id]);
});

it('does not hand a whole company film over for somebody else, and says yes to anybody once it is done', function (): void {
    $upload = filmUploadCompany(VideoPromises::VERSION, 1, 2, 3);
    $video = HealthVideo::query()->findOrFail($upload->video_id);
    $owner = auth()->user();
    VideoFixtures::onAdmin('CE');
    filmUploadExpect(filmUploadComplete($video), 409, 'upload_of_somebody_else');
    expect($upload->refresh()->status)->toBe('open')->and(HealthVideoRun::query()->count())->toBe(0)
        ->and($video->refresh()->status)->toBe('draft');

    $upload->update(['status' => 'complete']);
    $before = $upload->refresh()->getAttributes();
    filmUploadComplete($video)->assertNoContent();
    expect($upload->refresh()->getAttributes())->toBe($before)->and($upload->user_id)->toBe($owner?->getAuthIdentifier())
        ->and(HealthVideoRun::query()->count())->toBe(0);
});

it('changes nothing for a doctor, whose upload is always the own one', function (): void {
    filmUploadOpen($this->video)->assertCreated();
    filmUploadPut($this->video, 1, filmUploadBytes())->assertNoContent();
    filmUploadComplete($this->video)->assertNoContent();
    expect(HealthVideoUpload::query()->sole()->user_id)->toBe($this->login->id);
});

it('lets the pieces and the end of a company film through when the words have changed meanwhile', function (): void {
    $upload = filmUploadCompany('2020-01-1', 1);
    $video = HealthVideo::query()->findOrFail($upload->video_id);

    filmUploadPut($video, 2, filmUploadPart(filmUploadBytes(), 2))->assertNoContent();
    filmUploadPut($video, 3, filmUploadPart(filmUploadBytes(), 3))->assertNoContent();
    filmUploadComplete($video)->assertNoContent();
    expect($upload->refresh()->status)->toBe('complete')->and($upload->wording_version)->toBe('2020-01-1');
});

it('holds staff to one film at a time and to the unsent videos, not to a number a month', function (): void {
    $staff = VideoFixtures::onAdmin('CE');
    $promised = ['promises' => array_fill_keys(VideoPromises::KEYS, true), 'wording_version' => VideoPromises::VERSION];
    $empty = ['source_file_id' => null, 'duration_seconds' => null, 'uploaded_by' => $staff->id];
    SignUpFixtures::setting('videos.uploads_per_month', 1);
    SignUpFixtures::setting('videos.unfinished_per_person', 2);
    [$first, $second] = [VideoFixtures::company(over: $empty), VideoFixtures::company(over: $empty)];

    filmUploadOpen($first, more: $promised)->assertCreated();
    filmUploadExpect(filmUploadOpen($second, more: $promised), 409, 'upload_running');
    app(EndUpload::class)->ofVideo($first->id);
    filmUploadOpen($second, more: $promised)->assertCreated();
    app(EndUpload::class)->ofVideo($second->id);

    VideoFixtures::company(over: $empty);
    filmUploadExpect(filmUploadOpen($second, more: $promised), 409, 'too_many_unfinished');
});

// ---- the pieces

it('takes the pieces in any order and tells which ones it has', function (): void {
    $film = filmUploadBytes();
    $upload = filmUploadWith($this->video, 3, 1);

    $state = VideoFixtures::send('GET', filmUploadUrl($this->video))->assertOk();
    expect(VideoPagesContract::typeMismatches('FilmUploadState', $state->json()))->toBe([])
        ->and((string) $state->headers->get('Cache-Control'))->toContain('no-store')
        ->and($state->json('arrived'))->toBe([
            ['number' => 1, 'sizeBytes' => 1000, 'sha256' => hash('sha256', filmUploadPart($film, 1))],
            ['number' => 3, 'sizeBytes' => 500, 'sha256' => hash('sha256', filmUploadPart($film, 3))],
        ]);

    $file = StoredFile::query()->findOrFail($upload->arrived()->where('number', 3)->value('file_id'));
    expect($file->object_key)->toBe("film-pieces/{$upload->id}/3/{$file->id}")
        ->and($file->bucket->value)->toBe('staging')
        ->and(app(FileStore::class)->read($file))->toBe(filmUploadPart($film, 3));
});

it('takes the same piece twice as one, also when the room has gone meanwhile', function (): void {
    filmUploadWith($this->video, 1);
    VideoFixtures::freeRoom(0);
    filmUploadPut($this->video, 1, filmUploadPart(filmUploadBytes(), 1))->assertNoContent();

    expect(filmUploadLiveFiles())->toBe(1);
});

it('says when it is another film', function (): void {
    filmUploadWith($this->video, 1, 2);
    filmUploadExpect(filmUploadPut($this->video, 2, str_repeat('z', UPLOAD_PIECE)), 409, 'other_film');
    expect(filmUploadLiveFiles())->toBe(2);
});

it('refuses a piece with a wrong size, a wrong code or a number too high', function (): void {
    filmUploadWith($this->video, 1);
    $second = filmUploadPart(filmUploadBytes(), 2);

    filmUploadExpect(filmUploadPut($this->video, 2, substr($second, 1)), 422, 'piece_wrong_size');
    filmUploadExpect(filmUploadPut($this->video, 2, "{$second}x"), 422, 'piece_wrong_size');
    filmUploadExpect(filmUploadPut($this->video, 3, $second), 422, 'piece_wrong_size');
    filmUploadExpect(filmUploadPut($this->video, 2, ''), 422, 'piece_wrong_size');
    filmUploadExpect(filmUploadPut($this->video, 2, $second, str_repeat('0', 64)), 422, 'piece_wrong_code');
    filmUploadExpect(filmUploadPut($this->video, 2, $second, 'abc'), 422, 'piece_wrong_code');
    filmUploadExpect(filmUploadPut($this->video, 4, $second), 422, 'piece_unknown');

    expect(filmUploadLiveFiles())->toBe(1);
    filmUploadPut($this->video, 2, $second, strtoupper(hash('sha256', $second)))->assertNoContent();
});

it('looks at the first piece, and leaves nothing behind when it is no film', function (string $first, string $code): void {
    filmUploadWith($this->video);
    filmUploadExpect(filmUploadPut($this->video, 1, str_pad($first, UPLOAD_PIECE, 'x')), 422, $code);

    expect(filmUploadLiveFiles())->toBe(0)
        ->and(HealthVideoUpload::query()->count())->toBe(0);
    // So the right film can be chosen at once.
    filmUploadOpen($this->video, 999)->assertCreated();
})->with([
    'a PDF' => ["%PDF-1.7\n", 'not_a_film'],
    'a playlist' => ["#EXTM3U\nfile:///etc/passwd\n", 'not_a_film'],
    'an old phone' => [pack('N', 20).'ftyp3gp4'.pack('N', 0).'3gp4', 'kind_not_taken'],
]);

it('ends the upload when the first piece is no film and others are there already', function (): void {
    $upload = filmUploadWith($this->video, 2);
    filmUploadExpect(filmUploadPut($this->video, 1, str_repeat('x', UPLOAD_PIECE)), 422, 'not_a_film');

    expect($upload->refresh()->status)->toBe('ended');
});

it('takes no piece after the time, and none for an upload that ended', function (): void {
    $upload = filmUploadWith($this->video, 1);
    $this->clock->set($upload->expires_at);
    VideoFixtures::onConsole($this->doctor);

    filmUploadExpect(filmUploadPut($this->video, 2, filmUploadPart(filmUploadBytes(), 2)), 409, 'upload_ended');
    filmUploadExpect(filmUploadComplete($this->video), 409, 'upload_ended');
    VideoFixtures::send('GET', filmUploadUrl($this->video))->assertNotFound();

    // The same film again starts a new upload, though the job has not come by yet.
    filmUploadOpen($this->video)->assertCreated()->assertJsonPath('arrived', []);
    expect($upload->refresh()->status)->toBe('ended');
});

it('answers without an upload', function (): void {
    // Whoever sends without one was sending before it was thrown away.
    filmUploadExpect(filmUploadPut($this->video, 1, 'x'), 409, 'upload_stopped');
    filmUploadExpect(filmUploadComplete($this->video), 409, 'upload_stopped');
    VideoFixtures::send('GET', filmUploadUrl($this->video))->assertNotFound();
});

it('lets the film wait while the disk is full, and moves its end on by that time', function (): void {
    $upload = filmUploadWith($this->video, 1);
    $second = filmUploadPart(filmUploadBytes(), 2);

    $this->clock->advance('47 hours');
    VideoFixtures::onConsole($this->doctor);
    VideoFixtures::freeRoom(0);
    $answer = filmUploadPut($this->video, 2, $second);
    filmUploadExpect($answer, 503, 'storage_low');
    expect($answer->json('detail'))->toContain('waits')
        ->and($upload->refresh()->waiting_since?->toIso8601ZuluString())->toBe('2027-01-17T05:00:00Z');

    // Longer than the hour that was left. The first moment counts, and the page sees an end that lies ahead.
    $this->clock->advance('90 minutes');
    VideoFixtures::onConsole($this->doctor);
    filmUploadExpect(filmUploadPut($this->video, 2, $second), 503, 'storage_low');
    VideoFixtures::send('GET', filmUploadUrl($this->video))->assertOk()->assertJsonPath('expiresAt', '2027-01-17T07:30:00Z');

    VideoFixtures::freeRoom(PHP_INT_MAX);
    filmUploadPut($this->video, 2, $second)->assertNoContent();
    expect($upload->refresh()->waiting_since)->toBeNull()
        ->and($upload->expires_at->toIso8601ZuluString())->toBe('2027-01-17T07:30:00Z');
});

it('says of a film that waited too long what it says of one whose time ran out', function (int $free): void {
    $upload = filmUploadWith($this->video, 1);
    $upload->update(['waiting_since' => now()]);
    $this->clock->advance('48 hours');
    VideoFixtures::onConsole($this->doctor);
    VideoFixtures::freeRoom($free);
    $before = $upload->refresh()->getAttributes();

    filmUploadExpect(filmUploadPut($this->video, 2, filmUploadPart(filmUploadBytes(), 2)), 409, 'upload_ended');
    filmUploadExpect(filmUploadComplete($this->video), 409, 'upload_ended');
    VideoFixtures::send('GET', filmUploadUrl($this->video))->assertNotFound();
    expect($upload->refresh()->getAttributes())->toBe($before);
})->with(['the disk is still full' => 0, 'room is back' => PHP_INT_MAX]);

it('takes another film after one that waited too long, for this video or for another one', function (bool $isThisVideo): void {
    $upload = filmUploadWith($this->video, 1);
    $upload->update(['waiting_since' => now()]);
    $this->clock->advance('48 hours');
    VideoFixtures::onConsole($this->doctor);

    filmUploadOpen($isThisVideo ? $this->video : VideoFixtures::withoutFilm($this->doctor))->assertCreated();
    expect($upload->refresh()->status)->toBe($isThisVideo ? 'ended' : 'open');
})->with([true, false]);

it('keeps nothing of a piece the store did not take, and takes it when the store is back', function (): void {
    $upload = filmUploadWith($this->video, 1);
    $second = filmUploadPart(filmUploadBytes(), 2);
    filmUploadStore(['endpoint' => 'http://127.0.0.1:9', 'retries' => 0] + $this->storage);
    expect(filmUploadPut($this->video, 2, $second)->getStatusCode())->toBeGreaterThanOrEqual(500)
        ->and($upload->arrived()->count())->toBe(1)
        ->and($upload->refresh()->status)->toBe('open');

    filmUploadStore($this->storage);
    filmUploadPut($this->video, 2, $second)->assertNoContent();
});

// ---- the session

it('counts a piece as activity, but not one the page sent while nobody was there', function (): void {
    filmUploadWith($this->video);
    $began = now()->getTimestamp();
    $film = filmUploadBytes();

    $this->clock->advance('20 minutes');
    filmUploadPut($this->video, 1, filmUploadPart($film, 1), more: ['HTTP_X_DORODI_POLL' => '1'])->assertNoContent();
    expect(session(SignInFlow::SESSION_LAST_ACTIVITY))->toBe($began);

    $this->clock->advance('5 minutes');
    filmUploadPut($this->video, 2, filmUploadPart($film, 2))->assertNoContent();
    expect(session(SignInFlow::SESSION_LAST_ACTIVITY))->toBe($began + 25 * 60);
});

it('takes no piece after the session has ended, though pieces kept coming, and goes on after a new sign-in', function (): void {
    $upload = filmUploadWith($this->video);
    $film = filmUploadBytes();
    $poll = ['HTTP_X_DORODI_POLL' => '1'];

    $this->clock->advance('29 minutes');
    filmUploadPut($this->video, 1, filmUploadPart($film, 1), more: $poll)->assertNoContent();
    $this->clock->advance('1 minute');
    filmUploadPut($this->video, 2, filmUploadPart($film, 2), more: $poll)->assertRedirect('/console/sign-in');
    expect($upload->arrived()->count())->toBe(1)->and($upload->refresh()->status)->toBe('open');

    VideoFixtures::onConsole($this->doctor);
    filmUploadPut($this->video, 2, filmUploadPart($film, 2))->assertNoContent();
});

// ---- the whole film

it('hands the whole film over: the upload, the video, one run and the audit in one go', function (): void {
    $upload = filmUploadWith($this->video, 1, 2, 3);
    filmUploadComplete($this->video)->assertNoContent();

    $run = HealthVideoRun::query()->sole();
    expect($upload->refresh()->status)->toBe('complete')
        ->and($this->video->refresh()->status)->toBe('processing')
        ->and([$run->video_id, $run->status, $run->tries])->toBe([$this->video->id, 'waiting', 0]);

    $audit = DB::table('audit_logs')->where('subject_id', $this->video->id)->where('action', 'video.film_arrived')->sole();
    expect($audit->actor_user_id)->toBe($this->login->id);

    // A second press, or an answer that got lost.
    filmUploadComplete($this->video)->assertNoContent();
    expect(HealthVideoRun::query()->count())->toBe(1);
    // A late piece of the other tab does no harm.
    filmUploadExpect(filmUploadPut($this->video, 2, filmUploadPart(filmUploadBytes(), 2)), 409, 'video_state_changed');
    expect(filmUploadLiveFiles())->toBe(3);
});

it('answers a late "it is whole" the same while the cutter has the film', function (): void {
    VideoFixtures::upload($this->video, status: 'used');
    $this->video->update(['status' => 'processing']);
    filmUploadComplete($this->video)->assertNoContent();
    expect(HealthVideoRun::query()->count())->toBe(0);
});

it('empties the reason of the failure before when the new film is whole', function (): void {
    $this->video->update(['status' => 'processing']);
    $this->video->update(['status' => 'failed', 'fail_code' => 'damaged']);
    filmUploadWith($this->video, 1, 2, 3);
    filmUploadComplete($this->video)->assertNoContent();

    expect($this->video->refresh()->status)->toBe('processing')->and($this->video->fail_code)->toBeNull();
});

it('names the pieces that are missing', function (): void {
    filmUploadWith($this->video, 2);
    $answer = filmUploadComplete($this->video);
    filmUploadExpect($answer, 409, 'pieces_missing');
    expect($answer->json('missing'))->toBe([1, 3])
        ->and(HealthVideoRun::query()->count())->toBe(0)
        ->and($this->video->refresh()->status)->toBe('draft');
});

it('takes the whole film when only the last word came too late', function (): void {
    $upload = filmUploadWith($this->video, 1, 2, 3);
    $this->clock->set($upload->expires_at);
    VideoFixtures::onConsole($this->doctor);
    filmUploadComplete($this->video)->assertNoContent();
});

it('takes the whole film also when it waited too long for room', function (): void {
    filmUploadWith($this->video, 1, 2, 3)->update(['waiting_since' => now()]);
    $this->clock->advance('48 hours');
    VideoFixtures::onConsole($this->doctor);
    filmUploadComplete($this->video)->assertNoContent();
});

it('keeps nothing when one part of the handing over fails', function (): void {
    $upload = filmUploadWith($this->video, 1, 2, 3);
    HealthVideoRun::creating(fn () => throw new RuntimeException('the line is dead'));
    try {
        expect(filmUploadComplete($this->video)->getStatusCode())->toBe(500);
    } finally {
        HealthVideoRun::flushEventListeners();
    }

    expect($upload->refresh()->status)->toBe('open')->and($this->video->refresh()->status)->toBe('draft');
    filmUploadComplete($this->video)->assertNoContent();
});

// ---- the wrong film

it('throws a film away that is stopped by hand, so that another one is taken at once, here or for another video', function (string $where, int ...$there): void {
    $upload = filmUploadWith($this->video, ...$there);
    $second = VideoFixtures::withoutFilm($this->doctor);
    filmUploadExpect(filmUploadOpen($second), 409, 'upload_running');

    filmUploadStop($this->video, count($there) * UPLOAD_PIECE)->assertNoContent();
    // The answer got lost, and the page asks again.
    filmUploadStop($this->video, count($there) * UPLOAD_PIECE)->assertNoContent();
    expect($upload->fresh()?->status)->toBe($there === [] ? null : 'ended')->and($this->video->refresh()->status)->toBe('draft');
    VideoFixtures::send('GET', filmUploadUrl($this->video))->assertNotFound();
    // The other tab, which was sending it, reads why; its time is not over.
    filmUploadExpect(filmUploadPut($this->video, 3, filmUploadPart(filmUploadBytes(), 3)), 409, 'upload_stopped');
    filmUploadExpect(filmUploadComplete($this->video), 409, 'upload_stopped');

    filmUploadOpen($where === 'here' ? $this->video : $second, 999)->assertCreated()->assertJsonPath('arrived', []);
})->with([['here'], ['here', 1, 2], ['another video', 1], ['another video']]);

it('throws nothing away when more has arrived than the page knows, and says how much', function (): void {
    $upload = filmUploadWith($this->video, 1, 3);
    foreach ([0, 1000, 1499] as $known) {
        $answer = filmUploadStop($this->video, $known);
        filmUploadExpect($answer, 409, 'more_has_arrived');
        expect($answer->json('arrivedBytes'))->toBe(1500);
    }
    expect($upload->refresh()->status)->toBe('open')->and($upload->arrived()->count())->toBe(2)->and(filmUploadLiveFiles())->toBe(2);
    filmUploadPut($this->video, 2, filmUploadPart(filmUploadBytes(), 2))->assertNoContent();

    // The page may count the piece in that it was sending at that moment.
    filmUploadStop($this->video, UPLOAD_SIZE)->assertNoContent();
    expect($upload->refresh()->status)->toBe('ended');
});

it('wants to know what the page believes, and asks it only of who may have the video', function (mixed $known): void {
    $upload = filmUploadWith($this->video, 1);
    VideoFixtures::send('DELETE', filmUploadUrl($this->video), $known === 'nothing' ? [] : ['arrived_bytes' => $known])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    expect($upload->refresh()->status)->toBe('open');
})->with(['nothing', -1, 'all of it', null]);

it('counts a film for its month only when a part of it had arrived', function (): void {
    SignUpFixtures::setting('videos.uploads_per_month', 1);
    foreach ([1, 2, 3] as $time) {
        filmUploadOpen($this->video)->assertCreated();
        filmUploadStop($this->video, 0)->assertNoContent();
    }
    expect(HealthVideoUpload::query()->count())->toBe(0);

    filmUploadWith($this->video, 1);
    filmUploadStop($this->video, UPLOAD_PIECE)->assertNoContent();
    filmUploadExpect(filmUploadOpen($this->video), 409, 'monthly_limit');
});

it('stops no film that is whole', function (): void {
    $upload = filmUploadWith($this->video, 1, 2, 3);
    filmUploadComplete($this->video)->assertNoContent();

    filmUploadExpect(filmUploadStop($this->video, UPLOAD_SIZE), 409, 'video_state_changed');
    expect($upload->refresh()->status)->toBe('complete')->and($this->video->refresh()->status)->toBe('processing');
});

it('lets a company film be stopped only by the person whose upload it is', function (): void {
    $upload = filmUploadCompany(VideoPromises::VERSION, 1);
    $video = HealthVideo::query()->findOrFail($upload->video_id);
    $owner = $upload->user_id;
    VideoFixtures::onAdmin('CE');
    foreach ([0, UPLOAD_PIECE] as $known) {
        $answer = filmUploadStop($video, $known);
        filmUploadExpect($answer, 409, 'upload_of_somebody_else');
        expect($answer->json('arrivedBytes'))->toBeNull();
    }
    expect($upload->refresh()->only(['status', 'user_id']))->toBe(['status' => 'open', 'user_id' => $owner]);

    filmUploadOpen($video, more: ['promises' => array_fill_keys(VideoPromises::KEYS, true), 'wording_version' => VideoPromises::VERSION])->assertOk();
    filmUploadStop($video, UPLOAD_PIECE)->assertNoContent();
    expect($upload->refresh()->status)->toBe('ended');
});

it('takes no piece of the film that was stopped into the next one', function (): void {
    filmUploadWith($this->video, 1);
    filmUploadStop($this->video, UPLOAD_PIECE)->assertNoContent();
    filmUploadOpen($this->video, 3_000_000)->assertCreated();
    HealthVideoUpload::query()->where('status', 'open')->update(['piece_bytes' => UPLOAD_PIECE, 'pieces' => 3000]);

    $second = filmUploadPart(filmUploadBytes(), 2);
    filmUploadExpect(filmUploadPut($this->video, 2, $second, more: ['HTTP_FILM_SIZE' => (string) UPLOAD_SIZE]), 409, 'upload_stopped');
    expect(DB::table('health_video_upload_pieces')->count())->toBe(1);
    filmUploadPut($this->video, 2, $second, more: ['HTTP_FILM_SIZE' => '3000000'])->assertNoContent();
});

it('names the video whose film is on its way, and leads to it', function (string $side): void {
    if ($side === 'company') {
        $staff = VideoFixtures::onAdmin('CE');
        $empty = ['source_file_id' => null, 'duration_seconds' => null, 'uploaded_by' => $staff->id];
        [$first, $second] = [VideoFixtures::company(over: [...$empty, 'title' => 'Salt at home']), VideoFixtures::company(over: $empty)];
    } else {
        [$first, $second] = [VideoFixtures::withoutFilm($this->doctor, ['title' => 'Salt at home']), $this->video];
    }
    VideoFixtures::upload($first);
    $more = $side === 'company' ? ['promises' => array_fill_keys(VideoPromises::KEYS, true), 'wording_version' => VideoPromises::VERSION] : [];

    $answer = filmUploadOpen($second, more: $more);
    filmUploadExpect($answer, 409, 'upload_running');
    expect($answer->json('running'))->toBe(['title' => 'Salt at home', 'href' => PublicUrl::to(($side === 'company' ? '/admin' : '/console')."/videos/{$first->id}")])
        ->and((string) $answer->json('detail'))->not->toContain('Salt');

    // The film of this very video: the page knows its way out.
    expect(filmUploadOpen($first, 77, more: $more)->assertStatus(409)->json('running'))->toBeNull();
})->with(['doctor', 'company']);

it('says on the page whose film is on its way', function (): void {
    $upload = filmUploadCompany(VideoPromises::VERSION, 1);
    $video = HealthVideo::query()->findOrFail($upload->video_id);
    $isOwn = fn (): mixed => VideoVisits::open("/admin/videos/{$video->id}", 'admin/videos/show')['film']['uploaded']['isOwn'];
    expect($isOwn())->toBeTrue();
    VideoFixtures::onAdmin('ML');
    expect($isOwn())->toBeFalse();
});

// ---- who, and what is told

it('gives another doctor and staff without the key a 404 at every step', function (?string $role): void {
    filmUploadWith($this->video, 1);
    $role === null ? VideoFixtures::onConsole(VideoFixtures::doctor()) : VideoFixtures::onAdmin($role);
    $base = ($role === null ? '/console' : '/admin')."/videos/{$this->video->id}/upload";

    VideoFixtures::send('POST', $base, ['size_bytes' => UPLOAD_SIZE, 'extension' => 'mp4'])->assertNotFound();
    VideoFixtures::send('POST', $base)->assertNotFound();
    VideoFixtures::send('GET', $base)->assertNotFound();
    VideoFixtures::send('DELETE', $base)->assertNotFound();
    VideoFixtures::send('PUT', "{$base}/99")->assertNotFound();
    VideoFixtures::send('POST', "{$base}/complete")->assertNotFound();
})->with([null, 'CE']);

it('writes no title into the audit', function (): void {
    $this->video->update(['title' => 'Sample: a rare illness']);
    filmUploadWith($this->video, 1, 2, 3);
    filmUploadComplete($this->video)->assertNoContent();

    expect((string) json_encode(DB::table('audit_logs')->where('action', '!=', 'video.updated')->get()))->not->toContain('rare illness');
});
