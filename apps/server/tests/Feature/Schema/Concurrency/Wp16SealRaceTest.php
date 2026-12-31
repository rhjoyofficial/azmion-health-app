<?php

declare(strict_types=1);

use App\Core\Files\Bucket;
use App\Core\Files\Intake;
use App\Core\Files\Models\StoredFile;
use App\Modules\Calls\Actions\Recording\FollowPieces;
use App\Modules\Calls\Actions\Recording\SealPiece;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Actions\Room\KeepTheLook;
use App\Modules\Calls\Actions\Room\LookAtRoom;
use App\Modules\Calls\Actions\Room\StartCall;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\PieceName;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\ClearTracks;
use Tests\Support\ContentFixtures;
use Tests\Support\FakeRecorder;
use Tests\Support\RacePair;

/*
 * C7 of plan-WP-16: two workers seal the same piece, one of them perhaps on another machine and for a file that was sent twice. The real
 * SealPiece on two connections that commit, at READ COMMITTED and at REPEATABLE READ, and a real store.
 */

beforeEach(function (): void {
    ClearTracks::alone();
    $this->pair = new RacePair;
    $this->pair->committed(fn () => (new NotificationTemplateSeeder)->run());
    $this->scene = $scene = CallScene::inARace($this->pair);
    $this->pieceId = $this->pair->committed(function () use ($scene): string {
        FakeRecorder::bind($scene->server);
        $look = function () use ($scene): void {
            app()->forgetScopedInstances();
            app(KeepTheLook::class)->handle('main');
            app(LookAtRoom::class)->handle($scene->session()->id);
        };
        $scene->clock->set(CalendarFixtures::at(CallScene::AT));
        $scene->enter($scene->doctorLogin);
        $scene->enter($scene->patient);
        $look();
        app(StartCall::class)->handle($scene->doctorLogin, $scene->consultId);
        foreach (range(1, 4) as $ignored) {
            $scene->clock->advance('15 seconds');
            $look();
        }
        app(EndCall::class)->byDoctor($scene->consultId, $scene->doctorLogin);
        app(FollowPieces::class)->handle($scene->session()->refresh());

        return RecordingTrack::query()->where('kind', 'audio')->orderBy('id')->firstOrFail()->id;
    });
});

afterEach(function (): void {
    $this->pair->on(function (): void {
        foreach (array_keys(app(Intake::class)->keys(PieceName::folder($this->pieceId))) as $key) {
            app(Intake::class)->delete($key);
        }
        ContentFixtures::removeObjects();
    });
    CallScene::afterTheRace($this->pair);
    $this->pair->down();
});

it('C7: two workers seal the same piece, and one file is left', function (string $level): void {
    $id = $this->pieceId;
    $this->pair->on(fn () => ClearTracks::arrive(RecordingTrack::query()->findOrFail($id)));
    $answer = $this->pair->raceThenAgain($level,
        function () use ($id): void {
            app(SealPiece::class)->handle($id);
            // The sender of the recorder brings the same file once more, before the first worker has committed.
            ClearTracks::arrive(RecordingTrack::query()->findOrFail($id));
        },
        fn (): bool => app(SealPiece::class)->handle($id),
    );

    [$piece, $files, $clear] = $this->pair->on(fn (): array => [
        RecordingTrack::query()->findOrFail($id), StoredFile::query()->where('bucket', Bucket::Recordings)->whereNull('deleted_at')->pluck('id')->all(), app(Intake::class)->keys(PieceName::folder($id)),
    ]);
    expect($answer['error'])->toBeNull()->and($answer['waited'])->toBeTrue()
        ->and($piece->status)->toBe('complete')->and($files)->toBe([$piece->file_id])->and($clear)->toBe([]);
})->with(RacePair::LEVELS);
