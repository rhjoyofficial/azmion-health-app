<?php

declare(strict_types=1);

use App\Core\Files\BucketDisks;
use App\Core\Files\FileStore;
use App\Core\Files\Intake;
use App\Core\Files\Models\StoredFile;
use App\Modules\Calls\Actions\Consent\TakeConsentBack;
use App\Modules\Calls\Actions\Recording\DropPieces;
use App\Modules\Calls\Actions\Recording\SealPiece;
use App\Modules\Calls\Actions\Recording\SettleRecording;
use App\Modules\Calls\Actions\Room\BeginWithoutRecording;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Events\RecordingFinished;
use App\Modules\Calls\Events\RecordingPieceSealed;
use App\Modules\Calls\Jobs\BringBackupInJob;
use App\Modules\Calls\Jobs\SealTrackJob;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingReplay;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\LiveKit\Recorder;
use App\Modules\Calls\Support\NotATrack;
use App\Modules\Calls\Support\PieceName;
use App\Modules\Calls\Support\RecordingsCheck;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\ClearTracks;
use Tests\Support\ContentFixtures;
use Tests\Support\FakeRecorder;

uses(RefreshDatabase::class);

/*
 * plan-WP-16 decisions 24, 26, 27 and 29: from the clear file of the recorder to the sealed one, and nothing in clear is left anywhere,
 * whatever breaks off. The store is a real one (test buckets), the recorder a stand-in.
 */

/** A call of $seconds with a recorder, its room still open. */
function seal16_talk(int $seconds = 60): CallScene
{
    $scene = CallScene::booked();
    FakeRecorder::bind($scene->server);
    $scene->talking($seconds);

    return $scene;
}

/** The doctor ends; the look and the minute after it run. */
function seal16_end(CallScene $scene): void
{
    app()->forgetScopedInstances();
    app(EndCall::class)->byDoctor($scene->consultId, $scene->doctorLogin);
    $scene->look();
}

function seal16_minute(CallScene $scene): void
{
    $scene->clock->advance('1 minute');
    app()->forgetScopedInstances();
    BringBackupInJob::dispatchSync();
}

/** @return list<string> what still lies in clear for these pieces */
function seal16_clear(): array
{
    return RecordingTrack::query()->pluck('id')->flatMap(fn (string $id): array => array_keys(app(Intake::class)->keys(PieceName::folder($id))))->all();
}

beforeEach(function (): void {
    ClearTracks::alone();
    FakeRecorder::free(500);
});
afterEach(function (): void {
    foreach (seal16_clear() as $key) {
        app(Intake::class)->delete($key);
    }
    ContentFixtures::removeObjects();
});

it('seals every piece after the call, tells who works with it, and leaves nothing in clear', function (): void {
    Event::fake([RecordingPieceSealed::class, RecordingFinished::class]);
    $scene = seal16_talk(400);
    $pieces = RecordingTrack::query()->orderBy('id')->get();
    $pieces->each(fn (RecordingTrack $one) => ClearTracks::arrive($one));
    seal16_end($scene);
    seal16_minute($scene);

    $done = RecordingTrack::query()->orderBy('id')->get();
    $sound = $done->where('kind', 'audio')->firstOrFail();
    $file = StoredFile::query()->findOrFail($sound->file_id);
    $lies = ClearTracks::raw('recordings', $file->object_key);
    $recording = Recording::query()->sole();
    expect($done->pluck('status')->unique()->all())->toBe(['complete'])->and(seal16_clear())->toBe([])
        ->and($file->encryption->value)->toBe('pieces')->and($lies)->not->toContain('OpusHead')->not->toContain('a voice says')
        ->and(app(FileStore::class)->read($file))->toBe(ClearTracks::sound())
        ->and($sound->duration_ms)->toBe(300_000)->and($sound->offset_ms)->toBeGreaterThanOrEqual(0)->and($sound->clear_deleted_at)->not->toBeNull()
        ->and($recording->status)->toBeIn(['ready', 'partial'])
        ->and($recording->retention_until->equalTo($recording->ended_at->addYears(5)))->toBeTrue()->and($recording->video_retention_until?->equalTo($recording->ended_at->addYear()))->toBeTrue()
        ->and($recording->patient_replay_until?->equalTo($recording->ended_at->addDays(7)))->toBeTrue();
    Event::assertDispatchedTimes(RecordingPieceSealed::class, $done->count());
    Event::assertDispatched(RecordingPieceSealed::class, fn (RecordingPieceSealed $one): bool => $one->pieceId === $sound->id && $one->kind === 'audio' && $one->pieceNo === 1
        && $one->participantId === $sound->call_participant_id && $one->consultId === $scene->consultId && $one->durationMs === 300_000);
    Event::assertDispatchedTimes(RecordingFinished::class, 1);
});

it('waits for a file that is on its way, gives it up after a quarter of an hour, and takes it when it comes late', function (): void {
    Event::fake([RecordingFinished::class]);
    $scene = seal16_talk(330);
    [$late, $rest] = RecordingTrack::query()->orderBy('id')->get()->partition(fn (RecordingTrack $one, int $at): bool => $at === 0);
    seal16_end($scene);
    seal16_minute($scene);
    // Each as long as it really ran: a file that is shorter is a hole.
    $long = fn (RecordingTrack $one): ?string => $one->kind === 'audio' ? ClearTracks::sound((int) $one->started_at?->diffInMilliseconds($one->ended_at)) : null;
    $rest->each(fn (RecordingTrack $one) => ClearTracks::arrive($one->refresh(), $long($one)));
    seal16_minute($scene);
    $status = fn (): string => (string) Recording::query()->sole()->status;
    $piece = fn (): RecordingTrack => RecordingTrack::query()->findOrFail($late->firstOrFail()->id);
    expect($status())->toBe('processing')->and($piece()->status)->toBe('sealing');

    $scene->clock->advance('15 minutes');
    seal16_minute($scene);
    seal16_minute($scene);
    expect($piece()->only(['status', 'failed_reason']))->toBe(['status' => 'failed', 'failed_reason' => 'no_file'])->and($status())->toBe('partial')
        ->and(Recording::query()->sole()->gap_ms)->toBeGreaterThan(60_000);

    ClearTracks::arrive($piece(), $long($piece()));
    seal16_minute($scene);
    expect($piece()->status)->toBe('complete')->and($status())->toBe('ready')->and(Recording::query()->sole()->gap_ms)->toBe(0)->and(seal16_clear())->toBe([]);
    Event::assertDispatched(RecordingFinished::class, fn (RecordingFinished $one): bool => $one->status === 'ready');
});

it('goes on where it broke off: sealed already, the clear one still there', function (): void {
    $scene = seal16_talk(30);
    $piece = RecordingTrack::query()->orderBy('id')->firstOrFail();
    ClearTracks::arrive($piece);
    seal16_end($scene);
    seal16_minute($scene);
    $file = RecordingTrack::query()->findOrFail($piece->id)->file_id;
    expect($file)->not->toBeNull();
    $row = (array) DB::table('recording_tracks')->where('id', $piece->id)->first();
    $hash = is_resource($row['sha256']) ? (string) stream_get_contents($row['sha256']) : hex2bin(substr((string) $row['sha256'], 2));
    DB::table('recording_tracks')->insert([...$row, 'id' => $again = (string) Str::uuid7(), 'piece_no' => 90,
        'egress_id' => 'EG_again', 'status' => 'sealing', 'clear_deleted_at' => null, 'sha256' => DB::raw("decode('".bin2hex((string) $hash)."', 'hex')")]);
    ClearTracks::arrive(RecordingTrack::query()->findOrFail($again));

    expect(app(SealPiece::class)->handle($again))->toBeTrue()->and(RecordingTrack::query()->findOrFail($again)->only(['status', 'file_id']))->toBe(['status' => 'complete', 'file_id' => $file])
        ->and(seal16_clear())->toBe([]);
});

it('does not take something that is no sound for a sound', function (): void {
    $scene = seal16_talk(30);
    $piece = RecordingTrack::query()->where('kind', 'audio')->firstOrFail();
    DB::table('recording_tracks')->where('id', $piece->id)->update(['status' => 'sealing', 'ended_at' => $scene->clock->now()]);
    ClearTracks::arrive($piece, '<html>not a sound</html>');

    expect(fn () => app(SealPiece::class)->handle($piece->id))->toThrow(RuntimeException::class, 'no audio')
        ->and(RecordingTrack::query()->findOrFail($piece->id)->status)->toBe('sealing')->and(StoredFile::query()->where('bucket', 'recordings')->count())->toBe(0);
});

it('deletes a clear file nobody waits for: sent a second time, or of no piece of ours', function (): void {
    Log::spy();
    $scene = seal16_talk(30);
    $piece = RecordingTrack::query()->orderBy('id')->firstOrFail();
    ClearTracks::arrive($piece);
    seal16_end($scene);
    $key = ClearTracks::arrive($piece);
    ClearTracks::put($strange = PieceName::of((string) Str::uuid7()).'.ogg', 'whose is it');
    seal16_minute($scene);

    expect(app(Intake::class)->has($key))->toBeFalse()->and(app(Intake::class)->has($strange))->toBeFalse()
        ->and(StoredFile::query()->where('bucket', 'recordings')->whereNull('deleted_at')->count())->toBe(1);
});

it('keeps nothing of a consult that never began', function (): void {
    $scene = CallScene::booked();
    $recorder = FakeRecorder::bind($scene->server);
    $scene->clock->set(CalendarFixtures::at(CallScene::AT));
    $scene->enter($scene->doctorLogin);
    $scene->enter($scene->patient);
    $recorder->slow();
    $scene->run(15);
    $scene->clock->advance('1 second');
    $scene->start();
    RecordingTrack::query()->get()->each(fn (RecordingTrack $one) => ClearTracks::arrive($one));
    expect($scene->session()->gate_opened_at)->toBeNull()->and(RecordingTrack::query()->count())->toBe(4);
    DB::table('consults')->where('id', $scene->consultId)->update(['status' => 'cancelled']);
    $scene->look();
    seal16_minute($scene);

    expect(Recording::query()->sole()->status)->toBe('deleted')->and(RecordingTrack::query()->pluck('status')->unique()->all())->toBe(['deleted'])->and(seal16_clear())->toBe([])
        ->and(StoredFile::query()->where('bucket', 'recordings')->whereNull('deleted_at')->count())->toBe(0);
});

it('says how much is missing when the recorder died in the middle', function (): void {
    $scene = seal16_talk(60);
    $recorder = app(Recorder::class);
    $first = RecordingTrack::query()->pluck('id')->all();
    $recorder->die();
    $scene->run(45);
    RecordingTrack::query()->whereNotIn('id', $first)->get()->each(fn (RecordingTrack $one) => ClearTracks::arrive($one));
    $scene->run(300);
    seal16_end($scene);
    seal16_minute($scene);
    $scene->clock->advance('16 minutes');
    seal16_minute($scene);
    seal16_minute($scene);

    // One minute and the quarter until the look that saw it: the first pieces are lost, both voices at the same time, so it counts once.
    expect(Recording::query()->sole()->status)->toBe('partial')->and(Recording::query()->sole()->gap_ms)->toBeGreaterThanOrEqual(60_000)->toBeLessThan(120_000);
});

it('keeps the row of a call without a recording, with the clocks of its end', function (): void {
    $scene = CallScene::booked();
    FakeRecorder::bind($scene->server)->away();
    $scene->clock->set(CalendarFixtures::at(CallScene::AT));
    $scene->enter($scene->doctorLogin);
    $scene->enter($scene->patient);
    $scene->run(15);
    $scene->clock->advance('1 second');
    $scene->start();
    $scene->run(30);
    app()->forgetScopedInstances();
    app(BeginWithoutRecording::class)->handle($scene->doctorLogin, $scene->consultId);
    $scene->run(330);
    seal16_end($scene);
    app(SettleRecording::class)->handle($scene->consultId);

    expect(Recording::query()->sole()->only(['status', 'not_recorded_reason']))->toBe(['status' => 'not_recorded', 'not_recorded_reason' => 'recorder_away'])
        ->and(Recording::query()->sole()->ended_at)->not->toBeNull();
});

it('keeps what a recorder wrote that came back just before the end', function (): void {
    $scene = CallScene::booked();
    $recorder = FakeRecorder::bind($scene->server);
    $recorder->away();
    $scene->clock->set(CalendarFixtures::at(CallScene::AT));
    $scene->enter($scene->doctorLogin);
    $scene->enter($scene->patient);
    $scene->run(15);
    $scene->clock->advance('1 second');
    $scene->start();
    $scene->run(30);
    app()->forgetScopedInstances();
    app(BeginWithoutRecording::class)->handle($scene->doctorLogin, $scene->consultId);
    $recorder->away(false);
    $recorder->slow();
    $scene->run(330);
    expect(Recording::query()->sole()->status)->toBe('not_recorded')->and(RecordingTrack::query()->where('status', 'asked')->count())->toBe(4);

    $recorder->slow(false);
    RecordingTrack::query()->where('status', 'asked')->get()->each(fn (RecordingTrack $one) => ClearTracks::arrive($one));
    seal16_end($scene);
    seal16_minute($scene);
    expect(Recording::query()->sole()->only(['status', 'not_recorded_reason']))->toBe(['status' => 'partial', 'not_recorded_reason' => null])
        ->and(RecordingTrack::query()->where('status', 'complete')->count())->toBe(4);
});

it('says that nothing lies in clear only after it has asked the store', function (): void {
    $scene = seal16_talk(30);
    seal16_end($scene);
    seal16_minute($scene);
    $scene->clock->advance('16 minutes');
    seal16_minute($scene);
    $scene->clock->advance('8 days');
    expect(RecordingTrack::query()->pluck('status')->unique()->all())->toBe(['failed'])->and(RecordingTrack::query()->whereNotNull('clear_deleted_at')->count())->toBe(0);

    // The store does not answer: nobody knows, so nothing is said.
    $bucket = config('core.files.buckets.intake');
    config(['core.files.buckets.intake' => 'dorodi-no-such-bucket']);
    app()->forgetInstance(BucketDisks::class);
    expect(fn () => seal16_minute($scene))->toThrow(FilesystemException::class)->and(RecordingTrack::query()->whereNotNull('clear_deleted_at')->count())->toBe(0);

    config(['core.files.buckets.intake' => $bucket]);
    app()->forgetInstance(BucketDisks::class);
    seal16_minute($scene);
    expect(RecordingTrack::query()->whereNull('clear_deleted_at')->count())->toBe(0);
});

/**
 * One failed sound of a call that ended so many days ago, every other piece closed. The clock stands at the real time from here on: the
 * store writes its own time beside a file.
 */
function seal16_failed(int $daysOld): array
{
    $scene = seal16_talk(30);
    seal16_end($scene);
    seal16_minute($scene);
    $scene->clock->set(CarbonImmutable::createFromTimestampUTC(time()));
    FakeRecorder::free(500);
    $piece = RecordingTrack::query()->where('kind', 'audio')->orderBy('id')->firstOrFail();
    $then = $scene->clock->now()->subDays($daysOld);
    RecordingTrack::query()->whereKeyNot($piece->id)->update(['clear_deleted_at' => $then]);
    RecordingTrack::query()->whereKey($piece->id)->update(['status' => 'failed', 'failed_reason' => 'no_file', 'created_at' => $then, 'started_at' => $then, 'ended_at' => $then]);

    return [$scene, $piece];
}

/** So many tries to seal it, as its job does them, each a minute after the one before. */
function seal16_refused(CallScene $scene, RecordingTrack $piece, int $times = 1): void
{
    foreach (range(1, $times) as $ignored) {
        $scene->clock->advance('1 minute');
        expect(fn () => app(SealPiece::class)->handle($piece->id))->toThrow(NotATrack::class);
    }
}

const SEAL16_BROKEN = '<html>not a sound</html>';

it('seals a file that comes on the eighth day, and two rounds before that take nothing away', function (): void {
    [$scene, $piece] = seal16_failed(8);
    $key = ClearTracks::arrive($piece);
    Queue::fake([SealTrackJob::class]);
    seal16_minute($scene);
    seal16_minute($scene);
    expect(app(Intake::class)->has($key))->toBeTrue()->and($piece->refresh()->clear_deleted_at)->toBeNull();
    Queue::assertPushed(SealTrackJob::class, 2);

    expect(app(SealPiece::class)->handle($piece->id))->toBeTrue()->and($piece->refresh()->status)->toBe('complete')->and(app(Intake::class)->has($key))->toBeFalse();
});

it('deletes nothing after the queue stood still for 8 days: first it is really tried for a day', function (): void {
    Log::spy();
    [$scene, $piece] = seal16_failed(0);
    $key = ClearTracks::arrive($piece, SEAL16_BROKEN);
    Queue::fake([SealTrackJob::class]);
    $scene->clock->advance('8 days');
    seal16_minute($scene);
    expect(app(Intake::class)->has($key))->toBeTrue();
    seal16_refused($scene, $piece, 2);
    seal16_minute($scene);
    expect(app(Intake::class)->has($key))->toBeTrue()->and($piece->refresh()->clear_deleted_at)->toBeNull();

    $scene->clock->advance('1 day');
    seal16_minute($scene);
    expect(app(Intake::class)->has($key))->toBeFalse()->and($piece->refresh()->failed_reason)->toBe('never_sealed');
});

it('deletes a file that is refused for a week, and somebody hears of it', function (): void {
    Log::spy();
    [$scene, $piece] = seal16_failed(0);
    $key = ClearTracks::arrive($piece, SEAL16_BROKEN);
    Queue::fake([SealTrackJob::class]);
    seal16_refused($scene, $piece, 3);
    $scene->clock->advance('6 days');
    seal16_minute($scene);
    FakeRecorder::free(500);
    expect(app(Intake::class)->has($key))->toBeTrue()->and($piece->refresh()->clear_deleted_at)->toBeNull()->and($piece->refused_files[$key]['times'])->toBe(3)
        ->and(fn () => app(RecordingsCheck::class)->run())->toThrow(RuntimeException::class, 'have not come');
    Log::shouldNotHaveReceived('critical');

    $scene->clock->advance('1 day');
    // Its job is at work on it at this moment: the round leaves it alone.
    $lock = Cache::lock(SealTrackJob::lockOf($piece->id), 600);
    expect($lock->get())->toBeTrue();
    seal16_minute($scene);
    expect(app(Intake::class)->has($key))->toBeTrue();
    Log::shouldNotHaveReceived('critical');
    $lock->release();

    seal16_minute($scene);
    FakeRecorder::free(500);
    expect(app(Intake::class)->has($key))->toBeFalse()->and($piece->refresh()->clear_deleted_at)->not->toBeNull()->and($piece->failed_reason)->toBe('never_sealed');
    app()->forgetScopedInstances();
    app(RecordingsCheck::class)->run();
    Log::shouldHaveReceived('critical')->once();
});

it('deletes nothing while sealing itself is out of order, calls somebody once a day, and stays red', function (): void {
    Log::spy();
    [$scene, $piece] = seal16_failed(0);
    $key = ClearTracks::arrive($piece);
    Queue::fake([SealTrackJob::class]);
    $bucket = config('core.files.buckets.recordings');
    config(['core.files.buckets.recordings' => 'dorodi-no-such-bucket']);
    app()->forgetInstance(BucketDisks::class);
    app()->forgetScopedInstances();
    expect(fn () => app(SealPiece::class)->handle($piece->id))->toThrow(Exception::class)->and($piece->refresh()->refused_files)->toBe([]);
    $scene->clock->advance('9 days');
    seal16_minute($scene);
    seal16_minute($scene);
    FakeRecorder::free(500);
    expect(app(Intake::class)->has($key))->toBeTrue()->and($piece->refresh()->clear_deleted_at)->toBeNull()
        ->and(fn () => app(RecordingsCheck::class)->run())->toThrow(RuntimeException::class);
    Log::shouldHaveReceived('critical')->once();

    config(['core.files.buckets.recordings' => $bucket]);
    app()->forgetInstance(BucketDisks::class);
    app()->forgetScopedInstances();
    expect(app(SealPiece::class)->handle($piece->id))->toBeTrue()->and($piece->refresh()->status)->toBe('complete');
});

/** The same piece once more under another name, as the backup folder brings it. */
function seal16_second(RecordingTrack $piece, string $bytes, string $name = '-again'): string
{
    ClearTracks::put($key = PieceName::of($piece->id).$name.'.ogg', $bytes);

    return $key;
}

it('seals the good one of two files, whichever comes first, and says that the other was no copy of it', function (string $name): void {
    Log::spy();
    [$scene, $piece] = seal16_failed(0);
    ClearTracks::arrive($piece, SEAL16_BROKEN);
    seal16_second($piece, ClearTracks::sound(), $name);
    app(SealPiece::class)->handle($piece->id);

    expect($piece->refresh()->status)->toBe('complete')->and($piece->refused_files)->toBe([])->and(seal16_clear())->toBe([])
        ->and(app(FileStore::class)->read(StoredFile::query()->findOrFail($piece->file_id)))->toBe(ClearTracks::sound());
    Log::shouldHaveReceived('critical')->once();
})->with(['before it by name' => '-again', 'after it by name' => '.second']);

/** A longer recording of the same voice: more bytes than ClearTracks::sound(). */
function seal16_longer(): string
{
    return ClearTracks::sound(600_000, 'the same voice says something, and goes on to the end');
}

it('seals the largest of two readable files, also when the shorter one came first', function (): void {
    Log::spy();
    [, $piece] = seal16_failed(0);
    ClearTracks::arrive($piece);
    seal16_second($piece, seal16_longer());
    app(SealPiece::class)->handle($piece->id);

    expect($piece->refresh()->status)->toBe('complete')->and($piece->size_bytes)->toBe(strlen(seal16_longer()))->and(seal16_clear())->toBe([])
        ->and(app(FileStore::class)->read(StoredFile::query()->findOrFail($piece->file_id)))->toBe(seal16_longer());
});

/** @return array{CallScene, RecordingTrack} a piece that is complete with ClearTracks::sound() */
function seal16_complete(): array
{
    [$scene, $piece] = seal16_failed(0);
    ClearTracks::arrive($piece);
    app(SealPiece::class)->handle($piece->id);

    return [$scene, $piece->refresh()];
}

it('puts a larger file that comes later in the place of the shorter one, and drops the copies that were made of it', function (): void {
    [$scene, $piece] = seal16_complete();
    $old = $piece->file_id;
    $copy = RecordingReplay::factory()->create(['recording_id' => $piece->recording_id, 'status' => 'queued']);
    seal16_second($piece, seal16_longer());
    seal16_second($piece, 'a cut one', '-cut');
    Event::fake([RecordingPieceSealed::class]);
    seal16_minute($scene);

    $piece->refresh();
    expect($piece->status)->toBe('complete')->and($piece->file_id)->not->toBe($old)->and($piece->size_bytes)->toBe(strlen(seal16_longer()))
        ->and($piece->duration_ms)->toBe(600_000)->and($piece->clear_deleted_at)->not->toBeNull()->and(seal16_clear())->toBe([])
        ->and(StoredFile::query()->findOrFail($old)->isDeleted())->toBeTrue()->and($copy->refresh()->status)->toBe('expired')
        ->and(app(FileStore::class)->read(StoredFile::query()->findOrFail($piece->file_id)))->toBe(seal16_longer());
    Event::assertDispatchedTimes(RecordingPieceSealed::class, 1);
});

it('keeps the sealed one when the larger file is no film, and lets that go like every refused file', function (): void {
    [$scene, $piece] = seal16_complete();
    $sealed = $piece->file_id;
    $key = seal16_second($piece, str_repeat('no sound at all ', 5_000));
    seal16_minute($scene);
    seal16_minute($scene);
    expect(app(Intake::class)->has($key))->toBeTrue()->and($piece->refresh()->clear_deleted_at)->toBeNull()->and($piece->refused_files[$key]['times'])->toBeGreaterThanOrEqual(2);
    $scene->clock->advance('16 minutes');
    FakeRecorder::free(500);
    expect(fn () => app(RecordingsCheck::class)->run())->toThrow(RuntimeException::class, 'pieces of recordings');

    Log::spy();
    $scene->clock->advance('7 days');
    seal16_minute($scene);
    expect(seal16_clear())->toBe([])->and($piece->refresh()->only(['status', 'file_id', 'failed_reason']))->toBe(['status' => 'complete', 'file_id' => $sealed, 'failed_reason' => null])
        ->and($piece->clear_deleted_at)->not->toBeNull()->and(StoredFile::query()->findOrFail($sealed)->isDeleted())->toBeFalse();
    Log::shouldHaveReceived('critical')->once();
});

it('seals the shorter readable one when the largest is no film, and says that something still lies in clear', function (): void {
    [, $piece] = seal16_failed(0);
    $broken = ClearTracks::arrive($piece, str_repeat('no sound at all ', 5_000));
    seal16_second($piece, ClearTracks::sound());
    expect(app(SealPiece::class)->handle($piece->id))->toBeTrue()->and($piece->refresh()->status)->toBe('complete')->and($piece->size_bytes)->toBe(strlen(ClearTracks::sound()))
        ->and(seal16_clear())->toBe([$broken])->and($piece->clear_deleted_at)->toBeNull()->and($piece->refused_files[$broken]['times'])->toBe(1);
});

it('keeps the larger file while sealing is out of order, calls somebody once a day, and seals it afterwards', function (): void {
    Log::spy();
    [$scene, $piece] = seal16_complete();
    $sealed = $piece->file_id;
    $key = seal16_second($piece, seal16_longer());
    Queue::fake([SealTrackJob::class]);
    $bucket = config('core.files.buckets.recordings');
    config(['core.files.buckets.recordings' => 'dorodi-no-such-bucket']);
    app()->forgetInstance(BucketDisks::class);
    app()->forgetScopedInstances();
    expect(fn () => app(SealPiece::class)->handle($piece->id))->toThrow(Exception::class);
    $scene->clock->advance('9 days');
    seal16_minute($scene);
    seal16_minute($scene);
    FakeRecorder::free(500);
    expect(app(Intake::class)->has($key))->toBeTrue()->and($piece->refresh()->only(['status', 'file_id']))->toBe(['status' => 'complete', 'file_id' => $sealed])
        ->and($piece->clear_deleted_at)->toBeNull()->and(fn () => app(RecordingsCheck::class)->run())->toThrow(RuntimeException::class);
    Log::shouldHaveReceived('critical')->once();

    config(['core.files.buckets.recordings' => $bucket]);
    app()->forgetInstance(BucketDisks::class);
    app()->forgetScopedInstances();
    expect(app(SealPiece::class)->handle($piece->id))->toBeTrue()->and($piece->refresh()->size_bytes)->toBe(strlen(seal16_longer()))->and(seal16_clear())->toBe([]);
});

it('never seals a larger file of a recording that was deleted meanwhile', function (Closure $end): void {
    [$scene, $piece] = seal16_complete();
    $end($scene, $piece);
    $before = StoredFile::query()->where('bucket', 'recordings')->count();
    seal16_second($piece, seal16_longer());
    seal16_minute($scene);
    expect(seal16_clear())->toBe([])->and(StoredFile::query()->where('bucket', 'recordings')->count())->toBe($before)->and($piece->refresh()->size_bytes)->toBe(strlen(ClearTracks::sound()));
})->with([
    'deleted' => [function (CallScene $scene, RecordingTrack $piece): void {
        app(DropPieces::class)->handle($piece->recording_id, 'the time of the recording is over');
    }],
    'deleted, and its pieces are next' => [function (CallScene $scene, RecordingTrack $piece): void {
        DB::table('recordings')->where('id', $piece->recording_id)->update(['status' => 'deleted', 'deleted_at' => now()]);
    }],
]);

it('never seals a larger file once the consent was taken back', function (): void {
    $scene = seal16_talk(330);
    $piece = RecordingTrack::query()->where('kind', 'audio')->orderBy('id')->firstOrFail();
    ClearTracks::arrive($piece);
    app()->forgetScopedInstances();
    app(TakeConsentBack::class)->handle($scene->patient, $scene->consultId);
    seal16_minute($scene);
    $sealed = $piece->refresh()->file_id;
    expect($sealed)->not->toBeNull();
    seal16_second($piece, seal16_longer());
    seal16_minute($scene);
    expect(seal16_clear())->toBe([])->and($piece->refresh()->file_id)->toBe($sealed);
});

it('says nothing about a second file that is the same', function (): void {
    Log::spy();
    [$scene, $piece] = seal16_failed(0);
    ClearTracks::arrive($piece);
    seal16_second($piece, ClearTracks::sound());
    app(SealPiece::class)->handle($piece->id);
    expect($piece->refresh()->status)->toBe('complete')->and(seal16_clear())->toBe([]);
    Log::shouldNotHaveReceived('critical');
});

it('tries a new file under the old name from the beginning, and nothing goes', function (): void {
    [$scene, $piece] = seal16_failed(0);
    $key = ClearTracks::arrive($piece, SEAL16_BROKEN);
    Queue::fake([SealTrackJob::class]);
    seal16_refused($scene, $piece, 3);
    $scene->clock->advance('7 days');
    ClearTracks::arrive($piece);
    seal16_minute($scene);
    expect(app(Intake::class)->has($key))->toBeTrue()->and($piece->refresh()->clear_deleted_at)->toBeNull();
    Queue::assertPushed(SealTrackJob::class, 1);
    expect(app(SealPiece::class)->handle($piece->id))->toBeTrue()->and($piece->refresh()->status)->toBe('complete');
});

it('takes away the refused file alone when another one has come beside it', function (): void {
    [$scene, $piece] = seal16_failed(0);
    $key = ClearTracks::arrive($piece, SEAL16_BROKEN);
    Queue::fake([SealTrackJob::class]);
    seal16_refused($scene, $piece, 2);
    $scene->clock->advance('7 days');
    $new = seal16_second($piece, ClearTracks::sound());
    seal16_minute($scene);
    expect(app(Intake::class)->has($key))->toBeFalse()->and(app(Intake::class)->has($new))->toBeTrue()->and($piece->refresh()->clear_deleted_at)->toBeNull();
    Queue::assertPushed(SealTrackJob::class, 1);
});

it('deletes two files that are both refused for a week, each with its own count', function (): void {
    Log::spy();
    [$scene, $piece] = seal16_failed(0);
    ClearTracks::arrive($piece, SEAL16_BROKEN);
    Queue::fake([SealTrackJob::class]);
    seal16_refused($scene, $piece);
    seal16_second($piece, SEAL16_BROKEN.' either');
    seal16_refused($scene, $piece, 2);
    expect(collect($piece->refresh()->refused_files)->pluck('times')->sort()->values()->all())->toBe([2, 3]);

    $scene->clock->advance('7 days');
    seal16_minute($scene);
    expect(seal16_clear())->toBe([])->and($piece->refresh()->clear_deleted_at)->not->toBeNull()->and($piece->failed_reason)->toBe('never_sealed');
    Log::shouldHaveReceived('critical')->once();
});

it('seals on a queue of its own', function (): void {
    expect([(new SealTrackJob((string) Str::uuid7()))->queue, (new BringBackupInJob)->queue])->toBe(['recordings', 'recordings']);
});
