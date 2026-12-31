<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\FreeRoom;
use App\Core\Time\Clock;
use App\Modules\Calls\Support\LiveKit\CallServerAway;
use App\Modules\Calls\Support\LiveKit\Recorder;
use App\Modules\Calls\Support\LiveKit\RecorderJob;
use App\Modules\Calls\Support\LiveKit\TrackThere;
use App\Modules\Calls\Support\PieceName;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Assert;

/**
 * The recorder for tests (plan-WP-16 step 4). It behaves as Egress 1.16 was measured to: a job runs from the first question about it on,
 * takes a hidden place in the room, ends when its track is gone, and a job whose recorder died is called running for good.
 *
 *   $recorder = FakeRecorder::bind($livekit);
 *   $recorder->slow();        jobs are taken and never begin to write
 *   $recorder->full();        every start is refused
 *   $recorder->losesAnswers() the job begins, and nobody hears its id
 *   $recorder->die();         all places are gone, the list still says "running"
 */
final class FakeRecorder implements Recorder
{
    /** @var array<string, array{room: string, track: TrackThere, path: string, job: RecorderJob}> job id => what it is */
    public array $jobs = [];

    /** @var list<string> the ids asked to stop, in order */
    public array $stopped = [];

    private bool $away = false;

    private bool $slow = false;

    private bool $full = false;

    private bool $deaf = false;

    private readonly int $level;

    public function __construct(private readonly FakeCallServer $server, private readonly Clock $clock)
    {
        $this->level = DB::transactionLevel();
    }

    /** From now on this machine has a recorder, and room on its disk. */
    public static function bind(FakeCallServer $server): self
    {
        $fake = new self($server, app(Clock::class));
        app()->instance(Recorder::class, $fake);
        config(['services.livekit.recorder' => true]);
        self::free(500);
        Sleep::fake();

        return $fake;
    }

    public static function free(?int $gb): void
    {
        Cache::put(FreeRoom::STORE_KEY, ['bytes' => $gb === null ? null : $gb * 1024 ** 3], 86400);
    }

    public function start(string $room, TrackThere $track, string $path): string
    {
        $this->ask('start');
        if ($this->full) {
            throw new CallServerAway('StartEgress: 503 resource_exhausted', 'resource_exhausted');
        }
        $id = 'EG_'.(count($this->jobs) + 1);
        $this->jobs[$id] = ['room' => $room, 'track' => $track, 'path' => $path, 'job' => new RecorderJob($id, PieceName::idIn($path), false)];
        $this->server->record($room, $id);
        if ($this->deaf) {
            throw new CallServerAway('StartEgress: no answer');
        }

        return $id;
    }

    public function stop(string $jobId): void
    {
        $this->ask('stop');
        $this->stopped[] = $jobId;
        if (isset($this->jobs[$jobId])) {
            $this->end($jobId);
        }
    }

    public function jobs(string $room): array
    {
        $this->ask('jobs');
        foreach ($this->jobs as $id => ['room' => $of, 'job' => $job]) {
            if ($of === $room && ! $job->hasEnded && $job->startedAt === null && ! $this->slow) {
                $this->jobs[$id]['job'] = new RecorderJob($id, $job->pieceId, false, $this->clock->now(), file: $this->file($id));
            }
        }

        return array_values(array_map(static fn (array $one): RecorderJob => $one['job'], array_filter($this->jobs, static fn (array $one): bool => $one['room'] === $room)));
    }

    /** The job writes its file to the end and leaves the room. */
    public function end(string $jobId, ?string $problem = null): void
    {
        ['room' => $room, 'job' => $job] = $this->jobs[$jobId];
        if (! $job->hasEnded) {
            $this->jobs[$jobId]['job'] = new RecorderJob($jobId, $job->pieceId, true, $job->startedAt, $this->clock->now(), $job->startedAt === null ? null : $this->file($jobId), $problem);
            $this->server->leave($room, $jobId);
        }
    }

    /** The whole recorder is gone: no file, no place, and its jobs stand in the list as if they ran. */
    public function die(): void
    {
        foreach ($this->jobs as $id => ['room' => $room]) {
            $this->server->leave($room, $id);
        }
    }

    public function away(bool $away = true): void
    {
        $this->away = $away;
    }

    public function slow(bool $slow = true): void
    {
        $this->slow = $slow;
    }

    public function full(bool $full = true): void
    {
        $this->full = $full;
    }

    public function losesAnswers(bool $deaf = true): void
    {
        $this->deaf = $deaf;
    }

    /** @return list<string> the ids of the jobs that write now */
    public function running(): array
    {
        return array_keys(array_filter($this->jobs, static fn (array $one): bool => ! $one['job']->hasEnded));
    }

    private function file(string $jobId): string
    {
        return $this->jobs[$jobId]['path'].($this->jobs[$jobId]['track']->kind === 'audio' ? '.ogg' : '.mp4');
    }

    private function ask(string $what): void
    {
        Assert::assertSame($this->level, DB::transactionLevel(), "the recorder was asked ({$what}) inside a transaction");
        if ($this->away) {
            throw new CallServerAway("{$what}: no answer");
        }
    }
}
