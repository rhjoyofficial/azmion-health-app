<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Education\Actions\Films\EndFilmRun;
use App\Modules\Education\Actions\Films\GiveUpFilm;
use App\Modules\Education\Actions\Films\TryFilmAgain;
use App\Modules\Education\Jobs\StartFilmRunsJob;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Support\FailCode;
use Database\Factories\Education\HealthVideoFactory;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CommittedChild;
use Tests\Support\RacePair;
use Tests\Support\VideoFixtures;

/*
 * Two hands on one film at the same moment (plan-WP-23 decision 7), on two real connections with committed rows, at READ COMMITTED and
 * at REPEATABLE READ: two workers, staff and a worker, one button pressed twice. Exactly one of them ends the run. Who may press is
 * VideoPolicyTest; the door is open here.
 */

beforeEach(function (): void {
    Gate::before(fn (): bool => true);
    Queue::fake();
    $this->pair = new RacePair;
    config(['core.films.folder' => sys_get_temp_dir().'/dorodi-films-'.bin2hex(random_bytes(4))]);
    foreach (['in', 'out', 'signs'] as $name) {
        File::ensureDirectoryExists(VideoFixtures::folder($name));
    }
    VideoFixtures::freeRoom(PHP_INT_MAX);
    $this->videos = [];
    $this->make = function (string $status, array $over = []): HealthVideoRun {
        $run = $this->pair->committed(function () use ($status, $over): HealthVideoRun {
            $video = HealthVideo::factory()->create();
            $video->update(['status' => 'processing']);
            if ($status === 'failed') {
                $video->update(['status' => 'failed', 'fail_code' => 'damaged']);
            }

            return VideoFixtures::run($video, $status, $over);
        });
        $this->videos[] = $run->video_id;

        return $run;
    };
    $this->staff = $this->pair->committed(fn (): User => User::factory()->kind('staff')->create());
    $this->now = fn (HealthVideoRun $run): array => $this->pair->on(function () use ($run): array {
        $row = HealthVideoRun::query()->findOrFail($run->id);

        return [$row->status, $row->tries, $row->fail_code, HealthVideo::query()->findOrFail($run->video_id)->status];
    });
});

afterEach(function (): void {
    foreach ($this->videos as $id) {
        // The public id is random, so the marker of RacePair does not find it.
        foreach (['health_video_renditions', 'health_video_runs'] as $table) {
            CommittedChild::rawChange("DELETE FROM {$table} WHERE video_id = ?", [$id]);
        }
        CommittedChild::rawChange('DELETE FROM files WHERE id = (SELECT source_file_id FROM health_videos WHERE id = ?)', [$id]);
        CommittedChild::rawChange('DELETE FROM health_videos WHERE id = ?', [$id]);
    }
    $this->pair->down();
    File::deleteDirectory(config()->string('core.films.folder'));
});

it('starts one film when two workers look at the same moment', function (string $level): void {
    $first = ($this->make)('waiting');
    $second = ($this->make)('waiting');
    touch(VideoFixtures::folder('signs').'/idle');
    $look = fn () => app()->call([new StartFilmRunsJob, 'handle']);

    $answer = $this->pair->raceThenAgain($level, $look, $look);

    expect($answer['error'])->toBeNull()
        ->and($answer['waited'])->toBeTrue()
        ->and(($this->now)($first)[0])->toBe('fetching')
        ->and(($this->now)($first)[1])->toBe(1)
        ->and(($this->now)($second)[0])->toBe('waiting');
})->with(RacePair::LEVELS);

it('ends a run once when staff give up while the worker finishes it', function (string $level, bool $isStaffFirst): void {
    $run = ($this->make)('checking');
    $giveUp = fn () => app(GiveUpFilm::class)->handle($this->staff, $run->video_id);
    $finish = fn (): bool => app(EndFilmRun::class)->done($run, function (HealthVideo $video): void {
        HealthVideoFactory::readyRenditions($video);
        $video->update(['status' => 'ready']);
    });

    $answer = $isStaffFirst ? $this->pair->raceThenAgain($level, $giveUp, $finish) : $this->pair->raceThenAgain($level, $finish, $giveUp);

    expect($answer['waited'])->toBeTrue()
        ->and(($this->now)($run))->toBe($isStaffFirst ? ['failed', 1, 'given_up', 'failed'] : ['done', 1, null, 'ready'])
        ->and([$answer['value'], $answer['error']])->toBe($isStaffFirst ? [false, null] : [null, 'video_state_changed']);
})->with(RacePair::LEVELS)->with(['staff first' => true, 'worker first' => false]);

it('ends a run once when staff give up while a worker calls it lost or refused', function (string $level, string $how): void {
    $run = ($this->make)('cutting');
    $end = fn (): bool => $how === 'lost' ? app(EndFilmRun::class)->lost($run) : app(EndFilmRun::class)->failed($run, FailCode::Damaged);

    $answer = $this->pair->raceThenAgain($level, fn () => app(GiveUpFilm::class)->handle($this->staff, $run->video_id), $end);

    expect([$answer['waited'], $answer['value'], $answer['error']])->toBe([true, false, null])
        ->and(($this->now)($run))->toBe(['failed', 1, 'given_up', 'failed']);
})->with(RacePair::LEVELS)->with(['lost', 'refused']);

it('gives a lost film one more try when two workers call it lost', function (string $level): void {
    $run = ($this->make)('cutting');
    $lost = fn (): bool => app(EndFilmRun::class)->lost($run);

    $answer = $this->pair->raceThenAgain($level, $lost, $lost);

    expect([$answer['waited'], $answer['value'], $answer['error']])->toBe([true, false, null])
        ->and(($this->now)($run))->toBe(['waiting', 1, null, 'processing']);
})->with(RacePair::LEVELS);

it('makes one new run when "Try again" is pressed twice at once', function (string $level): void {
    $run = ($this->make)('failed');
    $again = fn () => app(TryFilmAgain::class)->handle($this->staff, $run->video_id);

    $answer = $this->pair->raceThenAgain($level, $again, $again);

    expect([$answer['waited'], $answer['error']])->toBe([true, 'nothing_to_try'])
        ->and($this->pair->on(fn (): int => HealthVideoRun::query()->where('video_id', $run->video_id)->unfinished()->count()))->toBe(1);
})->with(RacePair::LEVELS);
