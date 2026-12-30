<?php

declare(strict_types=1);

use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Jobs\BringBackupInJob;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\RecordingsCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CallScene;
use Tests\Support\ClearTracks;
use Tests\Support\ContentFixtures;
use Tests\Support\FakeRecorder;

uses(RefreshDatabase::class);

/* The health page about recordings (plan-WP-16 decisions 25, 27 and 39). */

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $this->recorder = FakeRecorder::bind($this->scene->server);
    $this->problem = function (): ?string {
        app()->forgetScopedInstances();
        try {
            app(RecordingsCheck::class)->run();
        } catch (RuntimeException $red) {
            return $red->getMessage();
        }

        return null;
    };
});
afterEach(fn () => ContentFixtures::removeObjects());

it('is asked by the health page, and says nothing on a machine without a recorder', function (): void {
    FakeRecorder::free(1);
    expect(config()->array('health.checks'))->toContain(RecordingsCheck::class)->and(($this->problem)())->toContain('no room');
    config(['services.livekit.recorder' => false]);
    expect(($this->problem)())->toBeNull();
});

it('is red when nobody can say how much room there is', function (): void {
    FakeRecorder::free(null);
    expect(($this->problem)())->toContain('nobody can say');
});

it('is red when the recorder takes work and does not begin', function (): void {
    $this->recorder->slow();
    $this->scene->talking();
    expect(($this->problem)())->toBeNull();
    $this->scene->run(150);
    expect(($this->problem)())->toContain('does not begin');
});

it('is red as long as a piece has not come, and green when it is sealed', function (): void {
    $this->scene->talking(60);
    expect(($this->problem)())->toBeNull();
    app()->forgetScopedInstances();
    app(EndCall::class)->byDoctor($this->scene->consultId, $this->scene->doctorLogin);
    $this->scene->look();
    $this->scene->clock->advance('16 minutes');
    expect(($this->problem)())->toContain('have not come');

    RecordingTrack::query()->get()->each(fn (RecordingTrack $one) => ClearTracks::arrive($one));
    app()->forgetScopedInstances();
    BringBackupInJob::dispatchSync();
    expect(($this->problem)())->toBeNull();
});
