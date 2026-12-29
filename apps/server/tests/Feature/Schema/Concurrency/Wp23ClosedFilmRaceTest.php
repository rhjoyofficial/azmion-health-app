<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Education\Actions\Films\EndFilmRun;
use App\Modules\Education\Actions\Staff\UnpublishVideo;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Support\KnownFilm;
use Database\Factories\Education\HealthVideoFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CommittedChild;
use Tests\Support\RacePair;
use Tests\Support\VideoFixtures;

/*
 * Staff mark a film (plan-WP-23 decisions 18 and 31) at the moment the run of another video with the very same film ends, on two real
 * connections with committed rows, at READ COMMITTED and at REPEATABLE READ. Whoever comes second sees the other: the run is refused,
 * or the page after the mark lists the video that just went live. Who may press is VideoPolicyTest; the door is open here.
 */

beforeEach(function (): void {
    Gate::before(fn (): bool => true);
    Queue::fake();
    $this->pair = new RacePair;
    [$this->live, $this->next, $this->run, $this->staff] = $this->pair->committed(function (): array {
        $live = HealthVideo::factory()->company()->at('published')->create()->refresh();
        $next = HealthVideo::factory()->company()->at('processing')->create()->refresh();
        // Two files, one film: the same SHA-256.
        DB::statement('UPDATE files SET sha256 = (SELECT f.sha256 FROM files f WHERE f.id = ?::uuid) WHERE id = ?::uuid', [$live->source_file_id, $next->source_file_id]);

        return [$live, $next, VideoFixtures::run($next, 'checking'), User::factory()->kind('staff')->create()];
    });
    $this->now = fn (HealthVideo $video): HealthVideo => $this->pair->on(fn (): HealthVideo => HealthVideo::query()->findOrFail($video->id));
});

afterEach(function (): void {
    foreach ([$this->live, $this->next] as $video) {
        // The public id is random, so the marker of RacePair does not find it.
        foreach (['health_video_renditions', 'health_video_runs'] as $table) {
            CommittedChild::rawChange("DELETE FROM {$table} WHERE video_id = ?", [$video->id]);
        }
        CommittedChild::rawChange('DELETE FROM health_videos WHERE id = ?', [$video->id]);
        CommittedChild::rawChange('DELETE FROM files WHERE id = ?', [$video->source_file_id]);
    }
    $this->pair->down();
});

it('lets the second of a mark and a publishing see the first', function (string $level, bool $isMarkFirst): void {
    $mark = fn () => app(UnpublishVideo::class)->handle($this->staff, $this->live->id, 'A patient is seen', true);
    $finish = fn (): bool => app(EndFilmRun::class)->done($this->run, function (HealthVideo $video): void {
        HealthVideoFactory::readyRenditions($video);
        $video->update(['status' => 'published', 'published_at' => now()]);
    });

    $answer = $isMarkFirst ? $this->pair->raceThenAgain($level, $mark, $finish) : $this->pair->raceThenAgain($level, $finish, $mark);

    $next = ($this->now)($this->next);
    expect([$answer['waited'], $answer['error']])->toBe([true, null])
        ->and(($this->now)($this->live)->person_shown_at)->not->toBeNull()
        ->and([$next->status, $next->fail_code])->toBe($isMarkFirst ? ['failed', 'film_closed'] : ['published', null])
        ->and($this->pair->on(fn (): string => HealthVideoRun::query()->findOrFail($this->run->id)->status))->toBe($isMarkFirst ? 'failed' : 'done')
        ->and($this->pair->on(fn (): array => array_column(KnownFilm::stillLive(($this->now)($this->live)), 'title')))->toBe($isMarkFirst ? [] : [$next->title]);
    if ($isMarkFirst) {
        expect($answer['value'])->toBeFalse();
    }
})->with(RacePair::LEVELS)->with(['the mark first' => true, 'the run first' => false]);
