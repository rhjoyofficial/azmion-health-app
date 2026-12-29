<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Education\Actions\Own\AllowWebsite;
use App\Modules\Education\Actions\Own\CreateVideo;
use App\Modules\Education\Actions\Own\DeleteOwnVideo;
use App\Modules\Education\Actions\Own\SubmitVideo;
use App\Modules\Education\Actions\Own\TakeBackVideo;
use App\Modules\Education\Actions\Own\WithdrawVideo;
use App\Modules\Education\Actions\Review\AnswerReview;
use App\Modules\Education\Actions\Staff\UnpublishVideo;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Support\ReviewChecks;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoPromises;
use App\Modules\Education\Support\VideoSide;
use App\Modules\Education\Support\VideoStates;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CommittedChild;
use Tests\Support\RaceTurn;
use Tests\Support\VideoFixtures;

/*
 * Where two things meet at a doctor's video (plan-WP-23 decisions 4, 12, 14, 31 and 35), with real commits in two processes, at READ
 * COMMITTED and at REPEATABLE READ. The first holds its open transaction while the second one starts and has to wait. Each case says
 * what both are told and what stands in the table afterwards. The policy is VideoPolicyTest; here every ability is a yes.
 */

const VIDEO_RACE_LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];

const VIDEO_RACE_CHILD = 'wp23_own_child';

const VIDEO_RACE_MAIN = 'wp23_own_main';

beforeEach(function (): void {
    Queue::fake();
    Gate::before(fn (): bool => true);
    // Not VideoFixtures::boot(): what it seeds stands in the open transaction of the test, and the children would not see it.
    TestClock::install('2027-01-15 06:00:00');
    $this->folder = sys_get_temp_dir().'/wp23-own-'.bin2hex(random_bytes(6));
    $this->marker = CommittedChild::marker();
    config(['database.connections.'.VIDEO_RACE_MAIN => config('database.connections.'.DB::getDefaultConnection())]);
    DB::purge(VIDEO_RACE_MAIN);
    if (DB::connection(VIDEO_RACE_MAIN)->table('setting_definitions')->doesntExist()) {
        // They have a key and no uuid, so the marker does not find them.
        $this->beforeApplicationDestroyed(fn () => CommittedChild::rawChange('DELETE FROM setting_definitions'));
        CommittedChild::run($this->folder, function (): array {
            (new SettingDefinitionSeeder)->run();

            return ['seeded' => true];
        });
    }
});

afterEach(function (): void {
    if (! isset($this->ids)) {
        return;
    }
    // The public id is random, so the marker does not find it. What hangs on it goes first.
    foreach (DB::connection(VIDEO_RACE_MAIN)->table('health_videos')->whereIn('doctor_id', $this->ids['doctors'])->pluck('id')->all() as $id) {
        foreach (['health_video_reviews', 'health_video_statements', 'health_video_runs', 'health_video_renditions'] as $table) {
            CommittedChild::rawChange("DELETE FROM {$table} WHERE video_id = ?", [$id]);
        }
        CommittedChild::rawChange('DELETE FROM health_videos WHERE id = ?', [$id]);
    }
    foreach ($this->ids['doctors'] as $id) {
        CommittedChild::rawChange('DELETE FROM doctors WHERE id = ?', [$id]);
    }
    CommittedChild::cleanUp($this->marker, $this->folder);
    DB::purge(VIDEO_RACE_MAIN);
});

/** A committed doctor with a video in this state and two members of staff. */
function videoRaceSetUp(string $state, int $unfinished = 0): void
{
    test()->ids = CommittedChild::run(test()->folder, fn (): array => DB::transaction(function () use ($state, $unfinished): array {
        $doctor = Doctor::factory()->create(['status' => 'approved']);
        $video = HealthVideo::factory()->at($state)->create(['doctor_id' => $doctor->id])->refresh();
        for ($i = 0; $i < $unfinished; $i++) {
            HealthVideo::factory()->at('draft')->create(['doctor_id' => $doctor->id, 'topic_id' => $video->topic_id]);
        }

        return ['video' => $video->id, 'doctor' => $doctor->user_id, 'topic' => $video->topic_id,
            'lead' => User::factory()->kind('staff')->create()->id, 'second' => User::factory()->kind('staff')->create()->id,
            'doctors' => DB::table('doctors')->pluck('id')->all()];
    }));
}

/** The version a page would hold now. */
function videoRaceVersion(): string
{
    return (string) ETag::of('health_videos', test()->ids['video'], VIDEO_RACE_MAIN);
}

function videoRaceRow(): ?object
{
    return DB::connection(VIDEO_RACE_MAIN)->table('health_videos')->where('id', test()->ids['video'])->first();
}

function videoRaceCount(string $table): int
{
    return DB::connection(VIDEO_RACE_MAIN)->table($table)->where('video_id', test()->ids['video'])->count();
}

function videoRaceUser(string $who): User
{
    return User::query()->findOrFail(test()->ids[$who]);
}

/**
 * $first works in a transaction that stays open for 0.7 seconds, and $second starts inside that time.
 *
 * @return array{0: string, 1: string} what each was told: `ok`, `stale` or the code of the refusal
 */
function videoRace(string $level, Closure $first, Closure $second): array
{
    config(['database.connections.'.VIDEO_RACE_CHILD => [...config('database.connections.'.DB::getDefaultConnection()), 'isolation_level' => strtolower($level)]]);
    $turn = RaceTurn::path();
    $works = [
        fn () => DB::transaction(function () use ($first, $turn): void {
            $first();
            RaceTurn::signal($turn);
            usleep(700_000);
        }),
        function () use ($second, $turn): void {
            // Loading the classes takes longer than the first child waits: before the turn, not inside it.
            array_map(app(...), [AnswerReview::class, SubmitVideo::class, AllowWebsite::class, TakeBackVideo::class, WithdrawVideo::class, UnpublishVideo::class, CreateVideo::class, DeleteOwnVideo::class]);
            RaceTurn::await($turn);
            $second();
        },
    ];
    $children = [];
    foreach ($works as $work) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = $pair === false ? -1 : pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('videoRace: no child');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            videoRaceChild($pair[1], $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }
    $answers = [];
    foreach ($children as $pid => $socket) {
        $answers[] = trim((string) stream_get_contents($socket));
        fclose($socket);
        pcntl_waitpid($pid, $status);
    }
    RaceTurn::cleanUp($turn);

    return [$answers[0], $answers[1]];
}

/** The child side: never returns, and keeps every inherited connection alive (closing one would end the session of the parent). */
function videoRaceChild(mixed $socket, Closure $work): never
{
    $inherited = array_map(fn ($connection): array => [$connection->getRawPdo(), $connection->getRawReadPdo()], DB::getConnections());
    $answer = 'error: no result';
    try {
        DB::setDefaultConnection(VIDEO_RACE_CHILD);
        DB::connection(VIDEO_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        app()->forgetScopedInstances();
        $work();
        $answer = 'ok';
    } catch (StaleWrite) {
        $answer = 'stale';
    } catch (VideoProblem $problem) {
        $answer = $problem->problem;
    } catch (Throwable $e) {
        $answer = 'error: '.$e::class.': '.str_replace("\n", ' ', $e->getMessage()).' at '.$e->getFile().':'.$e->getLine();
    } finally {
        fwrite($socket, $answer);
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

function videoRaceApprove(string $who, string $version): void
{
    app(AnswerReview::class)->approve(videoRaceUser($who), test()->ids['video'], array_fill_keys(ReviewChecks::KEYS, true), null, $version);
}

function videoRaceSubmit(string $version): void
{
    app(SubmitVideo::class)->handle(videoRaceUser('doctor'), test()->ids['video'], array_fill_keys(VideoPromises::KEYS, true), VideoPromises::VERSION, $version);
}

it('takes the answer of the first of two reviewers, and tells the second', function (string $level): void {
    videoRaceSetUp('in_review');
    $version = videoRaceVersion();

    expect(videoRace($level, fn () => videoRaceApprove('lead', $version),
        fn () => app(AnswerReview::class)->sendBack(videoRaceUser('second'), test()->ids['video'], [], 'Another opinion', false, $version)))
        ->toBe(['ok', 'already_decided'])
        ->and(videoRaceRow()->status)->toBe('published')->and(videoRaceRow()->reviewed_by)->toBe($this->ids['lead'])
        ->and(videoRaceCount('health_video_reviews'))->toBe(1);
})->with(VIDEO_RACE_LEVELS);

it('approves nothing that the doctor took back a moment before', function (string $level): void {
    videoRaceSetUp('in_review');
    $version = videoRaceVersion();

    expect(videoRace($level, fn () => app(TakeBackVideo::class)->handle(videoRaceUser('doctor'), test()->ids['video']), fn () => videoRaceApprove('lead', $version)))
        ->toBe(['ok', 'stale'])
        ->and(videoRaceRow()->status)->toBe('ready')->and(videoRaceCount('health_video_reviews'))->toBe(0);
})->with(VIDEO_RACE_LEVELS);

it('takes nothing back that was decided a moment before', function (string $level): void {
    videoRaceSetUp('in_review');
    $version = videoRaceVersion();

    expect(videoRace($level, fn () => videoRaceApprove('lead', $version), fn () => app(TakeBackVideo::class)->handle(videoRaceUser('doctor'), test()->ids['video'])))
        ->toBe(['ok', 'video_state_changed'])->and(videoRaceRow()->status)->toBe('published');
})->with(VIDEO_RACE_LEVELS);

it('sends a video once from two tabs', function (string $level): void {
    videoRaceSetUp('ready');
    $version = videoRaceVersion();

    expect(videoRace($level, fn () => videoRaceSubmit($version), fn () => videoRaceSubmit($version)))->toBe(['ok', 'stale'])
        ->and(videoRaceRow()->status)->toBe('in_review')->and(videoRaceCount('health_video_statements'))->toBe(1);
})->with(VIDEO_RACE_LEVELS);

it('does not lose the tick of the staff when the doctor takes the video off at the same moment', function (string $level): void {
    videoRaceSetUp('published');

    expect(videoRace($level, fn () => app(WithdrawVideo::class)->handle(videoRaceUser('doctor'), test()->ids['video'], 'My own reason'),
        fn () => app(UnpublishVideo::class)->handle(videoRaceUser('lead'), test()->ids['video'], 'Somebody is shown', true)))->toBe(['ok', 'ok']);
    $row = videoRaceRow();
    expect($row->status)->toBe('unpublished')->and($row->unpublish_reason)->toBe('My own reason')->and($row->person_shown_at)->not->toBeNull();
})->with(VIDEO_RACE_LEVELS);

it('tells the doctor when staff were faster with taking off', function (string $level): void {
    videoRaceSetUp('published');

    expect(videoRace($level, fn () => app(UnpublishVideo::class)->handle(videoRaceUser('lead'), test()->ids['video'], 'A wrong number', false),
        fn () => app(WithdrawVideo::class)->handle(videoRaceUser('doctor'), test()->ids['video'], 'My own reason')))->toBe(['ok', 'video_state_changed'])
        ->and(videoRaceRow()->unpublished_by)->toBe($this->ids['lead']);
})->with(VIDEO_RACE_LEVELS);

it('makes only as many videos as one person may have, from two tabs', function (string $level): void {
    videoRaceSetUp('ready', unfinished: 1);
    $create = fn () => app(CreateVideo::class)->handle(videoRaceUser('doctor'), VideoSide::Doctor,
        ['title' => 'Sample: race', 'description' => null, 'topic_id' => test()->ids['topic'], 'language' => 'bn', 'has_speech' => false]);

    expect(videoRace($level, $create, $create))->toBe(['ok', 'too_many_unfinished'])
        ->and(DB::connection(VIDEO_RACE_MAIN)->table('health_videos')->whereIn('doctor_id', $this->ids['doctors'])->whereIn('status', VideoStates::UNFINISHED)->count())->toBe(3);
})->with(VIDEO_RACE_LEVELS);

it('does not delete a video while its film begins to be cut', function (string $level): void {
    videoRaceSetUp('processing');
    $run = CommittedChild::run($this->folder, fn (): array => ['id' => VideoFixtures::run(HealthVideo::query()->findOrFail(test()->ids['video']))->id])['id'];
    $version = videoRaceVersion();
    $begin = function () use ($run): void {
        $now = app(Clock::class)->now();
        HealthVideoRun::query()->whereKey($run)->sole()->update(['status' => 'fetching', 'tries' => 1, 'started_at' => $now]);
    };

    expect(videoRace($level, $begin, fn () => app(DeleteOwnVideo::class)->handle(videoRaceUser('doctor'), test()->ids['video'], $version)))
        ->toBe(['ok', 'video_state_changed'])->and(videoRaceRow())->not->toBeNull();
})->with(VIDEO_RACE_LEVELS);

it('keeps the last answer about the website, whether the video is sent before it or after it', function (string $level, bool $answer, bool $isSentFirst): void {
    videoRaceSetUp('ready');
    CommittedChild::rawChange('UPDATE health_videos SET public_allowed = ? WHERE id = ?', [$answer ? 'false' : 'true', $this->ids['video']]);
    $version = videoRaceVersion();
    $send = fn () => videoRaceSubmit($version);
    $say = fn () => app(AllowWebsite::class)->handle(videoRaceUser('doctor'), test()->ids['video'], $answer);

    expect($isSentFirst ? videoRace($level, $send, $say) : videoRace($level, $say, $send))->toBe(['ok', 'ok'])
        ->and(videoRaceRow()->status)->toBe('in_review')->and(videoRaceRow()->public_allowed)->toBe($answer);
})->with(VIDEO_RACE_LEVELS)->with(['a no' => false, 'a yes' => true])->with(['sent first' => true, 'answered first' => false]);
