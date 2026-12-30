<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\Files\Models\StoredFile;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Jobs\BringBackupInJob;
use App\Modules\Calls\Jobs\DeleteOldRecordingsJob;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Support\Models\Complaint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CallScene;
use Tests\Support\ClearTracks;
use Tests\Support\ContentFixtures;
use Tests\Support\FakeRecorder;

uses(RefreshDatabase::class);

/* plan-WP-16 decision 29: the picture for a year, the sound for five, and a hold or an open case keeps both. */

function old16_over(): CallScene
{
    $scene = CallScene::booked();
    FakeRecorder::bind($scene->server);
    $scene->talking(330);
    app()->forgetScopedInstances();
    app(EndCall::class)->byDoctor($scene->consultId, $scene->doctorLogin);
    RecordingTrack::query()->get()->each(fn (RecordingTrack $one) => ClearTracks::arrive($one, $one->kind === 'audio' ? ClearTracks::sound(900_000) : null));
    $scene->clock->advance('1 minute');
    app()->forgetScopedInstances();
    BringBackupInJob::dispatchSync();

    return $scene;
}

/** @return array{string, string, int, int} the recording, its mode, and the files that are left: pictures, sounds */
function old16_after(CallScene $scene, int $years): array
{
    $scene->clock->advance(((int) round($years * 365.25) + 1).' days');
    // The audit log has a part of its own for every month.
    app(Partitions::class)->ensureAll();
    app()->forgetScopedInstances();
    dispatch_sync(new DeleteOldRecordingsJob);
    $left = fn (string $kind): int => StoredFile::query()->whereNull('deleted_at')->whereIn('id', RecordingTrack::query()->where('kind', $kind)->select('file_id'))->count();
    $row = Recording::query()->sole();

    return [$row->status, $row->mode, $left('video'), $left('audio')];
}

afterEach(fn () => ContentFixtures::removeObjects());

it('deletes the picture first and the sound later, and keeps the rows', function (): void {
    $scene = old16_over();
    $sounds = RecordingTrack::query()->where('kind', 'audio')->count();
    expect(old16_after($scene, 0))->toBe(['ready', 'audio_video', RecordingTrack::query()->where('kind', 'video')->count(), $sounds])
        ->and(old16_after($scene, 1))->toBe(['ready', 'audio_only', 0, $sounds])
        ->and(old16_after($scene, 4))->toBe(['deleted', 'audio_only', 0, 0])
        ->and(RecordingTrack::query()->where('status', '<>', 'deleted')->count())->toBe(0)->and(RecordingTrack::query()->count())->toBeGreaterThan(0);
});

it('keeps everything while somebody still needs it', function (Closure $need, Closure $end): void {
    $scene = old16_over();
    $row = $need($scene);
    expect(old16_after($scene, 6)[0])->toBe('ready');
    $end($row);
    expect(old16_after($scene, 0)[0])->toBe('deleted');
})->with([
    'a legal hold on the person' => [fn (CallScene $scene) => LegalHold::factory()->create(['person_id' => $scene->person->id, 'consult_id' => null]), fn (LegalHold $hold) => $hold->update(['released_at' => now(), 'released_by' => $hold->placed_by, 'release_reason' => 'The court has closed the case'])],
    'a complaint that is not closed' => [
        fn (CallScene $scene) => Complaint::factory()->create(['consult_id' => $scene->consultId, 'category' => 'doctor_conduct']),
        // Our answer alone is not the end: it may be opened again.
        function (Complaint $one): void {
            $one->update(['status' => 'resolved', 'resolution_enc' => 'We have spoken with everybody.', 'resolved_at' => now()]);
            $one->update(['status' => 'closed', 'closed_at' => now()]);
        },
    ],
]);
