<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\Casts\Bytea;
use App\Core\Files\FreeRoom;
use App\Core\Http\ETag;
use App\Core\Http\Middleware\Idempotency;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoReview;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Models\HealthVideoStatement;
use App\Modules\Education\Models\HealthVideoUpload;
use App\Modules\Education\Support\ReviewChecks;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoPromises;
use App\Modules\Foundation\SignIn\Surface;
use Closure;
use Database\Factories\Education\HealthVideoFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * What the tests of the health videos share (plan-WP-23): doctors, staff, videos in every state, uploads, runs, papers and the
 * free room of the store. A class and no Pest helpers: four groups use it, and two files may not declare one function.
 *
 *   VideoFixtures::boot();
 *   $doctor = VideoFixtures::doctor();
 *   $video = VideoFixtures::video($doctor, 'ready');
 *   VideoFixtures::onConsole($doctor);
 *   VideoFixtures::send('POST', "/console/videos/{$video->id}/submit", [...]);
 */
final class VideoFixtures
{
    /** 8 MB, the piece of decision 1. A test may use smaller pieces: the row of the upload says how big they are. */
    public const int PIECE = 8 * 1024 * 1024;

    /** Settings, permissions, notices, the clock at noon in Dhaka on Friday 15 January 2027, an empty film folder and much room. */
    public static function boot(string $at = '2027-01-15 06:00:00'): TestClock
    {
        $clock = AccessFixtures::boot($at);
        $folder = sys_get_temp_dir().'/dorodi-films-'.bin2hex(random_bytes(4));
        foreach (['in', 'out', 'signs'] as $name) {
            File::ensureDirectoryExists("{$folder}/{$name}");
        }
        config(['core.films.folder' => $folder]);
        self::freeRoom(PHP_INT_MAX);

        return $clock;
    }

    /** The folder boot() made; end a test that writes into it with File::deleteDirectory(). */
    public static function folder(string $name): string
    {
        return config()->string('core.films.folder')."/{$name}";
    }

    /** How much room there is for new files; null = nobody knows. It stands in for the store and for the disk of the test machine. */
    public static function freeRoom(?int $bytes): void
    {
        Cache::forever(FreeRoom::CACHE_KEY, ['bytes' => $bytes]);
    }

    /** An approved doctor who may be booked, with a login that holds the role DOC. @param array<string, mixed> $values */
    public static function doctor(array $values = []): Doctor
    {
        return ReviewFixtures::doctor(values: $values);
    }

    public static function login(Doctor $doctor): User
    {
        return User::query()->findOrFail($doctor->user_id);
    }

    /** Signs the doctor in on the console. */
    public static function onConsole(Doctor $doctor): User
    {
        $user = self::login($doctor);
        test()->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Console));

        return $user;
    }

    /** A member of staff, signed in on the admin panel: ML and ADM may approve, CE has the company videos. */
    public static function onAdmin(string ...$roles): User
    {
        return AccessFixtures::actor(array_values($roles), stepUp: false);
    }

    /** A video of this doctor in this state; $over changes the draft it starts as. @param array<string, mixed> $over */
    public static function video(Doctor $doctor, string $state = 'draft', array $over = []): HealthVideo
    {
        return HealthVideo::factory()->at($state)->create(['doctor_id' => $doctor->id, ...$over])->refresh();
    }

    /** A company video. It is never ready, in review or rejected. @param array<string, mixed> $over */
    public static function company(string $state = 'draft', array $over = []): HealthVideo
    {
        return HealthVideo::factory()->company()->at($state)->create($over)->refresh();
    }

    /**
     * A doctor's video that a person approved: published, with its row in the reviews. On the website too when $isPublic; then nobody
     * speaks in it, or it would need subtitles. @param array<string, mixed> $over
     */
    public static function approved(Doctor $doctor, bool $isPublic = false, array $over = [], string $at = '2027-01-10 05:00:00+00'): HealthVideo
    {
        $video = self::video($doctor, 'in_review', [...($isPublic ? ['has_speech' => false, 'public_allowed' => true] : []), ...$over]);
        DB::table('health_videos')->where('id', $video->id)->update(['submitted_at' => $at]);
        $review = self::review($video, at: $at);
        DB::table('health_videos')->where('id', $video->id)->update(['status' => 'published', 'published_at' => $at, 'reviewed_by' => $review->reviewer_id, 'reviewed_at' => $at]);
        if ($isPublic) {
            DB::table('health_videos')->where('id', $video->id)->update(['is_public' => true]);
        }

        return $video->refresh();
    }

    /** A patient, signed in on the web. */
    public static function onApp(?User $user = null): User
    {
        $user ??= FlowsFixtures::patient();
        test()->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::PatientWeb));

        return $user;
    }

    /** A draft of this doctor whose film has not arrived. @param array<string, mixed> $over */
    public static function withoutFilm(Doctor $doctor, array $over = []): HealthVideo
    {
        return self::video($doctor, over: ['source_file_id' => null, 'duration_seconds' => null, ...$over]);
    }

    /** The version a page sends back (`version`). */
    public static function version(HealthVideo $video): string
    {
        return (string) ETag::of('health_videos', $video->id);
    }

    /** @param array<string, mixed> $over */
    public static function upload(HealthVideo $video, int $sizeBytes = 20_000_000, string $status = 'open', array $over = []): HealthVideoUpload
    {
        $piece = (int) ($over['piece_bytes'] ?? self::PIECE);

        return HealthVideoUpload::query()->create([
            'video_id' => $video->id, 'user_id' => $video->uploaded_by, 'size_bytes' => $sizeBytes, 'piece_bytes' => $piece,
            'pieces' => (int) ceil($sizeBytes / $piece), 'status' => $status, 'expires_at' => now()->addHours(48), ...$over,
        ])->refresh();
    }

    /** Rows of pieces that arrived, with no object in the store. Returns their file ids by number. @return array<int, string> */
    public static function pieces(HealthVideoUpload $upload, int ...$numbers): array
    {
        $files = [];
        foreach ($numbers as $number) {
            $size = $number < $upload->pieces ? $upload->piece_bytes : $upload->size_bytes - ($upload->pieces - 1) * $upload->piece_bytes;
            $files[$number] = (string) Str::uuid7();
            DB::table('files')->insert(['id' => $files[$number], 'bucket' => 'staging', 'object_key' => "sample/{$files[$number]}", 'mime' => 'application/octet-stream',
                'size_bytes' => $size, 'sha256' => Bytea::literal(random_bytes(32)), 'encryption' => 'bucket']);
            DB::table('health_video_upload_pieces')->insert(['upload_id' => $upload->id, 'number' => $number, 'file_id' => $files[$number],
                'size_bytes' => $size, 'sha256' => Bytea::literal(random_bytes(32))]);
        }

        return $files;
    }

    /** @param array<string, mixed> $over */
    public static function run(HealthVideo $video, string $status = 'waiting', array $over = []): HealthVideoRun
    {
        $isActive = in_array($status, HealthVideoRun::ACTIVE, true);

        return HealthVideoRun::query()->create([
            'video_id' => $video->id, 'status' => $status, 'tries' => $status === 'waiting' ? 0 : 1,
            'started_at' => $status === 'waiting' ? null : now(), 'cutting_at' => $status === 'cutting' ? now() : null,
            'ended_at' => $isActive || $status === 'waiting' ? null : now(), 'fail_code' => $status === 'failed' ? 'damaged' : null, ...$over,
        ])->refresh();
    }

    /** The promise of the uploader for the film the video has now. */
    public static function promise(HealthVideo $video): HealthVideoStatement
    {
        return HealthVideoStatement::query()->create([
            'video_id' => $video->id, 'user_id' => $video->uploaded_by, 'source_file_id' => $video->source_file_id,
            'wording_version' => VideoPromises::VERSION, 'accepted_at' => now(),
        ]);
    }

    /** A round of the approval as a row; the video itself does not move. */
    public static function review(HealthVideo $video, string $decision = 'approved', ?User $by = null, ?string $at = null): HealthVideoReview
    {
        return HealthVideoReview::query()->create([
            'video_id' => $video->id, 'row_version' => self::version($video), 'source_file_id' => $video->source_file_id,
            'reviewer_id' => ($by ?? User::factory()->kind('staff')->create())->id, 'decision' => $decision,
            'checks' => array_fill_keys(ReviewChecks::KEYS, true), 'note' => $decision === 'sent_back' ? 'Please name a source' : null,
            'decided_at' => $at ?? now(),
        ]);
    }

    /** A picture or subtitles as a row, with no object in the store. */
    public static function file(string $mime = 'video/mp4'): string
    {
        return HealthVideoFactory::sampleFileId($mime);
    }

    /**
     * A JSON call with a fresh Idempotency-Key, which a route without that middleware ignores.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    public static function send(string $method, string $url, array $body = [], array $headers = []): TestResponse
    {
        return test()->json($method, $url, $body, [Idempotency::HEADER => (string) Str::uuid(), 'Accept-Language' => 'en', ...$headers]);
    }

    /** The code of the refusal, or null when nothing was refused. */
    public static function refusal(Closure $call): ?string
    {
        try {
            $call();
        } catch (VideoProblem $problem) {
            return $problem->problem;
        }

        return null;
    }

    /** How many notices of this kind the person got. */
    public static function notices(User $user, string $key): int
    {
        return DB::table('notifications')->where('user_id', $user->id)->where('template_key', $key)->count();
    }
}
