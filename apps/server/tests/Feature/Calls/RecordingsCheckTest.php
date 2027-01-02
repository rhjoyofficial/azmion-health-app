<?php

declare(strict_types=1);

use App\Core\Files\Intake;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Jobs\BringBackupInJob;
use App\Modules\Calls\Models\RecordingReplay;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\PieceName;
use App\Modules\Calls\Support\RecordingsCheck;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CallScene;
use Tests\Support\ClearTracks;
use Tests\Support\ContentFixtures;
use Tests\Support\FakeJoiner;
use Tests\Support\FakeRecorder;

uses(RefreshDatabase::class);

/* The health page about recordings (plan-WP-16 decisions 25, 27 and 39). */

beforeEach(function (): void {
    ClearTracks::alone();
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

it('is red while a clear file lies there longer than it should, whoever it belongs to', function (): void {
    expect(($this->problem)())->toBeNull();
    ClearTracks::put($key = PieceName::of((string) Str::uuid7()).'.ogg', 'whose is it');
    // The store writes its own time beside the file, the real one.
    $this->scene->clock->set(CarbonImmutable::createFromTimestampUTC(time())->addMinutes(5));
    FakeRecorder::free(500);
    expect(($this->problem)())->toBeNull();
    $this->scene->clock->advance('16 minutes');
    expect(($this->problem)())->toContain('lies in clear');
    app(Intake::class)->delete($key);
    expect(($this->problem)())->toBeNull();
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

it('is red when a copy waits and the film joiner gives no sign', function (): void {
    $joiner = FakeJoiner::bind();
    $copy = RecordingReplay::factory()->create(['status' => 'queued', 'updated_at' => $this->scene->clock->now()]);
    FakeRecorder::free(500);
    $this->scene->clock->advance('9 minutes');
    expect(($this->problem)())->toBeNull();
    $this->scene->clock->advance('2 minutes');
    expect(($this->problem)())->toContain('film joiner');
    // It works on another film, or stands ready: the copy has its turn next.
    $other = RecordingReplay::factory()->create(['status' => 'composing', 'updated_at' => $this->scene->clock->now()]);
    expect(($this->problem)())->toBeNull();
    $other->update(['status' => 'expired']);
    $joiner->lives();
    expect(($this->problem)())->toBeNull();
    $joiner->remove();
});
