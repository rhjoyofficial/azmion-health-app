<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Education\Actions\Upload\UploadTime;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Models\HealthVideoUpload;
use App\Modules\Education\Models\HealthVideoUploadPiece;
use Carbon\CarbonImmutable;

/**
 * What a page says about the film of a video (types/console-videos.d.ts: FilmStatus, FilmLimits, FilmUploadUrls; StuckFilm for the
 * staff). No id of a file, an upload or a run, and no address of the original.
 */
final class FilmPage
{
    /** After this long the page says that it takes longer than usual, and staff see it as stuck. */
    private const int SLOW_MINUTES = 60;

    public function __construct(private readonly SettingsService $settings, private readonly Clock $clock, private readonly UploadTime $time) {}

    /** @return array{maxMb: int, maxMinutes: int, uploadHours: int} */
    public function limits(): array
    {
        return [
            'maxMb' => $this->settings->int('videos.max_upload_mb'),
            'maxMinutes' => $this->settings->int('videos.max_minutes'),
            'uploadHours' => $this->settings->int('videos.upload_hours'),
        ];
    }

    /** @return array{open: string, state: string, piece: string, complete: string} */
    public static function uploadUrls(VideoSide $side, string $videoId): array
    {
        $base = $side->to($videoId, 'upload');

        return ['open' => $base, 'state' => $base, 'piece' => "{$base}/{number}", 'complete' => "{$base}/complete"];
    }

    /**
     * @param  bool  $isOwnWork  false: staff look at a video the doctor has not sent, and read neither its place nor its pieces
     * @param  User|null  $reader  null: the doctor of the video, who alone sends its film
     * @return array{state: string, seconds: int|null, placeInQueue: int|null, isSlow: bool, failedBecause: string|null, waitsForStaff: bool, goneBecause: string|null, uploaded: array{bytes: int, ofBytes: int, until: string, isOwn: bool}|null}
     */
    public function status(HealthVideo $video, bool $isOwnWork = true, ?User $reader = null): array
    {
        $upload = $video->isFilmGone() ? null : $this->openUpload($video);
        $run = $video->status === 'processing' ? self::run($video) : null;
        $state = match (true) {
            $video->isFilmGone() => 'gone',
            $upload !== null => 'uploading',
            $video->status === 'draft' => 'none',
            $video->status === 'processing' => $run !== null && $run->status !== 'waiting' ? 'preparing' : 'waiting',
            $video->status === 'failed' => 'failed',
            default => 'there',
        };

        return [
            'state' => $state,
            'seconds' => in_array($state, ['there', 'gone'], true) ? $video->duration_seconds : null,
            'placeInQueue' => $isOwnWork && $run?->status === 'waiting' ? self::placeOf($run) : null,
            'isSlow' => $run !== null && $this->minutesSince($run->created_at) > self::SLOW_MINUTES,
            'failedBecause' => $state === 'failed' ? self::failCode($video)?->words($this->named()) : null,
            'waitsForStaff' => self::waitsForStaff($video),
            'goneBecause' => $state === 'gone' ? Words::get('videos_common.gone.'.($video->person_shown_at !== null ? 'person_shown' : 'unused')) : null,
            'uploaded' => $isOwnWork && $upload !== null ? [
                'bytes' => (int) HealthVideoUploadPiece::query()->where('upload_id', $upload->id)->sum('size_bytes'),
                'ofBytes' => $upload->size_bytes,
                'until' => $this->time->endsAt($upload)->toIso8601ZuluString(),
                'isOwn' => $reader === null || $upload->user_id === $reader->id,
            ] : null,
        ];
    }

    /** The film is good and our side lost the work: only staff can start it again, and the doctor need not send it anew. */
    public static function waitsForStaff(HealthVideo $video): bool
    {
        return $video->status === 'failed' && self::failCode($video) === FailCode::CutterLost;
    }

    /** Why it failed, as staff read it. */
    public function failedForStaff(HealthVideo $video): ?string
    {
        return $video->status === 'failed' ? self::failCode($video)?->wordsForStaff($this->named()) : null;
    }

    /**
     * The work that did not end by itself (decision 7), for a whole page of videos in one read.
     *
     * @param  list<HealthVideo>  $videos
     * @return array<string, array{minutes: int, attempt: int}> by video id
     */
    public function stuck(array $videos): array
    {
        $ids = array_column(array_filter($videos, fn (HealthVideo $video): bool => $video->status === 'processing'), 'id');
        if ($ids === []) {
            return [];
        }

        $stuck = [];
        foreach (HealthVideoRun::query()->unfinished()->whereIn('video_id', $ids)->get() as $run) {
            $minutes = $this->minutesSince($run->started_at ?? $run->created_at);
            if ($minutes > self::SLOW_MINUTES) {
                $stuck[$run->video_id] = ['minutes' => $minutes, 'attempt' => max(1, $run->tries)];
            }
        }

        return $stuck;
    }

    /** The upload a next piece would go into. One whose time is over is none, also before the job that ends it has come by. */
    public function openUpload(HealthVideo $video): ?HealthVideoUpload
    {
        return in_array($video->status, ['draft', 'failed'], true) ? $this->time->running($video->uploads()->getQuery())->first() : null;
    }

    public static function run(HealthVideo $video): ?HealthVideoRun
    {
        return $video->runs()->unfinished()->first();
    }

    /** 1 = the next one. */
    private static function placeOf(HealthVideoRun $run): int
    {
        return 1 + HealthVideoRun::query()->where('status', 'waiting')
            ->whereRaw('(created_at, id) < (SELECT mine.created_at, mine.id FROM health_video_runs mine WHERE mine.id = ?::uuid)', [$run->id])->count();
    }

    private static function failCode(HealthVideo $video): ?FailCode
    {
        return $video->fail_code === null ? null : FailCode::from($video->fail_code);
    }

    /** @return array{minutes: string} */
    private function named(): array
    {
        return ['minutes' => number_format($this->settings->int('videos.max_minutes'))];
    }

    private function minutesSince(CarbonImmutable $at): int
    {
        return max(0, (int) $at->diffInMinutes($this->clock->now()));
    }
}
