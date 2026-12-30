<?php

declare(strict_types=1);

use App\Core\Files\FreeRoom;
use App\Modules\Calls\Actions\Room\BeginWithoutRecording;
use App\Modules\Calls\Jobs\BringBackupInJob;
use App\Modules\Calls\Jobs\SealTrackJob;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\CallNotices;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\RecordingShown;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\FakeRecorder;
use Tests\Support\MessageFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-16 decisions 22, 23, 25 and 26: the recorder is started by us, piece by piece; whatever goes wrong the next look makes it good,
 * and the two are never told that a call is recorded when it is not. The recorder is a stand-in that behaves as the real one did.
 */

/** @return Collection<int, RecordingTrack> */
function rec16_pieces(?string $kind = null): Collection
{
    return RecordingTrack::query()->when($kind !== null, fn ($query) => $query->where('kind', $kind))->orderBy('id')->get()->toBase();
}

function rec16_shown(CallScene $scene): ?string
{
    return app(RecordingShown::class)->of($scene->consultRow(), $scene->session());
}

/** Both are in, the doctor presses "Start". */
function rec16_started(CallScene $scene): CallScene
{
    $scene->clock->set(CalendarFixtures::at(CallScene::AT));
    $scene->enter($scene->doctorLogin);
    $scene->enter($scene->patient);
    $scene->run(15);
    $scene->clock->advance('1 second');
    $scene->start();

    return $scene;
}

function rec16_without(CallScene $scene): void
{
    $scene->clock->advance('1 second');
    app()->forgetScopedInstances();
    app(BeginWithoutRecording::class)->handle($scene->doctorLogin, $scene->consultId);
}

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $this->recorder = FakeRecorder::bind($this->scene->server);
    // What is sealed afterwards has tests of its own (SealTest).
    Queue::fake([SealTrackJob::class, BringBackupInJob::class]);
});

it('records every voice and every picture, sound first, and opens the gate when the sound runs', function (): void {
    rec16_started($this->scene);
    $session = $this->scene->session();

    expect(array_map(fn (array $job): string => $job['track']->kind, array_values($this->recorder->jobs)))->toBe(['audio', 'audio', 'video', 'video'])
        ->and($session->gate_reason)->toBe('recording')->and($this->scene->state()[0])->toBe('in_progress')
        ->and(rec16_pieces()->pluck('status')->unique()->all())->toBe(['active'])
        ->and(rec16_pieces()->every(fn (RecordingTrack $one): bool => $one->piece_no === 1 && $one->started_at !== null && $one->egress_id !== null))->toBeTrue()
        ->and(Recording::query()->sole()->only(['mode', 'status']))->toBe(['mode' => 'audio_video', 'status' => 'recording'])
        ->and(rec16_shown($this->scene))->toBe('runs');
});

it('records nothing before "Start", and nothing of a patient who waits alone', function (): void {
    $this->scene->clock->set(CalendarFixtures::at(CallScene::AT));
    $this->scene->enter($this->scene->patient);
    $this->scene->run(60);
    $this->scene->enter($this->scene->doctorLogin);
    $this->scene->run(30);

    expect($this->recorder->jobs)->toBe([])->and(Recording::query()->count())->toBe(0)->and(RecordingTrack::query()->count())->toBe(0);
});

it('leaves the picture out when only sound is recorded, and everything when nothing is', function (string $mode, array $kinds, string $reason, ?string $shown): void {
    DB::table('consults')->where('id', $this->scene->consultId)->update(['recording_mode' => $mode]);
    rec16_started($this->scene);

    expect(rec16_pieces()->pluck('kind')->unique()->values()->all())->toBe($kinds)->and($this->scene->session()->gate_reason)->toBe($reason)->and(rec16_shown($this->scene))->toBe($shown);
})->with(['sound only' => ['audio_only', ['audio'], 'recording', 'runs'], 'off' => ['off', [], 'mode_off', 'off']]);

it('keeps the gate shut until the recorder writes', function (): void {
    $this->recorder->slow();
    rec16_started($this->scene);
    expect($this->scene->session()->gate_opened_at)->toBeNull()->and(rec16_shown($this->scene))->toBe('waits');

    $this->recorder->slow(false);
    $this->scene->run(15);
    expect($this->scene->session()->gate_reason)->toBe('recording');
});

it('changes the piece in time, both run side by side, then the old one ends', function (): void {
    rec16_started($this->scene);
    $first = rec16_pieces('audio')->firstOrFail();
    $minutes = $first->created_at->diffInMinutes($first->next_piece_at);
    expect($minutes)->toBeGreaterThanOrEqual(2.5)->toBeLessThanOrEqual(5.0);

    DB::table('recording_tracks')->update(['next_piece_at' => $this->scene->clock->now()->addSeconds(10)]);
    $this->scene->run(15);
    $mine = fn (): Collection => rec16_pieces('audio')->where('call_participant_id', $first->call_participant_id)->values();
    expect($mine()->pluck('piece_no')->all())->toBe([1, 2])->and($this->recorder->running())->toHaveCount(8)->and($this->recorder->stopped)->toBe([]);

    // The new one is seen to write, then both have their seconds together, and the look after that ends the old one.
    $this->scene->run(30);
    expect($this->recorder->running())->toHaveCount(4);
    $this->scene->run(15);
    [$old, $new] = $mine()->all();
    expect($old->status)->toBe('sealing')->and($old->ended_at?->greaterThan($new->started_at))->toBeTrue()
        ->and($new->status)->toBe('active')->and((int) $new->created_at->diffInSeconds($new->next_piece_at))->toBe(300);
});

it('finds a recording again whose answer got lost, and starts none twice', function (): void {
    $this->recorder->losesAnswers();
    rec16_started($this->scene);
    $this->recorder->losesAnswers(false);
    $this->scene->run(30);

    expect($this->recorder->jobs)->toHaveCount(4)->and($this->scene->session()->gate_reason)->toBe('recording')
        ->and(rec16_pieces()->pluck('egress_id')->sort()->values()->all())->toBe(array_keys($this->recorder->jobs));
});

it('stops a recording nobody asked for, and puts a listener out who only says it records', function (): void {
    rec16_started($this->scene);
    $room = $this->scene->session()->livekit_room;
    $track = array_values($this->recorder->jobs)[0]['track'];
    $strange = $this->recorder->start($room, $track, 'somewhere/else');
    $this->scene->server->record($room, 'EG_not_known');
    $this->scene->run(15);

    expect($this->recorder->stopped)->toBe([$strange])->and($this->scene->server->look($room)?->find('EG_not_known'))->toBeNull()
        ->and($this->recorder->running())->toHaveCount(4)->and($this->scene->server->look($room)?->find($this->recorder->running()[0]))->not->toBeNull();
});

it('begins new pieces at once when the recorder dies, although its list says that it runs', function (): void {
    rec16_started($this->scene);
    $this->scene->run(30);
    $old = array_keys($this->recorder->jobs);
    $this->recorder->die();
    $this->scene->run(15);

    expect(rec16_pieces()->whereIn('egress_id', $old)->pluck('status')->unique()->all())->toBe(['sealing'])
        ->and(rec16_pieces()->where('piece_no', 2)->pluck('status')->unique()->all())->toBe(['asked'])
        ->and(rec16_shown($this->scene))->toBe('again')->and($this->scene->state()[0])->toBe('in_progress');
    $this->scene->run(15);
    expect(rec16_pieces()->where('piece_no', 2)->pluck('status')->unique()->all())->toBe(['active'])->and(rec16_shown($this->scene))->toBe('runs');
});

it('records the new tracks of a phone that connects anew', function (): void {
    rec16_started($this->scene);
    $this->scene->run(15);
    $before = rec16_pieces()->count();
    foreach ($this->recorder->jobs as $id => $job) {
        if (in_array($job['track'], $this->scene->server->look($this->scene->session()->livekit_room)?->find($this->scene->place($this->scene->patient)->livekit_identity)->tracks ?? [], true)) {
            $this->recorder->end($id);
        }
    }
    $this->scene->drop($this->scene->patient);
    $this->scene->clock->advance('2 seconds');
    $this->scene->enter($this->scene->patient);
    $this->scene->run(30);

    $new = rec16_pieces()->slice($before);
    expect($new)->toHaveCount(2)->and($new->pluck('piece_no')->unique()->all())->toBe([2])->and($new->pluck('status')->unique()->all())->toBe(['active']);
});

it('tries again at once and then every 15 seconds, not with every notice', function (): void {
    $this->recorder->full();
    rec16_started($this->scene);
    $this->scene->look();
    $this->scene->clock->advance('1 second');
    $this->scene->look();
    $this->scene->clock->advance('1 second');
    $this->scene->look();
    $sound = fn (): int => rec16_pieces('audio')->groupBy('call_participant_id')->firstOrFail()->count();
    expect($sound())->toBe(2)->and(rec16_pieces()->pluck('failed_reason')->unique()->all())->toBe(['recorder_full']);

    $this->scene->run(30);
    expect($sound())->toBe(4);
});

it('lets the doctor begin without a recording after half a minute, tells the office, and goes on trying', function (): void {
    $told = fn (): int => DB::table('notifications')->where('template_key', CallNotices::OFFICE_NOT_RECORDED)->count();
    $this->recorder->away();
    rec16_started($this->scene);
    expect(fn () => rec16_without($this->scene))->toThrow(CallProblem::class, 'recorder_not_ready')->and($this->scene->session()->gate_opened_at)->toBeNull();

    $this->scene->run(30);
    expect($this->scene->session()->gate_opened_at)->toBeNull();
    rec16_without($this->scene);
    expect($this->scene->session()->gate_reason)->toBe('without_recorder')->and($this->scene->state()[0])->toBe('in_progress')->and(rec16_shown($this->scene))->toBe('without')
        ->and(Recording::query()->sole()->only(['status', 'not_recorded_reason']))->toBe(['status' => 'not_recorded', 'not_recorded_reason' => 'recorder_away'])
        ->and($told())->toBe(DB::table('users')->where('account_kind', 'staff')->where('status', 'active')->whereIn('id', DB::table('notifications')->select('user_id'))->count());

    $this->recorder->away(false);
    $this->scene->run(30);
    expect(Recording::query()->sole()->only(['status', 'not_recorded_reason']))->toBe(['status' => 'recording', 'not_recorded_reason' => null])->and(rec16_shown($this->scene))->toBe('runs');
});

it('does not wait when the disk is full, and begins no new piece then', function (?int $gb): void {
    FakeRecorder::free($gb);
    rec16_started($this->scene);
    expect($this->recorder->jobs)->toBe([])->and($this->scene->session()->gate_opened_at)->toBeNull();
    rec16_without($this->scene);

    expect($this->scene->session()->gate_reason)->toBe('without_recorder')->and(Recording::query()->sole()->not_recorded_reason)->toBe('disk_full');
})->with(['too little' => 24, 'nobody knows' => null]);

it('records down to the floor', function (): void {
    FakeRecorder::free(25);
    rec16_started($this->scene);

    expect($this->scene->session()->gate_reason)->toBe('recording');
});

it('lets only the doctor begin without a recording, and only a call that waits for it', function (): void {
    expect(fn () => rec16_without($this->scene))->toThrow(CallProblem::class, 'not_started');
    $this->recorder->away();
    rec16_started($this->scene)->run(30);
    app()->forgetScopedInstances();
    expect(fn () => app(BeginWithoutRecording::class)->handle($this->scene->patient, $this->scene->consultId))->toThrow(CallProblem::class, 'only_doctor')
        ->and($this->scene->session()->recorder_waived_at)->toBeNull();
});

it('stops recording when the last yes is gone', function (): void {
    rec16_started($this->scene);
    DB::table('consults')->where('id', $this->scene->consultId)->update(['recording_mode' => 'off']);
    $this->scene->run(15);

    expect($this->recorder->running())->toBe([]);
});

it('opens a real door to real patients once this machine has a recorder', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    MessageFixtures::setting('system.sample_mode', false);
    rec16_started($this->scene);

    expect($this->scene->session()->gate_reason)->toBe('recording');
});

it('keeps the last good number of the store for an hour', function (): void {
    Cache::forget(FreeRoom::STORE_KEY);
    Http::fake([config()->string('core.files.free_room.metrics_url') => Http::sequence()->push("garage_local_disk_avail{volume=\"data\"} 1000\n")->whenEmpty(Http::response('', 500))]);
    expect(app(FreeRoom::class)->inStore())->toBe(1000);
    Cache::forget(FreeRoom::STORE_KEY);
    expect(app(FreeRoom::class)->inStore())->toBe(1000);
    Cache::forget(FreeRoom::STORE_KEY);
    $this->travel(61)->minutes();

    expect(app(FreeRoom::class)->inStore())->toBeNull();
});
